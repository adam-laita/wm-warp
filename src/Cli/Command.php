<?php
/**
 * WP-CLI commands of Warp (build plan 5).
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Cli;

use WM\Warp\Admin\MigrationAjax;
use WM\Warp\Admin\MigrationForm;
use WM\Warp\Admin\SitesView;
use WM\Warp\Api\ClientError;
use WM\Warp\Migration\History;
use WM\Warp\Migration\Runner;
use WM\Warp\Package\Packages;
use WM\Warp\Sites\Connection;
use WM\Warp\Sites\ConnectionStore;
use WM\Warp\Sites\Connector;
use WM\Warp\Sites\SavedSettings;
use WM\Warp\Sites\SiteIdentity;
use WM\Warp\Support\Log;
use WP_CLI;
use WP_CLI\Utils;

/**
 * Migrates the database and files between WordPress sites connected by WM Warp.
 *
 * ## EXAMPLES
 *
 *     # List the connected sites.
 *     $ wp warp sites
 *
 *     # Pull the database and media files from a connected site.
 *     $ wp warp pull example.com --media
 *
 *     # Run saved settings from cron, without questions, and confirm the migration.
 *     $ wp warp run "Database from production" --yes --confirm
 */
final class Command {

	/**
	 * Constructor.
	 *
	 * @param SiteIdentity    $identity Identity of this site.
	 * @param ConnectionStore $outgoing Sites this site connected to.
	 */
	public function __construct( private SiteIdentity $identity, private ConnectionStore $outgoing ) {
		$this->runs = new Runs( $identity, $outgoing );
	}

	/**
	 * Runs of migrations, exports and imports.
	 *
	 * @var Runs
	 */
	private Runs $runs;

	/**
	 * Registers the commands: wp warp and wp warp backup.
	 *
	 * @param SiteIdentity    $identity Identity of this site.
	 * @param ConnectionStore $outgoing Sites this site connected to.
	 */
	public static function register( SiteIdentity $identity, ConnectionStore $outgoing ): void {
		WP_CLI::add_command( 'warp', new self( $identity, $outgoing ) );
		WP_CLI::add_command( 'warp backup', new BackupCommand( $identity, new Runs( $identity, $outgoing ) ) );
	}

	/**
	 * Lists the connected sites.
	 *
	 * Passwords of the server and secret keys are never shown.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp warp sites
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function sites( array $args, array $assoc_args ): void {
		$last  = History::last_by_site();
		$items = array();

		foreach ( $this->outgoing->all() as $connection ) {
			$entry   = $last[ $connection->id ] ?? null;
			$items[] = array(
				'site'        => $connection->host(),
				'name'        => $connection->display_name(),
				'environment' => $connection->environment_label(),
				'warp'        => SitesView::remote_version( $connection ),
				'server_auth' => '' !== $connection->auth_user ? __( 'yes', 'wm-warp' ) : '',
				'last'        => null === $entry ? '' : self::history_line( $entry ),
				'id'          => $connection->id,
			);
		}

		if ( array() === $items && 'table' === ( $assoc_args['format'] ?? 'table' ) ) {
			WP_CLI::log( __( 'No site is connected yet. Connect one with wp warp connect.', 'wm-warp' ) );
			return;
		}

		Utils\format_items( $assoc_args['format'] ?? 'table', $items, array( 'site', 'name', 'environment', 'warp', 'server_auth', 'last', 'id' ) );
	}

	/**
	 * Connects a site with the key from the Settings tab of Warp on that site.
	 *
	 * ## OPTIONS
	 *
	 * [<key>]
	 * : Key of the other site. Leave it out or write - to read it from the input, so it does not stay in the history of commands.
	 *
	 * [--auth-user=<user>]
	 * : User name of the server password (HTTP Basic Auth) of the other site.
	 *
	 * [--auth-password=<password>]
	 * : Server password of the other site. Use --prompt=auth-password to type it.
	 *
	 * [--ip=<address>]
	 * : IP address of the other site, when its domain does not lead to it yet.
	 *
	 * [--allow-insecure]
	 * : Connect even when the certificate of the other site is not valid.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp warp connect < key.txt
	 *     $ wp warp connect --auth-user=dev --prompt=auth-password < key.txt
	 *
	 * @param string[]                   $args       Positional arguments.
	 * @param array<string, string|bool> $assoc_args Options.
	 */
	public function connect( array $args, array $assoc_args ): void {
		$key = $args[0] ?? '-';

		if ( '-' === $key ) {
			$key = (string) stream_get_contents( STDIN );
		}

		$auth_user = Options::text( $assoc_args, 'auth-user' );
		$insecure  = true === Utils\get_flag_value( $assoc_args, 'allow-insecure', false );

		try {
			$connection = ( new Connector( $this->identity, $this->outgoing ) )->connect(
				trim( $key ),
				$auth_user,
				Options::text( $assoc_args, 'auth-password' ),
				Options::text( $assoc_args, 'ip' ),
				$insecure
			);
		} catch ( ClientError $error ) {
			Log::error(
				'connect',
				$error->getMessage(),
				array(
					'reason'  => $error->reason,
					'field'   => $error->field,
					'details' => $error->details + array(
						'auth'     => '' !== $auth_user,
						'insecure' => $insecure,
						'cli'      => true,
					),
				)
			);
			WP_CLI::error( $error->getMessage() . ( 'tls' === $error->reason ? ' ' . __( 'To connect anyway, add --allow-insecure.', 'wm-warp' ) : '' ) );
		}

		/* translators: %s: name of the connected site. */
		WP_CLI::success( sprintf( __( 'The site %s is connected.', 'wm-warp' ), $connection->name ) );
	}

