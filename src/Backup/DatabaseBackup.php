<?php
/**
 * Backup of the database into an SQL file.
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Backup;

use WM\Warp\Database\Db;
use WM\Warp\Database\Exporter;
use WM\Warp\Database\Schema;
use WM\Warp\Database\TableInfo;
use WM\Warp\Migration\Runner;
use WM\Warp\Support\Log;
use WM\Warp\Support\Storage;
use const WM\Warp\VERSION;

/**
 * Writes the chosen tables into "<id>.sql" or "<id>.sql.gz" in steps of a few seconds (the browser
 * repeats them), so the size of the database is not limited by the time limit of PHP (9.3).
 *
 * Every table is read in chunks by its key, as in a migration; TIMESTAMP values in UTC. The backup is
 * a faithful copy: nothing is left out except Warp's own options (connections with their secrets),
 * which never leave the site. A compressed backup is appended as a new gzip member in every step;
 * gzip, zcat, phpMyAdmin and PHP read such a file as one stream.
 *
 * A complete backup (FileBackup) runs a database backup as its first phase ("embedded"): it gets the
 * ID of the complete backup, ends as "<id>.sql.gz" without its own manifest, history entry or log
 * record, and the complete backup puts it into its ZIP.
 */
final class DatabaseBackup {

	private const STATE_DIR  = 'runs';
	private const STATE_NAME = 'backup';

	private const STEP_SECONDS = 5.0;
	private const CHUNK_BYTES  = 2 * 1048576;
	private const STALE        = 120;

	/**
	 * State of the running backup, null when none runs.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function current(): ?array {
		$state = Storage::read_json( self::STATE_DIR, self::STATE_NAME );

		return null !== $state && Backups::is_id( (string) ( $state['id'] ?? '' ) ) ? $state : null;
	}

	/**
	 * Whether a backup runs right now (it was active within the last two minutes).
	 */
	public static function running(): bool {
		$state = self::current();

		return null !== $state && time() - (int) ( $state['updated'] ?? 0 ) < self::STALE;
	}

	/**
	 * Starts a backup.
	 *
	 * @param string   $mode       Schema::MODE_ALL, Schema::MODE_PREFIX or Schema::MODE_SELECTED.
	 * @param string[] $selected   Chosen tables for Schema::MODE_SELECTED.
	 * @phpstan-param list<string> $selected
	 * @param bool     $compressed Whether to write .sql.gz.
	 * @param string   $note       Note of the user.
	 * @param string   $by         Who started it (user login, "WP-CLI").
	 * @param string   $embed_id   ID of the complete backup this one is part of; empty for a database backup.
	 * @return array{done: bool, percent: int, text: string, path?: string, tables?: int, rows?: int}
	 * @throws \RuntimeException When the backup cannot start.
	 */
	public static function start( string $mode, array $selected, bool $compressed, string $note, string $by, string $embed_id = '' ): array {
		global $wpdb;

		if ( self::running() || ( '' === $embed_id && FileBackup::running() ) ) {
			throw new \RuntimeException( __( 'Another backup is running on this site. Wait until it ends or cancel it.', 'wm-warp' ) );
		}

		$run = Runner::current();

		if ( null !== $run && Runner::RUNNING === $run['status'] && time() - (int) $run['updated'] < self::STALE ) {
			throw new \RuntimeException( __( 'A migration is running on this site. Wait until it ends or cancel it.', 'wm-warp' ) );
		}

		if ( $compressed && ! function_exists( 'gzopen' ) ) {
			throw new \RuntimeException( __( 'PHP on this server cannot compress files (zlib is missing). Back up without compression.', 'wm-warp' ) );
		}

		self::discard();

		$mode   = in_array( $mode, array( Schema::MODE_ALL, Schema::MODE_PREFIX, Schema::MODE_SELECTED ), true ) ? $mode : Schema::MODE_ALL;
		$tables = Schema::choose( $mode, $selected, (string) $wpdb->base_prefix );

		if ( array() === $tables ) {
			throw new \RuntimeException( __( 'Choose at least one table.', 'wm-warp' ) );
		}

		$dir  = Backups::dir();
		$free = function_exists( 'disk_free_space' ) ? disk_free_space( $dir ) : false;
		$need = array_sum( array_map( static fn( array $table ): int => $table['bytes'], array_filter( Schema::tables(), static fn( array $table ): bool => in_array( $table['name'], $tables, true ) ) ) );

		if ( false !== $free && $free < ( $compressed ? $need / 3 : $need ) ) {
			/* translators: 1: estimated size of the backup, 2: free space. */
			throw new \RuntimeException( sprintf( __( 'There is not enough free disk space on this server: the backup needs about %1$s, only %2$s is free.', 'wm-warp' ), self::size( (int) ( $compressed ? $need / 3 : $need ) ), self::size( (int) $free ) ) );
		}

		$id    = Backups::is_id( $embed_id ) ? $embed_id : Backups::new_id();
		$state = array(
			'id'         => $id,
			'embedded'   => '' !== $embed_id,
			'dir'        => $dir,
			'mode'       => $mode,
			'tables'     => $tables,
			'index'      => 0,
			'table'      => null,
			'cursor'     => array(),
			'rows'       => 0,
			'table_rows' => 0,
			'done_bytes' => 0,
			'need'       => $need,
			'compressed' => $compressed,
			'note'       => $note,
			'by'         => $by,
			'created'    => time(),
			'updated'    => time(),
			'phase'      => 'header',
			'offset'     => 0,
		);

		self::save( $state );

		return self::step();
	}

