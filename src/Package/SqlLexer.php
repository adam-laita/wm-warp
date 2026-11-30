<?php
/**
 * Reading an SQL file statement by statement.
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Package;

/**
 * Streams an SQL dump (mysqldump, phpMyAdmin, Adminer, WP-CLI and similar) without executing it.
 *
 * Every call of statement() reads the next statement: its text without comments (versioned comments such as
 * "/*!40101 SET NAMES utf8mb4 *\/" are unwrapped). For INSERT and REPLACE it stops after the VALUES
 * keyword, and tuple() then reads the rows one by one as the database would store them: strings
 * unescaped, numbers as written, hexadecimal and _binary literals as bytes, bit literals as decimal
 * numbers, NULL as null. Anything else in a row (a function, an expression) is refused. A row can be
 * read again later from its byte position (resume()), so a long INSERT can be split between steps.
 * Pure logic without WordPress calls.
 */
final class SqlLexer {

	public const INSERT = 'insert';
	public const OTHER  = 'other';

	private const BLOCK = 1048576;

	/**
	 * Longest statement other than INSERT (CREATE TABLE, ALTER TABLE…) that is read whole.
	 */
	private const MAX_TEXT = 4 * 1048576;

	/**
	 * Read bytes.
	 *
	 * @var string
	 */
	private string $buffer = '';

	/**
	 * File position of the first byte of the buffer.
	 *
	 * @var int
	 */
	private int $base = 0;

	/**
	 * Position in the buffer.
	 *
	 * @var int
	 */
	private int $pos = 0;

	/**
	 * Whether the end of the file was read.
	 *
	 * @var bool
	 */
	private bool $eof = false;

	/**
	 * Whether the rows of the current INSERT continue.
	 *
	 * @var bool
	 */
	private bool $in_values = false;

	/**
	 * Constructor.
	 *
	 * @param resource $handle File opened for reading.
	 */
	public function __construct( private $handle ) {}

	/**
	 * File position of the next byte.
	 */
	public function offset(): int {
		return $this->base + $this->pos;
	}

	/**
	 * Continues reading at a position.
	 *
	 * @param int  $offset    File position.
	 * @param bool $in_values Whether the position is the start of a row of an INSERT (from offset() after a row).
	 */
	public function resume( int $offset, bool $in_values = false ): void {
		fseek( $this->handle, $offset );
		$this->buffer    = '';
		$this->base      = $offset;
		$this->pos       = 0;
		$this->eof       = false;
		$this->in_values = $in_values;
	}

