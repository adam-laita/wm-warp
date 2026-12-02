<?php
/**
 * The package as the source of an import.
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Package;

use WM\Warp\Database\Schema;
use WM\Warp\Database\TableInfo;
use WM\Warp\Files\Groups;
use WM\Warp\Files\Paths;
use WM\Warp\Support\Storage;

/**
 * Answers the source requests of a migration (files/*, db/*) from an uploaded package, so an import
 * runs through the same code as a pull (6.1): the same comparison, find & replace, swap, Confirm and
 * Undo. Every file arrives with the hash written at export and the target checks it; every chunk of
 * rows is checked against its hash here.
 */
final class PackageReader {

	private const STATE_DIR  = 'runs';
	private const STATE_NAME = 'package-reader';
	private const INDEX      = 'package-index-';

	private const SCAN_BATCH = 20000;

	/**
	 * Opens a package for a run: checks it and unpacks the indexes of its files.
	 *
	 * @param string $run_id Run ID.
	 * @param string $id     Package ID.
	 * @return array<string, mixed> Manifest.
	 * @throws \UnexpectedValueException When the package is missing, damaged or incomplete.
	 */
	public static function open( string $run_id, string $id ): array {
		$manifest = Packages::manifest( $id );
		$archive  = self::archive( $manifest, $id );
		$reader   = new ZipReader( Packages::path( $archive ) );
		$entries  = $reader->entries();

		foreach ( Groups::ALL as $group ) {
			Storage::delete_json( self::STATE_DIR, self::INDEX . $group );
		}

		foreach ( self::files( $manifest ) as $group => $info ) {
			$name = is_string( $info['index'] ?? null ) ? $info['index'] : '';

			if ( ! isset( $entries[ $name ] ) ) {
				throw new \UnexpectedValueException( __( 'The package is incomplete: the list of its files is missing.', 'wm-warp' ) );
			}

			$index = json_decode( $reader->read( $entries[ $name ] ), true );
			Storage::write_json( self::STATE_DIR, self::INDEX . $group, array( 'map' => (object) ( is_array( $index ) ? $index : array() ) ) );
		}

		Storage::write_json(
			self::STATE_DIR,
			self::STATE_NAME,
			array(
				'run_id'  => $run_id,
				'id'      => $id,
				'archive' => $archive,
			)
		);

		return $manifest;
	}

	/**
	 * Package whose ZIP holds the files: the package itself, or the ZIP of a complete backup that the
	 * restore package points to (files_package, 9.11).
	 *
	 * @param array<string, mixed> $manifest Manifest.
	 * @param string               $id       Package ID.
	 * @throws \UnexpectedValueException When the ZIP of the backup is gone.
	 */
	public static function archive( array $manifest, string $id ): string {
		$other = is_string( $manifest['files_package'] ?? null ) ? $manifest['files_package'] : '';

		if ( '' === $other || $other === $id ) {
			return $id;
		}

		if ( ! Packages::exists( $other ) ) {
			throw new \UnexpectedValueException( __( 'The package is incomplete: the backup with its files is no longer on the server. Restore the backup again.', 'wm-warp' ) );
		}

		return $other;
	}

	/**
	 * Forgets the package of the finished run.
	 */
	public static function close(): void {
		Storage::delete_json( self::STATE_DIR, self::STATE_NAME );

		foreach ( Groups::ALL as $group ) {
			Storage::delete_json( self::STATE_DIR, self::INDEX . $group );
		}
	}

	/**
	 * File groups of a manifest.
	 *
	 * @param array<string, mixed> $manifest Manifest.
	 * @return array<string, array<string, mixed>>
	 */
	public static function files( array $manifest ): array {
		$files = array();

		foreach ( is_array( $manifest['files'] ?? null ) ? $manifest['files'] : array() as $group => $info ) {
			if ( in_array( $group, Groups::ALL, true ) && is_array( $info ) ) {
				$files[ (string) $group ] = $info;
			}
		}

		return $files;
	}

