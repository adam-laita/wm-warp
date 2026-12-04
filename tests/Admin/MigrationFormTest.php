<?php
/**
 * Tests for the choices of the migration form.
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Tests\Admin;

use PHPUnit\Framework\TestCase;
use WM\Warp\Admin\MigrationForm;
use WM\Warp\Database\DbOptions;
use WM\Warp\Database\Schema;

/**
 * The browser and WP-CLI start a migration from the same fields: as sent, or as saved settings keep them.
 */
final class MigrationFormTest extends TestCase {

	/**
	 * Pairs of saved settings become fields; names ending with [] become lists in their order.
	 */
	public function test_input_of_saved_fields(): void {
		$input = MigrationForm::input_of(
			array(
				array( 'database', '1' ),
				array( 'mode', 'selected' ),
				array( 'tables[]', 'wp_posts' ),
				array( 'tables[]', 'wp_postmeta' ),
				array( 'find[]', 'old' ),
			)
		);

		$this->assertSame(
			array(
				'database' => '1',
				'mode'     => 'selected',
				'tables'   => array( 'wp_posts', 'wp_postmeta' ),
				'find'     => array( 'old' ),
			),
			$input
		);
	}

	/**
	 * Saved settings run from WP-CLI give the same choices as the form.
	 */
	public function test_choices_from_saved_fields(): void {
		$form = MigrationForm::from_input(
			MigrationForm::input_of(
				array(
					array( 'database', '1' ),
					array( 'mode', 'selected' ),
					array( 'tables[]', 'wp_posts' ),
					array( 'protocol', '1' ),
					array( 'find[]', 'Old Name' ),
					array( 'replace[]', 'New Name' ),
					array( 'find[]', '' ),
					array( 'replace[]', 'ignored' ),
					array( 'find[]', '/item-(\d+)/' ),
					array( 'replace[]', 'thing-$1' ),
					array( 'case[]', '0' ),
					array( 'regex[]', '2' ),
					array( 'skip[]', 'transients' ),
					array( 'skip[]', 'unknown' ),
					array( 'skip_logs', '1' ),
					array( 'guid', '1' ),
					array( 'keep_env', '1' ),
					array( 'files_plugins', '1' ),
					array( 'plugins_mode', 'selected' ),
					array( 'plugins_items[]', 'akismet' ),
					array( 'plugins_excludes', ".git\nnode_modules" ),
					array( 'plugins_markdown', 'all' ),
				)
			)
		);

		$this->assertTrue( $form->database );
		$this->assertSame( Schema::MODE_SELECTED, $form->mode );
		$this->assertSame( array( 'wp_posts' ), $form->selected );
		$this->assertTrue( $form->protocol );

		$this->assertCount( 2, $form->custom );
		$this->assertSame( 'Old Name', $form->custom[0]->find );
		$this->assertTrue( $form->custom[0]->case_sensitive );
		$this->assertFalse( $form->custom[0]->regex );
		$this->assertSame( '/item-(\d+)/', $form->custom[1]->find );
		$this->assertTrue( $form->custom[1]->regex );

		$this->assertSame( array( DbOptions::TRANSIENTS, DbOptions::LOGS ), $form->options->filters );
		$this->assertTrue( $form->options->guid );
		$this->assertTrue( $form->options->keep_env );
		$this->assertFalse( $form->options->protect );
		$this->assertFalse( $form->options->keep_users );

		$this->assertCount( 1, $form->files );
		$this->assertSame( 'plugins', $form->files[0]['group'] );
		$this->assertSame( 'selected', $form->files[0]['mode'] );
		$this->assertSame( array( 'akismet' ), $form->files[0]['selected'] );
		$this->assertSame( array( '*.md', '.git', 'node_modules' ), $form->files[0]['excludes'] );
	}

	/**
	 * Without fields: no database, no files; unknown choices fall back to the defaults of the form.
	 */
	public function test_defaults(): void {
		$form = MigrationForm::from_input(
			array(
				'mode'          => 'everything',
				'files_themes'  => '1',
				'themes_mode'   => 'bogus',
				'files_uploads' => '1',
			)
		);

		$this->assertFalse( $form->database );
		$this->assertSame( Schema::MODE_PREFIX, $form->mode );
		$this->assertFalse( $form->options->guid );
		$this->assertSame( 'uploads', $form->files[0]['group'] );
		$this->assertSame( 'sync', $form->files[0]['mode'] );
		$this->assertSame( 'themes', $form->files[1]['group'] );
		$this->assertSame( 'active', $form->files[1]['mode'] );
	}

	/**
	 * Chosen tables without a table, an invalid regular expression and a missing date are refused.
	 *
	 * @param array<string, string|list<string>> $input Fields.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'invalid_inputs' )]
	public function test_invalid_input( array $input ): void {
		$this->expectException( \RuntimeException::class );

		MigrationForm::from_input( $input );
	}

	/**
	 * Invalid fields.
	 *
	 * @return array<string, array{0: array<string, string|list<string>>}>
	 */
	public static function invalid_inputs(): array {
		return array(
			'no table'      => array(
				array(
					'database' => '1',
					'mode'     => 'selected',
				),
			),
			'invalid regex' => array(
				array(
					'find'    => array( '/(unclosed/' ),
					'replace' => array( 'x' ),
					'regex'   => array( '0' ),
				),
			),
			'no date'       => array(
				array(
					'files_uploads' => '1',
					'uploads_mode'  => 'since',
				),
			),
			'no extensions' => array(
				array(
					'files_uploads' => '1',
					'uploads_only'  => 'custom',
				),
			),
		);
	}
}
