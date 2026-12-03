<?php
/**
 * Debug tab.
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Admin;

use WM\Warp\Api\Environment;
use WM\Warp\Sites\SiteIdentity;
use WM\Warp\Support\Log;
use WM\Warp\Support\LogEntry;
use const WM\Warp\VERSION;

/**
 * The log of Warp for solving problems with an agent (4.12): errors, warnings and results of runs,
 * each with its details, and a text for the agent with the entry, the other entries of the same run
 * and the environment of this site. The log never holds secrets (LogEntry::redact).
 */
final class DebugView {

	/**
	 * Entries on one page.
	 */
	private const PAGE = 50;

	/**
	 * Constructor.
	 *
	 * @param SiteIdentity $identity Identity of this site.
	 */
	public function __construct( private SiteIdentity $identity ) {}

	/**
	 * Renders the tab.
	 */
	public function render(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Filter and page of a list; nothing changes.
		$all  = isset( $_GET['log'] ) && 'all' === $_GET['log'];
		$page = isset( $_GET['log_page'] ) ? max( 1, absint( $_GET['log_page'] ) ) : 1;
		// phpcs:enable

		$entries = array_reverse( Log::entries() );

		if ( ! $all ) {
			$entries = array_values( array_filter( $entries, static fn( array $entry ): bool => Log::RESULT !== ( $entry['level'] ?? '' ) ) );
		}

		$pages  = max( 1, (int) ceil( count( $entries ) / self::PAGE ) );
		$page   = min( $page, $pages );
		$shown  = array_slice( $entries, ( $page - 1 ) * self::PAGE, self::PAGE );
		$by_run = array();
		foreach ( $entries as $entry ) {
			if ( is_string( $entry['run'] ?? null ) && '' !== $entry['run'] ) {
				$by_run[ $entry['run'] ][] = $entry;
			}
		}
		$debug = defined( 'WM_WARP_DEBUG' ) && constant( 'WM_WARP_DEBUG' );
		$file  = Log::path();
		$size  = null !== $file && is_readable( $file ) ? (int) filesize( $file ) : 0;
		?>
		<section class="wm-warp__card wm-warp__debug" data-wm-warp-debug data-copied="<?php esc_attr_e( 'Copied', 'wm-warp' ); ?>" data-copy-failed="<?php esc_attr_e( 'Copying failed; select the text in the details and copy it by hand.', 'wm-warp' ); ?>">
			<header class="wm-warp__card-head">
				<h2>
					<?php esc_html_e( 'Log', 'wm-warp' ); ?>
					<span class="wm-warp__count"><?php echo esc_html( (string) count( $entries ) ); ?></span>
				</h2>
				<div class="wm-warp__debug-tools">
					<a class="button<?php echo $all ? '' : ' is-active'; ?>" href="<?php echo esc_url( AdminPage::url( array( 'tab' => 'debug' ) ) ); ?>"<?php echo $all ? '' : ' aria-current="true"'; ?>><?php esc_html_e( 'Errors and warnings', 'wm-warp' ); ?></a>
					<a class="button<?php echo $all ? ' is-active' : ''; ?>" href="
					<?php
					echo esc_url(
						AdminPage::url(
							array(
								'tab' => 'debug',
								'log' => 'all',
							)
						)
					);
					?>
									"<?php echo $all ? ' aria-current="true"' : ''; ?>><?php esc_html_e( 'Everything, with results of runs', 'wm-warp' ); ?></a>
					<?php if ( $size > 0 ) : ?>
						<a class="button" href="<?php echo esc_url( wp_nonce_url( add_query_arg( array( 'action' => Actions::DOWNLOAD_LOG ), admin_url( 'admin-post.php' ) ), Actions::DOWNLOAD_LOG ) ); ?>"><span class="dashicons dashicons-download" aria-hidden="true"></span> <?php esc_html_e( 'Download the log', 'wm-warp' ); ?></a>
					<?php endif; ?>
				</div>
			</header>

			<div class="wm-warp__card-body wm-warp__debug-intro">
				<p class="description"><?php esc_html_e( 'Errors of all functions of Warp with what happened, where and in which environment, on this site and, for a migration, on the other site too. Copy an entry for an agent (AI) and paste it into the conversation; passwords, keys and transferred data are never in the log.', 'wm-warp' ); ?></p>
				<p class="description">
					<?php
					echo esc_html(
						$debug
							? __( 'Detailed logging of every request is on (WM_WARP_DEBUG in wp-config.php). Turn it off when the problem is solved.', 'wm-warp' )
							: __( 'Detailed logging of every request is off; an agent turns it on with the constant WM_WARP_DEBUG in wp-config.php.', 'wm-warp' )
					);
					?>
				</p>
			</div>

			<?php if ( array() === $shown ) : ?>
				<p class="wm-warp__card-body wm-warp__muted"><?php echo esc_html( $all ? __( 'The log is empty.', 'wm-warp' ) : __( 'No errors or warnings.', 'wm-warp' ) ); ?></p>
			<?php else : ?>
				<pre hidden data-wm-warp-debug-head><?php echo esc_html( $this->head() ); ?></pre>
				<ol class="wm-warp__log">
					<?php foreach ( $shown as $entry ) : ?>
						<?php
						$level   = is_string( $entry['level'] ?? null ) ? $entry['level'] : '';
						$run     = is_string( $entry['run'] ?? null ) ? $entry['run'] : '';
						$related = array_values( array_filter( $by_run[ $run ] ?? array(), static fn( array $other ): bool => $other !== $entry ) );
						$count   = (int) ( $entry['count'] ?? 1 );
						?>
						<li class="wm-warp__log-entry wm-warp__log-entry--<?php echo esc_attr( $level ); ?>">
							<div class="wm-warp__log-row">
								<span class="wm-warp__log-level"><?php echo esc_html( self::level_label( $level ) ); ?></span>
								<span class="wm-warp__log-time"><?php echo esc_html( self::time( $entry ) ); ?></span>
								<code class="wm-warp__log-action"><?php echo esc_html( self::text( $entry, 'action' ) ); ?></code>
								<?php if ( '' !== self::text( $entry, 'peer' ) ) : ?>
									<span class="wm-warp__muted"><?php echo esc_html( AdminPage::host( self::text( $entry, 'peer' ) ) ); ?></span>
								<?php endif; ?>
								<?php if ( '' !== self::text( $entry, 'phase' ) ) : ?>
									<span class="wm-warp__muted">
										<?php
										/* translators: %s: phase of the run, e.g. "tables". */
										echo esc_html( sprintf( __( 'phase %s', 'wm-warp' ), self::text( $entry, 'phase' ) ) );
										?>
									</span>
								<?php endif; ?>
								<?php if ( $count > 1 ) : ?>
									<span class="wm-warp__badge">
										<?php
										/* translators: %d: how many times the same error happened. */
										echo esc_html( sprintf( __( '%d×', 'wm-warp' ), $count ) );
										?>
									</span>
								<?php endif; ?>
								<button type="button" class="button button-small wm-warp__log-copy" data-wm-warp-copy><span class="dashicons dashicons-clipboard" aria-hidden="true"></span> <?php esc_html_e( 'Copy for agent', 'wm-warp' ); ?></button>
							</div>
							<p class="wm-warp__log-message"><?php echo esc_html( self::text( $entry, 'message' ) ); ?></p>
							<details>
								<summary><?php esc_html_e( 'Details', 'wm-warp' ); ?></summary>
								<pre data-wm-warp-entry><?php echo esc_html( self::json( $entry ) ); ?></pre>
								<?php if ( array() !== $related ) : ?>
									<p class="description">
										<?php
										/* translators: %d: number of entries. */
										echo esc_html( sprintf( _n( '%d more entry of the same run is copied with it.', '%d more entries of the same run are copied with it.', count( $related ), 'wm-warp' ), count( $related ) ) );
										?>
									</p>
									<pre hidden data-wm-warp-related><?php echo esc_html( implode( "\n\n", array_map( array( self::class, 'json' ), $related ) ) ); ?></pre>
								<?php endif; ?>
							</details>
						</li>
					<?php endforeach; ?>
				</ol>
				<?php if ( $pages > 1 ) : ?>
					<p class="wm-warp__pages">
						<?php for ( $number = 1; $number <= $pages; $number++ ) : ?>
							<?php if ( $number === $page ) : ?>
								<span class="is-current" aria-current="page"><?php echo esc_html( (string) $number ); ?></span>
							<?php else : ?>
								<a href="
								<?php
								echo esc_url(
									AdminPage::url(
										array_filter(
											array(
												'tab'      => 'debug',
												'log'      => $all ? 'all' : '',
												'log_page' => (string) $number,
											)
										)
									)
								);
								?>
											"><?php echo esc_html( (string) $number ); ?></a>
							<?php endif; ?>
						<?php endfor; ?>
					</p>
				<?php endif; ?>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * Start of the text for the agent: what it is and the environment of this site.
	 */
	private function head(): string {
		return implode(
			"\n",
			array(
				'WM Warp ' . VERSION . ' – log entry for troubleshooting',
				'Site: ' . AdminPage::host( home_url() ),
				'Log file: wp-content/wm-warp/logs/ (JSON Lines); detailed request log with WM_WARP_DEBUG.',
				'',
				'Environment of this site:',
				self::json( (array) LogEntry::redact( Environment::describe( $this->identity->site_id(), true ) ) ),
			)
		);
	}

	/**
	 * Pretty JSON of an entry.
	 *
	 * @param array<mixed> $data Data.
	 */
	private static function json( array $data ): string {
		$json = wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );

		return false === $json ? '' : $json;
	}

	/**
	 * Text value of an entry.
	 *
	 * @param array<mixed> $entry Entry.
	 * @param string       $key   Key.
	 */
	private static function text( array $entry, string $key ): string {
		return is_string( $entry[ $key ] ?? null ) ? $entry[ $key ] : '';
	}

	/**
	 * Local time of an entry, with the last repeat.
	 *
	 * @param array<mixed> $entry Entry.
	 */
	private static function time( array $entry ): string {
		$time = strtotime( self::text( $entry, 'time' ) );
		$last = strtotime( self::text( $entry, 'last' ) );
		$text = AdminPage::date( false === $time ? 0 : $time );

		if ( false !== $last && $last !== $time ) {
			/* translators: %s: date and time of the last repeat. */
			$text .= ' ' . sprintf( __( '(last %s)', 'wm-warp' ), AdminPage::date( $last ) );
		}

		return $text;
	}

	/**
	 * Name of a level.
	 *
	 * @param string $level Level.
	 */
	private static function level_label( string $level ): string {
		return match ( $level ) {
			Log::ERROR   => __( 'Error', 'wm-warp' ),
			Log::WARNING => __( 'Warning', 'wm-warp' ),
			default      => __( 'Result', 'wm-warp' ),
		};
	}
}
