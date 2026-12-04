<?php
/**
 * Sites tab.
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Admin;

use WM\Warp\Migration\History;
use WM\Warp\Migration\Runner;
use WM\Warp\Sites\Connection;
use WM\Warp\Sites\ConnectionStore;
use WM\Warp\Sites\SavedSettings;
use const WM\Warp\VERSION;

/**
 * List of connected sites and the form for connecting a new one.
 */
final class SitesView {

	/**
	 * Constructor.
	 *
	 * @param ConnectionStore $outgoing Sites this site connected to.
	 */
	public function __construct( private ConnectionStore $outgoing ) {}

	/**
	 * Warp version of the other site from the last handshake, or an empty string.
	 *
	 * @param Connection $connection Connection.
	 */
	public static function remote_version( Connection $connection ): string {
		return isset( $connection->remote['version'] ) && is_string( $connection->remote['version'] ) ? $connection->remote['version'] : '';
	}

	/**
	 * Entries of the history on one page.
	 */
	private const HISTORY_PAGE = 20;

	/**
	 * Renders the list of sites and the history of migrations.
	 */
	public function render_list(): void {
		$connections = $this->outgoing->all();
		$last        = History::last_by_site();
		$history     = History::entries();
		$connect_url = AdminPage::url( array( 'view' => 'connect' ) );

		if ( array() === $connections ) {
			?>
			<section class="wm-warp__card wm-warp__empty">
				<span class="wm-warp__empty-icon dashicons dashicons-admin-site-alt3" aria-hidden="true"></span>
				<h2><?php esc_html_e( 'No sites connected yet', 'wm-warp' ); ?></h2>
				<p><?php esc_html_e( 'Connect another site with Warp installed, then pull or push its database and files in a few clicks.', 'wm-warp' ); ?></p>
				<p class="wm-warp__empty-action">
					<a class="button button-primary button-hero" href="<?php echo esc_url( $connect_url ); ?>"><?php esc_html_e( 'Connect a new site', 'wm-warp' ); ?></a>
				</p>
				<p class="description"><?php esc_html_e( 'You will need the key of the other site: Tools → Warp → Settings on that site.', 'wm-warp' ); ?></p>
			</section>
			<?php
			return;
		}
		?>
		<section class="wm-warp__card">
			<header class="wm-warp__card-head">
				<h2>
					<?php esc_html_e( 'Connected sites', 'wm-warp' ); ?>
					<span class="wm-warp__count"><?php echo esc_html( (string) count( $connections ) ); ?></span>
				</h2>
				<a class="button button-primary" href="<?php echo esc_url( $connect_url ); ?>"><span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span> <?php esc_html_e( 'Connect a new site', 'wm-warp' ); ?></a>
			</header>

			<ul class="wm-warp__sites" data-wm-warp-status data-ajax="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>" data-action="<?php echo esc_attr( SiteStatus::ACTION ); ?>" data-nonce="<?php echo esc_attr( wp_create_nonce( SiteStatus::ACTION ) ); ?>" data-version="<?php echo esc_attr( VERSION ); ?>" data-incompatible="<?php esc_attr_e( 'Incompatible version', 'wm-warp' ); ?>" data-unreachable="<?php esc_attr_e( 'Unreachable', 'wm-warp' ); ?>">
			<?php foreach ( $connections as $connection ) : ?>
				<?php
				$remote_version = self::remote_version( $connection );
				$migrate        = static fn( string $direction ): string => AdminPage::url(
					array(
						'view'       => 'migrate',
						'connection' => $connection->id,
						'direction'  => $direction,
					)
				);
				?>
				<li class="wm-warp__site" data-connection="<?php echo esc_attr( $connection->id ); ?>">
					<div class="wm-warp__site-row">
					<span class="wm-warp__site-icon dashicons dashicons-admin-site-alt3" aria-hidden="true"></span>
					<div class="wm-warp__site-main">
						<a class="wm-warp__site-host" href="<?php echo esc_url( $connection->url ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $connection->host() ); ?></a>
						<?php self::render_environment( $connection ); ?>
						<span class="wm-warp__badge" data-wm-warp-version title="<?php esc_attr_e( 'The other site has a different version of Warp.', 'wm-warp' ); ?>" data-title="<?php esc_attr_e( 'The other site has a different version of Warp.', 'wm-warp' ); ?>" data-label="<?php /* translators: %s: Warp version on the other site. */ echo esc_attr( __( 'Warp %s', 'wm-warp' ) ); ?>"<?php echo '' === $remote_version || VERSION === $remote_version ? ' hidden' : ''; ?>>
							<?php
							/* translators: %s: Warp version on the other site. */
							echo esc_html( sprintf( __( 'Warp %s', 'wm-warp' ), $remote_version ) );
							?>
						</span>
						<span class="wm-warp__site-name">
							<?php
							echo esc_html(
								sprintf(
									/* translators: 1: name of the site, 2: date of connecting. */
									__( '%1$s · connected %2$s', 'wm-warp' ),
									$connection->display_name(),
									AdminPage::date( $connection->created )
								)
							);
							?>
						</span>
						<?php if ( isset( $last[ $connection->id ] ) ) : ?>
							<span class="wm-warp__site-last">
								<?php
								echo esc_html(
									sprintf(
										/* translators: 1: action (Pull, Push), 2: how long ago, e.g. "2 hours", 3: result. */
										__( '%1$s %2$s ago · %3$s', 'wm-warp' ),
										self::action_label( $last[ $connection->id ]['direction'] ),
										human_time_diff( $last[ $connection->id ]['started'] ),
										self::status_label( $last[ $connection->id ]['status'] )
									)
								);
								?>
							</span>
						<?php endif; ?>
					</div>
					<div class="wm-warp__site-actions">
						<a class="button button-primary wm-warp__go" href="<?php echo esc_url( $migrate( 'pull' ) ); ?>"><span class="dashicons dashicons-download" aria-hidden="true"></span> <?php esc_html_e( 'Pull', 'wm-warp' ); ?></a>
						<a class="button wm-warp__go" href="<?php echo esc_url( $migrate( 'push' ) ); ?>"><span class="dashicons dashicons-upload" aria-hidden="true"></span> <?php esc_html_e( 'Push', 'wm-warp' ); ?></a>
						<a class="button-link wm-warp__edit" href="
						<?php
						echo esc_url(
							AdminPage::url(
								array(
									'view'       => 'edit',
									'connection' => $connection->id,
								)
							)
						);
						?>
																	"><?php esc_html_e( 'Edit', 'wm-warp' ); ?></a>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-wm-warp-confirm="<?php echo esc_attr( sprintf( /* translators: %s: name of the site. */ __( 'Disconnect %s? To connect it again you will need its key.', 'wm-warp' ), $connection->host() ) ); ?>">
							<input type="hidden" name="action" value="<?php echo esc_attr( Actions::DISCONNECT ); ?>">
							<input type="hidden" name="connection" value="<?php echo esc_attr( $connection->id ); ?>">
							<?php wp_nonce_field( Actions::DISCONNECT ); ?>
							<button type="submit" class="button-link wm-warp__danger"><?php esc_html_e( 'Disconnect', 'wm-warp' ); ?></button>
						</form>
					</div>
					</div>
					<?php self::render_saved( $connection, $history ); ?>
				</li>
			<?php endforeach; ?>
			</ul>
		</section>
		<?php
		$this->render_history( $connections, $history );
	}

