<?php
/**
 * Saving settings from the migration form.
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Admin;

use WM\Warp\Sites\ConnectionStore;
use WM\Warp\Sites\SavedSettings;
use WM\Warp\Support\Log;

/**
 * Endpoint of admin-ajax.php that saves the fields of the migration form under a name (4.8).
 */
final class SavedAjax {

	public const ACTION = 'wm_warp_save_settings';

	/**
	 * Constructor.
	 *
	 * @param ConnectionStore $outgoing Sites this site connected to.
	 */
	public function __construct( private ConnectionStore $outgoing ) {}

	/**
	 * Registers hooks.
	 */
	public function register(): void {
		add_action( 'wp_ajax_' . self::ACTION, array( $this, 'handle' ) );
	}

	/**
	 * Saves the settings and answers with their ID.
	 */
	public function handle(): void {
		if ( ! current_user_can( AdminPage::CAPABILITY ) || false === check_ajax_referer( self::ACTION, 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Your session has expired. Reload the page.', 'wm-warp' ) ), 403 );
		}

		$id         = isset( $_POST['id'] ) ? sanitize_key( wp_unslash( $_POST['id'] ) ) : '';
		$connection = isset( $_POST['connection'] ) ? sanitize_key( wp_unslash( $_POST['connection'] ) ) : '';
		$direction  = isset( $_POST['direction'] ) && 'push' === $_POST['direction'] ? 'push' : 'pull';
		$name       = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '';
		$fields     = isset( $_POST['fields'] ) && is_string( $_POST['fields'] ) ? json_decode( wp_unslash( $_POST['fields'] ), true ) : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON, every pair is checked in clean_fields().

		if ( null === $this->outgoing->get( $connection ) ) {
			Log::error( 'saved_settings', 'The site is no longer connected.', array( 'connection' => $connection ) );
			wp_send_json_error( array( 'message' => __( 'The site is no longer connected.', 'wm-warp' ) ) );
		}

		try {
			$saved = SavedSettings::save( $id, $connection, $direction, $name, SavedSettings::clean_fields( is_array( $fields ) ? $fields : array() ) );
		} catch ( \RuntimeException $error ) {
			Log::error(
				'saved_settings',
				$error->getMessage(),
				array(
					'command'    => '' === $id ? 'create' : 'update',
					'connection' => $connection,
					'direction'  => $direction,
				)
			);
			wp_send_json_error( array( 'message' => $error->getMessage() ) );
		}

		wp_send_json_success(
			array(
				'id'      => $saved,
				/* translators: %s: name of the saved settings. */
				'message' => sprintf( __( 'Settings “%s” saved.', 'wm-warp' ), $name ),
			)
		);
	}
}
