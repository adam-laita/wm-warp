<?php
/**
 * Running a migration, export or import from WP-CLI.
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Cli;

use WM\Warp\Admin\MigrationAjax;
use WM\Warp\Admin\PackageActions;
use WM\Warp\Api\ClientError;
use WM\Warp\Migration\Runner;
use WM\Warp\Package\Packages;
use WM\Warp\Package\SqlConverter;
use WM\Warp\Sites\ConnectionStore;
use WM\Warp\Sites\SiteIdentity;
use WM\Warp\Support\Log;
use WM\Warp\Support\Memory;
use WP_CLI;
use WP_CLI\Utils;

/**
 * Starts a run of Runner, works its steps one after another as the browser does, and reports the
 * result, Confirm and Undo. Errors go into the log of Warp like errors of the admin page.
 */
final class Runs {

	/**
	 * Constructor.
	 *
	 * @param SiteIdentity    $identity Identity of this site.
	 * @param ConnectionStore $outgoing Sites this site connected to.
	 */
	public function __construct( private SiteIdentity $identity, private ConnectionStore $outgoing ) {}

	/**
	 * Starts a run and works it to the end.
	 *
	 * @param string   $kind  Runner::PULL, PUSH, EXPORT or IMPORT (action in the log when the start fails).
	 * @param \Closure $start Starts the run and returns its state.
	 * @phpstan-param \Closure(Runner): array<string, mixed> $start
	 * @param string   $saved   ID of the saved settings it was started from, empty without them.
	 * @param string   $package Package of an import, deleted when the import does not start.
	 * @return array<string, mixed> Final state: done or cancelled (a failure stops the command).
	 */
	public function run( string $kind, \Closure $start, string $saved = '', string $package = '' ): array {
		Memory::prepare();
		$runner = new Runner( $this->identity, $this->outgoing );

		try {
			$state = $start( $runner );

			if ( '' !== $saved ) {
				// History shows the saved settings the migration was started from.
				$user = wp_get_current_user();
				$runner->issue_key( $user->exists() ? $user->user_login : '', '', $saved );
			}
		} catch ( \Throwable $error ) {
			if ( '' !== $package ) {
				Packages::delete( $package );
			}

			self::fail( 'start', $error, $kind );
		}

		// A fatal error (memory) ends PHP without an exception: end the run as failed and log it.
		Log::on_fatal( static fn() => MigrationAjax::on_fatal( $runner ) );
		// WordPress then prints its general "critical error": print the reason of Warp instead.
		add_filter(
			'wp_php_error_message',
			static function ( mixed $message ): mixed {
				$error = Runner::state()['error'] ?? null;

				return is_array( $error ) && '' !== (string) ( $error['message'] ?? '' ) ? (string) $error['message'] . ' ' . __( 'Details: wp warp log', 'wm-warp' ) : $message;
			},
			20
		);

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

		self::report( MigrationAjax::progress( $state ) );

		if ( Runner::FAILED === $state['status'] ) {
			WP_CLI::error(
				Runner::EXPORT === $state['direction']
					? __( 'The export failed. Details: wp warp log', 'wm-warp' )
					: __( 'The migration failed; the target keeps its data. Details: wp warp log', 'wm-warp' )
			);
		}

		if ( Runner::CANCELLED === $state['status'] ) {
			WP_CLI::warning( __( 'The migration is cancelled; the target keeps its data.', 'wm-warp' ) );
		}

		return $state;
	}

	/**
	 * After a finished pull, push or import: confirms it with --confirm, or says how to confirm or undo it.
	 *
	 * @param array<string, mixed>       $state      Final state.
	 * @param array<string, string|bool> $assoc_args Options.
	 */
	public function finish( array $state, array $assoc_args ): void {
		if ( Runner::DONE !== $state['status'] ) {
			return;
		}

		if ( true === Utils\get_flag_value( $assoc_args, 'confirm', false ) ) {
			$this->settle( 'confirm' );
			return;
		}

		WP_CLI::success( __( 'The migration is done. Check the target, then run wp warp confirm, or wp warp undo to get its previous data back.', 'wm-warp' ) );
	}

