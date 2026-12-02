<?php
/**
 * The package as the target of an export.
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Package;

use WM\Warp\Database\TableInfo;
use WM\Warp\Files\Fs;
use WM\Warp\Files\Groups;
use WM\Warp\Files\Items;
use WM\Warp\Files\Reader;
use WM\Warp\Support\Storage;
use const WM\Warp\VERSION;

/**
 * Answers the target requests of a migration (files/*, db/*, run/*) by writing a ZIP package, so an
 * export runs through the same code as a push (6.1). The package starts empty: nothing is compared
 * and everything chosen is written.
 *
 * Layout: warp-manifest.json (binding description), README.md (for people), warp-index/<group>.json
 * (path → size, time, hash and position of every file), database/<table>/<seq>.rows (rows in Warp's
 * binary format, 1.3) and files/<group>/<path>. Hashes of files and chunks of rows let the import
 * check that the package is complete and intact.
 */
final class PackageWriter {

	private const STATE_DIR  = 'runs';
	private const STATE_NAME = 'package-writer';

	/**
	 * Whole files up to this size are deflated in one entry; larger ones are streamed.
	 */
	private const WHOLE_LIMIT = 16 * 1024 * 1024;

	/**
	 * Starts a package.
	 *
	 * @param string               $run_id    Run ID.
	 * @param array<string, mixed> $source    Description of this site (Environment::describe).
	 * @param array<string, mixed> $selection What the export contains, for the manifest.
	 * @param array<string, mixed> $extra     Keys that replace those of the manifest (the restore of a
	 *                                        complete backup: files, files_package, backup).
	 * @return string Package ID.
	 */
	public static function start( string $run_id, array $source, array $selection, array $extra = array() ): string {
		self::abort();

		$id = Packages::new_id();

		self::save(
			array(
				'run_id'    => $run_id,
				'id'        => $id,
				'writer'    => ZipWriter::create( Packages::path( $id ) ),
				'source'    => $source,
				'selection' => $selection,
				'extra'     => $extra,
				'started'   => time(),
				'groups'    => array(),
				'tables'    => array(),
				'seq'       => array(),
				'rows'      => array(),
				'last'      => '',
				'files'     => 0,
				'items'     => 0,
			)
		);

		return $id;
	}

	/**
	 * Handles a target request of the export.
	 *
	 * @param string               $route   Route.
	 * @param array<string, mixed> $data    Data.
	 * @param string               $payload Binary payload.
	 * @return array{data: array<string, mixed>, payload: string}
	 * @throws \UnexpectedValueException When the request does not belong to the export.
	 */
	public static function handle( string $route, array $data, string $payload ): array {
		if ( 'run/abort' === $route ) {
			self::abort();

			return self::result( array( 'done' => true ) );
		}

		if ( in_array( $route, array( 'run/confirm', 'run/rollback' ), true ) ) {
			return self::result( array( 'outcome' => 'confirmed' ) );
		}

		$state = self::state();

		if ( null === $state || ( $data['run_id'] ?? '' ) !== $state['run_id'] ) {
			throw new \UnexpectedValueException( 'The export package does not belong to this run.' );
		}

		$result = match ( $route ) {
			'files/begin' => self::begin_files( $state, $data ),
			'files/scan'  => array(
				'entries' => array(),
				'links'   => array(),
				'stack'   => array(),
				'done'    => true,
			),
			'files/hash'  => array( 'hashes' => array_fill( 0, count( (array) ( $data['paths'] ?? array() ) ), null ) ),
			'files/write' => self::write_files( $state, $data, $payload ),
			'files/copy'  => array( 'copied' => 0 ),
			'files/plan'  => array( 'planned' => true ),
			'files/swap'  => array(
				'done'     => true,
				'files'    => (int) $state['files'],
				'deleted'  => 0,
				'items'    => (int) $state['items'],
				'warnings' => array(),
			),
			'db/begin'    => self::begin_tables( $state, $data ),
			'db/import'   => self::write_rows( $state, $data, $payload ),
			'db/finish'   => self::finish_tables( $state, $data ),
			'package/close' => self::close( $state ),
			default       => throw new \UnexpectedValueException( 'Unknown route.' ),
		};

		return self::result( $result );
	}

	/**
	 * Discards the unfinished package of the current export.
	 */
	public static function abort(): void {
		$state = self::state();

		if ( null !== $state && true !== ( $state['writer']['closed'] ?? false ) ) {
			Packages::delete( (string) $state['id'] );
		}

		Storage::delete_json( self::STATE_DIR, self::STATE_NAME );
	}

