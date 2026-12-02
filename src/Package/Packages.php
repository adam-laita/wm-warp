<?php
/**
 * Packages stored on this site.
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Package;

use WM\Warp\Support\Storage;

/**
 * Export packages and uploaded packages for import, in wp-content/wm-warp/packages.
 *
 * Every package is "<id>.zip" with an ID of 32 random hexadecimal characters, so nobody can guess the
 * address even on nginx, where the deny files do not work; downloads go only through PHP with a
 * capability check. A package being written has a side file "<id>.zip.cd", an upload in progress is
 * "<id>.upload", an uploaded SQL file waiting to become a package is "<id>.sql" or "<id>.sql.gz". The list is read from the files on disk (it survives replacing the database).
 * Packages older than 7 days are deleted automatically (6.3b).
 */
final class Packages {

	public const FORMAT  = 'wm-warp-package';
	public const VERSION = 2; // 2: TIMESTAMP values in UTC (source.time_zone).

	public const MANIFEST = 'warp-manifest.json';

	public const KEEP_SECONDS = 7 * 24 * 3600;

	private const DIR = 'packages';

	/**
	 * Folder of the packages.
	 *
	 * @throws \RuntimeException When it cannot be created.
	 */
	public static function dir(): string {
		$dir = Storage::dir( self::DIR );

		if ( null === $dir ) {
			throw new \RuntimeException( __( 'The folder wp-content/wm-warp is not writable.', 'wm-warp' ) );
		}

		return $dir;
	}

	/**
	 * New package ID.
	 */
	public static function new_id(): string {
		return bin2hex( random_bytes( 16 ) );
	}

	/**
	 * Whether a value is a package ID.
	 *
	 * @param string $id Value.
	 */
	public static function is_id( string $id ): bool {
		return 1 === preg_match( '/^[a-f0-9]{32}$/', $id );
	}

	/**
	 * Path of a package file.
	 *
	 * @param string $id        Package ID.
	 * @param string $extension ".zip", ".upload", ".sql" or ".sql.gz".
	 * @throws \UnexpectedValueException When the ID is invalid.
	 */
	public static function path( string $id, string $extension = '.zip' ): string {
		if ( ! self::is_id( $id ) ) {
			throw new \UnexpectedValueException( 'Invalid package ID.' );
		}

		return self::dir() . $id . $extension;
	}

	/**
	 * Whether a finished package exists.
	 *
	 * @param string $id Package ID.
	 */
	public static function exists( string $id ): bool {
		if ( ! self::is_id( $id ) ) {
			return false;
		}

		$path = self::path( $id );

		return is_file( $path ) && ! file_exists( $path . '.cd' );
	}

	/**
	 * Manifest of a finished package.
	 *
	 * @param string $id Package ID.
	 * @return array<string, mixed>
	 * @throws \UnexpectedValueException When the package is missing, damaged or not from Warp.
	 */
	public static function manifest( string $id ): array {
		if ( ! self::exists( $id ) ) {
			throw new \UnexpectedValueException( __( 'The package is no longer on the server.', 'wm-warp' ) );
		}

		return self::read_manifest( self::path( $id ) );
	}

	/**
	 * Reads and checks the manifest of a ZIP file.
	 *
	 * @param string $path Path of the ZIP file.
	 * @return array<string, mixed>
	 * @throws \UnexpectedValueException When it is not a Warp package or its version is newer.
	 */
	public static function read_manifest( string $path ): array {
		try {
			$reader  = new ZipReader( $path );
			$entries = $reader->entries();
		} catch ( \UnexpectedValueException $error ) {
			throw new \UnexpectedValueException( __( 'The file is not a ZIP package, or it is incomplete.', 'wm-warp' ), 0, $error );
		}

		if ( ! isset( $entries[ self::MANIFEST ] ) ) {
			throw new \UnexpectedValueException( __( 'The ZIP file is not a Warp export package (warp-manifest.json is missing).', 'wm-warp' ) );
		}

		$manifest = json_decode( $reader->read( $entries[ self::MANIFEST ] ), true );

		if ( ! is_array( $manifest ) || self::FORMAT !== ( $manifest['format'] ?? null ) || ! is_int( $manifest['version'] ?? null ) ) {
			throw new \UnexpectedValueException( __( 'The ZIP file is not a Warp export package.', 'wm-warp' ) );
		}

		if ( $manifest['version'] > self::VERSION ) {
			throw new \UnexpectedValueException( __( 'The package was created by a newer version of Warp. Update Warp on this site first.', 'wm-warp' ) );
		}

		$result = array();
		foreach ( $manifest as $key => $value ) {
			$result[ (string) $key ] = $value;
		}

		return $result;
	}

