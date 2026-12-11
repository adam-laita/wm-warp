<?php
/**
 * Running a migration.
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Migration;

use WM\Warp\Api\Client;
use WM\Warp\Api\ClientError;
use WM\Warp\Api\Endpoint;
use WM\Warp\Api\Environment;
use WM\Warp\Api\FileRoutes;
use WM\Warp\Database\ContentChanges;
use WM\Warp\Database\DatabaseError;
use WM\Warp\Database\Db;
use WM\Warp\Database\DbOptions;
use WM\Warp\Database\Exporter;
use WM\Warp\Database\Importer;
use WM\Warp\Database\ReplaceRule;
use WM\Warp\Database\Replacer;
use WM\Warp\Database\RowCodec;
use WM\Warp\Database\RowTransformer;
use WM\Warp\Database\Schema;
use WM\Warp\Database\TableInfo;
use WM\Warp\Files\Groups;
use WM\Warp\Files\Items;
use WM\Warp\Files\Stager;
use WM\Warp\Package\PackageReader;
use WM\Warp\Package\Packages;
use WM\Warp\Package\PackageWriter;
use WM\Warp\Sites\Connection;
use WM\Warp\Sites\ConnectionStore;
use WM\Warp\Sites\Connector;
use WM\Warp\Sites\SiteIdentity;
use WM\Warp\Support\Bytes;
use WM\Warp\Support\Log;
use WM\Warp\Support\LogEntry;
use WM\Warp\Support\Storage;
use WM\Warp\Support\Timing;

/**
 * Drives a pull or push of the database and files on the site where it was started, and an export
 * or import of a package: the package then takes the place of the other site (PackageWriter as the
 * target of an export, PackageReader as the source of an import), so all four share one code path.
 *
 * The browser calls step() repeatedly; every step works for a few seconds and saves the state to a file
 * (it survives replacing the database). Rows are read in chunks whose size adapts to how long a chunk
 * takes. Find & replace runs here, on the site that started the migration (1.7). Files (FileRun) are
 * prepared next to the live ones; files and tables are swapped in only in the last step.
 *
 * Phases: prepare → tables → files → swap → finish.
 */
final class Runner {

	public const PULL   = 'pull';
	public const PUSH   = 'push';
	public const EXPORT = 'export';
	public const IMPORT = 'import';

	public const RUNNING     = 'running';
	public const DONE        = 'done';
	public const FAILED      = 'failed';
	public const CANCELLED   = 'cancelled';
	public const CONFIRMED   = 'confirmed';
	public const ROLLED_BACK = 'rolled_back';

	private const STATE_DIR  = 'runs';
	private const STATE_NAME = 'run';

	private const STEP_SECONDS = 5.0;
	private const MIN_BUDGET   = 256 * 1024;
	private const START_BUDGET = 1024 * 1024;
	private const MAX_BUDGET   = 32 * 1024 * 1024;

	/**
	 * Lock of steps held by this request.
	 *
	 * @var resource|null
	 */
	private static $step_lock = null;

	/**
	 * File batches sent at once between two sites (one connection between servers is often slow).
	 */
	private const PARALLEL = 4;

	/**
	 * Memory taken by a batch of files sent in a request (file data, encrypted body, copy in cURL).
	 */
	private const FILE_MEMORY_FACTOR = 8;

	/**
	 * Memory taken by a batch of files received in a response: WordPress keeps the response several
	 * times (raw, headers and body, decoded), then it is decrypted and split (pull on 256 MB ran out
	 * of memory with the factor for requests, 2026-11-30).
	 */
	private const FILE_RESPONSE_MEMORY_FACTOR = 16;
	private const MAX_RETRIES                 = 3;
	private const KEY_SECONDS                 = 24 * 3600;

	/**
	 * Free memory divided by this is the largest chunk: a step needs up to about 15 times the chunk
	 * (decoded rows of a table with many small rows, their replaced copy, INSERT statements),
	 * and reading a package can add one stored chunk on top.
	 */
	private const MEMORY_FACTOR = 24;

	/**
	 * Memory of WordPress and plugins, assumed for the other site.
	 */
	private const MEMORY_RESERVE = 48 * 1024 * 1024;

	/**
	 * Find & replace of the current step, built once.
	 *
	 * @var Replacer|null
	 */
	private ?Replacer $step_replacer = null;

	/**
	 * Constructor.
	 *
	 * @param SiteIdentity    $identity Identity of this site.
	 * @param ConnectionStore $outgoing Sites this site connected to.
	 */
	public function __construct( private SiteIdentity $identity, private ConnectionStore $outgoing ) {}

	/**
	 * State of the last migration started on this site.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function current(): ?array {
		$state = Storage::read_json( self::STATE_DIR, self::STATE_NAME );

		return null !== $state && isset( $state['id'], $state['status'] ) ? $state : null;
	}

	/**
	 * Gives the current migration a key of the page that started it. A pull can replace the users
	 * table and log the user out; the key still lets that page confirm or undo the migration.
	 *
	 * @param string $login Login of the user who started the migration; logged in again after Undo.
	 * @param string $token Random mark of the page that started the migration: when the answer to Start
	 *                      is lost on the way, the page finds out from the status that its migration runs.
	 * @param string $saved Saved settings the migration was started from (history); null = keep.
	 * @return string Key for the browser; only its hash is stored.
	 * @throws \RuntimeException When there is no migration.
	 */
	public function issue_key( string $login, string $token = '', ?string $saved = null ): string {
		$state = self::require_current();
		$key   = bin2hex( random_bytes( 32 ) );

		if ( null !== $saved ) {
			$state['saved'] = $saved;
		}

		$state['key_hash'] = hash( 'sha256', $key );
		$state['user']     = $login;
		$state['token']    = $token;
		$this->save( $state );

		return $key;
	}

	/**
	 * Whether the key belongs to the current migration that waits for Confirm or Undo.
	 *
	 * @param string $key Key from the browser.
	 */
	public static function key_matches( string $key ): bool {
		$state = self::current();

		return null !== $state
			&& '' !== $key
			&& self::DONE === $state['status']
			&& is_string( $state['key_hash'] ?? null )
			&& (int) $state['finished'] > time() - self::KEY_SECONDS
			&& hash_equals( $state['key_hash'], hash( 'sha256', $key ) );
	}

	/**
	 * Marks a finished migration older than the limit as confirmed. The target confirms its own
	 * set-aside tables after the same time (Maintenance), so no request is needed.
	 *
	 * @param int $limit Unix time; migrations finished before it expire.
	 */
	public static function expire( int $limit ): void {
		$state = self::current();

		if ( null !== $state && self::DONE === $state['status'] && (int) $state['finished'] < $limit ) {
			$state['status'] = self::CONFIRMED;
			Storage::write_json( self::STATE_DIR, self::STATE_NAME, $state );
			History::put( $state );
		}
	}