	/**
	 * Disconnects a site; its saved settings are deleted.
	 *
	 * ## OPTIONS
	 *
	 * <site>
	 * : Domain or ID of the connected site.
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 *
	 * @param string[]                   $args       Positional arguments.
	 * @param array<string, string|bool> $assoc_args Options.
	 */
	public function disconnect( array $args, array $assoc_args ): void {
		$connection = $this->site( $args[0] ?? '' );

		/* translators: %s: name of the site. */
		Question::ask( sprintf( __( 'Disconnect the site %s and delete its saved settings?', 'wm-warp' ), $connection->display_name() ), $assoc_args, 'connect' );

		$confirmed = ( new Connector( $this->identity, $this->outgoing ) )->disconnect( $connection );
		SavedSettings::delete_site( $connection->id );

		if ( $confirmed ) {
			/* translators: %s: name of the site. */
			WP_CLI::success( sprintf( __( 'The site %s is disconnected.', 'wm-warp' ), $connection->display_name() ) );
			return;
		}

		/* translators: %s: name of the site. */
		WP_CLI::warning( sprintf( __( 'The site %s is disconnected here, but it could not be reached. Remove this site in the Settings tab of the other site as well.', 'wm-warp' ), $connection->display_name() ) );
	}

	/**
	 * Pulls the database and files from a connected site to this site.
	 *
	 * Without options it migrates the database like the form: tables with the prefix of WordPress, addresses and paths replaced, transients, spam and oEmbed cache left out, the settings of the environment kept on this site. Files only when chosen.
	 *
	 * ## OPTIONS
	 *
	 * <site>
	 * : Domain or ID of the connected site.
	 *
	 * [--[no-]database]
	 * : Migrate the database. On by default; --no-database leaves it out.
	 *
	 * [--tables=<tables>]
	 * : prefix (tables with the prefix of WordPress), all, or a comma-separated list of tables.
	 * ---
	 * default: prefix
	 * ---
	 *
	 * [--find=<texts>]
	 * : More texts to find, separated by commas.
	 *
	 * [--replace=<texts>]
	 * : Replacements of the texts in --find, in the same order.
	 *
	 * [--[no-]protocol]
	 * : Convert addresses of the target to its protocol (HTTPS or HTTP). On by default when the target uses HTTPS.
	 *
	 * [--skip=<filters>]
	 * : Rows to leave out, separated by commas: transients, spam, oembed, revisions, trash; or none.
	 * ---
	 * default: transients,spam,oembed
	 * ---
	 *
	 * [--[no-]guid]
	 * : Replace addresses in the GUID of posts. On by default.
	 *
	 * [--keep-plugins]
	 * : Keep the active plugins of the target.
	 *
	 * [--keep-users]
	 * : Keep the users of the target.
	 *
	 * [--skip-logs]
	 * : Leave out known tables of logs, statistics and caches.
	 *
	 * [--[no-]keep-env]
	 * : Keep the settings of the environment on the target (licences, SMTP, cache, firewall). On by default.
	 *
	 * [--[no-]protect]
	 * : Protect data created on the target (form entries, comments). On by default for a push.
	 *
	 * [--media[=<mode>]]
	 * : Migrate media files: sync (new and changed), mirror (replace all) or since (with --media-since).
	 *
	 * [--media-since=<date>]
	 * : Only media files changed on or after the date (YYYY-MM-DD).
	 *
	 * [--media-skip=<kinds>]
	 * : Media files to leave out, separated by commas: video, audio, archives.
	 *
	 * [--media-larger-than=<mb>]
	 * : Leave out media files larger than this size in MB.
	 *
	 * [--media-only=<kind>]
	 * : Only these media files: images, svg, fonts, documents, or a comma-separated list of extensions.
	 *
	 * [--media-php]
	 * : Migrate PHP files among media files too.
	 *
	 * [--themes[=<themes>]]
	 * : Migrate themes: active, all, or a comma-separated list of theme folders.
	 *
	 * [--themes-except=<themes>]
	 * : Migrate all themes except these folders, separated by commas.
	 *
	 * [--plugins[=<plugins>]]
	 * : Migrate plugins: all, active, or a comma-separated list of plugin folders.
	 *
	 * [--plugins-except=<plugins>]
	 * : Migrate all plugins except these folders, separated by commas.
	 *
	 * [--exclude=<patterns>]
	 * : More files to leave out in every chosen file group (format of .gitignore, paths from the folder of the group), separated by commas.
	 *
	 * [--confirm]
	 * : Confirm the finished migration at once; it cannot be undone then.
	 *
	 * [--yes]
	 * : Do not ask before the data of this site are replaced.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp warp pull example.com
	 *     $ wp warp pull example.com --no-database --media --media-skip=video
	 *     $ wp warp pull example.com --tables=wp_posts,wp_postmeta --yes
	 *
	 * @param string[]                   $args       Positional arguments.
	 * @param array<string, string|bool> $assoc_args Options.
	 */
	public function pull( array $args, array $assoc_args ): void {
		$this->migrate( Runner::PULL, $args, $assoc_args );
	}

