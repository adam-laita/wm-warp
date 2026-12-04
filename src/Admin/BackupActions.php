<?php
/**
 * Requests of the Backups tab.
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Admin;

use WM\Warp\Api\Environment;
use WM\Warp\Backup\Backups;
use WM\Warp\Backup\DatabaseBackup;
use WM\Warp\Backup\FileBackup;
use WM\Warp\Files\Excludes;
use WM\Warp\Database\Schema;
use WM\Warp\Package\Packages;
use WM\Warp\Package\SqlConverter;
use WM\Warp\Sites\SiteIdentity;
use WM\Warp\Support\Log;
use WM\Warp\Support\Memory;

/**
 * Backup requests of the admin page (9). Every request checks the capability and the nonce.
 *
 * - admin-ajax: start, step and cancel of a database, files or complete backup; restore (the backup
 *   is copied into the packages: a database backup is turned into a package by the Import of SQL, a
 *   ZIP of files is a package already, the database of a complete backup is turned into a package that
 *   reads its files from the ZIP, 9.6, 9.11); delete.
 * - admin-post: download, streamed by PHP with resuming (Range); "Download and delete" deletes the
 *   backup once the whole file was sent.
 */
final class BackupActions {

	public const AJAX     = 'wm_warp_backup';
	public const DOWNLOAD = 'wm_warp_backup_download';

	/**
	 * Constructor.
	 *
	 * @param SiteIdentity $identity Identity of this site (for the manifest of a ZIP backup).
	 */
	public function __construct( private SiteIdentity $identity ) {}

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

		// A fatal error of PHP (memory, time) ends the running backup as failed and goes into the log.
		// The handler of WordPress runs first and answers with its HTML page "critical error", which the
		// page of backups cannot show: its text is replaced by the answer of Warp with the reason.
		register_shutdown_function( array( self::class, 'on_fatal' ), $command );
		add_filter( 'wp_php_error_message', static fn( mixed $text ): mixed => self::fatal_json( $command ) ?? $text );

		try {
			Memory::prepare();

			switch ( $command ) {
				case 'start':
					$note = isset( $_POST['note'] ) ? mb_substr( sanitize_text_field( wp_unslash( $_POST['note'] ) ), 0, 200 ) : '';
					$by   = wp_get_current_user()->user_login;

					$type = isset( $_POST['type'] ) ? sanitize_key( wp_unslash( $_POST['type'] ) ) : '';

					if ( Backups::COMPLETE === $type ) {
						wp_send_json_success( self::result( FileBackup::start( FileBackup::PRESET_COMPLETE, array(), array(), $note, $by, Environment::describe( $this->identity->site_id() ) ) ) );
					}

					if ( FileBackup::FILES === $type ) {
						$preset   = isset( $_POST['preset'] ) ? sanitize_key( wp_unslash( $_POST['preset'] ) ) : FileBackup::PRESET_SITE;
						$chosen   = isset( $_POST['parts'] ) && is_array( $_POST['parts'] ) ? array_values( array_map( 'sanitize_key', wp_unslash( $_POST['parts'] ) ) ) : array();
						$excludes = isset( $_POST['excludes'] ) ? Excludes::lines( sanitize_textarea_field( wp_unslash( $_POST['excludes'] ) ) ) : array();
						$media    = MediaPresets::from_post();
						wp_send_json_success( self::result( FileBackup::start( $preset, $chosen, $excludes, $note, $by, Environment::describe( $this->identity->site_id() ), $media ) ) );
					}

					$mode     = isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : Schema::MODE_ALL;
					$selected = isset( $_POST['tables'] ) && is_array( $_POST['tables'] ) ? array_values( array_map( 'sanitize_text_field', wp_unslash( $_POST['tables'] ) ) ) : array();
					wp_send_json_success( self::result( DatabaseBackup::start( $mode, $selected, ! empty( $_POST['compress'] ), $note, $by ) ) );
					// No break: wp_send_json_success() ends the request.

				case 'step':
					wp_send_json_success( self::result( null !== FileBackup::current() ? FileBackup::step() : DatabaseBackup::step() ) );
					// No break.

				case 'cancel':
					FileBackup::cancel();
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
			// A failed start or step is logged by the backup itself, with its state.
			if ( ! in_array( $command, array( 'start', 'step' ), true ) || null === $error->getPrevious() ) {
				Log::exception(
					'backup',
					$error,
					array(
						'command' => $command,
						'backup'  => $id,
					)
				);
			}

			wp_send_json_error( array( 'message' => $error->getMessage() ) );
		}
	}

