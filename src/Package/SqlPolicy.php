<?php
/**
 * Which statements of an SQL file Warp accepts.
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Package;

/**
 * Sorts the statements of an SQL file (6.3). Nothing from the file is executed as it is: tables are
 * created from CREATE TABLE (under Warp's own name), rows are read from INSERT, the rest is either
 * harmless (SET, LOCK TABLES, comments…) and skipped, or refused with the statement named.
 * Pure logic without WordPress calls.
 */
final class SqlPolicy {

	public const IGNORE    = 'ignore';
	public const CHARSET   = 'charset';
	public const TIME_ZONE = 'time_zone';
	public const CREATE    = 'create';
	public const DROP      = 'drop';
	public const ALTER     = 'alter';
	public const INSERT    = 'insert';
	public const REFUSE    = 'refuse';

	private const IDENT = '(?:`(?:[^`]|``)+`|[A-Za-z0-9_$]+)';

	/**
	 * Sorts a statement.
	 *
	 * @param string[] $words First words of the statement in upper case (SqlLexer).
	 * @phpstan-param list<string> $words
	 * @param string   $text  Text of the statement.
	 * @return array{action: string, table: string, tables: list<string>, columns: list<string>|null, value: string}
	 */
	public static function classify( array $words, string $text ): array {
		$first  = $words[0] ?? '';
		$second = $words[1] ?? '';
		$result = array(
			'action'  => self::REFUSE,
			'table'   => '',
			'tables'  => array(),
			'columns' => null,
			'value'   => '',
		);

		if ( 'SET' === $first ) {
			if ( 1 === preg_match( '/^SET\s+(?:NAMES|CHARACTER\s+SET|CHARSET)\s+[\'"`]?([A-Za-z0-9_]+)/i', $text, $match ) ) {
				return array(
					'action' => self::CHARSET,
					'value'  => strtolower( $match[1] ),
				) + $result;
			}

			// Time zone of TIMESTAMP values in the file (mysqldump, Adminer and phpMyAdmin write UTC).
			// SET TIME_ZONE=@OLD_TIME_ZONE at the end of mysqldump has no quotes and is skipped.
			if ( 1 === preg_match( '/(?:^SET\s+|,\s*)(?:SESSION\s+|@@(?:SESSION\.)?)?TIME_ZONE\s*=\s*[\'"]([^\'"]*)[\'"]/i', $text, $match ) ) {
				return array(
					'action' => self::TIME_ZONE,
					'value'  => $match[1],
				) + $result;
			}

			return array( 'action' => self::IGNORE ) + $result;
		}

		if ( in_array( $first, array( 'LOCK', 'UNLOCK', 'BEGIN', 'COMMIT', 'USE' ), true ) || ( 'START' === $first && 'TRANSACTION' === $second ) ) {
			return array( 'action' => self::IGNORE ) + $result;
		}

		if ( 'CREATE' === $first && in_array( $second, array( 'DATABASE', 'SCHEMA' ), true ) && ! str_contains( strtoupper( $text ), ' DIRECTORY' ) ) {
			return array( 'action' => self::IGNORE ) + $result;
		}

		if ( 'DROP' === $first && 'VIEW' === $second ) {
			return array( 'action' => self::IGNORE ) + $result;
		}

		if ( 'DROP' === $first && 'TABLE' === $second ) {
			$list = (string) preg_replace( '/^DROP\s+TABLE\s+(IF\s+EXISTS\s+)?/i', '', $text );
			$list = (string) preg_replace( '/\s+(RESTRICT|CASCADE)\s*$/i', '', $list );

			return array(
				'action' => self::DROP,
				'tables' => self::names( $list ),
			) + $result;
		}

		if ( 'CREATE' === $first && 'TABLE' === $second ) {
			$pattern = '/^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?(' . self::IDENT . '(?:\s*\.\s*' . self::IDENT . ')?)\s*\(/i';

			if ( 1 !== preg_match( $pattern, $text, $match ) || 1 === preg_match( '/\b(DATA|INDEX)\s+DIRECTORY\b/i', $text ) ) {
				return $result;
			}

			return array(
				'action' => self::CREATE,
				'table'  => self::name( $match[1] ),
			) + $result;
		}

		if ( 'ALTER' === $first && 'TABLE' === $second ) {
			$pattern = '/^ALTER\s+TABLE\s+(' . self::IDENT . '(?:\s*\.\s*' . self::IDENT . ')?)\s+(.+)$/is';

			if ( 1 !== preg_match( $pattern, $text, $match ) ) {
				return $result;
			}

			return array(
				'action' => self::ALTER,
				'table'  => self::name( $match[1] ),
				'value'  => trim( $match[2] ),
			) + $result;
		}

		if ( in_array( $first, array( 'INSERT', 'REPLACE' ), true ) ) {
			$pattern = '/^(?:INSERT|REPLACE)\s+(?:(?:LOW_PRIORITY|DELAYED|HIGH_PRIORITY|IGNORE)\s+)*(?:INTO\s+)?(' . self::IDENT . '(?:\s*\.\s*' . self::IDENT . ')?)\s*(?:\((.*)\)\s*)?VALUES?$/is';

			if ( 1 !== preg_match( $pattern, $text, $match ) ) {
				return $result;
			}

			return array(
				'action'  => self::INSERT,
				'table'   => self::name( $match[1] ),
				'columns' => isset( $match[2] ) && '' !== trim( $match[2] ) ? self::names( $match[2] ) : null,
			) + $result;
		}

		return $result;
	}

