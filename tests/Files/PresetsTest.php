<?php
/**
 * Tests of the presets of media files.
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Tests\Files;

use PHPUnit\Framework\TestCase;
use WM\Warp\Files\Excludes;
use WM\Warp\Files\Presets;

/**
 * Presets: patterns of the presets, typed extensions and the size limit.
 */
final class PresetsTest extends TestCase {

	/**
	 * Exclusions of presets followed by the patterns of the user, as the form builds them.
	 *
	 * @param string[] $skip   Kinds to leave out.
	 * @phpstan-param list<string> $skip
	 * @param string   $only   Only kind.
	 * @param string   $custom Own extensions.
	 */
	private static function excludes( array $skip, string $only, string $custom = '' ): Excludes {
		return new Excludes( array_merge( Presets::patterns( $skip, $only, $custom ), array( '*cache*/' ) ) );
	}

	/**
	 * Leaving out kinds of files combines; other files and folders stay.
	 */
	public function test_skip_kinds(): void {
		$excludes = self::excludes( array( 'video', 'archives' ), '' );

		$this->assertTrue( $excludes->covers( '2024/05/clip.MP4' ) );
		$this->assertTrue( $excludes->covers( 'backups/site.sql' ) );
		$this->assertFalse( $excludes->covers( '2024/05/song.mp3' ) );
		$this->assertFalse( $excludes->covers( '2024/05/photo.jpg' ) );
		$this->assertFalse( $excludes->matches( '2024', true ) );
	}

	/**
	 * A whitelist lets through only its extensions, in any folder, and the user's exclusions still apply.
	 */
	public function test_only_images(): void {
		$excludes = self::excludes( array(), 'images' );

		$this->assertFalse( $excludes->covers( '2024/05/photo.JPG' ) );
		$this->assertFalse( $excludes->covers( 'logo.svg' ) );
		$this->assertFalse( $excludes->matches( '2024/05', true ) );
		$this->assertTrue( $excludes->covers( '2024/05/clip.mp4' ) );
		$this->assertTrue( $excludes->covers( 'fonts/font.woff2' ) );
		$this->assertTrue( $excludes->covers( 'readme' ) );
		$this->assertTrue( $excludes->covers( 'elementor-cache/thumb.jpg' ) );
	}

	/**
	 * Own extensions are cleaned; without a valid one nothing is limited.
	 */
	public function test_custom_extensions(): void {
		$this->assertSame( array( 'jpg', 'png', 'webp' ), Presets::extensions( 'JPG, .png *.webp; jpg ../x' ) );
		$this->assertSame( array(), Presets::patterns( array(), Presets::CUSTOM, '..., ;' ) );

		$excludes = self::excludes( array(), Presets::CUSTOM, 'pdf' );
		$this->assertFalse( $excludes->covers( 'docs/manual.pdf' ) );
		$this->assertTrue( $excludes->covers( 'docs/manual.docx' ) );
	}

	/**
	 * In a backup the patterns start in the WordPress folder: they limit only the media folder.
	 */
	public function test_patterns_from_a_base_folder(): void {
		$choice   = Presets::normalize(
			array(
				'skip' => array( 'video', Presets::BIG ),
				'only' => 'images',
				'mb'   => 0,
			)
		);
		$excludes = new Excludes( Presets::patterns_of( $choice, 'wp-content/uploads/' ) );

		$this->assertSame( 1, $choice['mb'] );
		$this->assertFalse( $excludes->matches( 'wp-content/uploads', true ) );
		$this->assertFalse( $excludes->matches( 'wp-content/uploads/2024/05', true ) );
		$this->assertFalse( $excludes->covers( 'wp-content/uploads/2024/05/photo.jpg' ) );
		$this->assertTrue( $excludes->covers( 'wp-content/uploads/2024/05/manual.pdf' ) );
		$this->assertTrue( $excludes->covers( 'wp-content/uploads/clip.mp4' ) );
		$this->assertFalse( $excludes->covers( 'wp-content/plugins/plugin/readme.txt' ) );
		$this->assertFalse( $excludes->covers( 'wp-config.php' ) );
	}

	/**
	 * A choice is cleaned: unknown kinds dropped, the size only with "big", own extensions only with "custom".
	 */
	public function test_normalize(): void {
		$choice = Presets::normalize(
			array(
				'skip'   => array( 'audio', 'evil' ),
				'only'   => 'svg',
				'custom' => 'exe',
				'mb'     => 20,
			)
		);

		$this->assertSame(
			array(
				'skip'   => array( 'audio' ),
				'only'   => 'svg',
				'custom' => '',
				'mb'     => 0,
			),
			$choice
		);
		$this->assertTrue( Presets::active( $choice ) );
		$this->assertFalse( Presets::active( Presets::normalize( array( 'only' => 'nothing' ) ) ) );
		$this->assertSame(
			20 * 1048576,
			Presets::max_bytes(
				Presets::normalize(
					array(
						'skip' => array( Presets::BIG ),
						'mb'   => 20,
					)
				)
			)
		);
	}

	/**
	 * Files over the limit are left out of a manifest; no limit keeps all.
	 */
	public function test_within_size(): void {
		$manifest = array(
			'small.jpg' => array( 100, 1 ),
			'exact.jpg' => array( 200, 1 ),
			'big.mp4'   => array( 201, 1 ),
		);

		$this->assertSame( array( 'small.jpg', 'exact.jpg' ), array_keys( Presets::within( $manifest, 200 ) ) );
		$this->assertSame( $manifest, Presets::within( $manifest, 0 ) );
	}
}