	/**
	 * Colored label of the environment of a site (Production in red), nothing without one.
	 *
	 * @param Connection $connection Site.
	 */
	public static function render_environment( Connection $connection ): void {
		$label = $connection->environment_label();

		if ( '' === $label ) {
			return;
		}
		?>
		<span class="wm-warp__env wm-warp__env--<?php echo esc_attr( $connection->environment ); ?>"><?php echo esc_html( $label ); ?></span>
		<?php
	}

	/**
	 * Renders the form for editing a connected site.
	 *
	 * @param Connection                                                                                            $connection Site.
	 * @param array{type: string, message: string, field: string, form: array<string, string>, reason: string}|null $flash      Result of the last attempt.
	 */
	public function render_edit( Connection $connection, ?array $flash ): void {
		$form        = 'error' === ( $flash['type'] ?? '' ) ? $flash['form'] : array();
		$field       = $flash['field'] ?? '';
		$name        = $form['name'] ?? $connection->display_name();
		$environment = $form['environment'] ?? $connection->environment;
		$auth_user   = $form['auth_user'] ?? $connection->auth_user;
		$ip          = $form['ip'] ?? $connection->ip;
		$verify_tls  = isset( $form['verify_tls'] ) ? '1' === $form['verify_tls'] : $connection->verify_tls;
		?>
		<p class="wm-warp__back"><a href="<?php echo esc_url( AdminPage::url() ); ?>"><span class="dashicons dashicons-arrow-left-alt2" aria-hidden="true"></span> <?php esc_html_e( 'Sites', 'wm-warp' ); ?></a></p>
		<section class="wm-warp__card wm-warp__connect">
			<header class="wm-warp__card-head">
				<h2>
					<?php
					/* translators: %s: domain of the site. */
					echo esc_html( sprintf( __( 'Edit %s', 'wm-warp' ), $connection->host() ) );
					?>
				</h2>
			</header>

			<form class="wm-warp__card-body" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( Actions::EDIT_SITE ); ?>">
				<input type="hidden" name="connection" value="<?php echo esc_attr( $connection->id ); ?>">
				<?php wp_nonce_field( Actions::EDIT_SITE ); ?>

				<div class="wm-warp__field">
					<label for="wm-warp-name"><?php esc_html_e( 'Name', 'wm-warp' ); ?></label>
					<input type="text" id="wm-warp-name" name="name" value="<?php echo esc_attr( $name ); ?>" class="regular-text" maxlength="100" aria-describedby="wm-warp-name-help">
					<p id="wm-warp-name-help" class="description">
						<?php
						/* translators: %s: name of the other site. */
						echo esc_html( sprintf( __( 'Your own name of the site in Warp. Leave empty to use the name of the site “%s”.', 'wm-warp' ), $connection->name ) );
						?>
					</p>
				</div>

				<fieldset class="wm-warp__field">
					<legend><?php esc_html_e( 'Environment', 'wm-warp' ); ?></legend>
					<p class="description"><?php esc_html_e( 'A colored label in the list of sites and in the migration form, so you do not push to production by mistake.', 'wm-warp' ); ?></p>
					<div class="wm-warp__envs">
						<label><input type="radio" name="environment" value=""<?php checked( '', $environment ); ?>> <?php esc_html_e( 'No label', 'wm-warp' ); ?></label>
						<?php foreach ( Connection::environments() as $value => $label ) : ?>
							<label><input type="radio" name="environment" value="<?php echo esc_attr( $value ); ?>"<?php checked( $value, $environment ); ?>> <span class="wm-warp__env wm-warp__env--<?php echo esc_attr( $value ); ?>"><?php echo esc_html( $label ); ?></span></label>
						<?php endforeach; ?>
					</div>
				</fieldset>

				<fieldset class="wm-warp__field wm-warp__auth<?php echo 'auth' === $field ? ' wm-warp__field--error' : ''; ?>">
					<legend><?php esc_html_e( 'Server password (optional)', 'wm-warp' ); ?></legend>
					<p class="description"><?php esc_html_e( 'Only when the site is protected by a server password (HTTP authentication). An empty user name removes the password.', 'wm-warp' ); ?></p>
					<div class="wm-warp__row">
						<label for="wm-warp-auth-user">
							<span><?php esc_html_e( 'User name', 'wm-warp' ); ?></span>
							<input type="text" id="wm-warp-auth-user" name="auth_user" value="<?php echo esc_attr( $auth_user ); ?>" autocomplete="off"<?php echo 'auth' === $field ? ' aria-invalid="true"' : ''; ?>>
						</label>
						<label for="wm-warp-auth-password">
							<span><?php esc_html_e( 'Password', 'wm-warp' ); ?></span>
							<input type="password" id="wm-warp-auth-password" name="auth_password" value="" autocomplete="new-password" placeholder="<?php echo esc_attr( '' === $connection->auth_password ? '' : __( 'unchanged', 'wm-warp' ) ); ?>"<?php echo 'auth' === $field ? ' aria-invalid="true"' : ''; ?>>
						</label>
					</div>
				</fieldset>

				<div class="wm-warp__field<?php echo 'ip' === $field ? ' wm-warp__field--error' : ''; ?>">
					<label for="wm-warp-ip"><?php esc_html_e( 'IP address of the other server', 'wm-warp' ); ?></label>
					<input type="text" id="wm-warp-ip" name="ip" value="<?php echo esc_attr( $ip ); ?>" class="regular-text" inputmode="decimal" autocomplete="off" aria-describedby="wm-warp-ip-help"<?php echo 'ip' === $field ? ' aria-invalid="true"' : ''; ?>>
					<p id="wm-warp-ip-help" class="description"><?php esc_html_e( 'Only when moving a site to another hosting with the same domain: Warp then connects to this server instead of the one the domain leads to. Leave empty otherwise.', 'wm-warp' ); ?></p>
				</div>

				<div class="wm-warp__field">
					<label>
						<input type="checkbox" name="verify_tls" value="1"<?php checked( $verify_tls ); ?>>
						<?php esc_html_e( 'Check the HTTPS certificate', 'wm-warp' ); ?>
					</label>
					<p class="description"><?php esc_html_e( 'Turn off only when you know why the certificate is invalid, e.g. a local site or a new hosting before the domain is moved. Warp data stay signed and encrypted.', 'wm-warp' ); ?></p>
				</div>

				<p class="description"><?php esc_html_e( 'When you change how Warp reaches the site, it tries the connection first and saves only when it works.', 'wm-warp' ); ?></p>

				<p class="wm-warp__buttons">
					<button type="submit" class="button button-primary button-large"><?php esc_html_e( 'Save changes', 'wm-warp' ); ?></button>
					<a class="button" href="<?php echo esc_url( AdminPage::url() ); ?>"><?php esc_html_e( 'Cancel', 'wm-warp' ); ?></a>
				</p>
			</form>
		</section>
		<?php
	}

