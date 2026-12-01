<?php
/**
 * Tests of Backups.
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Tests\Backup;

use PHPUnit\Framework\TestCase;
use WM\Warp\Backup\Backups;

/**
 * Backup IDs.
 */
final class BackupsTest extends TestCase {

	/**
	 * Backup IDs.
	 */
	public function test_ids(): void {
		self::assertTrue( Backups::is_id( str_repeat( 'a0', 16 ) ) );
		self::assertFalse( Backups::is_id( '../' . str_repeat( 'a', 29 ) ) );
		self::assertFalse( Backups::is_id( str_repeat( 'A', 32 ) ) );
	}
}