	/**
	 * Remembers the groups of the export.
	 *
	 * @param array<string, mixed> $state State.
	 * @param array<string, mixed> $data  Data: groups (mode, items).
	 * @return array<string, mixed>
	 */
	private static function begin_files( array $state, array $data ): array {
		$groups = array();

		foreach ( is_array( $data['groups'] ?? null ) ? $data['groups'] : array() as $group => $spec ) {
			if ( in_array( $group, Groups::ALL, true ) && is_array( $spec ) ) {
				$groups[ (string) $group ] = array(
					'mode'  => (string) ( $spec['mode'] ?? '' ),
					'items' => array_values( array_filter( (array) ( $spec['items'] ?? array() ), 'is_string' ) ),
				);
			}
		}

		$state['groups'] = $groups;
		$state['items']  = (int) array_sum( array_map( static fn( array $spec ): int => count( $spec['items'] ), $groups ) );
		self::save( $state );

		$free = Fs::free( Packages::dir() );

		return array( 'free' => array_fill_keys( array_keys( $groups ), $free ) );
	}

	/**
	 * Writes parts of files read on this site.
	 *
	 * @param array<string, mixed> $state   State.
	 * @param array<string, mixed> $data    Data: parts (group, path, offset, length, size, mtime, final, hash).
	 * @param string               $payload Bytes of all parts.
	 * @return array<string, mixed>
	 * @throws \UnexpectedValueException When a part is invalid.
	 */
	private static function write_files( array $state, array $data, string $payload ): array {
		$parts = is_array( $data['parts'] ?? null ) ? array_values( $data['parts'] ) : array();
		$mark  = hash( 'xxh128', (string) wp_json_encode( $parts ) );

		// The same request again (the step before ended after writing but before saving): already written.
		if ( $mark === $state['last'] ) {
			return array( 'written' => 0 );
		}

		$writer   = new ZipWriter( (array) $state['writer'] );
		$position = 0;
		$written  = 0;

		foreach ( $parts as $part ) {
			$group  = is_array( $part ) && is_string( $part['group'] ?? null ) ? $part['group'] : '';
			$path   = is_array( $part ) && is_string( $part['path'] ?? null ) ? $part['path'] : '';
			$offset = (int) ( $part['offset'] ?? 0 );
			$length = (int) ( $part['length'] ?? 0 );
			$size   = (int) ( $part['size'] ?? 0 );
			$mtime  = (int) ( $part['mtime'] ?? 0 );
			$bytes  = (string) substr( $payload, $position, $length );

			if ( ! isset( $state['groups'][ $group ] ) || '' === $path || strlen( $bytes ) !== $length ) {
				throw new \UnexpectedValueException( 'A part of a file for the package is invalid.' );
			}

			$position += $length;
			$name      = 'files/' . $group . '/' . $path;
			$meta      = array(
				'kind'  => 'file',
				'group' => $group,
				'path'  => $path,
				'size'  => $size,
				'mtime' => $mtime,
				'hash'  => (string) ( $part['hash'] ?? '' ),
			);

			if ( 0 === $offset && $length === $size && $size <= self::WHOLE_LIMIT ) {
				$writer->add( $name, $bytes, $mtime, Reader::compressible( $path ), $meta );
				++$written;
				continue;
			}

			if ( 0 === $offset && null === $writer->open_entry() ) {
				$writer->begin( $name, $size, $mtime, $meta );
			}

			$open = $writer->open_entry();
			if ( null === $open || $name !== $open['name'] ) {
				throw new \UnexpectedValueException( sprintf( 'A part of %s came out of order.', $path ) );
			}

			// The hash of the whole file comes with its last part.
			if ( true === ( $part['final'] ?? false ) ) {
				$writer->set_open_meta( array( 'hash' => (string) ( $part['hash'] ?? '' ) ) + ( is_array( $open['meta'] ) ? $open['meta'] : array() ) );
			}

			if ( $writer->append( $offset, $bytes ) ) {
				++$written;
			}
		}

		$state['writer'] = $writer->state();
		$state['files']  = (int) $state['files'] + $written;
		$state['last']   = $mark;
		self::save( $state );

		return array( 'written' => $written );
	}

	/**
	 * Remembers the tables of the export.
	 *
	 * @param array<string, mixed> $state State.
	 * @param array<string, mixed> $data  Data: source_prefix, tables.
	 * @return array<string, mixed>
	 */
	private static function begin_tables( array $state, array $data ): array {
		$tables = array();

		foreach ( is_array( $data['tables'] ?? null ) ? $data['tables'] : array() as $table ) {
			$tables[] = TableInfo::from_array( $table )->to_array();
		}

		$state['tables'] = $tables;
		$state['seq']    = array();
		$state['rows']   = array();
		self::save( $state );

		return array( 'started' => true );
	}

