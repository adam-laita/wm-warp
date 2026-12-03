<?php
/**
 * Tests of the content changed on the target.
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Tests\Database;

use PHPUnit\Framework\TestCase;
use WM\Warp\Database\ContentChanges;

/**
 * ContentChanges: time of the last migration, counts and cleaning of the answer of the other site.
 */
final class ContentChangesTest extends TestCase {

	/**
	 * Entry of the history.
	 *
	 * @param string $direction Direction.
	 * @param string $status    Status.
	 * @param bool   $database  Whether the database was migrated.
	 * @param int    $finished  Time.
	 * @return array{direction: string, status: string, database: bool, finished: int}
	 */
	private static function entry( string $direction, string $status, bool $database, int $finished ): array {
		return array(
			'direction' => $direction,
			'status'    => $status,
			'database'  => $database,
			'finished'  => $finished,
		);
	}

	/**
	 * The newest finished migration of the database counts, in either direction.
	 */
	public function test_last_sync_skips_failed_undone_and_files_only(): void {
		$entries = array(
			self::entry( 'push', 'failed', true, 500 ),
			self::entry( 'push', 'rolled_back', true, 400 ),
			self::entry( 'pull', 'confirmed', false, 300 ),
			self::entry( 'pull', 'done', true, 200 ),
			self::entry( 'push', 'confirmed', true, 100 ),
		);

		$this->assertSame( 200, ContentChanges::last_sync( $entries ) );
		$this->assertSame( 0, ContentChanges::last_sync( array_slice( $entries, 0, 3 ) ) );
		$this->assertSame( 0, ContentChanges::last_sync( array() ) );
	}

	/**
	 * Rows of the query become counts by type, the biggest first.
	 */
	public function test_counts_by_type(): void {
		$rows = array(
			array(
				'post_type' => 'post',
				'added'     => '1',
				'count'     => '1',
			),
			array(
				'post_type' => 'page',
				'added'     => '0',
				'count'     => '2',
			),
			array(
				'post_type' => 'page',
				'added'     => '1',
				'count'     => '1',
			),
			array( 'post_type' => null ),
		);

		$this->assertSame(
			array(
				array(
					'label'   => 'Pages',
					'changed' => 2,
					'added'   => 1,
				),
				array(
					'label'   => 'post',
					'changed' => 0,
					'added'   => 1,
				),
			),
			ContentChanges::counts( $rows, array( 'page' => 'Pages' ) )
		);
	}

	/**
	 * The answer of the other site is cleaned: totals counted, items limited, long titles shortened.
	 */
	public function test_summarize_cleans_the_answer(): void {
		$items = array_fill(
			0,
			8,
			array(
				'title'    => str_repeat( 'á', 100 ),
				'label'    => 'Pages',
				'modified' => '1700000000',
				'added'    => 'yes',
			)
		);

		$result = ContentChanges::summarize(
			1600000000,
			array(
				array(
					'label'   => 'Pages',
					'changed' => '3',
					'added'   => -2,
				),
				'junk',
			),
			$items,
			array( 'title' => 7 )
		);

		$this->assertSame( 1600000000, $result['since'] );
		$this->assertSame( 3, $result['total'] );
		$this->assertSame( 0, $result['types'][0]['added'] );
		$this->assertCount( ContentChanges::MAX_ITEMS, $result['items'] );
		$this->assertSame( 80, mb_strlen( $result['items'][0]['title'] ) );
		$this->assertSame( 1700000000, $result['items'][0]['modified'] );
		$this->assertFalse( $result['items'][0]['added'] );
		$this->assertNull( $result['last'] );
	}
}
