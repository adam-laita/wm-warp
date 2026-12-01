<?php
/**
 * Tests of SqlDump.
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Tests\Backup;

use PHPUnit\Framework\TestCase;
use WM\Warp\Backup\SqlDump;
use WM\Warp\Database\TableInfo;
use WM\Warp\Package\SqlLexer;

/**
 * Text of a database backup, read back by the SQL import of Warp.
 */
final class SqlDumpTest extends TestCase {

	/**
	 * Table with a text, a binary, a number and a BIT column; "gen" is generated and not written.
	 */
	private static function table(): TableInfo {
		return new TableInfo(
			'wp_te`st',
			"CREATE TABLE `wp_te``st` (\n  `id` int NOT NULL,\n  PRIMARY KEY (`id`)\n) ENGINE=InnoDB",
			array(
				array(
					'name'      => 'id',
					'kind'      => TableInfo::OTHER,
					'generated' => false,
				),
				array(
					'name'      => 'text',
					'kind'      => TableInfo::TEXT,
					'generated' => false,
				),
				array(
					'name'      => 'gen',
					'kind'      => TableInfo::TEXT,
					'generated' => true,
				),
				array(
					'name'      => 'data',
					'kind'      => TableInfo::BINARY,
					'generated' => false,
				),
				array(
					'name'      => 'flag',
					'kind'      => TableInfo::BIT,
					'generated' => false,
				),
			),
			array( 'id' ),
			2,
			100
		);
	}

	/**
	 * Statements of a text, with their rows.
	 *
	 * @param string $sql SQL.
	 * @return list<array{text: string, rows: list<list<string|null>>}>
	 */
	private static function read( string $sql ): array {
		$handle = fopen( 'php://memory', 'w+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Test stream.
		self::assertIsResource( $handle );
		fwrite( $handle, $sql ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Test stream.
		rewind( $handle );

		$lexer = new SqlLexer( $handle );
		$all   = array();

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
				'rows' => $rows,
			);
		}

		return $all;
	}

	/**
	 * Every byte of every value survives the round trip, NULL and empty values stay distinct.
	 */
	public function test_values_round_trip(): void {
		$text = "it's \"quoted\" \\ back\nslash\r\x00\x1a % _ č 🚀";
		$data = "\x00\xff\x27\x5c\x0a";
		$rows = array(
			array( '1', $text, $data, '1' ),
			array( '2', null, null, null ),
			array( '3', '', '', '0' ),
		);

		$all = self::read( SqlDump::inserts( self::table(), $rows ) );

		self::assertCount( 1, $all );
		self::assertSame( 'INSERT INTO `wp_te``st` (`id`, `text`, `data`, `flag`) VALUES', $all[0]['text'] );
		self::assertSame( $rows, $all[0]['rows'] );
	}

	/**
	 * Large inserts are split into statements of limited size.
	 */
	public function test_split(): void {
		$value = str_repeat( 'x', 300000 );
		$rows  = array();
		for ( $id = 1; $id <= 8; $id++ ) {
			$rows[] = array( (string) $id, $value, null, null );
		}

		$sql = SqlDump::inserts( self::table(), $rows );
		$all = self::read( $sql );

		self::assertGreaterThan( 1, count( $all ) );
		self::assertSame( $rows, array_merge( ...array_map( static fn( array $statement ): array => $statement['rows'], $all ) ) );

		foreach ( explode( ";\n", $sql ) as $statement ) {
			self::assertLessThanOrEqual( SqlDump::STATEMENT_BYTES, strlen( $statement ) );
		}
	}

	/**
	 * The whole file: header, structure, rows and footer, readable as statements.
	 */
	public function test_file(): void {
		$sql = SqlDump::header(
			array(
				'Site' => "https://a.local\n-- injected",
			),
			'utf8mb4'
		) . SqlDump::structure( self::table() ) . SqlDump::inserts( self::table(), array( array( '1', 'a', 'b', '0' ) ) ) . SqlDump::footer();

		$texts = array_map( static fn( array $statement ): string => $statement['text'], self::read( $sql ) );

		self::assertStringContainsString( '-- Site: https://a.local -- injected', $sql );
		self::assertContains( 'SET NAMES utf8mb4', $texts );
		self::assertContains( "SET time_zone = '+00:00'", $texts );
		self::assertContains( 'DROP TABLE IF EXISTS `wp_te``st`', $texts );
		self::assertContains( "CREATE TABLE `wp_te``st` (\n  `id` int NOT NULL,\n  PRIMARY KEY (`id`)\n) ENGINE=InnoDB", $texts );
		self::assertSame( '', SqlDump::inserts( self::table(), array() ) );
	}

	/**
	 * An unexpected character set falls back to utf8mb4.
	 */
	public function test_charset(): void {
		self::assertStringContainsString( "SET NAMES utf8mb4;\n", SqlDump::header( array(), 'utf8mb4; DROP' ) );
		self::assertStringContainsString( "SET NAMES latin1;\n", SqlDump::header( array(), 'latin1' ) );
	}
}
