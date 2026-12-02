<?php
/**
 * Backups stored on this site.
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Backup;

use WM\Warp\Support\Storage;

/**
 * Where backups live, their list and their history (9.4).
 *
 * Location: wp-content/wm-warp/backups. Every backup is "<id>.sql", "<id>.sql.gz" (database) or
 * "<id>.zip" (files) with a side file "<id>.json" (manifest), the ID has 32 random hexadecimal
 * characters, so nobody can guess the address even on nginx, where the deny files do not work;
 * downloads go only through PHP. A database backup being written is "<id>.part", a ZIP being written
 * has the side files "<id>.zip.cd" and "<id>.list" (a complete backup also "<id>.sql.gz", its
 * database waiting for the ZIP).
 *
 * Warp 0.7.0 stored backups next to the WordPress folder when that looked private; on hostings where
 * every folder of the domain becomes a subdomain it was public. Such a folder is moved here and
 * removed (move_legacy()).
 *
 * The list is read from the files on disk and the history is a file next to them, so both survive
 * restoring or migrating the database.
 */
final class Backups {

	public const FORMAT  = 'wm-warp-backup';
	public const VERSION = 1;

	public const DATABASE = 'database';
	public const FILES    = 'files';
	public const COMPLETE = 'complete';

	/**
	 * Extensions of the files of one backup (finished and unfinished).
	 */
	private const EXTENSIONS = array( '.sql', '.sql.gz', '.part', '.zip', '.zip.cd', '.list', '.json' );

	public const KEPT       = 'kept';
	public const DOWNLOADED = 'downloaded-deleted';
	public const DELETED    = 'deleted';
	public const FAILED     = 'failed';
	public const CANCELLED  = 'cancelled';

	private const INSIDE      = 'backups';
	private const HISTORY_MAX = 500;
	private const PART_MAX    = DAY_IN_SECONDS;

	/**
	 * Folder of the backups.
	 *
	 * @throws \RuntimeException When it is not writable.
	 */
	public static function dir(): string {
		$dir = Storage::dir( self::INSIDE );

		if ( null === $dir ) {
			throw new \RuntimeException( __( 'The folder wp-content/wm-warp is not writable.', 'wm-warp' ) );
		}

		return $dir;
	}

	/**
	 * Existing folders with backups: this one and, until it is moved, the folder of Warp 0.7.0.
	 *
	 * @return list<string>
	 */
	public static function dirs(): array {
		$dirs   = array();
		$inside = trailingslashit( WP_CONTENT_DIR ) . 'wm-warp/' . self::INSIDE . '/';
		$legacy = self::legacy_path();

		if ( is_dir( $inside ) ) {
			$dirs[] = $inside;
		}

		if ( null !== $legacy && is_dir( $legacy ) ) {
			$dirs[] = $legacy;
		}

		return $dirs;
	}

	/**
	 * Folder next to the WordPress folder used by Warp 0.7.0 (it may not exist).
	 */
	public static function legacy_path(): ?string {
		$abspath = rtrim( str_replace( '\\', '/', ABSPATH ), '/' );
		$parent  = dirname( $abspath );

		if ( '' === $abspath || $parent === $abspath || '.' === $parent ) {
			return null;
		}

		return rtrim( $parent, '/' ) . '/wm-warp-backups-' . substr( md5( $abspath ), 0, 12 ) . '/';
	}

