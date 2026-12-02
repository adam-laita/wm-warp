<?php
/**
 * Turning an uploaded SQL file into a package.
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Package;

use WM\Warp\Database\CreateRewriter;
use WM\Warp\Database\DatabaseError;
use WM\Warp\Database\Db;
use WM\Warp\Database\RowCodec;
use WM\Warp\Database\Schema;
use WM\Warp\Database\TableInfo;
use WM\Warp\Database\TableNames;
use WM\Warp\Migration\Runner;
use WM\Warp\Support\Storage;

/**
 * Imports a plain SQL file (6.3) by turning it into a Warp package first; the import then runs as
 * for any package: table choice, find & replace, temporary tables, swap, Confirm and Undo.
 *
 * Steps, each a few seconds long (the browser repeats them):
 * 0. extract — for a complete backup (a ZIP whose manifest names its database, 9.11), the .sql.gz is
 *    copied out of the ZIP; the new package then reads its files from that ZIP (files_package), and the
 *    ZIP stays until the package is deleted;
 * 1. unpack — a .sql.gz file is unpacked next to it;
 * 2. scan — every statement is checked (SqlPolicy) and nothing from the file is executed as it is:
 *    every CREATE TABLE is created under Warp's own name (wmws_…) only to learn its exact structure
 *    from this database, later ALTER TABLE (phpMyAdmin adds keys at the end) changes that copy,
 *    the rows are counted and the address of the site is read from the options table;
 * 3. describe — the structures go into a new package (PackageWriter, as in an export);
 * 4. rows — the rows are read from the file again and written into the package in Warp's format;
 * 5. close — the package is finished and the SQL file deleted.
 */
final class SqlConverter {

	private const STATE_DIR  = 'runs';
	private const STATE_NAME = 'sql-convert';

	private const STEP_SECONDS = 5.0;
	private const CHUNK_BYTES  = 2 * 1048576;
	private const UNPACK_BLOCK = 4 * 1048576;

	private const CHARSETS = array( 'utf8', 'utf8mb3', 'utf8mb4', 'binary' );

	/**
	 * Extensions of an uploaded SQL file.
	 */
	public const SQL = '.sql';
	public const GZ  = '.sql.gz';

	/**
	 * Works on the conversion of an uploaded SQL file for a few seconds.
	 *
	 * @param string $id   ID of the uploaded file (Packages).
	 * @param string $name Original file name, for the package.
	 * @return array{done: bool, percent: int, text: string, package: string}
	 * @throws \RuntimeException When the file cannot be imported (the file is deleted).
	 */
	public static function step( string $id, string $name = '' ): array {
		$state = self::state();

		if ( null === $state || ( $state['id'] ?? '' ) !== $id ) {
			$state = self::start( $id, $name );
		}

		$deadline = microtime( true ) + self::STEP_SECONDS;

		try {
			$state = match ( (string) $state['phase'] ) {
				'extract'  => self::extract( $state, $deadline ),
				'unpack'   => self::unpack( $state, $deadline ),
				'scan'     => self::scan( $state, $deadline ),
				'describe' => self::describe( $state, $deadline ),
				'rows'     => self::rows( $state, $deadline ),
				default    => self::close( $state ),
			};
		} catch ( \Throwable $error ) {
			self::abort( $id );

			throw new \RuntimeException( self::message( $error ), 0, $error );
		}

		if ( 'done' === $state['phase'] ) {
			Storage::delete_json( self::STATE_DIR, self::STATE_NAME );
		} else {
			self::save( $state );
		}

		return array(
			'done'    => 'done' === $state['phase'],
			'percent' => self::percent( $state ),
			'text'    => self::text( $state ),
			'package' => (string) ( $state['package'] ?? '' ),
		);
	}

	/**
	 * Discards an unfinished conversion: the copies of tables, the unfinished package (a finished one
	 * stays; another transfer cannot run, start() refuses it) and, when given, the uploaded file.
	 *
	 * @param string $id ID of the uploaded file to delete too; empty = keep it.
	 */
	public static function abort( string $id = '' ): void {
		self::drop_probes();
		PackageWriter::abort();

		if ( '' !== $id ) {
			Packages::delete( $id );
		}

		Storage::delete_json( self::STATE_DIR, self::STATE_NAME );
	}

	/**
	 * Starts the conversion of an uploaded file.
	 *
	 * @param string $id   ID of the uploaded file.
	 * @param string $name Original file name.
	 * @return array<string, mixed> State.
	 * @throws \RuntimeException When the file is missing or another transfer runs.
	 */
	private static function start( string $id, string $name ): array {
		$run = Runner::current();

		if ( null !== $run && Runner::RUNNING === $run['status'] && time() - (int) $run['updated'] < 120 ) {
			throw new \RuntimeException( __( 'Another migration is running on this site. Wait until it ends or cancel it.', 'wm-warp' ) );
		}

		$gz       = is_file( Packages::path( $id, self::GZ ) );
		$sql      = Packages::path( $id, self::SQL );
		$complete = ! $gz && ! is_file( $sql ) ? self::complete( $id ) : null;

		if ( ! $gz && ! is_file( $sql ) && null === $complete ) {
			throw new \RuntimeException( __( 'The SQL file is no longer on the server. Upload it again.', 'wm-warp' ) );
		}

		self::abort();

		return array(
			'id'       => $id,
			'name'     => '' !== $name ? $name : 'database.sql',
			'phase'    => null !== $complete ? 'extract' : ( $gz ? 'unpack' : 'scan' ),
			'complete' => $complete,
			'copied'   => 0,
			'unpacked' => 0,
			'size'     => $gz ? 0 : (int) filesize( $sql ),
			'pos'      => 0,
			'values'   => false,
			'insert'   => null,
			'last'     => '',
			'zone_now' => '',
			'zone'     => null,
			'probes'   => 0,
			'tables'   => array(),
			'options'  => array(),
			'index'    => 0,
			'package'  => '',
			'run'      => bin2hex( random_bytes( 16 ) ),
			'cursor'   => null,
		);
	}

