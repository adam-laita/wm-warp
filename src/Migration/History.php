<?php
/**
 * History of migrations, exports and imports (build plan 4.8).
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Migration;

use WM\Warp\Support\Storage;

/**
 * One entry per run, newest first, kept in a file of Warp (wp-content/wm-warp/runs), so a pulled
 * database does not replace it. An entry follows its run: done, then confirmed or undone.
 */
final class History {

	/**
	 * Most entries kept.
	 */
	public const MAX = 500;

	private const DIR  = 'runs';
	private const NAME = 'history';

	/**
	 * Entries, newest first.
	 *
	 * @param string $connection Only runs with this site; empty = all.
	 * @return list<array{id: string, direction: string, connection: string, host: string, started: int, finished: int, status: string, database: bool, files: list<string>, bytes: int, user: string, error: string, saved: string}>
	 */
	public static function entries( string $connection = '' ): array {
		$data    = Storage::read_json( self::DIR, self::NAME );
		$entries = array();

		foreach ( is_array( $data['entries'] ?? null ) ? $data['entries'] : array() as $entry ) {
			if ( ! is_array( $entry ) || ! is_string( $entry['id'] ?? null ) ) {
				continue;
			}

			$entry = self::clean( $entry );

			if ( '' === $connection || $connection === $entry['connection'] ) {
				$entries[] = $entry;
			}
		}

		return $entries;
	}

	/**
	 * Last run with each site.
	 *
	 * @return array<string, array{id: string, direction: string, connection: string, host: string, started: int, finished: int, status: string, database: bool, files: list<string>, bytes: int, user: string, error: string, saved: string}> By connection ID.
	 */
	public static function last_by_site(): array {
		$last = array();

		foreach ( self::entries() as $entry ) {
			if ( '' !== $entry['connection'] && ! isset( $last[ $entry['connection'] ] ) ) {
				$last[ $entry['connection'] ] = $entry;
			}
		}

		return $last;
	}

	/**
	 * Adds the run, or updates its entry.
	 *
	 * @param array<string, mixed> $state State of the run.
	 */
	public static function put( array $state ): void {
		$id = is_string( $state['id'] ?? null ) ? $state['id'] : '';

		if ( '' === $id ) {
			return;
		}

		$entry = self::from_state( $state );
		$list  = self::entries();
		$found = false;

		foreach ( $list as $index => $existing ) {
			if ( $existing['id'] === $id ) {
				$list[ $index ] = $entry;
				$found          = true;
				break;
			}
		}

		if ( ! $found ) {
			array_unshift( $list, $entry );
		}

		Storage::write_json( self::DIR, self::NAME, array( 'entries' => array_slice( $list, 0, self::MAX ) ) );
	}

	/**
	 * Entry from the state of a run.
	 *
	 * @param array<string, mixed> $state State.
	 * @return array{id: string, direction: string, connection: string, host: string, started: int, finished: int, status: string, database: bool, files: list<string>, bytes: int, user: string, error: string, saved: string}
	 */
	public static function from_state( array $state ): array {
		$files = array();
		if ( is_array( $state['files'] ?? null ) && is_array( $state['files']['jobs'] ?? null ) ) {
			foreach ( $state['files']['jobs'] as $job ) {
				if ( is_array( $job ) && is_string( $job['group'] ?? null ) && ! in_array( $job['group'], $files, true ) ) {
					$files[] = $job['group'];
				}
			}
		}

		$error = is_array( $state['error'] ?? null ) && is_string( $state['error']['message'] ?? null ) ? $state['error']['message'] : '';

		return self::clean(
			array(
				'id'         => $state['id'] ?? '',
				'direction'  => $state['direction'] ?? '',
				'connection' => $state['connection'] ?? '',
				'host'       => $state['host'] ?? '',
				'started'    => $state['started'] ?? 0,
				'finished'   => $state['finished'] ?? 0,
				'status'     => $state['status'] ?? '',
				'database'   => $state['database'] ?? false,
				'files'      => $files,
				'bytes'      => (int) ( $state['bytes'] ?? 0 ) + (int) ( is_array( $state['files'] ?? null ) ? ( $state['files']['sent'] ?? 0 ) : 0 ),
				'user'       => $state['user'] ?? '',
				'error'      => $error,
				'saved'      => $state['saved'] ?? '',
			)
		);
	}

	/**
	 * Entry with known keys and types.
	 *
	 * @param array<mixed> $entry Raw entry.
	 * @return array{id: string, direction: string, connection: string, host: string, started: int, finished: int, status: string, database: bool, files: list<string>, bytes: int, user: string, error: string, saved: string}
	 */
	private static function clean( array $entry ): array {
		$text = static fn( string $key ): string => is_string( $entry[ $key ] ?? null ) ? $entry[ $key ] : '';
		$int  = static fn( string $key ): int => is_numeric( $entry[ $key ] ?? null ) ? (int) $entry[ $key ] : 0;

		return array(
			'id'         => $text( 'id' ),
			'direction'  => $text( 'direction' ),
			'connection' => $text( 'connection' ),
			'host'       => $text( 'host' ),
			'started'    => $int( 'started' ),
			'finished'   => $int( 'finished' ),
			'status'     => $text( 'status' ),
			'database'   => true === ( $entry['database'] ?? false ),
			'files'      => array_values( array_filter( is_array( $entry['files'] ?? null ) ? $entry['files'] : array(), 'is_string' ) ),
			'bytes'      => $int( 'bytes' ),
			'user'       => $text( 'user' ),
			'error'      => $text( 'error' ),
			'saved'      => $text( 'saved' ),
		);
	}
}
