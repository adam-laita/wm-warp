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
use WM\Warp\Database\DbOptions;
use WM\Warp\Database\Schema;
use WM\Warp\Files\Groups;
use WM\Warp\Files\Presets;
use WM\Warp\Migration\History;
use WM\Warp\Migration\Runner;
use WM\Warp\Sites\Connection;
use WM\Warp\Sites\ConnectionStore;
use WM\Warp\Sites\Connector;
use WM\Warp\Sites\SavedSettings;
use WM\Warp\Sites\SiteIdentity;
use WM\Warp\Support\Log;
use WM\Warp\Support\Memory;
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
	public function __construct( private SiteIdentity $identity, private ConnectionStore $outgoing ) {}

	/**
	 * Registers the command.
	 *
	 * @param SiteIdentity    $identity Identity of this site.
	 * @param ConnectionStore $outgoing Sites this site connected to.
	 */
	public static function register( SiteIdentity $identity, ConnectionStore $outgoing ): void {
		WP_CLI::add_command( 'warp', new self( $identity, $outgoing ) );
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

		$auth_user = self::text_option( $assoc_args, 'auth-user' );
		$insecure  = true === Utils\get_flag_value( $assoc_args, 'allow-insecure', false );

		try {
			$connection = ( new Connector( $this->identity, $this->outgoing ) )->connect(
				trim( $key ),
				$auth_user,
				self::text_option( $assoc_args, 'auth-password' ),
				self::text_option( $assoc_args, 'ip' ),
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
		WP_CLI::confirm( sprintf( __( 'Disconnect the site %s and delete its saved settings?', 'wm-warp' ), $connection->display_name() ), $assoc_args );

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
		$input     = MigrationForm::input_of( $saved['fields'] );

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
		$this->report( $progress );

		if ( self::waits( $state ) ) {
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
		WP_CLI::confirm( __( 'Confirm the migration? It cannot be undone then.', 'wm-warp' ), $assoc_args );
		$this->settle( 'confirm' );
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
		WP_CLI::confirm( __( 'Undo the migration? The target gets its previous data back.', 'wm-warp' ), $assoc_args );
		$this->settle( 'rollback' );
	}

	/**
	 * Cancels the running migration (e.g. after Ctrl+C); the target keeps its data.
	 */
	public function cancel(): void {
		$state = Runner::current();

		if ( null === $state || Runner::RUNNING !== $state['status'] ) {
			WP_CLI::error( __( 'No migration is running.', 'wm-warp' ) );
		}

		try {
			( new Runner( $this->identity, $this->outgoing ) )->cancel();
		} catch ( \Throwable $error ) {
			self::fail( 'cancel', $error );
		}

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
		$last    = max( 0, (int) self::text_option( $assoc_args, 'last', '20' ) );
		$format  = self::text_option( $assoc_args, 'format', 'table' );
		$entries = Log::entries( self::text_option( $assoc_args, 'run' ) );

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
	 * Starts a pull or push from the options of the command.
	 *
	 * @param string                     $direction  Runner::PULL or Runner::PUSH.
	 * @param string[]                   $args       Positional arguments.
	 * @param array<string, string|bool> $assoc_args Options.
	 */
	private function migrate( string $direction, array $args, array $assoc_args ): void {
		$connection = $this->site( $args[0] ?? '' );

		try {
			$input = self::input( $direction, $connection, $assoc_args );
		} catch ( \InvalidArgumentException $error ) {
			WP_CLI::error( $error->getMessage() );
		}

		$this->start( $connection, $direction, $input, $assoc_args, '' );
	}

	/**
	 * Fields of the migration form from the options of the command, with the defaults of the form.
	 *
	 * @param string                     $direction  Runner::PULL or Runner::PUSH.
	 * @param Connection                 $connection Other site.
	 * @param array<string, string|bool> $assoc_args Options.
	 * @return array<string, string|list<string>>
	 * @throws \InvalidArgumentException When an option is invalid.
	 */
	public static function input( string $direction, Connection $connection, array $assoc_args ): array {
		$flag  = static fn( string $name, bool $default_value ): bool => true === Utils\get_flag_value( $assoc_args, $name, $default_value );
		$input = array( 'smart' => '1' );

		// Database.
		if ( $flag( 'database', true ) ) {
			$input['database'] = '1';
		}

		$tables = self::text_option( $assoc_args, 'tables', Schema::MODE_PREFIX );
		if ( in_array( $tables, array( Schema::MODE_PREFIX, Schema::MODE_ALL ), true ) ) {
			$input['mode'] = $tables;
		} else {
			$input['mode']   = Schema::MODE_SELECTED;
			$input['tables'] = self::list_option( $tables );
		}

		// Find & replace.
		$finds    = self::list_option( self::text_option( $assoc_args, 'find' ) );
		$replaces = self::list_option( self::text_option( $assoc_args, 'replace' ), false );
		if ( count( $finds ) !== count( $replaces ) && array() !== $finds ) {
			throw new \InvalidArgumentException( __( 'Give as many texts in --replace as in --find.', 'wm-warp' ) );
		}
		if ( array() !== $finds ) {
			$input['find']    = $finds;
			$input['replace'] = array_slice( $replaces, 0, count( $finds ) );
		}

		$target = Runner::PULL === $direction ? home_url() : $connection->url;
		if ( $flag( 'protocol', str_starts_with( $target, 'https://' ) ) ) {
			$input['protocol'] = '1';
		}

		// More options.
		$skip = self::text_option( $assoc_args, 'skip', implode( ',', DbOptions::DEFAULT_FILTERS ) );
		$skip = 'none' === $skip ? array() : self::list_option( $skip );
		if ( array() !== array_diff( $skip, DbOptions::FILTERS ) ) {
			/* translators: %s: list of values. */
			throw new \InvalidArgumentException( sprintf( __( 'Unknown value of --skip. Use: %s.', 'wm-warp' ), implode( ', ', array_diff( DbOptions::FILTERS, array( DbOptions::LOGS ) ) ) ) );
		}
		$input['skip'] = $skip;

		foreach ( array(
			'guid'         => $flag( 'guid', true ),
			'keep_plugins' => $flag( 'keep-plugins', false ),
			'keep_users'   => $flag( 'keep-users', false ),
			'skip_logs'    => $flag( 'skip-logs', false ),
			'keep_env'     => $flag( 'keep-env', true ),
			'protect'      => $flag( 'protect', Runner::PUSH === $direction ),
		) as $name => $on ) {
			if ( $on ) {
				$input[ $name ] = '1';
			}
		}

		return array_merge( $input, self::media_input( $assoc_args ), self::items_input( Groups::THEMES, $assoc_args ), self::items_input( Groups::PLUGINS, $assoc_args ) );
	}

	/**
	 * Fields of media files.
	 *
	 * @param array<string, string|bool> $assoc_args Options.
	 * @return array<string, string|list<string>>
	 * @throws \InvalidArgumentException When an option is invalid.
	 */
	private static function media_input( array $assoc_args ): array {
		$media = $assoc_args['media'] ?? null;
		$since = self::text_option( $assoc_args, 'media-since' );

		if ( null === $media && '' === $since ) {
			return array();
		}

		$mode = '' !== $since ? 'since' : ( is_string( $media ) ? $media : 'sync' );

		if ( ! in_array( $mode, array( 'sync', 'since', 'mirror' ), true ) ) {
			throw new \InvalidArgumentException( __( 'Unknown value of --media. Use: sync, mirror or since.', 'wm-warp' ) );
		}

		$input = array(
			'files_uploads'    => '1',
			'uploads_mode'     => $mode,
			'uploads_since'    => $since,
			'uploads_excludes' => implode( "\n", Groups::default_excludes( Groups::UPLOADS ) ),
		);

		$skip = self::list_option( self::text_option( $assoc_args, 'media-skip' ) );
		if ( array() !== array_diff( $skip, array_keys( Presets::SKIP ) ) ) {
			/* translators: %s: list of values. */
			throw new \InvalidArgumentException( sprintf( __( 'Unknown value of --media-skip. Use: %s.', 'wm-warp' ), implode( ', ', array_keys( Presets::SKIP ) ) ) );
		}

		$larger = self::text_option( $assoc_args, 'media-larger-than' );
		if ( '' !== $larger ) {
			$skip[]                  = Presets::BIG;
			$input['uploads_big_mb'] = $larger;
		}
		$input['uploads_skip'] = $skip;

		$only = self::text_option( $assoc_args, 'media-only' );
		if ( '' !== $only ) {
			$input['uploads_only'] = isset( Presets::ONLY[ $only ] ) ? $only : Presets::CUSTOM;
			if ( ! isset( Presets::ONLY[ $only ] ) ) {
				$input['uploads_only_custom'] = $only;
			}
		}

		if ( true === Utils\get_flag_value( $assoc_args, 'media-php', false ) ) {
			$input['uploads_php'] = '1';
		}

		return $input;
	}

	/**
	 * Fields of themes or plugins.
	 *
	 * @param string                     $group      Groups::THEMES or Groups::PLUGINS.
	 * @param array<string, string|bool> $assoc_args Options.
	 * @return array<string, string|list<string>>
	 */
	private static function items_input( string $group, array $assoc_args ): array {
		$chosen = $assoc_args[ $group ] ?? null;
		$except = self::text_option( $assoc_args, $group . '-except' );

		if ( null === $chosen && '' === $except ) {
			return array();
		}

		$input = array(
			'files_' . $group    => '1',
			$group . '_excludes' => implode( "\n", Groups::default_excludes( $group ) ),
			$group . '_markdown' => 'keep',
			$group . '_mode'     => Groups::THEMES === $group ? 'active' : 'all',
		);

		if ( '' !== $except ) {
			$input[ $group . '_mode' ]  = 'except';
			$input[ $group . '_items' ] = self::list_option( $except );
		} elseif ( is_string( $chosen ) && in_array( $chosen, array( 'all', 'active' ), true ) ) {
			$input[ $group . '_mode' ] = $chosen;
		} elseif ( is_string( $chosen ) && '' !== $chosen ) {
			$input[ $group . '_mode' ]  = 'selected';
			$input[ $group . '_items' ] = self::list_option( $chosen );
		}

		return $input;
	}

	/**
	 * Starts the migration, runs it to the end and reports the result.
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
		WP_CLI::confirm( sprintf( $question, (string) wp_parse_url( home_url(), PHP_URL_HOST ), $connection->host() ), $assoc_args );

		Memory::prepare();
		$runner = new Runner( $this->identity, $this->outgoing );

		try {
			$state = $runner->start( $connection, $direction, $form->database, $form->mode, $form->selected, $form->protocol, $form->custom, $form->files, $form->options );
			if ( '' !== $saved ) {
				// History shows the saved settings the migration was started from.
				$user = wp_get_current_user();
				$runner->issue_key( $user->exists() ? $user->user_login : '', '', $saved );
			}
		} catch ( \Throwable $error ) {
			self::fail( 'start', $error );
		}

		// A fatal error (memory) ends PHP without an exception: end the run as failed and log it.
		register_shutdown_function( array( MigrationAjax::class, 'on_fatal' ), $runner );

		$this->drive( $runner, $state, $assoc_args );
	}

	/**
	 * Runs the steps of the migration and reports the result.
	 *
	 * @param Runner                     $runner     Runner.
	 * @param array<string, mixed>       $state      State after the start.
	 * @param array<string, string|bool> $assoc_args Options.
	 */
	private function drive( Runner $runner, array $state, array $assoc_args ): void {
		$last = '';

		while ( Runner::RUNNING === $state['status'] ) {
			try {
				$state = $runner->step();
			} catch ( \Throwable $error ) {
				self::fail( 'step', $error );
			}

			if ( true === ( $state['busy'] ?? false ) ) {
				sleep( 1 );
				continue;
			}

			$progress = MigrationAjax::progress( $state );
			$line     = sprintf( '%3d %% · %s', (int) $progress['percent'], (string) $progress['phase'] );

			if ( $line !== $last && Runner::RUNNING === $state['status'] ) {
				WP_CLI::log( $line . ( '' === (string) $progress['stats'] ? '' : ' · ' . (string) $progress['stats'] ) );
				$last = $line;
			}
		}

		$progress = MigrationAjax::progress( $state );
		$this->report( $progress );

		if ( Runner::FAILED === $state['status'] ) {
			WP_CLI::error( __( 'The migration failed; the target keeps its data. Details: wp warp log', 'wm-warp' ) );
		}

		if ( Runner::CANCELLED === $state['status'] ) {
			WP_CLI::warning( __( 'The migration is cancelled; the target keeps its data.', 'wm-warp' ) );
			return;
		}

		if ( true === Utils\get_flag_value( $assoc_args, 'confirm', false ) ) {
			$this->settle( 'confirm' );
			return;
		}

		WP_CLI::success( __( 'The migration is done. Check the target, then run wp warp confirm, or wp warp undo to get its previous data back.', 'wm-warp' ) );
	}

	/**
	 * Prints the summary, notes, warnings and the error of a migration.
	 *
	 * @param array<string, mixed> $progress Progress (MigrationAjax::progress()).
	 */
	private function report( array $progress ): void {
		foreach ( array( 'summary', 'note' ) as $key ) {
			if ( is_string( $progress[ $key ] ?? null ) && '' !== $progress[ $key ] ) {
				WP_CLI::log( $progress[ $key ] );
			}
		}

		foreach ( is_array( $progress['warnings'] ?? null ) ? $progress['warnings'] : array() as $warning ) {
			WP_CLI::warning( (string) $warning );
		}

		$error = is_array( $progress['error'] ?? null ) ? $progress['error'] : null;
		if ( null !== $error ) {
			WP_CLI::log( trim( (string) $error['message'] . ' ' . (string) $error['where'] ) );
		}
	}

	/**
	 * Confirms or undoes the finished migration.
	 *
	 * @param string $command "confirm" or "rollback".
	 */
	private function settle( string $command ): void {
		$runner = new Runner( $this->identity, $this->outgoing );

		try {
			$state = 'confirm' === $command ? $runner->confirm() : $runner->rollback();
		} catch ( \Throwable $error ) {
			self::fail( $command, $error );
		}

		$note = MigrationAjax::progress( $state )['note'];
		if ( is_string( $note ) && '' !== $note ) {
			WP_CLI::log( $note );
		}

		if ( Runner::ROLLED_BACK === $state['status'] ) {
			WP_CLI::success( __( 'The migration is undone; the target has its previous data back.', 'wm-warp' ) );
			return;
		}

		WP_CLI::success( __( 'The migration is confirmed.', 'wm-warp' ) );
	}

	/**
	 * Stops unless the last migration waits for Confirm or Undo.
	 */
	private function waiting(): void {
		$state = Runner::current();

		if ( null === $state || ! self::waits( $state ) ) {
			WP_CLI::error( __( 'No migration waits for confirmation.', 'wm-warp' ) );
		}
	}

	/**
	 * Whether a migration waits for Confirm or Undo; a finished export has nothing to confirm.
	 *
	 * @param array<string, mixed> $state State.
	 */
	private static function waits( array $state ): bool {
		return Runner::DONE === $state['status'] && Runner::EXPORT !== $state['direction'];
	}

	/**
	 * Logs the error of a command of a migration and stops.
	 *
	 * @param string     $command Command.
	 * @param \Throwable $error   Error.
	 * @return never
	 */
	private static function fail( string $command, \Throwable $error ): void {
		$state = Runner::current();

		Log::error(
			(string) ( $state['direction'] ?? 'migration' ),
			$error->getMessage(),
			array(
				'command' => $command,
				'run'     => 'start' === $command ? '' : (string) ( $state['id'] ?? '' ),
				'reason'  => $error instanceof ClientError ? $error->reason : '',
				'details' => array(
					'exception' => get_class( $error ),
					'where'     => basename( $error->getFile() ) . ':' . $error->getLine(),
					'cli'       => true,
				) + ( $error instanceof ClientError ? $error->details : array() ),
			)
		);

		WP_CLI::error( $error->getMessage() );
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
	 * Text option.
	 *
	 * @param array<string, string|bool> $assoc_args    Options.
	 * @param string                     $name          Option name.
	 * @param string                     $default_value Default.
	 */
	private static function text_option( array $assoc_args, string $name, string $default_value = '' ): string {
		$value = $assoc_args[ $name ] ?? $default_value;

		return is_string( $value ) ? trim( $value ) : $default_value;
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

	/**
	 * Values separated by commas.
	 *
	 * @param string $text      Text.
	 * @param bool   $non_empty Whether to leave out empty values.
	 * @return list<string>
	 */
	private static function list_option( string $text, bool $non_empty = true ): array {
		if ( '' === $text ) {
			return array();
		}

		$values = array_map( 'trim', explode( ',', $text ) );

		return $non_empty ? array_values( array_filter( $values, static fn( string $value ): bool => '' !== $value ) ) : $values;
	}
}
