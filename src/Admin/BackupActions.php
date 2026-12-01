<?php
/**
 * Requests of the Backups tab.
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Admin;

use WM\Warp\Backup\Backups;
use WM\Warp\Backup\DatabaseBackup;
use WM\Warp\Database\Schema;
use WM\Warp\Package\Packages;
use WM\Warp\Package\SqlConverter;
use WM\Warp\Support\Memory;

/**
 * Backup requests of the admin page (9). Every request checks the capability and the nonce.
 *
 * - admin-ajax: start, step and cancel of a database backup; restore (the backup is copied into the
 *   packages and turned into a package by the Import of SQL, 9.6); delete.
 * - admin-post: download, streamed by PHP with resuming (Range); "Download and delete" deletes the
 *   backup once the whole file was sent.
 */
final class BackupActions {

	public const AJAX     = 'wm_warp_backup';
	public const DOWNLOAD = 'wm_warp_backup_download';

	/**
	 * Registers hooks.
	 */
	public function register(): void {
		add_action( 'wp_ajax_' . self::AJAX, array( $this, 'ajax' ) );
		add_action( 'admin_post_' . self::DOWNLOAD, array( $this, 'download' ) );
	}

	/**
	 * Address for downloading a backup.
	 *
	 * @param string $id     Backup ID.
	 * @param bool   $delete Whether to delete the backup after the download.
	 */
	public static function download_url( string $id, bool $delete = false ): string {
		$args = array(
			'action'   => self::DOWNLOAD,
			'backup'   => $id,
			'_wpnonce' => wp_create_nonce( self::DOWNLOAD ),
		);

		if ( $delete ) {
			$args['delete'] = '1';
		}

		// Not wp_nonce_url(): it escapes "&" for HTML, and the address also goes to the browser as JSON.
		return add_query_arg( $args, admin_url( 'admin-post.php' ) );
	}

	/**
	 * Ajax requests.
	 *
	 * @throws \RuntimeException When the command is unknown (sent back as an error).
	 */
	public function ajax(): void {
		if ( ! current_user_can( AdminPage::CAPABILITY ) || false === check_ajax_referer( self::AJAX, 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Your session has expired. Reload the page.', 'wm-warp' ) ), 403 );
		}

		// Nonce checked above.
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$command = isset( $_POST['command'] ) ? sanitize_key( wp_unslash( $_POST['command'] ) ) : '';
		$id      = isset( $_POST['backup'] ) ? sanitize_key( wp_unslash( $_POST['backup'] ) ) : '';

		try {
			Memory::prepare();

			switch ( $command ) {
				case 'start':
					$mode     = isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : Schema::MODE_ALL;
					$selected = isset( $_POST['tables'] ) && is_array( $_POST['tables'] ) ? array_values( array_map( 'sanitize_text_field', wp_unslash( $_POST['tables'] ) ) ) : array();
					$note     = isset( $_POST['note'] ) ? sanitize_text_field( wp_unslash( $_POST['note'] ) ) : '';
					$result   = DatabaseBackup::start( $mode, $selected, ! empty( $_POST['compress'] ), mb_substr( $note, 0, 200 ), wp_get_current_user()->user_login );
					wp_send_json_success( self::result( $result ) );
					// No break: wp_send_json_success() ends the request.

				case 'step':
					wp_send_json_success( self::result( DatabaseBackup::step() ) );
					// No break.

				case 'cancel':
					DatabaseBackup::cancel();
					wp_send_json_success( array( 'cancelled' => true ) );
					// No break.

				case 'delete':
					Backups::delete( $id );
					wp_send_json_success( array( 'deleted' => true ) );
					// No break.

				case 'restore':
					wp_send_json_success( self::restore( $id ) );
					// No break.
			}
			// phpcs:enable

			throw new \RuntimeException( __( 'Unknown command.', 'wm-warp' ) );
		} catch ( \Throwable $error ) {
			wp_send_json_error( array( 'message' => $error->getMessage() ) );
		}
	}

	/**
	 * Response of a backup step, with the download addresses when it is done.
	 *
	 * @param array<string, mixed> $result Result of DatabaseBackup.
	 * @return array<string, mixed>
	 */
	private static function result( array $result ): array {
		if ( ! empty( $result['done'] ) && is_string( $result['id'] ?? null ) ) {
			$result['download']        = self::download_url( $result['id'] );
			$result['download_delete'] = self::download_url( $result['id'], true );
		}

		return $result;
	}

	/**
	 * Copies a database backup among the packages as an uploaded SQL file; the browser then turns it
	 * into a package (command "convert" of PackageActions) and opens the import form.
	 *
	 * @param string $id Backup ID.
	 * @return array{package: string, name: string, nonce: string}
	 * @throws \RuntimeException When the backup cannot be restored.
	 */
	private static function restore( string $id ): array {
		$backup = Backups::get( $id );

		if ( Backups::DATABASE !== ( $backup['manifest']['type'] ?? '' ) ) {
			throw new \RuntimeException( __( 'Only a database backup can be restored here.', 'wm-warp' ) );
		}

		$free = function_exists( 'disk_free_space' ) ? disk_free_space( Packages::dir() ) : false;

		if ( false !== $free && $free < $backup['size'] * 3 ) {
			/* translators: 1: size of the backup, 2: free space. */
			throw new \RuntimeException( sprintf( __( 'There is not enough free disk space on this server: the backup has %1$s and its restore needs about three times as much, only %2$s is free.', 'wm-warp' ), self::size( $backup['size'] ), self::size( (int) $free ) ) );
		}

		$package   = Packages::new_id();
		$extension = str_ends_with( $backup['path'], '.gz' ) ? SqlConverter::GZ : SqlConverter::SQL;

		if ( ! copy( $backup['path'], Packages::path( $package, $extension ) ) ) {
			Packages::delete( $package );
			throw new \RuntimeException( __( 'The backup could not be copied for the restore; the disk may be full.', 'wm-warp' ) );
		}

		return array(
			'package' => $package,
			'name'    => self::file_name( $backup['manifest'] ),
			'nonce'   => wp_create_nonce( PackageActions::AJAX ),
		);
	}

	/**
	 * Streams a backup for download.
	 */
	public function download(): void {
		if ( ! current_user_can( AdminPage::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'wm-warp' ), 403 );
		}

		check_admin_referer( self::DOWNLOAD );

		$id     = isset( $_GET['backup'] ) ? sanitize_key( wp_unslash( $_GET['backup'] ) ) : '';
		$delete = ! empty( $_GET['delete'] );

		try {
			$backup = Backups::get( $id );
		} catch ( \UnexpectedValueException $error ) {
			wp_die( esc_html( $error->getMessage() ), 404 );
		}

		$path  = $backup['path'];
		$size  = $backup['size'];
		$start = 0;
		$end   = $size - 1;
		$range = isset( $_SERVER['HTTP_RANGE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_RANGE'] ) ) : '';

