<?php
/**
 * Tests of BuilderCache.
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Tests\Support;

use PHPUnit\Framework\TestCase;
use WM\Warp\Support\BuilderCache;

/**
 * Generated CSS files of a page builder are deleted, nothing else.
 */
final class BuilderCacheTest extends TestCase {

	/**
	 * Files directly in the folder go; a subfolder and its files stay.
	 */
	public function test_deletes_only_files_in_the_folder(): void {
		// phpcs:disable WordPress.WP.AlternativeFunctions -- Temporary files of the test.
		$dir = sys_get_temp_dir() . '/wm-warp-builder-' . bin2hex( random_bytes( 4 ) );
		mkdir( $dir . '/keep', 0777, true );
		file_put_contents( $dir . '/post-1.css', 'a' );
		file_put_contents( $dir . '/global.css', 'b' );
		file_put_contents( $dir . '/keep/x.css', 'c' );

		$this->assertSame( 2, BuilderCache::delete_files( $dir ) );
		$this->assertFileDoesNotExist( $dir . '/post-1.css' );
		$this->assertFileDoesNotExist( $dir . '/global.css' );
		$this->assertFileExists( $dir . '/keep/x.css' );

		unlink( $dir . '/keep/x.css' );
		rmdir( $dir . '/keep' );
		rmdir( $dir );
		// phpcs:enable
	}

	/**
	 * A site without the builder has no folder: nothing happens.
	 */
	public function test_missing_folder_is_not_an_error(): void {
		$this->assertSame( 0, BuilderCache::delete_files( sys_get_temp_dir() . '/wm-warp-none-' . bin2hex( random_bytes( 4 ) ) ) );
	}
}
