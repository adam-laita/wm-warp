<?php
/**
 * Text of an SQL dump.
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Backup;

use WM\Warp\Database\TableInfo;

/**
 * Builds the statements of a database backup (9.3): plain SQL that any tool imports (phpMyAdmin,
 * mysql, WP-CLI, Import of Warp). Pure functions without WordPress, so they can be unit tested.
 *
 * Strings are escaped as mysqldump does (backslash escapes; the file does not use NO_BACKSLASH_ESCAPES),
 * binary values are hexadecimal literals, so every byte survives.
 */
final class SqlDump {

	/**
	 * Largest INSERT statement in bytes; well below the usual max_allowed_packet (16 MB and more).
	 */
	public const STATEMENT_BYTES = 1048576;

	/**
	 * Start of the file.
	 *
	 * @param array<string, string> $about   Lines "label => value" for the comment, e.g. Site, Created.
	 * @param string                $charset Character set of the connection the rows were read with.
	 */
	public static function header( array $about, string $charset ): string {
		$lines = array( '-- WM Warp database backup' );

		foreach ( $about as $label => $value ) {
			$lines[] = '-- ' . $label . ': ' . str_replace( array( "\r", "\n" ), ' ', $value );
		}

		$charset = 1 === preg_match( '/^[A-Za-z0-9_]+$/', $charset ) ? $charset : 'utf8mb4';

		return implode( "\n", $lines ) . "\n\n"
			. 'SET NAMES ' . $charset . ";\n"
			// TIMESTAMP values are read in UTC; the import converts them to its own time zone.
			. "SET time_zone = '+00:00';\n"
			. "SET foreign_key_checks = 0;\n"
			. "SET unique_checks = 0;\n"
			. "SET sql_mode = 'NO_AUTO_VALUE_ON_ZERO';\n\n";
	}

	/**
	 * End of the file.
	 */
	public static function footer(): string {
		return "SET foreign_key_checks = 1;\nSET unique_checks = 1;\n\n-- End of the backup\n";
	}

	/**
	 * Structure of a table: DROP TABLE and its CREATE TABLE.
	 *
	 * @param TableInfo $table Table.
	 */
	public static function structure( TableInfo $table ): string {
		return '--' . "\n" . '-- Table ' . self::ident( $table->name ) . "\n--\n\n"
			. 'DROP TABLE IF EXISTS ' . self::ident( $table->name ) . ";\n"
			. rtrim( $table->create, "; \n\r\t" ) . ";\n\n";
	}

	/**
	 * INSERT statements for rows, each at most STATEMENT_BYTES long (a single larger row gets its own).
	 *
	 * @param TableInfo               $table Table.
	 * @param list<list<string|null>> $rows  Rows with the values of the data columns, as read by Exporter.
	 */
	public static function inserts( TableInfo $table, array $rows ): string {
		if ( array() === $rows ) {
			return '';
		}

		$columns = $table->data_columns();
		$start   = 'INSERT INTO ' . self::ident( $table->name ) . ' (' . implode( ', ', array_map( static fn( array $column ): string => self::ident( $column['name'] ), $columns ) ) . ') VALUES' . "\n";
		$result  = '';
		$current = '';

		foreach ( $rows as $row ) {
			$values = array();
			foreach ( $columns as $index => $column ) {
				$values[] = self::value( $column['kind'], $row[ $index ] ?? null );
			}
			$tuple = '(' . implode( ',', $values ) . ')';

			if ( '' !== $current && strlen( $current ) + strlen( $tuple ) > self::STATEMENT_BYTES ) {
				$result .= $current . ";\n";
				$current = '';
			}

			$current .= ( '' === $current ? $start : ",\n" ) . $tuple;
		}

		return $result . $current . ";\n";
	}

	/**
	 * One value as an SQL literal.
	 *
	 * @param string      $kind  Kind of the column (TableInfo).
	 * @param string|null $value Value as the database returned it.
	 */
	public static function value( string $kind, ?string $value ): string {
		if ( null === $value ) {
			return 'NULL';
		}

		if ( TableInfo::BINARY === $kind ) {
			return '' === $value ? "''" : '0x' . bin2hex( $value );
		}

		// BIT columns are read as decimal numbers (CAST … AS UNSIGNED).
		if ( TableInfo::BIT === $kind && 1 === preg_match( '/^\d+$/', $value ) ) {
			return $value;
		}

		return "'" . self::escape( $value ) . "'";
	}

	/**
	 * Escapes a string for a quoted literal, as mysqldump does.
	 *
	 * @param string $value Value.
	 */
	public static function escape( string $value ): string {
		return strtr(
			$value,
			array(
				'\\'   => '\\\\',
				"\0"   => '\\0',
				"\n"   => '\\n',
				"\r"   => '\\r',
				"'"    => "\\'",
				'"'    => '\\"',
				"\x1a" => '\\Z',
			)
		);
	}

	/**
	 * Quoted identifier.
	 *
	 * @param string $name Table or column name.
	 */
	public static function ident( string $name ): string {
		return '`' . str_replace( '`', '``', $name ) . '`';
	}
}
