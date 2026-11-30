<?php
/**
 * Tests of file batches.
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Tests\Migration;

use PHPUnit\Framework\TestCase;
use WM\Warp\Migration\FileRun;

/**
 * Batches end with whole files, so the next ones can go in parallel.
 */
final class FileBatchTest extends TestCase {

	private const BUDGET = 1000;

	/**
	 * File state with one job.
	 *
	 * @return array<string, mixed>
	 */
	private static function files(): array {
		return array( 'jobs' => array( array( 'group' => 'uploads' ) ) );
	}

	/**
	 * Batches of a queue one after another, as one connection sends them.
	 *
	 * @param list<array{0: int, 1: string, 2: int}> $queue Queue.
	 * @return list<string> Parts and the offset after each batch.
	 */
	private static function sequence( array $queue ): array {
		$method = new \ReflectionMethod( FileRun::class, 'batch' );
		$qi     = 0;
		$qoff   = 0;
		$out    = array();
		$length = count( $queue );

		while ( $qi < $length ) {
			$batch = $method->invokeArgs( null, array( self::files(), $queue, &$qi, &$qoff, self::BUDGET, false ) );
			$out[] = count( $batch['parts'] ) . ':' . $batch['bytes'] . ':' . $qoff;
		}

		return $out;
	}

	/**
	 * A small file that does not fit waits for the next batch instead of being split.
	 */
	public function test_small_files_are_not_split(): void {
		$queue = array(
			array( 0, 'a.jpg', 400 ),
			array( 0, 'b.jpg', 400 ),
			array( 0, 'c.jpg', 400 ),
		);

		self::assertSame( array( '2:800:0', '1:400:0' ), self::sequence( $queue ) );
	}

	/**
	 * A file larger than a batch goes in parts, then the batch goes on with whole files.
	 */
	public function test_large_file_goes_in_parts(): void {
		$queue = array(
			array( 0, 'big.bin', 2500 ),
			array( 0, 'a.jpg', 300 ),
			array( 0, 'b.jpg', 300 ),
		);

		self::assertSame( array( '1:1000:1000', '1:1000:2000', '2:800:0', '1:300:0' ), self::sequence( $queue ) );
	}

	/**
	 * A wave is made of batches of whole files; none when the next file needs parts.
	 */
	public function test_wave(): void {
		// Sides that answer with what they got (the wave itself sends nothing).
		$side  = static fn( string $route, array $data, string $payload, bool $deflate ): array => array(
			'data'    => $data + array(
				'route'   => $route,
				'deflate' => $deflate,
			),
			'payload' => $payload,
		);
		$many  = static fn( array $calls ): array => array_map(
			static fn( array $call ): array => $side( $call['action'], $call['data'], $call['payload'], $call['deflate'] ),
			array_values( $calls )
		);
		$run   = new FileRun( $side, $side, $many, $many, 3, 100000, 'run', 'example.com', 'Linux' );
		$wave  = new \ReflectionMethod( FileRun::class, 'wave' );
		$queue = array();

		for ( $i = 0; $i < 10; $i++ ) {
			$queue[] = array( 0, "f$i.jpg", 300 );
		}

		$qi      = 0;
		$batches = $wave->invokeArgs( $run, array( self::files(), $queue, &$qi, self::BUDGET ) );

		self::assertSame( array( 900, 900, 900 ), array_column( $batches, 'bytes' ) );
		self::assertSame( 9, $qi );

		$big = array( array( 0, 'big.bin', 5000 ) );
		$qi  = 0;

		self::assertSame( array(), $wave->invokeArgs( $run, array( self::files(), $big, &$qi, self::BUDGET ) ) );
		self::assertSame( 0, $qi );
	}
}