	/**
	 * Starts a migration.
	 *
	 * @param Connection     $connection Other site.
	 * @param string         $direction  self::PULL or self::PUSH.
	 * @param bool           $database   Whether to migrate the database.
	 * @param string         $mode       Table selection (Schema::MODE_*).
	 * @param string[]       $selected   Chosen tables (names on the source).
	 * @phpstan-param list<string> $selected
	 * @param bool           $protocol   Whether to apply the protocol rule.
	 * @param ReplaceRule[]  $custom     Custom find & replace rules.
	 * @phpstan-param list<ReplaceRule> $custom
	 * @param array          $files      File groups from the form: group, mode, selected, since, excludes, allow_php, max_size.
	 * @phpstan-param list<array{group: string, mode: string, selected: list<string>, since: int, excludes: list<string>, allow_php: bool, max_size?: int}> $files
	 * @param DbOptions|null $options   More options of the database (4.3); null = defaults.
	 * @param bool           $overwrite_orders Whether a push may replace orders created or changed on the target since the last migration.
	 * @return array<string, mixed> State.
	 * @throws \RuntimeException When another migration is running, nothing is chosen or a push would replace new orders on the target without the confirmation (ClientError).
	 */
	public function start( Connection $connection, string $direction, bool $database, string $mode, array $selected, bool $protocol, array $custom, array $files = array(), ?DbOptions $options = null, bool $overwrite_orders = false ): array {
		self::refuse_parallel();

		( new Connector( $this->identity, $this->outgoing ) )->handshake( $connection );
		$this->outgoing->save( $connection );

		if ( self::PUSH === $direction && $database && ! $overwrite_orders ) {
			$this->refuse_new_orders( $connection, $mode, $selected );
		}

		$local  = Environment::describe( $this->identity->site_id() );
		$remote = $connection->remote;
		$source = self::PULL === $direction ? $remote : $local;
		$target = self::PULL === $direction ? $local : $remote;

		$rules = array_merge(
			Rules::domain( self::text( $source, 'home' ), self::text( $target, 'home' ) ),
			Rules::path( self::text( $source, 'path' ), self::text( $target, 'path' ) ),
			$protocol ? Rules::protocol( self::text( $target, 'home' ) ) : array(),
			$custom
		);

		$items = self::PULL === $direction
			? fn(): array => ( new Client( $this->identity->site_id() ) )->send( Endpoint::of( $connection ), 'files/items', array(), $connection->secret, $connection->id, $connection->site_id )
			: static fn(): array => self::local_items();
		$jobs  = self::jobs( $items, $files );

		if ( ! $database && array() === $jobs ) {
			throw new \RuntimeException( __( 'Choose what to migrate: the database, media, themes or plugins.', 'wm-warp' ) );
		}

		return $this->begin(
			array(
				'id'            => bin2hex( random_bytes( 16 ) ),
				'direction'     => self::PULL === $direction ? self::PULL : self::PUSH,
				'database'      => $database,
				'files'         => array() === $jobs ? null : FileRun::initial( $jobs ),
				'target_os'     => self::text( $target, 'os' ),
				'connection'    => $connection->id,
				'site'          => $connection->name,
				'host'          => $connection->host(),
				'mode'          => $mode,
				'selected'      => $selected,
				'rules'         => array_map( static fn( ReplaceRule $rule ): array => $rule->to_array(), $rules ),
				'source_prefix' => self::text( $source, 'prefix' ),
				'target_prefix' => self::text( $target, 'prefix' ),
				'time_zone'     => true === ( $remote['utc_time'] ?? null ) ? Db::UTC : '',
				'options'       => ( $options ?? new DbOptions() )->to_array(),
				'max_budget'    => self::max_budget( $direction, $local, $remote ),
			)
		);
	}

	/**
	 * Stops a push of the database that would replace orders created or changed on the target since
	 * the last migration (WooCommerce): they cannot be merged, so the push needs an explicit confirmation.
	 * A target with an older Warp does not count them; the push then goes on as before.
	 *
	 * @param Connection $connection Target.
	 * @param string     $mode       Table selection (Schema::MODE_*).
	 * @param string[]   $selected   Chosen tables.
	 * @phpstan-param list<string> $selected
	 * @throws ClientError When the target has such orders.
	 */
	private function refuse_new_orders( Connection $connection, string $mode, array $selected ): void {
		global $wpdb;

		$prefix = $wpdb->base_prefix;
		$orders = array( $prefix . 'posts', $prefix . 'wc_orders', $prefix . 'woocommerce_order_items' );
		if ( array() === array_intersect( Schema::choose( $mode, $selected, $prefix ), $orders ) ) {
			return;
		}

		$since    = ContentChanges::last_sync_with( $connection->id );
		$response = ( new Client( $this->identity->site_id() ) )->send(
			Endpoint::of( $connection ),
			'db/tables',
			array(
				'describe'     => false,
				'orders_since' => $since,
			),
			$connection->secret,
			$connection->id,
			$connection->site_id
		);
		$count    = is_int( $response['orders'] ?? null ) ? $response['orders'] : 0;

		if ( $count <= 0 ) {
			return;
		}

		throw new ClientError(
			'orders',
			self::orders_message( $connection->host(), $count, $since ),
			'',
			array(
				'orders' => $count,
				'since'  => $since,
			)
		);
	}

	/**
	 * Why a push stops before new orders on the target, and how to go on.
	 *
	 * @param string $host  Domain of the target.
	 * @param int    $count Orders created or changed there.
	 * @param int    $since Time of the last migration, 0 = none.
	 */
	public static function orders_message( string $host, int $count, int $since ): string {
		$how = defined( 'WP_CLI' ) && WP_CLI
			? __( 'Add --overwrite-orders to the command.', 'wm-warp' )
			: __( 'Confirm it under Database in the form.', 'wm-warp' );

		/* translators: 1: what was found on the target, 2: what a push does, 3: how to confirm. */
		return sprintf( __( '%1$s %2$s Leave out the tables with orders (posts and the tables of WooCommerce), or confirm that the orders may be replaced. %3$s', 'wm-warp' ), self::orders_found( $host, $count, $since ), self::orders_replaced(), $how );
	}

	/**
	 * Orders found on the target of a push.
	 *
	 * @param string $host  Domain of the target.
	 * @param int    $count Orders created or changed there.
	 * @param int    $since Time of the last migration, 0 = none.
	 */
	public static function orders_found( string $host, int $count, int $since ): string {
		return 0 === $since
			/* translators: 1: domain, 2: number of orders. */
			? sprintf( _n( '%1$s has %2$s WooCommerce order and Warp has no record of an earlier migration with it.', '%1$s has %2$s WooCommerce orders and Warp has no record of an earlier migration with it.', $count, 'wm-warp' ), $host, number_format_i18n( $count ) )
			/* translators: 1: domain, 2: number of orders, 3: date and time of the last migration. */
			: sprintf( _n( 'On %1$s, %2$s WooCommerce order was created or changed since the last migration (%3$s).', 'On %1$s, %2$s WooCommerce orders were created or changed since the last migration (%3$s).', $count, 'wm-warp' ), $host, number_format_i18n( $count ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $since ) );
	}

	/**
	 * What a push of the database does to the orders of the target.
	 */
	public static function orders_replaced(): string {
		return __( 'A push of the database replaces the orders of the target with the orders of this site; Warp cannot merge them.', 'wm-warp' );
	}

	/**
	 * Starts an export of this site into a package.
	 *
	 * @param bool           $database Whether to export the database.
	 * @param string         $mode     Table selection (Schema::MODE_*).
	 * @param string[]       $selected Chosen tables.
	 * @phpstan-param list<string> $selected
	 * @param ReplaceRule[]  $custom   Custom find & replace rules (the address and path are replaced at import).
	 * @phpstan-param list<ReplaceRule> $custom
	 * @param array          $files    File groups from the form.
	 * @phpstan-param list<array{group: string, mode: string, selected: list<string>, since: int, excludes: list<string>, allow_php: bool, max_size?: int}> $files
	 * @param DbOptions|null $options More options of the database; an export uses only the row filters.
	 * @return array<string, mixed> State.
	 * @throws \RuntimeException When another migration is running or nothing is chosen.
	 */
	public function start_export( bool $database, string $mode, array $selected, array $custom, array $files, ?DbOptions $options = null ): array {
		$options = new DbOptions( ( $options ?? new DbOptions() )->filters );
		self::refuse_parallel();

		$local = Environment::describe( $this->identity->site_id() );
		$jobs  = self::jobs( static fn(): array => self::local_items(), $files );

		if ( ! $database && array() === $jobs ) {
			throw new \RuntimeException( __( 'Choose what to export: the database, media, themes or plugins.', 'wm-warp' ) );
		}

		$id      = bin2hex( random_bytes( 16 ) );
		$rules   = array_map( static fn( ReplaceRule $rule ): array => $rule->to_array(), $custom );
		$package = PackageWriter::start(
			$id,
			array( 'time_zone' => Db::UTC ) + $local,
			array(
				'database' => $database,
				'mode'     => $mode,
				'selected' => $selected,
				'rules'    => $rules,
				'files'    => $files,
				'options'  => $options->to_array(),
			)
		);

		return $this->begin(
			array(
				'id'            => $id,
				'direction'     => self::EXPORT,
				'database'      => $database,
				'files'         => array() === $jobs ? null : FileRun::initial( $jobs ),
				'target_os'     => 'Linux',
				'connection'    => '',
				'site'          => self::text( $local, 'name' ),
				'host'          => self::host( self::text( $local, 'home' ) ),
				'package'       => $package,
				'mode'          => $mode,
				'selected'      => $selected,
				'rules'         => $rules,
				'source_prefix' => self::text( $local, 'prefix' ),
				'target_prefix' => self::text( $local, 'prefix' ),
				'time_zone'     => Db::UTC,
				'options'       => $options->to_array(),
				'max_budget'    => self::max_budget( self::EXPORT, $local ),
			)
		);
	}

