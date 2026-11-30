<?php
/**
 * Tests of SqlPolicy.
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Tests\Package;

use PHPUnit\Framework\TestCase;
use WM\Warp\Package\SqlPolicy;

/**
 * Which statements of an SQL file are accepted.
 */
final class SqlPolicyTest extends TestCase {

	/**
	 * Sorts a statement given as text.
	 *
	 * @param string $text Statement.
	 * @return array{action: string, table: string, tables: list<string>, columns: list<string>|null, value: string}
	 */
	private static function classify( string $text ): array {
		preg_match_all( '/[A-Za-z_][A-Za-z0-9_$]*/', $text, $words );

		return SqlPolicy::classify( array_map( 'strtoupper', $words[0] ), $text );
	}

	/**
	 * Harmless statements are ignored.
	 */
	public function test_harmless_statements_are_ignored(): void {
		foreach ( array( 'SET @OLD_UNIQUE_CHECKS=@@UNIQUE_CHECKS, UNIQUE_CHECKS=0', 'LOCK TABLES `wp_posts` WRITE', 'UNLOCK TABLES', 'START TRANSACTION', 'COMMIT', 'USE `db`', 'CREATE DATABASE IF NOT EXISTS `db`', 'DROP VIEW IF EXISTS `v`' ) as $text ) {
			self::assertSame( SqlPolicy::IGNORE, self::classify( $text )['action'], $text );
		}
	}

	/**
	 * Charset.
	 */
	public function test_charset(): void {
		self::assertSame( array( SqlPolicy::CHARSET, 'utf8mb4' ), array_values( array_intersect_key( self::classify( 'SET NAMES utf8mb4' ), array_flip( array( 'action', 'value' ) ) ) ) );
		self::assertSame( 'latin1', self::classify( "SET NAMES 'latin1' COLLATE latin1_swedish_ci" )['value'] );
	}

	/**
	 * Damaged binary defaults of phpMyAdmin are repaired, other text stays.
	 */
	public function test_repair_create(): void {
		$damaged = "CREATE TABLE `t` (\n  `IP` binary(16) NOT NULL DEFAULT x AS `00000000000000000000000000000000`,\n  `f` bit(2) NOT NULL DEFAULT b AS `01`,\n  `c` varchar(2) NOT NULL DEFAULT 'x'\n)";

		self::assertSame(
			"CREATE TABLE `t` (\n  `IP` binary(16) NOT NULL DEFAULT x'00000000000000000000000000000000',\n  `f` bit(2) NOT NULL DEFAULT b'01',\n  `c` varchar(2) NOT NULL DEFAULT 'x'\n)",
			SqlPolicy::repair_create( $damaged )
		);

		$valid = "CREATE TABLE `t` (`IP` binary(16) NOT NULL DEFAULT x'00', `g` int AS (`a` + 1))";
		self::assertSame( $valid, SqlPolicy::repair_create( $valid ) );
	}

	/**
	 * Time zone of the values.
	 */
	public function test_time_zone(): void {
		foreach ( array( "SET time_zone = '+00:00'", "SET TIME_ZONE='+00:00'", 'SET SESSION time_zone = "+00:00"', "SET @@session.time_zone='+00:00'", "SET sql_mode = '', time_zone = '+00:00'" ) as $text ) {
			$sorted = self::classify( $text );
			self::assertSame( array( SqlPolicy::TIME_ZONE, '+00:00' ), array( $sorted['action'], $sorted['value'] ), $text );
		}

		foreach ( array( 'SET @OLD_TIME_ZONE=@@TIME_ZONE', 'SET TIME_ZONE=@OLD_TIME_ZONE' ) as $text ) {
			self::assertSame( SqlPolicy::IGNORE, self::classify( $text )['action'], $text );
		}
	}

	/**
	 * Tables.
	 */
	public function test_tables(): void {
		self::assertSame( array( 'wp_a', 'wp b' ), self::classify( 'DROP TABLE IF EXISTS `wp_a`, `wp b`' )['tables'] );

		$create = self::classify( "CREATE TABLE IF NOT EXISTS `db`.`wp_posts` (\n`ID` int\n)" );
		self::assertSame( SqlPolicy::CREATE, $create['action'] );
		self::assertSame( 'wp_posts', $create['table'] );

		self::assertSame( 'wp_x', self::classify( 'CREATE TABLE wp_x (id int)' )['table'] );
	}