	/**
	 * The database of a complete backup in a package: where it lies in the ZIP and what the new package
	 * takes over from the backup (its description of the site and its files).
	 *
	 * @param string $id Package ID.
	 * @return array<string, mixed>|null Null when the package is not a complete backup.
	 * @throws \RuntimeException When the backup is damaged.
	 * @throws \UnexpectedValueException Inside, turned into the RuntimeException above.
	 */
	private static function complete( string $id ): ?array {
		if ( ! Packages::exists( $id ) ) {
			return null;
		}

		try {
			$manifest = Packages::manifest( $id );
			$database = is_array( $manifest['backup'] ?? null ) && is_array( $manifest['backup']['database'] ?? null ) ? $manifest['backup']['database'] : null;

			if ( null === $database || ! is_string( $database['entry'] ?? null ) ) {
				return null;
			}

			$reader  = new ZipReader( Packages::path( $id ) );
			$entries = $reader->entries();
			$entry   = $entries[ $database['entry'] ] ?? null;

			if ( null === $entry || ZipWriter::STORED !== $entry['method'] ) {
				throw new \UnexpectedValueException( 'The database is missing in the backup.' );
			}

			return array(
				'offset'   => $reader->data_offset( $entry ),
				'length'   => $entry['length'],
				'crc'      => $entry['crc'],
				'source'   => is_array( $manifest['source'] ?? null ) ? $manifest['source'] : array(),
				'files'    => PackageReader::files( $manifest ),
				'backup'   => $manifest['backup'],
				'created'  => (int) ( $manifest['created'] ?? time() ),
				'selected' => array_keys( PackageReader::files( $manifest ) ),
			);
		} catch ( \UnexpectedValueException $error ) {
			throw new \RuntimeException( __( 'The backup is damaged: its database cannot be read.', 'wm-warp' ), 0, $error );
		}
	}