	/**
	 * Pushes the database and files of this site to a connected site.
	 *
	 * Takes the same options as wp warp pull; data created on the target (form entries, comments) are protected by default.
	 *
	 * ## OPTIONS
	 *
	 * <site>
	 * : Domain or ID of the connected site.
	 *
	 * [--[no-]database]
	 * : Migrate the database. On by default; --no-database leaves it out.
	 *
	 * [--tables=<tables>]
	 * : prefix, all, or a comma-separated list of tables.
	 * ---
	 * default: prefix
	 * ---
	 *
	 * [--find=<texts>]
	 * : More texts to find, separated by commas.
	 *
	 * [--replace=<texts>]
	 * : Replacements of the texts in --find, in the same order.
	 *
	 * [--[no-]protocol]
	 * : Convert addresses of the target to its protocol. On by default when the target uses HTTPS.
	 *
	 * [--skip=<filters>]
	 * : Rows to leave out: transients, spam, oembed, revisions, trash; or none.
	 * ---
	 * default: transients,spam,oembed
	 * ---
	 *
	 * [--[no-]guid]
	 * : Replace addresses in the GUID of posts. On by default.
	 *
	 * [--keep-plugins]
	 * : Keep the active plugins of the target.
	 *
	 * [--keep-users]
	 * : Keep the users of the target.
	 *
	 * [--skip-logs]
	 * : Leave out known tables of logs, statistics and caches.
	 *
	 * [--[no-]keep-env]
	 * : Keep the settings of the environment on the target. On by default.
	 *
	 * [--[no-]protect]
	 * : Protect data created on the target. On by default.
	 *
	 * [--overwrite-orders]
	 * : Replace WooCommerce orders created or changed on the target since the last migration. Without it such a push stops.
	 *
	 * [--media[=<mode>]]
	 * : Migrate media files: sync, mirror or since.
	 *
	 * [--media-since=<date>]
	 * : Only media files changed on or after the date (YYYY-MM-DD).
	 *
	 * [--media-skip=<kinds>]
	 * : Media files to leave out: video, audio, archives.
	 *
	 * [--media-larger-than=<mb>]
	 * : Leave out media files larger than this size in MB.
	 *
	 * [--media-only=<kind>]
	 * : Only images, svg, fonts, documents, or a comma-separated list of extensions.
	 *
	 * [--media-php]
	 * : Migrate PHP files among media files too.
	 *
	 * [--themes[=<themes>]]
	 * : Migrate themes: active, all, or a comma-separated list of theme folders.
	 *
	 * [--themes-except=<themes>]
	 * : Migrate all themes except these folders.
	 *
	 * [--plugins[=<plugins>]]
	 * : Migrate plugins: all, active, or a comma-separated list of plugin folders.
	 *
	 * [--plugins-except=<plugins>]
	 * : Migrate all plugins except these folders.
	 *
	 * [--exclude=<patterns>]
	 * : More files to leave out in every chosen file group (format of .gitignore, paths from the folder of the group), separated by commas.
	 *
	 * [--confirm]
	 * : Confirm the finished migration at once; it cannot be undone then.
	 *
	 * [--yes]
	 * : Do not ask before the data of the other site are replaced.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp warp push staging.example.com --plugins=my-plugin
	 *
	 * @param string[]                   $args       Positional arguments.
	 * @param array<string, string|bool> $assoc_args Options.
	 */
	public function push( array $args, array $assoc_args ): void {
		$this->migrate( Runner::PUSH, $args, $assoc_args );
	}