	/**
	 * Reads the next statement.
	 *
	 * For INSERT and REPLACE the reading stops after VALUES (end = 0); read the rows with tuple().
	 *
	 * @return array{start: int, end: int, kind: string, text: string, words: list<string>}|null Null at the end of the file.
	 * @throws \UnexpectedValueException When the statement cannot be read.
	 */
	public function statement(): ?array {
		// Rows the caller did not read are skipped.
		while ( $this->in_values ) {
			$this->tuple();
		}

		$this->skip_space( true );

		if ( ! $this->more( 1 ) ) {
			return null;
		}

		$start     = $this->offset();
		$text      = '';
		$words     = array();
		$depth     = 0;
		$versioned = false;

		while ( true ) {
			if ( ! $this->more( 1 ) ) {
				break;
			}

			$char = $this->buffer[ $this->pos ];

			if ( ';' === $char && 0 === $depth && ! $versioned ) {
				++$this->pos;
				break;
			}

			if ( "'" === $char || '"' === $char || '`' === $char ) {
				$text .= $this->quoted( $char );
			} elseif ( '-' === $char && $this->starts( '--' ) && ( ! $this->more( 3 ) || ctype_space( $this->buffer[ $this->pos + 2 ] ) ) ) {
				$this->skip_line();
				$text .= "\n";
			} elseif ( '#' === $char ) {
				$this->skip_line();
				$text .= "\n";
			} elseif ( '/' === $char && $this->starts( '/*!' ) ) {
				// Versioned comment: its contents are code.
				$this->pos += 3;
				$this->more( 6 );
				$this->pos += strspn( $this->buffer, '0123456789', $this->pos );
				$versioned  = true;
				$text      .= ' ';
			} elseif ( '/' === $char && $this->starts( '/*' ) ) {
				$this->skip_comment();
				$text .= ' ';
			} elseif ( '*' === $char && $versioned && $this->starts( '*/' ) ) {
				$this->pos += 2;
				$versioned  = false;
				$text      .= ' ';
			} elseif ( ctype_alpha( $char ) || '_' === $char ) {
				$word  = $this->word();
				$text .= $word;

				if ( 0 === $depth && count( $words ) < 8 ) {
					$words[] = strtoupper( $word );
				}

				if ( 0 === $depth && in_array( $words[0] ?? '', array( 'INSERT', 'REPLACE' ), true ) && in_array( strtoupper( $word ), array( 'VALUES', 'VALUE' ), true ) ) {
					if ( $versioned ) {
						throw new \UnexpectedValueException( 'Rows inside a versioned comment are not supported.' );
					}

					$this->in_values = true;

					return array(
						'start' => $start,
						'end'   => 0,
						'kind'  => self::INSERT,
						'text'  => trim( $text ),
						'words' => $words,
					);
				}
			} else {
				if ( '(' === $char ) {
					++$depth;
				} elseif ( ')' === $char && $depth > 0 ) {
					--$depth;
				}

				$length = strcspn( $this->buffer, "'\"`;-#/*()abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ_", $this->pos + 1 ) + 1;
				$text  .= substr( $this->buffer, $this->pos, $length );

				$this->pos += $length;
			}

			if ( strlen( $text ) > self::MAX_TEXT ) {
				throw new \UnexpectedValueException( 'A statement of the SQL file is too long.' );
			}
		}

		$text = trim( $text );

		if ( '' === $text ) {
			return $this->statement();
		}

		return array(
			'start' => $start,
			'end'   => $this->offset(),
			'kind'  => self::OTHER,
			'text'  => $text,
			'words' => $words,
		);
	}

	/**
	 * Reads the next row of the current INSERT.
	 *
	 * @return list<string|null>|null Values; null when the statement has no more rows.
	 * @throws \UnexpectedValueException When the row cannot be read.
	 */
	public function tuple(): ?array {
		if ( ! $this->in_values ) {
			return null;
		}

		$this->skip_space( false );

		if ( ! $this->more( 1 ) || '(' !== $this->buffer[ $this->pos ] ) {
			throw $this->error( 'A row of an INSERT statement was expected' );
		}

		++$this->pos;
		$row = array();

		while ( true ) {
			$this->skip_space( false );
			$row[] = $this->value();
			$this->skip_space( false );

			$char = $this->more( 1 ) ? $this->buffer[ $this->pos ] : '';
			++$this->pos;

			if ( ')' === $char ) {
				break;
			}

			if ( ',' !== $char ) {
				--$this->pos;
				throw $this->error( 'A comma or the end of the row was expected' );
			}
		}

		$this->skip_space( false );
		$char = $this->more( 1 ) ? $this->buffer[ $this->pos ] : '';

		if ( ',' === $char ) {
			++$this->pos;
		} elseif ( ';' === $char ) {
			++$this->pos;
			$this->in_values = false;
		} elseif ( '' === $char ) {
			$this->in_values = false;
		} else {
			throw $this->error( 'Only rows are supported after VALUES (no ON DUPLICATE KEY UPDATE)' );
		}

		return $row;
	}

	/**
	 * Whether the rows of the current INSERT continue.
	 */
	public function in_values(): bool {
		return $this->in_values;
	}

