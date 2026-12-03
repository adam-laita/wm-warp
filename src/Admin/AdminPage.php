<?php
/**
 * Admin page (Tools → Warp).
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Admin;

use WM\Warp\Migration\Target;
use WM\Warp\Migration\Runner;
use WM\Warp\Plugin;
use WM\Warp\Sites\ConnectionStore;
use WM\Warp\Sites\SiteIdentity;
use const WM\Warp\VERSION;

/**
 * Registers and renders the plugin admin page.
 */
final class AdminPage {

	public const SLUG       = 'wm-warp';
	public const CAPABILITY = 'manage_options';

	/**
	 * Page hook suffix returned by WordPress.
	 *
	 * @var string
	 */
	private string $hook_suffix = '';

	/**
	 * Constructor.
	 *
	 * @param SiteIdentity    $identity Identity of this site.
	 * @param ConnectionStore $outgoing Sites this site connected to.
	 * @param ConnectionStore $incoming Sites connected to this site.
	 * @param Flash           $flash    Messages from the last action.
	 */
	public function __construct(
		private SiteIdentity $identity,
		private ConnectionStore $outgoing,
		private ConnectionStore $incoming,
		private Flash $flash
	) {}

	/**
	 * Registers hooks.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_filter( 'wp_auth_check_load', array( $this, 'auth_check' ), 10, 2 );
	}

	/**
	 * Turns off the WordPress login dialog on this page. A pull that logs the user out shows its own
	 * notice instead: Confirm and Undo work without logging in, and the dialog stays blank on sites
	 * that hide wp-login.php.
	 *
	 * @param bool       $show   Whether to load the login dialog.
	 * @param \WP_Screen $screen Current screen.
	 */
	public function auth_check( bool $show, \WP_Screen $screen ): bool {
		return '' !== $this->hook_suffix && $screen->id === $this->hook_suffix ? false : $show;
	}

	/**
	 * Adds the page under Tools.
	 */
	public function add_menu(): void {
		$hook_suffix = add_management_page(
			__( 'Warp', 'wm-warp' ),
			__( 'Warp', 'wm-warp' ),
			self::CAPABILITY,
			self::SLUG,
			array( $this, 'render' )
		);

		$this->hook_suffix = is_string( $hook_suffix ) ? $hook_suffix : '';
	}