		if ( 1 === preg_match( '/^bytes=(\d*)-(\d*)$/', $range, $match ) && ( '' !== $match[1] || '' !== $match[2] ) ) {
			if ( '' === $match[1] ) {
				$start = max( 0, $size - (int) $match[2] );
			} else {
				$start = (int) $match[1];
				$end   = '' === $match[2] ? $end : min( $end, (int) $match[2] );
			}

			if ( $start > $end || $start >= $size ) {
				status_header( 416 );
				header( 'Content-Range: bytes */' . $size );
				exit;
			}

			status_header( 206 );
			header( 'Content-Range: bytes ' . $start . '-' . $end . '/' . $size );
		}

		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}

		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 0 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- Large downloads.
		}

		// The deletion after the download must not depend on the browser staying on the page.
		ignore_user_abort( true );

		nocache_headers();
		header( 'Content-Type: ' . ( str_ends_with( $path, '.gz' ) ? 'application/gzip' : 'application/sql' ) );
		header( 'Content-Disposition: attachment; filename="' . self::file_name( $backup['manifest'] ) . '"' );
		header( 'Content-Length: ' . ( $end - $start + 1 ) );
		header( 'Accept-Ranges: bytes' );
		header( 'X-Content-Type-Options: nosniff' );

		$handle = fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Local backup file.
		$left   = $end - $start + 1;

		if ( false !== $handle ) {
			fseek( $handle, $start );

			while ( $left > 0 && ! feof( $handle ) && ! connection_aborted() ) {
				$chunk = fread( $handle, max( 1, min( 1024 * 1024, $left ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Local backup file.

				if ( false === $chunk || '' === $chunk ) {
					break;
				}

				echo $chunk; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Binary file contents.
				flush();
				$left -= strlen( $chunk );
			}

			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Local backup file.
		}

		// The end of the file reached the browser (a resumed download counts too).
		if ( $delete && 0 === $left && $end === $size - 1 && ! connection_aborted() ) {
			Backups::delete( $id, Backups::DOWNLOADED );
		}

		exit;
	}

	/**
	 * File name for downloading, e.g. warpa.local-database-2026-12-01-1530.sql.gz.
	 *
	 * @param array<string, mixed> $manifest Manifest.
	 */
	public static function file_name( array $manifest ): string {
		$host = wp_parse_url( is_string( $manifest['home'] ?? null ) ? $manifest['home'] : '', PHP_URL_HOST );
		$host = is_string( $host ) ? sanitize_file_name( $host ) : 'WordPress';
		$file = is_string( $manifest['file'] ?? null ) ? $manifest['file'] : '';

		return $host . '-database-' . wp_date( 'Y-m-d-Hi', (int) ( $manifest['created'] ?? time() ) ) . ( str_ends_with( $file, '.gz' ) ? '.sql.gz' : '.sql' );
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