	/**
	 * Moves the backups and the history from the folder of Warp 0.7.0 here and removes that folder.
	 * Unfinished backups there are deleted. Nothing happens while a backup is being written.
	 *
	 * @param bool $running Whether a backup is being written right now.
	 */
	public static function move_legacy( bool $running ): void {
		$legacy = self::legacy_path();

		if ( $running || null === $legacy || ! is_dir( $legacy ) || is_link( rtrim( $legacy, '/' ) ) ) {
			return;
		}

		$target = self::dir();
		$names  = scandir( $legacy );
		$files  = array_filter(
			array_map( static fn( string $name ): string => $legacy . $name, false === $names ? array() : $names ),
			static fn( string $file ): bool => is_file( $file ) && ! is_link( $file )
		);

		// Backups first; when one cannot be moved, everything stays for the next attempt.
		foreach ( $files as $file ) {
			$name = basename( $file );

			if ( 1 === preg_match( '/^[a-f0-9]{32}\.(sql|sql\.gz|json)$/', $name ) && ! self::move( $file, $target . $name ) ) {
				return;
			}
		}

		$moved = array();
		foreach ( $files as $file ) {
			if ( ! file_exists( $file ) ) {
				continue;
			}

			if ( 1 === preg_match( '/^history-[a-f0-9]{32}\.json$/', basename( $file ) ) ) {
				$moved = array_merge( $moved, self::read_list( $file ) );
			}

			// Unfinished backups, the deny files of the folder and temporary files.
			wp_delete_file( $file );
		}

		if ( array() !== $moved ) {
			$history = array_merge( self::history(), $moved );
			usort( $history, static fn( array $a, array $b ): int => (int) ( $b['created'] ?? 0 ) <=> (int) ( $a['created'] ?? 0 ) );
			self::write_history( array_slice( $history, 0, self::HISTORY_MAX ) );
		}

		$left = scandir( $legacy );

		if ( false === $left || array() !== array_diff( $left, array( '.', '..' ) ) ) {
			return;
		}

		rmdir( $legacy ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Empty folder of Warp 0.7.0.
	}

	/**
	 * Moves a file, also between disks.
	 *
	 * @param string $from Source.
	 * @param string $to   Target.
	 */
	private static function move( string $from, string $to ): bool {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Local backup file.
		if ( rename( $from, $to ) ) {
			return true;
		}

		if ( copy( $from, $to ) && filesize( $from ) === filesize( $to ) ) {
			wp_delete_file( $from );
			return true;
		}

		return false;
	}

	/**
	 * New backup ID.
	 */
	public static function new_id(): string {
		return bin2hex( random_bytes( 16 ) );
	}

	/**
	 * Whether a value is a backup ID.
	 *
	 * @param string $id Value.
	 */
	public static function is_id( string $id ): bool {
		return 1 === preg_match( '/^[a-f0-9]{32}$/', $id );
	}

	/**
	 * Finished backups, newest first.
	 *
	 * @return list<array{id: string, path: string, size: int, manifest: array<string, mixed>}>
	 */
	public static function all(): array {
		$list = array();

		foreach ( self::dirs() as $dir ) {
			foreach ( self::glob( $dir . '*.json' ) as $file ) {
				$id = basename( $file, '.json' );

				if ( ! self::is_id( $id ) ) {
					continue;
				}

				$manifest = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file.

				if ( ! is_array( $manifest ) || self::FORMAT !== ( $manifest['format'] ?? null ) || ! is_string( $manifest['file'] ?? null ) ) {
					continue;
				}

				$path = $dir . basename( $manifest['file'] );

				if ( ! is_file( $path ) || file_exists( $path . '.cd' ) ) {
					continue;
				}

				$clean = array();
				foreach ( $manifest as $key => $value ) {
					$clean[ (string) $key ] = $value;
				}

				$list[] = array(
					'id'       => $id,
					'path'     => $path,
					'size'     => (int) filesize( $path ),
					'manifest' => $clean,
				);
			}
		}

		usort( $list, static fn( array $a, array $b ): int => (int) ( $b['manifest']['created'] ?? 0 ) <=> (int) ( $a['manifest']['created'] ?? 0 ) );

		return $list;
	}

	/**
	 * One finished backup.
	 *
	 * @param string $id Backup ID.
	 * @return array{id: string, path: string, size: int, manifest: array<string, mixed>}
	 * @throws \UnexpectedValueException When the backup does not exist.
	 */
	public static function get( string $id ): array {
		if ( self::is_id( $id ) ) {
			foreach ( self::all() as $backup ) {
				if ( $backup['id'] === $id ) {
					return $backup;
				}
			}
		}

		throw new \UnexpectedValueException( __( 'The backup is no longer on the server.', 'wm-warp' ) );
	}

	/**
	 * Saves the manifest of a finished backup.
	 *
	 * @param string               $dir      Folder of the backup.
	 * @param array<string, mixed> $manifest Manifest with "id".
	 * @throws \RuntimeException When it cannot be written.
	 */
	public static function save_manifest( string $dir, array $manifest ): void {
		$json = wp_json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );

		if ( false === $json || false === file_put_contents( $dir . $manifest['id'] . '.json', $json ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Local backup file.
			throw new \RuntimeException( __( 'The backup could not be saved; the disk may be full.', 'wm-warp' ) );
		}
	}

	/**
	 * Deletes a backup and writes what happened into the history.
	 *
	 * @param string $id   Backup ID.
	 * @param string $fate self::DELETED or self::DOWNLOADED.
	 */
	public static function delete( string $id, string $fate = self::DELETED ): void {
		if ( ! self::is_id( $id ) ) {
			return;
		}

		foreach ( self::dirs() as $dir ) {
			foreach ( self::EXTENSIONS as $extension ) {
				if ( file_exists( $dir . $id . $extension ) ) {
					wp_delete_file( $dir . $id . $extension );
				}
			}
		}

		self::update_history( $id, array( 'fate' => $fate ) );
	}

	/**
	 * Disk space the backups take.
	 */
	public static function used(): int {
		return array_sum( array_map( static fn( array $backup ): int => $backup['size'], self::all() ) );
	}

	/**
	 * Free disk space where new backups go; null when unknown.
	 */
	public static function free(): ?int {
		try {
			$free = function_exists( 'disk_free_space' ) ? disk_free_space( self::dir() ) : false;
		} catch ( \RuntimeException $error ) {
			return null;
		}

		return false === $free ? null : (int) $free;
	}

	/**
	 * Removes unfinished backups older than a day (the browser was closed during the backup).
	 *
	 * @param string[] $keep IDs of running backups.
	 * @phpstan-param list<string> $keep
	 */
	public static function cleanup( array $keep = array() ): void {
		foreach ( self::dirs() as $dir ) {
			foreach ( array_merge( self::glob( $dir . '*.part' ), self::glob( $dir . '*.list' ), self::glob( $dir . '*.zip.cd' ) ) as $file ) {
				$id = substr( basename( $file ), 0, 32 );

				if ( ! self::is_id( $id ) || in_array( $id, $keep, true ) || (int) filemtime( $file ) >= time() - self::PART_MAX ) {
					continue;
				}

				foreach ( array( '.part', '.list', '.zip.cd' ) as $extension ) {
					if ( file_exists( $dir . $id . $extension ) ) {
						wp_delete_file( $dir . $id . $extension );
					}
				}

				// An unfinished ZIP (and the database of an unfinished complete backup) has no manifest;
				// a finished backup keeps it.
				foreach ( array( '.zip', '.sql.gz' ) as $extension ) {
					if ( ! file_exists( $dir . $id . '.json' ) && file_exists( $dir . $id . $extension ) ) {
						wp_delete_file( $dir . $id . $extension );
					}
				}
			}
		}
	}

	/**
	 * History of backups, newest first.
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function history(): array {
		$file = self::history_file();

		return null === $file ? array() : self::read_list( $file );
	}

	/**
	 * Entries of a history file.
	 *
	 * @param string $file History file.
	 * @return list<array<string, mixed>>
	 */
	private static function read_list( string $file ): array {
		if ( ! is_readable( $file ) ) {
			return array();
		}

		$data = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file.
		$list = array();

		foreach ( is_array( $data ) ? $data : array() as $entry ) {
			if ( is_array( $entry ) && is_string( $entry['id'] ?? null ) ) {
				$clean = array();
				foreach ( $entry as $key => $value ) {
					$clean[ (string) $key ] = $value;
				}
				$list[] = $clean;
			}
		}

		return $list;
	}

	/**
	 * Adds an entry to the history.
	 *
	 * @param array<string, mixed> $entry Entry with "id".
	 */
	public static function add_history( array $entry ): void {
		$history = self::history();
		array_unshift( $history, $entry );
		self::write_history( array_slice( $history, 0, self::HISTORY_MAX ) );
	}

	/**
	 * Changes an entry of the history.
	 *
	 * @param string               $id     Backup ID.
	 * @param array<string, mixed> $values New values.
	 */
	public static function update_history( string $id, array $values ): void {
		$history = self::history();

		foreach ( $history as $index => $entry ) {
			if ( $entry['id'] === $id ) {
				$history[ $index ] = $values + $entry;
				self::write_history( $history );
				return;
			}
		}
	}

	/**
	 * Saves the history.
	 *
	 * @param list<array<string, mixed>> $history Entries.
	 */
	private static function write_history( array $history ): void {
		$file = self::history_file( true );
		$json = wp_json_encode( $history, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE );

		if ( null === $file || false === $json ) {
			return;
		}

		$temp = $file . '.' . bin2hex( random_bytes( 4 ) ) . '.tmp';

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.WP.AlternativeFunctions.rename_rename -- Atomic replace of a local file.
		if ( false === file_put_contents( $temp, $json ) || ! rename( $temp, $file ) ) {
			wp_delete_file( $temp );
		}
	}

	/**
	 * File of the history: in the folder of the backups, under a name that cannot be guessed. When the
	 * salts change (wp-config.php replaced), the newest history file there is used.
	 *
	 * @param bool $create Whether a missing file may be created.
	 */
	private static function history_file( bool $create = false ): ?string {
		try {
			$dir = self::dir();
		} catch ( \RuntimeException $error ) {
			return null;
		}

		$file = $dir . 'history-' . substr( hash_hmac( 'sha256', 'backup-history', wp_salt( 'auth' ) ), 0, 32 ) . '.json';

		if ( is_file( $file ) || $create ) {
			return $file;
		}

		$others = self::glob( $dir . 'history-*.json' );
		usort( $others, static fn( string $a, string $b ): int => (int) filemtime( $b ) <=> (int) filemtime( $a ) );

		return $others[0] ?? $file;
	}

	/**
	 * Files matching a pattern.
	 *
	 * @param string $pattern Pattern of glob().
	 * @return list<string>
	 */
	private static function glob( string $pattern ): array {
		$files = glob( $pattern );

		return false === $files ? array() : $files;
	}
}
