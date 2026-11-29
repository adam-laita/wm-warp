<?php
/**
 * The target side of a migration.
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Migration;

use WM\Warp\Database\Importer;
use WM\Warp\Files\Stager;
use WM\Warp\Support\Storage;

/**
 * Confirm, Undo and Cancel of what a migration changed on this site: tables (Importer) and files
 * (Stager) together, so the two never get out of step.
 *
 * The outcome of recent runs is remembered, so the site that started a push learns that the
 * migration was already confirmed or undone here (notice on this site, 7 days, a newer migration).
 */
final class Target {

	public const CONFIRMED   = 'confirmed';
	public const ROLLED_BACK = 'rolled_back';

	private const OUTCOME_DIR  = 'runs';
	private const OUTCOME_NAME = 'outcomes';
	private const OUTCOME_KEEP = 20;

	/**
	 * Confirms or undoes the given run, when it still waits; otherwise tells how it ended earlier.
	 *
	 * @param string $run_id  Run ID.
	 * @param string $command "confirm" or "rollback".
	 * @return array{outcome: string, earlier: bool} Outcome (self::CONFIRMED or self::ROLLED_BACK); earlier
	 *                                               when this request did not change anything.
	 * @throws \UnexpectedValueException When there is nothing to undo.
	 */
	public static function finish( string $run_id, string $command ): array {
		$pending = self::pending();
		$waits   = null !== $pending && $pending['run_id'] === $run_id;
		$result  = self::decide( $command, $waits, $waits ? null : self::outcome( $run_id ) );

		if ( $waits ) {
			'rollback' === $command ? self::rollback() : self::confirm();
		}

		return $result;
	}

	/**
	 * What Confirm or Undo of a run means on this site.
	 *
	 * @param string      $command "confirm" or "rollback".
	 * @param bool        $waits   Whether the run waits for confirmation here.
	 * @param string|null $known   How the run ended earlier, when it does not wait.
	 * @return array{outcome: string, earlier: bool}
	 * @throws \UnexpectedValueException When there is nothing to undo.
	 */
	public static function decide( string $command, bool $waits, ?string $known ): array {
		if ( $waits ) {
			return array(
				'outcome' => 'rollback' === $command ? self::ROLLED_BACK : self::CONFIRMED,
				'earlier' => false,
			);
		}

		if ( null !== $known ) {
			return array(
				'outcome' => $known,
				'earlier' => true,
			);
		}

		if ( 'rollback' === $command ) {
			throw new \UnexpectedValueException( 'There is no migration to undo.' );
		}

		// Nothing waits and nothing is known (a run of an older Warp): confirming is harmless.
		return array(
			'outcome' => self::CONFIRMED,
			'earlier' => false,
		);
	}

	/**
	 * How a run ended on this site.
	 *
	 * @param string $run_id Run ID.
	 * @return string|null self::CONFIRMED, self::ROLLED_BACK or null when unknown.
	 */
	public static function outcome( string $run_id ): ?string {
		$outcomes = Storage::read_json( self::OUTCOME_DIR, self::OUTCOME_NAME ) ?? array();
		$outcome  = $outcomes[ $run_id ]['outcome'] ?? null;

		return in_array( $outcome, array( self::CONFIRMED, self::ROLLED_BACK ), true ) ? $outcome : null;
	}

	/**
	 * Remembers how a run ended; only the newest runs are kept.
	 *
	 * @param string $run_id  Run ID; nothing is stored when empty.
	 * @param string $outcome self::CONFIRMED or self::ROLLED_BACK.
	 */
	private static function remember( string $run_id, string $outcome ): void {
		if ( '' === $run_id ) {
			return;
		}

		$outcomes            = Storage::read_json( self::OUTCOME_DIR, self::OUTCOME_NAME ) ?? array();
		$outcomes[ $run_id ] = array(
			'outcome' => $outcome,
			'time'    => time(),
		);

		uasort( $outcomes, static fn( $a, $b ): int => (int) ( is_array( $b ) ? $b['time'] ?? 0 : 0 ) <=> (int) ( is_array( $a ) ? $a['time'] ?? 0 : 0 ) );

		try {
			Storage::write_json( self::OUTCOME_DIR, self::OUTCOME_NAME, array_slice( $outcomes, 0, self::OUTCOME_KEEP, true ) );
		} catch ( \RuntimeException $error ) {
			unset( $error ); // Only a convenience for the other site; the migration itself is done.
		}
	}

	/**
	 * Before a new run: a migration waiting for confirmation is confirmed, an unfinished one of another
	 * run is discarded.
	 *
	 * @param string $run_id ID of the new run.
	 */
	public static function settle( string $run_id ): void {
		$pending = self::pending();

		if ( null !== $pending && $pending['run_id'] !== $run_id ) {
			self::remember( $pending['run_id'], self::CONFIRMED );
		}

		$files = Stager::status();

		if ( null !== $files && $files['run_id'] !== $run_id ) {
			Stager::SWAPPED === $files['status'] ? Stager::confirm() : Stager::abort();
		}

		$import = Importer::pending();
		if ( null !== $import && $import['run_id'] !== $run_id ) {
			Importer::confirm();
		}
	}

	/**
	 * Confirms: the set-aside tables and files are deleted.
	 */
	public static function confirm(): void {
		$run_id = self::pending()['run_id'] ?? '';

		Stager::confirm();
		Importer::confirm();
		self::remember( $run_id, self::CONFIRMED );
	}

	/**
	 * Undoes: the previous tables and files return.
	 *
	 * @throws \UnexpectedValueException When there is nothing to undo.
	 */
	public static function rollback(): void {
		$files  = Stager::pending();
		$tables = Importer::pending();

		if ( null === $files && null === $tables ) {
			throw new \UnexpectedValueException( 'There is no migration to undo.' );
		}

		$run_id = self::pending()['run_id'] ?? '';

		if ( null !== $files ) {
			Stager::rollback();
		}

		if ( null !== $tables ) {
			Importer::rollback();
		}

		self::remember( $run_id, self::ROLLED_BACK );
	}

	/**
	 * Discards an unfinished run.
	 *
	 * @param string $run_id Run ID.
	 */
	public static function abort( string $run_id ): void {
		try {
			Stager::abort( $run_id );
		} finally {
			Importer::abort( $run_id );
		}
	}

	/**
	 * Migration into this site waiting for confirmation.
	 *
	 * @return array{run_id: string, source: string, finished: int}|null
	 */
	public static function pending(): ?array {
		$tables = Importer::pending();
		$files  = Stager::pending();

		if ( null !== $tables ) {
			return array(
				'run_id'   => $tables['run_id'],
				'source'   => $tables['source'],
				'finished' => $tables['finished'],
			);
		}

		return $files;
	}
}
