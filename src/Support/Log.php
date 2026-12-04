<?php
/**
 * Error log.
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Support;

/**
 * Errors and warnings in wp-content/wm-warp/logs as JSON Lines (one entry per line), outside the
 * database, so the log survives a migration. Meant for finding the cause of a problem, also with
 * an AI agent: every entry carries what happened, where and why, without secrets.
 *
 * Limits keep the log small: only errors, warnings and one line per finished run; a repeated
 * error only raises "count"; an entry has at most 8 KB, the log at most 1 MB and 90 days.
 * With the constant WM_WARP_DEBUG every request goes to a separate debug log (at most 5 MB,
 * deleted 24 hours after the last write).
 */
final class Log {

	public const ERROR   = 'error';
	public const WARNING = 'warning';
	public const RESULT  = 'result';

	private const DIR         = 'logs';
	private const MAX_ENTRY   = 8192;
	private const MAX_BYTES   = 1048576;
	private const MAX_AGE     = 90 * DAY_IN_SECONDS;
	private const MAX_EXCERPT = 2048;
	private const DEBUG_BYTES = 5242880;
	private const DEBUG_AGE   = DAY_IN_SECONDS;

	/**
	 * Records an error.
	 *
	 * @param string               $action  What was being done: "connect", "pull", "push", "remote" etc.
	 * @param string               $message Human readable message (as shown to the user).
	 * @param array<string, mixed> $context Run, peer, phase, table, reason, details, environment etc.
	 */
	public static function error( string $action, string $message, array $context = array() ): void {
		self::write( self::ERROR, $action, $message, $context );
	}

	/**
	 * Records a warning.
	 *
	 * @param string               $action  What was being done.
	 * @param string               $message Message.
	 * @param array<string, mixed> $context Context.
	 */
	public static function warning( string $action, string $message, array $context = array() ): void {
		self::write( self::WARNING, $action, $message, $context );
	}

	/**
	 * Records the result of a finished run.
	 *
	 * @param string               $action  "pull" or "push".
	 * @param string               $message Short result, e.g. "done".
	 * @param array<string, mixed> $context Context.
	 */
	public static function result( string $action, string $message, array $context = array() ): void {
		self::write( self::RESULT, $action, $message, $context );
	}

	/**
	 * Records an error caught as an exception: the message for the user, the class and place of the
	 * exception and, for an error of the other site, its reason and details.
	 *
	 * @param string               $action  What was being done.
	 * @param \Throwable           $error   Exception.
	 * @param array<string, mixed> $context Context.
	 * @param string               $message Message shown to the user, when it differs from the exception's.
	 */
	public static function exception( string $action, \Throwable $error, array $context = array(), string $message = '' ): void {
		$details = array(
			'exception' => get_class( $error ),
			'where'     => basename( $error->getFile() ) . ':' . $error->getLine(),
		);

		if ( '' !== $message && $message !== $error->getMessage() ) {
			$details['error'] = $error->getMessage();
		}

		if ( $error instanceof \WM\Warp\Api\ClientError ) {
			$context += array( 'reason' => $error->reason );
			$details += $error->details;
		}

		$context['details'] = $details + ( is_array( $context['details'] ?? null ) ? $context['details'] : array() );

		self::error( $action, '' !== $message ? $message : $error->getMessage(), $context );
	}

	/**
	 * The fatal error that ended this request, or null (for shutdown functions).
	 *
	 * @return array{type: int, message: string, file: string, line: int}|null
	 */
	public static function fatal(): ?array {
		$error = error_get_last();

		if ( null === $error || 0 === ( $error['type'] & ( E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR ) ) ) {
			return null;
		}

		return $error;
	}

	/**
	 * Calls $record once when a fatal error of PHP ends this request.
	 *
	 * WordPress handles a fatal error first and in AJAX and WP-CLI ends PHP there (wp_die → exit),
	 * so a shutdown function registered later never runs: $record also runs from the message filter
	 * of that handler. The shutdown function covers a site with the handler of WordPress turned off.
	 *
	 * @param callable $record Records the failure (log, state of the run).
	 * @phpstan-param callable(): mixed $record
	 */
	public static function on_fatal( callable $record ): void {
		$done = false;
		$run  = static function () use ( $record, &$done ): void {
			if ( $done || null === self::fatal() ) {
				return;
			}

			$done = true;
			$record();
		};

		register_shutdown_function( $run );
		add_filter(
			'wp_php_error_message',
			static function ( mixed $message ) use ( $run ): mixed {
				$run();

				return $message;
			}
		);
	}

	/**
	 * Records the fatal error that ended this request, if any (shutdown function).
	 *
	 * @param string               $action  What was being done.
	 * @param array<string, mixed> $context Context.
	 */
	public static function fatal_error( string $action, array $context = array() ): void {
		$error = self::fatal();

		if ( null === $error ) {
			return;
		}

		self::error(
			$action,
			$error['message'],
			$context + array(
				'reason'  => 'fatal',
				'details' => array(
					'where'  => basename( $error['file'] ) . ':' . $error['line'],
					'memory' => memory_get_peak_usage( true ),
					'limit'  => (string) ini_get( 'memory_limit' ),
					'time'   => (int) ini_get( 'max_execution_time' ),
				),
			)
		);
	}