	/**
	 * Dangerous create is refused.
	 */
	public function test_dangerous_create_is_refused(): void {
		foreach ( array( 'CREATE TABLE `a` LIKE `b`', 'CREATE TEMPORARY TABLE `a` (id int)', "CREATE TABLE `a` (id int) DATA DIRECTORY='/tmp'", 'CREATE TABLE `a` AS SELECT * FROM `wp_users`' ) as $text ) {
			self::assertSame( SqlPolicy::REFUSE, self::classify( $text )['action'], $text );
		}
	}

	/**
	 * Other statements are refused.
	 */
	public function test_other_statements_are_refused(): void {
		foreach ( array( 'DROP DATABASE `db`', "GRANT ALL ON *.* TO 'x'@'%'", "CREATE USER 'x'", 'CREATE TRIGGER t BEFORE INSERT ON a FOR EACH ROW SET @x = 1', "LOAD DATA INFILE '/etc/passwd' INTO TABLE a", "SELECT * INTO OUTFILE '/tmp/x' FROM a", 'UPDATE wp_options SET option_value = 1', 'DELETE FROM wp_users', 'TRUNCATE TABLE wp_posts', 'DELIMITER', 'CREATE PROCEDURE p() BEGIN END', 'CREATE ALGORITHM=UNDEFINED VIEW v AS SELECT 1' ) as $text ) {
			self::assertSame( SqlPolicy::REFUSE, self::classify( $text )['action'], $text );
		}
	}

	/**
	 * Insert.
	 */
	public function test_insert(): void {
		$plain = self::classify( 'INSERT INTO `wp_options` VALUES' );
		self::assertSame( SqlPolicy::INSERT, $plain['action'] );
		self::assertSame( 'wp_options', $plain['table'] );
		self::assertNull( $plain['columns'] );

		$listed = self::classify( 'INSERT IGNORE INTO `wp_options` (`option_id`, `option_name`) VALUES' );
		self::assertSame( array( 'option_id', 'option_name' ), $listed['columns'] );

		self::assertSame( 'wp_x', self::classify( 'REPLACE wp_x VALUE' )['table'] );
		self::assertSame( SqlPolicy::REFUSE, self::classify( 'INSERT INTO a SELECT * FROM b VALUES' )['action'] );
	}

	/**
	 * Alter.
	 */
	public function test_alter(): void {
		$alter = self::classify( "ALTER TABLE `wp_posts`\n  ADD PRIMARY KEY (`ID`),\n  ADD KEY `post_name` (`post_name`(191))" );
		self::assertSame( SqlPolicy::ALTER, $alter['action'] );
		self::assertSame( 'wp_posts', $alter['table'] );

		$specs = SqlPolicy::alter_specs( $alter['value'] );
		self::assertSame( array( 'ADD PRIMARY KEY (`ID`)', 'ADD KEY `post_name` (`post_name`(191))' ), $specs['apply'] );

		$keys = SqlPolicy::alter_specs( 'ADD CONSTRAINT `fk_a` FOREIGN KEY (`a`) REFERENCES `b` (`id`) ON DELETE CASCADE, DISABLE KEYS' );
		self::assertSame( array(), $keys['apply'] );
		self::assertSame( array( 'CONSTRAINT `fk_a` FOREIGN KEY (`a`) REFERENCES `b` (`id`) ON DELETE CASCADE' ), $keys['foreign_keys'] );

		$unnamed = SqlPolicy::alter_specs( 'ADD FOREIGN KEY (`a`) REFERENCES `b` (`id`)' );
		self::assertStringStartsWith( 'CONSTRAINT `fk_1_', $unnamed['foreign_keys'][0] );
		self::assertStringEndsWith( '` FOREIGN KEY (`a`) REFERENCES `b` (`id`)', $unnamed['foreign_keys'][0] );

		self::assertSame( 'RENAME TO `x`', SqlPolicy::alter_specs( 'RENAME TO `x`' )['refused'] );
	}

	/**
	 * Split respects quotes and parentheses.
	 */
	public function test_split_respects_quotes_and_parentheses(): void {
		self::assertSame( array( '`a,b`', "'c,d'", 'KEY (x, y)' ), SqlPolicy::split( "`a,b`, 'c,d', KEY (x, y)" ) );
	}
}