	/**
	 * Copies the database of a complete backup out of its ZIP as a .sql.gz file.
	 *
	 * @param array<string, mixed> $state    State.
	 * @param float                $deadline End of the step.
	 * @return array<string, mixed>
	 * @throws \RuntimeException When the backup is damaged or the disk is full.
	 */
	private static function extract( array $state, float $deadline ): array {
		$complete = (array) $state['complete'];
		$target   = Packages::path( (string) $state['id'], self::GZ . '.part' );
		$length   = (int) $complete['length'];
		$done     = max( 0, (int) $state['copied'] );
		$reader   = new ZipReader( Packages::path( (string) $state['id'] ) );
		$out      = fopen( $target, 'c+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Local package file.

		if ( false === $out ) {
			throw new \RuntimeException( __( 'The folder wp-content/wm-warp is not writable.', 'wm-warp' ) );
		}

		try {
			// The step before may have written more than it saved.
			ftruncate( $out, $done );
			fseek( $out, $done );

			while ( $done < $length && microtime( true ) < $deadline ) {
				$block = $reader->range( (int) $complete['offset'] + $done, min( self::UNPACK_BLOCK, $length - $done ) );

				if ( fwrite( $out, $block ) !== strlen( $block ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Local package file.
					throw new \RuntimeException( __( 'The SQL file could not be unpacked; the disk may be full.', 'wm-warp' ) );
				}

				$done += strlen( $block );
			}
		} catch ( \UnexpectedValueException $error ) {
			throw new \RuntimeException( __( 'The backup is damaged: its database cannot be read.', 'wm-warp' ), 0, $error );
		} finally {
			fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Local package file.
		}

		$state['copied'] = $done;

		if ( $done < $length ) {
			return $state;
		}

		if ( hash_file( 'crc32b', $target ) !== sprintf( '%08x', (int) $complete['crc'] ) ) {
			throw new \RuntimeException( __( 'The backup is damaged: its database cannot be read.', 'wm-warp' ) );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Local package file.
		if ( ! rename( $target, Packages::path( (string) $state['id'], self::GZ ) ) ) {
			throw new \RuntimeException( __( 'The folder wp-content/wm-warp is not writable.', 'wm-warp' ) );
		}

		$state['phase'] = 'unpack';

		return $state;
	}

	/**
	 * Unpacks a .sql.gz file.
	 *
	 * @param array<string, mixed> $state    State.
	 * @param float                $deadline End of the step.
	 * @return array<string, mixed>
	 * @throws \RuntimeException When the file is damaged or the disk is full.
	 */
	private static function unpack( array $state, float $deadline ): array {
		$source = Packages::path( (string) $state['id'], self::GZ );
		$target = Packages::path( (string) $state['id'], self::SQL );
		$done   = (int) $state['unpacked'];

		if ( 0 === $done ) {
			self::check_space( $source );
		}

		$in  = gzopen( $source, 'rb' );
		$out = fopen( $target, 'c+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Local package file.

		if ( false === $in || false === $out ) {
			throw new \RuntimeException( __( 'The folder wp-content/wm-warp is not writable.', 'wm-warp' ) );
		}

		// The step before may have written more than it saved.
		$done = max( 0, $done );
		ftruncate( $out, $done );
		fseek( $out, $done );

		if ( $done > 0 && 0 !== gzseek( $in, $done ) ) {
			throw new \RuntimeException( __( 'The .gz file is damaged.', 'wm-warp' ) );
		}

		while ( ! gzeof( $in ) && microtime( true ) < $deadline ) {
			$block = gzread( $in, self::UNPACK_BLOCK );

			if ( false === $block ) {
				throw new \RuntimeException( __( 'The .gz file is damaged.', 'wm-warp' ) );
			}

			if ( '' === $block ) {
				break;
			}

			if ( fwrite( $out, $block ) !== strlen( $block ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Local package file.
				throw new \RuntimeException( __( 'The SQL file could not be unpacked; the disk may be full.', 'wm-warp' ) );
			}

			$done += strlen( $block );
		}

		$finished = gzeof( $in );
		gzclose( $in );
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Local package file.

		$state['unpacked'] = $done;

		if ( $finished ) {
			wp_delete_file( $source );
			$state['phase'] = 'scan';
			$state['size']  = $done;
		}

		return $state;
	}

	/**
	 * Refuses to unpack when the disk has not enough space for the SQL file and its import.
	 *
	 * @param string $source Path of the .gz file.
	 * @throws \RuntimeException When the space is short.
	 */
	private static function check_space( string $source ): void {
		$handle = fopen( $source, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Local package file.

		if ( false === $handle ) {
			return;
		}

		// The last 4 bytes of a gzip file are the unpacked size (modulo 4 GB).
		fseek( $handle, -4, SEEK_END );
		$tail = fread( $handle, 4 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Local package file.
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Local package file.

		$size = is_string( $tail ) && 4 === strlen( $tail ) ? (int) ( unpack( 'V', $tail )[1] ?? 0 ) : 0;
		$free = function_exists( 'disk_free_space' ) ? disk_free_space( Packages::dir() ) : false;

		if ( false !== $free && $size > 0 && $free < $size * 2 ) {
			throw new \RuntimeException(
				sprintf(
					/* translators: 1: size of the unpacked SQL file, 2: free space. */
					__( 'There is not enough free disk space on this server: the unpacked SQL file has %1$s and its import needs about as much again, only %2$s is free.', 'wm-warp' ),
					self::size( $size ),
					self::size( (int) $free )
				)
			);
		}
	}

	/**
	 * Checks the statements of the file, learns the structure of its tables and counts their rows.
	 *
	 * @param array<string, mixed> $state    State.
	 * @param float                $deadline End of the step.
	 * @return array<string, mixed>
	 * @throws \RuntimeException When the file contains something Warp does not import.
	 */
	private static function scan( array $state, float $deadline ): array {
		$handle = self::open( $state );
		$lexer  = new SqlLexer( $handle );
		$lexer->resume( (int) $state['pos'], true === $state['values'] );

		try {
			while ( microtime( true ) < $deadline ) {
				if ( true === $state['values'] ) {
					$state = self::count_rows( $state, $lexer, $deadline );
					continue;
				}

				$statement = $lexer->statement();

				if ( null === $statement ) {
					$state['phase'] = 'describe';
					break;
				}

				$state = self::sort( $state, $statement );
			}
		} finally {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Local package file.
		}

		$state['pos'] = $lexer->offset();

		return $state;
	}

	/**
	 * Handles one statement of the scan.
	 *
	 * @param array<string, mixed>                                                         $state     State.
	 * @param array{start: int, end: int, kind: string, text: string, words: list<string>} $statement Statement.
	 * @return array<string, mixed>
	 * @throws \RuntimeException When the statement is refused.
	 */
	private static function sort( array $state, array $statement ): array {
		$sorted = SqlPolicy::classify( $statement['words'], $statement['text'] );
		$last   = (string) $state['last'];

		$state['last'] = '';

		switch ( $sorted['action'] ) {
			case SqlPolicy::IGNORE:
				break;

			case SqlPolicy::CHARSET:
				if ( ! in_array( $sorted['value'], self::CHARSETS, true ) ) {
					/* translators: %s: name of a character set. */
					throw new \RuntimeException( sprintf( __( 'The SQL file is in the character set %s. Export it again in UTF-8 (utf8mb4).', 'wm-warp' ), $sorted['value'] ) );
				}
				break;

			case SqlPolicy::TIME_ZONE:
				$state['zone_now'] = self::zone( $sorted['value'] );
				break;

			case SqlPolicy::DROP:
				foreach ( $sorted['tables'] as $table ) {
					$state = self::forget( $state, $table );
				}
				break;

			case SqlPolicy::CREATE:
				$state = self::create( $state, $sorted['table'], $statement['text'] );
				break;

			case SqlPolicy::ALTER:
				$state = self::alter( $state, $sorted['table'], $sorted['value'], $statement['text'] );
				break;

			case SqlPolicy::INSERT:
				$index = self::find( $state, $sorted['table'] );

				if ( null === $index ) {
					/* translators: %s: table name. */
					throw new \RuntimeException( sprintf( __( 'The SQL file inserts rows into the table %s but does not create it. Export the structure of the tables together with the data.', 'wm-warp' ), $sorted['table'] ) );
				}

				$entry = $state['tables'][ $index ];

				// TIMESTAMP values are imported in the time zone of the file; one zone for all rows.
				if ( null === $state['zone'] ) {
					$state['zone'] = (string) $state['zone_now'];
				} elseif ( $state['zone'] !== $state['zone_now'] ) {
					throw new \RuntimeException( __( 'The SQL file changes the time zone between its rows. Export it again in one go.', 'wm-warp' ) );
				}

				// Statements of one table one after another make one part of the file.
				if ( $last === $sorted['table'] && array() !== $entry['segments'] ) {
					$segment = count( $entry['segments'] ) - 1;
				} else {
					$entry['segments'][] = array( $statement['start'], $statement['start'] );
					$segment             = count( $entry['segments'] ) - 1;
				}

				$state['tables'][ $index ] = $entry;
				$state['values']           = true;
				$state['insert']           = array(
					'table'   => $index,
					'segment' => $segment,
					'options' => self::option_columns( $entry, $sorted['columns'] ),
				);
				$state['last']             = $sorted['table'];
				break;

			default:
				throw new \RuntimeException(
					sprintf(
						/* translators: %s: beginning of an SQL statement. */
						__( 'The SQL file contains a statement that Warp does not import: %s. Warp imports only tables and their rows (CREATE TABLE and INSERT); views, triggers, procedures, users and other changes are refused.', 'wm-warp' ),
						SqlPolicy::excerpt( $statement['text'] )
					)
				);
		}

		return $state;
	}

	/**
	 * Counts the rows of the current INSERT (and reads the address of the site from the options).
	 *
	 * @param array<string, mixed> $state    State.
	 * @param SqlLexer             $lexer    Reader.
	 * @param float                $deadline End of the step.
	 * @return array<string, mixed>
	 */
	private static function count_rows( array $state, SqlLexer $lexer, float $deadline ): array {
		$insert  = (array) $state['insert'];
		$index   = (int) $insert['table'];
		$options = is_array( $insert['options'] ?? null ) ? $insert['options'] : null;
		$rows    = 0;
		$check   = 0;

		while ( true ) {
			$row = $lexer->tuple();

			if ( null === $row ) {
				break;
			}

			++$rows;

			if ( null !== $options && in_array( $row[ $options[0] ] ?? null, array( 'home', 'siteurl' ), true ) ) {
				$state['options'][ (string) $state['tables'][ $index ]['name'] ][ (string) $row[ $options[0] ] ] = (string) ( $row[ $options[1] ] ?? '' );
			}

			++$check;

			if ( ! $lexer->in_values() || ( 0 === $check % 1000 && microtime( true ) >= $deadline ) ) {
				break;
			}
		}

		$state['tables'][ $index ]['rows']                                   += $rows;
		$state['tables'][ $index ]['segments'][ (int) $insert['segment'] ][1] = $lexer->offset();

		if ( ! $lexer->in_values() ) {
			$state['values'] = false;
			$state['insert'] = null;
		}

		return $state;
	}

	/**
	 * Positions of option_name and option_value in the rows of an INSERT into an options table.
	 *
	 * @param array<string, mixed> $entry   Table.
	 * @param string[]|null        $columns Columns listed in the INSERT; null = all in table order.
	 * @phpstan-param list<string>|null $columns
	 * @return array{0: int, 1: int}|null
	 */
	private static function option_columns( array $entry, ?array $columns ): ?array {
		if ( ! str_ends_with( (string) $entry['name'], 'options' ) ) {
			return null;
		}

		$columns ??= array_values( array_map( 'strval', (array) $entry['columns'] ) );
		$name      = array_search( 'option_name', $columns, true );
		$value     = array_search( 'option_value', $columns, true );

		return false === $name || false === $value ? null : array( (int) $name, (int) $value );
	}

	/**
	 * Creates the copy of a table that tells its exact structure.
	 *
	 * @param array<string, mixed> $state State.
	 * @param string               $table Table name.
	 * @param string               $text  CREATE TABLE.
	 * @return array<string, mixed>
	 * @throws \RuntimeException When the statement does not create a table.
	 */
	private static function create( array $state, string $table, string $text ): array {
		if ( null !== self::find( $state, $table ) ) {
			if ( 1 === preg_match( '/^CREATE\s+TABLE\s+IF\s+NOT\s+EXISTS\b/i', $text ) ) {
				return $state;
			}

			$state = self::forget( $state, $table );
		}

		$state['probes'] = (int) $state['probes'] + 1;
		$probe           = TableNames::SCAN_PREFIX . $state['probes'];
		$head            = '/^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?(?:`(?:[^`]|``)+`|[A-Za-z0-9_$]+)(?:\s*\.\s*(?:`(?:[^`]|``)+`|[A-Za-z0-9_$]+))?/i';
		$text            = (string) preg_replace( $head, 'CREATE TABLE `' . $probe . '`', SqlPolicy::repair_create( $text ), 1 );
		$rewritten       = CreateRewriter::rewrite( $text, $probe, Db::is_mariadb(), array( Db::class, 'has_collation' ), '', '' );

		if ( ! str_starts_with( $rewritten['create'], 'CREATE TABLE `' . $probe . '`' ) ) {
			throw new \RuntimeException( __( 'A CREATE TABLE statement of the SQL file could not be read.', 'wm-warp' ) );
		}

		self::without_checks( static fn() => Db::query( $rewritten['create'] ) );

		$columns = array_map( static fn( array $row ): string => (string) $row[0], Db::rows( 'SHOW COLUMNS FROM ' . Db::ident( $probe ) ) );

		$state['tables'][] = array(
			'name'         => $table,
			'probe'        => $probe,
			'columns'      => $columns,
			'foreign_keys' => $rewritten['foreign_keys'],
			'rows'         => 0,
			'segments'     => array(),
			'info'         => null,
		);

		return $state;
	}

	/**
	 * Applies an ALTER TABLE to the copy of the table (phpMyAdmin adds keys and AUTO_INCREMENT at the end).
	 *
	 * @param array<string, mixed> $state State.
	 * @param string               $table Table name.
	 * @param string               $specs Changes.
	 * @param string               $text  Whole statement, for a message.
	 * @return array<string, mixed>
	 * @throws \RuntimeException When the table is unknown or the change is refused.
	 */
	private static function alter( array $state, string $table, string $specs, string $text ): array {
		$index  = self::find( $state, $table );
		$sorted = SqlPolicy::alter_specs( $specs );

		if ( null === $index || '' !== $sorted['refused'] ) {
			throw new \RuntimeException(
				sprintf(
					/* translators: %s: beginning of an SQL statement. */
					__( 'The SQL file contains a statement that Warp does not import: %s. Warp imports only tables and their rows (CREATE TABLE and INSERT); views, triggers, procedures, users and other changes are refused.', 'wm-warp' ),
					SqlPolicy::excerpt( $text )
				)
			);
		}

		if ( array() !== $sorted['apply'] ) {
			$probe = (string) $state['tables'][ $index ]['probe'];
			self::without_checks( static fn() => Db::query( 'ALTER TABLE ' . Db::ident( $probe ) . ' ' . implode( ', ', $sorted['apply'] ) ) );
			$state['tables'][ $index ]['columns'] = array_map( static fn( array $row ): string => (string) $row[0], Db::rows( 'SHOW COLUMNS FROM ' . Db::ident( $probe ) ) );
		}

		$state['tables'][ $index ]['foreign_keys'] = array_merge( (array) $state['tables'][ $index ]['foreign_keys'], $sorted['foreign_keys'] );

		return $state;
	}

	/**
	 * Forgets a table (DROP TABLE, or a second CREATE TABLE of the same name).
	 *
	 * @param array<string, mixed> $state State.
	 * @param string               $table Table name.
	 * @return array<string, mixed>
	 */
	private static function forget( array $state, string $table ): array {
		$index = self::find( $state, $table );

		if ( null !== $index ) {
			Db::query( 'DROP TABLE IF EXISTS ' . Db::ident( (string) $state['tables'][ $index ]['probe'] ) );
			array_splice( $state['tables'], $index, 1 );
			unset( $state['options'][ $table ] );
		}

		return $state;
	}

	/**
	 * Position of a table in the state.
	 *
	 * @param array<string, mixed> $state State.
	 * @param string               $table Table name.
	 */
	private static function find( array $state, string $table ): ?int {
		foreach ( (array) $state['tables'] as $index => $entry ) {
			if ( $table === $entry['name'] ) {
				return (int) $index;
			}
		}

		return null;
	}

	/**
	 * Describes the tables and starts the package.
	 *
	 * @param array<string, mixed> $state    State.
	 * @param float                $deadline End of the step.
	 * @return array<string, mixed>
	 * @throws \RuntimeException When the file has no tables.
	 */
	private static function describe( array $state, float $deadline ): array {
		if ( array() === $state['tables'] ) {
			throw new \RuntimeException( __( 'The SQL file contains no tables.', 'wm-warp' ) );
		}

		$count = count( $state['tables'] );

		while ( (int) $state['index'] < $count && microtime( true ) < $deadline ) {
			$index = (int) $state['index'];
			$entry = $state['tables'][ $index ];
			$probe = (string) $entry['probe'];
			$info  = Schema::describe( $probe );
			$bytes = 0;

			foreach ( (array) $entry['segments'] as $segment ) {
				$bytes += (int) $segment[1] - (int) $segment[0];
			}

			$create = (string) ( Db::rows( 'SHOW CREATE TABLE ' . Db::ident( $probe ) )[0][1] ?? '' );
			$create = self::with_foreign_keys( (string) preg_replace( '/^CREATE TABLE `[^`]+`/', 'CREATE TABLE ' . Db::ident( (string) $entry['name'] ), $create, 1 ), array_values( array_map( 'strval', (array) $entry['foreign_keys'] ) ) );

			$state['tables'][ $index ]['info'] = ( new TableInfo( (string) $entry['name'], $create, $info->columns, $info->key, (int) $entry['rows'], $bytes ) )->to_array();
			Db::query( 'DROP TABLE IF EXISTS ' . Db::ident( $probe ) );
			$state['index'] = $index + 1;
		}

		if ( (int) $state['index'] < $count ) {
			return $state;
		}

		[ $prefix, $home, $siteurl ] = self::site( $state );
		$host                        = '' !== $home ? (string) wp_parse_url( $home, PHP_URL_HOST ) : '';
		$complete                    = is_array( $state['complete'] ?? null ) ? $state['complete'] : null;

		$source = array(
			'name'    => '' !== $host ? $host : (string) $state['name'],
			'home'    => $home,
			'siteurl' => $siteurl,
			'path'    => '',
			'prefix'  => $prefix,
			'wp'      => '',
			'php'     => '',
			'db'      => '',
			'origin'  => 'sql',
			'file'    => (string) $state['name'],
		);
		$extra  = array();

		// A complete backup: the description of the site from the backup, the files from its ZIP.
		if ( null !== $complete ) {
			$source = array( 'origin' => 'backup' ) + (array) $complete['source'] + $source;
			$extra  = array(
				'files'         => (object) (array) $complete['files'],
				'files_package' => (string) $state['id'],
				'backup'        => (array) $complete['backup'],
				// The form shows when the backup was made, not when it was converted.
				'created'       => (int) $complete['created'],
			);
		}

		// Time zone of the TIMESTAMP values (SET time_zone of the file); empty = that of this server.
		$source['time_zone'] = (string) ( $state['zone'] ?? '' );

		$state['package'] = PackageWriter::start(
			(string) $state['run'],
			$source,
			array(
				'database' => true,
				'mode'     => Schema::MODE_ALL,
				'selected' => array(),
				'rules'    => array(),
				'files'    => null !== $complete ? (array) $complete['selected'] : array(),
			),
			$extra
		);

		PackageWriter::handle(
			'db/begin',
			array(
				'run_id' => $state['run'],
				'tables' => array_map( static fn( array $entry ): array => (array) $entry['info'], (array) $state['tables'] ),
			),
			''
		);

		$state['phase']  = 'rows';
		$state['cursor'] = self::cursor( $state, 0 );

		return $state;
	}

	/**
	 * Checks the time zone of SET time_zone in the file.
	 *
	 * @param string $value Value from the file.
	 * @return string The zone; empty for SYSTEM (that of this server).
	 * @throws \RuntimeException When this database does not know the zone.
	 */
	private static function zone( string $value ): string {
		if ( 'SYSTEM' === strtoupper( $value ) ) {
			return '';
		}

		// An offset (+00:00) or a named zone, which needs the time zone tables of the database.
		$known = 1 === preg_match( '#^[A-Za-z0-9_/:+-]{1,64}$#', $value )
			&& null !== Db::value( "SELECT CONVERT_TZ('2000-01-01 00:00:00', '+00:00', " . Db::quote( $value ) . ')' );

		if ( ! $known ) {
			/* translators: %s: name of a time zone. */
			throw new \RuntimeException( sprintf( __( 'The SQL file uses the time zone %s, which this database does not know. Export it again with the time zone +00:00 (UTC).', 'wm-warp' ), $value ) );
		}

		return $value;
	}

	/**
	 * Table prefix and address of the site in the file: from the options table with home and siteurl
	 * (the shortest name, the main site of a multisite).
	 *
	 * @param array<string, mixed> $state State.
	 * @return array{0: string, 1: string, 2: string}
	 */
	private static function site( array $state ): array {
		$names = array();

		foreach ( (array) $state['tables'] as $entry ) {
			if ( str_ends_with( (string) $entry['name'], 'options' ) ) {
				$names[] = (string) $entry['name'];
			}
		}

		$found = array_values( array_filter( $names, static fn( string $name ): bool => isset( $state['options'][ $name ] ) ) );
		$pool  = array() !== $found ? $found : $names;

		usort( $pool, static fn( string $a, string $b ): int => strlen( $a ) <=> strlen( $b ) );

		$table   = $pool[0] ?? '';
		$options = is_array( $state['options'][ $table ] ?? null ) ? $state['options'][ $table ] : array();
		$siteurl = untrailingslashit( (string) ( $options['siteurl'] ?? '' ) );
		$home    = untrailingslashit( (string) ( $options['home'] ?? '' ) );

		return array( '' === $table ? '' : substr( $table, 0, -strlen( 'options' ) ), '' !== $home ? $home : $siteurl, $siteurl );
	}

	/**
	 * Adds foreign keys to a CREATE TABLE before its closing parenthesis.
	 *
	 * @param string   $create  CREATE TABLE.
	 * @param string[] $clauses Clauses "CONSTRAINT `name` FOREIGN KEY …".
	 * @phpstan-param list<string> $clauses
	 */
	private static function with_foreign_keys( string $create, array $clauses ): string {
		if ( array() === $clauses ) {
			return $create;
		}

		$lines = explode( "\n", $create );

		$last = count( $lines ) - 1;

		for ( $i = $last; $i > 0; $i-- ) {
			if ( str_starts_with( ltrim( $lines[ $i ] ), ')' ) ) {
				$added = array_map( static fn( string $clause ): string => '  ' . $clause, $clauses );
				array_splice( $lines, $i, 0, $added );
				$end = $i + count( $added ) - 1;
				for ( $j = $i - 1; $j < $end; $j++ ) {
					$lines[ $j ] = rtrim( $lines[ $j ], ',' ) . ',';
				}
				break;
			}
		}

		return implode( "\n", $lines );
	}

	/**
	 * Position for reading the rows of a table from its first part.
	 *
	 * @param array<string, mixed> $state State.
	 * @param int                  $table Position of the table.
	 * @return array<string, mixed>
	 */
	private static function cursor( array $state, int $table ): array {
		return array(
			'table'   => $table,
			'segment' => 0,
			'pos'     => (int) ( $state['tables'][ $table ]['segments'][0][0] ?? 0 ),
			'values'  => false,
			'map'     => null,
			'seq'     => 0,
		);
	}

	/**
	 * Reads rows from the file and writes them into the package.
	 *
	 * @param array<string, mixed> $state    State.
	 * @param float                $deadline End of the step.
	 * @return array<string, mixed>
	 */
	private static function rows( array $state, float $deadline ): array {
		$handle = self::open( $state );
		$lexer  = new SqlLexer( $handle );
		$cursor = (array) $state['cursor'];
		$jump   = true;
		$rows   = array();
		$size   = 0;
		$tables = array();

		try {
			while ( true ) {
				$index = (int) $cursor['table'];
				$entry = $state['tables'][ $index ] ?? null;

				if ( null === $entry ) {
					$state['phase'] = 'close';
					break;
				}

				if ( ! isset( $tables[ $index ] ) ) {
					$table            = TableInfo::from_array( $entry['info'] );
					$tables[ $index ] = array( $table, array_column( $table->data_columns(), 'kind' ) );
				}

				[ $info, $kinds ] = $tables[ $index ];
				$segments         = (array) $entry['segments'];
				$segment          = $segments[ (int) $cursor['segment'] ] ?? null;
				$full             = $size >= self::CHUNK_BYTES || microtime( true ) >= $deadline;

				// A chunk belongs to one table: it is written when it is full, at the end of the step and of the table.
				if ( array() !== $rows && ( $full || null === $segment ) ) {
					$cursor['seq'] = (int) $cursor['seq'] + 1;
					self::write( $state, $info, (int) $cursor['seq'], $rows );
					$rows          = array();
					$size          = 0;
					$cursor['pos'] = $lexer->offset();

					$state['cursor'] = $cursor;
					self::save( $state );
				}

				if ( microtime( true ) >= $deadline ) {
					break;
				}

				if ( null === $segment ) {
					$cursor = self::cursor( $state, $index + 1 );
					$jump   = true;
					continue;
				}

				if ( $jump ) {
					$lexer->resume( (int) $cursor['pos'], true === $cursor['values'] );
					$jump = false;
				}

				if ( true === $cursor['values'] ) {
					$row = $lexer->tuple();

					if ( null !== $row ) {
						$values = array();
						foreach ( (array) $cursor['map'] as $position => $column ) {
							$values[] = self::value( $row[ (int) $column ] ?? null, (string) ( $kinds[ $position ] ?? '' ) );
						}
						$rows[] = $values;
						$size  += 4 * count( $values ) + array_sum( array_map( static fn( ?string $value ): int => null === $value ? 0 : strlen( $value ), $values ) );
					}

					$cursor['values'] = $lexer->in_values();
					$cursor['pos']    = $lexer->offset();
					continue;
				}

				$statement = $lexer->statement();

				if ( null === $statement || $statement['start'] >= (int) $segment[1] ) {
					$cursor['segment'] = (int) $cursor['segment'] + 1;
					$cursor['pos']     = (int) ( $segments[ (int) $cursor['segment'] ][0] ?? 0 );
					$cursor['values']  = false;
					$jump              = true;
					continue;
				}

				$sorted = SqlPolicy::classify( $statement['words'], $statement['text'] );

				if ( SqlPolicy::INSERT === $sorted['action'] && $sorted['table'] === $info->name ) {
					$cursor['map']    = self::map( $info, $sorted['columns'] ?? array_values( array_map( 'strval', (array) $entry['columns'] ) ) );
					$cursor['values'] = $lexer->in_values();
				}

				$cursor['pos'] = $lexer->offset();
			}
		} finally {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Local package file.
		}

		$state['cursor'] = $cursor;

		return $state;
	}

	/**
	 * Positions of the data columns of a table in the rows of an INSERT.
	 *
	 * @param TableInfo $info    Table.
	 * @param string[]  $columns Columns of the INSERT.
	 * @phpstan-param list<string> $columns
	 * @return list<int>
	 * @throws \RuntimeException When the INSERT does not list all data columns.
	 */
	private static function map( TableInfo $info, array $columns ): array {
		$map = array();

		foreach ( $info->data_column_names() as $name ) {
			$position = array_search( $name, $columns, true );

			if ( false === $position ) {
				/* translators: 1: table name, 2: column name. */
				throw new \RuntimeException( sprintf( __( 'The rows of the table %1$s in the SQL file have no value of the column %2$s. Export the data with complete INSERT statements.', 'wm-warp' ), $info->name, $name ) );
			}

			$map[] = (int) $position;
		}

		return $map;
	}

	/**
	 * Value as the database would return it. A BIT column written as bytes becomes a decimal number.
	 *
	 * @param string|null $value Value read from the file.
	 * @param string      $kind  Kind of the column.
	 */
	private static function value( ?string $value, string $kind ): ?string {
		if ( null === $value || TableInfo::BIT !== $kind || ctype_digit( $value ) || '' === $value || strlen( $value ) > 7 ) {
			return $value;
		}

		return (string) hexdec( bin2hex( $value ) );
	}

	/**
	 * Writes a chunk of rows into the package.
	 *
	 * @param array<string, mixed>    $state State.
	 * @param TableInfo               $info  Table.
	 * @param int                     $seq   Number of the chunk within the table.
	 * @param list<list<string|null>> $rows  Rows.
	 */
	private static function write( array $state, TableInfo $info, int $seq, array $rows ): void {
		$bytes = RowCodec::encode( $rows );

		PackageWriter::handle(
			'db/import',
			array(
				'run_id' => $state['run'],
				'parts'  => array(
					array(
						'table'   => $info->name,
						'columns' => $info->data_column_names(),
						'seq'     => $seq,
						'length'  => strlen( $bytes ),
						'rows'    => count( $rows ),
					),
				),
			),
			$bytes
		);
	}

	/**
	 * Finishes the package and deletes the SQL file.
	 *
	 * @param array<string, mixed> $state State.
	 * @return array<string, mixed>
	 */
	private static function close( array $state ): array {
		$expected = array();
		foreach ( (array) $state['tables'] as $entry ) {
			$expected[ (string) $entry['name'] ] = (int) $entry['rows'];
		}

		PackageWriter::handle(
			'db/finish',
			array(
				'run_id'   => $state['run'],
				'expected' => $expected,
			),
			''
		);
		PackageWriter::handle( 'package/close', array( 'run_id' => $state['run'] ), '' );
		PackageWriter::abort(); // Only forgets the state: the closed package stays.

		// The ZIP of a complete backup stays: the new package reads its files from it.
		if ( is_array( $state['complete'] ?? null ) ) {
			Packages::delete_sql( (string) $state['id'] );
		} else {
			Packages::delete( (string) $state['id'] );
		}
		$state['phase'] = 'done';

		return $state;
	}

	/**
	 * Opens the SQL file.
	 *
	 * @param array<string, mixed> $state State.
	 * @return resource
	 * @throws \RuntimeException When it is missing.
	 */
	private static function open( array $state ) {
		$handle = fopen( Packages::path( (string) $state['id'], self::SQL ), 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Local package file.

		if ( false === $handle ) {
			throw new \RuntimeException( __( 'The SQL file is no longer on the server. Upload it again.', 'wm-warp' ) );
		}

		return $handle;
	}

	/**
	 * Runs a statement without foreign key checks (a key may point to a table created later).
	 *
	 * @param callable $callback Statement.
	 */
	private static function without_checks( callable $callback ): void {
		Db::query( 'SET SESSION foreign_key_checks = 0' );

		try {
			$callback();
		} finally {
			Db::query( 'SET SESSION foreign_key_checks = 1' );
		}
	}

	/**
	 * Drops the copies of tables of an unfinished conversion.
	 */
	private static function drop_probes(): void {
		try {
			$rows = Db::rows(
				'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ' . Db::quote( Db::database() )
				. " AND TABLE_NAME LIKE 'wmws\\\\_%'"
			);

			if ( array() !== $rows ) {
				self::without_checks( static fn() => Db::query( 'DROP TABLE IF EXISTS ' . implode( ', ', array_map( static fn( array $row ): string => Db::ident( (string) $row[0] ), $rows ) ) ) );
			}
		} catch ( \Throwable $error ) {
			unset( $error );
		}
	}

	/**
	 * How far the conversion got.
	 *
	 * @param array<string, mixed> $state State.
	 */
	private static function percent( array $state ): int {
		$size = max( 1, (int) $state['size'] );

		return match ( (string) $state['phase'] ) {
			'scan'     => (int) floor( 45 * (int) $state['pos'] / $size ),
			'describe' => 45,
			'rows'     => 50 + (int) floor( 49 * (int) ( $state['cursor']['pos'] ?? 0 ) / $size ),
			'close',
			'done'     => 100,
			default    => 0,
		};
	}

	/**
	 * What the conversion does now, for people.
	 *
	 * @param array<string, mixed> $state State.
	 */
	private static function text( array $state ): string {
		return match ( (string) $state['phase'] ) {
			/* translators: %s: size of the copied part. */
			'extract' => sprintf( __( 'Taking the database out of the backup: %s', 'wm-warp' ), self::size( (int) $state['copied'] ) ),
			/* translators: %s: size of the unpacked part. */
			'unpack' => sprintf( __( 'Unpacking the SQL file: %s', 'wm-warp' ), self::size( (int) $state['unpacked'] ) ),
			'scan',
			/* translators: %s: percentage. */
			'describe' => sprintf( __( 'Checking the SQL file: %s', 'wm-warp' ), self::percent( $state ) . ' %' ),
			'done'   => __( 'The SQL file is ready for the import.', 'wm-warp' ),
			/* translators: %s: percentage. */
			default  => sprintf( __( 'Preparing the rows for the import: %s', 'wm-warp' ), self::percent( $state ) . ' %' ),
		};
	}

	/**
	 * Message of an error for people.
	 *
	 * @param \Throwable $error Error.
	 */
	private static function message( \Throwable $error ): string {
		if ( $error instanceof \UnexpectedValueException ) {
			/* translators: %s: technical description of the problem. */
			return sprintf( __( 'The SQL file cannot be read: %s', 'wm-warp' ), $error->getMessage() );
		}

		if ( $error instanceof DatabaseError ) {
			/* translators: %s: error reported by the database. */
			return sprintf( __( 'The database refused a statement: %s', 'wm-warp' ), $error->getMessage() );
		}

		return $error->getMessage();
	}

	/**
	 * Data size as plain text.
	 *
	 * @param int $bytes Bytes.
	 */
	private static function size( int $bytes ): string {
		return html_entity_decode( (string) size_format( $bytes, 1 ), ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * State of the current conversion.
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