	/**
	 * Works on the running backup for a few seconds.
	 *
	 * @return array{done: bool, percent: int, text: string, id?: string, size?: int, path?: string, tables?: int, rows?: int}
	 * @throws \RuntimeException When the backup failed (it is removed and written into the history).
	 */
	public static function step(): array {
		$state = self::current();

		if ( null === $state ) {
			throw new \RuntimeException( __( 'No backup is running.', 'wm-warp' ) );
		}

		$deadline = microtime( true ) + self::STEP_SECONDS;

		try {
			$output = self::open( $state );

			try {
				while ( 'done' !== $state['phase'] && microtime( true ) < $deadline ) {
					$state = self::work( $state, $output );
				}
			} finally {
				self::close( $state, $output );
			}

			if ( 'done' === $state['phase'] ) {
				return self::finish( $state );
			}
		} catch ( \Throwable $error ) {
			self::fail( $state, $error );

			throw new \RuntimeException( self::message( $error ), 0, $error );
		}

		clearstatcache( true, self::part( $state ) );
		$state['offset']  = (int) filesize( self::part( $state ) );
		$state['updated'] = time();
		self::save( $state );

		return array(
			'done'    => false,
			'percent' => self::percent( $state ),
			'text'    => self::text( $state ),
		);
	}

	/**
	 * Cancels the running backup.
	 */
	public static function cancel(): void {
		$state = self::current();

		if ( null !== $state && empty( $state['embedded'] ) ) {
			$entry = self::entry( $state, Backups::CANCELLED, 0, __( 'Cancelled.', 'wm-warp' ) );
			Backups::add_history( $entry );
			Log::result( 'backup', 'cancelled', array( 'backup' => $entry ) );
		}

		self::discard();
	}

	/**
	 * Removes an unfinished backup with its state, without a history entry (the complete backup it
	 * belongs to failed or was cancelled).
	 */
	public static function discard(): void {
		$state = self::current();

		if ( null !== $state ) {
			$part = self::part( $state );

			if ( file_exists( $part ) ) {
				wp_delete_file( $part );
			}
		}

		Storage::delete_json( self::STATE_DIR, self::STATE_NAME );
	}

