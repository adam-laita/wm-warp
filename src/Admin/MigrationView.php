<?php
/**
 * Migration form, progress and result.
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Admin;

use WM\Warp\Api\Client;
use WM\Warp\Api\ClientError;
use WM\Warp\Api\Endpoint;
use WM\Warp\Api\Environment;
use WM\Warp\Database\Catalog;
use WM\Warp\Database\ContentChanges;
use WM\Warp\Database\DbOptions;
use WM\Warp\Database\ReplaceRule;
use WM\Warp\Database\Schema;
use WM\Warp\Files\Groups;
use WM\Warp\Files\Items;
use WM\Warp\Files\Presets;
use WM\Warp\Migration\Rules;
use WM\Warp\Migration\Runner;
use WM\Warp\Package\PackageReader;
use WM\Warp\Package\Packages;
use WM\Warp\Sites\Connection;
use WM\Warp\Sites\SavedSettings;
use WM\Warp\Sites\SiteIdentity;
use WM\Warp\Support\Log;

/**
 * Form of a pull, push, export or import. The browser runs it through MigrationAjax and shows the
 * progress and the result in the same page. Export and import use the same form as a migration (6.1);
 * the package takes the place of the other site.
 */
final class MigrationView {

	/**
	 * Constructor.
	 *
	 * @param SiteIdentity $identity Identity of this site.
	 */
	public function __construct( private SiteIdentity $identity ) {}

	/**
	 * Renders the pull or push page of a connected site.
	 *
	 * @param Connection $connection Other site.
	 * @param string     $direction  Runner::PULL or Runner::PUSH.
	 */
	public function render( Connection $connection, string $direction ): void {
		$pull   = Runner::PULL === $direction;
		$local  = Environment::describe( $this->identity->site_id() );
		$remote = $connection->remote;
		$source = $pull ? $remote : $local;
		$target = $pull ? $local : $remote;
		$host   = $connection->host();
		$error  = '';
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Which saved settings fill the form; a run still needs the nonce of the form.
		$saved = SavedSettings::get( isset( $_GET['saved'] ) ? sanitize_key( wp_unslash( $_GET['saved'] ) ) : '' );
		$run   = isset( $_GET['run'] ) && '1' === $_GET['run'];
		// phpcs:enable
		if ( null !== $saved && ( $saved['connection'] !== $connection->id || $saved['direction'] !== $direction ) ) {
			$saved = null;
		}
		$tables  = array();
		$items   = array();
		$others  = array();
		$content = null;
		$since   = ContentChanges::last_sync_with( $connection->id );

		try {
			$tables = $pull ? $this->remote_tables( $connection ) : Schema::tables();
			$items  = $this->items( $connection, $pull );
			// Tables of the target of a push, for the summary of the smart options (4.13, 4.14), and its changed content (4.14).
			$others = $pull ? Schema::tables() : $this->remote_tables( $connection, $since, $content );
			if ( $pull ) {
				$content = self::local_content( $since );
			}
		} catch ( ClientError $exception ) {
			$error = $exception->getMessage();
			Log::exception(
				$direction,
				$exception,
				array(
					'peer'  => $connection->url,
					'phase' => 'form',
				)
			);
		}

		$this->render_page(
			array(
				'kind'       => $direction,
				/* translators: %s: domain of the other site. */
				'title'      => $pull ? sprintf( __( 'Pull from %s', 'wm-warp' ), $host ) : sprintf( __( 'Push to %s', 'wm-warp' ), $host ),
				'back'       => AdminPage::url(),
				'back_label' => __( 'Sites', 'wm-warp' ),
				'switch'     => AdminPage::url(
					array(
						'view'       => 'migrate',
						'connection' => $connection->id,
						'direction'  => $pull ? Runner::PUSH : Runner::PULL,
					)
				),
				'source'     => array( AdminPage::host( self::text( $source, 'home' ) ), $pull ? __( 'remote site', 'wm-warp' ) : __( 'this site', 'wm-warp' ) ),
				'target'     => array( AdminPage::host( self::text( $target, 'home' ) ), $pull ? __( 'this site', 'wm-warp' ) : __( 'remote site', 'wm-warp' ) ),
				'hidden'     => array(
					'connection' => $connection->id,
					'direction'  => $direction,
				),
				'error'      => $error,
				'tables'     => $tables,
				'prefix'     => self::text( $source, 'prefix' ),
				'rules'      => array_merge(
					Rules::domain( self::text( $source, 'home' ), self::text( $target, 'home' ) ),
					array_slice( Rules::path( self::text( $source, 'path' ), self::text( $target, 'path' ) ), 0, 1 )
				),
				'protocol'   => Rules::protocol( self::text( $target, 'home' ) ),
				'https'      => str_starts_with( self::text( $target, 'home' ), 'https://' ),
				'items'      => $items,
				'host'       => $host,
				'site'       => $connection,
				'open_url'   => $pull ? '' : $connection->url,
				'saved'      => $saved,
				'autostart'  => null !== $saved && $run,
				'content'    => $content,
				'smart'      => self::smart( $tables, self::text( $source, 'prefix' ), $others, self::text( $target, 'prefix' ), self::active( $items['plugins_target'] ?? array() ) ),
			)
		);
	}

	/**
	 * What the smart options would keep (4.13 B, C, 4.14), one short line for each.
	 *
	 * @param array[]  $source_tables Tables of the source.
	 * @phpstan-param list<array{name: string, rows: int, bytes: int}> $source_tables
	 * @param string   $source_prefix Table prefix of the source.
	 * @param array[]  $target_tables Tables of the target.
	 * @phpstan-param list<array{name: string, rows: int, bytes: int}> $target_tables
	 * @param string   $target_prefix Table prefix of the target.
	 * @param string[] $plugins       Active plugins of the target.
	 * @phpstan-param list<string> $plugins
	 * @return array{logs: string, env: string, protect: string}
	 */
	private static function smart( array $source_tables, string $source_prefix, array $target_tables, string $target_prefix, array $plugins ): array {
		$source_names = array_map( static fn( array $table ): string => $table['name'], $source_tables );
		$target_names = array_map( static fn( array $table ): string => $table['name'], $target_tables );

		$logs  = array_values( array_unique( array_merge( Catalog::labels_by_tables( Catalog::LOGS, $source_names, $source_prefix ), Catalog::labels_by_tables( Catalog::LOGS, $target_names, $target_prefix ) ) ) );
		$kept  = Catalog::kept_tables( $source_names, $source_prefix, array( Catalog::LOGS ) );
		$bytes = 0;
		foreach ( $source_tables as $table ) {
			if ( in_array( $table['name'], $kept, true ) ) {
				$bytes += $table['bytes'];
			}
		}

		$env     = Catalog::labels_by_plugins( $plugins );
		$protect = Catalog::labels_by_tables( Catalog::PROTECT, $target_names, $target_prefix );

		return array(
			'logs'    => match ( true ) {
				array() === $logs => __( 'The sites have no known logs or caches.', 'wm-warp' ),
				/* translators: %s: names of plugins. */
				0 === $bytes      => sprintf( __( 'Found: %s', 'wm-warp' ), implode( ', ', $logs ) ),
				/* translators: 1: names of plugins, 2: size on the source. */
				default           => sprintf( __( 'Found: %1$s · %2$s on the source', 'wm-warp' ), implode( ', ', $logs ), size_format( $bytes, 1 ) ),
			},
			'env'     => array() === $env
				? __( 'The target has no known licences or settings of its environment.', 'wm-warp' )
				/* translators: %s: names of plugins. */
				: sprintf( __( 'On the target: %s', 'wm-warp' ), implode( ', ', $env ) ),
			'protect' => array() === $protect
				? __( 'The target has no known data of visitors.', 'wm-warp' )
				/* translators: %s: names of plugins and data. */
				: sprintf( __( 'On the target: %s', 'wm-warp' ), implode( ', ', $protect ) ),
		);
	}

	/**
	 * Folders of the active plugins in a list of plugins (Items::plugins(), files/items).
	 *
	 * @param array<mixed> $plugins Plugins.
	 * @return list<string>
	 */
	private static function active( array $plugins ): array {
		$active = array();
		foreach ( $plugins as $plugin ) {
			if ( is_array( $plugin ) && true === ( $plugin['active'] ?? false ) && is_string( $plugin['item'] ?? null ) ) {
				$active[] = $plugin['item'];
			}
		}

		return $active;
	}

