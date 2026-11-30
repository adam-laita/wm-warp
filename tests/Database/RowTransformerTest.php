<?php
/**
 * Tests for row changes.
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Tests\Database;

use PHPUnit\Framework\TestCase;
use WM\Warp\Database\ReplaceRule;
use WM\Warp\Database\Replacer;
use WM\Warp\Database\RowTransformer;
use WM\Warp\Database\TableInfo;

/**
 * Text columns only, NULL untouched, table prefix in keys.
 */
final class RowTransformerTest extends TestCase {

	/**
	 * Table with a text, a binary and a number column.
	 *
	 * @param string $name Table name.
	 * @param string $key  Name of the text column.
	 */
	private static function table( string $name, string $key = 'meta_key' ): TableInfo {
		return new TableInfo(
			$name,
			'',
			array(
				array(
					'name'      => $key,
					'kind'      => TableInfo::TEXT,
					'generated' => false,
				),
				array(
					'name'      => 'data',
					'kind'      => TableInfo::BINARY,
					'generated' => false,
				),
				array(
					'name'      => 'n',
					'kind'      => TableInfo::OTHER,
					'generated' => false,
				),
				array(
					'name'      => 'g',
					'kind'      => TableInfo::TEXT,
					'generated' => true,
				),
			),
			array(),
			0,
			0
		);
	}

	/**
	 * Binary data and NULL stay as they are, text is replaced.
	 */
	public function test_binary_untouched(): void {
		$transformer = new RowTransformer( new Replacer( array( new ReplaceRule( 'a.cz', 'bb.cz' ) ) ), self::table( 'wp_t' ), 'wp_', 'wp_' );
		$rows        = $transformer->apply( array( array( 'x a.cz', 'bin a.cz', 'a.cz' ), array( null, null, null ) ) );

		self::assertSame( array( array( 'x bb.cz', 'bin a.cz', 'a.cz' ), array( null, null, null ) ), $rows );
	}

	/**
	 * Keys with the table prefix follow the prefix of the target.
	 */
	public function test_prefix(): void {
		$none = new Replacer( array() );

		$usermeta = new RowTransformer( $none, self::table( 'wp_usermeta' ), 'wp_', 'wb_' );
		self::assertSame(
			array( array( 'wb_capabilities', null, '1' ), array( 'nickname', null, '1' ) ),
			$usermeta->apply( array( array( 'wp_capabilities', null, '1' ), array( 'nickname', null, '1' ) ) )
		);

		$options = new RowTransformer( $none, self::table( 'wp_options', 'option_name' ), 'wp_', 'wb_' );
		self::assertSame(
			array( array( 'wb_user_roles', null, '1' ), array( 'wp_other', null, '1' ) ),
			$options->apply( array( array( 'wp_user_roles', null, '1' ), array( 'wp_other', null, '1' ) ) )
		);

		self::assertTrue( ( new RowTransformer( $none, self::table( 'wp_usermeta' ), 'wp_', 'wp_' ) )->is_identity() );
	}

	/**
	 * A replaced value that would not fit its column keeps the original text and is counted.
	 */
	public function test_value_that_would_not_fit_is_kept(): void {
		$create = "CREATE TABLE `wp_q` (\n  `args` varchar(10) DEFAULT NULL,\n  `body` tinytext,\n  `n` int(11) NOT NULL\n) ENGINE=InnoDB";
		$table  = new TableInfo(
			'wp_q',
			$create,
			array(
				array(
					'name'      => 'args',
					'kind'      => TableInfo::TEXT,
					'generated' => false,
				),
				array(
					'name'      => 'body',
					'kind'      => TableInfo::TEXT,
					'generated' => false,
				),
				array(
					'name'      => 'n',
					'kind'      => TableInfo::OTHER,
					'generated' => false,
				),
			),
			array(),
			0,
			0
		);

		$transformer = new RowTransformer( new Replacer( array( new ReplaceRule( 'a.cz', 'longer.cz' ) ) ), $table, 'wp_', 'wp_' );
		$rows        = $transformer->apply(
			array(
				array( 'žž a.cz', 'a.cz', '1' ),
				array( 'x/a.cz/y', 'a.cz', '2' ),
				array( 'x/a.cz/yy', str_repeat( 'é', 125 ) . 'a.cz', '3' ),
			)
		);

		// "žž longer.cz" has 12 characters (14 bytes): over 10. 125 × "é" is 250 bytes: over 255 with longer.cz.
		self::assertSame(
			array(
				array( 'žž a.cz', 'longer.cz', '1' ),
				array( 'x/a.cz/y', 'longer.cz', '2' ),
				array( 'x/a.cz/yy', str_repeat( 'é', 125 ) . 'a.cz', '3' ),
			),
			$rows
		);
		self::assertSame(
			array(
				'args' => 3,
				'body' => 1,
			),
			$transformer->kept()
		);
	}

	/**
	 * Column limits from CREATE TABLE: characters for VARCHAR and CHAR, bytes for TEXT types, none for LONGTEXT.
	 */
	public function test_limits(): void {
		$create = "CREATE TABLE `t` (\n  `a` varchar(191) NOT NULL,\n  `b` char(2) DEFAULT NULL,\n  `c` text,\n  `d` mediumtext,\n  `e` longtext,\n  `f` tinytext,\n  `g``h` varchar(5),\n  `i` enum('x','y'),\n  KEY `a` (`a`)\n)";

		self::assertSame(
			array(
				'a'   => array( 191, true ),
				'b'   => array( 2, true ),
				'c'   => array( 65535, false ),
				'd'   => array( 16777215, false ),
				'f'   => array( 255, false ),
				'g`h' => array( 5, true ),
			),
			RowTransformer::limits( $create )
		);
	}
}