	/**
	 * Lists saved settings of migrations.
	 *
	 * ## OPTIONS
	 *
	 * [<site>]
	 * : Only the settings of this site (domain or ID).
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 * ---
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function saved( array $args, array $assoc_args ): void {
		$connection = isset( $args[0] ) ? $this->site( $args[0] ) : null;
		$items      = array();

		foreach ( SavedSettings::all( null === $connection ? '' : $connection->id ) as $entry ) {
			$site    = $this->outgoing->get( $entry['connection'] );
			$items[] = array(
				'name'      => $entry['name'],
				'direction' => Runner::PUSH === $entry['direction'] ? 'push' : 'pull',
				'site'      => null === $site ? '' : $site->host(),
				'updated'   => self::time( $entry['updated'] ),
				'id'        => $entry['id'],
			);
		}

		if ( array() === $items && 'table' === ( $assoc_args['format'] ?? 'table' ) ) {
			WP_CLI::log( __( 'There are no saved settings. Save them in the migration form.', 'wm-warp' ) );
			return;
		}

		Utils\format_items( $assoc_args['format'] ?? 'table', $items, array( 'name', 'direction', 'site', 'updated', 'id' ) );
	}

	/**
	 * Runs saved settings of a migration, as Run in the list of sites.
	 *
	 * ## OPTIONS
	 *
	 * <name>
	 * : Name or ID of the saved settings (wp warp saved).
	 *
	 * [--exclude=<patterns>]
	 * : More files to leave out in every file group of the saved settings (format of .gitignore, paths from the folder of the group), separated by commas.
	 *
	 * [--overwrite-orders]
	 * : Replace WooCommerce orders created or changed on the target since the last migration. Without it such a push stops; a pull ignores it.
	 *
	 * [--confirm]
	 * : Confirm the finished migration at once; it cannot be undone then.
	 *
	 * [--yes]
	 * : Do not ask before the data are replaced.
	 *
	 * ## EXAMPLES
	 *
	 *     # Every night from cron of the server.
	 *     $ wp warp run "Database from production" --yes --confirm
	 *
	 * @param string[]                   $args       Positional arguments.
	 * @param array<string, string|bool> $assoc_args Options.
	 */
	public function run( array $args, array $assoc_args ): void {
		$saved      = $this->saved_settings( $args[0] ?? '' );
		$connection = $this->outgoing->get( $saved['connection'] );

		if ( null === $connection ) {
			Log::error( 'saved_settings', 'The site of the saved settings is no longer connected.', array( 'saved' => $saved['id'] ) );
			WP_CLI::error( __( 'The site is no longer connected.', 'wm-warp' ) );
		}

		$direction = Runner::PUSH === $saved['direction'] ? Runner::PUSH : Runner::PULL;

		try {
			$input = Options::excludes( MigrationForm::input_of( $saved['fields'] ), $assoc_args );
		} catch ( \InvalidArgumentException $error ) {
			WP_CLI::error( $error->getMessage() );
		}

		// Settings saved before the smart options keep their defaults, as in the form.
		if ( ! isset( $input['smart'] ) ) {
			$input['keep_env'] = '1';
			if ( Runner::PUSH === $direction ) {
				$input['protect'] = '1';
			}
		}

		$this->start( $connection, $direction, $input, $assoc_args, $saved['id'] );
	}

	/**
	 * Shows the state of the last migration.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: text
	 * options:
	 *   - text
	 *   - json
	 * ---
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function status( array $args, array $assoc_args ): void {
		$state = Runner::current();

		if ( null === $state ) {
			WP_CLI::log( __( 'No migration has run on this site yet.', 'wm-warp' ) );
			return;
		}

		$progress = MigrationAjax::progress( $state );

		if ( 'json' === ( $assoc_args['format'] ?? 'text' ) ) {
			WP_CLI::line(
				(string) wp_json_encode(
					array(
						'id'        => (string) $state['id'],
						'direction' => (string) $state['direction'],
						'site'      => (string) ( $state['host'] ?? '' ),
					) + $progress,
					JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
				)
			);
			return;
		}

		WP_CLI::log( self::history_line( History::from_state( $state ) ) );
		if ( Runner::RUNNING === $state['status'] ) {
			WP_CLI::log( sprintf( '%d %% · %s', (int) $progress['percent'], (string) $progress['phase'] ) );
		}
		Runs::report( $progress );

		if ( Runs::waits( $state ) ) {
			WP_CLI::log( __( 'The migration waits: check the target, then run wp warp confirm, or wp warp undo to get its previous data back.', 'wm-warp' ) );
		}
	}

	/**
	 * Confirms the finished migration: the previous data of the target are deleted.
	 *
	 * ## OPTIONS
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 *
	 * @param string[]                   $args       Positional arguments.
	 * @param array<string, string|bool> $assoc_args Options.
	 */
	public function confirm( array $args, array $assoc_args ): void {
		$this->waiting();
		Question::ask( __( 'Confirm the migration? It cannot be undone then.', 'wm-warp' ), $assoc_args, 'migration' );
		$this->runs->settle( 'confirm' );
	}

	/**
	 * Undoes the finished migration: the target gets its previous data back.
	 *
	 * ## OPTIONS
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 *
	 * @param string[]                   $args       Positional arguments.
	 * @param array<string, string|bool> $assoc_args Options.
	 */
	public function undo( array $args, array $assoc_args ): void {
		$this->waiting();
		Question::ask( __( 'Undo the migration? The target gets its previous data back.', 'wm-warp' ), $assoc_args, 'migration' );
		$this->runs->settle( 'rollback' );
	}

