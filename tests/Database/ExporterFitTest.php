<?php
/**
 * Tests of the size of a chunk of rows.
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Tests\Database;

use PHPUnit\Framework\TestCase;
use WM\Warp\Database\Exporter;

/**
 * A chunk keeps only the rows that fit into the budget, so a smaller budget after HTTP 413 gives a smaller request.
 */
final class ExporterFitTest extends TestCase {

	/**
	 * Rows of 1 KB each (1 024 bytes + 4 per value).
	 *
	 * @param int $count Number of rows.
	 * @return list<list<string|null>>
	 */
	private static function rows( int $count ): array {
		return array_fill( 0, $count, array( str_repeat( 'x', 1024 ) ) );
	}

	/**
	 * Rows within the budget all stay.
	 */
	public function test_keeps_rows_within_budget(): void {
		$this->assertSame( array( 10, 10 * 1028 ), Exporter::fit( self::rows( 10 ), 64 * 1024 ) );
	}

	/**
	 * Rows over the budget are left for the next chunk.
	 */
	public function test_cuts_rows_over_budget(): void {
		$this->assertSame( array( 3, 3 * 1028 ), Exporter::fit( self::rows( 4096 ), 4000 ) );
	}

	/**
	 * One row larger than the budget still moves.
	 */
	public function test_keeps_one_large_row(): void {
		$this->assertSame( array( 1, 1028 ), Exporter::fit( self::rows( 5 ), 100 ) );
	}

	/**
	 * NULL counts as one byte; no rows give nothing.
	 */
	public function test_counts_null_and_empty(): void {
		$this->assertSame( array( 2, 2 ), Exporter::fit( array( array( null ), array( null ) ), 100 ) );
		$this->assertSame( array( 0, 0 ), Exporter::fit( array(), 100 ) );
	}
}
