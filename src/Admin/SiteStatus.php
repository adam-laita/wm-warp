<?php
/**
 * Current Warp version of connected sites.
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Admin;

use WM\Warp\Api\ClientError;
use WM\Warp\Sites\ConnectionStore;
use WM\Warp\Sites\Connector;
use WM\Warp\Sites\SiteIdentity;
use WM\Warp\Support\Log;

/**
 * Endpoint of admin-ajax.php the list of sites asks for every site after the page loads: a handshake
 * with the site refreshes its stored environment, so the version badge follows updates of Warp there.
 */
final class SiteStatus {

	public const ACTION = 'wm_warp_site_status';

	/**
	 * Constructor.
	 *
	 * @param SiteIdentity    $identity Identity of this site.
	 * @param ConnectionStore $outgoing Sites this site connected to.
	 */
	public function __construct( private SiteIdentity $identity, private ConnectionStore $outgoing ) {}

	/**
	 * Registers hooks.
	 */
	public function register(): void {
		add_action( 'wp_ajax_' . self::ACTION, array( $this, 'handle' ) );
	}

	/**
	 * Handles a request.
	 */
	public function handle(): void {
		if ( ! current_user_can( AdminPage::CAPABILITY ) || false === check_ajax_referer( self::ACTION, 'nonce', false ) ) {
			wp_send_json_error( null, 403 );
		}

		$id         = isset( $_POST['connection'] ) ? sanitize_text_field( wp_unslash( $_POST['connection'] ) ) : '';
		$connection = $this->outgoing->get( $id );

		if ( null === $connection ) {
			wp_send_json_error( null, 404 );
		}

		try {
			( new Connector( $this->identity, $this->outgoing ) )->handshake( $connection );
		} catch ( ClientError $error ) {
			// Repeated failures of the same site only raise the count of one log entry.
			Log::warning(
				'status',
				$error->getMessage(),
				array(
					'peer'    => $connection->url,
					'reason'  => $error->reason,
					'details' => $error->details,
				)
			);
			wp_send_json_success(
				array(
					'version'    => '',
					'compatible' => 'protocol' !== $error->reason,
					'reachable'  => false,
					'message'    => $error->getMessage(),
				)
			);
		}

		// The site may have been disconnected meanwhile (another tab); do not bring it back.
		if ( $this->outgoing->exists_now( $id ) ) {
			$this->outgoing->save( $connection );
		}

		wp_send_json_success(
			array(
				'version'    => SitesView::remote_version( $connection ),
				'compatible' => true,
				'reachable'  => true,
				'message'    => '',
			)
		);
	}
}
