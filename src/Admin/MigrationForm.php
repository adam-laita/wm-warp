<?php
/**
 * Choices of the migration form.
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Admin;

use WM\Warp\Database\DbOptions;
use WM\Warp\Database\ReplaceRule;
use WM\Warp\Database\Schema;
use WM\Warp\Files\Excludes;
use WM\Warp\Files\Groups;
use WM\Warp\Files\Presets;

/**
 * What the migration form chose: the database, find & replace, more options and file groups.
 *
 * Read from the fields of the form, as the browser sends them or as saved settings keep them (4.8),
 * so the browser and WP-CLI (5) start a migration from the same fields.
 */
final class MigrationForm {

	/**
	 * Constructor.
	 *
	 * @param bool          $database Whether to migrate the database.
	 * @param string        $mode     Table selection (Schema::MODE_*).
	 * @param string[]      $selected Chosen tables.
	 * @phpstan-param list<string> $selected
	 * @param bool          $protocol Whether to apply the protocol rule.
	 * @param ReplaceRule[] $custom   Custom find & replace rules.
	 * @phpstan-param list<ReplaceRule> $custom
	 * @param array         $files    File groups.
	 * @phpstan-param list<array{group: string, mode: string, selected: list<string>, since: int, excludes: list<string>, allow_php: bool, max_size: int}> $files
	 * @param DbOptions     $options  More options of the database.
	 * @param bool          $overwrite_orders Whether a push may replace new orders on the target (never saved).
	 */
	public function __construct(
		public readonly bool $database,
		public readonly string $mode,
		public readonly array $selected,
		public readonly bool $protocol,
		public readonly array $custom,
		public readonly array $files,
		public readonly DbOptions $options,
		public readonly bool $overwrite_orders = false
	) {}

	/**
	 * Choices from form fields without slashes.
	 *
	 * @param array<mixed> $input Fields: name => value, or name => list of values for names ending with [].
	 * @throws \RuntimeException When the form is invalid.
	 */
	public static function from_input( array $input ): self {
		$database = ! empty( $input['database'] );
		$mode     = self::key( $input, 'mode' );
		$selected = self::texts( $input, 'tables' );
		$protocol = ! empty( $input['protocol'] );
		$finds    = is_array( $input['find'] ?? null ) ? array_values( $input['find'] ) : array();
		$replaces = is_array( $input['replace'] ?? null ) ? array_values( $input['replace'] ) : array();
		$cases    = array_map( 'absint', self::scalars( $input, 'case' ) );
		$regexes  = array_map( 'absint', self::scalars( $input, 'regex' ) );
		$skip     = array_map( 'sanitize_key', self::scalars( $input, 'skip' ) );
		$options  = new DbOptions(
			DbOptions::clean( ! empty( $input['skip_logs'] ) ? array_merge( $skip, array( DbOptions::LOGS ) ) : array_diff( $skip, array( DbOptions::LOGS ) ) ),
			! empty( $input['guid'] ),
			! empty( $input['keep_plugins'] ),
			! empty( $input['keep_users'] ),
			! empty( $input['keep_env'] ),
			! empty( $input['protect'] )
		);

		if ( ! in_array( $mode, array( Schema::MODE_PREFIX, Schema::MODE_ALL, Schema::MODE_SELECTED ), true ) ) {
			$mode = Schema::MODE_PREFIX;
		}

		if ( $database && Schema::MODE_SELECTED === $mode && array() === $selected ) {
			throw new \RuntimeException( __( 'Choose at least one table.', 'wm-warp' ) );
		}

		$custom = array();
		foreach ( $finds as $index => $find ) {
			// Search text and replacement are used as data, exactly as typed.
			$find    = is_string( $find ) ? $find : '';
			$replace = is_string( $replaces[ $index ] ?? null ) ? $replaces[ $index ] : '';
			$regex   = in_array( $index, $regexes, true );

			if ( '' === $find ) {
				continue;
			}

			if ( $regex && ! ReplaceRule::is_valid_regex( $find ) ) {
				/* translators: %s: regular expression entered by the user. */
				throw new \RuntimeException( sprintf( __( 'The regular expression %s is not valid. Write it with delimiters, e.g. /old-(\d+)/.', 'wm-warp' ), $find ) );
			}

			$custom[] = new ReplaceRule( $find, $replace, $regex, in_array( $index, $cases, true ) );
		}

		return new self( $database, $mode, $selected, $protocol, $custom, self::files( $input ), $options, ! empty( $input['overwrite_orders'] ) );
	}