	/**
	 * Reads one value of a row.
	 *
	 * @throws \UnexpectedValueException When the value is not a literal.
	 */
	private function value(): ?string {
		if ( ! $this->more( 1 ) ) {
			throw $this->error( 'The SQL file ends inside a row' );
		}

		$char = $this->buffer[ $this->pos ];

		if ( "'" === $char || '"' === $char ) {
			return $this->string( $char );
		}

		if ( ctype_digit( $char ) || '-' === $char || '+' === $char || '.' === $char ) {
			$this->more( 64 );

			if ( '0' === $char && $this->pos + 1 < strlen( $this->buffer ) && in_array( $this->buffer[ $this->pos + 1 ], array( 'x', 'b' ), true ) ) {
				$kind       = $this->buffer[ $this->pos + 1 ];
				$this->pos += 2;
				$digits     = $this->span( 'x' === $kind ? '0123456789abcdefABCDEF' : '01' );

				return 'x' === $kind ? self::from_hex( $digits ) : self::from_bits( $digits );
			}

			$number = $this->span( '0123456789.eE+-' );

			if ( 1 !== preg_match( '/^[+-]?(\d+\.?\d*|\.\d+)([eE][+-]?\d+)?$/', $number ) ) {
				throw $this->error( 'An invalid number' );
			}

			return $number;
		}

		if ( ctype_alpha( $char ) || '_' === $char ) {
			$this->more( 64 );
			$word  = $this->word();
			$upper = strtoupper( $word );

			if ( 'NULL' === $upper ) {
				return null;
			}

			if ( 'TRUE' === $upper || 'FALSE' === $upper ) {
				return 'TRUE' === $upper ? '1' : '0';
			}

			$this->more( 1 );
			$quote = substr( $this->buffer, $this->pos, 1 );

			if ( ( 'X' === $upper || 'B' === $upper ) && "'" === $quote ) {
				$digits = $this->string( "'" );

				return 'X' === $upper ? self::from_hex( $digits ) : self::from_bits( $digits );
			}

			// Adminer writes binary values as UNHEX('616263'): bytes in hexadecimal, nothing to run.
			if ( 'UNHEX' === $upper ) {
				return $this->unhex();
			}

			// A character set introducer: _binary 'abc', _utf8mb4'abc', _binary 0x616263.
			if ( str_starts_with( $word, '_' ) ) {
				$this->skip_space( false );

				return $this->value();
			}

			throw $this->error( sprintf( 'Only plain values are supported in rows, not %s', $word ) );
		}

		throw $this->error( 'An unsupported value' );
	}

	/**
	 * Reads the argument of UNHEX( 'digits' ) after the word, up to the closing bracket.
	 *
	 * @throws \UnexpectedValueException When the argument is not a literal hexadecimal string.
	 */
	private function unhex(): string {
		$this->skip_space( false );

		if ( ! $this->more( 1 ) || '(' !== $this->buffer[ $this->pos ] ) {
			throw $this->error( 'Only plain values are supported in rows, not UNHEX' );
		}

		++$this->pos;
		$this->skip_space( false );

		if ( ! $this->more( 1 ) || "'" !== $this->buffer[ $this->pos ] ) {
			throw $this->error( 'UNHEX supports only a hexadecimal string' );
		}

		$digits = $this->string( "'" );
		$this->skip_space( false );

		if ( ( '' !== $digits && ! ctype_xdigit( $digits ) ) || ! $this->more( 1 ) || ')' !== $this->buffer[ $this->pos ] ) {
			throw $this->error( 'UNHEX supports only a hexadecimal string' );
		}

		++$this->pos;

		return self::from_hex( $digits );
	}

