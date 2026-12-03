<?php
/**
 * Tests for history entries and saved form fields.
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Tests\Migration;

use PHPUnit\Framework\TestCase;
use WM\Warp\Migration\History;
use WM\Warp\Sites\SavedSettings;

/**
 * An entry of the history from the state of a run; fields of saved settings without page fields.
 */
final class HistoryEntryTest extends TestCase {

	/**
	 * The entry has what the history table shows, the size of rows and files together.
	 */
	public function test_entry_from_state(): void {
		$entry = History::from_state(
			array(
				'id'         => 'abc',
				'direction'  => 'pull',
				'connection' => 'c1',
				'host'       => 'warpa.local',
				'started'    => 100,
				'finished'   => 160,
				'status'     => 'failed',
				'database'   => true,
				'bytes'      => 1000,
				'files'      => array(
					'jobs' => array(
						array( 'group' => 'uploads' ),
						array( 'group' => 'plugins' ),
						array( 'group' => 'plugins' ),
					),
					'sent' => 500,
				),
				'error'      => array( 'message' => 'Broken.' ),
				'user'       => 'admin',
				'saved'      => 's1',
				'secret'     => 'never in the history',
			)
		);

		self::assertSame(
			array(
				'id'         => 'abc',
				'direction'  => 'pull',
				'connection' => 'c1',
				'host'       => 'warpa.local',
				'started'    => 100,
				'finished'   => 160,
				'status'     => 'failed',
				'database'   => true,
				'files'      => array( 'uploads', 'plugins' ),
				'bytes'      => 1500,
				'user'       => 'admin',
				'error'      => 'Broken.',
				'saved'      => 's1',
			),
			$entry
		);
	}

	/**
	 * Fields of the page (site, direction, token) and odd names are not saved; values become text.
	 */
	public function test_clean_fields(): void {
		self::assertSame(
			array(
				array( 'database', '1' ),
				array( 'skip[]', 'spam' ),
				array( 'find[]', 'a' ),
				array( 'mode', '5' ),
			),
			SavedSettings::clean_fields(
				array(
					array( 'database', '1' ),
					array( 'connection', 'c1' ),
					array( 'direction', 'push' ),
					array( 'token', 'x' ),
					array( 'skip[]', 'spam' ),
					array( 'find[]', 'a' ),
					array( 'Bad Name', 'x' ),
					array( 'a[b]', 'x' ),
					array( 'mode', 5 ),
					array( 'only-name' ),
					'not a pair',
				)
			)
		);
	}
}