	/**
	 * Writes chunks of rows.
	 *
	 * @param array<string, mixed> $state   State.
	 * @param array<string, mixed> $data    Data: parts (table, columns, seq, length, rows).
	 * @param string               $payload Encoded rows of all parts.
	 * @return array<string, mixed>
	 * @throws \UnexpectedValueException When the parts do not match the payload.
	 */
	private static function write_rows( array $state, array $data, string $payload ): array {
		$writer = new ZipWriter( (array) $state['writer'] );
		$names  = array_map( static fn( array $table ): string => (string) $table['name'], (array) $state['tables'] );
		$offset = 0;

		foreach ( is_array( $data['parts'] ?? null ) ? array_values( $data['parts'] ) : array() as $part ) {
			$table  = is_array( $part ) && is_string( $part['table'] ?? null ) ? $part['table'] : '';
			$length = (int) ( $part['length'] ?? -1 );
			$seq    = (int) ( $part['seq'] ?? 0 );
			$index  = array_search( $table, $names, true );

			if ( false === $index || $length < 0 || $offset + $length > strlen( $payload ) ) {
				throw new \UnexpectedValueException( 'The row data do not match their description.' );
			}

			$bytes   = substr( $payload, $offset, $length );
			$offset += $length;

			if ( $seq <= (int) ( $state['seq'][ $table ] ?? 0 ) ) {
				continue; // Written by a step that ended before it was saved.
			}

			$writer->add(
				'database/' . $table . '/' . $seq . '.rows',
				$bytes,
				time(),
				true,
				array(
					'kind'  => 'rows',
					'table' => $table,
					'seq'   => $seq,
					'rows'  => (int) ( $part['rows'] ?? 0 ),
					'hash'  => hash( 'xxh128', $bytes ),
				)
			);

			$state['seq'][ $table ]  = $seq;
			$state['rows'][ $table ] = (int) ( $state['rows'][ $table ] ?? 0 ) + (int) ( $part['rows'] ?? 0 );
		}

		if ( strlen( $payload ) !== $offset ) {
			throw new \UnexpectedValueException( 'The row data do not match their description.' );
		}

		$state['writer'] = $writer->state();
		self::save( $state );

		return array( 'inserted' => $state['rows'] );
	}

	/**
	 * Checks that every table has all its rows.
	 *
	 * @param array<string, mixed> $state State.
	 * @param array<string, mixed> $data  Data: expected (rows read on this site, by table).
	 * @return array<string, mixed>
	 * @throws \UnexpectedValueException When a count differs.
	 */
	private static function finish_tables( array $state, array $data ): array {
		$total = 0;

		foreach ( is_array( $data['expected'] ?? null ) ? $data['expected'] : array() as $table => $count ) {
			if ( (int) ( $state['rows'][ (string) $table ] ?? 0 ) !== (int) $count ) {
				throw new \UnexpectedValueException( sprintf( 'The package is missing rows of the table %s.', (string) $table ) );
			}
			$total += (int) $count;
		}

		return array(
			'tables'     => count( (array) $state['tables'] ),
			'rows'       => $total,
			'collations' => array(),
		);
	}

	/**
	 * Writes the indexes, the manifest and README.md and finishes the ZIP.
	 *
	 * @param array<string, mixed> $state State.
	 * @return array<string, mixed>
	 */
	private static function close( array $state ): array {
		$writer = new ZipWriter( (array) $state['writer'] );

		if ( true === ( $state['writer']['closed'] ?? false ) ) {
			return array(
				'id'   => (string) $state['id'],
				'size' => (int) filesize( Packages::path( (string) $state['id'] ) ),
			);
		}

		$index  = array();
		$chunks = array();
		$counts = array();

		foreach ( $writer->records() as $record ) {
			$meta = is_array( $record['meta'] ?? null ) ? $record['meta'] : array();

			if ( 'file' === ( $meta['kind'] ?? '' ) ) {
				$group                                     = (string) $meta['group'];
				$index[ $group ][ (string) $meta['path'] ] = array( (int) $meta['size'], (int) $meta['mtime'], (string) $meta['hash'], (int) $record['data'], (int) $record['length'], (int) $record['method'] );
				$counts[ $group ]                          = array(
					'count' => (int) ( $counts[ $group ]['count'] ?? 0 ) + 1,
					'bytes' => (int) ( $counts[ $group ]['bytes'] ?? 0 ) + (int) $meta['size'],
				);
			} elseif ( 'rows' === ( $meta['kind'] ?? '' ) ) {
				$chunks[ (string) $meta['table'] ][] = array( (int) $meta['seq'], (int) $record['data'], (int) $record['length'], (int) $record['method'], (int) $record['size'], (int) $meta['rows'], (string) $meta['hash'] );
			}
		}

		$files = array();
		foreach ( (array) $state['groups'] as $group => $spec ) {
			$name = 'warp-index/' . $group . '.json';
			$writer->add( $name, (string) wp_json_encode( (object) ( $index[ $group ] ?? array() ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ), time(), true );

			$files[ (string) $group ] = array(
				'mode'  => (string) $spec['mode'],
				'count' => (int) ( $counts[ $group ]['count'] ?? 0 ),
				'bytes' => (int) ( $counts[ $group ]['bytes'] ?? 0 ),
				'index' => $name,
				'items' => self::items( (string) $group, (array) $spec['items'] ),
			);
		}

		$tables = array();
		foreach ( (array) $state['tables'] as $table ) {
			$name     = (string) $table['name'];
			$tables[] = array(
				'info'   => $table,
				'rows'   => (int) ( $state['rows'][ $name ] ?? 0 ),
				'chunks' => $chunks[ $name ] ?? array(),
			);
		}

		$manifest = array(
			'format'    => Packages::FORMAT,
			'version'   => Packages::VERSION,
			'warp'      => VERSION,
			'created'   => time(),
			'source'    => $state['source'],
			'selection' => $state['selection'],
			'tables'    => $tables,
			'files'     => (object) $files,
		);
		$manifest = array_merge( $manifest, is_array( $state['extra'] ?? null ) ? $state['extra'] : array() );

		$writer->add( 'README.md', self::readme( $manifest ), time(), true );
		$writer->add( Packages::MANIFEST, (string) wp_json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ), time(), true );
		$writer->close();

		$state['writer'] = $writer->state();
		self::save( $state );

		return array(
			'id'   => (string) $state['id'],
			'size' => (int) filesize( Packages::path( (string) $state['id'] ) ),
		);
	}

