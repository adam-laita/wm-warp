<?php
/**
 * Tests for the options of the database part of a migration.
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Tests\Database;

use PHPUnit\Framework\TestCase;
use WM\Warp\Database\DbOptions;
use WM\Warp\Database\ReplaceRule;
use WM\Warp\Database\Replacer;
use WM\Warp\Database\RowTransformer;
use WM\Warp\Database\TableInfo;

/**
 * Row filters as SQL conditions, kept users, GUID.
 */
final class DbOptionsTest extends TestCase {

	/**
	 * Without filters nothing is left out; unknown tables are never filtered.
	 */
	public function test_no_conditions(): void {
		self::assertSame( array(), DbOptions::conditions( 'wp_options', 'wp_', array() ) );
		self::assertSame( array(), DbOptions::conditions( 'wp_fluentform_posts', 'wp_', DbOptions::FILTERS ) );
		self::assertSame( array(), DbOptions::conditions( 'other_posts', 'wp_', DbOptions::FILTERS ) );
	}

	/**
	 * Transients in options and in the network options of a multisite.
	 */
	public function test_transients(): void {
		self::assertSame(
			array(
				"`option_name` NOT LIKE '|_transient|_%' ESCAPE '|'",
				"`option_name` NOT LIKE '|_site|_transient|_%' ESCAPE '|'",
			),
			DbOptions::conditions( 'wp_options', 'wp_', array( DbOptions::TRANSIENTS ) )
		);
		self::assertSame( array( "`meta_key` NOT LIKE '|_site|_transient|_%' ESCAPE '|'" ), DbOptions::conditions( 'wp_sitemeta', 'wp_', array( DbOptions::TRANSIENTS ) ) );
		self::assertSame( array(), DbOptions::conditions( 'wp_2_sitemeta', 'wp_', array( DbOptions::TRANSIENTS ) ) );
	}

	/**
	 * Posts and their metadata of a site of a multisite refer to the posts table of the same site.
	 */
	public function test_posts_and_meta(): void {
		$filters = array( DbOptions::REVISIONS, DbOptions::TRASH, DbOptions::OEMBED );
		$posts   = "`post_type` IN ('revision', 'oembed_cache') OR `post_status` IN ('trash', 'auto-draft')";

		self::assertSame( array( 'NOT (' . $posts . ')' ), DbOptions::conditions( 'wp_3_posts', 'wp_', $filters ) );
		self::assertSame(
			array(
				"`meta_key` NOT LIKE '|_oembed|_%' ESCAPE '|'",
				'`post_id` NOT IN (SELECT `ID` FROM `wp_3_posts` WHERE ' . $posts . ')',
			),
			DbOptions::conditions( 'wp_3_postmeta', 'wp_', $filters )
		);
		self::assertSame( array( "NOT (`post_type` IN ('revision'))" ), DbOptions::conditions( 'wp_posts', 'wp_', array( DbOptions::REVISIONS ) ) );
	}

	/**
	 * Spam comments with their metadata; the related table can be renamed (temporary tables of an import).
	 */
	public function test_spam_with_resolver(): void {
		self::assertSame( array( "`comment_approved` <> 'spam'" ), DbOptions::conditions( 'wp_comments', 'wp_', array( DbOptions::SPAM ) ) );
		self::assertSame(
			array( "`comment_id` NOT IN (SELECT `comment_ID` FROM `tmp_comments` WHERE `comment_approved` = 'spam')" ),
			DbOptions::conditions( 'wp_commentmeta', 'wp_', array( DbOptions::SPAM ), static fn( string $name ): string => 'wp_comments' === $name ? 'tmp_comments' : $name )
		);
		// The comments are not imported: their metadata cannot be matched and stay.
		self::assertSame( array(), DbOptions::conditions( 'wp_commentmeta', 'wp_', array( DbOptions::SPAM ), static fn( string $name ): string => 'wp_comments' === $name ? '' : $name ) );
	}

	/**
	 * Metadata are deleted before the rows they refer to.
	 */
	public function test_delete_order(): void {
		self::assertSame(
			array( 'wp_postmeta', 'wp_commentmeta', 'wp_options', 'wp_posts', 'wp_comments' ),
			DbOptions::delete_order( array( 'wp_posts', 'wp_users', 'wp_postmeta', 'wp_options', 'wp_comments', 'wp_commentmeta' ), 'wp_' )
		);
	}

	/**
	 * Kept users leave out only the users tables of the base prefix.
	 */
	public function test_keep_users(): void {
		$names = array( 'wp_posts', 'wp_users', 'wp_usermeta', 'wp_2_users' );

		self::assertSame( $names, ( new DbOptions() )->tables( $names, 'wp_' ) );
		self::assertSame( array( 'wp_posts', 'wp_2_users' ), ( new DbOptions( array(), true, false, true ) )->tables( $names, 'wp_' ) );
	}

	/**
	 * Stored options come back the same; unknown filters and missing values fall back safely.
	 */
	public function test_round_trip(): void {
		$options = new DbOptions( DbOptions::clean( array( DbOptions::TRASH, 'x', DbOptions::SPAM ) ), false, true, true );

		self::assertSame( array( DbOptions::SPAM, DbOptions::TRASH ), $options->filters );
		self::assertEquals( $options, DbOptions::from_array( $options->to_array() ) );

		$fallback = DbOptions::from_array( array( 'filters' => array( 'nonsense' ) ) );
		self::assertSame( array(), $fallback->filters );
		self::assertTrue( $fallback->guid );
		self::assertFalse( $fallback->keep_plugins );
		self::assertFalse( $fallback->keep_users );
	}

	/**
	 * With the GUID option off, the guid column of posts keeps the old address; other columns change.
	 */
	public function test_guid_kept(): void {
		$column = static fn( string $name ): array => array(
			'name'      => $name,
			'kind'      => TableInfo::TEXT,
			'generated' => false,
		);
		$posts  = new TableInfo( 'wp_posts', '', array( $column( 'guid' ), $column( 'post_content' ) ), array(), 0, 0 );
		$rules  = new Replacer( array( new ReplaceRule( '//a.cz', '//b.cz' ) ) );
		$row    = array( array( 'https://a.cz/?p=1', 'https://a.cz/x' ) );

		self::assertSame( array( array( 'https://b.cz/?p=1', 'https://b.cz/x' ) ), ( new RowTransformer( $rules, $posts, 'wp_', 'wp_' ) )->apply( $row ) );
		self::assertSame( array( array( 'https://a.cz/?p=1', 'https://b.cz/x' ) ), ( new RowTransformer( $rules, $posts, 'wp_', 'wp_', false ) )->apply( $row ) );
	}
}
