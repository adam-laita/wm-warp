<?php
/**
 * Migration requests of the admin page.
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Admin;

use WM\Warp\Api\ClientError;
use WM\Warp\Database\DbOptions;
use WM\Warp\Database\ReplaceRule;
use WM\Warp\Database\Schema;
use WM\Warp\Files\Excludes;
use WM\Warp\Files\Groups;
use WM\Warp\Files\Presets;
use WM\Warp\Migration\Runner;
use WM\Warp\Sites\ConnectionStore;
use WM\Warp\Sites\SavedSettings;
use WM\Warp\Sites\SiteIdentity;
use WM\Warp\Support\Log;
use WM\Warp\Support\Memory;

/**
 * Endpoint of admin-ajax.php the browser uses to run a migration step by step:
 * start, step, cancel, confirm, rollback. Every request checks the capability and the nonce.
 */
final class MigrationAjax {

	public const ACTION = 'wm_warp_migration';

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
		// A pull can log the user out (the users table was replaced); Confirm and Undo then use the key.
		add_action( 'wp_ajax_nopriv_' . self::ACTION, array( $this, 'handle' ) );
	}

	/**
	 * Handles a request.
	 *
	 * @throws \RuntimeException When the command is unknown (sent back as an error).
	 */
	public function handle(): void {
		$command = isset( $_POST['command'] ) ? sanitize_key( wp_unslash( $_POST['command'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked right below.
		$key     = isset( $_POST['key'] ) ? sanitize_key( wp_unslash( $_POST['key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The key is checked instead of the nonce.
		$trusted = current_user_can( AdminPage::CAPABILITY ) && false !== check_ajax_referer( self::ACTION, 'nonce', false );

		if ( ! $trusted && ! ( in_array( $command, array( 'confirm', 'rollback' ), true ) && Runner::key_matches( $key ) ) ) {
			wp_send_json_error( array( 'message' => __( 'Your session has expired. Reload the page.', 'wm-warp' ) ), 403 );
		}

		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 300 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- Migration steps.
		}
		Memory::prepare();

		$runner = new Runner( $this->identity, $this->outgoing );
		$login  = wp_get_current_user()->user_login;
		$issued = '';
		// A pull or import replaces the options and users; the answer stays in the language of the page.
		$locale = determine_locale();

		// A fatal error (memory, time) ends PHP without an exception: end the run as failed and log it.
		if ( 'step' === $command ) {
			register_shutdown_function( array( self::class, 'on_fatal' ), $runner );
		}

		try {
			$state = match ( $command ) {
				'start'    => $this->start( $runner ),
				'step'     => $runner->step(),
				'status'   => $this->status( $runner ),
				'cancel'   => $runner->cancel(),
				'confirm'  => $runner->confirm(),
				'rollback' => $runner->rollback(),
				default    => throw new \RuntimeException( __( 'Unknown command.', 'wm-warp' ) ),
			};

			if ( 'start' === $command ) {
				$token  = isset( $_POST['token'] ) ? substr( sanitize_key( wp_unslash( $_POST['token'] ) ), 0, 64 ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked above.
				$saved  = isset( $_POST['saved'] ) ? sanitize_key( wp_unslash( $_POST['saved'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked above.
				$known  = null !== SavedSettings::get( $saved );
				$issued = $runner->issue_key( $login, $token, $known ? $saved : '' );
			}

			// The answer to Start got lost: the page that started the run gets a new key for Confirm and Undo.
			$asked = isset( $_POST['token'] ) ? substr( sanitize_key( wp_unslash( $_POST['token'] ) ), 0, 64 ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked above.
			if ( 'status' === $command && '' !== $asked && hash_equals( (string) ( $state['token'] ?? '' ), $asked ) && Runner::here( $state ) ) {
				$issued = $runner->issue_key( $login, $asked );
				$state  = Runner::state();
			}
		} catch ( \Throwable $error ) {
			Log::error(
				'migration',
				$error->getMessage(),
				array(
					'command' => $command,
					'reason'  => $error instanceof ClientError ? $error->reason : '',
					'details' => array(
						'exception' => get_class( $error ),
						'where'     => basename( $error->getFile() ) . ':' . $error->getLine(),
					) + ( $error instanceof ClientError ? $error->details : array() ),
				)
			);
			wp_send_json_error( array( 'message' => $error->getMessage() ) );
		}

		$switched = determine_locale() !== $locale && switch_to_locale( $locale );
		$progress = self::progress( $state );
		if ( $switched ) {
			restore_previous_locale();
		}

		if ( '' !== $issued ) {
			$progress['key'] = $issued;
		}

		// A pull or import replaced the users of this site: log in again the user who started it, with a new nonce.
		if ( Runner::here( $state ) && in_array( $command, array( 'step', 'rollback' ), true ) && in_array( $state['status'], array( Runner::DONE, Runner::ROLLED_BACK ), true ) ) {
			$progress['nonce']     = self::log_in_again( is_string( $state['user'] ?? null ) ? $state['user'] : $login );
			$progress['logged_in'] = '' !== $progress['nonce'];
		}

		wp_send_json_success( $progress );
	}

	/**
	 * After a fatal error of a step: gives PHP a little memory back and ends the run as failed.
	 *
	 * @param Runner $runner Runner.
	 */
	public static function on_fatal( Runner $runner ): void {
		$error = error_get_last();

		if ( null === $error || 0 === ( $error['type'] & ( E_ERROR | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR ) ) ) {
			return;
		}

		$limit = (string) ini_get( 'memory_limit' );
		ini_set( 'memory_limit', (string) ( memory_get_usage( true ) + 64 * 1024 * 1024 ) ); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- Room to record the failure after running out of memory.

		try {
			$runner->crashed( $error['message'], $error['file'], $error['line'], $limit );
		} catch ( \Throwable $failure ) {
			unset( $failure );
		}
	}

	/**
	 * State of the run after a step request failed. HTTP 500 means PHP stopped the step: end the run as
	 * failed when its own shutdown could not (e.g. another plugin failed first).
	 *
	 * @param Runner $runner Runner.
	 * @return array<string, mixed>
	 */
	private function status( Runner $runner ): array {
		// Nonce checked in handle().
		if ( isset( $_POST['crashed'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$runner->crashed( '', '', 0, (string) ini_get( 'memory_limit' ) );
		}

		// The page lost the connection to this site during a step and checks whether to go on.
		if ( isset( $_POST['interrupted'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$state = Runner::state();
			Log::warning(
				(string) $state['direction'],
				__( 'The connection between the browser and this site was interrupted during the migration. The page checked the state and went on.', 'wm-warp' ),
				array(
					'run'    => (string) $state['id'],
					'status' => (string) $state['status'],
				)
			);
		}

		return Runner::state();
	}

	/**
	 * Starts a migration from the submitted form.
	 *
	 * @param Runner $runner Runner.
	 * @return array<string, mixed>
	 * @throws \RuntimeException When the form is invalid.
	 */
	private function start( Runner $runner ): array {
		// Nonce checked in handle().
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$kind       = isset( $_POST['kind'] ) ? sanitize_key( wp_unslash( $_POST['kind'] ) ) : '';
		$package    = isset( $_POST['package'] ) ? sanitize_key( wp_unslash( $_POST['package'] ) ) : '';
		$connection = $this->outgoing->get( isset( $_POST['connection'] ) ? sanitize_key( wp_unslash( $_POST['connection'] ) ) : '' );
		$direction  = isset( $_POST['direction'] ) && Runner::PUSH === $_POST['direction'] ? Runner::PUSH : Runner::PULL;
		$database   = ! empty( $_POST['database'] );
		$mode       = isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : Schema::MODE_PREFIX;
		$selected   = isset( $_POST['tables'] ) && is_array( $_POST['tables'] ) ? array_values( array_map( 'sanitize_text_field', wp_unslash( $_POST['tables'] ) ) ) : array();
		$protocol   = ! empty( $_POST['protocol'] );
		$finds      = isset( $_POST['find'] ) && is_array( $_POST['find'] ) ? array_values( wp_unslash( $_POST['find'] ) ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Search text is used as data, exactly as typed.
		$replaces   = isset( $_POST['replace'] ) && is_array( $_POST['replace'] ) ? array_values( wp_unslash( $_POST['replace'] ) ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Replacement is used as data, exactly as typed.
		$cases      = isset( $_POST['case'] ) && is_array( $_POST['case'] ) ? array_map( 'absint', wp_unslash( $_POST['case'] ) ) : array();
		$regexes    = isset( $_POST['regex'] ) && is_array( $_POST['regex'] ) ? array_map( 'absint', wp_unslash( $_POST['regex'] ) ) : array();
		$skip       = isset( $_POST['skip'] ) && is_array( $_POST['skip'] ) ? array_map( 'sanitize_key', wp_unslash( $_POST['skip'] ) ) : array();
		$options    = new DbOptions(
			DbOptions::clean( ! empty( $_POST['skip_logs'] ) ? array_merge( $skip, array( DbOptions::LOGS ) ) : array_diff( $skip, array( DbOptions::LOGS ) ) ),
			! empty( $_POST['guid'] ),
			! empty( $_POST['keep_plugins'] ),
			! empty( $_POST['keep_users'] ),
			! empty( $_POST['keep_env'] ),
			! empty( $_POST['protect'] )
		);
		// phpcs:enable

		if ( null === $connection && ! in_array( $kind, array( Runner::EXPORT, Runner::IMPORT ), true ) ) {
			throw new \RuntimeException( __( 'The site is no longer connected.', 'wm-warp' ) );
		}

		if ( ! in_array( $mode, array( Schema::MODE_PREFIX, Schema::MODE_ALL, Schema::MODE_SELECTED ), true ) ) {
			$mode = Schema::MODE_PREFIX;
		}

		if ( $database && Schema::MODE_SELECTED === $mode && array() === $selected ) {
			throw new \RuntimeException( __( 'Choose at least one table.', 'wm-warp' ) );
		}

		$custom = array();
		foreach ( $finds as $index => $find ) {
			$find    = is_string( $find ) ? $find : '';
			$replace = is_string( $replaces[ $index ] ?? null ) ? $replaces[ $index ] : '';
			$regex   = in_array( $index, $regexes, true );

			if ( '' === $find ) {
				continue;
			}

			if ( $regex && ! ReplaceRule::is_valid_regex( $find ) ) {
				/* translators: %s: regular expression entered by the user. */
				throw new \RuntimeException( sprintf( __( 'The regular expression %s is not valid. Write it with delimiters, e.g. /old-(\d+)/.', 'wm-warp' ), $find ) );
			}

			$custom[] = new ReplaceRule( $find, $replace, $regex, in_array( $index, $cases, true ) );
		}

		if ( Runner::EXPORT === $kind ) {
			return $runner->start_export( $database, $mode, $selected, $custom, self::files(), $options );
		}

		if ( Runner::IMPORT === $kind ) {
			return $runner->start_import( $package, $database, $mode, $selected, $protocol, $custom, self::files(), $options );
		}

		if ( null === $connection ) {
			throw new \RuntimeException( __( 'The site is no longer connected.', 'wm-warp' ) );
		}

		return $runner->start( $connection, $direction, $database, $mode, $selected, $protocol, $custom, self::files(), $options );
	}

	/**
	 * File groups chosen in the form.
	 *
	 * @return list<array{group: string, mode: string, selected: list<string>, since: int, excludes: list<string>, allow_php: bool, max_size: int}>
	 * @throws \RuntimeException When the date, the extensions or the size is missing.
	 */
	private static function files(): array {
		// Nonce checked in handle().
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$files = array();

		foreach ( Groups::ALL as $group ) {
			if ( empty( $_POST[ 'files_' . $group ] ) ) {
				continue;
			}

			$mode     = isset( $_POST[ $group . '_mode' ] ) ? sanitize_key( wp_unslash( $_POST[ $group . '_mode' ] ) ) : '';
			$selected = isset( $_POST[ $group . '_items' ] ) && is_array( $_POST[ $group . '_items' ] ) ? array_values( array_map( 'sanitize_text_field', wp_unslash( $_POST[ $group . '_items' ] ) ) ) : array();
			$excludes = isset( $_POST[ $group . '_excludes' ] ) ? sanitize_textarea_field( wp_unslash( $_POST[ $group . '_excludes' ] ) ) : '';
			$markdown = isset( $_POST[ $group . '_markdown' ] ) ? sanitize_key( wp_unslash( $_POST[ $group . '_markdown' ] ) ) : '';
			$since    = 0;
			$presets  = array();
			$max_size = 0;

			if ( Groups::UPLOADS === $group ) {
				$mode = in_array( $mode, array( 'sync', 'since', 'mirror' ), true ) ? $mode : 'sync';

				// Presets of media files (4.13 A).
				$skip   = isset( $_POST['uploads_skip'] ) && is_array( $_POST['uploads_skip'] ) ? array_values( array_map( 'sanitize_key', wp_unslash( $_POST['uploads_skip'] ) ) ) : array();
				$only   = isset( $_POST['uploads_only'] ) ? sanitize_key( wp_unslash( $_POST['uploads_only'] ) ) : '';
				$custom = isset( $_POST['uploads_only_custom'] ) ? sanitize_text_field( wp_unslash( $_POST['uploads_only_custom'] ) ) : '';

				if ( Presets::CUSTOM === $only && array() === Presets::extensions( $custom ) ) {
					throw new \RuntimeException( __( 'Enter the extensions of the media files to transfer, e.g. jpg, png.', 'wm-warp' ) );
				}

				$presets = Presets::patterns( array_values( array_intersect( $skip, array_keys( Presets::SKIP ) ) ), $only, $custom );

				if ( in_array( 'big', $skip, true ) ) {
					$megabytes = isset( $_POST['uploads_big_mb'] ) ? absint( wp_unslash( $_POST['uploads_big_mb'] ) ) : 0;

					if ( $megabytes < 1 ) {
						throw new \RuntimeException( __( 'Enter the size in MB above which media files are left out.', 'wm-warp' ) );
					}

					$max_size = $megabytes * MB_IN_BYTES;
				}

				if ( 'since' === $mode ) {
					$date  = isset( $_POST['uploads_since'] ) ? sanitize_text_field( wp_unslash( $_POST['uploads_since'] ) ) : '';
					$since = 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ? (int) ( new \DateTimeImmutable( $date, wp_timezone() ) )->getTimestamp() : 0;

					if ( 0 === $since ) {
						throw new \RuntimeException( __( 'Enter the date from which media files are transferred.', 'wm-warp' ) );
					}
				}
			} else {
				$default = Groups::THEMES === $group ? 'active' : 'all';
				$mode    = in_array( $mode, array( 'all', 'active', 'selected', 'except' ), true ) ? $mode : $default;
			}

			$files[] = array(
				'group'     => $group,
				'mode'      => $mode,
				'selected'  => $selected,
				'since'     => $since,
				'excludes'  => array_merge( $presets, Groups::markdown_excludes( $markdown ), Excludes::lines( $excludes ) ),
				'allow_php' => Groups::UPLOADS === $group && ! empty( $_POST['uploads_php'] ),
				'max_size'  => $max_size,
			);
		}
		// phpcs:enable

		return $files;
	}

	/**
	 * Final text when the target had confirmed or undone the migration before (push).
	 *
	 * @param array<string, mixed> $state Runner state.
	 */
	private static function note_text( array $state ): string {
		if ( true !== ( $state['earlier'] ?? false ) ) {
			return '';
		}

		return Runner::ROLLED_BACK === $state['status']
			/* translators: %s: domain of the other site. */
			? sprintf( __( 'The migration was already undone on %s; its previous data are back.', 'wm-warp' ), (string) $state['host'] )
			/* translators: %s: domain of the other site. */
			: sprintf( __( 'The migration was already confirmed on %s.', 'wm-warp' ), (string) $state['host'] );
	}

	/**
	 * Logs the user in again after the users table was replaced.
	 *
	 * @param string $login Login of the user who started the migration.
	 * @return string New nonce, empty when the user does not exist on this site any more.
	 */
	public static function log_in_again( string $login ): string {
		wp_cache_flush();

		$user = get_user_by( 'login', $login );

		if ( ! $user instanceof \WP_User || ! user_can( $user, AdminPage::CAPABILITY ) ) {
			return '';
		}

		$capture = static function ( string $cookie ): void {
			$_COOKIE[ LOGGED_IN_COOKIE ] = $cookie;
		};

		add_action( 'set_logged_in_cookie', $capture );
		wp_set_auth_cookie( $user->ID, false, is_ssl() );
		remove_action( 'set_logged_in_cookie', $capture );
		wp_set_current_user( $user->ID );

		return wp_create_nonce( self::ACTION );
	}

	/**
	 * Progress for the browser.
	 *
	 * @param array<string, mixed> $state Runner state.
	 * @return array<string, mixed>
	 */
	public static function progress( array $state ): array {
		$tables  = is_array( $state['tables'] ?? null ) ? $state['tables'] : array();
		$files   = is_array( $state['files'] ?? null ) ? $state['files'] : null;
		$current = (string) ( $tables[ (int) $state['index'] ]['info']['name'] ?? '' );
		$status  = (string) $state['status'];
		$percent = Runner::DONE === $status || Runner::CONFIRMED === $status || Runner::ROLLED_BACK === $status ? 100 : (int) ( $state['percent'] ?? 0 );
		$end     = (int) $state['finished'] > 0 ? (int) $state['finished'] : time();
		$error   = is_array( $state['error'] ?? null ) ? $state['error'] : null;

		$package = Runner::EXPORT === ( $state['direction'] ?? '' ) && Runner::RUNNING !== $status ? (string) ( $state['package'] ?? '' ) : '';

		return array(
			'status'   => $status,
			'busy'     => true === ( $state['busy'] ?? false ),
			'token'    => (string) ( $state['token'] ?? '' ),
			'package'  => $package,
			'download' => '' === $package ? '' : PackageActions::download_url( $package ),
			'percent'  => $percent,
			'phase'    => self::phase_text( $state, $current, count( $tables ) ),
			'stages'   => self::stages( $state ),
			'stats'    => self::stats_text( (int) $state['bytes'], max( 1, $end - (int) $state['started'] ) ),
			'summary'  => self::summary_text( $state ),
			'note'     => self::note_text( $state ),
			'warnings' => Runner::RUNNING === $status ? array() : array_slice( array_merge( self::kept_warnings( $state ), null === $files ? array() : array_map( 'strval', (array) $files['warnings'] ) ), 0, 50 ),
			'error'    => null === $error ? null : array(
				'message' => (string) $error['message'],
				'where'   => '' !== (string) $error['table']
					/* translators: %s: table name. */
					? sprintf( __( 'Table %s', 'wm-warp' ), (string) $error['table'] )
					: '',
				'details' => (string) wp_json_encode( $error['details'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ),
			),
		);
	}

	/**
	 * Stages of the migration in the order they run, each pending, active or done: the database,
	 * then every chosen group of files, then the finish (replacing files and tables).
	 *
	 * File groups are compared together before any of them is transferred, so while comparing, every
	 * group compared so far is active; during the transfer the groups go one after another.
	 *
	 * @param array<string, mixed> $state Runner state.
	 * @return list<array{label: string, status: string}>
	 */
	public static function stages( array $state ): array {
		$finished = in_array( (string) $state['status'], array( Runner::DONE, Runner::CONFIRMED, Runner::ROLLED_BACK ), true );
		$order    = array(
			'prepare' => 0,
			'tables'  => 1,
			'files'   => 2,
			'swap'    => 3,
			'finish'  => 3,
		);
		$at       = $finished ? 4 : ( $order[ (string) $state['phase'] ] ?? 4 );
		$files    = is_array( $state['files'] ?? null ) ? $state['files'] : null;
		$step     = null === $files ? '' : (string) $files['step'];
		$labels   = array(
			'uploads' => __( 'Media Uploads', 'wm-warp' ),
			'themes'  => __( 'Themes', 'wm-warp' ),
			'plugins' => __( 'Plugins', 'wm-warp' ),
		);
		$stages   = array();

		if ( true === ( $state['database'] ?? false ) ) {
			$stages[] = array(
				'label'  => __( 'Database', 'wm-warp' ),
				'status' => $at >= 2 ? 'done' : 'active',
			);
		}

		foreach ( null === $files ? array() : array_values( (array) $files['jobs'] ) as $index => $job ) {
			if ( $at < 2 ) {
				$status = 'pending';
			} elseif ( $at > 2 || in_array( $step, array( 'copy', 'plan', 'swap', 'swapped' ), true ) ) {
				$status = 'done';
			} elseif ( 'transfer' === $step ) {
				$current = (int) ( $files['current'] ?? 0 );
				$status  = $index < $current ? 'done' : ( $index === $current ? 'active' : 'pending' );
			} elseif ( 'scan' === $step ) {
				$status = $index <= (int) $files['job'] ? 'active' : 'pending';
			} else {
				$status = 'active';
			}

			$group    = is_array( $job ) ? (string) $job['group'] : '';
			$stages[] = array(
				'label'  => $labels[ $group ] ?? $group,
				'status' => $status,
			);
		}

		if ( 0 === $at && array() !== $stages ) {
			$stages[0]['status'] = 'active';
		}

		$stages[] = array(
			'label'  => __( 'Finish', 'wm-warp' ),
			'status' => $finished ? 'done' : ( 3 === $at ? 'active' : 'pending' ),
		);

		return $stages;
	}

	/**
	 * What is happening now.
	 *
	 * @param array<string, mixed> $state   State.
	 * @param string               $current Current table.
	 * @param int                  $count   Number of tables.
	 */
	private static function phase_text( array $state, string $current, int $count ): string {
		return match ( (string) $state['phase'] ) {
			'prepare' => __( 'Preparing…', 'wm-warp' ),
			/* translators: 1: table name, 2: number of the table, 3: number of tables. */
			'tables'  => sprintf( __( 'Transferring %1$s (%2$d of %3$d)', 'wm-warp' ), $current, min( $count, (int) $state['index'] + 1 ), $count ),
			'files'   => self::files_text( is_array( $state['files'] ?? null ) ? $state['files'] : array(), Runner::EXPORT === ( $state['direction'] ?? '' ) ),
			'swap'    => __( 'Replacing the files…', 'wm-warp' ),
			'finish'  => false === ( $state['database'] ?? true ) ? __( 'Finishing…', 'wm-warp' ) : __( 'Checking the data and replacing the tables…', 'wm-warp' ),
			default   => '',
		};
	}

	/**
	 * What is happening with the files now.
	 *
	 * @param array<string, mixed> $files  File state.
	 * @param bool                 $export Whether this is an export (nothing to compare).
	 */
	private static function files_text( array $files, bool $export = false ): string {
		return match ( (string) ( $files['step'] ?? '' ) ) {
			'scan'     => $export
				/* translators: %s: number of files. */
				? sprintf( __( 'Listing files (%s found)…', 'wm-warp' ), self::number( (int) $files['scanned'] ) )
				/* translators: %s: number of files. */
				: sprintf( __( 'Comparing files on both sites (%s found)…', 'wm-warp' ), self::number( (int) $files['scanned'] ) ),
			/* translators: 1: number of checked files, 2: number of files to check. */
			'compare', 'hash' => sprintf( __( 'Comparing contents of files (%1$s of %2$s)…', 'wm-warp' ), self::number( (int) $files['ci'] ), self::number( (int) $files['checks'] ) ),
			/* translators: 1: number of transferred files, 2: number of files to transfer. */
			'transfer' => sprintf( __( 'Transferring files (%1$s of %2$s)', 'wm-warp' ), self::number( (int) $files['moved'] ), self::number( (int) $files['count'] ) ),
			default    => __( 'Preparing plugins and themes…', 'wm-warp' ),
		};
	}

	/**
	 * Transferred data, time and speed.
	 *
	 * @param int $bytes   Bytes.
	 * @param int $seconds Seconds.
	 */
	private static function stats_text( int $bytes, int $seconds ): string {
		/* translators: 1: data size, 2: duration, 3: speed per second. */
		return sprintf( __( '%1$s in %2$s (%3$s/s)', 'wm-warp' ), self::size( $bytes ), self::duration( $seconds ), self::size( (int) ( $bytes / $seconds ) ) );
	}

	/**
	 * Warnings about values whose find & replace was skipped because the result would not fit the column.
	 *
	 * @param array<string, mixed> $state Runner state.
	 * @return list<string>
	 */
	private static function kept_warnings( array $state ): array {
		$warnings = array();

		foreach ( is_array( $state['kept'] ?? null ) ? $state['kept'] : array() as $column => $count ) {
			$warnings[] = sprintf(
				/* translators: 1: number of values, 2: table and column. */
				_n(
					'Find & replace skipped in %1$s value of %2$s: the result would not fit the column, so it keeps the original text.',
					'Find & replace skipped in %1$s values of %2$s: the result would not fit the column, so they keep the original text.',
					(int) $count,
					'wm-warp'
				),
				self::number( (int) $count ),
				(string) $column
			);
		}

		$missing = is_array( $state['summary'] ?? null ) ? (int) ( $state['summary']['missing_authors'] ?? 0 ) : 0;

		if ( $missing > 0 ) {
			$warnings[] = sprintf(
				/* translators: %s: number of posts. */
				_n(
					'%s post has an author who is not among the kept users of the target. WordPress shows it without an author; assign another one in the post if needed.',
					'%s posts have an author who is not among the kept users of the target. WordPress shows them without an author; assign another one in the posts if needed.',
					$missing,
					'wm-warp'
				),
				self::number( $missing )
			);
		}

		return $warnings;
	}

	/**
	 * Result of a finished migration.
	 *
	 * @param array<string, mixed> $state State.
	 */
	private static function summary_text( array $state ): string {
		$summary = is_array( $state['summary'] ?? null ) ? $state['summary'] : null;
		$files   = is_array( $state['files'] ?? null ) && is_array( $state['files']['result'] ?? null ) ? $state['files']['result'] : null;

		if ( null === $summary && null === $files ) {
			return '';
		}

		$seconds = max( 1, (int) $state['finished'] - (int) $state['started'] );
		$export  = Runner::EXPORT === ( $state['direction'] ?? '' );
		$text    = $export
			/* translators: 1: size of the package, 2: duration. */
			? sprintf( __( 'Package of %1$s created in %2$s.', 'wm-warp' ), self::size( (int) ( $state['package_size'] ?? 0 ) ), self::duration( $seconds ) )
			/* translators: 1: data size, 2: duration. */
			: sprintf( __( 'Transferred %1$s in %2$s.', 'wm-warp' ), self::size( (int) $state['bytes'] ), self::duration( $seconds ) );

		if ( null !== $summary ) {
			$tables = (int) ( $summary['tables'] ?? 0 );
			$rows   = (int) ( $summary['rows'] ?? 0 );
			$parts  = array(
				/* translators: %s: number of tables. */
				sprintf( _n( '%s table', '%s tables', $tables, 'wm-warp' ), self::number( $tables ) ),
				/* translators: %s: number of rows. */
				sprintf( _n( '%s row', '%s rows', $rows, 'wm-warp' ), self::number( $rows ) ),
			);
			/* translators: %s: list of counts, e.g. "116 tables, 333,753 rows". */
			$text .= ' ' . sprintf( __( 'Database: %s.', 'wm-warp' ), implode( ', ', $parts ) );
		}

		if ( null !== $files && $export ) {
			/* translators: %s: number of files. */
			$text .= ' ' . sprintf( _n( 'Files: %s file.', 'Files: %s files.', (int) $files['files'], 'wm-warp' ), self::number( (int) $files['files'] ) );
		} elseif ( null !== $files ) {
			$changed = (int) $files['files'];
			$deleted = (int) $files['deleted'];
			$items   = (int) $files['items'];
			$parts   = array(
				/* translators: %s: number of files. */
				sprintf( _n( '%s file changed', '%s files changed', $changed, 'wm-warp' ), self::number( $changed ) ),
				/* translators: %s: number of files. */
				sprintf( _n( '%s file deleted', '%s files deleted', $deleted, 'wm-warp' ), self::number( $deleted ) ),
			);
			if ( $items > 0 ) {
				/* translators: %s: number of plugins and themes. */
				$parts[] = sprintf( _n( '%s plugin or theme replaced', '%s plugins and themes replaced', $items, 'wm-warp' ), self::number( $items ) );
			}
			/* translators: %s: list of counts, e.g. "12 files changed, 0 files deleted". */
			$text .= ' ' . sprintf( __( 'Files: %s.', 'wm-warp' ), implode( ', ', $parts ) );
		}

		if ( null === $summary ) {
			return $text;
		}

		$collations = is_array( $summary['collations'] ?? null ) ? $summary['collations'] : array();
		foreach ( $collations as $from => $to ) {
			/* translators: 1: collation of the source, 2: collation used instead. */
			$text .= ' ' . sprintf( __( 'The target does not know the collation %1$s, %2$s is used instead.', 'wm-warp' ), (string) $from, is_string( $to ) ? $to : '' );
		}

		return $text;
	}

	/**
	 * Number formatted for the locale as plain text (the browser shows it with textContent).
	 *
	 * @param int $number Number.
	 */
	private static function number( int $number ): string {
		return html_entity_decode( number_format_i18n( $number ), ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * Data size as plain text.
	 *
	 * @param int $bytes Bytes.
	 */
	private static function size( int $bytes ): string {
		return html_entity_decode( (string) size_format( $bytes, 1 ), ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * Human readable duration.
	 *
	 * @param int $seconds Seconds.
	 */
	public static function duration( int $seconds ): string {
		if ( $seconds < 60 ) {
			/* translators: %d: seconds. */
			return sprintf( __( '%d s', 'wm-warp' ), $seconds );
		}

		/* translators: 1: minutes, 2: seconds. */
		return sprintf( __( '%1$d min %2$d s', 'wm-warp' ), intdiv( $seconds, 60 ), $seconds % 60 );
	}
}