	/**
	 * Entries of the log, from the oldest.
	 *
	 * @param string $run  Only entries of this run, empty for all.
	 * @param int    $last At most this many of the newest entries, 0 for all.
	 * @return list<array<string, mixed>>
	 */
	public static function entries( string $run = '', int $last = 0 ): array {
		$entries = array();

		foreach ( self::lines( self::path() ) as $line ) {
			$entry = json_decode( $line, true );

			if ( is_array( $entry ) && ( '' === $run || ( $entry['run'] ?? '' ) === $run ) ) {
				$entries[] = $entry;
			}
		}

		return $last > 0 ? array_slice( $entries, -$last ) : $entries;
	}

	/**
	 * Path of the log file.
	 */
	public static function path(): ?string {
		return Storage::file( self::DIR, 'log', 'log-', '.jsonl' );
	}

	/**
	 * Records one request in the debug log, only when WM_WARP_DEBUG is on.
	 *
	 * @param array<string, mixed> $data What happened.
	 */
	public static function debug( array $data ): void {
		if ( ! defined( 'WM_WARP_DEBUG' ) || ! constant( 'WM_WARP_DEBUG' ) ) {
			return;
		}

		try {
			$file = Storage::file( self::DIR, 'debug', 'debug-', '.jsonl' );

			if ( null === $file ) {
				return;
			}

			$line  = LogEntry::encode( LogEntry::limit( (array) LogEntry::redact( array( 'time' => gmdate( 'Y-m-d\TH:i:s\Z' ) ) + $data ), self::MAX_ENTRY ) ) . "\n";
			$flags = file_exists( $file ) && filesize( $file ) + strlen( $line ) <= self::DEBUG_BYTES ? FILE_APPEND | LOCK_EX : LOCK_EX;

			file_put_contents( $file, $line, $flags ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Local log file.
		} catch ( \Throwable $error ) {
			unset( $error );
		}
	}

	/**
	 * Deletes the debug log 24 hours after its last write and prunes old entries (maintenance).
	 */
	public static function cleanup(): void {
		$debug = Storage::file( self::DIR, 'debug', 'debug-', '.jsonl' );

		if ( null !== $debug && file_exists( $debug ) && time() - (int) filemtime( $debug ) > self::DEBUG_AGE ) {
			wp_delete_file( $debug );
		}

		$file = self::path();

		if ( null !== $file && file_exists( $file ) ) {
			$lines = self::lines( $file );
			$kept  = LogEntry::prune( $lines, time(), self::MAX_AGE, self::MAX_BYTES );

			if ( count( $kept ) !== count( $lines ) ) {
				self::store( $file, $kept );
			}
		}
	}

	/**
	 * Excerpt of a server response for the log.
	 *
	 * @param string $text Response body.
	 */
	public static function excerpt( string $text ): string {
		$text = trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( $text ) ) );

		return strlen( $text ) > self::MAX_EXCERPT ? mb_strcut( $text, 0, self::MAX_EXCERPT ) . '…' : $text;
	}

	/**
	 * Writes an entry; logging never interrupts the work.
	 *
	 * @param string               $level   Level.
	 * @param string               $action  Action.
	 * @param string               $message Message.
	 * @param array<string, mixed> $context Context.
	 */
	private static function write( string $level, string $action, string $message, array $context ): void {
		try {
			$file = self::path();

			if ( null === $file ) {
				return;
			}

			$entry = array(
				'time'    => gmdate( 'Y-m-d\TH:i:s\Z' ),
				'level'   => $level,
				'site'    => (string) wp_parse_url( home_url(), PHP_URL_HOST ),
				'action'  => $action,
				'message' => $message,
			) + array_filter( $context, static fn( $value ): bool => null !== $value && '' !== $value && array() !== $value );

			$entry = LogEntry::limit( (array) LogEntry::redact( $entry ), self::MAX_ENTRY );
			$lines = self::lines( $file );
			$last  = array() === $lines ? null : json_decode( (string) end( $lines ), true );

			if ( is_array( $last ) && LogEntry::repeats( $last, $entry ) ) {
				$last['count']                = (int) ( $last['count'] ?? 1 ) + 1;
				$last['last']                 = $entry['time'];
				$lines[ count( $lines ) - 1 ] = LogEntry::encode( $last );
			} else {
				$lines[] = LogEntry::encode( $entry );
			}

			self::store( $file, LogEntry::prune( $lines, time(), self::MAX_AGE, self::MAX_BYTES ) );
		} catch ( \Throwable $error ) {
			unset( $error );
		}
	}

	/**
	 * Lines of a log file.
	 *
	 * @param string|null $file File.
	 * @return list<string>
	 */
	private static function lines( ?string $file ): array {
		if ( null === $file || ! is_readable( $file ) ) {
			return array();
		}

		$lines = file( $file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );

		return false === $lines ? array() : $lines;
	}

	/**
	 * Replaces the log file.
	 *
	 * @param string   $file  File.
	 * @param string[] $lines Lines.
	 * @phpstan-param list<string> $lines
	 */
	private static function store( string $file, array $lines ): void {
		$temp = $file . '.' . bin2hex( random_bytes( 4 ) ) . '.tmp';

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.WP.AlternativeFunctions.rename_rename -- Atomic replace of a local log file.
		if ( false === file_put_contents( $temp, array() === $lines ? '' : implode( "\n", $lines ) . "\n" ) || ! rename( $temp, $file ) ) {
			wp_delete_file( $temp );
		}
	}
}
