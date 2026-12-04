<?php
/**
 * Uploading, downloading and deleting packages.
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Admin;

use WM\Warp\Migration\Runner;
use WM\Warp\Package\PackageReader;
use WM\Warp\Package\Packages;
use WM\Warp\Package\SqlConverter;
use WM\Warp\Support\Bytes;
use WM\Warp\Support\Log;
use WM\Warp\Support\Memory;

/**
 * Package requests of the admin page. Every request checks the capability and the nonce.
 *
 * - Upload (admin-ajax): the browser sends the ZIP in parts, so upload_max_filesize does not limit
 *   the package and an interrupted upload can go on (6.3). The finished file is checked before it
 *   is accepted. An SQL file (.sql, .sql.gz) is then turned into a package step by step ("convert").
 * - Download (admin-post): streamed by PHP with resuming (Range), the packages are not reachable
 *   from the web.
 * - Delete (admin-ajax and admin-post).
 */
final class PackageActions {

	public const AJAX     = 'wm_warp_package';
	public const DOWNLOAD = 'wm_warp_download';
	public const DELETE   = 'wm_warp_package_delete';

	private const MAX_CHUNK = 8 * 1024 * 1024;
	private const MIN_CHUNK = 256 * 1024;

	/**
	 * Registers hooks.
	 */
	public function register(): void {
		add_action( 'wp_ajax_' . self::AJAX, array( $this, 'ajax' ) );
		add_action( 'admin_post_' . self::DOWNLOAD, array( $this, 'download' ) );
		add_action( 'admin_post_' . self::DELETE, array( $this, 'delete' ) );
	}

	/**
	 * Size of an upload part the server accepts.
	 */
	public static function chunk_size(): int {
		$limits = array_filter(
			array(
				Bytes::from_ini( (string) ini_get( 'upload_max_filesize' ) ),
				Bytes::from_ini( (string) ini_get( 'post_max_size' ) ),
			),
			static fn( int $limit ): bool => $limit > 0
		);
		$limit  = array() === $limits ? self::MAX_CHUNK : min( $limits );

		return max( self::MIN_CHUNK, min( self::MAX_CHUNK, $limit - 64 * 1024 ) );
	}