	/**
	 * Finished packages, newest first.
	 *
	 * @return list<array{id: string, size: int, time: int, manifest: array<string, mixed>|null, error: string}>
	 */
	public static function all(): array {
		$list = array();
		$used = array();

		foreach ( self::glob( '*.zip' ) as $path ) {
			$id = basename( $path, '.zip' );

			if ( ! self::is_id( $id ) || file_exists( $path . '.cd' ) ) {
				continue;
			}

			$manifest = null;
			$error    = '';

			try {
				$manifest = self::read_manifest( $path );
			} catch ( \UnexpectedValueException $exception ) {
				$error = $exception->getMessage();
			}

			$size = (int) filesize( $path );

			// A restore package of a complete backup: its download is the ZIP of the backup.
			if ( is_string( $manifest['files_package'] ?? null ) && self::exists( $manifest['files_package'] ) ) {
				$used[] = $manifest['files_package'];
				$size   = (int) filesize( self::path( $manifest['files_package'] ) );
			}

			$list[] = array(
				'id'       => $id,
				'size'     => $size,
				'time'     => (int) filemtime( $path ),
				'manifest' => $manifest,
				'error'    => $error,
			);
		}

		// The ZIP of a complete backup under its restore package is not a package of its own.
		$list = array_values( array_filter( $list, static fn( array $package ): bool => ! in_array( $package['id'], $used, true ) ) );

		usort( $list, static fn( array $a, array $b ): int => $b['time'] <=> $a['time'] );

		return $list;
	}

	/**
	 * Deletes a package with its side files; the restore package of a complete backup also with the
	 * ZIP of the backup it reads its files from.
	 *
	 * @param string $id Package ID.
	 */
	public static function delete( string $id ): void {
		if ( ! self::is_id( $id ) ) {
			return;
		}

		$other = '';

		if ( self::exists( $id ) ) {
			try {
				$manifest = self::read_manifest( self::path( $id ) );
				$other    = is_string( $manifest['files_package'] ?? null ) && $manifest['files_package'] !== $id ? $manifest['files_package'] : '';
			} catch ( \UnexpectedValueException $error ) {
				unset( $error );
			}
		}

		foreach ( array( '.zip', '.zip.cd', '.upload' ) as $extension ) {
			$path = self::path( $id, $extension );

			if ( file_exists( $path ) ) {
				wp_delete_file( $path );
			}
		}

		self::delete_sql( $id );

		if ( '' !== $other ) {
			self::delete( $other );
		}
	}

	/**
	 * Deletes the SQL files of a package (an upload or the database of a complete backup being converted).
	 *
	 * @param string $id Package ID.
	 */
	public static function delete_sql( string $id ): void {
		if ( ! self::is_id( $id ) ) {
			return;
		}

		foreach ( array( SqlConverter::SQL, SqlConverter::GZ, SqlConverter::GZ . '.part' ) as $extension ) {
			$path = self::path( $id, $extension );

			if ( file_exists( $path ) ) {
				wp_delete_file( $path );
			}
		}
	}

	/**
	 * Deletes packages and unfinished uploads older than the limit.
	 *
	 * @param int    $limit Unix time; older files are deleted.
	 * @param string $keep  ID of a package in use (a running export or import).
	 */
	public static function cleanup( int $limit, string $keep = '' ): void {
		foreach ( self::glob( '*' ) as $path ) {
			$id = substr( basename( $path ), 0, 32 );

			if ( self::is_id( $id ) && $id !== $keep && (int) filemtime( $path ) < $limit ) {
				self::delete( $id );
			}
		}
	}

	/**
	 * Files in the packages folder matching a pattern.
	 *
	 * @param string $pattern Pattern of glob().
	 * @return list<string>
	 */
	public static function glob( string $pattern ): array {
		$files = glob( self::dir() . $pattern );

		return false === $files ? array() : $files;
	}

	/**
	 * File name for downloading, e.g. warpa.local-2026-11-29-1530.zip.
	 *
	 * @param array<string, mixed> $manifest Manifest.
	 */
	public static function download_name( array $manifest ): string {
		$source = is_array( $manifest['source'] ?? null ) ? $manifest['source'] : array();
		$host   = \WM\Warp\Admin\BackupActions::host( $source['home'] ?? null );

		return $host . '-' . wp_date( 'Y-m-d-Hi', (int) ( $manifest['created'] ?? time() ) ) . '.zip';
	}
}