	/**
	 * Loads styles and scripts on the plugin page only.
	 *
	 * @param string $hook_suffix Current admin page.
	 */
	public function enqueue_assets( string $hook_suffix ): void {
		if ( '' === $this->hook_suffix || $hook_suffix !== $this->hook_suffix ) {
			return;
		}

		wp_enqueue_style( 'wm-warp-admin', Plugin::url( 'assets/css/admin.css' ), array(), self::asset_version( 'assets/css/admin.css' ) );
		wp_enqueue_script(
			'wm-warp-admin',
			Plugin::url( 'assets/js/admin.js' ),
			array(),
			self::asset_version( 'assets/js/admin.js' ),
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
	}

	/**
	 * Version of an asset for cache busting: plugin version and file modification time.
	 *
	 * @param string $path Path relative to the plugin folder.
	 */
	private static function asset_version( string $path ): string {
		$mtime = filemtime( dirname( \WM\Warp\PLUGIN_FILE ) . '/' . $path );

		return VERSION . ( false === $mtime ? '' : '.' . $mtime );
	}

	/**
	 * Tabs available in this version.
	 */
	private function tabs(): Tabs {
		return new Tabs(
			array(
				'sites'    => __( 'Sites', 'wm-warp' ),
				'transfer' => __( 'Export / Import', 'wm-warp' ),
				'backups'  => __( 'Backups', 'wm-warp' ),
				'settings' => __( 'Settings', 'wm-warp' ),
				'debug'    => __( 'Debug', 'wm-warp' ),
			)
		);
	}

	/**
	 * Renders the page.
	 */
	public function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'wm-warp' ) );
		}

		$tabs = $this->tabs();
		// Read-only navigation parameters, checked against known values.
		$current = $tabs->resolve( isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : null ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$view    = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$flash   = $this->flash->take();
		?>
		<div class="wrap wm-warp">
			<header class="wm-warp__header">
				<div class="wm-warp__brand">
					<h1 class="wm-warp__title"><?php esc_html_e( 'Warp', 'wm-warp' ); ?></h1>
					<p class="wm-warp__subtitle"><?php esc_html_e( 'Pull and push the database and files between your WordPress sites.', 'wm-warp' ); ?></p>
				</div>
				<p class="wm-warp__meta">
					<span class="wm-warp__meta-site"><?php echo esc_html( self::host( home_url() ) ); ?></span>
					<span class="wm-warp__meta-version">
						<?php
						/* translators: %s: Warp version. */
						echo esc_html( sprintf( __( 'Warp %s', 'wm-warp' ), VERSION ) );
						?>
					</span>
				</p>
			</header>

			<nav class="wm-warp__tabs" aria-label="<?php esc_attr_e( 'Warp sections', 'wm-warp' ); ?>">
				<ul>
					<?php foreach ( $tabs->all() as $slug => $label ) : ?>
						<li>
							<a
								href="<?php echo esc_url( self::url( 'sites' === $slug ? array() : array( 'tab' => $slug ) ) ); ?>"
								class="wm-warp__tab<?php echo $slug === $current ? ' is-active' : ''; ?>"
								<?php echo $slug === $current ? 'aria-current="page"' : ''; ?>
							><?php echo esc_html( $label ); ?></a>
						</li>
					<?php endforeach; ?>
				</ul>
			</nav>

			<div class="wm-warp__body">
			<hr class="wp-header-end">

			<?php if ( null !== $flash ) : ?>
				<div class="notice notice-<?php echo esc_attr( $flash['type'] ); ?> inline wm-warp__notice" role="<?php echo 'error' === $flash['type'] ? 'alert' : 'status'; ?>">
					<p><?php echo esc_html( $flash['message'] ); ?></p>
				</div>
			<?php endif; ?>

			<?php $this->render_pending(); ?>

			<div class="wm-warp__content">
				<?php
				$connection = in_array( $view, array( 'migrate', 'edit' ), true ) && isset( $_GET['connection'] ) ? $this->outgoing->get( sanitize_key( wp_unslash( $_GET['connection'] ) ) ) : null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$direction  = isset( $_GET['direction'] ) && Runner::PUSH === $_GET['direction'] ? Runner::PUSH : Runner::PULL; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

				$package = isset( $_GET['package'] ) ? sanitize_key( wp_unslash( $_GET['package'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

				if ( 'backups' === $current && 'import' === $view ) {
					// Restore of a files backup: the import form under the Backups tab.
					( new MigrationView( $this->identity ) )->render_import( $package );
				} elseif ( 'backups' === $current ) {
					( new BackupsView() )->render();
				} elseif ( 'debug' === $current ) {
					( new DebugView( $this->identity ) )->render();
				} elseif ( 'settings' === $current ) {
					( new SettingsView( $this->identity, $this->incoming ) )->render();
				} elseif ( 'transfer' === $current && 'export' === $view ) {
					( new MigrationView( $this->identity ) )->render_export();
				} elseif ( 'transfer' === $current && 'import' === $view ) {
					( new MigrationView( $this->identity ) )->render_import( $package );
				} elseif ( 'transfer' === $current ) {
					( new TransferView() )->render();
				} elseif ( null !== $connection && 'edit' === $view ) {
					( new SitesView( $this->outgoing ) )->render_edit( $connection, $flash );
				} elseif ( null !== $connection ) {
					( new MigrationView( $this->identity ) )->render( $connection, $direction );
				} elseif ( 'connect' === $view ) {
					( new SitesView( $this->outgoing ) )->render_connect( $flash );
				} else {
					( new SitesView( $this->outgoing ) )->render_list();
				}
				?>
			</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Notice about a migration waiting for confirmation, with Confirm and Undo.
	 */
	private function render_pending(): void {
		$run    = Runner::current();
		$import = Target::pending();

		if ( null !== $run && Runner::DONE === $run['status'] && Runner::IMPORT === $run['direction'] ) {
			$scope = 'run';
			/* translators: 1: domain of the exported site, 2: date and time. */
			$text = sprintf( __( 'The import of the package from %1$s (%2$s) waits for confirmation. The previous data of this site are kept aside until then.', 'wm-warp' ), (string) $run['host'], self::date( (int) $run['finished'] ) );
		} elseif ( null !== $run && Runner::DONE === $run['status'] && Runner::EXPORT !== $run['direction'] ) {
			$scope = 'run';
			$text  = Runner::PULL === $run['direction']
				/* translators: 1: domain of the other site, 2: date and time. */
				? sprintf( __( 'The pull from %1$s (%2$s) waits for confirmation. The previous data of this site are kept aside until then.', 'wm-warp' ), (string) $run['host'], self::date( (int) $run['finished'] ) )
				/* translators: 1: domain of the other site, 2: date and time. */
				: sprintf( __( 'The push to %1$s (%2$s) waits for confirmation. The previous data of that site are kept aside until then.', 'wm-warp' ), (string) $run['host'], self::date( (int) $run['finished'] ) );
		} elseif ( null !== $import ) {
			$scope = 'import';
			/* translators: 1: name of the other site, 2: date and time. */
			$text = sprintf( __( 'The migration from %1$s (%2$s) waits for confirmation. The previous data of this site are kept aside until then.', 'wm-warp' ), $import['source'], self::date( $import['finished'] ) );
		} else {
			return;
		}
		$buttons = array(
			'confirm'  => __( 'Confirm', 'wm-warp' ),
			'rollback' => __( 'Undo', 'wm-warp' ),
		);
		?>
		<div class="wm-warp__pending" role="status">
			<span class="dashicons dashicons-backup" aria-hidden="true"></span>
			<p><?php echo esc_html( $text ); ?></p>
			<div class="wm-warp__pending-actions">
				<?php foreach ( $buttons as $command => $label ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="<?php echo esc_attr( Actions::PENDING ); ?>">
						<input type="hidden" name="scope" value="<?php echo esc_attr( $scope ); ?>">
						<input type="hidden" name="command" value="<?php echo esc_attr( $command ); ?>">
						<?php wp_nonce_field( Actions::PENDING ); ?>
						<button type="submit" class="button<?php echo 'confirm' === $command ? ' button-primary' : ''; ?>"><?php echo esc_html( $label ); ?></button>
					</form>
				<?php endforeach; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * URL of the admin page.
	 *
	 * @param array<string, string> $args Query arguments.
	 */
	public static function url( array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => self::SLUG ), $args ), admin_url( 'tools.php' ) );
	}

	/**
	 * Host of an address for display, e.g. warpb.local.
	 *
	 * @param string $url Address.
	 */
	public static function host( string $url ): string {
		$host = wp_parse_url( $url, PHP_URL_HOST );

		return is_string( $host ) ? $host : $url;
	}

	/**
	 * Formats a time for display.
	 *
	 * @param int $time Unix time; 0 for never.
	 */
	public static function date( int $time ): string {
		if ( 0 === $time ) {
			return '—';
		}

		return (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $time );
	}
}