	/**
	 * Tables of a manifest: info, rows and chunks.
	 *
	 * @param array<string, mixed> $manifest Manifest.
	 * @return list<array{info: TableInfo, rows: int, chunks: list<array<mixed>>}>
	 */
	public static function tables( array $manifest ): array {
		$tables = array();

		foreach ( is_array( $manifest['tables'] ?? null ) ? $manifest['tables'] : array() as $table ) {
			if ( ! is_array( $table ) ) {
				continue;
			}

			$tables[] = array(
				'info'   => TableInfo::from_array( $table['info'] ?? null ),
				'rows'   => (int) ( $table['rows'] ?? 0 ),
				'chunks' => array_values( array_filter( is_array( $table['chunks'] ?? null ) ? $table['chunks'] : array(), 'is_array' ) ),
			);
		}

		return $tables;
	}

	/**
	 * Handles a source request of the import.
	 *
	 * @param string               $route Route.
	 * @param array<string, mixed> $data  Data.
	 * @return array{data: array<string, mixed>, payload: string}
	 * @throws \UnexpectedValueException When the request does not belong to the import.
	 */
	public static function handle( string $route, array $data ): array {
		$state = Storage::read_json( self::STATE_DIR, self::STATE_NAME );

		if ( null === $state || ( $data['run_id'] ?? '' ) !== ( $state['run_id'] ?? null ) ) {
			throw new \UnexpectedValueException( 'The package does not belong to this run.' );
		}

		$id = (string) $state['id'];

		return match ( $route ) {
			'files/items' => self::result( self::items( Packages::manifest( $id ) ) ),
			'files/scan'  => self::result( self::scan( $data ) ),
			'files/hash'  => self::result( self::hashes( $data ) ),
			'files/read'  => self::read( is_string( $state['archive'] ?? null ) ? $state['archive'] : $id, $data ),
			'db/tables'   => self::result( self::choose_tables( Packages::manifest( $id ), $data ) ),
			'db/export'   => self::export( $id, $data ),
			default       => throw new \UnexpectedValueException( 'Unknown route.' ),
		};
	}

	/**
	 * Plugins and themes in the package.
	 *
	 * @param array<string, mixed> $manifest Manifest.
	 * @return array<string, mixed>
	 */
	public static function items( array $manifest ): array {
		$files = self::files( $manifest );

		return array(
			Groups::PLUGINS => array_values( (array) ( $files[ Groups::PLUGINS ]['items'] ?? array() ) ),
			Groups::THEMES  => array_values( (array) ( $files[ Groups::THEMES ]['items'] ?? array() ) ),
		);
	}

	/**
	 * Files of a group from the index, in batches.
	 *
	 * @param array<string, mixed> $data Data: group, bases, excludes, allow_php, stack (position).
	 * @return array<string, mixed>
	 */
	private static function scan( array $data ): array {
		$group    = self::group( $data );
		$bases    = array_values( array_filter( (array) ( $data['bases'] ?? array( '' ) ), 'is_string' ) );
		$excludes = Groups::excludes( $group, array_values( array_filter( (array) ( $data['excludes'] ?? array() ), 'is_string' ) ), true === ( $data['allow_php'] ?? false ) );
		$start    = (int) ( ( (array) ( $data['stack'] ?? array() ) )[0] ?? 0 );
		$index    = self::index( $group );
		$paths    = array_slice( array_keys( $index ), $start, self::SCAN_BATCH );
		$entries  = array();

		foreach ( $paths as $path ) {
			$path = (string) $path;

			if ( ! self::in_bases( $path, $bases ) || null === Paths::normalize( $path ) || Groups::is_protected( $group, $path ) || $excludes->covers( $path ) ) {
				continue;
			}

			$entries[] = array( $path, (int) $index[ $path ][0], (int) $index[ $path ][1] );
		}

		$next = $start + count( $paths );
		$done = $next >= count( $index );

		return array(
			'entries' => $entries,
			'links'   => array(),
			'stack'   => $done ? array() : array( (string) $next ),
			'done'    => $done,
		);
	}