	/**
	 * Saved settings of a site under its row, each ready to run with one click.
	 *
	 * @param Connection                 $connection Site.
	 * @param list<array<string, mixed>> $history    History of migrations, newest first.
	 */
	private static function render_saved( Connection $connection, array $history ): void {
		$saved = SavedSettings::all( $connection->id );

		if ( array() === $saved ) {
			return;
		}
		?>
		<ul class="wm-warp__saved" aria-label="<?php esc_attr_e( 'Saved settings', 'wm-warp' ); ?>">
			<?php foreach ( $saved as $entry ) : ?>
				<?php
				$url = static fn( bool $run ): string => AdminPage::url(
					array_merge(
						array(
							'view'       => 'migrate',
							'connection' => $connection->id,
							'direction'  => $entry['direction'],
							'saved'      => $entry['id'],
						),
						$run ? array( 'run' => '1' ) : array()
					)
				);
				$ran = 0;
				foreach ( $history as $run_entry ) {
					if ( ( $run_entry['saved'] ?? '' ) === $entry['id'] ) {
						$ran = (int) $run_entry['started'];
						break;
					}
				}
				$push = 'push' === $entry['direction'];
				?>
				<li class="wm-warp__saved-item">
					<span class="dashicons <?php echo esc_attr( $push ? 'dashicons-upload' : 'dashicons-download' ); ?>" aria-hidden="true"></span>
					<div class="wm-warp__saved-main">
						<strong><?php echo esc_html( $entry['name'] ); ?></strong>
						<span class="wm-warp__muted">
							<?php
							echo esc_html(
								implode(
									' · ',
									array_filter(
										array(
											self::action_label( $entry['direction'] ),
											self::contents( $entry['fields'] ),
											0 === $ran
												? __( 'not run yet', 'wm-warp' )
												/* translators: %s: how long ago, e.g. "2 hours". */
												: sprintf( __( 'last run %s ago', 'wm-warp' ), human_time_diff( $ran ) ),
										)
									)
								)
							);
							?>
						</span>
					</div>
					<div class="wm-warp__saved-actions">
						<a class="button button-small<?php echo $push ? '' : ' button-primary'; ?>" href="<?php echo esc_url( $url( true ) ); ?>"><?php esc_html_e( 'Run', 'wm-warp' ); ?></a>
						<a class="button-link" href="<?php echo esc_url( $url( false ) ); ?>"><?php esc_html_e( 'Edit', 'wm-warp' ); ?></a>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-wm-warp-confirm="<?php echo esc_attr( sprintf( /* translators: %s: name of the saved settings. */ __( 'Delete the settings “%s”?', 'wm-warp' ), $entry['name'] ) ); ?>">
							<input type="hidden" name="action" value="<?php echo esc_attr( Actions::DELETE_SAVED ); ?>">
							<input type="hidden" name="saved" value="<?php echo esc_attr( $entry['id'] ); ?>">
							<?php wp_nonce_field( Actions::DELETE_SAVED ); ?>
							<button type="submit" class="button-link wm-warp__danger"><?php esc_html_e( 'Delete', 'wm-warp' ); ?></button>
						</form>
					</div>
				</li>
			<?php endforeach; ?>
		</ul>
		<?php
	}