	/**
	 * Fields of saved settings (name and value pairs) as the input of from_input().
	 *
	 * @param list<array{0: string, 1: string}> $fields Fields.
	 * @return array<string, string|list<string>>
	 */
	public static function input_of( array $fields ): array {
		$input = array();

		foreach ( $fields as [ $name, $value ] ) {
			if ( str_ends_with( $name, '[]' ) ) {
				$list   = substr( $name, 0, -2 );
				$values = is_array( $input[ $list ] ?? null ) ? $input[ $list ] : array();

				$values[]       = $value;
				$input[ $list ] = $values;
			} else {
				$input[ $name ] = $value;
			}
		}

		return $input;
	}

	/**
	 * File groups chosen in the form.
	 *
	 * @param array<mixed> $input Fields.
	 * @return list<array{group: string, mode: string, selected: list<string>, since: int, excludes: list<string>, allow_php: bool, max_size: int}>
	 * @throws \RuntimeException When the date, the extensions or the size is missing.
	 */
	private static function files( array $input ): array {
		$files = array();

		foreach ( Groups::ALL as $group ) {
			if ( empty( $input[ 'files_' . $group ] ) ) {
				continue;
			}

			$mode     = self::key( $input, $group . '_mode' );
			$selected = self::texts( $input, $group . '_items' );
			$excludes = is_scalar( $input[ $group . '_excludes' ] ?? null ) ? sanitize_textarea_field( (string) $input[ $group . '_excludes' ] ) : '';
			$markdown = self::key( $input, $group . '_markdown' );
			$since    = 0;
			$presets  = array();
			$max_size = 0;

			if ( Groups::UPLOADS === $group ) {
				$mode = in_array( $mode, array( 'sync', 'since', 'mirror' ), true ) ? $mode : 'sync';

				// Presets of media files (4.13 A).
				$media    = MediaPresets::from_input( $input );
				$presets  = Presets::patterns_of( $media );
				$max_size = Presets::max_bytes( $media );

				if ( 'since' === $mode ) {
					$date  = is_scalar( $input['uploads_since'] ?? null ) ? sanitize_text_field( (string) $input['uploads_since'] ) : '';
					$since = 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ? (int) ( new \DateTimeImmutable( $date, wp_timezone() ) )->getTimestamp() : 0;

					if ( 0 === $since ) {
						throw new \RuntimeException( __( 'Enter the date from which media files are transferred.', 'wm-warp' ) );
					}
				}
			} else {
				$default = Groups::THEMES === $group ? 'active' : 'all';
				$mode    = in_array( $mode, array( 'all', 'active', 'selected', 'except' ), true ) ? $mode : $default;
			}

			$files[] = array(
				'group'     => $group,
				'mode'      => $mode,
				'selected'  => $selected,
				'since'     => $since,
				'excludes'  => array_merge( $presets, Groups::markdown_excludes( $markdown ), Excludes::lines( $excludes ) ),
				'allow_php' => Groups::UPLOADS === $group && ! empty( $input['uploads_php'] ),
				'max_size'  => $max_size,
			);
		}

		return $files;
	}

	/**
	 * A field as a key.
	 *
	 * @param array<mixed> $input Fields.
	 * @param string       $name  Field name.
	 */
	private static function key( array $input, string $name ): string {
		return is_scalar( $input[ $name ] ?? null ) ? sanitize_key( (string) $input[ $name ] ) : '';
	}

	/**
	 * A list field as plain texts.
	 *
	 * @param array<mixed> $input Fields.
	 * @param string       $name  Field name without [].
	 * @return list<string>
	 */
	private static function texts( array $input, string $name ): array {
		return array_map( 'sanitize_text_field', self::scalars( $input, $name ) );
	}

	/**
	 * Scalar values of a list field, as strings.
	 *
	 * @param array<mixed> $input Fields.
	 * @param string       $name  Field name without [].
	 * @return list<string>
	 */
	private static function scalars( array $input, string $name ): array {
		$values = is_array( $input[ $name ] ?? null ) ? $input[ $name ] : array();

		return array_values( array_map( 'strval', array_filter( $values, 'is_scalar' ) ) );
	}
}