	/**
	 * Reads a string literal and unescapes it.
	 *
	 * @param string $quote Quote character.
	 * @throws \UnexpectedValueException When the file ends inside the string.
	 */
	private function string( string $quote ): string {
		++$this->pos;
		$value = '';
		$stops = '\\' . $quote;

		while ( true ) {
			$length = strcspn( $this->buffer, $stops, $this->pos );

			if ( $length > 0 ) {
				$value     .= substr( $this->buffer, $this->pos, $length );
				$this->pos += $length;
			}

			if ( $this->pos >= strlen( $this->buffer ) ) {
				if ( ! $this->more( 1 ) ) {
					throw $this->error( 'The SQL file ends inside a string' );
				}
				continue;
			}

			$char = $this->buffer[ $this->pos ];

			if ( '\\' === $char ) {
				if ( ! $this->more( 2 ) ) {
					throw $this->error( 'The SQL file ends inside a string' );
				}

				$next       = $this->buffer[ $this->pos + 1 ];
				$this->pos += 2;
				$value     .= match ( $next ) {
					'0'     => "\0",
					'b'     => "\x08",
					'n'     => "\n",
					'r'     => "\r",
					't'     => "\t",
					'Z'     => "\x1a",
					'%'     => '\\%',
					'_'     => '\\_',
					default => $next,
				};
				continue;
			}

			// The quote: doubled it stands for itself, otherwise it ends the string.
			if ( $this->more( 2 ) && $quote === $this->buffer[ $this->pos + 1 ] ) {
				$value     .= $quote;
				$this->pos += 2;
				continue;
			}

			++$this->pos;

			return $value;
		}
	}

	/**
	 * Copies a quoted part of a statement as it is (string or identifier).
	 *
	 * @param string $quote Quote character.
	 * @throws \UnexpectedValueException When the file ends inside it.
	 */
	private function quoted( string $quote ): string {
		$start = $this->offset();
		$text  = $quote;
		++$this->pos;
		$stops = '`' === $quote ? '`' : '\\' . $quote;

		while ( true ) {
			$length = strcspn( $this->buffer, $stops, $this->pos );
			$text  .= substr( $this->buffer, $this->pos, $length );

			$this->pos += $length;

			if ( $this->pos >= strlen( $this->buffer ) ) {
				if ( ! $this->more( 1 ) ) {
					throw new \UnexpectedValueException( sprintf( 'The SQL file ends inside a quoted text (byte %d).', $start ) );
				}
				continue;
			}

			if ( strlen( $text ) > self::MAX_TEXT ) {
				throw new \UnexpectedValueException( 'A statement of the SQL file is too long.' );
			}

			$char = $this->buffer[ $this->pos ];

			if ( '\\' === $char ) {
				$this->more( 2 );
				$text      .= substr( $this->buffer, $this->pos, 2 );
				$this->pos += 2;
				continue;
			}

			if ( $this->more( 2 ) && $quote === $this->buffer[ $this->pos + 1 ] ) {
				$text      .= $quote . $quote;
				$this->pos += 2;
				continue;
			}

			++$this->pos;

			return $text . $quote;
		}
	}