	/**
	 * Renders the export form of this site.
	 */
	public function render_export(): void {
		$local = Environment::describe( $this->identity->site_id() );

		$this->render_page(
			array(
				'kind'       => Runner::EXPORT,
				'title'      => __( 'Export this site to a package', 'wm-warp' ),
				'back'       => AdminPage::url( array( 'tab' => 'transfer' ) ),
				'back_label' => __( 'Export / Import', 'wm-warp' ),
				'switch'     => '',
				'source'     => array( AdminPage::host( self::text( $local, 'home' ) ), __( 'this site', 'wm-warp' ) ),
				'target'     => array( __( 'ZIP package', 'wm-warp' ), __( 'to download', 'wm-warp' ) ),
				'hidden'     => array( 'kind' => Runner::EXPORT ),
				'error'      => '',
				'tables'     => Schema::tables(),
				'prefix'     => self::text( $local, 'prefix' ),
				'rules'      => array(),
				'protocol'   => array(),
				'https'      => false,
				'items'      => array(
					'plugins_source' => Items::plugins(),
					'plugins_target' => array(),
					'themes_source'  => Items::themes(),
					'themes_target'  => array(),
				),
				'host'       => '',
				'open_url'   => '',
			)
		);
	}

	/**
	 * Renders the import form of an uploaded package.
	 *
	 * @param string $package Package ID.
	 */
	public function render_import( string $package ): void {
		$back = AdminPage::url( array( 'tab' => 'transfer' ) );

		try {
			$manifest = Packages::manifest( $package );
		} catch ( \UnexpectedValueException $exception ) {
			Log::exception(
				'import',
				$exception,
				array(
					'package' => $package,
					'phase'   => 'form',
				)
			);
			?>
			<div class="notice notice-error inline" role="alert"><p><?php echo esc_html( $exception->getMessage() ); ?></p></div>
			<p><a class="button" href="<?php echo esc_url( $back ); ?>"><?php esc_html_e( 'Back', 'wm-warp' ); ?></a></p>
			<?php
			return;
		}

		$local    = Environment::describe( $this->identity->site_id() );
		$source   = is_array( $manifest['source'] ?? null ) ? $manifest['source'] : array();
		$items    = PackageReader::items( $manifest );
		$tables   = PackageReader::choose_tables( $manifest, array( 'mode' => Schema::MODE_ALL ) )['all'];
		$files    = PackageReader::files( $manifest );
		$sql      = 'sql' === self::text( $source, 'origin' );
		$backup   = is_array( $manifest['backup'] ?? null );
		$complete = $backup && is_array( $manifest['backup']['database'] ?? null );
		$notice   = '';

		if ( $sql ) {
			$notice = '' === self::text( $source, 'home' )
				? __( 'The address of the original site was not found in the SQL file. Add a row to the find & replace with the old address, for example //old-site.com → //this-site.com.', 'wm-warp' )
				: __( 'The SQL file does not say in which folder the original site was. If the database contains paths to files, add a row with the old path to the find & replace.', 'wm-warp' );
		}

		$this->render_page(
			array(
				'kind'       => Runner::IMPORT,
				'title'      => match ( true ) {
					$complete => __( 'Restore a complete backup into this site', 'wm-warp' ),
					$backup => __( 'Restore a backup of files into this site', 'wm-warp' ),
					$sql    => __( 'Import an SQL file into this site', 'wm-warp' ),
					default => __( 'Import a package into this site', 'wm-warp' ),
				},
				'back'       => $backup ? AdminPage::url( array( 'tab' => 'backups' ) ) : $back,
				'back_label' => $backup ? __( 'Backups', 'wm-warp' ) : __( 'Export / Import', 'wm-warp' ),
				'restore'    => $backup,
				'switch'     => '',
				'notice'     => $notice,
				'same'       => ! $sql || '' !== self::text( $source, 'home' ),
				'source'     => array(
					'' !== self::text( $source, 'home' ) ? AdminPage::host( self::text( $source, 'home' ) ) : self::text( $source, 'file' ),
					$sql
						/* translators: %s: name of the SQL file. */
						? sprintf( __( 'SQL file %s', 'wm-warp' ), self::text( $source, 'file' ) )
						: sprintf(
							/* translators: %s: date and time of the export or backup. */
							$backup ? __( 'backup from %s', 'wm-warp' ) : __( 'package from %s', 'wm-warp' ),
							AdminPage::date( (int) ( $manifest['created'] ?? 0 ) )
						),
				),
				'target'     => array( AdminPage::host( self::text( $local, 'home' ) ), __( 'this site', 'wm-warp' ) ),
				'hidden'     => array(
					'kind'    => Runner::IMPORT,
					'package' => $package,
				),
				'error'      => '',
				'tables'     => $tables,
				'prefix'     => self::text( $source, 'prefix' ),
				'rules'      => array_merge(
					Rules::domain( self::text( $source, 'home' ), self::text( $local, 'home' ) ),
					array_slice( Rules::path( self::text( $source, 'path' ), self::text( $local, 'path' ) ), 0, 1 )
				),
				'protocol'   => Rules::protocol( self::text( $local, 'home' ) ),
				'https'      => str_starts_with( self::text( $local, 'home' ), 'https://' ),
				'items'      => array(
					'plugins_source' => self::list( $items[ Groups::PLUGINS ] ?? null ),
					'plugins_target' => Items::plugins(),
					'themes_source'  => self::list( $items[ Groups::THEMES ] ?? null ),
					'themes_target'  => Items::themes(),
				),
				'available'  => array_merge( array() === $tables ? array() : array( 'database' ), array_keys( $files ) ),
				'host'       => AdminPage::host( self::text( $source, 'home' ) ),
				'open_url'   => '',
				'smart'      => self::smart( $tables, self::text( $source, 'prefix' ), Schema::tables(), self::text( $local, 'prefix' ), self::active( Items::plugins() ) ),
			)
		);
	}