	/**
	 * Whether a path lies in one of the scanned folders ('' = all).
	 *
	 * @param string   $path  Path.
	 * @param string[] $bases Bases.
	 * @phpstan-param list<string> $bases
	 */
	private static function in_bases( string $path, array $bases ): bool {
		foreach ( $bases as $base ) {
			if ( '' === $base || $path === $base || str_starts_with( $path, $base . '/' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Hashes of files written at export.
	 *
	 * @param array<string, mixed> $data Data: group, paths.
	 * @return array<string, mixed>
	 */
	private static function hashes( array $data ): array {
		$index  = self::index( self::group( $data ) );
		$hashes = array();

		foreach ( (array) ( $data['paths'] ?? array() ) as $path ) {
			$entry    = is_string( $path ) ? ( $index[ $path ] ?? null ) : null;
			$hashes[] = is_array( $entry ) && '' !== (string) $entry[2] ? (string) $entry[2] : null;
		}

		return array( 'hashes' => $hashes );
	}

	/**
	 * Parts of files, in the format of Reader::read().
	 *
	 * @param string               $id   ID of the package whose ZIP holds the files.
	 * @param array<string, mixed> $data Data: parts (group, path, offset, length, size).
	 * @return array{data: array<string, mixed>, payload: string}
	 */
	private static function read( string $id, array $data ): array {
		$reader  = new ZipReader( Packages::path( $id ) );
		$indexes = array();
		$heads   = array();
		$payload = '';

		foreach ( (array) ( $data['parts'] ?? array() ) as $part ) {
			$group  = is_array( $part ) && is_string( $part['group'] ?? null ) ? $part['group'] : '';
			$path   = is_array( $part ) && is_string( $part['path'] ?? null ) ? $part['path'] : '';
			$offset = max( 0, (int) ( $part['offset'] ?? 0 ) );
			$length = max( 0, (int) ( $part['length'] ?? 0 ) );
			$size   = (int) ( $part['size'] ?? -1 );
			$head   = array(
				'group' => $group,
				'path'  => $path,
			);

			if ( ! in_array( $group, Groups::ALL, true ) ) {
				$heads[] = $head + array( 'status' => 'missing' );
				continue;
			}

			$indexes[ $group ] ??= self::index( $group );
			$entry               = $indexes[ $group ][ $path ] ?? null;

			if ( ! is_array( $entry ) ) {
				$heads[] = $head + array( 'status' => 'missing' );
				continue;
			}

			$file_size = (int) ( $entry[0] ?? -1 );
			$mtime     = (int) ( $entry[1] ?? 0 );
			$hash      = (string) ( $entry[2] ?? '' );
			$start     = (int) ( $entry[3] ?? 0 );
			$stored    = (int) ( $entry[4] ?? 0 );
			$method    = (int) ( $entry[5] ?? 0 );

			if ( $file_size !== $size || $offset + $length > $size ) {
				$heads[] = $head + array(
					'status' => 'changed',
					'size'   => $file_size,
				);
				continue;
			}

			$bytes = ZipWriter::STORED === $method
				? $reader->range( $start + $offset, $length )
				: substr( ZipReader::decode( $reader->range( $start, $stored ), $method, null, $file_size ), $offset, $length );

			$heads[]  = $head + array(
				'status' => 'ok',
				'offset' => $offset,
				'length' => $length,
				'size'   => $size,
				'mtime'  => $mtime,
				'final'  => $offset + $length >= $size,
				'hash'   => $offset + $length >= $size ? $hash : '',
			);
			$payload .= $bytes;
		}

		return array(
			'data'    => array( 'parts' => $heads ),
			'payload' => $payload,
		);
	}

	/**
	 * Tables of the package chosen for the import.
	 *
	 * @param array<string, mixed> $manifest Manifest.
	 * @param array<string, mixed> $data     Data: mode, selected.
	 * @return array<string, mixed>
	 */
	public static function choose_tables( array $manifest, array $data ): array {
		$mode     = is_string( $data['mode'] ?? null ) ? $data['mode'] : Schema::MODE_PREFIX;
		$selected = array_values( array_filter( (array) ( $data['selected'] ?? array() ), 'is_string' ) );
		$prefix   = is_array( $manifest['source'] ?? null ) && is_string( $manifest['source']['prefix'] ?? null ) ? $manifest['source']['prefix'] : '';
		$all      = array();
		$chosen   = array();

		foreach ( self::tables( $manifest ) as $table ) {
			$name  = $table['info']->name;
			$all[] = array(
				'name'  => $name,
				'rows'  => $table['rows'],
				'bytes' => $table['info']->bytes,
			);

			$take = match ( $mode ) {
				Schema::MODE_ALL      => true,
				Schema::MODE_SELECTED => in_array( $name, $selected, true ),
				default               => str_starts_with( $name, $prefix ),
			};

			if ( $take ) {
				$chosen[] = $table['info']->to_array();
			}
		}

		return array(
			'all'    => $all,
			'tables' => $chosen,
		);
	}

	/**
	 * Chunks of rows, in the format of the db/export route. A chunk of rows is the unit: the cursor is
	 * the number of chunks already read.
	 *
	 * @param string               $id   Package ID.
	 * @param array<string, mixed> $data Data: parts (table, cursor), budget.
	 * @return array{data: array<string, mixed>, payload: string}
	 * @throws \UnexpectedValueException When a table is missing or a chunk is damaged.
	 */
	private static function export( string $id, array $data ): array {
		$manifest = Packages::manifest( $id );
		$reader   = new ZipReader( Packages::path( $id ) );
		$budget   = max( 64 * 1024, (int) ( $data['budget'] ?? 1024 * 1024 ) );
		$tables   = array();
		$meta     = array();
		$payload  = '';
		$used     = 0;

		foreach ( self::tables( $manifest ) as $table ) {
			$tables[ $table['info']->name ] = $table;
		}

		foreach ( (array) ( $data['parts'] ?? array() ) as $part ) {
			$name  = is_array( $part ) && is_string( $part['table'] ?? null ) ? $part['table'] : '';
			$table = $tables[ $name ] ?? null;

			if ( null === $table ) {
				throw new \UnexpectedValueException( 'The table is not in the package.' );
			}

			$cursor = (int) ( ( (array) ( $part['cursor'] ?? array() ) )['chunk'] ?? 0 ); // An object when called directly, an array from JSON.
			$bytes  = '';
			$rows   = 0;
			$count  = count( $table['chunks'] );
			$length = 0;

			while ( $cursor < $count && ( 0 === $length || $used + $length < $budget ) ) {
				// Chunk: seq, data offset, stored length, method, size, rows, hash.
				$info  = $table['chunks'][ $cursor ];
				$chunk = ZipReader::decode( $reader->range( (int) ( $info[1] ?? 0 ), (int) ( $info[2] ?? 0 ) ), (int) ( $info[3] ?? 0 ), null, (int) ( $info[4] ?? 0 ) );

				if ( hash( 'xxh128', $chunk ) !== (string) ( $info[6] ?? '' ) ) {
					/* translators: %s: table name. */
					throw new \UnexpectedValueException( sprintf( __( 'The package is damaged: rows of the table %s do not match.', 'wm-warp' ), $name ) );
				}

				$bytes  .= $chunk;
				$length += strlen( $chunk );
				$rows   += (int) ( $info[5] ?? 0 );
				++$cursor;
			}

			$used    += strlen( $bytes );
			$payload .= $bytes;
			$done     = $cursor >= $count;
			$meta[]   = array(
				'table'   => $name,
				'columns' => $table['info']->data_column_names(),
				'count'   => $rows,
				'cursor'  => array( 'chunk' => $cursor ),
				'done'    => $done,
				'bytes'   => strlen( $bytes ),
				'length'  => strlen( $bytes ),
			);

			if ( ! $done || $used >= $budget ) {
				break;
			}
		}

		return array(
			'data'    => array( 'parts' => $meta ),
			'payload' => $payload,
		);
	}

	/**
	 * Index of a group: path → [size, mtime, hash, data offset, stored length, method].
	 *
	 * @param string $group Group.
	 * @return array<string, array<mixed>>
	 */
	private static function index( string $group ): array {
		$data = Storage::read_json( self::STATE_DIR, self::INDEX . $group );

		return is_array( $data['map'] ?? null ) ? $data['map'] : array();
	}

	/**
	 * Group from request data.
	 *
	 * @param array<string, mixed> $data Data.
	 * @throws \UnexpectedValueException When it is unknown.
	 */
	private static function group( array $data ): string {
		$group = is_string( $data['group'] ?? null ) ? $data['group'] : '';

		if ( ! in_array( $group, Groups::ALL, true ) ) {
			throw new \UnexpectedValueException( 'Unknown file group.' );
		}

		return $group;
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
}
