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
 * Whether backups may be stored next to the WordPress folder.
 */
final class BackupsTest extends TestCase {

	/**
	 * Next to the public folder: allowed.
	 */
	public function test_outside_public_folder(): void {
		self::assertTrue( Backups::is_private( '/home/site', '/home/site/www', '' ) );
		self::assertTrue( Backups::is_private( 'C:/Sites/a/app', 'C:\\Sites\\a\\app\\public', '' ) );
	}

	/**
	 * WordPress in a subfolder of the site, or a subdomain in a folder of the main domain: the parent is public.
	 */
	public function test_inside_public_folder(): void {
		self::assertFalse( Backups::is_private( '/home/site/www', '/home/site/www', '' ) );
		self::assertFalse( Backups::is_private( '/home/site/www/domains', '/home/site/www', '' ) );
		self::assertFalse( Backups::is_private( 'c:/sites/a/app/public', 'C:/Sites/a/app/public/', '' ) );
	}

	/**
	 * Unknown public folder or the root of the disk: not allowed.
	 */
	public function test_unknown(): void {
		self::assertFalse( Backups::is_private( '/home/site', '', '' ) );
		self::assertFalse( Backups::is_private( '/', '/var/www', '' ) );
	}

	/**
	 * Open_basedir must include the folder.
	 */
	public function test_open_basedir(): void {
		self::assertTrue( Backups::is_private( '/home/site', '/home/site/www', '/tmp' . PATH_SEPARATOR . '/home/site' ) );
		self::assertFalse( Backups::is_private( '/home/site', '/home/site/www', '/home/site/www' . PATH_SEPARATOR . '/tmp' ) );
		self::assertFalse( Backups::is_private( '/home/site', '/home/site/www', '/home/sitex' ) );
	}

	/**
	 * Backup IDs.
	 */
	public function test_ids(): void {
		self::assertTrue( Backups::is_id( str_repeat( 'a0', 16 ) ) );
		self::assertFalse( Backups::is_id( '../' . str_repeat( 'a', 29 ) ) );
		self::assertFalse( Backups::is_id( str_repeat( 'A', 32 ) ) );
	}
}