	/**
	 * After a fatal error of a backup request, when the handler of WordPress did not answer: ends the
	 * running backup as failed and answers the browser with the reason.
	 *
	 * @param string $command Command of the request.
	 */
	public static function on_fatal( string $command ): void {
		$json = self::fatal_json( $command );

		if ( null === $json || headers_sent() ) {
			return;
		}

		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}

		status_header( 500 );
		header( 'Content-Type: application/json; charset=' . get_option( 'blog_charset' ) );
		echo $json; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON answer.
	}

	/**
	 * Handles a fatal error of a backup request once: ends the running backup as failed (history and
	 * log), or logs the error, and returns the answer for the browser (an error of Warp in JSON).
	 *
	 * @param string $command Command of the request.
	 * @return string|null JSON answer, null without a fatal error.
	 */
	public static function fatal_json( string $command ): ?string {
		static $json = null;

		if ( null !== $json ) {
			return $json;
		}

		$fatal = Log::fatal();

		if ( null === $fatal ) {
			return null;
		}

		$limit = (string) ini_get( 'memory_limit' );
		ini_set( 'memory_limit', (string) ( memory_get_usage( true ) + 64 * 1024 * 1024 ) ); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- Room to record the failure after running out of memory.

		$message = null;

		try {
			if ( in_array( $command, array( 'start', 'step' ), true ) && null !== FileBackup::current() ) {
				$message = FileBackup::crashed( $fatal, $limit );
			} elseif ( in_array( $command, array( 'start', 'step' ), true ) && null !== DatabaseBackup::current() ) {
				$message = DatabaseBackup::crashed( $fatal, $limit );
			} else {
				Log::fatal_error( 'backup', array( 'command' => $command ) );
			}
		} catch ( \Throwable $failure ) {
			unset( $failure );
		}

		$json = (string) wp_json_encode(
			array(
				'success' => false,
				/* translators: %s: error message of PHP. */
				'data'    => array( 'message' => $message ?? sprintf( __( 'PHP of this site stopped with an error: %s', 'wm-warp' ), $fatal['message'] ) ),
			)
		);

		return $json;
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
	 * Copies a backup among the packages. A database backup becomes an uploaded SQL file: the browser
	 * turns it into a package (command "convert" of PackageActions) and opens the import form. A ZIP of
	 * files is a package already: the browser opens the import form at once. The ZIP of a complete
	 * backup is linked too, and the browser converts its database (SqlConverter reads it from the ZIP).
	 *
	 * @param string $id Backup ID.
	 * @return array<string, string>
	 * @throws \RuntimeException When the backup cannot be restored.
	 */
	private static function restore( string $id ): array {
		$prepared = self::restore_package( $id );

		if ( $prepared['convert'] ) {
			return array(
				'package' => $prepared['package'],
				'name'    => $prepared['name'],
				'nonce'   => wp_create_nonce( PackageActions::AJAX ),
			);
		}

		return array(
			'url' => AdminPage::url(
				array(
					'tab'     => 'backups',
					'view'    => 'import',
					'package' => $prepared['package'],
				)
			),
		);
	}

	/**
	 * Copies a backup among the packages for its restore (see restore()); also used by WP-CLI.
	 *
	 * @param string $id Backup ID.
	 * @return array{package: string, name: string, convert: bool} The package, the name for the conversion and whether to convert its database first.
	 * @throws \RuntimeException When the backup cannot be restored.
	 */
	public static function restore_package( string $id ): array {
		$backup = Backups::get( $id );
		$type   = (string) ( $backup['manifest']['type'] ?? '' );

		if ( Backups::COMPLETE === $type ) {
			$database = (int) ( $backup['manifest']['database']['size'] ?? 0 );
			$free     = function_exists( 'disk_free_space' ) ? disk_free_space( Packages::dir() ) : false;

			if ( false !== $free && $free < $database * 3 ) {
				/* translators: 1: size of the database in the backup, 2: free space. */
				throw new \RuntimeException( sprintf( __( 'There is not enough free disk space on this server: the database in the backup has %1$s and its restore needs about three times as much, only %2$s is free.', 'wm-warp' ), self::size( $database ), self::size( (int) $free ) ) );
			}

			$package = Packages::new_id();

			if ( ! self::link_or_copy( $backup['path'], Packages::path( $package ), $backup['size'] ) ) {
				Packages::delete( $package );
				throw new \RuntimeException( __( 'The backup could not be copied for the restore; the disk may be full.', 'wm-warp' ) );
			}

			return array(
				'package' => $package,
				'name'    => self::file_name( $backup['manifest'] ),
				'convert' => true,
			);
		}

		if ( Backups::FILES === $type ) {
			if ( array() === (array) ( $backup['manifest']['groups'] ?? array() ) ) {
				throw new \RuntimeException( __( 'This backup has no media, plugins or themes. Download it and restore its files by hand.', 'wm-warp' ) );
			}

			$package = Packages::new_id();

			// A hard link takes no space; when the disk does not allow it, the ZIP is copied.
			if ( ! self::link_or_copy( $backup['path'], Packages::path( $package ), $backup['size'] ) ) {
				Packages::delete( $package );
				throw new \RuntimeException( __( 'The backup could not be copied for the restore; the disk may be full.', 'wm-warp' ) );
			}

			return array(
				'package' => $package,
				'name'    => self::file_name( $backup['manifest'] ),
				'convert' => false,
			);
		}

		if ( Backups::DATABASE !== $type ) {
			throw new \RuntimeException( __( 'This backup cannot be restored here.', 'wm-warp' ) );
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
			'convert' => true,
		);
	}

	/**
	 * Hard link of a file, or its copy when the disk does not allow links.
	 *
	 * @param string $from Source.
	 * @param string $to   Target.
	 * @param int    $size Size of the source.
	 */
	private static function link_or_copy( string $from, string $to, int $size ): bool {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A failed link is expected on some disks; the copy follows.
		if ( function_exists( 'link' ) && @link( $from, $to ) ) {
			return true;
		}

		$free = function_exists( 'disk_free_space' ) ? disk_free_space( dirname( $to ) ) : false;

		if ( false !== $free && $free < $size ) {
			return false;
		}

		return copy( $from, $to );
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
			Log::exception(
				'backup',
				$error,
				array(
					'command' => 'download',
					'backup'  => $id,
				)
			);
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
		header(
			'Content-Type: ' . match ( true ) {
				str_ends_with( $path, '.zip' ) => 'application/zip',
				str_ends_with( $path, '.gz' ) => 'application/gzip',
				default => 'application/sql',
			}
		);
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
	 * File name for downloading, e.g. warpa.local-database-2026-12-01-1530.sql.gz,
	 * warpa.local-files-2026-12-01-1530.zip or warpa.local-complete-2026-12-01-1530.zip.
	 *
	 * @param array<string, mixed> $manifest Manifest.
	 */
	public static function file_name( array $manifest ): string {
		$file = is_string( $manifest['file'] ?? null ) ? $manifest['file'] : '';
		$date = wp_date( 'Y-m-d-Hi', (int) ( $manifest['created'] ?? time() ) );

		if ( Backups::FILES === ( $manifest['type'] ?? '' ) ) {
			return self::host( $manifest['home'] ?? null ) . '-files-' . $date . '.zip';
		}

		if ( Backups::COMPLETE === ( $manifest['type'] ?? '' ) ) {
			return self::host( $manifest['home'] ?? null ) . '-complete-' . $date . '.zip';
		}

		return self::host( $manifest['home'] ?? null ) . '-database-' . $date . ( str_ends_with( $file, '.gz' ) ? '.sql.gz' : '.sql' );
	}

	/**
	 * Host of an address for a file name: letters, digits, dots and dashes only (sanitize_file_name()
	 * would turn "warp.akala.cz" into "warp.akala_.cz").
	 *
	 * @param mixed $url Address.
	 */
	public static function host( mixed $url ): string {
		$host = wp_parse_url( is_string( $url ) ? $url : '', PHP_URL_HOST );
		$host = is_string( $host ) ? trim( (string) preg_replace( '/[^a-z0-9.-]+/', '-', strtolower( $host ) ), '.-' ) : '';

		return '' === $host ? 'WordPress' : $host;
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
