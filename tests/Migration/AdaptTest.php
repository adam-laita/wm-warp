<?php
/**
 * Tests of the chunk size.
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Tests\Migration;

use PHPUnit\Framework\TestCase;
use WM\Warp\Migration\Runner;

/**
 * Chunks grow until a request takes 3–8 s.
 */
final class AdaptTest extends TestCase {

	private const MB = 1024 * 1024;

	/**
	 * A site that needs 2 s to start WordPress still gets larger chunks.
	 */
	public function test_grows_below_three_seconds(): void {
		$this->assertSame( 2 * self::MB, Runner::adapt( self::MB, 2.4, 32 * self::MB ) );
	}

	/**
	 * Inside the target window the size stays.
	 */
	public function test_keeps_size_in_target_window(): void {
		$this->assertSame( 8 * self::MB, Runner::adapt( 8 * self::MB, 5.0, 32 * self::MB ) );
	}

	/**
	 * Slow chunks get smaller, never below the minimum.
	 */
	public function test_shrinks_when_slow(): void {
		$this->assertSame( 4 * self::MB, Runner::adapt( 8 * self::MB, 9.0, 32 * self::MB ) );
		$this->assertSame( 256 * 1024, Runner::adapt( 256 * 1024, 20.0, 32 * self::MB ) );
	}

	/**
	 * The limit of the other site wins.
	 */
	public function test_respects_maximum(): void {
		$this->assertSame( 4 * self::MB, Runner::adapt( 4 * self::MB, 0.5, 4 * self::MB ) );
	}

	/**
	 * 256 MB of PHP memory keep a chunk well below the limit (an import of 32 MB chunks failed on it).
	 */
	public function test_maximum_follows_memory_of_this_site(): void {
		$max = Runner::max_budget( Runner::IMPORT, self::limits( 256 * self::MB ) );

		$this->assertLessThanOrEqual( 11 * self::MB, $max );
		$this->assertGreaterThanOrEqual( 8 * self::MB, $max );
	}

	/**
	 * Pull and push take the smaller memory of both sites.
	 */
	public function test_maximum_takes_smaller_memory_of_both_sites(): void {
		$this->assertSame(
			Runner::max_budget( Runner::IMPORT, self::limits( 128 * self::MB ) ),
			Runner::max_budget( Runner::PULL, self::limits( 128 * self::MB ), self::limits( 1024 * self::MB ) )
		);
		$this->assertSame(
			Runner::max_budget( Runner::IMPORT, self::limits( 128 * self::MB ) ),
			Runner::max_budget( Runner::PUSH, self::limits( 1024 * self::MB ), self::limits( 128 * self::MB ) )
		);
	}

	/**
	 * Unlimited memory keeps the overall maximum; post_max_size of the target limits a push.
	 */
	public function test_maximum_without_memory_limit_and_post_size(): void {
		$this->assertSame( 32 * self::MB, Runner::max_budget( Runner::EXPORT, self::limits( -1 ) ) );
		$this->assertSame( (int) ( 8 * self::MB * 0.7 ), Runner::max_budget( Runner::PUSH, self::limits( -1 ), self::limits( -1, 8 * self::MB ) ) );
	}

	/**
	 * Environment with limits.
	 *
	 * @param int $memory memory_limit in bytes (-1 unlimited).
	 * @param int $post   post_max_size in bytes.
	 * @return array<string, mixed>
	 */
	private static function limits( int $memory, int $post = 0 ): array {
		return array(
			'limits' => array(
				'memory_limit'  => $memory,
				'post_max_size' => $post,
			),
		);
	}
}