	/**
	 * Splits the changes of an ALTER TABLE statement and sorts them.
	 *
	 * @param string $specs Text after the table name.
	 * @return array{apply: list<string>, foreign_keys: list<string>, refused: string}
	 */
	public static function alter_specs( string $specs ): array {
		$apply        = array();
		$foreign_keys = array();

		foreach ( self::split( $specs ) as $spec ) {
			$upper = strtoupper( (string) preg_replace( '/\s+/', ' ', $spec ) );

			if ( in_array( $upper, array( 'DISABLE KEYS', 'ENABLE KEYS' ), true ) ) {
				continue;
			}

			if ( 1 === preg_match( '/^(RENAME|DISCARD|IMPORT|CONVERT|EXCHANGE|REMOVE PARTITIONING)\b/', $upper ) || 1 === preg_match( '/\b(DATA|INDEX) DIRECTORY\b/', $upper ) ) {
				return array(
					'apply'        => array(),
					'foreign_keys' => array(),
					'refused'      => $spec,
				);
			}

			if ( 1 === preg_match( '/^ADD\s+((?:CONSTRAINT\s+(' . self::IDENT . ')?\s*)?FOREIGN\s+KEY\b.*)$/is', $spec, $match ) ) {
				$clause         = trim( $match[1] );
				$foreign_keys[] = str_starts_with( strtoupper( $clause ), 'CONSTRAINT' ) && '' !== ( $match[2] ?? '' )
					? $clause
					: 'CONSTRAINT `fk_' . ( count( $foreign_keys ) + 1 ) . '_' . substr( md5( $clause ), 0, 8 ) . '` ' . (string) preg_replace( '/^CONSTRAINT\s+/i', '', $clause );
				continue;
			}

			$apply[] = $spec;
		}

		return array(
			'apply'        => $apply,
			'foreign_keys' => $foreign_keys,
			'refused'      => '',
		);
	}

	/**
	 * Splits a list at commas outside parentheses and quotes.
	 *
	 * @param string $text List.
	 * @return list<string>
	 */
	public static function split( string $text ): array {
		$parts   = array();
		$current = '';
		$depth   = 0;
		$quote   = '';
		$length  = strlen( $text );

		for ( $i = 0; $i < $length; $i++ ) {
			$char = $text[ $i ];

			if ( '' !== $quote ) {
				$current .= $char;

				if ( '\\' === $char && '`' !== $quote && $i + 1 < $length ) {
					$current .= $text[ ++$i ];
				} elseif ( $char === $quote ) {
					$quote = '';
				}
				continue;
			}

			if ( "'" === $char || '"' === $char || '`' === $char ) {
				$quote = $char;
			} elseif ( '(' === $char ) {
				++$depth;
			} elseif ( ')' === $char ) {
				--$depth;
			} elseif ( ',' === $char && 0 === $depth ) {
				$parts[] = trim( $current );
				$current = '';
				continue;
			}

			$current .= $char;
		}

		$parts[] = trim( $current );

		return array_values( array_filter( $parts, static fn( string $part ): bool => '' !== $part ) );
	}

	/**
	 * Names in a list of identifiers.
	 *
	 * @param string $text List.
	 * @return list<string>
	 */
	public static function names( string $text ): array {
		return array_map( array( self::class, 'name' ), self::split( $text ) );
	}

	/**
	 * Name of an identifier: without quotes and without the database ("db"."table" → table).
	 *
	 * @param string $ident Identifier.
	 */
	public static function name( string $ident ): string {
		$ident = trim( $ident );

		if ( 1 === preg_match( '/(' . self::IDENT . ')\s*$/', $ident, $match ) ) {
			$ident = $match[1];
		}

		if ( str_starts_with( $ident, '`' ) && str_ends_with( $ident, '`' ) && strlen( $ident ) >= 2 ) {
			return str_replace( '``', '`', substr( $ident, 1, -1 ) );
		}

		return $ident;
	}

	/**
	 * Repairs a known damage of CREATE TABLE written by phpMyAdmin 5.2 from MariaDB: the default of a
	 * binary column x'00…' (or a bit column b'0…') comes out as DEFAULT x AS `00…`, which is not valid SQL.
	 *
	 * @param string $text CREATE TABLE statement.
	 */
	public static function repair_create( string $text ): string {
		$text = (string) preg_replace( '/\bDEFAULT\s+([xX])\s+AS\s+`([0-9A-Fa-f]*)`/', "DEFAULT \$1'\$2'", $text );

		return (string) preg_replace( '/\bDEFAULT\s+([bB])\s+AS\s+`([01]*)`/', "DEFAULT \$1'\$2'", $text );
	}

	/**
	 * Short beginning of a statement for a message.
	 *
	 * @param string $text Statement.
	 */
	public static function excerpt( string $text ): string {
		$text = trim( (string) preg_replace( '/\s+/', ' ', $text ) );

		return mb_strlen( $text ) > 80 ? mb_substr( $text, 0, 77 ) . '…' : $text;
	}
}