	/**
	 * One piece of work: the header, a chunk of a table, or the end.
	 *
	 * @param array<string, mixed> $state  State.
	 * @param resource             $output Open file.
	 * @return array<string, mixed>
	 */
	private static function work( array $state, $output ): array {
		global $wpdb;

		if ( 'header' === $state['phase'] ) {
			$about = array(
				'Site'      => home_url(),
				'Created'   => gmdate( 'Y-m-d H:i:s', (int) $state['created'] ) . ' UTC',
				'Server'    => (string) $wpdb->db_server_info(),
				'WordPress' => (string) get_bloginfo( 'version' ),
				'Warp'      => VERSION,
				'Tables'    => (string) count( (array) $state['tables'] ),
			);
			self::write( $state, $output, SqlDump::header( $about, (string) $wpdb->charset ) );
			$state['phase'] = 'tables';

			return $state;
		}

		$tables = array_values( array_map( 'strval', (array) $state['tables'] ) );

		if ( $state['index'] >= count( $tables ) ) {
			self::write( $state, $output, SqlDump::footer() );
			$state['phase'] = 'done';

			return $state;
		}

		if ( null === $state['table'] ) {
			$table = Schema::describe( $tables[ (int) $state['index'] ] );
			self::write( $state, $output, SqlDump::structure( $table ) );
			$state['table']      = $table->to_array();
			$state['cursor']     = array();
			$state['table_rows'] = 0;

			return $state;
		}

		$table = TableInfo::from_array( $state['table'] );
		$chunk = Exporter::batch( array( array( $table, (array) $state['cursor'] ) ), self::CHUNK_BYTES, 3.0, Db::UTC )[0];

		self::write( $state, $output, SqlDump::inserts( $table, $chunk['rows'] ) );

		$state['rows']       += count( $chunk['rows'] );
		$state['table_rows'] += count( $chunk['rows'] );
		$state['cursor']      = $chunk['cursor'];

		if ( $chunk['done'] ) {
			self::write( $state, $output, "\n" );
			$state['done_bytes'] += $table->bytes;
			$state['table']       = null;
			$state['cursor']      = array();
			++$state['index'];
		}

		return $state;
	}