	/**
	 * Address for downloading a package.
	 *
	 * @param string $id Package ID.
	 */
	public static function download_url( string $id ): string {
		// Not wp_nonce_url(): it escapes "&" for HTML, and the address also goes to the browser as JSON.
		return add_query_arg(
			array(
				'action'   => self::DOWNLOAD,
				'package'  => $id,
				'_wpnonce' => wp_create_nonce( self::DOWNLOAD ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * Upload and delete requests.
	 *
	 * @throws \RuntimeException When the command is unknown (sent back as an error).
	 */
	public function ajax(): void {
		if ( ! current_user_can( AdminPage::CAPABILITY ) || false === check_ajax_referer( self::AJAX, 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Your session has expired. Reload the page.', 'wm-warp' ) ), 403 );
		}

		$command = isset( $_POST['command'] ) ? sanitize_key( wp_unslash( $_POST['command'] ) ) : '';
		$id      = isset( $_POST['package'] ) ? sanitize_key( wp_unslash( $_POST['package'] ) ) : '';

		// A fatal error of PHP (memory, time) during an upload or the conversion of SQL goes into the log.
		Log::on_fatal( static fn() => Log::fatal_error( 'package', array( 'command' => $command ) ) );
		// The handler of WordPress then answers with its HTML page "critical error", which the page cannot
		// show (it would repeat the request): the answer of Warp with the reason replaces its text.
		add_filter(
			'wp_php_error_message',
			static function ( mixed $text ) use ( $command ): mixed {
				$message = self::fatal_message( $command );

				return null === $message ? $text : wp_json_encode(
					array(
						'success' => false,
						'data'    => array( 'message' => $message ),
					)
				);
			},
			20
		);

		try {
			if ( 'delete' === $command ) {
				self::guard_in_use( $id );
				Packages::delete( $id );
				wp_send_json_success( array( 'deleted' => true ) );
			}

			if ( 'upload' === $command ) {
				wp_send_json_success( $this->upload( $id ) );
			}

			if ( 'convert' === $command ) {
				wp_send_json_success( self::convert( $id ) );
			}

			throw new \RuntimeException( __( 'Unknown command.', 'wm-warp' ) );
		} catch ( \Throwable $error ) {
			Log::exception(
				'package',
				$error,
				array(
					'command' => $command,
					'package' => $id,
					// Nonce checked above.
					'file'    => isset( $_POST['name'] ) ? wp_basename( sanitize_text_field( wp_unslash( $_POST['name'] ) ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Missing
				)
			);
			wp_send_json_error( array( 'message' => $error->getMessage() ) );
		}
	}

	/**
	 * Reason of the fatal error that ended an upload or the conversion of an SQL file, null without one.
	 *
	 * @param string $command "upload" or "convert".
	 */
	public static function fatal_message( string $command ): ?string {
		$fatal = Log::fatal();

		if ( null === $fatal ) {
			return null;
		}

		$limit   = (string) ini_get( 'memory_limit' );
		$convert = 'convert' === $command;

		return match ( true ) {
			/* translators: %s: memory_limit of PHP, e.g. 256M. */
			str_contains( $fatal['message'], 'Allowed memory size' ) && $convert => sprintf( __( 'PHP of this site ran out of memory (memory_limit %s) while checking the SQL file.', 'wm-warp' ), $limit ),
			/* translators: %s: memory_limit of PHP, e.g. 256M. */
			str_contains( $fatal['message'], 'Allowed memory size' ) => sprintf( __( 'PHP of this site ran out of memory (memory_limit %s) while uploading the file.', 'wm-warp' ), $limit ),
			str_contains( $fatal['message'], 'Maximum execution time' ) && $convert => __( 'PHP of this site ran out of time while checking the SQL file.', 'wm-warp' ),
			str_contains( $fatal['message'], 'Maximum execution time' ) => __( 'PHP of this site ran out of time while uploading the file.', 'wm-warp' ),
			/* translators: %s: error message of PHP. */
			default => sprintf( __( 'PHP of this site stopped with an error: %s', 'wm-warp' ), $fatal['message'] ),
		};
	}

	/**
	 * Stores one part of an uploaded package.
	 *
	 * @param string $id Package ID; empty for the first part.
	 * @return array<string, mixed>
	 * @throws \RuntimeException When the part does not fit or the package is invalid.
	 */
	private function upload( string $id ): array {
		// Nonce checked in ajax().
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$offset = isset( $_POST['offset'] ) ? absint( $_POST['offset'] ) : 0;
		$total  = isset( $_POST['total'] ) ? absint( $_POST['total'] ) : 0;
		$name   = isset( $_POST['name'] ) ? wp_basename( sanitize_text_field( wp_unslash( $_POST['name'] ) ) ) : '';
		$file   = isset( $_FILES['chunk']['tmp_name'] ) && is_string( $_FILES['chunk']['tmp_name'] ) ? $_FILES['chunk']['tmp_name'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Temporary path from PHP, checked by is_uploaded_file().
		// phpcs:enable

		if ( '' === $file || ! is_uploaded_file( $file ) ) {
			throw new \RuntimeException( __( 'A part of the upload did not arrive. Try it again.', 'wm-warp' ) );
		}

		if ( $total <= 0 ) {
			throw new \RuntimeException( __( 'The file is empty.', 'wm-warp' ) );
		}

		if ( 0 === $offset && '' === $id ) {
			$free = function_exists( 'disk_free_space' ) ? disk_free_space( Packages::dir() ) : false;

			if ( false !== $free && $free < $total * 2 ) {
				/* translators: 1: size of the package, 2: free space. */
				throw new \RuntimeException( sprintf( __( 'There is not enough free disk space on this server: the package has %1$s and its import needs about as much again, only %2$s is free.', 'wm-warp' ), self::size( $total ), self::size( (int) $free ) ) );
			}

			$id = Packages::new_id();
		}

		$path = Packages::path( $id, '.upload' );
		clearstatcache( true, $path );
		$size = is_file( $path ) ? (int) filesize( $path ) : 0;

		if ( $size < $offset ) {
			throw new \RuntimeException( __( 'A part of the upload is missing. Start the upload again.', 'wm-warp' ) );
		}

		$data = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Uploaded temporary file.

		if ( $offset + strlen( $data ) > $total ) {
			throw new \RuntimeException( __( 'The upload is larger than announced. Start it again.', 'wm-warp' ) );
		}

		// A part sent again after a network error replaces what arrived of it before.
		$handle = fopen( $path, 'c+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Local package file.
		if ( false === $handle ) {
			throw new \RuntimeException( __( 'The folder wp-content/wm-warp is not writable.', 'wm-warp' ) );
		}
		ftruncate( $handle, $offset );
		fseek( $handle, $offset );
		$written = fwrite( $handle, $data ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Local package file.
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Local package file.

		if ( strlen( $data ) !== $written ) {
			throw new \RuntimeException( __( 'The part could not be saved; the disk may be full.', 'wm-warp' ) );
		}

		$received = $offset + strlen( $data );

		if ( $received < $total ) {
			return array(
				'package'  => $id,
				'received' => $received,
				'done'     => false,
			);
		}

		// An SQL file or a complete backup becomes a package first; the browser then sends "convert".
		if ( self::accept( $id, $name )['convert'] ) {
			return array(
				'package'  => $id,
				'received' => $received,
				'done'     => false,
				'convert'  => true,
			);
		}

		return array(
			'package'  => $id,
			'received' => $received,
			'done'     => true,
			'url'      => AdminPage::url(
				array(
					'tab'     => 'transfer',
					'view'    => 'import',
					'package' => $id,
				)
			),
		);
	}

	/**
	 * Takes over a complete upload (Packages::path( $id, '.upload' )): a ZIP package is checked and
	 * stored, an SQL file is kept for the conversion. Also used by WP-CLI (wp warp import).
	 *
	 * @param string $id   Package ID.
	 * @param string $name Original file name.
	 * @return array{convert: bool} Whether it must be converted first (SqlConverter): an SQL file or a complete backup.
	 * @throws \RuntimeException When the file is not a package or a .gz archive (it is deleted).
	 */
	public static function accept( string $id, string $name ): array {
		$path = Packages::path( $id, '.upload' );
		$sql  = self::sql_extension( $name );

		if ( '' !== $sql ) {
			if ( SqlConverter::GZ === $sql && "\x1f\x8b" !== (string) file_get_contents( $path, false, null, 0, 2 ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local package file.
				Packages::delete( $id );
				throw new \RuntimeException( __( 'The file is not a .gz archive.', 'wm-warp' ) );
			}

			rename( $path, Packages::path( $id, $sql ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Local package file.

			return array( 'convert' => true );
		}

		try {
			$manifest = Packages::read_manifest( $path );
		} catch ( \UnexpectedValueException $error ) {
			Packages::delete( $id );
			throw new \RuntimeException( $error->getMessage(), 0, $error );
		}

		rename( $path, Packages::path( $id ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Local package file.

		return array( 'convert' => is_array( $manifest['backup'] ?? null ) && is_array( $manifest['backup']['database'] ?? null ) );
	}

	/**
	 * Extension under which an uploaded SQL file is stored; empty for a ZIP package.
	 *
	 * @param string $name Name of the uploaded file.
	 */
	public static function sql_extension( string $name ): string {
		$name = strtolower( $name );

		if ( str_ends_with( $name, '.sql.gz' ) || str_ends_with( $name, '.gz' ) ) {
			return SqlConverter::GZ;
		}

		return str_ends_with( $name, '.sql' ) ? SqlConverter::SQL : '';
	}

	/**
	 * One step of turning an uploaded SQL file into a package.
	 *
	 * @param string $id ID of the uploaded file.
	 * @return array<string, mixed>
	 */
	private static function convert( string $id ): array {
		// Nonce checked in ajax().
		$name = isset( $_POST['name'] ) ? wp_basename( sanitize_text_field( wp_unslash( $_POST['name'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		Memory::prepare();
		$result = SqlConverter::step( $id, $name );

		if ( $result['done'] ) {
			Log::result(
				'package',
				'converted',
				array(
					'command' => 'convert',
					'file'    => $name,
					'package' => $result['package'],
					'text'    => $result['text'],
				)
			);
		}

		return $result + array(
			'url' => $result['done']
				? AdminPage::url(
					array(
						// The restore of a backup stays under Backups.
						'tab'     => self::restores( $result['package'] ) ? 'backups' : 'transfer',
						'view'    => 'import',
						'package' => $result['package'],
					)
				)
				: '',
		);
	}

	/**
	 * Whether a package restores a backup (a complete backup converted for the restore).
	 *
	 * @param string $id Package ID.
	 */
	private static function restores( string $id ): bool {
		try {
			return is_array( Packages::manifest( $id )['backup'] ?? null );
		} catch ( \UnexpectedValueException $error ) {
			return false;
		}
	}

	/**
	 * Streams a package for download.
	 */
	public function download(): void {
		if ( ! current_user_can( AdminPage::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'wm-warp' ), 403 );
		}

		check_admin_referer( self::DOWNLOAD );

		$id = isset( $_GET['package'] ) ? sanitize_key( wp_unslash( $_GET['package'] ) ) : '';

		try {
			$manifest = Packages::manifest( $id );
			$archive  = PackageReader::archive( $manifest, $id );

			// The restore package of a complete backup holds only its database: the ZIP of the backup is
			// what can be imported elsewhere.
			if ( $archive !== $id ) {
				$id       = $archive;
				$manifest = Packages::manifest( $id );
			}
		} catch ( \UnexpectedValueException $error ) {
			Log::exception(
				'package',
				$error,
				array(
					'command' => 'download',
					'package' => $id,
				)
			);
			wp_die( esc_html( $error->getMessage() ), 404 );
		}

		$path  = Packages::path( $id );
		$size  = (int) filesize( $path );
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

		nocache_headers();
		header( 'Content-Type: application/zip' );
		header( 'Content-Disposition: attachment; filename="' . Packages::download_name( $manifest ) . '"' );
		header( 'Content-Length: ' . ( $end - $start + 1 ) );
		header( 'Accept-Ranges: bytes' );
		header( 'X-Content-Type-Options: nosniff' );

		$handle = fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Local package file.

		if ( false !== $handle ) {
			fseek( $handle, $start );
			$left = $end - $start + 1;

			while ( $left > 0 && ! feof( $handle ) && ! connection_aborted() ) {
				$chunk = fread( $handle, max( 1, min( 1024 * 1024, $left ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Local package file.

				if ( false === $chunk || '' === $chunk ) {
					break;
				}

				echo $chunk; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Binary file contents.
				flush();
				$left -= strlen( $chunk );
			}

			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Local package file.
		}

		exit;
	}

	/**
	 * Deletes a package (list on the Export / Import tab).
	 */
	public function delete(): void {
		if ( ! current_user_can( AdminPage::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'wm-warp' ), 403 );
		}

		check_admin_referer( self::DELETE );

		$id = isset( $_POST['package'] ) ? sanitize_key( wp_unslash( $_POST['package'] ) ) : '';

		try {
			self::guard_in_use( $id );
			Packages::delete( $id );
		} catch ( \RuntimeException $error ) {
			Log::exception(
				'package',
				$error,
				array(
					'command' => 'delete',
					'package' => $id,
				)
			);
			wp_die( esc_html( $error->getMessage() ), 409 );
		}

		wp_safe_redirect( AdminPage::url( array( 'tab' => 'transfer' ) ) );
		exit;
	}

	/**
	 * Refuses to delete the package of a running export or import.
	 *
	 * @param string $id Package ID.
	 * @throws \RuntimeException When the package is in use.
	 */
	private static function guard_in_use( string $id ): void {
		$run = Runner::current();

		if ( null !== $run && Runner::RUNNING === $run['status'] && ( $run['package'] ?? '' ) === $id && time() - (int) $run['updated'] < 120 ) {
			throw new \RuntimeException( __( 'The package is being used by a running export or import.', 'wm-warp' ) );
		}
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
