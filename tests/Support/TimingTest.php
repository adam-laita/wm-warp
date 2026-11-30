<?php
/**
 * Tests for durations of a migration.
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Tests\Support;

use PHPUnit\Framework\TestCase;
use WM\Warp\Support\Timing;

/**
 * Sums per route and the Server-Timing header.
 */
final class TimingTest extends TestCase {

	/**
	 * Calls are summed per key and drain() starts again.
	 */
	public function test_add_and_drain(): void {
		Timing::drain();
		Timing::add(
			'http:files/write',
			array(
				'ms'   => 100,
				'sent' => 10,
			)
		);
		Timing::add(
			'http:files/write',
			array(
				'ms'   => 50,
				'boot' => 20,
			)
		);
		Timing::add( 'local:files/read', array( 'ms' => 7 ) );

		self::assertSame(
			array(
				'http:files/write' => array(
					'n'    => 2,
					'ms'   => 150,
					'sent' => 10,
					'boot' => 20,
				),
				'local:files/read' => array(
					'n'  => 1,
					'ms' => 7,
				),
			),
			Timing::drain()
		);
		self::assertSame( array(), Timing::drain() );
	}

	/**
	 * Sums from a saved state are added to new ones; invalid saved values are dropped.
	 */
	public function test_merge(): void {
		$merged = Timing::merge(
			array(
				'local:files/read' => array(
					'n'  => 1,
					'ms' => 5,
				),
				5                  => 'bad',
			),
			array(
				'local:files/read' => array(
					'n'  => 2,
					'ms' => 9,
				),
				'http:db/import'   => array(
					'n'  => 1,
					'ms' => 3,
				),
			)
		);

		self::assertSame(
			array(
				'http:db/import'   => array(
					'n'  => 1,
					'ms' => 3,
				),
				'local:files/read' => array(
					'n'  => 3,
					'ms' => 14,
				),
			),
			$merged
		);
		self::assertSame( array(), Timing::merge( null, array() ) );
	}

	/**
	 * The header carries whole milliseconds and is read back.
	 */
	public function test_header_round_trip(): void {
		$header = Timing::header( 0.2504, 1.5 );

		self::assertSame( 'boot;dur=250, work;dur=1500', $header );
		self::assertSame(
			array(
				'boot' => 250,
				'work' => 1500,
			),
			Timing::parse( $header )
		);
		self::assertSame( array(), Timing::parse( '' ) );
		self::assertSame( array( 'work' => 3 ), Timing::parse( 'cdn;dur=9, work;dur=3' ) );
	}
}
