<?php
/**
 * Tests for the options of the migration commands.
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Tests\Cli;

use PHPUnit\Framework\TestCase;
use WM\Warp\Cli\Options;

/**
 * --exclude adds patterns to the exclusions of every chosen file group.
 */
final class OptionsTest extends TestCase {

	/**
	 * Patterns go after the exclusions of the form or the saved settings, only in chosen groups.
	 */
	public function test_excludes_in_chosen_groups(): void {
		$input = Options::excludes(
			array(
				'files_uploads'    => '1',
				'uploads_excludes' => "*.log\n",
				'files_plugins'    => '1',
				'plugins_excludes' => '',
				'themes_excludes'  => '.git',
			),
			array( 'exclude' => 'node_modules, *.zip' )
		);

		$this->assertSame( "*.log\nnode_modules\n*.zip", $input['uploads_excludes'] );
		$this->assertSame( "node_modules\n*.zip", $input['plugins_excludes'] );
		$this->assertSame( '.git', $input['themes_excludes'] );
	}

	/**
	 * Without --exclude the fields stay as they are.
	 */
	public function test_without_excludes(): void {
		$input = array( 'database' => '1' );

		$this->assertSame( $input, Options::excludes( $input, array() ) );
	}

	/**
	 * --exclude without any file group is an error, not a silent no-op.
	 */
	public function test_excludes_need_files(): void {
		$this->expectException( \InvalidArgumentException::class );
		Options::excludes( array( 'database' => '1' ), array( 'exclude' => '*.log' ) );
	}
}