	/**
	 * Starts an import of an uploaded package into this site.
	 *
	 * @param string         $package  Package ID.
	 * @param bool           $database Whether to import the database.
	 * @param string         $mode     Table selection (Schema::MODE_*).
	 * @param string[]       $selected Chosen tables (names in the package).
	 * @phpstan-param list<string> $selected
	 * @param bool           $protocol Whether to apply the protocol rule.
	 * @param ReplaceRule[]  $custom   Custom find & replace rules.
	 * @phpstan-param list<ReplaceRule> $custom
	 * @param array          $files    File groups from the form.
	 * @phpstan-param list<array{group: string, mode: string, selected: list<string>, since: int, excludes: list<string>, allow_php: bool, max_size?: int}> $files
	 * @param DbOptions|null $options More options of the database; null = defaults.
	 * @return array<string, mixed> State.
	 * @throws \RuntimeException When another migration is running, nothing is chosen or the package is not usable.
	 */
	public function start_import( string $package, bool $database, string $mode, array $selected, bool $protocol, array $custom, array $files, ?DbOptions $options = null ): array {
		self::refuse_parallel();

		$id       = bin2hex( random_bytes( 16 ) );
		$manifest = PackageReader::open( $id, $package );
		$source   = is_array( $manifest['source'] ?? null ) ? $manifest['source'] : array();
		$local    = Environment::describe( $this->identity->site_id() );
		$jobs     = self::jobs( static fn(): array => PackageReader::items( $manifest ), $files );
		$database = $database && array() !== PackageReader::tables( $manifest );

		if ( ! $database && array() === $jobs ) {
			throw new \RuntimeException( __( 'Choose what to import: the database, media, themes or plugins.', 'wm-warp' ) );
		}

		$rules = array_merge(
			Rules::domain( self::text( $source, 'home' ), self::text( $local, 'home' ) ),
			Rules::path( self::text( $source, 'path' ), self::text( $local, 'path' ) ),
			$protocol ? Rules::protocol( self::text( $local, 'home' ) ) : array(),
			$custom
		);

		return $this->begin(
			array(
				'id'            => $id,
				'direction'     => self::IMPORT,
				'database'      => $database,
				'files'         => array() === $jobs ? null : FileRun::initial( $jobs ),
				'target_os'     => PHP_OS_FAMILY,
				'connection'    => '',
				'site'          => self::text( $source, 'name' ),
				'host'          => self::host( self::text( $source, 'home' ) ),
				'package'       => $package,
				'mode'          => $mode,
				'selected'      => $selected,
				'rules'         => array_map( static fn( ReplaceRule $rule ): array => $rule->to_array(), $rules ),
				'source_prefix' => self::text( $source, 'prefix' ),
				'time_zone'     => self::text( $source, 'time_zone' ),
				'target_prefix' => self::text( $local, 'prefix' ),
				'options'       => ( $options ?? new DbOptions() )->to_array(),
				'max_budget'    => self::max_budget( self::IMPORT, $local ),
			)
		);
	}

	/**
	 * Whether this site receives the data of the run (pull, import).
	 *
	 * @param array<string, mixed> $state State.
	 */
	public static function here( array $state ): bool {
		return in_array( $state['direction'] ?? '', array( self::PULL, self::IMPORT ), true );
	}

	/**
	 * Refuses to start while another migration runs.
	 *
	 * @throws \RuntimeException When a migration is running.
	 */
	private static function refuse_parallel(): void {
		$previous = self::current();

		if ( null !== $previous && self::RUNNING === $previous['status'] && time() - (int) $previous['updated'] < 120 ) {
			throw new \RuntimeException( __( 'Another migration is running on this site. Wait until it ends or cancel it.', 'wm-warp' ) );
		}
	}

	/**
	 * Saves the state of a new run.
	 *
	 * @param array<string, mixed> $values Values of the run.
	 * @return array<string, mixed> State.
	 */
	private function begin( array $values ): array {
		$previous = self::current();
		$state    = $values + array(
			'package'  => '',
			'status'   => self::RUNNING,
			'phase'    => 'prepare',
			'tables'   => array(),
			'index'    => 0,
			'budget'   => self::START_BUDGET,
			'parallel' => in_array( $values['direction'] ?? '', array( self::PUSH, self::PULL ), true ) ? self::PARALLEL : 1,
			'retries'  => 0,
			'bytes'    => 0,
			'rows'     => 0,
			'requests' => 0,
			'started'  => time(),
			'updated'  => time(),
			'finished' => 0,
			'error'    => null,
			'summary'  => null,
			'user'     => wp_get_current_user()->user_login,
			'saved'    => '',
		);

		if ( null !== $previous && self::DONE === $previous['status'] ) {
			// A new migration confirms the previous one (its set-aside tables are deleted), but only once
			// it can start: a refused start keeps Undo of the previous one.
			$this->confirm();
		}

		$this->save( $state );

		return $state;
	}

	/**
	 * Plugins and themes of this site.
	 *
	 * @return array<string, mixed>
	 */
	private static function local_items(): array {
		return array(
			Groups::PLUGINS => Items::plugins(),
			Groups::THEMES  => Items::themes(),
		);
	}

	/**
	 * Host of an address.
	 *
	 * @param string $url Address.
	 */
	private static function host( string $url ): string {
		$host = wp_parse_url( $url, PHP_URL_HOST );

		return is_string( $host ) ? $host : $url;
	}

	/**
	 * Works on the current migration for a few seconds.
	 *
	 * @return array<string, mixed> State.
	 * @throws \RuntimeException When there is no migration.
	 */
	public function step(): array {
		$state = self::require_current();

		if ( self::RUNNING !== $state['status'] ) {
			return $state;
		}

		// The page repeats a step after a lost connection; the previous one may still be working.
		if ( ! self::lock_step() ) {
			return array( 'busy' => true ) + $state;
		}

		$deadline = microtime( true ) + self::STEP_SECONDS;

		try {
			if ( 'prepare' === $state['phase'] ) {
				$state = $this->prepare( $state );
			} elseif ( 'tables' === $state['phase'] ) {
				do {
					$state = $this->transfer( $state );
					$this->save( $state );
				} while ( 'tables' === $state['phase'] && microtime( true ) < $deadline );
			} elseif ( 'files' === $state['phase'] ) {
				// Each saved state is confirmed by the target; after an error the migration goes on from the last one.
				$state = $this->file_run( $state )->work(
					$state,
					$deadline,
					function ( array $current ) use ( &$state ): void {
						$state = $current;
						$this->save( $current );
					}
				);
				if ( 'swap' === $state['files']['step'] ) {
					$state['phase'] = 'swap';
				}
			} elseif ( 'swap' === $state['phase'] ) {
				do {
					$state['files'] = $this->file_run( $state )->swap( $state['files'] );
					$this->save( $state );
				} while ( 'swapped' !== $state['files']['step'] && microtime( true ) < $deadline );

				if ( 'swapped' === $state['files']['step'] ) {
					$state['phase'] = 'finish';
				}
			} elseif ( 'finish' === $state['phase'] ) {
				$state = $this->finish( $state );
			}
		} catch ( ClientError $error ) {
			$state = $this->retry_or_fail( $state, $error );
		} catch ( \Throwable $error ) {
			$state = $this->fail( $state, $error );
		}

		$state['timing'] = Timing::merge( $state['timing'] ?? array(), Timing::drain() );
		$this->save( $state );

		return $state;
	}