	/**
	 * Cancels the running migration (e.g. after Ctrl+C); the target keeps its data.
	 */
	public function cancel(): void {
		$state = Runner::current();

		if ( null === $state || Runner::RUNNING !== $state['status'] ) {
			WP_CLI::error( __( 'No migration is running.', 'wm-warp' ) );
		}

		$this->runs->cancel();

		WP_CLI::success( __( 'The migration is cancelled; the target keeps its data.', 'wm-warp' ) );
	}

	/**
	 * Shows the log of Warp: errors and warnings, or everything.
	 *
	 * ## OPTIONS
	 *
	 * [--all]
	 * : Also results of migrations and backups.
	 *
	 * [--run=<id>]
	 * : Only entries of this migration.
	 *
	 * [--last=<number>]
	 * : At most this many of the newest entries; 0 for all.
	 * ---
	 * default: 20
	 * ---
	 *
	 * [--format=<format>]
	 * : Output format; json gives whole entries with their details, for an agent.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp warp log
	 *     $ wp warp log --all --last=5 --format=json
	 *
	 * @param string[]                   $args       Positional arguments.
	 * @param array<string, string|bool> $assoc_args Options.
	 */
	public function log( array $args, array $assoc_args ): void {
		$all     = true === Utils\get_flag_value( $assoc_args, 'all', false );
		$last    = max( 0, (int) Options::text( $assoc_args, 'last', '20' ) );
		$format  = Options::text( $assoc_args, 'format', 'table' );
		$entries = Log::entries( Options::text( $assoc_args, 'run' ) );

		if ( ! $all ) {
			$entries = array_values( array_filter( $entries, static fn( array $entry ): bool => Log::RESULT !== ( $entry['level'] ?? '' ) ) );
		}

		$entries = $last > 0 ? array_slice( $entries, -$last ) : $entries;

		if ( 'json' === $format ) {
			WP_CLI::line( (string) wp_json_encode( $entries, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
			return;
		}

		if ( array() === $entries && 'table' === $format ) {
			WP_CLI::log( $all ? __( 'The log is empty.', 'wm-warp' ) : __( 'The log has no errors or warnings. Add --all for the results of migrations.', 'wm-warp' ) );
			return;
		}

		$items = array_map(
			static fn( array $entry ): array => array(
				'time'    => self::text_value( $entry, 'time' ),
				'level'   => self::text_value( $entry, 'level' ),
				'action'  => self::text_value( $entry, 'action' ),
				'peer'    => self::text_value( $entry, 'peer' ),
				'message' => self::text_value( $entry, 'message' ),
				'run'     => self::text_value( $entry, 'run' ),
			),
			$entries
		);

		Utils\format_items( $format, $items, array( 'time', 'level', 'action', 'peer', 'message', 'run' ) );
	}

	/**
	 * Shows the history of migrations, from the newest.
	 *
	 * ## OPTIONS
	 *
	 * [<site>]
	 * : Only migrations with this site (domain or ID).
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 * ---
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function history( array $args, array $assoc_args ): void {
		$connection = isset( $args[0] ) ? $this->site( $args[0] ) : null;
		$entries    = History::entries( null === $connection ? '' : $connection->id );
		$format     = $assoc_args['format'] ?? 'table';

		if ( array() === $entries && 'table' === $format ) {
			WP_CLI::log( __( 'No migration has run on this site yet.', 'wm-warp' ) );
			return;
		}

		if ( 'table' !== $format ) {
			Utils\format_items( $format, $entries, array( 'id', 'direction', 'host', 'started', 'finished', 'status', 'database', 'files', 'bytes', 'user', 'error', 'saved' ) );
			return;
		}

		$items = array_map(
			static fn( array $entry ): array => array(
				'started'   => self::time( $entry['started'] ),
				'direction' => $entry['direction'],
				'site'      => $entry['host'],
				'status'    => $entry['status'],
				'what'      => implode( ', ', array_merge( $entry['database'] ? array( 'database' ) : array(), $entry['files'] ) ),
				'size'      => size_format( $entry['bytes'], 1 ),
				'error'     => $entry['error'],
			),
			$entries
		);

		Utils\format_items( 'table', $items, array( 'started', 'direction', 'site', 'status', 'what', 'size', 'error' ) );
	}

	/**
	 * Exports this site into a ZIP package, as the Export tab.
	 *
	 * Without options it exports the database (tables with the prefix of WordPress, transients, spam and oEmbed cache left out). Files only when chosen. The address and path of this site are replaced during the import.
	 *
	 * ## OPTIONS
	 *
	 * [--file=<path>]
	 * : Where to save the package. By default into the current folder, named by the domain and time.
	 *
	 * [--[no-]database]
	 * : Export the database. On by default.
	 *
	 * [--tables=<tables>]
	 * : prefix, all, or a comma-separated list of tables.
	 * ---
	 * default: prefix
	 * ---
	 *
	 * [--find=<texts>]
	 * : More texts to find during the import, separated by commas.
	 *
	 * [--replace=<texts>]
	 * : Replacements of the texts in --find, in the same order.
	 *
	 * [--skip=<filters>]
	 * : Rows to leave out: transients, spam, oembed, revisions, trash; or none.
	 * ---
	 * default: transients,spam,oembed
	 * ---
	 *
	 * [--media[=<mode>]]
	 * : Export media files: sync (all) or since (with --media-since).
	 *
	 * [--media-since=<date>]
	 * : Only media files changed on or after the date (YYYY-MM-DD).
	 *
	 * [--media-skip=<kinds>]
	 * : Media files to leave out: video, audio, archives.
	 *
	 * [--media-larger-than=<mb>]
	 * : Leave out media files larger than this size in MB.
	 *
	 * [--media-only=<kind>]
	 * : Only images, svg, fonts, documents, or a comma-separated list of extensions.
	 *
	 * [--media-php]
	 * : Export PHP files among media files too.
	 *
	 * [--themes[=<themes>]]
	 * : Export themes: active, all, or a comma-separated list of theme folders.
	 *
	 * [--themes-except=<themes>]
	 * : Export all themes except these folders.
	 *
	 * [--plugins[=<plugins>]]
	 * : Export plugins: all, active, or a comma-separated list of plugin folders.
	 *
	 * [--plugins-except=<plugins>]
	 * : Export all plugins except these folders.
	 *
	 * [--exclude=<patterns>]
	 * : More files to leave out in every chosen file group (format of .gitignore, paths from the folder of the group), separated by commas.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp warp export
	 *     $ wp warp export --file=../site.zip --media --themes=all --plugins=all
	 *
	 * @param string[]                   $args       Positional arguments.
	 * @param array<string, string|bool> $assoc_args Options.
	 */
	public function export( array $args, array $assoc_args ): void {
		$file = Options::text( $assoc_args, 'file' );

		if ( '' !== $file && file_exists( $file ) ) {
			/* translators: %s: path of a file. */
			WP_CLI::error( sprintf( __( 'The file %s exists already. Choose another one.', 'wm-warp' ), $file ) );
		}

		$form  = self::form( Runner::EXPORT, '', $assoc_args );
		$state = $this->runs->run( Runner::EXPORT, static fn( Runner $runner ): array => $runner->start_export( $form->database, $form->mode, $form->selected, $form->custom, $form->files, $form->options ) );

		if ( Runner::DONE !== $state['status'] ) {
			return;
		}

		$package = (string) $state['package'];
		$path    = Packages::path( $package );

		try {
			$target = '' !== $file ? $file : getcwd() . DIRECTORY_SEPARATOR . Packages::download_name( Packages::manifest( $package ) );
		} catch ( \UnexpectedValueException $error ) {
			Runs::fail( 'save', $error, Runner::EXPORT );
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename -- A rename to another disk fails; the copy follows.
		$saved = @rename( $path, $target );

		if ( ! $saved && copy( $path, $target ) ) {
			wp_delete_file( $path );
			$saved = true;
		}

		if ( ! $saved ) {
			Log::error(
				Runner::EXPORT,
				'The package could not be saved.',
				array(
					'command' => 'save',
					'cli'     => true,
				)
			);
			/* translators: 1: path given by the user, 2: path of the package on the server. */
			WP_CLI::error( sprintf( __( 'The package could not be saved to %1$s. It stays in %2$s.', 'wm-warp' ), $target, $path ) );
		}

		/* translators: 1: path of the package, 2: size. */
		WP_CLI::success( sprintf( __( 'Package saved to %1$s (%2$s).', 'wm-warp' ), $target, size_format( (int) filesize( $target ), 1 ) ) );
	}

	/**
	 * Imports a package (from wp warp export or the Export tab) or an SQL file into this site.
	 *
	 * Without options it imports the database like the form: tables with the prefix of the package, addresses and paths of the source replaced with those of this site, the settings of the environment kept. Files only when chosen.
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : Path to a .zip package, or an .sql or .sql.gz file (e.g. from phpMyAdmin).
	 *
	 * [--[no-]database]
	 * : Import the database. On by default.
	 *
	 * [--tables=<tables>]
	 * : prefix, all, or a comma-separated list of tables of the package.
	 * ---
	 * default: prefix
	 * ---
	 *
	 * [--find=<texts>]
	 * : More texts to find, separated by commas (e.g. the old address of an SQL file).
	 *
	 * [--replace=<texts>]
	 * : Replacements of the texts in --find, in the same order.
	 *
	 * [--[no-]protocol]
	 * : Convert addresses to the protocol of this site. On by default when this site uses HTTPS.
	 *
	 * [--skip=<filters>]
	 * : Rows to leave out: transients, spam, oembed, revisions, trash; or none.
	 * ---
	 * default: transients,spam,oembed
	 * ---
	 *
	 * [--[no-]guid]
	 * : Replace addresses in the GUID of posts. On by default.
	 *
	 * [--keep-plugins]
	 * : Keep the active plugins of this site.
	 *
	 * [--keep-users]
	 * : Keep the users of this site.
	 *
	 * [--skip-logs]
	 * : Leave out known tables of logs, statistics and caches.
	 *
	 * [--[no-]keep-env]
	 * : Keep the settings of the environment of this site. On by default.
	 *
	 * [--protect]
	 * : Protect data created on this site (form entries, comments).
	 *
	 * [--media[=<mode>]]
	 * : Import media files: sync, mirror or since.
	 *
	 * [--media-since=<date>]
	 * : Only media files changed on or after the date (YYYY-MM-DD).
	 *
	 * [--media-skip=<kinds>]
	 * : Media files to leave out: video, audio, archives.
	 *
	 * [--media-larger-than=<mb>]
	 * : Leave out media files larger than this size in MB.
	 *
	 * [--media-only=<kind>]
	 * : Only images, svg, fonts, documents, or a comma-separated list of extensions.
	 *
	 * [--media-php]
	 * : Import PHP files among media files too.
	 *
	 * [--themes[=<themes>]]
	 * : Import themes: active, all, or a comma-separated list of theme folders.
	 *
	 * [--themes-except=<themes>]
	 * : Import all themes except these folders.
	 *
	 * [--plugins[=<plugins>]]
	 * : Import plugins: all, active, or a comma-separated list of plugin folders.
	 *
	 * [--plugins-except=<plugins>]
	 * : Import all plugins except these folders.
	 *
	 * [--exclude=<patterns>]
	 * : More files to leave out in every chosen file group (format of .gitignore, paths from the folder of the group), separated by commas.
	 *
	 * [--confirm]
	 * : Confirm the finished import at once; it cannot be undone then.
	 *
	 * [--yes]
	 * : Do not ask before the data of this site are replaced.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp warp import site.zip --media --plugins=all
	 *     $ wp warp import dump.sql.gz --find=//old-site.com --replace=//new-site.com
	 *
	 * @param string[]                   $args       Positional arguments.
	 * @param array<string, string|bool> $assoc_args Options.
	 */
	public function import( array $args, array $assoc_args ): void {
		$file = $args[0] ?? '';

		if ( ! is_file( $file ) || ! is_readable( $file ) ) {
			/* translators: %s: path of a file. */
			WP_CLI::error( sprintf( __( 'The file %s does not exist or cannot be read.', 'wm-warp' ), $file ) );
		}

		$form = self::form( Runner::IMPORT, home_url(), $assoc_args );

		/* translators: 1: domain of this site, 2: domain of the other site. */
		Question::ask( sprintf( __( 'Replace the chosen data of this site (%1$s) with the data of %2$s?', 'wm-warp' ), (string) wp_parse_url( home_url(), PHP_URL_HOST ), wp_basename( $file ) ), $assoc_args, Runner::IMPORT );

		$package = Runs::package( $file );
		$state   = $this->runs->run( Runner::IMPORT, static fn( Runner $runner ): array => $runner->start_import( $package, $form->database, $form->mode, $form->selected, $form->protocol, $form->custom, $form->files, $form->options ), '', $package );
		$this->runs->finish( $state, $assoc_args );
	}

	/**
	 * Starts a pull or push from the options of the command.
	 *
	 * @param string                     $direction  Runner::PULL or Runner::PUSH.
	 * @param string[]                   $args       Positional arguments.
	 * @param array<string, string|bool> $assoc_args Options.
	 */
	private function migrate( string $direction, array $args, array $assoc_args ): void {
		$connection = $this->site( $args[0] ?? '' );

		try {
			$input = Options::input( $direction, Runner::PULL === $direction ? home_url() : $connection->url, $assoc_args );
		} catch ( \InvalidArgumentException $error ) {
			WP_CLI::error( $error->getMessage() );
		}

		$this->start( $connection, $direction, $input, $assoc_args, '' );
	}

	/**
	 * Starts a pull or push, runs it to the end and reports the result.
	 *
	 * @param Connection                         $connection Other site.
	 * @param string                             $direction  Runner::PULL or Runner::PUSH.
	 * @param array<string, string|list<string>> $input      Fields of the migration form.
	 * @param array<string, string|bool>         $assoc_args Options.
	 * @param string                             $saved      ID of the saved settings, empty without them.
	 */
	private function start( Connection $connection, string $direction, array $input, array $assoc_args, string $saved ): void {
		try {
			$form = MigrationForm::from_input( $input );
		} catch ( \RuntimeException $error ) {
			WP_CLI::error( $error->getMessage() );
		}

		$question = Runner::PULL === $direction
			/* translators: 1: domain of this site, 2: domain of the other site. */
			? __( 'Replace the chosen data of this site (%1$s) with the data of %2$s?', 'wm-warp' )
			/* translators: 1: domain of this site, 2: domain of the other site. */
			: __( 'Replace the chosen data of %2$s with the data of this site (%1$s)?', 'wm-warp' );
		Question::ask( sprintf( $question, (string) wp_parse_url( home_url(), PHP_URL_HOST ), $connection->host() ), $assoc_args, $direction );

		$state = $this->runs->run(
			$direction,
			static fn( Runner $runner ): array => $runner->start( $connection, $direction, $form->database, $form->mode, $form->selected, $form->protocol, $form->custom, $form->files, $form->options, ! empty( $assoc_args['overwrite-orders'] ) ),
			$saved
		);
		$this->runs->finish( $state, $assoc_args );
	}

	/**
	 * Stops unless the last migration waits for Confirm or Undo.
	 */
	private function waiting(): void {
		$state = Runner::current();

		if ( null === $state || ! Runs::waits( $state ) ) {
			WP_CLI::error( __( 'No migration waits for confirmation.', 'wm-warp' ) );
		}
	}

	/**
	 * Choices of the migration form from the options of an export or import.
	 *
	 * @param string                     $kind       Runner::EXPORT or Runner::IMPORT.
	 * @param string                     $target     Address of the site whose data are replaced.
	 * @param array<string, string|bool> $assoc_args Options.
	 */
	private static function form( string $kind, string $target, array $assoc_args ): MigrationForm {
		try {
			return MigrationForm::from_input( Options::input( $kind, $target, $assoc_args ) );
		} catch ( \InvalidArgumentException | \RuntimeException $error ) {
			WP_CLI::error( $error->getMessage() );
		}
	}

	/**
	 * Connected site by its domain, address or ID.
	 *
	 * @param string $reference Domain, address or ID.
	 */
	private function site( string $reference ): Connection {
		$reference = strtolower( trim( $reference ) );
		$host      = wp_parse_url( str_contains( $reference, '://' ) ? $reference : 'https://' . $reference, PHP_URL_HOST );

		foreach ( $this->outgoing->all() as $connection ) {
			if ( $connection->id === $reference || ( is_string( $host ) && strtolower( $connection->host() ) === $host ) ) {
				return $connection;
			}
		}

		$hosts = array_map( static fn( Connection $connection ): string => $connection->host(), $this->outgoing->all() );

		WP_CLI::error(
			array() === $hosts
				/* translators: %s: domain or ID given by the user. */
				? sprintf( __( 'The site %s is not connected. No site is connected yet.', 'wm-warp' ), $reference )
				/* translators: 1: domain or ID given by the user, 2: list of domains. */
				: sprintf( __( 'The site %1$s is not connected. Connected sites: %2$s.', 'wm-warp' ), $reference, implode( ', ', $hosts ) )
		);
	}

	/**
	 * Saved settings by their name or ID.
	 *
	 * @param string $reference Name or ID.
	 * @return array{id: string, connection: string, direction: string, name: string, fields: list<array{0: string, 1: string}>, created: int, updated: int}
	 */
	private function saved_settings( string $reference ): array {
		$found = SavedSettings::get( $reference );

		if ( null !== $found ) {
			return $found;
		}

		$named = array_values( array_filter( SavedSettings::all(), static fn( array $entry ): bool => 0 === strcasecmp( $entry['name'], trim( $reference ) ) ) );

		if ( 1 === count( $named ) ) {
			return $named[0];
		}

		WP_CLI::error(
			array() === $named
				/* translators: %s: name given by the user. */
				? sprintf( __( 'There are no saved settings named “%s”. List them with wp warp saved.', 'wm-warp' ), $reference )
				/* translators: %s: name given by the user. */
				: sprintf( __( 'More saved settings are named “%s”. Give the ID from wp warp saved.', 'wm-warp' ), $reference )
		);
	}

	/**
	 * One line about a migration from the history.
	 *
	 * @param array{direction: string, host: string, started: int, status: string} $entry Entry of the history.
	 */
	private static function history_line( array $entry ): string {
		return sprintf( '%s %s · %s · %s', $entry['direction'], $entry['host'], $entry['status'], self::time( $entry['started'] ) );
	}

	/**
	 * Date and time in the time zone of the site.
	 *
	 * @param int $time Unix time.
	 */
	private static function time( int $time ): string {
		return $time > 0 ? wp_date( 'Y-m-d H:i', $time ) . '' : '';
	}

	/**
	 * Text value of a log entry.
	 *
	 * @param array<string, mixed> $entry Entry.
	 * @param string               $key   Key.
	 */
	private static function text_value( array $entry, string $key ): string {
		return is_scalar( $entry[ $key ] ?? null ) ? (string) $entry[ $key ] : '';
	}
}