	/**
	 * Plugins or themes in the package with their names and versions.
	 *
	 * @param string       $group  Group.
	 * @param array<mixed> $chosen Chosen items.
	 * @return list<array<string, mixed>>
	 */
	private static function items( string $group, array $chosen ): array {
		if ( Groups::UPLOADS === $group ) {
			return array();
		}

		$all = Groups::PLUGINS === $group ? Items::plugins() : Items::themes();

		return array_values( array_filter( $all, static fn( array $item ): bool => in_array( $item['item'], $chosen, true ) ) );
	}

	/**
	 * README.md for people who open the package.
	 *
	 * @param array<string, mixed> $manifest Manifest.
	 */
	private static function readme( array $manifest ): string {
		$source = is_array( $manifest['source'] ) ? $manifest['source'] : array();
		$lines  = array(
			'# WM Warp export package',
			'',
			'- Site: ' . (string) ( $source['name'] ?? '' ) . ' (' . (string) ( $source['home'] ?? '' ) . ')',
			'- Created: ' . gmdate( 'Y-m-d H:i', (int) $manifest['created'] ) . ' UTC, Warp ' . (string) $manifest['warp'],
			'- WordPress ' . (string) ( $source['wp'] ?? '' ) . ', PHP ' . (string) ( $source['php'] ?? '' ) . ', database ' . (string) ( $source['db'] ?? '' ) . ', table prefix `' . (string) ( $source['prefix'] ?? '' ) . '`',
			'',
		);

		$tables = (array) $manifest['tables'];
		if ( array() !== $tables ) {
			$rows    = array_sum( array_map( static fn( array $table ): int => (int) $table['rows'], $tables ) );
			$lines[] = '## Database';
			$lines[] = '';
			$lines[] = count( $tables ) . ' tables, ' . $rows . ' rows (folder `database`, Warp\'s own format; import the package with Warp).';
			$lines[] = '';
		}

		foreach ( (array) $manifest['files'] as $group => $info ) {
			$lines[] = '## ' . ucfirst( (string) $group );
			$lines[] = '';
			$lines[] = (int) $info['count'] . ' files, ' . (int) $info['bytes'] . ' bytes (folder `files/' . $group . '`).';
			foreach ( (array) $info['items'] as $item ) {
				$lines[] = '- ' . (string) $item['name'] . ' ' . (string) $item['version'];
			}
			$lines[] = '';
		}

		$lines[] = 'Import: Tools → Warp → Export / Import → Import, upload this ZIP file as it is.';
		$lines[] = '`warp-manifest.json` describes the contents; do not change the package, the import checks it.';

		return implode( "\n", $lines ) . "\n";
	}

	/**
	 * Result of a request.
	 *
	 * @param array<string, mixed> $data Data.
	 * @return array{data: array<string, mixed>, payload: string}
	 */
	private static function result( array $data ): array {
		return array(
			'data'    => $data,
			'payload' => '',
		);
	}

	/**
	 * State of the current export.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function state(): ?array {
		return Storage::read_json( self::STATE_DIR, self::STATE_NAME );
	}

	/**
	 * Saves the state.
	 *
	 * @param array<string, mixed> $state State.
	 */
	private static function save( array $state ): void {
		Storage::write_json( self::STATE_DIR, self::STATE_NAME, $state );
	}
}