	/**
	 * Opens the unfinished file for appending.
	 *
	 * @param array<string, mixed> $state State.
	 * @return resource
	 * @throws \RuntimeException When it cannot be opened.
	 */
	private static function open( array $state ) {
		$path   = self::part( $state );
		$offset = max( 0, (int) ( $state['offset'] ?? 0 ) );

		// A step that ended without saving its state (time limit, lost connection) wrote rows that the
		// next step writes again: cut the file back to the end of the last saved step.
		clearstatcache( true, $path );
		if ( is_file( $path ) && (int) filesize( $path ) > $offset ) {
			$cut = fopen( $path, 'r+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Local backup file.

			if ( false === $cut || ! ftruncate( $cut, $offset ) ) {
				throw new \RuntimeException( __( 'The backup could not be saved; the disk may be full.', 'wm-warp' ) );
			}

			fclose( $cut ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Local backup file.
		}

		$handle = $state['compressed'] ? gzopen( $path, 'ab6' ) : fopen( $path, 'ab' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Local backup file.

		if ( false === $handle ) {
			throw new \RuntimeException( __( 'The backup could not be saved; the disk may be full.', 'wm-warp' ) );
		}

		return $handle;
	}

	/**
	 * Closes the file.
	 *
	 * @param array<string, mixed> $state  State.
	 * @param resource             $output Open file.
	 */
	private static function close( array $state, $output ): void {
		if ( $state['compressed'] ) {
			gzclose( $output );
		} else {
			fclose( $output ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Local backup file.
		}
	}

	/**
	 * Writes text into the file.
	 *
	 * @param array<string, mixed> $state  State.
	 * @param resource             $output Open file.
	 * @param string               $text   Text.
	 * @throws \RuntimeException When the disk is full.
	 */
	private static function write( array $state, $output, string $text ): void {
		if ( '' === $text ) {
			return;
		}

		$written = $state['compressed'] ? gzwrite( $output, $text ) : fwrite( $output, $text ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Local backup file.

		if ( strlen( $text ) !== $written ) {
			throw new \RuntimeException( __( 'The backup could not be saved; the disk may be full.', 'wm-warp' ) );
		}
	}

	/**
	 * Finishes the file, its manifest and the history entry.
	 *
	 * @param array<string, mixed> $state State.
	 * @return array{done: bool, percent: int, text: string, id: string, size: int, path?: string, tables?: int, rows?: int}
	 * @throws \RuntimeException When the file cannot be finished.
	 */
	private static function finish( array $state ): array {
		$id   = (string) $state['id'];
		$dir  = (string) $state['dir'];
		$file = $id . ( $state['compressed'] ? '.sql.gz' : '.sql' );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Local backup file.
		if ( ! rename( self::part( $state ), $dir . $file ) ) {
			throw new \RuntimeException( __( 'The backup could not be saved; the disk may be full.', 'wm-warp' ) );
		}

		$size = (int) filesize( $dir . $file );

		// Part of a complete backup: the complete backup takes the file over.
		if ( ! empty( $state['embedded'] ) ) {
			Storage::delete_json( self::STATE_DIR, self::STATE_NAME );

			return array(
				'done'    => true,
				'percent' => 100,
				'text'    => '',
				'id'      => $id,
				'size'    => $size,
				'path'    => $dir . $file,
				'tables'  => count( (array) $state['tables'] ),
				'rows'    => (int) $state['rows'],
			);
		}

		Backups::save_manifest(
			$dir,
			array(
				'format'     => Backups::FORMAT,
				'version'    => Backups::VERSION,
				'id'         => $id,
				'type'       => Backups::DATABASE,
				'file'       => $file,
				'created'    => (int) $state['created'],
				'finished'   => time(),
				'home'       => home_url(),
				'warp'       => VERSION,
				'mode'       => (string) $state['mode'],
				'tables'     => array_values( array_map( 'strval', (array) $state['tables'] ) ),
				'rows'       => (int) $state['rows'],
				'compressed' => (bool) $state['compressed'],
				'note'       => (string) $state['note'],
				'by'         => (string) $state['by'],
			)
		);

		$entry = self::entry( $state, Backups::KEPT, $size );
		Backups::add_history( $entry );
		Log::result( 'backup', 'done', array( 'backup' => $entry + array( 'seconds' => max( 1, time() - (int) $state['created'] ) ) ) );
		Storage::delete_json( self::STATE_DIR, self::STATE_NAME );

		return array(
			'done'    => true,
			'percent' => 100,
			/* translators: 1: number of tables, 2: size of the backup, 3: duration in seconds. */
			'text'    => sprintf( __( '%1$d tables, %2$s, %3$d s', 'wm-warp' ), count( (array) $state['tables'] ), self::size( $size ), max( 1, time() - (int) $state['created'] ) ),
			'id'      => $id,
			'size'    => $size,
		);
	}

	/**
	 * Removes a failed backup and writes the reason into the history.
	 *
	 * @param array<string, mixed> $state State.
	 * @param \Throwable           $error Error.
	 * @param array<string, mixed> $details More details for the log.
	 */
	private static function fail( array $state, \Throwable $error, array $details = array() ): void {
		// Part of a complete backup: that one records the failure.
		if ( ! empty( $state['embedded'] ) ) {
			self::discard();
			return;
		}

		$entry = self::entry( $state, Backups::FAILED, 0, self::message( $error ) );
		Backups::add_history( $entry );
		Log::exception(
			'backup',
			$error,
			array(
				'backup'  => $entry,
				'phase'   => (string) ( $state['phase'] ?? '' ),
				'details' => $details,
			),
			self::message( $error )
		);
		self::discard();
	}

	/**
	 * Ends the running backup as failed after PHP stopped its step (shutdown function); the reason goes
	 * into the history and the log.
	 *
	 * @param array{message: string, file: string, line: int} $fatal Fatal error of PHP.
	 * @param string                                          $limit memory_limit of PHP before the shutdown.
	 * @return string|null Reason for the user, null when no backup was running.
	 */
	public static function crashed( array $fatal, string $limit ): ?string {
		$state = self::current();

		if ( null === $state ) {
			return null;
		}

		$text = match ( true ) {
			/* translators: %s: memory_limit of PHP, e.g. 256M. */
			str_contains( $fatal['message'], 'Allowed memory size' ) => sprintf( __( 'PHP of this site ran out of memory (memory_limit %s) during the backup.', 'wm-warp' ), $limit ),
			str_contains( $fatal['message'], 'Maximum execution time' ) => __( 'PHP of this site ran out of time during the backup.', 'wm-warp' ),
			/* translators: %s: error message of PHP. */
			default => sprintf( __( 'PHP of this site stopped with an error: %s', 'wm-warp' ), $fatal['message'] ),
		};

		self::fail( $state, new \ErrorException( $text, 0, E_ERROR, $fatal['file'], $fatal['line'] ), array( 'error' => $fatal['message'] ) );

		return $text;
	}

	/**
	 * History entry.
	 *
	 * @param array<string, mixed> $state State.
	 * @param string               $fate  What happened with the backup.
	 * @param int                  $size  Size of the file.
	 * @param string               $error Reason of a failure.
	 * @return array<string, mixed>
	 */
	private static function entry( array $state, string $fate, int $size, string $error = '' ): array {
		return array(
			'id'      => (string) $state['id'],
			'type'    => Backups::DATABASE,
			'created' => (int) $state['created'],
			'size'    => $size,
			'tables'  => count( (array) $state['tables'] ),
			'result'  => '' === $error ? 'ok' : 'error',
			'error'   => $error,
			'fate'    => $fate,
			'by'      => (string) $state['by'],
			'note'    => (string) $state['note'],
		);
	}

	/**
	 * Path of the unfinished file.
	 *
	 * @param array<string, mixed> $state State.
	 */
	private static function part( array $state ): string {
		return (string) $state['dir'] . (string) $state['id'] . '.part';
	}

	/**
	 * Percentage done, from the sizes of the tables.
	 *
	 * @param array<string, mixed> $state State.
	 */
	private static function percent( array $state ): int {
		$need = max( 1, (int) $state['need'] );
		$done = (int) $state['done_bytes'];

		if ( is_array( $state['table'] ) ) {
			$table = TableInfo::from_array( $state['table'] );
			$done += $table->rows > 0 ? (int) min( $table->bytes, $table->bytes * (int) $state['table_rows'] / $table->rows ) : 0;
		}

		return (int) min( 99, floor( 100 * $done / $need ) );
	}

	/**
	 * Progress as text.
	 *
	 * @param array<string, mixed> $state State.
	 */
	private static function text( array $state ): string {
		$tables = (array) $state['tables'];
		$index  = min( count( $tables ), (int) $state['index'] + 1 );

		/* translators: 1: number of the table, 2: number of tables, 3: table name, 4: rows written. */
		return sprintf( __( 'Table %1$d of %2$d: %3$s (%4$s rows written)', 'wm-warp' ), $index, count( $tables ), (string) ( $tables[ $index - 1 ] ?? '' ), self::number( (int) $state['rows'] ) );
	}

	/**
	 * Message of an error for the user.
	 *
	 * @param \Throwable $error Error.
	 */
	private static function message( \Throwable $error ): string {
		return $error instanceof \RuntimeException || $error instanceof \ErrorException ? $error->getMessage() : sprintf(
			/* translators: %s: technical error message. */
			__( 'The backup failed: %s', 'wm-warp' ),
			$error->getMessage()
		);
	}

	/**
	 * Saves the state.
	 *
	 * @param array<string, mixed> $state State.
	 */
	private static function save( array $state ): void {
		Storage::write_json( self::STATE_DIR, self::STATE_NAME, $state );
	}

	/**
	 * Number as plain text (number_format_i18n() puts &nbsp; between thousands in some languages).
	 *
	 * @param int $number Number.
	 */
	private static function number( int $number ): string {
		return html_entity_decode( number_format_i18n( $number ), ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * Data size as plain text.
	 *
	 * @param int $bytes Bytes.
	 */
	private static function size( int $bytes ): string {
		return html_entity_decode( (string) size_format( $bytes, 1 ), ENT_QUOTES, 'UTF-8' );
	}
}