	/**
	 * Confirms or undoes the finished migration.
	 *
	 * @param string $command "confirm" or "rollback".
	 */
	public function settle( string $command ): void {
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
	 * Cancels the running migration.
	 */
	public function cancel(): void {
		try {
			( new Runner( $this->identity, $this->outgoing ) )->cancel();
		} catch ( \Throwable $error ) {
			self::fail( 'cancel', $error );
		}
	}

	/**
	 * Takes a package or an SQL file from the disk among the packages, as an upload in the browser.
	 *
	 * @param string $file Path to a .zip package or an .sql / .sql.gz file.
	 * @return string ID of the package to import.
	 * @throws \RuntimeException Caught here: the error is logged and the command stops with it.
	 */
	public static function package( string $file ): string {
		$name = wp_basename( $file );
		$id   = '';

		try {
			$size = (int) filesize( $file );
			$free = function_exists( 'disk_free_space' ) ? disk_free_space( Packages::dir() ) : false;

			if ( false !== $free && $free < $size * 2 ) {
				/* translators: 1: size of the package, 2: free space. */
				throw new \RuntimeException( sprintf( __( 'There is not enough free disk space on this server: the package has %1$s and its import needs about as much again, only %2$s is free.', 'wm-warp' ), size_format( $size, 1 ), size_format( (int) $free, 1 ) ) );
			}

			$id = Packages::new_id();

			if ( ! copy( $file, Packages::path( $id, '.upload' ) ) ) {
				throw new \RuntimeException( __( 'The part could not be saved; the disk may be full.', 'wm-warp' ) );
			}

			return PackageActions::accept( $id, $name )['convert'] ? self::convert( $id, $name ) : $id;
		} catch ( \Throwable $error ) {
			if ( '' !== $id ) {
				Packages::delete( $id );
			}

			Log::exception(
				'package',
				$error,
				array(
					'command' => 'import',
					'file'    => $name,
					'cli'     => true,
				)
			);
			WP_CLI::error( $error->getMessage() );
		}
	}

	/**
	 * Turns an SQL file or the database of a complete backup into a package, step by step.
	 *
	 * @param string $id   ID of the file among the packages.
	 * @param string $name Original file name.
	 * @return string ID of the package.
	 * @throws \RuntimeException When the file cannot be imported.
	 */
	public static function convert( string $id, string $name ): string {
		// A fatal error of PHP (memory) during the conversion goes into the log.
		Log::on_fatal(
			static fn() => Log::fatal_error(
				'package',
				array(
					'command' => 'convert',
					'file'    => $name,
					'cli'     => true,
				)
			)
		);
		// WordPress then prints its general "critical error": print the reason of Warp instead.
		add_filter(
			'wp_php_error_message',
			static function ( mixed $message ): mixed {
				$reason = PackageActions::fatal_message( 'convert' );

				return null !== $reason ? $reason . ' ' . __( 'Details: wp warp log', 'wm-warp' ) : $message;
			},
			20
		);
		Memory::prepare();
		$last = '';

		do {
			$result = SqlConverter::step( $id, $name );
			$line   = sprintf( '%3d %% · %s', $result['percent'], $result['text'] );

			if ( $line !== $last && ! $result['done'] ) {
				WP_CLI::log( $line );
				$last = $line;
			}
		} while ( ! $result['done'] );

		Log::result(
			'package',
			'converted',
			array(
				'command' => 'convert',
				'file'    => $name,
				'package' => $result['package'],
				'text'    => $result['text'],
				'cli'     => true,
			)
		);
		WP_CLI::log( $result['text'] );

		return $result['package'];
	}

	/**
	 * Prints the summary, notes, warnings and the error of a migration.
	 *
	 * @param array<string, mixed> $progress Progress (MigrationAjax::progress()).
	 */
	public static function report( array $progress ): void {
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
	 * Whether a migration waits for Confirm or Undo; a finished export has nothing to confirm.
	 *
	 * @param array<string, mixed> $state State.
	 */
	public static function waits( array $state ): bool {
		return Runner::DONE === $state['status'] && Runner::EXPORT !== $state['direction'];
	}

	/**
	 * Logs the error of a command of a migration and stops.
	 *
	 * @param string     $command Command.
	 * @param \Throwable $error   Error.
	 * @param string     $action  Action in the log; empty for the direction of the current run.
	 */
	public static function fail( string $command, \Throwable $error, string $action = '' ): never {
		$state = Runner::current();

		Log::error(
			'' !== $action ? $action : (string) ( $state['direction'] ?? 'migration' ),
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
}