	/**
	 * Takes the lock of steps for the rest of this request. PHP releases it when the request ends,
	 * also after a fatal error, so a crashed step never blocks the next one.
	 *
	 * @return bool Whether this request may work; false while another step is running.
	 */
	private static function lock_step(): bool {
		if ( null !== self::$step_lock ) {
			return true;
		}

		$dir = Storage::dir( self::STATE_DIR );

		if ( null === $dir ) {
			return true;
		}

		$handle = fopen( $dir . 'step.lock', 'c' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Lock file of the plugin.

		if ( false === $handle ) {
			return true;
		}

		if ( ! flock( $handle, LOCK_EX | LOCK_NB ) ) {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Lock file of the plugin.
			return false;
		}

		self::$step_lock = $handle;

		return true;
	}

	/**
	 * Cancels the running migration; the target keeps its data.
	 *
	 * @return array<string, mixed> State.
	 * @throws \RuntimeException When there is no migration.
	 */
	public function cancel(): array {
		$state = self::require_current();

		if ( self::RUNNING === $state['status'] ) {
			$this->abort_target( $state );
			FileRun::cleanup();
			$state['status']   = self::CANCELLED;
			$state['finished'] = time();
			$this->save( $state );
			self::log_result( $state );
		}

		return $state;
	}

	/**
	 * Confirms the finished migration: the set-aside tables and files on the target are deleted.
	 *
	 * @return array<string, mixed> State.
	 * @throws \RuntimeException When there is no migration.
	 * @throws ClientError When the other site cannot be reached.
	 */
	public function confirm(): array {
		$state = self::require_current();

		if ( self::DONE === $state['status'] ) {
			$state = $this->settle_target( $state, 'confirm' );
			$this->save( $state );
			History::put( $state );
		}

		return $state;
	}

	/**
	 * Undoes the finished migration: the target gets its previous tables and files back.
	 *
	 * @return array<string, mixed> State.
	 * @throws \RuntimeException When there is no migration.
	 * @throws ClientError When the other site cannot be reached.
	 */
	public function rollback(): array {
		$state = self::require_current();

		if ( self::DONE === $state['status'] ) {
			$state = $this->settle_target( $state, 'rollback' );
			$this->save( $state );
			History::put( $state );
		}

		return $state;
	}

	/**
	 * Confirms or undoes the migration on the target. After a push the target may have done it
	 * already (its own notice, 7 days, a newer migration); the state then follows the target.
	 *
	 * @param array<string, mixed> $state   State.
	 * @param string               $command "confirm" or "rollback".
	 * @return array<string, mixed> State with the final status; "earlier" when the target ended it before.
	 * @throws ClientError When the other site cannot be reached.
	 */
	private function settle_target( array $state, string $command ): array {
		$outcome = 'rollback' === $command ? Target::ROLLED_BACK : Target::CONFIRMED;
		$earlier = false;

		if ( self::here( $state ) ) {
			'rollback' === $command ? Target::rollback() : Target::confirm();

			// The package of a confirmed import is no longer needed (6.3); after Undo it stays for another try.
			if ( self::IMPORT === $state['direction'] && 'confirm' === $command ) {
				Packages::delete( (string) $state['package'] );
			}
		} elseif ( self::EXPORT === $state['direction'] ) {
			$outcome = Target::CONFIRMED;
		} else {
			$data = $this->peer( $state, 'run/' . $command, array( 'run_id' => $state['id'] ) )['data'];

			// An older Warp answers only "done".
			if ( in_array( $data['outcome'] ?? null, array( Target::CONFIRMED, Target::ROLLED_BACK ), true ) ) {
				$outcome = $data['outcome'];
				$earlier = true === ( $data['earlier'] ?? false );
			}
		}

		$state['status']  = Target::ROLLED_BACK === $outcome ? self::ROLLED_BACK : self::CONFIRMED;
		$state['earlier'] = $earlier;

		return $state;
	}

	/**
	 * Prepares the target: staging folders for files, temporary tables for the database.
	 *
	 * @param array<string, mixed> $state State.
	 * @return array<string, mixed>
	 */
	private function prepare( array $state ): array {
		if ( self::here( $state ) ) {
			Target::settle( (string) $state['id'] );
		}

		if ( is_array( $state['files'] ) ) {
			$begun                  = $this->sides( $state )[1](
				'files/begin',
				array(
					'run_id' => $state['id'],
					'groups' => FileRun::groups( $state['files'] ),
				),
				'',
				true
			);
			$state['files']['free'] = is_array( $begun['data']['free'] ?? null ) ? $begun['data']['free'] : array();
		}

		if ( true !== $state['database'] ) {
			$state['phase'] = is_array( $state['files'] ) ? 'files' : 'finish';

			return $state;
		}

		return $this->prepare_tables( $state );
	}

	/**
	 * Lists the tables on the source and creates temporary tables on the target.
	 *
	 * @param array<string, mixed> $state State.
	 * @return array<string, mixed>
	 * @throws ClientError When the other site runs a Warp that does not know the chosen options.
	 * @throws \RuntimeException When no table is chosen.
	 */
	private function prepare_tables( array $state ): array {
		$selected = array_values( array_filter( (array) $state['selected'], 'is_string' ) );
		$options  = self::options( $state );

		if ( self::here( $state ) ) {
			$response = $this->peer(
				$state,
				'db/tables',
				array(
					'mode'     => $state['mode'],
					'selected' => $selected,
				)
			);
			$tables   = array_map( array( TableInfo::class, 'from_array' ), array_values( (array) ( $response['data']['tables'] ?? array() ) ) );
		} else {
			$tables = array_map( array( Schema::class, 'describe' ), Schema::choose( (string) $state['mode'], $selected, (string) $state['source_prefix'] ) );
		}

		$kept   = $options->tables( array_map( static fn( TableInfo $table ): string => $table->name, $tables ), (string) $state['source_prefix'] );
		$tables = array_values( array_filter( $tables, static fn( TableInfo $table ): bool => in_array( $table->name, $kept, true ) ) );

		// Tables of the catalog the target keeps (4.13, 4.14): the target creates only the missing ones, empty.
		$keep     = $options->catalog_tables( array_map( static fn( TableInfo $table ): string => $table->name, $tables ), (string) $state['source_prefix'] );
		$transfer = array_values( array_filter( $tables, static fn( TableInfo $table ): bool => ! in_array( $table->name, $keep, true ) ) );

		if ( array() === $transfer ) {
			throw new \RuntimeException( __( 'No table is chosen for the migration.', 'wm-warp' ) );
		}

		// Rows of a package are filtered on this site before the swap; other sources never send them.
		$target = $options->with_keep( $keep );
		$target = self::IMPORT === $state['direction'] ? $target : $target->without_filters();

		if ( self::here( $state ) ) {
			Importer::begin( (string) $state['id'], (string) $state['site'], (string) $state['source_prefix'], $tables, (string) ( $state['time_zone'] ?? '' ), $target );
		} else {
			$begun = $this->peer(
				$state,
				'db/begin',
				array(
					'run_id'        => $state['id'],
					'source_prefix' => $state['source_prefix'],
					'time_zone'     => (string) ( $state['time_zone'] ?? '' ),
					'tables'        => array_map( static fn( TableInfo $table ): array => $table->to_array(), $tables ),
					'options'       => $target->to_array(),
				)
			);

			$understood = is_array( $begun['data']['options'] ?? null ) ? $begun['data']['options'] : null;
			if ( ( $options->keep_plugins && null === $understood ) || ( $target->needs_target_support() && ! isset( $understood['keep_env'] ) ) ) {
				throw new ClientError( 'outdated', self::outdated( $state ) );
			}
		}

		$state['tables']      = array_map(
			static fn( TableInfo $table ): array => array(
				'info'   => $table->to_array(),
				'cursor' => array(),
				'rows'   => 0,
				'bytes'  => 0,
				'done'   => false,
			),
			$transfer
		);
		$state['kept_tables'] = $keep;
		$state['phase']       = 'tables';

		return $state;
	}

	/**
	 * Transfers one chunk of the current table, together with the following small tables.
	 *
	 * @param array<string, mixed> $state State.
	 * @return array<string, mixed>
	 * @throws ClientError When the other site sends rows that do not match the request.
	 */
	private function transfer( array $state ): array {
		$index = (int) $state['index'];

		if ( ! isset( $state['tables'][ $index ] ) ) {
			$state['phase'] = is_array( $state['files'] ) ? 'files' : 'finish';

			return $state;
		}

		// The current table and the ones after it: small tables share one request (Exporter::batch).
		$tables = array();
		foreach ( array_slice( $state['tables'], $index, Exporter::MAX_PARTS ) as $entry ) {
			$tables[] = TableInfo::from_array( $entry['info'] );
		}

		$budget  = min( (int) $state['budget'], self::memory_budget() );
		$started = microtime( true );
		$chunks  = array();

		if ( self::here( $state ) ) {
			$response = $this->peer(
				$state,
				'db/export',
				array(
					'parts'     => array_map(
						static fn( TableInfo $table, int $offset ): array => array(
							'table'  => $table->name,
							'cursor' => (object) $state['tables'][ $index + $offset ]['cursor'],
						),
						$tables,
						array_keys( $tables )
					),
					'budget'    => $budget,
					'time_zone' => (string) ( $state['time_zone'] ?? '' ),
					'filters'   => self::IMPORT === $state['direction'] ? array() : self::options( $state )->filters,
				)
			);
			$offset   = 0;

			// The source must apply every filter asked for; an older Warp leaves out unknown ones silently.
			$asked = self::IMPORT === $state['direction'] ? array() : self::options( $state )->filters;
			$done  = is_array( $response['data']['filters'] ?? null ) ? $response['data']['filters'] : null;
			if ( self::PULL === $state['direction'] && array() !== $asked && ( null === $done || array() !== array_diff( $asked, $done ) ) ) {
				throw new ClientError( 'outdated', self::outdated( $state ) );
			}

			foreach ( array_values( (array) ( $response['data']['parts'] ?? array() ) ) as $position => $part ) {
				$part    = is_array( $part ) ? $part : array();
				$table   = $tables[ $position ] ?? null;
				$columns = array_values( array_filter( (array) ( $part['columns'] ?? array() ), 'is_string' ) );
				$length  = (int) ( $part['length'] ?? -1 );

				if ( null === $table || ( $part['table'] ?? '' ) !== $table->name || $length < 0 || $offset + $length > strlen( $response['payload'] ) ) {
					throw new ClientError( 'bad_response', __( 'The other site sent an unexpected response. A firewall, proxy or security plugin may be changing the communication.', 'wm-warp' ) );
				}

				$bytes   = substr( $response['payload'], $offset, $length );
				$offset += $length;
				$rows    = $this->transform( $state, $table, '' === $bytes ? array() : RowCodec::decode( $bytes, count( $columns ) ) );

				Importer::insert( (string) $state['id'], $table->name, $columns, $rows );

				$chunks[] = array(
					'rows'   => count( $rows ),
					'cursor' => is_array( $part['cursor'] ?? null ) ? $part['cursor'] : array(),
					'done'   => true === ( $part['done'] ?? false ),
					'bytes'  => (int) ( $part['bytes'] ?? 0 ),
				);
			}
		} else {
			$parts   = array();
			$payload = '';
			$batch   = Exporter::batch(
				array_map(
					static fn( TableInfo $table, int $offset ): array => array( $table, (array) $state['tables'][ $index + $offset ]['cursor'] ),
					$tables,
					array_keys( $tables )
				),
				$budget,
				3.0,
				(string) ( $state['time_zone'] ?? '' ),
				self::options( $state )->filters
			);

			foreach ( $batch as $position => $chunk ) {
				$encoded  = RowCodec::encode( $this->transform( $state, $chunk['table'], $chunk['rows'] ) );
				$payload .= $encoded;
				$parts[]  = array(
					'table'   => $chunk['table']->name,
					'columns' => $chunk['table']->data_column_names(),
					'seq'     => (int) ( $state['tables'][ $index + $position ]['chunks'] ?? 0 ) + 1,
					'length'  => strlen( $encoded ),
					'rows'    => count( $chunk['rows'] ),
				);
				$chunks[] = array(
					'rows'   => count( $chunk['rows'] ),
					'cursor' => $chunk['cursor'],
					'done'   => $chunk['done'],
					'bytes'  => $chunk['bytes'],
				);
			}

			$this->peer(
				$state,
				'db/import',
				array(
					'run_id' => $state['id'],
					'parts'  => $parts,
				),
				$payload
			);
		}

		if ( array() === $chunks ) {
			throw new ClientError( 'bad_response', __( 'The other site sent an unexpected response. A firewall, proxy or security plugin may be changing the communication.', 'wm-warp' ) );
		}

		$total = 0;

		foreach ( $chunks as $chunk ) {
			$entry                     = $state['tables'][ $index ];
			$entry['chunks']           = (int) ( $entry['chunks'] ?? 0 ) + 1;
			$entry['cursor']           = $chunk['cursor'];
			$entry['rows']            += $chunk['rows'];
			$entry['bytes']           += $chunk['bytes'];
			$entry['done']             = $chunk['done'];
			$state['tables'][ $index ] = $entry;
			$state['rows']            += $chunk['rows'];
			$state['bytes']           += $chunk['bytes'];
			$total                    += $chunk['bytes'];

			if ( ! $chunk['done'] ) {
				break;
			}

			++$index;
		}

		$state['index']   = $index;
		$state['retries'] = 0;
		// Only a batch that filled the budget says how fast a full chunk is.
		$state['budget'] = $total >= intdiv( $budget, 2 ) || ! $chunks[ count( $chunks ) - 1 ]['done']
			? self::adapt( $budget, microtime( true ) - $started, (int) $state['max_budget'] )
			: $budget;

		if ( ! isset( $state['tables'][ (int) $state['index'] ] ) ) {
			$state['phase'] = is_array( $state['files'] ) ? 'files' : 'finish';
		}

		return $state;
	}

	/**
	 * Checks row counts on the target and swaps the tables (the files are already swapped).
	 *
	 * @param array<string, mixed> $state State.
	 * @return array<string, mixed>
	 */
	private function finish( array $state ): array {
		$summary = true === $state['database'] ? $this->finish_tables( $state ) : null;

		if ( self::EXPORT === $state['direction'] ) {
			$state['package_size'] = (int) ( $this->peer( $state, 'package/close', array() )['data']['size'] ?? 0 );
		} elseif ( self::IMPORT === $state['direction'] ) {
			PackageReader::close();
		}

		FileRun::cleanup();

		$state['status']   = self::DONE;
		$state['phase']    = 'done';
		$state['finished'] = time();
		$state['summary']  = $summary;

		self::log_result( $state );

		return $state;
	}

	/**
	 * Swaps the tables on the target.
	 *
	 * @param array<string, mixed> $state State.
	 * @return array<string, mixed> Summary.
	 */
	private function finish_tables( array $state ): array {
		$expected = array();
		foreach ( $state['tables'] as $entry ) {
			$expected[ (string) $entry['info']['name'] ] = (int) $entry['rows'];
		}

		if ( self::here( $state ) ) {
			$summary = Importer::finish( (string) $state['id'], $expected );
		} else {
			$summary = $this->peer(
				$state,
				'db/finish',
				array(
					'run_id'   => $state['id'],
					'expected' => $expected,
				),
				'',
				300
			)['data'];
		}

		return $summary;
	}

	/**
	 * After a network problem a smaller chunk is tried again; other problems end the migration.
	 *
	 * @param array<string, mixed> $state State.
	 * @param ClientError          $error Error.
	 * @return array<string, mixed>
	 */
	private function retry_or_fail( array $state, ClientError $error ): array {
		$transient = in_array( $error->reason, array( 'timeout', 'too_large', 'remote_error', 'unreachable', 'bad_response' ), true );

		if ( in_array( $state['phase'], array( 'tables', 'files', 'swap' ), true ) && $transient && (int) $state['retries'] < self::MAX_RETRIES ) {
			++$state['retries'];

			// The other server refused a request this large: later chunks must not grow back to it.
			if ( 'too_large' === $error->reason ) {
				$state['max_budget'] = max( self::MIN_BUDGET, min( (int) $state['max_budget'], intdiv( (int) $state['budget'], 2 ) ) );
			}

			$state['budget'] = max( self::MIN_BUDGET, intdiv( (int) $state['budget'], 4 ) );
			// Parallel requests may be what the other server refused (too many PHP workers at once).
			$state['parallel'] = 1;

			Log::warning( (string) $state['direction'], $error->getMessage(), self::log_context( $state, $error ) + array( 'retry' => $state['retries'] ) );

			return $state;
		}

		return $this->fail( $state, $error );
	}

	/**
	 * Ends the migration with an error and removes the temporary tables on the target.
	 *
	 * @param array<string, mixed> $state State.
	 * @param \Throwable           $error Error.
	 * @return array<string, mixed>
	 */
	private function fail( array $state, \Throwable $error ): array {
		$details = array( 'error' => $error->getMessage() );

		if ( $error instanceof ClientError ) {
			$details = array_merge( $details, $error->details );
		} elseif ( $error instanceof DatabaseError ) {
			$details['sql'] = $error->sql;
		}

		$table = 'tables' === $state['phase'] ? ( $state['tables'][ (int) $state['index'] ]['info']['name'] ?? '' ) : '';

		$state['status']   = self::FAILED;
		$state['finished'] = time();
		$state['error']    = array(
			'message' => self::message( $error ),
			'phase'   => $state['phase'],
			'table'   => is_string( $table ) ? $table : '',
			'details' => $details,
		);

		Log::error(
			(string) $state['direction'],
			$state['error']['message'],
			self::log_context( $state, $error ) + array(
				'environment' => array(
					'local'  => Environment::describe( $this->identity->site_id(), true ),
					'remote' => $this->remote_environment( $state ),
				),
				'remote_log'  => $this->remote_log( $state, $error ),
			)
		);
		self::log_result( $state );

		$this->abort_target( $state );
		FileRun::cleanup();

		return $state;
	}

	/**
	 * What the log needs to know about an error of this run.
	 *
	 * @param array<string, mixed> $state State.
	 * @param \Throwable           $error Error.
	 * @return array<string, mixed>
	 */
	private static function log_context( array $state, \Throwable $error ): array {
		$details = array(
			'exception' => get_class( $error ),
			'where'     => basename( $error->getFile() ) . ':' . $error->getLine(),
		);

		if ( $error instanceof ClientError ) {
			$details += $error->details;
		} elseif ( $error instanceof DatabaseError ) {
			$details['sql'] = LogEntry::statement( $error->sql );
		}

		$table = 'tables' === $state['phase'] ? ( $state['tables'][ (int) $state['index'] ]['info']['name'] ?? '' ) : '';
		$files = is_array( $state['files'] ?? null ) ? $state['files'] : array();

		return array(
			'run'     => (string) $state['id'],
			'peer'    => (string) $state['host'],
			'phase'   => (string) $state['phase'],
			'step'    => 'files' === $state['phase'] ? (string) ( $files['step'] ?? '' ) : '',
			'table'   => is_string( $table ) ? $table : '',
			'reason'  => $error instanceof ClientError ? $error->reason : '',
			'details' => $details,
		);
	}

	/**
	 * One line about how the run ended.
	 *
	 * @param array<string, mixed> $state State.
	 */
	private static function log_result( array $state ): void {
		History::put( $state );

		Log::result(
			(string) $state['direction'],
			(string) $state['status'],
			array(
				'run'     => (string) $state['id'],
				'peer'    => (string) $state['host'],
				'details' => array(
					'database'    => (bool) $state['database'],
					'files'       => is_array( $state['files'] ) ? array_map( static fn( array $group ): string => $group['mode'], FileRun::groups( $state['files'] ) ) : array(),
					'tables'      => count( (array) $state['tables'] ),
					'rows'        => (int) $state['rows'],
					'bytes'       => (int) $state['bytes'],
					'kept'        => is_array( $state['kept'] ?? null ) ? $state['kept'] : array(),
					'kept_tables' => is_array( $state['kept_tables'] ?? null ) ? $state['kept_tables'] : array(),
					'options'     => true === $state['database'] ? self::options( $state )->to_array() : array(),
					'seconds'     => max( 0, (int) $state['finished'] - (int) $state['started'] ),
					'timing'      => Timing::merge( $state['timing'] ?? array(), Timing::drain() ),
				),
			)
		);

		// Files left out (letter case, names not allowed on Windows, links, changes during the run): also among the warnings of the log.
		$warnings = is_array( $state['files'] ?? null ) ? array_values( array_map( 'strval', (array) ( $state['files']['warnings'] ?? array() ) ) ) : array();

		if ( array() !== $warnings ) {
			Log::warning(
				(string) $state['direction'],
				sprintf(
					/* translators: %d: number of warnings. */
					_n( 'The migration finished with %d warning about files.', 'The migration finished with %d warnings about files.', count( $warnings ), 'wm-warp' ),
					count( $warnings )
				),
				array(
					'run'     => (string) $state['id'],
					'peer'    => (string) $state['host'],
					'phase'   => 'files',
					'details' => array( 'warnings' => array_slice( $warnings, 0, 20 ) ),
				)
			);
		}
	}

	/**
	 * Environment of the other site from the last handshake (with its plugins).
	 *
	 * @param array<string, mixed> $state State.
	 * @return array<string, mixed>
	 */
	private function remote_environment( array $state ): array {
		$connection = $this->outgoing->get( (string) $state['connection'] );

		return null === $connection ? array() : $connection->remote;
	}

	/**
	 * Errors the other site logged for this run, when the error came from there.
	 *
	 * @param array<string, mixed> $state State.
	 * @param \Throwable           $error Error.
	 * @return list<array<string, mixed>>
	 */
	private function remote_log( array $state, \Throwable $error ): array {
		if ( '' !== (string) ( $state['package'] ?? '' ) || ! $error instanceof ClientError || ! in_array( $error->reason, array( 'migration', 'remote_error', 'bad_response', 'storage' ), true ) ) {
			return array();
		}

		try {
			$entries = $this->peer( $state, 'log/run', array( 'run_id' => $state['id'] ), '', 15 )['data']['entries'] ?? array();
		} catch ( \Throwable $failure ) {
			return array();
		}

		return is_array( $entries ) ? array_values( array_filter( $entries, 'is_array' ) ) : array();
	}

	/**
	 * Ends the run as failed after PHP stopped a step with a fatal error (memory, time), so it
	 * does not stay "running" without a record in the log.
	 *
	 * @param string $message Message of PHP.
	 * @param string $file    File of the error.
	 * @param int    $line    Line of the error.
	 * @param string $limit   memory_limit of PHP during the step.
	 */
	public function crashed( string $message, string $file, int $line, string $limit ): void {
		$state = self::current();

		if ( null === $state || self::RUNNING !== $state['status'] ) {
			return;
		}

		if ( '' === $message ) {
			$text = __( 'The server ended a step of the migration with an error (HTTP 500). PHP of this site probably ran out of memory or time.', 'wm-warp' );
		} elseif ( str_contains( $message, 'Allowed memory size' ) ) {
			/* translators: %s: memory_limit of PHP, e.g. 256M. */
			$text = sprintf( __( 'PHP of this site ran out of memory (memory_limit %s) during the migration.', 'wm-warp' ), $limit );
		} elseif ( str_contains( $message, 'Maximum execution time' ) ) {
			$text = __( 'PHP of this site ran out of time during the migration.', 'wm-warp' );
		} else {
			/* translators: %s: error message of PHP. */
			$text = sprintf( __( 'PHP of this site stopped with an error: %s', 'wm-warp' ), $message );
		}

		$error                              = new \ErrorException( $text, 0, E_ERROR, '' !== $file ? $file : __FILE__, $line );
		$state                              = $this->fail( $state, $error );
		$state['error']['details']['error'] = '' !== $message ? $message : 'HTTP 500';
		$this->save( $state );
	}

	/**
	 * Human readable message of an error.
	 *
	 * @param \Throwable $error Error.
	 */
	private static function message( \Throwable $error ): string {
		if ( $error instanceof DatabaseError ) {
			/* translators: %s: error reported by the database. */
			return sprintf( __( 'The database refused a statement: %s', 'wm-warp' ), $error->getMessage() );
		}

		return $error->getMessage();
	}

	/**
	 * Removes the temporary tables and staged files on the target and puts back files already swapped
	 * by this run (best effort).
	 *
	 * @param array<string, mixed> $state State.
	 */
	private function abort_target( array $state ): void {
		try {
			if ( self::here( $state ) ) {
				Target::abort( (string) $state['id'] );
			} else {
				$this->peer( $state, 'run/abort', array( 'run_id' => $state['id'] ) );
			}

			if ( self::IMPORT === $state['direction'] ) {
				PackageReader::close();
			}
		} catch ( \Throwable $error ) {
			unset( $error );
		}
	}

	/**
	 * Sends a request to the other side of the run: the other site, or the package of an export or import.
	 *
	 * @param array<string, mixed> $state   State.
	 * @param string               $action  Route.
	 * @param array<string, mixed> $data    Data.
	 * @param string               $payload Binary payload.
	 * @param int                  $timeout Timeout in seconds.
	 * @param bool                 $deflate Compress the request body.
	 * @return array{data: array<string, mixed>, payload: string}
	 * @throws ClientError When the request fails.
	 */
	private function peer( array $state, string $action, array $data, string $payload = '', int $timeout = 120, bool $deflate = true ): array {
		$data += array( 'run_id' => (string) $state['id'] );

		if ( self::EXPORT === $state['direction'] ) {
			return PackageWriter::handle( $action, $data, $payload );
		}

		if ( self::IMPORT === $state['direction'] ) {
			return PackageReader::handle( $action, $data );
		}

		return $this->remote( $state, $action, $data, $payload, $timeout, $deflate );
	}

	/**
	 * Sends a request to the other site of the migration.
	 *
	 * @param array<string, mixed> $state   State.
	 * @param string               $action  Route.
	 * @param array<string, mixed> $data    Data.
	 * @param string               $payload Binary payload.
	 * @param int                  $timeout Timeout in seconds.
	 * @param bool                 $deflate Compress the request body.
	 * @return array{data: array<string, mixed>, payload: string}
	 * @throws ClientError When the request fails.
	 */
	private function remote( array $state, string $action, array $data, string $payload = '', int $timeout = 120, bool $deflate = true ): array {
		$connection = $this->outgoing->get( (string) $state['connection'] );

		if ( null === $connection ) {
			throw new ClientError( 'revoked', __( 'The site of this migration is no longer connected.', 'wm-warp' ) );
		}

		// Every request names the run, so the other site can log its own errors under the same ID.
		$data += array( 'run_id' => (string) $state['id'] );

		return ( new Client( $this->identity->site_id() ) )->exchange( Endpoint::of( $connection ), $action, $data, $connection->secret, $connection->id, $connection->site_id, $payload, $timeout, $deflate );
	}

	/**
	 * Source and target of the run as callables: this site directly, the other site by request.
	 *
	 * @param array<string, mixed> $state State.
	 * @return array{0: \Closure(string, array<string, mixed>, string, bool): array{data: array<string, mixed>, payload: string}, 1: \Closure(string, array<string, mixed>, string, bool): array{data: array<string, mixed>, payload: string}}
	 */
	private function sides( array $state ): array {
		$peer   = (string) ( $state['host'] ?? $state['site'] );
		$local  = static function ( string $route, array $data, string $payload, bool $deflate ) use ( $peer ): array {
			unset( $deflate );
			$started = microtime( true );
			$result  = FileRoutes::handle( $route, $data, $payload, $peer );
			Timing::add( 'local:' . $route, array( 'ms' => (int) round( ( microtime( true ) - $started ) * 1000 ) ) );

			return array(
				'data'    => $result['data'],
				'payload' => $result['payload'],
			);
		};
		$remote = fn( string $route, array $data, string $payload, bool $deflate ): array => $this->peer( $state, $route, $data, $payload, 120, $deflate );

		return self::here( $state ) ? array( $remote, $local ) : array( $local, $remote );
	}

	/**
	 * Source and target of the run for several calls at once (in parallel when it is the other site).
	 *
	 * @param array<string, mixed> $state State.
	 * @return array{0: \Closure(list<array{action: string, data: array<string, mixed>, payload: string, deflate: bool}>): list<array{data: array<string, mixed>, payload: string}>, 1: \Closure(list<array{action: string, data: array<string, mixed>, payload: string, deflate: bool}>): list<array{data: array<string, mixed>, payload: string}>}
	 */
	private function sides_many( array $state ): array {
		[ $source, $target ] = $this->sides( $state );

		$source_many = self::one_by_one( $source );
		$target_many = self::one_by_one( $target );

		if ( ! in_array( $state['direction'], array( self::PUSH, self::PULL ), true ) ) {
			return array( $source_many, $target_many );
		}

		$remote = $this->remote_side( $state );

		return self::here( $state ) ? array( $remote, $target_many ) : array( $source_many, $remote );
	}

	/**
	 * The other site as a side for several calls at once.
	 *
	 * @param array<string, mixed> $state State.
	 * @return \Closure(list<array{action: string, data: array<string, mixed>, payload: string, deflate: bool}>): list<array{data: array<string, mixed>, payload: string}>
	 */
	private function remote_side( array $state ): \Closure {
		return function ( array $calls ) use ( $state ): array {
			return $this->remote_many( $state, $calls );
		};
	}

	/**
	 * A side for several calls that makes them one after another.
	 *
	 * @param \Closure $side Side for one call.
	 * @phpstan-param \Closure(string, array<string, mixed>, string, bool): array{data: array<string, mixed>, payload: string} $side
	 * @return \Closure(list<array{action: string, data: array<string, mixed>, payload: string, deflate: bool}>): list<array{data: array<string, mixed>, payload: string}>
	 */
	private static function one_by_one( \Closure $side ): \Closure {
		/**
		 * Calls one after another.
		 *
		 * @param list<array{action: string, data: array<string, mixed>, payload: string, deflate: bool}> $calls Calls.
		 * @return list<array{data: array<string, mixed>, payload: string}>
		 */
		return static function ( array $calls ) use ( $side ): array {
			$results = array();

			foreach ( $calls as $call ) {
				$results[] = $side( $call['action'], $call['data'], $call['payload'], $call['deflate'] );
			}

			return $results;
		};
	}

	/**
	 * Sends several requests to the other site of the migration at once.
	 *
	 * @param array<string, mixed>                                                                          $state State.
	 * @param array<int, array{action: string, data: array<string, mixed>, payload: string, deflate: bool}> $calls Requests in order.
	 * @return list<array{data: array<string, mixed>, payload: string}>
	 * @throws ClientError When a request fails.
	 */
	private function remote_many( array $state, array $calls ): array {
		$calls = array_values( $calls );

		$connection = $this->outgoing->get( (string) $state['connection'] );

		if ( null === $connection ) {
			throw new ClientError( 'revoked', __( 'The site of this migration is no longer connected.', 'wm-warp' ) );
		}

		foreach ( $calls as $index => $call ) {
			$calls[ $index ]['data'] += array( 'run_id' => (string) $state['id'] );
		}

		return ( new Client( $this->identity->site_id() ) )->exchange_many( Endpoint::of( $connection ), $calls, $connection->secret, $connection->id, $connection->site_id, 120 );
	}

	/**
	 * Bytes of file batches that may be in memory at once (all parallel batches together).
	 *
	 * @param string $direction Direction: a pull receives the files in responses, which take more memory.
	 */
	public static function file_wave_bytes( string $direction ): int {
		$limit = Bytes::from_ini( (string) ini_get( 'memory_limit' ) );

		if ( $limit <= 0 ) {
			return self::PARALLEL * self::MAX_BUDGET;
		}

		$factor = self::PULL === $direction ? self::FILE_RESPONSE_MEMORY_FACTOR : self::FILE_MEMORY_FACTOR;

		return max( self::MIN_BUDGET, intdiv( max( 0, $limit - memory_get_usage( true ) ), $factor ) );
	}

	/**
	 * File part of the run.
	 *
	 * @param array<string, mixed> $state State.
	 */
	private function file_run( array $state ): FileRun {
		[ $source, $target ]           = $this->sides( $state );
		[ $source_many, $target_many ] = $this->sides_many( $state );

		return new FileRun(
			$source,
			$target,
			$source_many,
			$target_many,
			max( 1, (int) ( $state['parallel'] ?? 1 ) ),
			self::file_wave_bytes( (string) $state['direction'] ),
			(string) $state['id'],
			self::here( $state ) ? (string) wp_parse_url( home_url(), PHP_URL_HOST ) : ( self::EXPORT === $state['direction'] ? __( 'the server (package)', 'wm-warp' ) : (string) $state['host'] ),
			self::here( $state ) ? PHP_OS_FAMILY : (string) $state['target_os']
		);
	}

	/**
	 * File jobs from the form: plugins and themes are resolved to items of the source.
	 *
	 * @param \Closure $source_items Plugins and themes of the source: fn(): array.
	 * @phpstan-param \Closure(): array<mixed> $source_items
	 * @param array    $files File groups from the form.
	 * @phpstan-param list<array{group: string, mode: string, selected: list<string>, since: int, excludes: list<string>, allow_php: bool, max_size?: int}> $files
	 * @return list<array<string, mixed>>
	 * @throws \RuntimeException When a selection is empty.
	 */
	private static function jobs( \Closure $source_items, array $files ): array {
		$jobs   = array();
		$source = null;

		foreach ( $files as $spec ) {
			$job = array(
				'group'     => $spec['group'],
				'mode'      => Stager::MODE_FILES,
				'items'     => array(),
				'mirror'    => false,
				'since'     => 0,
				'excludes'  => $spec['excludes'],
				'allow_php' => Groups::UPLOADS === $spec['group'] && $spec['allow_php'],
				'max_size'  => Groups::UPLOADS === $spec['group'] ? max( 0, $spec['max_size'] ?? 0 ) : 0,
			);

			if ( Groups::UPLOADS === $spec['group'] ) {
				$job['mirror'] = 'mirror' === $spec['mode'];
				$job['since']  = 'since' === $spec['mode'] ? $spec['since'] : 0;
				$jobs[]        = $job;
				continue;
			}

			$source ??= $source_items();

			$items = self::choose_items( (array) ( $source[ $spec['group'] ] ?? array() ), $spec['mode'], $spec['selected'] );

			if ( array() === $items ) {
				throw new \RuntimeException(
					Groups::PLUGINS === $spec['group']
						? __( 'No plugin is chosen. Choose plugins or uncheck Plugins.', 'wm-warp' )
						: __( 'No theme is chosen. Choose themes or uncheck Themes.', 'wm-warp' )
				);
			}

			$job['mode']  = Stager::MODE_ITEMS;
			$job['items'] = $items;
			$jobs[]       = $job;
		}

		return $jobs;
	}

	/**
	 * Plugins or themes of the source chosen by a mode.
	 *
	 * @param array    $items    Items of the source (Items::plugins() or Items::themes()).
	 * @phpstan-param array<mixed> $items
	 * @param string   $mode     all, active, selected or except.
	 * @param string[] $selected Chosen items.
	 * @phpstan-param list<string> $selected
	 * @return list<string>
	 */
	public static function choose_items( array $items, string $mode, array $selected ): array {
		$chosen = array();

		foreach ( $items as $item ) {
			if ( ! is_array( $item ) || ! is_string( $item['item'] ?? null ) || true === ( $item['link'] ?? false ) ) {
				continue;
			}

			$name = $item['item'];
			$take = match ( $mode ) {
				'active'   => true === ( $item['active'] ?? false ),
				'selected' => in_array( $name, $selected, true ),
				'except'   => ! in_array( $name, $selected, true ),
				default    => true,
			};

			if ( $take ) {
				$chosen[] = $name;
			}
		}

		return $chosen;
	}

	/**
	 * More options of the database of the run.
	 *
	 * @param array<string, mixed> $state State.
	 */
	public static function options( array $state ): DbOptions {
		// Runs started before the options existed keep their former behavior: nothing left out.
		return is_array( $state['options'] ?? null ) ? DbOptions::from_array( self::string_keys( $state['options'] ) ) : new DbOptions( array() );
	}

	/**
	 * Message when the other site runs a Warp that does not know the chosen options.
	 *
	 * @param array<string, mixed> $state State.
	 */
	private static function outdated( array $state ): string {
		/* translators: %s: domain of the other site. */
		return sprintf( __( 'Warp on %s is too old for the chosen options of the database. Update Warp there, or turn the options off under More options.', 'wm-warp' ), (string) $state['host'] );
	}

	/**
	 * Find & replace of the migration.
	 *
	 * @param array<string, mixed> $state State.
	 */
	private function replacer( array $state ): Replacer {
		$rules = array();
		foreach ( (array) $state['rules'] as $rule ) {
			if ( is_array( $rule ) ) {
				$rules[] = ReplaceRule::from_array( self::string_keys( $rule ) );
			}
		}

		return new Replacer( $rules );
	}

	/**
	 * Find & replace and prefix change for the rows of a table.
	 *
	 * @param array<string, mixed> $state State.
	 * @param TableInfo            $table Table.
	 */
	private function transformer( array $state, TableInfo $table ): RowTransformer {
		$this->step_replacer ??= $this->replacer( $state );

		return new RowTransformer( $this->step_replacer, $table, (string) $state['source_prefix'], (string) $state['target_prefix'], self::options( $state )->guid );
	}

	/**
	 * Transforms rows of a table and counts values left unreplaced because they would not fit their column.
	 *
	 * @param array<string, mixed>    $state State.
	 * @param TableInfo               $table Table.
	 * @param list<list<string|null>> $rows  Rows.
	 * @return list<list<string|null>>
	 */
	private function transform( array &$state, TableInfo $table, array $rows ): array {
		$transformer = $this->transformer( $state, $table );
		$rows        = $transformer->apply( $rows );
		$kept        = is_array( $state['kept'] ?? null ) ? $state['kept'] : array();

		foreach ( $transformer->kept() as $column => $count ) {
			$key          = $table->name . '.' . $column;
			$kept[ $key ] = (int) ( $kept[ $key ] ?? 0 ) + $count;
		}

		$state['kept'] = $kept;

		return $rows;
	}

	/**
	 * Next chunk size: larger while chunks are quick, smaller when they are slow (target 3–8 s).
	 *
	 * @param int   $budget  Current size in bytes.
	 * @param float $seconds Duration of the last chunk.
	 * @param int   $max     Largest size.
	 */
	public static function adapt( int $budget, float $seconds, int $max ): int {
		if ( $seconds < 3.0 ) {
			$budget *= 2;
		} elseif ( $seconds > 8.0 ) {
			$budget = intdiv( $budget, 2 );
		}

		return max( self::MIN_BUDGET, min( $max, $budget ) );
	}

	/**
	 * Largest chunk this request can handle with the memory still free.
	 */
	private static function memory_budget(): int {
		$limit = Bytes::from_ini( (string) ini_get( 'memory_limit' ) );

		if ( $limit <= 0 ) {
			return self::MAX_BUDGET;
		}

		return max( self::MIN_BUDGET, intdiv( max( 0, $limit - memory_get_usage( true ) ), self::MEMORY_FACTOR ) );
	}

	/**
	 * Largest chunk from the limits of both sides.
	 *
	 * Push: the chunk is the body of a request, so post_max_size of the target limits it.
	 * Both sides keep the chunk in memory several times (MEMORY_FACTOR) next to WordPress itself;
	 * this site also checks its free memory before each chunk (memory_budget()).
	 *
	 * @param string               $direction Direction.
	 * @param array<string, mixed> $local     Environment of this site.
	 * @param array<string, mixed> $remote    Environment of the other site (none for export and import).
	 */
	public static function max_budget( string $direction, array $local, array $remote = array() ): int {
		$max = self::MAX_BUDGET;

		foreach ( array( $local, $remote ) as $environment ) {
			$limits = is_array( $environment['limits'] ?? null ) ? $environment['limits'] : array();
			$memory = (int) ( $limits['memory_limit'] ?? 0 );

			if ( $memory > 0 ) {
				$max = min( $max, intdiv( max( 0, $memory - self::MEMORY_RESERVE ), self::MEMORY_FACTOR ) );
			}
		}

		$limits = is_array( $remote['limits'] ?? null ) ? $remote['limits'] : array();
		$post   = (int) ( $limits['post_max_size'] ?? 0 );
		if ( self::PUSH === $direction && $post > 0 ) {
			$max = min( $max, (int) ( $post * 0.7 ) );
		}

		return max( self::MIN_BUDGET, $max );
	}

	/**
	 * Current state without doing anything (after a step request failed).
	 *
	 * @return array<string, mixed>
	 * @throws \RuntimeException When there is no migration.
	 */
	public static function state(): array {
		return self::require_current();
	}

	/**
	 * Current state, or an error when there is none.
	 *
	 * @return array<string, mixed>
	 * @throws \RuntimeException When there is no migration.
	 */
	private static function require_current(): array {
		$state = self::current();

		if ( null === $state ) {
			throw new \RuntimeException( __( 'There is no migration on this site.', 'wm-warp' ) );
		}

		return $state;
	}

	/**
	 * Saves the state, with the shown percentage that never goes back.
	 *
	 * @param array<string, mixed> $state State; updated in place.
	 */
	private function save( array &$state ): void {
		$state['updated'] = time();
		$state['percent'] = max( (int) ( $state['percent'] ?? 0 ), Progress::percent( $state ) );
		Storage::write_json( self::STATE_DIR, self::STATE_NAME, $state );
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

	/**
	 * Array with string keys.
	 *
	 * @param array<mixed> $data Data.
	 * @return array<string, mixed>
	 */
	private static function string_keys( array $data ): array {
		$result = array();
		foreach ( $data as $key => $value ) {
			$result[ (string) $key ] = $value;
		}

		return $result;
	}
}
