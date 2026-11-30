<?php
/**
 * Tests of SqlLexer.
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Tests\Package;

use PHPUnit\Framework\TestCase;
use WM\Warp\Package\SqlLexer;

/**
 * Reading SQL dumps statement by statement.
 */
final class SqlLexerTest extends TestCase {

	/**
	 * Lexer over a text.
	 *
	 * @param string $sql SQL.
	 */
	private static function lexer( string $sql ): SqlLexer {
		$handle = fopen( 'php://memory', 'w+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Test stream.
		self::assertIsResource( $handle );
		fwrite( $handle, $sql ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Test stream.
		rewind( $handle );

		return new SqlLexer( $handle );
	}

	/**
	 * All statements with their rows.
	 *
	 * @param SqlLexer $lexer Lexer.
	 * @return list<array{text: string, kind: string, rows: list<list<string|null>>}>
	 */
	private static function read_all( SqlLexer $lexer ): array {
		$all = array();

		while ( true ) {
			$statement = $lexer->statement();
			if ( null === $statement ) {
				break;
			}

			$rows = array();
			while ( $lexer->in_values() ) {
				$row = $lexer->tuple();
				if ( null !== $row ) {
					$rows[] = $row;
				}
			}
			$all[] = array(
				'text' => $statement['text'],
				'kind' => $statement['kind'],
				'rows' => $rows,
			);
		}

		return $all;
	}

	/**
	 * Mysqldump style.
	 */
	public function test_mysqldump_style(): void {
		$sql = "-- MySQL dump 10.13\n/*!40101 SET NAMES utf8mb4 */;\n\nDROP TABLE IF EXISTS `wp_options`;\n"
			. "CREATE TABLE `wp_options` (\n  `option_id` bigint unsigned NOT NULL AUTO_INCREMENT,\n  `option_name` varchar(191) NOT NULL DEFAULT '' COMMENT 'a;b',\n  PRIMARY KEY (`option_id`)\n) ENGINE=InnoDB;\n"
			. "LOCK TABLES `wp_options` WRITE;\n/*!40000 ALTER TABLE `wp_options` DISABLE KEYS */;\n"
			. "INSERT INTO `wp_options` VALUES (1,'siteurl','http://a.local'),(2,'it\\'s','line\\nbreak'),(3,NULL,'');\n"
			. "UNLOCK TABLES;\n";

		$all = self::read_all( self::lexer( $sql ) );

		self::assertSame( 'SET NAMES utf8mb4', $all[0]['text'] );
		self::assertSame( 'DROP TABLE IF EXISTS `wp_options`', $all[1]['text'] );
		self::assertStringContainsString( "COMMENT 'a;b'", $all[2]['text'] );
		self::assertStringStartsWith( 'CREATE TABLE `wp_options` (', $all[2]['text'] );
		self::assertSame( SqlLexer::INSERT, $all[5]['kind'] );
		self::assertSame( 'INSERT INTO `wp_options` VALUES', $all[5]['text'] );
		self::assertSame(
			array(
				array( '1', 'siteurl', 'http://a.local' ),
				array( '2', "it's", "line\nbreak" ),
				array( '3', null, '' ),
			),
			$all[5]['rows']
		);
		self::assertSame( 'UNLOCK TABLES', $all[6]['text'] );
		self::assertCount( 7, $all );
	}

	/**
	 * Values.
	 */
	public function test_values(): void {
		$sql = "INSERT INTO t (a,b,c,d,e,f,g,h) VALUES\n(0x00FF41, X'4142', _binary 'a\\0b', b'101', -1.5e3, 'x''y', TRUE, \"dq\\\"s\"),\n(_utf8mb4'č', 0b11, '\\\\%', 'a\\Zb', +7, .5, FALSE, '');";

		$all = self::read_all( self::lexer( $sql ) );

		self::assertSame( 'INSERT INTO t (a,b,c,d,e,f,g,h) VALUES', $all[0]['text'] );
		self::assertSame( array( "\x00\xffA", 'AB', "a\0b", '5', '-1.5e3', "x'y", '1', 'dq"s' ), $all[0]['rows'][0] );
		self::assertSame( array( 'č', '3', '\\%', "a\x1ab", '+7', '.5', '0', '' ), $all[0]['rows'][1] );
	}

	/**
	 * UNHEX of Adminer: bytes from hexadecimal, other uses refused.
	 */
	public function test_unhex(): void {
		$all = self::read_all( self::lexer( "INSERT INTO t VALUES\n(UNHEX('00FFFF41'),\t'AE'),\n(unhex ( 'abc' ), UNHEX(''));" ) );

		self::assertSame( array( "\x00\xff\xffA", 'AE' ), $all[0]['rows'][0] );
		self::assertSame( array( "\x0a\xbc", '' ), $all[0]['rows'][1] );

		foreach ( array( "UNHEX('zz')", 'UNHEX(0x41)', "UNHEX('41', 1)", 'UNHEX' ) as $value ) {
			try {
				self::read_all( self::lexer( "INSERT INTO t VALUES ($value);" ) );
				self::fail( "Accepted $value" );
			} catch ( \UnexpectedValueException $error ) {
				self::assertStringContainsString( 'UNHEX', $error->getMessage() );
			}
		}
	}

	/**
	 * Long bit value.
	 */
	public function test_long_bit_value(): void {
		$all = self::read_all( self::lexer( "INSERT INTO t VALUES (b'" . str_repeat( '1', 64 ) . "');" ) );

		self::assertSame( '18446744073709551615', $all[0]['rows'][0][0] );
	}

	/**
	 * Resume inside insert.
	 */
	public function test_resume_inside_insert(): void {
		$lexer = self::lexer( "INSERT INTO t VALUES (1,'a'),(2,'b'),(3,'c');\nSELECT 1;" );
		$lexer->statement();
		self::assertSame( array( '1', 'a' ), $lexer->tuple() );
		$offset = $lexer->offset();

		$lexer->resume( $offset, true );
		self::assertSame( array( '2', 'b' ), $lexer->tuple() );
		self::assertSame( array( '3', 'c' ), $lexer->tuple() );
		self::assertFalse( $lexer->in_values() );
		self::assertNull( $lexer->tuple() );

		$next = $lexer->statement();
		self::assertNotNull( $next );
		self::assertSame( 'SELECT 1', $next['text'] );
	}

	/**
	 * Unread rows are skipped.
	 */
	public function test_unread_rows_are_skipped(): void {
		$lexer = self::lexer( "INSERT INTO t VALUES (1),(2);\nINSERT INTO u VALUES (3);" );
		$lexer->statement();
		$second = $lexer->statement();

		self::assertNotNull( $second );
		self::assertSame( 'INSERT INTO u VALUES', $second['text'] );
		self::assertSame( array( '3' ), $lexer->tuple() );
	}

	/**
	 * Comments and words.
	 */
	public function test_comments_and_words(): void {
		$all = self::read_all( self::lexer( "# hash\n/* block ; */\n-- line ;\nCREATE /* x */ TABLE `a` (`id` int) ;\n--\nDELIMITER ;;" ) );

		self::assertSame( 'CREATE   TABLE `a` (`id` int)', $all[0]['text'] );
		self::assertSame( 'DELIMITER', $all[1]['text'] );
	}

	/**
	 * Statement words.
	 */
	public function test_statement_words(): void {
		$lexer     = self::lexer( '/*!50001 CREATE ALGORITHM=UNDEFINED */ /*!50001 VIEW `v` AS select 1 */;' );
		$statement = $lexer->statement();

		self::assertNotNull( $statement );
		self::assertSame( array( 'CREATE', 'ALGORITHM', 'UNDEFINED', 'VIEW', 'AS', 'SELECT' ), array_slice( $statement['words'], 0, 6 ) );
	}

	/**
	 * Function in row is refused.
	 */
	public function test_function_in_row_is_refused(): void {
		$lexer = self::lexer( 'INSERT INTO t VALUES (NOW());' );
		$lexer->statement();

		$this->expectException( \UnexpectedValueException::class );
		$lexer->tuple();
	}

	/**
	 * On duplicate key is refused.
	 */
	public function test_on_duplicate_key_is_refused(): void {
		$lexer = self::lexer( 'INSERT INTO t VALUES (1) ON DUPLICATE KEY UPDATE a=1;' );
		$lexer->statement();

		$this->expectException( \UnexpectedValueException::class );
		$lexer->tuple();
	}

	/**
	 * Unterminated string.
	 */
	public function test_unterminated_string(): void {
		$lexer = self::lexer( "INSERT INTO t VALUES ('abc" );
		$lexer->statement();

		$this->expectException( \UnexpectedValueException::class );
		$lexer->tuple();
	}

	/**
	 * Big string across blocks.
	 */
	public function test_big_string_across_blocks(): void {
		$big = str_repeat( "ab'c\\", 600000 );
		$sql = "INSERT INTO t VALUES ('" . addcslashes( $big, "'\\" ) . "', 2);";
		$all = self::read_all( self::lexer( $sql ) );

		self::assertSame( $big, $all[0]['rows'][0][0] );
		self::assertSame( '2', $all[0]['rows'][0][1] );
	}
}
