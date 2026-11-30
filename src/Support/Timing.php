<?php
/**
 * Where the time of a migration goes: sums per route for the result log.
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Support;

/**
 * Collects durations of requests within one PHP request; the runner keeps the sums in its state.
 *
 * Keys are "http:<route>" (request to the other site) and "local:<route>" (the same work on this site).
 * Values: n (count), ms (whole call), sent and received (bytes on the wire), boot and work (ms on the
 * other site: WordPress start before the route, then the route itself; from the Server-Timing header).
 * Network and waiting = ms - boot - work.
 */
final class Timing {

	/**
	 * Name of the response header with the durations on the other site.
	 */
	public const HEADER = 'Server-Timing';

	/**
	 * Sums since the last drain().
	 *
	 * @var array<string, array<string, int>>
	 */
	private static array $sums = array();

	/**
	 * Adds one call.
	 *
	 * @param string             $key    Key, e.g. "http:files/write".
	 * @param array<string, int> $values Values to add (ms, sent, received, boot, work).
	 */
	public static function add( string $key, array $values ): void {
		self::$sums[ $key ] = self::sum( self::$sums[ $key ] ?? array(), array( 'n' => 1 ) + $values );
	}

	/**
	 * Returns the sums and starts again.
	 *
	 * @return array<string, array<string, int>>
	 */
	public static function drain(): array {
		$sums       = self::$sums;
		self::$sums = array();

		return $sums;
	}

	/**
	 * Adds sums to sums kept earlier.
	 *
	 * @param mixed                             $kept  Earlier sums (from a saved state).
	 * @param array<string, array<string, int>> $added New sums.
	 * @return array<string, array<string, int>>
	 */
	public static function merge( mixed $kept, array $added ): array {
		$merged = array();

		foreach ( is_array( $kept ) ? $kept : array() as $key => $values ) {
			if ( is_string( $key ) && is_array( $values ) ) {
				$merged[ $key ] = self::sum( array(), $values );
			}
		}

		foreach ( $added as $key => $values ) {
			$merged[ $key ] = self::sum( $merged[ $key ] ?? array(), $values );
		}

		ksort( $merged );

		return $merged;
	}

	/**
	 * Value of the Server-Timing header.
	 *
	 * @param float $boot Seconds before the route started.
	 * @param float $work Seconds of the route.
	 */
	public static function header( float $boot, float $work ): string {
		return sprintf( 'boot;dur=%d, work;dur=%d', (int) round( max( 0.0, $boot ) * 1000 ), (int) round( max( 0.0, $work ) * 1000 ) );
	}

	/**
	 * Durations from a Server-Timing header.
	 *
	 * @param string $header Header value.
	 * @return array<string, int> boot and work in ms (missing ones are left out).
	 */
	public static function parse( string $header ): array {
		$found = array();

		foreach ( array( 'boot', 'work' ) as $name ) {
			if ( 1 === preg_match( '/(?:^|,)\s*' . $name . ';dur=(\d+)/', $header, $match ) ) {
				$found[ $name ] = (int) $match[1];
			}
		}

		return $found;
	}

	/**
	 * Adds integer values key by key.
	 *
	 * @param array<mixed> $sum    Sum so far.
	 * @param array<mixed> $values Values to add.
	 * @return array<string, int>
	 */
	private static function sum( array $sum, array $values ): array {
		$result = array();

		foreach ( $sum + $values as $name => $unused ) {
			unset( $unused );
			if ( is_string( $name ) ) {
				$result[ $name ] = ( is_int( $sum[ $name ] ?? null ) ? $sum[ $name ] : 0 ) + ( is_int( $values[ $name ] ?? null ) ? $values[ $name ] : 0 );
			}
		}

		return $result;
	}
}