	/**
	 * Renders the form, progress and result.
	 *
	 * @param array<string, mixed> $page What to show (see the callers).
	 */
	private function render_page( array $page ): void {
		$kind      = (string) $page['kind'];
		$here      = in_array( $kind, array( Runner::PULL, Runner::IMPORT ), true );
		$export    = Runner::EXPORT === $kind;
		$available = isset( $page['available'] ) ? (array) $page['available'] : array( 'database', Groups::UPLOADS, Groups::THEMES, Groups::PLUGINS );
		$tables    = (array) $page['tables'];
		$prefix    = (string) $page['prefix'];
		$prefixed  = array_filter( $tables, static fn( array $table ): bool => str_starts_with( $table['name'], $prefix ) );
		$rules     = (array) $page['rules'];
		$host      = (string) $page['host'];
		$icon      = $here ? 'dashicons-download' : 'dashicons-upload';
		$saved     = is_array( $page['saved'] ?? null ) ? $page['saved'] : null;
		$savable   = in_array( $kind, array( Runner::PULL, Runner::PUSH ), true );
		$submit    = match ( $kind ) {
			Runner::EXPORT => __( 'Create the package', 'wm-warp' ),
			Runner::IMPORT => __( 'Import into this site', 'wm-warp' ),
			default        => (string) $page['title'],
		};
		$noun = match ( $kind ) {
			Runner::EXPORT => 'export',
			Runner::IMPORT => 'import',
			default        => 'migration',
		};
		?>
		<p class="wm-warp__back"><a href="<?php echo esc_url( (string) $page['back'] ); ?>"><span class="dashicons dashicons-arrow-left-alt2" aria-hidden="true"></span> <?php echo esc_html( (string) $page['back_label'] ); ?></a></p>
		<div class="wm-warp__migration" data-wm-warp-migration data-kind="<?php echo esc_attr( $kind ); ?>" data-ajax="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>" data-nonce="<?php echo esc_attr( wp_create_nonce( MigrationAjax::ACTION ) ); ?>" data-package-nonce="<?php echo esc_attr( $export ? wp_create_nonce( PackageActions::AJAX ) : '' ); ?>" data-leave="<?php echo esc_attr( $export ? __( 'The export is still running. Leaving the page stops it.', 'wm-warp' ) : __( 'The migration is still running. Leaving the page stops it.', 'wm-warp' ) ); ?>" data-network-start="<?php echo esc_attr( $export ? __( 'The connection to this site was interrupted and the export did not start. Check your internet connection and try again.', 'wm-warp' ) : __( 'The connection to this site was interrupted and the migration did not start. Check your internet connection and try again.', 'wm-warp' ) ); ?>" data-network-lost="<?php esc_attr_e( 'The connection to this site was interrupted and could not be restored. The work on the server may have gone on: reload the page to see the state.', 'wm-warp' ); ?>" data-network-command="<?php esc_attr_e( 'The connection to this site was interrupted. Reload the page and try again.', 'wm-warp' ); ?>"
		<?php
		if ( null !== $saved ) :
			?>
			data-saved-fields="<?php echo esc_attr( (string) wp_json_encode( $saved['fields'] ) ); ?>"<?php endif; ?><?php echo ! empty( $page['autostart'] ) ? ' data-autostart' : ''; ?>>
			<div class="wm-warp__migration-head">
				<h2>
					<?php echo esc_html( (string) $page['title'] ); ?>
					<?php
					if ( ( $page['site'] ?? null ) instanceof Connection ) {
						SitesView::render_environment( $page['site'] );
					}
					?>
				</h2>
				<?php if ( '' !== (string) $page['switch'] ) : ?>
					<div class="wm-warp__switch" role="group" aria-label="<?php esc_attr_e( 'Direction', 'wm-warp' ); ?>">
						<?php foreach ( array( Runner::PULL, Runner::PUSH ) as $option ) : ?>
							<?php
							$option_icon = Runner::PULL === $option ? 'dashicons-download' : 'dashicons-upload';
							$label       = Runner::PULL === $option ? __( 'Pull', 'wm-warp' ) : __( 'Push', 'wm-warp' );
							?>
							<?php if ( $option === $kind ) : ?>
								<span class="is-active" aria-current="true"><span class="dashicons <?php echo esc_attr( $option_icon ); ?>" aria-hidden="true"></span> <?php echo esc_html( $label ); ?></span>
							<?php else : ?>
								<a href="<?php echo esc_url( (string) $page['switch'] ); ?>"><span class="dashicons <?php echo esc_attr( $option_icon ); ?>" aria-hidden="true"></span> <?php echo esc_html( $label ); ?></a>
							<?php endif; ?>
						<?php endforeach; ?>
					</div>
				<?php endif; ?>
			</div>

			<div class="wm-warp__route">
				<?php foreach ( array( 'source', 'target' ) as $side ) : ?>
					<?php if ( 'target' === $side ) : ?>
						<span class="wm-warp__route-arrow dashicons dashicons-arrow-right-alt" aria-hidden="true"></span>
					<?php endif; ?>
					<div class="wm-warp__route-site wm-warp__route-site--<?php echo esc_attr( $side ); ?>">
						<span class="wm-warp__route-label"><?php echo esc_html( 'source' === $side ? __( 'Source', 'wm-warp' ) : ( $export ? __( 'Target', 'wm-warp' ) : __( 'Target, will be replaced', 'wm-warp' ) ) ); ?></span>
						<strong><?php echo esc_html( (string) $page[ $side ][0] ); ?></strong>
						<span class="wm-warp__muted"><?php echo esc_html( (string) $page[ $side ][1] ); ?></span>
					</div>
				<?php endforeach; ?>
			</div>

			<?php if ( '' !== (string) $page['error'] ) : ?>
				<div class="notice notice-error inline" role="alert"><p><?php echo esc_html( (string) $page['error'] ); ?></p></div>
				<p><a class="button" href="<?php echo esc_url( (string) $page['back'] ); ?>"><?php esc_html_e( 'Back to sites', 'wm-warp' ); ?></a></p>
			</div>
				<?php
				return;
			endif;
			?>

			<?php if ( null !== $saved ) : ?>
				<p class="wm-warp__saved-note">
					<span class="dashicons dashicons-saved" aria-hidden="true"></span>
					<?php
					echo esc_html(
						sprintf(
							/* translators: %s: name of the saved settings. */
							empty( $page['autostart'] ) ? __( 'Saved settings “%s”: change what you need and save the changes, or start right away.', 'wm-warp' ) : __( 'Saved settings “%s”', 'wm-warp' ),
							$saved['name']
						)
					);
					?>
				</p>
			<?php endif; ?>

			<?php if ( '' !== (string) ( $page['notice'] ?? '' ) ) : ?>
				<div class="notice notice-warning inline"><p><?php echo esc_html( (string) $page['notice'] ); ?></p></div>
			<?php endif; ?>

			<form class="wm-warp__migration-form" data-wm-warp-migration-form>
				<?php foreach ( (array) $page['hidden'] as $name => $value ) : ?>
					<input type="hidden" name="<?php echo esc_attr( (string) $name ); ?>" value="<?php echo esc_attr( (string) $value ); ?>">
				<?php endforeach; ?>
				<?php if ( null !== $saved ) : ?>
					<input type="hidden" name="saved" value="<?php echo esc_attr( $saved['id'] ); ?>">
				<?php endif; ?>

				<?php if ( in_array( 'database', $available, true ) ) : ?>
				<fieldset class="wm-warp__section" data-wm-warp-group>
					<legend><label><input type="checkbox" name="database" value="1" checked data-wm-warp-group-toggle> <span class="dashicons dashicons-database" aria-hidden="true"></span> <?php esc_html_e( 'Database', 'wm-warp' ); ?></label></legend>
					<div class="wm-warp__section-body" data-wm-warp-group-body>
					<?php self::render_content( is_array( $page['content'] ?? null ) ? $page['content'] : null, (string) $page['target'][0] ); ?>
					<label class="wm-warp__choice">
						<input type="radio" name="mode" value="<?php echo esc_attr( Schema::MODE_PREFIX ); ?>" checked>
						<?php
						/* translators: 1: table prefix, 2: number of tables. */
						echo esc_html( sprintf( __( 'All tables with the prefix %1$s (%2$d)', 'wm-warp' ), $prefix, count( $prefixed ) ) );
						?>
					</label>
					<label class="wm-warp__choice">
						<input type="radio" name="mode" value="<?php echo esc_attr( Schema::MODE_ALL ); ?>">
						<?php
						echo esc_html(
							Runner::IMPORT === $kind
								/* translators: %d: number of tables. */
								? sprintf( __( 'All tables in the package (%d)', 'wm-warp' ), count( $tables ) )
								/* translators: %d: number of tables. */
								: sprintf( __( 'All tables in the database (%d)', 'wm-warp' ), count( $tables ) )
						);
						?>
					</label>
					<label class="wm-warp__choice">
						<input type="radio" name="mode" value="<?php echo esc_attr( Schema::MODE_SELECTED ); ?>">
						<?php esc_html_e( 'Only selected tables', 'wm-warp' ); ?>
					</label>
					<div class="wm-warp__tables" data-wm-warp-tables hidden>
						<select name="tables[]" multiple size="12" aria-label="<?php esc_attr_e( 'Tables', 'wm-warp' ); ?>">
							<?php foreach ( $tables as $table ) : ?>
								<option value="<?php echo esc_attr( $table['name'] ); ?>"><?php echo esc_html( $table['name'] . ' · ' . size_format( $table['bytes'], 1 ) ); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="description"><?php esc_html_e( 'Hold Ctrl (Cmd on a Mac) to select more tables.', 'wm-warp' ); ?></p>
					</div>
					<?php self::render_options( $kind, ! empty( $page['restore'] ), is_array( $page['smart'] ?? null ) ? $page['smart'] : array() ); ?>
					</div>
				</fieldset>

				<fieldset class="wm-warp__section" data-wm-warp-database-only>
					<legend><span class="wm-warp__legend"><span class="dashicons dashicons-search" aria-hidden="true"></span> <?php esc_html_e( 'Find & replace', 'wm-warp' ); ?></span></legend>
					<div class="wm-warp__section-body">
					<p class="description">
						<?php
						echo esc_html(
							$export
								? __( 'The address and path of this site are stored in the package and replaced during the import. Add rows only for other changes.', 'wm-warp' )
								: __( 'Addresses and paths of the source are replaced with those of the target, also inside serialized data and JSON. Binary data are never changed.', 'wm-warp' )
						);
						?>
					</p>
					<table class="wm-warp__rules">
						<thead>
							<tr>
								<th scope="col"><?php esc_html_e( 'Find', 'wm-warp' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Replace with', 'wm-warp' ); ?></th>
								<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Options', 'wm-warp' ); ?></span></th>
							</tr>
						</thead>
						<tbody data-wm-warp-rules>
							<?php if ( array() === $rules && ! $export && false !== ( $page['same'] ?? true ) ) : ?>
								<tr class="wm-warp__rule wm-warp__rule--auto">
									<td colspan="3"><?php esc_html_e( 'Both sites have the same address and path; nothing needs to be replaced.', 'wm-warp' ); ?></td>
								</tr>
							<?php endif; ?>
							<?php foreach ( $rules as $rule ) : ?>
								<?php self::render_rule( $rule, '' ); ?>
							<?php endforeach; ?>
							<?php foreach ( (array) $page['protocol'] as $rule ) : ?>
								<?php self::render_rule( $rule, true === $page['https'] ? __( 'Convert to HTTPS', 'wm-warp' ) : __( 'Convert to HTTP', 'wm-warp' ), true === $page['https'] ); ?>
							<?php endforeach; ?>
						</tbody>
					</table>
					<template data-wm-warp-rule-template>
						<tr class="wm-warp__rule">
							<td><input type="text" name="find[]" aria-label="<?php esc_attr_e( 'Find', 'wm-warp' ); ?>" spellcheck="false" autocomplete="off"></td>
							<td><input type="text" name="replace[]" aria-label="<?php esc_attr_e( 'Replace with', 'wm-warp' ); ?>" spellcheck="false" autocomplete="off"></td>
							<td class="wm-warp__rule-options">
								<label class="wm-warp__toggle" title="<?php esc_attr_e( 'Match case: upper and lower case letters must match exactly. Off: “Warp” also finds “warp”.', 'wm-warp' ); ?>">
									<input type="checkbox" data-wm-warp-flag="case"><span aria-hidden="true">Aa</span><span class="screen-reader-text"><?php esc_html_e( 'Match case', 'wm-warp' ); ?></span>
								</label>
								<label class="wm-warp__toggle" title="<?php esc_attr_e( 'Regular expression with delimiters, e.g. /old-(\d+)/; use $1 in the replacement for the matched group.', 'wm-warp' ); ?>">
									<input type="checkbox" data-wm-warp-flag="regex"><span aria-hidden="true">.*</span><span class="screen-reader-text"><?php esc_html_e( 'Regular expression', 'wm-warp' ); ?></span>
								</label>
								<button type="button" class="button-link wm-warp__danger" data-wm-warp-remove-rule><?php esc_html_e( 'Remove', 'wm-warp' ); ?></button>
							</td>
						</tr>
					</template>
					<p><button type="button" class="button" data-wm-warp-add-rule><span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span> <?php esc_html_e( 'Add a row', 'wm-warp' ); ?></button></p>
					</div>
				</fieldset>
				<?php endif; ?>

				<?php $this->render_files( $kind, (array) $page['items'], $available ); ?>

				<div class="notice notice-error inline" data-wm-warp-form-error hidden role="alert"><p></p></div>
				<div class="wm-warp__submitbar">
					<button type="submit" class="button button-primary button-hero" disabled data-wm-warp-ready><span class="dashicons <?php echo esc_attr( $export ? 'dashicons-archive' : $icon ); ?>" aria-hidden="true"></span> <?php echo esc_html( $submit ); ?></button>
					<a class="button button-large" href="<?php echo esc_url( (string) $page['back'] ); ?>"><?php esc_html_e( 'Cancel', 'wm-warp' ); ?></a>
					<?php if ( $savable ) : ?>
						<div class="wm-warp__save" data-wm-warp-save data-ajax="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>" data-action="<?php echo esc_attr( SavedAjax::ACTION ); ?>" data-nonce="<?php echo esc_attr( wp_create_nonce( SavedAjax::ACTION ) ); ?>" data-id="<?php echo esc_attr( null === $saved ? '' : $saved['id'] ); ?>">
							<button type="button" class="button button-large" data-wm-warp-save-open aria-expanded="false"><span class="dashicons dashicons-saved" aria-hidden="true"></span> <?php echo esc_html( null === $saved ? __( 'Save settings', 'wm-warp' ) : __( 'Save changes', 'wm-warp' ) ); ?></button>
							<span class="wm-warp__save-form" data-wm-warp-save-form hidden>
								<label for="wm-warp-save-name" class="screen-reader-text"><?php esc_html_e( 'Name of the settings', 'wm-warp' ); ?></label>
								<input type="text" id="wm-warp-save-name" data-wm-warp-save-name maxlength="100" value="<?php echo esc_attr( null === $saved ? '' : $saved['name'] ); ?>" placeholder="<?php esc_attr_e( 'Name, e.g. Database from production', 'wm-warp' ); ?>">
								<button type="button" class="button button-large" data-wm-warp-save-submit><?php esc_html_e( 'Save', 'wm-warp' ); ?></button>
							</span>
							<span class="wm-warp__save-status" data-wm-warp-save-status role="status"></span>
						</div>
					<?php endif; ?>
				</div>
			</form>

			<div class="wm-warp__card wm-warp__progress" data-wm-warp-progress hidden>
				<div class="wm-warp__progress-top">
					<span class="wm-warp__percent" data-wm-warp-percent>0 %</span>
					<p class="wm-warp__phase" data-wm-warp-phase aria-live="polite"></p>
				</div>
				<progress max="100" value="0" data-wm-warp-bar></progress>
				<ol class="wm-warp__stages" data-wm-warp-stages data-done="<?php esc_attr_e( 'done', 'wm-warp' ); ?>" data-active="<?php esc_attr_e( 'in progress', 'wm-warp' ); ?>" aria-label="<?php esc_attr_e( 'Stages of the migration', 'wm-warp' ); ?>"></ol>
				<div class="wm-warp__progress-bottom">
					<p class="wm-warp__stats" data-wm-warp-stats></p>
					<button type="button" class="button" data-wm-warp-cancel><?php echo esc_html( $export ? __( 'Cancel the export', 'wm-warp' ) : ( Runner::IMPORT === $kind ? __( 'Cancel the import', 'wm-warp' ) : __( 'Cancel the migration', 'wm-warp' ) ) ); ?></button>
				</div>
			</div>

			<?php $export ? $this->render_export_result() : $this->render_result( $kind, $host, (string) $page['open_url'], ! empty( $page['restore'] ) ); ?>

			<div class="wm-warp__card wm-warp__final" data-wm-warp-final hidden>
				<p data-wm-warp-final-text data-confirmed="<?php esc_attr_e( 'The migration is confirmed.', 'wm-warp' ); ?>" data-rolled-back="<?php esc_attr_e( 'The migration was undone; the previous data are back.', 'wm-warp' ); ?>" data-cancelled="<?php echo esc_attr( $export ? __( 'The export was cancelled; no package was created.', 'wm-warp' ) : ( Runner::IMPORT === $kind ? __( 'The import was cancelled; this site was not changed.', 'wm-warp' ) : __( 'The migration was cancelled; the target was not changed.', 'wm-warp' ) ) ); ?>" data-deleted="<?php esc_attr_e( 'The package was deleted from the server.', 'wm-warp' ); ?>"></p>
				<p><a class="button" href="<?php echo esc_url( (string) $page['back'] ); ?>">
				<?php
				echo esc_html(
					match ( true ) {
						! empty( $page['restore'] ) => __( 'Back to the backups', 'wm-warp' ),
						'migration' === $noun       => __( 'Back to sites', 'wm-warp' ),
						default                     => __( 'Back to Export / Import', 'wm-warp' ),
					}
				);
				?>
				</a></p>
			</div>

			<?php if ( $here ) : ?>
			<div class="notice notice-warning inline wm-warp__logged-out" data-wm-warp-logged-out hidden role="status">
				<p><?php esc_html_e( 'Your user account does not exist in the pulled database, so you were logged out. Confirm and Undo on this page still work: Undo brings your account back and logs you in again. After Confirm, log in with an account of the pulled site.', 'wm-warp' ); ?></p>
				<p>
					<a class="button" href="<?php echo esc_url( wp_login_url( AdminPage::url() ) ); ?>"><?php esc_html_e( 'Log in', 'wm-warp' ); ?></a>
					<a class="button" href="<?php echo esc_url( home_url( '/' ) ); ?>"><?php esc_html_e( 'Open the site', 'wm-warp' ); ?></a>
				</p>
			</div>
			<?php endif; ?>

			<div class="wm-warp__card wm-warp__failure" data-wm-warp-failure hidden>
				<div class="notice notice-error inline" role="alert">
					<p><strong>
						<?php
						echo esc_html(
							match ( $noun ) {
								'export' => __( 'The export failed. No package was created.', 'wm-warp' ),
								'import' => __( 'The import failed. This site was not changed.', 'wm-warp' ),
								default  => __( 'The migration failed. The target was not changed.', 'wm-warp' ),
							}
						);
						?>
					</strong></p>
					<p data-wm-warp-error-message></p>
					<p data-wm-warp-error-where></p>
				</div>
				<details>
					<summary><?php esc_html_e( 'Technical details', 'wm-warp' ); ?></summary>
					<pre data-wm-warp-error-details></pre>
				</details>
				<p><a class="button" href="<?php echo esc_url( (string) $page['back'] ); ?>"><?php esc_html_e( 'Back', 'wm-warp' ); ?></a></p>
			</div>
		</div>
		<?php
	}

	/**
	 * Warning about content changed on the target since the last migration (4.14, kind 4). Nothing is blocked.
	 *
	 * @param array<string, mixed>|null $content Changed content (ContentChanges), null = unknown.
	 * @param string                    $host    Domain of the target.
	 */
	private static function render_content( ?array $content, string $host ): void {
		if ( null === $content ) {
			return;
		}

		$format = (string) get_option( 'date_format' );
		$moment = $format . ' ' . (string) get_option( 'time_format' );
		$since  = (int) ( $content['since'] ?? 0 );
		$total  = (int) ( $content['total'] ?? 0 );
		$last   = is_array( $content['last'] ?? null ) ? $content['last'] : null;

		if ( 0 === $since ) {
			if ( null === $last || 0 === (int) ( $last['modified'] ?? 0 ) ) {
				return;
			}
			?>
			<p class="description wm-warp__content-note" data-wm-warp-content>
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: domain, 2: date, 3: kind of content, 4: title. */
						__( 'Last change of content on %1$s: %2$s (%3$s: %4$s). Warp has no record of an earlier migration with this site, so it cannot tell what was changed there since.', 'wm-warp' ),
						$host,
						wp_date( $format, (int) $last['modified'] ),
						(string) $last['label'],
						self::title( (string) $last['title'] )
					)
				);
				?>
			</p>
			<?php
			return;
		}

