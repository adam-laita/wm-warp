<?php
/**
 * Changes applied to rows on their way to the target.
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Database;

/**
 * Find & replace in text columns (never in binary ones, F1d) and the table prefix in keys that contain it
 * ({prefix}user_roles in options, {prefix}capabilities and others in usermeta), otherwise nobody could log in
 * on a target with a different prefix. Pure logic without WordPress calls.
 *
 * A replaced value that would no longer fit its column (VARCHAR(191) and a longer domain, for example)
 * keeps its original text and is counted, so the migration neither fails nor truncates data.
 */
final class RowTransformer {

	/**
	 * Indexes of text columns.
	 *
	 * @var list<int>
	 */
	private array $text = array();

	/**
	 * Index of the column whose prefix is fixed, or -1.
	 *
	 * @var int
	 */
	private int $prefix_column = -1;

	/**
	 * Whether the whole value must equal "{prefix}user_roles" (options) rather than start with the prefix (usermeta).
	 *
	 * @var bool
	 */
	private bool $exact = false;

	/**
	 * Size limits of text columns by index: maximum and whether it counts characters (true) or bytes.
	 *
	 * @var array<int, array{0: int, 1: bool}>
	 */
	private array $limits = array();

	/**
	 * Names of the data columns.
	 *
	 * @var list<string>
	 */
	private array $names;

	/**
	 * Values left unreplaced because the result would not fit, by column name.
	 *
	 * @var array<string, int>
	 */
	private array $kept = array();

	/**
	 * Constructor.
	 *
	 * @param Replacer  $replacer      Find & replace.
	 * @param TableInfo $table         Source table.
	 * @param string    $source_prefix Table prefix of the source.
	 * @param string    $target_prefix Table prefix of the target.
	 * @param bool      $guid          Whether find & replace changes the GUID of posts.
	 */
	public function __construct( private Replacer $replacer, TableInfo $table, private string $source_prefix, private string $target_prefix, bool $guid = true ) {
		$columns     = $table->data_columns();
		$this->names = array_map( static fn( array $column ): string => $column['name'], $columns );
		$limits      = self::limits( $table->create );
		$skip        = $guid || ! DbOptions::is_posts( $table->name, $source_prefix ) ? '' : 'guid';

		foreach ( $columns as $index => $column ) {
			if ( TableInfo::TEXT === $column['kind'] && $skip !== $column['name'] ) {
				$this->text[] = $index;

				if ( isset( $limits[ $column['name'] ] ) ) {
					$this->limits[ $index ] = $limits[ $column['name'] ];
				}
			}
		}

		if ( '' === $source_prefix || $source_prefix === $target_prefix ) {
			return;
		}

		if ( $source_prefix . 'options' === $table->name ) {
			$this->prefix_column = self::index_of( $this->names, 'option_name' );
			$this->exact         = true;
		} elseif ( $source_prefix . 'usermeta' === $table->name ) {
			$this->prefix_column = self::index_of( $this->names, 'meta_key' );
		}
	}

	/**
	 * Whether rows change at all.
	 */
	public function is_identity(): bool {
		return -1 === $this->prefix_column && ( $this->replacer->is_empty() || array() === $this->text );
	}

	/**
	 * Transforms rows.
	 *
	 * @param list<list<string|null>> $rows Rows.
	 * @return list<list<string|null>>
	 */
	public function apply( array $rows ): array {
		if ( $this->is_identity() ) {
			return $rows;
		}

		$replace = ! $this->replacer->is_empty();

		foreach ( $rows as $r => $row ) {
			if ( $replace ) {
				foreach ( $this->text as $index ) {
					if ( null !== $row[ $index ] ) {
						$value = $this->replacer->replace( $row[ $index ] );

						if ( $value !== $row[ $index ] && isset( $this->limits[ $index ] ) && self::too_long( $value, $this->limits[ $index ] ) ) {
							$name                = $this->names[ $index ];
							$this->kept[ $name ] = ( $this->kept[ $name ] ?? 0 ) + 1;
							continue;
						}

						$row[ $index ] = $value;
					}
				}
			}

			$value = -1 === $this->prefix_column ? null : ( $row[ $this->prefix_column ] ?? null );

			if ( null !== $value ) {
				if ( $this->exact ? $value === $this->source_prefix . 'user_roles' : str_starts_with( $value, $this->source_prefix ) ) {
					$row[ $this->prefix_column ] = $this->target_prefix . substr( $value, strlen( $this->source_prefix ) );
				}
			}

			$rows[ $r ] = $row;
		}

		return $rows;
	}

	/**
	 * Values left unreplaced since the transformer was created, by column name.
	 *
	 * @return array<string, int>
	 */
	public function kept(): array {
		return $this->kept;
	}

	/**
	 * Size limits of the text columns in a CREATE TABLE statement. VARCHAR and CHAR count characters,
	 * TINYTEXT, TEXT and MEDIUMTEXT bytes (counted in UTF-8, which is never less than the column needs).
	 *
	 * @param string $create CREATE TABLE statement.
	 * @return array<string, array{0: int, 1: bool}>
	 */
	public static function limits( string $create ): array {
		$bytes  = array(
			'tinytext'   => 255,
			'text'       => 65535,
			'mediumtext' => 16777215,
		);
		$limits = array();

		if ( preg_match_all( '/^\s*`((?:[^`]|``)+)`\s+(varchar|char|tinytext|mediumtext|text)\b(?:\((\d+)\))?/im', $create, $matches, PREG_SET_ORDER ) ) {
			foreach ( $matches as $match ) {
				$name = str_replace( '``', '`', $match[1] );
				$type = strtolower( $match[2] );

				if ( isset( $bytes[ $type ] ) ) {
					$limits[ $name ] = array( $bytes[ $type ], false );
				} elseif ( isset( $match[3] ) ) {
					$limits[ $name ] = array( (int) $match[3], true );
				}
			}
		}

		return $limits;
	}

	/**
	 * Whether a value exceeds a column limit.
	 *
	 * @param string                 $value Value.
	 * @param array{0: int, 1: bool} $limit Maximum and whether it counts characters.
	 */
	private static function too_long( string $value, array $limit ): bool {
		return ( $limit[1] ? mb_strlen( $value, 'UTF-8' ) : strlen( $value ) ) > $limit[0];
	}

	/**
	 * Index of a column, or -1.
	 *
	 * @param string[] $names Column names.
	 * @phpstan-param list<string> $names
	 * @param string   $name  Column.
	 */
	private static function index_of( array $names, string $name ): int {
		$index = array_search( $name, $names, true );

		return false === $index ? -1 : (int) $index;
	}
}