	/**
	 * Reads a word (keyword, name, introducer).
	 */
	private function word(): string {
		$this->more( 256 );

		return $this->span( 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_$' );
	}

	/**
	 * Reads characters from a set.
	 *
	 * @param string $set Allowed characters.
	 */
	private function span( string $set ): string {
		$text = '';

		while ( true ) {
			$length     = strspn( $this->buffer, $set, $this->pos );
			$text      .= substr( $this->buffer, $this->pos, $length );
			$this->pos += $length;

			if ( $this->pos < strlen( $this->buffer ) || ! $this->more( 1 ) ) {
				return $text;
			}
		}
	}

	/**
	 * Skips white space, and between statements also comments.
	 *
	 * @param bool $comments Whether to skip comments too.
	 */
	private function skip_space( bool $comments ): void {
		while ( $this->more( 1 ) ) {
			$length = strspn( $this->buffer, " \t\r\n", $this->pos );

			if ( $length > 0 ) {
				$this->pos += $length;
				continue;
			}

			if ( ! $comments ) {
				return;
			}

			$char = $this->buffer[ $this->pos ];

			if ( '#' === $char || ( '-' === $char && $this->starts( '--' ) && ( ! $this->more( 3 ) || ctype_space( $this->buffer[ $this->pos + 2 ] ) ) ) ) {
				$this->skip_line();
			} elseif ( '/' === $char && $this->starts( '/*' ) && ! $this->starts( '/*!' ) ) {
				$this->skip_comment();
			} else {
				return;
			}
		}
	}

	/**
	 * Skips to the end of the line.
	 */
	private function skip_line(): void {
		while ( true ) {
			$position = strpos( $this->buffer, "\n", $this->pos );

			if ( false !== $position ) {
				$this->pos = $position + 1;

				return;
			}

			$this->pos = strlen( $this->buffer );

			if ( ! $this->more( 1 ) ) {
				return;
			}
		}
	}

	/**
	 * Skips a block comment.
	 *
	 * @throws \UnexpectedValueException When it does not end.
	 */
	private function skip_comment(): void {
		$this->pos += 2;

		while ( true ) {
			$position = strpos( $this->buffer, '*/', $this->pos );

			if ( false !== $position ) {
				$this->pos = $position + 2;

				return;
			}

			// Keep the last byte: it can be the "*" of the end.
			$this->pos = max( $this->pos, strlen( $this->buffer ) - 1 );

			if ( ! $this->more( 2 ) ) {
				throw new \UnexpectedValueException( 'A comment in the SQL file does not end.' );
			}
		}
	}

	/**
	 * Whether the text at the position starts with a string.
	 *
	 * @param string $text Text.
	 */
	private function starts( string $text ): bool {
		return $this->more( strlen( $text ) ) && 0 === substr_compare( $this->buffer, $text, $this->pos, strlen( $text ) );
	}

	/**
	 * Makes sure that a number of bytes is available at the position.
	 *
	 * @param int $count Bytes.
	 * @return bool Whether they are available (false at the end of the file).
	 */
	private function more( int $count ): bool {
		while ( true ) {
			if ( strlen( $this->buffer ) - $this->pos >= $count ) {
				return true;
			}

			if ( $this->eof ) {
				return false;
			}

			if ( $this->pos > self::BLOCK ) {
				$this->buffer = substr( $this->buffer, $this->pos );
				$this->base  += $this->pos;
				$this->pos    = 0;
			}

			$block = fread( $this->handle, self::BLOCK ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Reading the uploaded SQL file.

			if ( false === $block || '' === $block ) {
				$this->eof = true;
			} else {
				$this->buffer .= $block;
			}
		}
	}

	/**
	 * Error at the current position.
	 *
	 * @param string $message Message.
	 */
	private function error( string $message ): \UnexpectedValueException {
		return new \UnexpectedValueException( sprintf( '%1$s (byte %2$d of the SQL file).', $message, $this->offset() ) );
	}

	/**
	 * Bytes of hexadecimal digits.
	 *
	 * @param string $digits Digits.
	 */
	private static function from_hex( string $digits ): string {
		if ( 1 === strlen( $digits ) % 2 ) {
			$digits = '0' . $digits;
		}

		return (string) hex2bin( $digits );
	}

	/**
	 * Decimal number of binary digits (the value of a BIT column).
	 *
	 * @param string $digits Digits.
	 */
	private static function from_bits( string $digits ): string {
		$digits = ltrim( $digits, '0' );

		if ( '' === $digits ) {
			return '0';
		}

		if ( strlen( $digits ) < 63 ) {
			return (string) bindec( $digits );
		}

		// 63 and 64 bits do not fit into a PHP integer: decimal digits by hand.
		$decimal = '0';
		foreach ( str_split( $digits ) as $bit ) {
			$carry  = (int) $bit;
			$result = '';
			for ( $i = strlen( $decimal ) - 1; $i >= 0; $i-- ) {
				$sum    = 2 * (int) $decimal[ $i ] + $carry;
				$result = ( $sum % 10 ) . $result;
				$carry  = intdiv( $sum, 10 );
			}
			$decimal = ( $carry > 0 ? (string) $carry : '' ) . $result;
		}

		return $decimal;
	}
}