		if ( 0 === $total ) {
			?>
			<p class="description wm-warp__content-note" data-wm-warp-content>
				<?php
				/* translators: 1: domain, 2: date of the last migration. */
				echo esc_html( sprintf( __( 'No content was changed on %1$s since the last migration (%2$s).', 'wm-warp' ), $host, wp_date( $moment, $since ) ) );
				?>
			</p>
			<?php
			return;
		}

		$types = array();
		foreach ( is_array( $content['types'] ?? null ) ? $content['types'] : array() as $type ) {
			$parts = array();
			if ( $type['changed'] > 0 ) {
				/* translators: %s: number of changed items. */
				$parts[] = sprintf( __( 'changed %s', 'wm-warp' ), number_format_i18n( $type['changed'] ) );
			}
			if ( $type['added'] > 0 ) {
				/* translators: %s: number of added items. */
				$parts[] = sprintf( __( 'added %s', 'wm-warp' ), number_format_i18n( $type['added'] ) );
			}
			/* translators: 1: kind of content (Pages), 2: numbers of changed and added items. */
			$types[] = sprintf( __( '%1$s: %2$s', 'wm-warp' ), $type['label'], implode( ', ', $parts ) );
		}

		$titles = array();
		foreach ( is_array( $content['items'] ?? null ) ? $content['items'] : array() as $item ) {
			$titles[] = self::title( (string) $item['title'] );
		}
		$more = $total - count( $titles );
		?>
		<div class="notice notice-warning inline wm-warp__content-note" data-wm-warp-content role="status">
			<p><strong>
				<?php
				/* translators: 1: domain, 2: date of the last migration. */
				echo esc_html( sprintf( __( 'Content changed on %1$s since the last migration (%2$s) will be replaced', 'wm-warp' ), $host, wp_date( $moment, $since ) ) );
				?>
			</strong></p>
			<p><?php echo esc_html( implode( ' · ', $types ) ); ?></p>
			<p>
				<?php
				echo esc_html(
					$more > 0
						/* translators: 1: titles, 2: number of other items. */
						? sprintf( __( '%1$s and %2$s more', 'wm-warp' ), implode( ', ', $titles ), number_format_i18n( $more ) )
						: implode( ', ', $titles )
				);
				?>
			</p>
			<p class="description"><?php esc_html_e( 'Warp does not stop the migration. If you need these changes, move them to the source first.', 'wm-warp' ); ?></p>
		</div>
		<?php
	}

	/**
	 * Title in quotes, or a placeholder for content without a title.
	 *
	 * @param string $title Title.
	 */
	private static function title( string $title ): string {
		/* translators: %s: title of a post or page. */
		return '' === $title ? __( '(no title)', 'wm-warp' ) : sprintf( __( '“%s”', 'wm-warp' ), $title );
	}

	/**
	 * More options of the database (4.3): collapsed, the summary says what is on.
	 *
	 * A restore of a backup brings back exactly what was backed up, so it has no options.
	 *
	 * @param string                $kind    Kind of the run.
	 * @param bool                  $restore Whether the import restores a backup.
	 * @param array<string, string> $smart   What the smart options would keep (self::smart()).
	 */
	private static function render_options( string $kind, bool $restore, array $smart = array() ): void {
		if ( $restore ) {
			?>
			<input type="hidden" name="guid" value="1">
			<?php
			return;
		}

		$export  = Runner::EXPORT === $kind;
		$filters = array(
			DbOptions::TRANSIENTS => array( __( 'Leave out transients', 'wm-warp' ), __( 'Temporary data cached by plugins; the target creates them again.', 'wm-warp' ), __( 'no transients', 'wm-warp' ) ),
			DbOptions::SPAM       => array( __( 'Leave out spam comments', 'wm-warp' ), __( 'Including their extra data.', 'wm-warp' ), __( 'no spam', 'wm-warp' ) ),
			DbOptions::OEMBED     => array( __( 'Leave out oEmbed cache', 'wm-warp' ), __( 'Stored previews of embedded videos and posts; they are created again.', 'wm-warp' ), __( 'no oEmbed cache', 'wm-warp' ) ),
			DbOptions::REVISIONS  => array( __( 'Leave out revisions', 'wm-warp' ), __( 'The history of changes of posts and pages, including their extra data.', 'wm-warp' ), __( 'no revisions', 'wm-warp' ) ),
			DbOptions::TRASH      => array( __( 'Leave out trash and auto-drafts', 'wm-warp' ), __( 'Posts in the trash and drafts WordPress saved on its own.', 'wm-warp' ), __( 'no trash', 'wm-warp' ) ),
		);
		?>
		<details class="wm-warp__more" data-wm-warp-more>
			<summary>
				<span class="wm-warp__more-title"><?php esc_html_e( 'More options', 'wm-warp' ); ?></span>
				<span class="wm-warp__muted" data-wm-warp-more-summary data-none="<?php esc_attr_e( 'everything is migrated', 'wm-warp' ); ?>"></span>
			</summary>
			<div class="wm-warp__more-body">
				<?php if ( ! $export ) : ?>
					<label class="wm-warp__option">
						<input type="checkbox" name="guid" value="1" checked data-wm-warp-off="<?php esc_attr_e( 'GUID unchanged', 'wm-warp' ); ?>">
						<span><?php esc_html_e( 'Replace addresses in GUIDs', 'wm-warp' ); ?>
						<span class="description"><?php esc_html_e( 'The permanent identifier of every post. Turn off only when feed readers of a live site must not see old posts as new.', 'wm-warp' ); ?></span></span>
					</label>
				<?php endif; ?>
				<?php foreach ( $filters as $filter => [ $label, $help, $short ] ) : ?>
					<label class="wm-warp__option">
						<input type="checkbox" name="skip[]" value="<?php echo esc_attr( $filter ); ?>"<?php checked( in_array( $filter, DbOptions::DEFAULT_FILTERS, true ) ); ?> data-wm-warp-on="<?php echo esc_attr( $short ); ?>">
						<span><?php echo esc_html( $label ); ?>
						<span class="description"><?php echo esc_html( $help ); ?></span></span>
					</label>
				<?php endforeach; ?>
				<?php if ( ! $export ) : ?>
					<label class="wm-warp__option">
						<input type="checkbox" name="keep_plugins" value="1" data-wm-warp-on="<?php esc_attr_e( 'active plugins of the target kept', 'wm-warp' ); ?>">
						<span><?php esc_html_e( 'Keep the active plugins of the target', 'wm-warp' ); ?>
						<span class="description"><?php esc_html_e( 'The plugins switched on on the target stay switched on, the others off.', 'wm-warp' ); ?></span></span>
					</label>
					<label class="wm-warp__option">
						<input type="checkbox" name="keep_users" value="1" data-wm-warp-on="<?php esc_attr_e( 'users of the target kept', 'wm-warp' ); ?>">
						<span><?php esc_html_e( 'Keep the users of the target', 'wm-warp' ); ?>
						<span class="description"><?php esc_html_e( 'Users and their settings are not migrated. Posts whose author is missing on the target are listed in the result.', 'wm-warp' ); ?></span></span>
					</label>
					<?php
					// Smart options (4.13 B, C, 4.14). The marker tells saved settings from before them: those keep the defaults.
					$smart_options = array(
						array( 'skip_logs', false, __( 'Leave out logs, statistics and caches', 'wm-warp' ), __( 'Known tables of logs, statistics and caches are not migrated, the target keeps its own; finished background tasks are left out, pending ones are migrated. A missing table is created empty.', 'wm-warp' ), __( 'logs kept on the target', 'wm-warp' ), $smart['logs'] ?? '' ),
						array( 'keep_env', true, __( 'Keep the settings of the environment on the target', 'wm-warp' ), __( 'Licences, the connection to MainWP, SMTP, cache and firewall settings of known plugins stay as they are on the target. The connection to MainWP is kept always.', 'wm-warp' ), __( 'environment of the target kept', 'wm-warp' ), $smart['env'] ?? '' ),
						array( 'protect', Runner::PUSH === $kind, __( 'Protect data created on the target', 'wm-warp' ), __( 'Form entries and comments of visitors are not replaced, the target keeps its own. Content changed on the target (posts, pages) is still replaced.', 'wm-warp' ), __( 'data of the target protected', 'wm-warp' ), $smart['protect'] ?? '' ),
					);
					?>
					<input type="hidden" name="smart" value="1">
					<?php foreach ( $smart_options as [ $name, $checked, $label, $help, $short, $found ] ) : ?>
						<label class="wm-warp__option">
							<input type="checkbox" name="<?php echo esc_attr( $name ); ?>" value="1"<?php checked( $checked ); ?> data-wm-warp-smart data-wm-warp-on="<?php echo esc_attr( $short ); ?>">
							<span><?php echo esc_html( $label ); ?>
							<span class="description"><?php echo esc_html( $help ); ?></span>
							<?php if ( '' !== $found ) : ?>
								<span class="description wm-warp__found"><?php echo esc_html( $found ); ?></span>
							<?php endif; ?>
							</span>
						</label>
					<?php endforeach; ?>
				<?php endif; ?>
			</div>
		</details>
		<?php
	}

	/**
	 * One automatic find & replace row.
	 *
	 * @param ReplaceRule $rule    Rule.
	 * @param string      $option  Label of the checkbox of the protocol rule, empty for an automatic row.
	 * @param bool        $checked Whether the checkbox is checked.
	 */
	private static function render_rule( ReplaceRule $rule, string $option, bool $checked = false ): void {
		?>
		<tr class="wm-warp__rule wm-warp__rule--auto">
			<td><code><?php echo esc_html( $rule->find ); ?></code></td>
			<td><code><?php echo esc_html( $rule->replace ); ?></code></td>
			<td>
				<?php if ( '' === $option ) : ?>
					<?php esc_html_e( 'automatic', 'wm-warp' ); ?>
				<?php else : ?>
					<label><input type="checkbox" name="protocol" value="1"<?php checked( $checked ); ?>> <?php echo esc_html( $option ); ?></label>
				<?php endif; ?>
			</td>
		</tr>
		<?php
	}

	/**
	 * Result of a pull, push or import: Confirm or Undo.
	 *
	 * @param string $kind     Kind of the run.
	 * @param string $host     Domain of the other site.
	 * @param string $open_url Address of the other site (push).
	 * @param bool   $restore  Whether the import restores a backup of files.
	 */
	private function render_result( string $kind, string $host, string $open_url, bool $restore = false ): void {
		?>
		<div class="wm-warp__card wm-warp__result" data-wm-warp-result hidden>
			<h3><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span> <?php esc_html_e( 'Done, check the site', 'wm-warp' ); ?></h3>
			<p data-wm-warp-summary></p>
			<ul class="wm-warp__warnings" data-wm-warp-warnings hidden></ul>
			<p class="description">
				<?php
				echo esc_html(
					Runner::PUSH === $kind
						/* translators: %s: domain of the other site. */
						? sprintf( __( 'The previous tables and files of %s are kept aside. Confirm to delete them, or undo to get the previous state back. The migration is confirmed automatically after 7 days or with the next migration.', 'wm-warp' ), $host )
						: __( 'The previous tables and files of this site are kept aside. Confirm to delete them, or undo to get the previous state back. The migration is confirmed automatically after 7 days or with the next migration.', 'wm-warp' )
				);
				?>
			</p>
			<?php if ( $restore ) : ?>
				<p class="description"><?php esc_html_e( 'Confirm deletes only the copy made for the restore; the backup stays on the server.', 'wm-warp' ); ?></p>
			<?php elseif ( Runner::IMPORT === $kind ) : ?>
				<p class="description"><?php esc_html_e( 'Confirm also deletes the uploaded package from the server.', 'wm-warp' ); ?></p>
			<?php endif; ?>
			<p class="wm-warp__buttons">
				<?php if ( '' !== $open_url ) : ?>
					<a class="button" href="<?php echo esc_url( $open_url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open the site', 'wm-warp' ); ?></a>
				<?php endif; ?>
				<button type="button" class="button button-primary" data-wm-warp-command="confirm"><?php esc_html_e( 'Confirm', 'wm-warp' ); ?></button>
				<button type="button" class="button" data-wm-warp-command="rollback" data-confirm="<?php esc_attr_e( 'Undo the migration and restore the previous tables and files?', 'wm-warp' ); ?>"><?php esc_html_e( 'Undo', 'wm-warp' ); ?></button>
			</p>
		</div>
		<?php
	}

	/**
	 * Result of an export: Download and Delete from the server (6.3b).
	 */
	private function render_export_result(): void {
		?>
		<div class="wm-warp__card wm-warp__result" data-wm-warp-result hidden>
			<h3><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span> <?php esc_html_e( 'The package is ready', 'wm-warp' ); ?></h3>
			<p data-wm-warp-summary></p>
			<ul class="wm-warp__warnings" data-wm-warp-warnings hidden></ul>
			<p class="wm-warp__buttons">
				<a class="button button-primary button-hero" href="#" data-wm-warp-download><span class="dashicons dashicons-download" aria-hidden="true"></span> <?php esc_html_e( 'Download', 'wm-warp' ); ?></a>
			</p>
			<div data-wm-warp-after-download hidden>
				<p class="description"><?php esc_html_e( 'Wait until the download finishes. Then you can delete the package from the server, so it does not take up space.', 'wm-warp' ); ?></p>
				<p><button type="button" class="button" data-wm-warp-delete-package data-confirm="<?php esc_attr_e( 'Delete the package from the server? Make sure the download has finished.', 'wm-warp' ); ?>"><?php esc_html_e( 'Delete from the server', 'wm-warp' ); ?></button></p>
			</div>
			<p class="description"><?php esc_html_e( 'The package stays in Export / Import → Packages on the server and is deleted automatically after 7 days.', 'wm-warp' ); ?></p>
		</div>
		<?php
	}

	/**
	 * Sections of the file groups: Media, Themes, Plugins. All unchecked by default (4.4).
	 *
	 * @param string                                    $kind      Kind of the run.
	 * @param array<string, list<array<string, mixed>>> $items     Plugins and themes: source and target.
	 * @param array                                     $available Sections the source has.
	 * @phpstan-param array<mixed> $available
	 */
	private function render_files( string $kind, array $items, array $available ): void {
		$export   = Runner::EXPORT === $kind;
		$php_help = __( 'WordPress and page builders (Elementor, Bricks…) do not need PHP in uploads; they store only images, CSS and fonts there. PHP files in uploads are either empty protection files that plugins create by themselves, or malicious code of a hacked site. Turn this on only if you know your site needs them.', 'wm-warp' );

		if ( in_array( Groups::UPLOADS, $available, true ) ) :
			?>
		<fieldset class="wm-warp__section" data-wm-warp-group>
			<legend><label><input type="checkbox" name="files_uploads" value="1" data-wm-warp-group-toggle> <span class="dashicons dashicons-admin-media" aria-hidden="true"></span> <?php esc_html_e( 'Media Uploads', 'wm-warp' ); ?></label></legend>
			<div class="wm-warp__section-body" data-wm-warp-group-body hidden>
				<label class="wm-warp__choice">
					<input type="radio" name="uploads_mode" value="sync" checked>
					<?php echo esc_html( $export ? __( 'All media files', 'wm-warp' ) : __( 'Synchronize: transfer new and changed files, delete nothing', 'wm-warp' ) ); ?>
				</label>
				<label class="wm-warp__choice">
					<input type="radio" name="uploads_mode" value="since">
					<?php esc_html_e( 'Only files changed since a date', 'wm-warp' ); ?>
				</label>
				<p class="wm-warp__indent" data-wm-warp-since hidden>
					<label><?php esc_html_e( 'Changed on or after', 'wm-warp' ); ?> <input type="date" name="uploads_since"></label>
				</p>
				<?php if ( ! $export ) : ?>
					<label class="wm-warp__choice">
						<input type="radio" name="uploads_mode" value="mirror">
						<?php esc_html_e( 'Replace all: the target becomes an exact copy, files only on the target are removed', 'wm-warp' ); ?>
					</label>
					<p class="description wm-warp__indent"><?php esc_html_e( 'Only differences are transferred. Replaced and removed files are kept aside until you confirm the migration.', 'wm-warp' ); ?></p>
				<?php endif; ?>
				<?php self::render_presets( ! $export ); ?>
				<details class="wm-warp__more">
					<summary><?php esc_html_e( 'Excluded files and PHP', 'wm-warp' ); ?></summary>
					<?php $this->render_excludes( 'uploads' ); ?>
					<label class="wm-warp__choice">
						<input type="checkbox" name="uploads_php" value="1">
						<?php esc_html_e( 'Transfer PHP files in uploads', 'wm-warp' ); ?>
					</label>
					<p class="description wm-warp__indent"><?php echo esc_html( $php_help ); ?></p>
				</details>
			</div>
		</fieldset>
			<?php
		endif;

		if ( in_array( Groups::THEMES, $available, true ) ) {
			$this->render_items(
				$kind,
				'themes',
				__( 'Themes', 'wm-warp' ),
				array(
					'active'   => __( 'Only the active theme (with its parent theme)', 'wm-warp' ),
					'all'      => __( 'All themes', 'wm-warp' ),
					'selected' => __( 'Only selected themes', 'wm-warp' ),
					'except'   => __( 'All themes except the selected ones', 'wm-warp' ),
				),
				$items['themes_source'],
				$items['themes_target']
			);
		}

		if ( in_array( Groups::PLUGINS, $available, true ) ) {
			$this->render_items(
				$kind,
				'plugins',
				__( 'Plugins', 'wm-warp' ),
				array(
					'all'      => __( 'All plugins', 'wm-warp' ),
					'active'   => __( 'Only active plugins', 'wm-warp' ),
					'selected' => __( 'Only selected plugins', 'wm-warp' ),
					'except'   => __( 'All plugins except the selected ones', 'wm-warp' ),
				),
				$items['plugins_source'],
				$items['plugins_target']
			);
		}
	}

	/**
	 * Presets of media files (4.13 A): kinds to leave out, which can be combined, and the only kind to transfer.
	 *
	 * @param bool $target Whether files go to a site (not to a package), so its files left out stay there.
	 */
	private static function render_presets( bool $target ): void {
		$skip = array(
			'video'    => __( 'Videos', 'wm-warp' ),
			'audio'    => __( 'Audio', 'wm-warp' ),
			'archives' => __( 'Archives and backups', 'wm-warp' ),
		);
		$only = array(
			''              => __( 'All kinds of files', 'wm-warp' ),
			'images'        => __( 'Only images', 'wm-warp' ),
			'svg'           => __( 'Only SVG', 'wm-warp' ),
			'fonts'         => __( 'Only fonts', 'wm-warp' ),
			'documents'     => __( 'Only documents', 'wm-warp' ),
			Presets::CUSTOM => __( 'Only these extensions…', 'wm-warp' ),
		);
		?>
		<div class="wm-warp__presets" data-wm-warp-presets>
			<fieldset class="wm-warp__presets-row">
				<legend><?php esc_html_e( 'Leave out', 'wm-warp' ); ?></legend>
				<?php foreach ( $skip as $key => $label ) : ?>
					<label title="<?php echo esc_attr( implode( ', ', Presets::SKIP[ $key ] ) ); ?>"><input type="checkbox" name="uploads_skip[]" value="<?php echo esc_attr( $key ); ?>"> <?php echo esc_html( $label ); ?></label>
				<?php endforeach; ?>
				<label class="wm-warp__presets-big">
					<input type="checkbox" name="uploads_skip[]" value="big">
					<?php
					printf(
						/* translators: %s: field with the size in MB. */
						esc_html__( 'Files larger than %s MB', 'wm-warp' ),
						'<input type="number" name="uploads_big_mb" value="' . esc_attr( (string) Presets::DEFAULT_MB ) . '" min="1" step="1" class="small-text" aria-label="' . esc_attr__( 'Size in MB', 'wm-warp' ) . '">'
					);
					?>
				</label>
			</fieldset>
			<div class="wm-warp__presets-row">
				<label for="wm-warp-uploads-only"><?php esc_html_e( 'Transfer', 'wm-warp' ); ?></label>
				<select id="wm-warp-uploads-only" name="uploads_only" data-wm-warp-only>
					<?php foreach ( $only as $key => $label ) : ?>
						<option value="<?php echo esc_attr( $key ); ?>"<?php echo isset( Presets::ONLY[ $key ] ) ? ' title="' . esc_attr( implode( ', ', Presets::ONLY[ $key ] ) ) . '"' : ''; ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
				<input type="text" name="uploads_only_custom" class="regular-text" placeholder="<?php esc_attr_e( 'e.g. jpg, png, webp', 'wm-warp' ); ?>" aria-label="<?php esc_attr_e( 'Extensions to transfer', 'wm-warp' ); ?>" data-wm-warp-only-custom hidden>
			</div>
			<?php if ( $target ) : ?>
				<p class="description"><?php esc_html_e( 'Files left out stay on the target as they are, even with Replace all.', 'wm-warp' ); ?></p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Section of plugins or themes with the list of the source and the version change on the target.
	 *
	 * @param string                     $kind   Kind of the run.
	 * @param string                     $group  Group.
	 * @param string                     $title  Title.
	 * @param array<string, string>      $modes  Modes; the first is the default.
	 * @param list<array<string, mixed>> $source Items of the source.
	 * @param list<array<string, mixed>> $target Items of the target.
	 */
	private function render_items( string $kind, string $group, string $title, array $modes, array $source, array $target ): void {
		$export   = Runner::EXPORT === $kind;
		$versions = array();
		foreach ( $target as $item ) {
			$versions[ (string) $item['item'] ] = (string) $item['version'];
		}
		$first = (string) array_key_first( $modes );
		?>
		<fieldset class="wm-warp__section" data-wm-warp-group>
			<legend><label><input type="checkbox" name="files_<?php echo esc_attr( $group ); ?>" value="1" data-wm-warp-group-toggle> <span class="dashicons <?php echo esc_attr( Groups::THEMES === $group ? 'dashicons-admin-appearance' : 'dashicons-admin-plugins' ); ?>" aria-hidden="true"></span> <?php echo esc_html( $title ); ?></label></legend>
			<div class="wm-warp__section-body" data-wm-warp-group-body data-wm-warp-items hidden>
				<?php foreach ( $modes as $mode => $label ) : ?>
					<label class="wm-warp__choice">
						<input type="radio" name="<?php echo esc_attr( $group ); ?>_mode" value="<?php echo esc_attr( $mode ); ?>"<?php checked( $mode, $first ); ?>>
						<?php echo esc_html( $label ); ?>
					</label>
				<?php endforeach; ?>
				<?php if ( array() === $source ) : ?>
					<p class="description"><?php esc_html_e( 'The source has nothing to transfer here.', 'wm-warp' ); ?></p>
				<?php else : ?>
					<ul class="wm-warp__items">
						<?php foreach ( $source as $item ) : ?>
							<?php
							$name   = (string) $item['item'];
							$status = $export
								? array(
									'kind' => 'same',
									/* translators: %s: version. */
									'text' => sprintf( __( 'version %s', 'wm-warp' ), (string) $item['version'] ),
								)
								: self::version_status( (string) $item['version'], $versions[ $name ] ?? null );
							$link   = true === ( $item['link'] ?? false );
							?>
							<li class="wm-warp__item<?php echo 'downgrade' === $status['kind'] ? ' wm-warp__item--warning' : ''; ?>" data-active="<?php echo true === ( $item['active'] ?? false ) ? '1' : '0'; ?>">
								<label>
									<input type="checkbox" name="<?php echo esc_attr( $group ); ?>_items[]" value="<?php echo esc_attr( $name ); ?>" data-wm-warp-item-check hidden<?php disabled( $link ); ?>>
									<strong><?php echo esc_html( (string) $item['name'] ); ?></strong>
								</label>
								<span class="wm-warp__item-status"><?php echo esc_html( $link ? __( 'link, never transferred', 'wm-warp' ) : $status['text'] ); ?></span>
							</li>
						<?php endforeach; ?>
					</ul>
					<p class="description wm-warp__items-empty" data-wm-warp-items-empty hidden><?php esc_html_e( 'Nothing on the source matches this choice.', 'wm-warp' ); ?></p>
				<?php endif; ?>
				<?php if ( ! $export ) : ?>
					<p class="description"><?php esc_html_e( 'Each chosen item is replaced as a whole folder, so no files of the old version stay behind. Items that are only on the target stay as they are.', 'wm-warp' ); ?></p>
				<?php endif; ?>
				<details class="wm-warp__more">
					<summary><?php esc_html_e( 'Excluded files', 'wm-warp' ); ?></summary>
					<?php $this->render_excludes( $group ); ?>
				</details>
			</div>
		</fieldset>
		<?php
	}

	/**
	 * Field with excluded files.
	 *
	 * @param string $group Group.
	 */
	private function render_excludes( string $group ): void {
		if ( Groups::THEMES === $group ) {
			$choices = array(
				'keep'   => __( 'Transfer Markdown files (.md)', 'wm-warp' ),
				'all'    => __( 'Exclude all Markdown files (.md)', 'wm-warp' ),
				'readme' => __( 'Exclude Markdown files (.md) except README.md', 'wm-warp' ),
			);
			?>
			<fieldset class="wm-warp__markdown">
				<legend class="screen-reader-text"><?php esc_html_e( 'Markdown files', 'wm-warp' ); ?></legend>
				<?php foreach ( $choices as $value => $label ) : ?>
					<label class="wm-warp__choice">
						<input type="radio" name="<?php echo esc_attr( $group ); ?>_markdown" value="<?php echo esc_attr( $value ); ?>"<?php checked( $value, 'keep' ); ?>>
						<?php echo esc_html( $label ); ?>
					</label>
				<?php endforeach; ?>
			</fieldset>
			<?php
		}
		?>
		<p>
			<label for="wm-warp-<?php echo esc_attr( $group ); ?>-excludes"><?php esc_html_e( 'One pattern per line, like .gitignore (e.g. *.log or cache/).', 'wm-warp' ); ?></label>
			<textarea id="wm-warp-<?php echo esc_attr( $group ); ?>-excludes" class="wm-warp__excludes" name="<?php echo esc_attr( $group ); ?>_excludes" rows="4" spellcheck="false"><?php echo esc_textarea( implode( "\n", Groups::default_excludes( $group ) ) ); ?></textarea>
		</p>
		<?php
	}

	/**
	 * What happens to the version of a plugin or theme.
	 *
	 * @param string      $source Version on the source.
	 * @param string|null $target Version on the target, null when it is missing there.
	 * @return array{kind: string, text: string}
	 */
	public static function version_status( string $source, ?string $target ): array {
		if ( null === $target ) {
			return array(
				'kind' => 'new',
				/* translators: %s: version. */
				'text' => sprintf( __( 'new, version %s', 'wm-warp' ), $source ),
			);
		}

		$compare = version_compare( $source, $target );

		if ( 0 === $compare ) {
			return array(
				'kind' => 'same',
				/* translators: %s: version. */
				'text' => sprintf( __( 'version %s on both sites', 'wm-warp' ), $source ),
			);
		}

		return array(
			'kind' => $compare > 0 ? 'update' : 'downgrade',
			'text' => $compare > 0
				/* translators: 1: version on the target, 2: version on the source. */
				? sprintf( __( 'update %1$s → %2$s', 'wm-warp' ), $target, $source )
				/* translators: 1: version on the target, 2: version on the source. */
				: sprintf( __( 'downgrade %1$s → %2$s', 'wm-warp' ), $target, $source ),
		);
	}

	/**
	 * Plugins and themes of both sites.
	 *
	 * @param Connection $connection Other site.
	 * @param bool       $pull       Whether this is a pull.
	 * @return array<string, list<array<string, mixed>>>
	 * @throws ClientError When the other site cannot be reached.
	 */
	private function items( Connection $connection, bool $pull ): array {
		$remote = ( new Client( $this->identity->site_id() ) )->send( Endpoint::of( $connection ), 'files/items', array(), $connection->secret, $connection->id, $connection->site_id );
		$local  = array(
			'plugins' => Items::plugins(),
			'themes'  => Items::themes(),
		);

		return array(
			'plugins_source' => self::list( $pull ? ( $remote['plugins'] ?? null ) : $local['plugins'] ),
			'plugins_target' => self::list( $pull ? $local['plugins'] : ( $remote['plugins'] ?? null ) ),
			'themes_source'  => self::list( $pull ? ( $remote['themes'] ?? null ) : $local['themes'] ),
			'themes_target'  => self::list( $pull ? $local['themes'] : ( $remote['themes'] ?? null ) ),
		);
	}

	/**
	 * Valid plugins or themes from a list.
	 *
	 * @param mixed $items Items.
	 * @return list<array<string, mixed>>
	 */
	private static function list( mixed $items ): array {
		return array_values( array_filter( is_array( $items ) ? $items : array(), static fn( mixed $item ): bool => is_array( $item ) && is_string( $item['item'] ?? null ) ) );
	}

	/**
	 * Content of this site changed since the last migration, null when it cannot be found.
	 *
	 * @param int $since Time of the last migration, 0 = none.
	 * @return array{since: int, total: int, types: list<array{label: string, changed: int, added: int}>, items: list<array{title: string, label: string, modified: int, added: bool}>, last: array{title: string, label: string, modified: int}|null}|null
	 */
	private static function local_content( int $since ): ?array {
		try {
			return ContentChanges::since( $since );
		} catch ( \Throwable $exception ) {
			Log::exception( 'content', $exception, array( 'phase' => 'form' ), __( 'The changed content could not be found.', 'wm-warp' ) );

			return null;
		}
	}

	/**
	 * Tables of the other site.
	 *
	 * @param Connection                $connection Other site.
	 * @param int|null                  $since      With the content changed there since this time (4.14), null = without.
	 * @param array<string, mixed>|null $content    Receives the changed content; null when the other site does not know it (older Warp).
	 * @param-out array{since: int, total: int, types: list<array{label: string, changed: int, added: int}>, items: list<array{title: string, label: string, modified: int, added: bool}>, last: array{title: string, label: string, modified: int}|null}|null $content
	 * @return list<array{name: string, rows: int, bytes: int}>
	 * @throws ClientError When the other site cannot be reached.
	 */
	private function remote_tables( Connection $connection, ?int $since = null, ?array &$content = null ): array {
		$request = array( 'describe' => false );
		if ( null !== $since ) {
			$request['content_since'] = $since;
		}

		$response = ( new Client( $this->identity->site_id() ) )->send(
			Endpoint::of( $connection ),
			'db/tables',
			$request,
			$connection->secret,
			$connection->id,
			$connection->site_id
		);

		$found   = $response['content'] ?? null;
		$content = is_array( $found ) ? ContentChanges::summarize( (int) ( $found['since'] ?? 0 ), is_array( $found['types'] ?? null ) ? $found['types'] : array(), is_array( $found['items'] ?? null ) ? $found['items'] : array(), $found['last'] ?? null ) : null;

		$tables = array();
		foreach ( is_array( $response['all'] ?? null ) ? $response['all'] : array() as $table ) {
			if ( is_array( $table ) && is_string( $table['name'] ?? null ) ) {
				$tables[] = array(
					'name'  => $table['name'],
					'rows'  => (int) ( $table['rows'] ?? 0 ),
					'bytes' => (int) ( $table['bytes'] ?? 0 ),
				);
			}
		}

		return $tables;
	}

	/**
	 * Text value of an environment description.
	 *
	 * @param array<string, mixed> $environment Environment.
	 * @param string               $key         Key.
	 */
	private static function text( array $environment, string $key ): string {
		return is_string( $environment[ $key ] ?? null ) ? $environment[ $key ] : '';
	}
}