	/**
	 * History of migrations, exports and imports, filtered by site and in pages.
	 *
	 * @param Connection[]               $connections Connected sites.
	 * @phpstan-param list<Connection> $connections
	 * @param list<array<string, mixed>> $history     History, newest first.
	 */
	private function render_history( array $connections, array $history ): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Filter and page of a list; nothing changes.
		$site = isset( $_GET['history_site'] ) ? sanitize_key( wp_unslash( $_GET['history_site'] ) ) : '';
		$page = isset( $_GET['history_page'] ) ? max( 1, absint( $_GET['history_page'] ) ) : 1;
		// phpcs:enable

		if ( '' !== $site ) {
			$history = array_values( array_filter( $history, static fn( array $entry ): bool => $site === $entry['connection'] ) );
		}

		$pages   = max( 1, (int) ceil( count( $history ) / self::HISTORY_PAGE ) );
		$page    = min( $page, $pages );
		$entries = array_slice( $history, ( $page - 1 ) * self::HISTORY_PAGE, self::HISTORY_PAGE );
		$names   = array();
		foreach ( SavedSettings::all() as $saved ) {
			$names[ $saved['id'] ] = $saved['name'];
		}
		?>
		<section class="wm-warp__card wm-warp__runs" id="wm-warp-history">
			<header class="wm-warp__card-head">
				<h2><?php esc_html_e( 'History', 'wm-warp' ); ?></h2>
				<?php if ( count( $connections ) > 1 ) : ?>
					<form method="get" action="<?php echo esc_url( admin_url( 'tools.php' ) ); ?>" class="wm-warp__history-filter">
						<input type="hidden" name="page" value="<?php echo esc_attr( AdminPage::SLUG ); ?>">
						<label for="wm-warp-history-site" class="screen-reader-text"><?php esc_html_e( 'Site', 'wm-warp' ); ?></label>
						<select id="wm-warp-history-site" name="history_site" data-wm-warp-autosubmit>
							<option value=""><?php esc_html_e( 'All sites', 'wm-warp' ); ?></option>
							<?php foreach ( $connections as $connection ) : ?>
								<option value="<?php echo esc_attr( $connection->id ); ?>"<?php selected( $site, $connection->id ); ?>><?php echo esc_html( $connection->host() ); ?></option>
							<?php endforeach; ?>
						</select>
						<noscript><button type="submit" class="button"><?php esc_html_e( 'Filter', 'wm-warp' ); ?></button></noscript>
					</form>
				<?php endif; ?>
			</header>
			<?php if ( array() === $entries ) : ?>
				<p class="wm-warp__card-body wm-warp__muted"><?php esc_html_e( 'No migration yet.', 'wm-warp' ); ?></p>
			<?php else : ?>
				<div class="wm-warp__table-wrap">
				<table class="widefat striped wm-warp__history">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( 'Date', 'wm-warp' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Site', 'wm-warp' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Action', 'wm-warp' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Contents', 'wm-warp' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Size', 'wm-warp' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Duration', 'wm-warp' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Result', 'wm-warp' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Started by', 'wm-warp' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $entries as $entry ) : ?>
							<?php
							$seconds = max( 0, (int) $entry['finished'] - (int) $entry['started'] );
							$saved   = $names[ (string) $entry['saved'] ] ?? '';
							?>
							<tr>
								<td><?php echo esc_html( AdminPage::date( (int) $entry['started'] ) ); ?></td>
								<td><?php echo esc_html( (string) $entry['host'] ); ?></td>
								<td>
									<?php echo esc_html( self::action_label( (string) $entry['direction'] ) ); ?>
									<?php if ( '' !== $saved ) : ?>
										<span class="wm-warp__muted">· <?php echo esc_html( $saved ); ?></span>
									<?php endif; ?>
								</td>
								<td><?php echo esc_html( self::groups_label( (bool) $entry['database'], (array) $entry['files'] ) ); ?></td>
								<td><?php echo esc_html( self::size( (int) $entry['bytes'] ) ); ?></td>
								<td><?php echo esc_html( 0 === (int) $entry['finished'] ? '—' : self::duration( $seconds ) ); ?></td>
								<td>
									<span class="wm-warp__run-status wm-warp__run-status--<?php echo esc_attr( (string) $entry['status'] ); ?>"<?php echo '' !== $entry['error'] ? ' title="' . esc_attr( (string) $entry['error'] ) . '"' : ''; ?>><?php echo esc_html( self::status_label( (string) $entry['status'] ) ); ?></span>
								</td>
								<td><?php echo esc_html( '' === $entry['user'] ? '—' : (string) $entry['user'] ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				</div>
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
												'history_site' => $site,
												'history_page' => (string) $number,
											)
										)
									) . '#wm-warp-history'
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
	 * Name of an action.
	 *
	 * @param string $direction Direction of the run.
	 */
	private static function action_label( string $direction ): string {
		return match ( $direction ) {
			Runner::PUSH   => __( 'Push', 'wm-warp' ),
			Runner::EXPORT => __( 'Export', 'wm-warp' ),
			Runner::IMPORT => __( 'Import', 'wm-warp' ),
			default        => __( 'Pull', 'wm-warp' ),
		};
	}

	/**
	 * Result of a run.
	 *
	 * @param string $status Status of the run.
	 */
	private static function status_label( string $status ): string {
		return match ( $status ) {
			Runner::DONE        => __( 'waiting for confirmation', 'wm-warp' ),
			Runner::CONFIRMED   => __( 'confirmed', 'wm-warp' ),
			Runner::ROLLED_BACK => __( 'undone', 'wm-warp' ),
			Runner::CANCELLED   => __( 'cancelled', 'wm-warp' ),
			Runner::FAILED      => __( 'failed', 'wm-warp' ),
			default             => __( 'running', 'wm-warp' ),
		};
	}

	/**
	 * What a run transferred: Database, Media, Themes, Plugins.
	 *
	 * @param bool         $database Whether the database was transferred.
	 * @param array<mixed> $files    File groups.
	 */
	private static function groups_label( bool $database, array $files ): string {
		$labels = array(
			'uploads' => __( 'Media', 'wm-warp' ),
			'themes'  => __( 'Themes', 'wm-warp' ),
			'plugins' => __( 'Plugins', 'wm-warp' ),
		);
		$parts  = $database ? array( __( 'Database', 'wm-warp' ) ) : array();

		foreach ( $files as $group ) {
			if ( is_string( $group ) && isset( $labels[ $group ] ) ) {
				$parts[] = $labels[ $group ];
			}
		}

		return array() === $parts ? '—' : implode( ', ', $parts );
	}

	/**
	 * What saved settings transfer, from their form fields.
	 *
	 * @param list<array{0: string, 1: string}> $fields Form fields.
	 */
	private static function contents( array $fields ): string {
		$files = array();
		foreach ( array( 'uploads', 'themes', 'plugins' ) as $group ) {
			if ( array() !== SavedSettings::values( $fields, 'files_' . $group ) ) {
				$files[] = $group;
			}
		}

		return self::groups_label( array() !== SavedSettings::values( $fields, 'database' ), $files );
	}

	/**
	 * Size of transferred data for display.
	 *
	 * @param int $bytes Bytes.
	 */
	private static function size( int $bytes ): string {
		$size = $bytes > 0 ? size_format( $bytes, 1 ) : false;

		return false === $size ? '—' : $size;
	}

	/**
	 * Duration for display.
	 *
	 * @param int $seconds Seconds.
	 */
	private static function duration( int $seconds ): string {
		if ( $seconds < 60 ) {
			/* translators: %d: number of seconds. */
			return sprintf( __( '%d s', 'wm-warp' ), $seconds );
		}

		/* translators: 1: minutes, 2: seconds. */
		return sprintf( __( '%1$d min %2$d s', 'wm-warp' ), intdiv( $seconds, 60 ), $seconds % 60 );
	}

	/**
	 * Renders the form for connecting a new site.
	 *
	 * @param array{type: string, message: string, field: string, form: array<string, string>, reason: string}|null $flash Result of the last attempt.
	 */
	public function render_connect( ?array $flash ): void {
		$form    = $flash['form'] ?? array();
		$field   = $flash['field'] ?? '';
		$reason  = $flash['reason'] ?? '';
		$ip      = $form['ip'] ?? '';
		$ip_open = '' !== $ip || 'ip' === $field;
		?>
		<p class="wm-warp__back"><a href="<?php echo esc_url( AdminPage::url() ); ?>"><span class="dashicons dashicons-arrow-left-alt2" aria-hidden="true"></span> <?php esc_html_e( 'Sites', 'wm-warp' ); ?></a></p>
		<section class="wm-warp__card wm-warp__connect">
			<header class="wm-warp__card-head">
				<h2><?php esc_html_e( 'Connect a new site', 'wm-warp' ); ?></h2>
			</header>

			<form class="wm-warp__card-body" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( Actions::CONNECT ); ?>">
				<?php wp_nonce_field( Actions::CONNECT ); ?>

				<div class="wm-warp__field<?php echo 'key' === $field ? ' wm-warp__field--error' : ''; ?>">
					<label for="wm-warp-key"><?php esc_html_e( 'Key of the other site', 'wm-warp' ); ?></label>
					<textarea id="wm-warp-key" name="key" rows="3" required spellcheck="false" autocomplete="off" aria-describedby="wm-warp-key-help"<?php echo 'key' === $field ? ' aria-invalid="true"' : ''; ?>><?php echo esc_textarea( $form['key'] ?? '' ); ?></textarea>
					<p id="wm-warp-key-help" class="description"><?php esc_html_e( 'On the other site: Tools → Warp → Settings → Copy.', 'wm-warp' ); ?></p>
				</div>

				<fieldset class="wm-warp__field wm-warp__auth<?php echo 'auth' === $field ? ' wm-warp__field--error' : ''; ?>">
					<legend><?php esc_html_e( 'Server password (optional)', 'wm-warp' ); ?></legend>
					<p class="description"><?php esc_html_e( 'Fill in only when the other site is protected by a server password (HTTP authentication), typically a development or staging site.', 'wm-warp' ); ?></p>
					<div class="wm-warp__row">
						<label for="wm-warp-auth-user">
							<span><?php esc_html_e( 'User name', 'wm-warp' ); ?></span>
							<input type="text" id="wm-warp-auth-user" name="auth_user" value="<?php echo esc_attr( $form['auth_user'] ?? '' ); ?>" autocomplete="off"<?php echo 'auth' === $field ? ' aria-invalid="true"' : ''; ?>>
						</label>
						<label for="wm-warp-auth-password">
							<span><?php esc_html_e( 'Password', 'wm-warp' ); ?></span>
							<input type="password" id="wm-warp-auth-password" name="auth_password" value="<?php echo esc_attr( $form['auth_password'] ?? '' ); ?>" autocomplete="new-password"<?php echo 'auth' === $field ? ' aria-invalid="true"' : ''; ?>>
						</label>
					</div>
				</fieldset>

				<details class="wm-warp__field wm-warp__advanced<?php echo 'ip' === $field ? ' wm-warp__field--error' : ''; ?>"<?php echo $ip_open ? ' open' : ''; ?> data-wm-warp-probe data-ajax="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>" data-action="<?php echo esc_attr( ConnectProbe::ACTION ); ?>" data-nonce="<?php echo esc_attr( wp_create_nonce( ConnectProbe::ACTION ) ); ?>">
					<summary><?php esc_html_e( 'Moving a site to another hosting with the same domain?', 'wm-warp' ); ?></summary>
					<label for="wm-warp-ip"><?php esc_html_e( 'IP address of the other server', 'wm-warp' ); ?></label>
					<input type="text" id="wm-warp-ip" name="ip" value="<?php echo esc_attr( $ip ); ?>" class="regular-text" inputmode="decimal" autocomplete="off" aria-describedby="wm-warp-ip-help wm-warp-ip-cloudflare"<?php echo 'ip' === $field ? ' aria-invalid="true"' : ''; ?>>
					<p id="wm-warp-ip-help" class="description"><?php esc_html_e( 'Warp then connects to this server instead of the one the domain leads to, like an entry in the hosts file on your computer. Leave empty otherwise.', 'wm-warp' ); ?></p>
					<div id="wm-warp-ip-cloudflare" aria-live="polite">
						<p class="wm-warp__hint" data-wm-warp-probe-ip hidden><?php esc_html_e( 'This IP address belongs to Cloudflare. Enter the IP address of the hosting behind Cloudflare instead.', 'wm-warp' ); ?></p>
						<p class="wm-warp__hint" data-wm-warp-probe-site hidden>
							<?php esc_html_e( 'This site is behind Cloudflare. Enter the IP address of the hosting, not of Cloudflare.', 'wm-warp' ); ?>
							<span class="wm-warp__hint-more"><?php esc_html_e( 'You find it in Cloudflare under DNS as the A record of the domain, or in the details from the hosting.', 'wm-warp' ); ?></span>
						</p>
					</div>
				</details>

				<?php if ( 'tls' === $reason ) : ?>
					<div class="wm-warp__field wm-warp__insecure">
						<label>
							<input type="checkbox" name="allow_insecure" value="1">
							<?php esc_html_e( 'Connect anyway, without checking the certificate', 'wm-warp' ); ?>
						</label>
						<p class="description"><?php esc_html_e( 'Use only when you know why the certificate is invalid, e.g. a new hosting before the domain is moved. Warp data stay signed and encrypted; only the server password could be exposed.', 'wm-warp' ); ?></p>
					</div>
				<?php endif; ?>

				<p class="wm-warp__buttons">
					<button type="submit" class="button button-primary button-large"><?php esc_html_e( 'Connect', 'wm-warp' ); ?></button>
					<a class="button" href="<?php echo esc_url( AdminPage::url() ); ?>"><?php esc_html_e( 'Cancel', 'wm-warp' ); ?></a>
				</p>
			</form>
		</section>
		<?php
	}
}
