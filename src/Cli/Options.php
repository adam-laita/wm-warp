<?php
/**
 * Options of the WP-CLI commands as fields of the migration form.
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Cli;

use WM\Warp\Database\DbOptions;
use WM\Warp\Database\Schema;
use WM\Warp\Files\Groups;
use WM\Warp\Files\Presets;
use WM\Warp\Migration\Runner;
use WP_CLI\Utils;

/**
 * Turns the options of wp warp pull, push, export and import into the fields of the migration form,
 * with the defaults of the form, so MigrationForm reads them as it reads the browser (5.1).
 */
final class Options {

	/**
	 * Fields of the migration form from the options of a command.
	 *
	 * @param string                     $kind       Runner::PULL, PUSH, EXPORT or IMPORT.
	 * @param string                     $target     Address of the site whose data are replaced; empty for an export.
	 * @param array<string, string|bool> $assoc_args Options.
	 * @return array<string, string|list<string>>
	 * @throws \InvalidArgumentException When an option is invalid.
	 */
	public static function input( string $kind, string $target, array $assoc_args ): array {
		$flag  = static fn( string $name, bool $default_value ): bool => true === Utils\get_flag_value( $assoc_args, $name, $default_value );
		$input = array( 'smart' => '1' );

		// Database.
		if ( $flag( 'database', true ) ) {
			$input['database'] = '1';
		}

		$tables = self::text( $assoc_args, 'tables', Schema::MODE_PREFIX );
		if ( in_array( $tables, array( Schema::MODE_PREFIX, Schema::MODE_ALL ), true ) ) {
			$input['mode'] = $tables;
		} else {
			$input['mode']   = Schema::MODE_SELECTED;
			$input['tables'] = self::list( $tables );
		}

		// Find & replace.
		$finds    = self::list( self::text( $assoc_args, 'find' ) );
		$replaces = self::list( self::text( $assoc_args, 'replace' ), false );
		if ( count( $finds ) !== count( $replaces ) && array() !== $finds ) {
			throw new \InvalidArgumentException( __( 'Give as many texts in --replace as in --find.', 'wm-warp' ) );
		}
		if ( array() !== $finds ) {
			$input['find']    = $finds;
			$input['replace'] = array_slice( $replaces, 0, count( $finds ) );
		}

		if ( $flag( 'protocol', str_starts_with( $target, 'https://' ) ) ) {
			$input['protocol'] = '1';
		}

		// More options.
		$skip = self::text( $assoc_args, 'skip', implode( ',', DbOptions::DEFAULT_FILTERS ) );
		$skip = 'none' === $skip ? array() : self::list( $skip );
		if ( array() !== array_diff( $skip, DbOptions::FILTERS ) ) {
			/* translators: %s: list of values. */
			throw new \InvalidArgumentException( sprintf( __( 'Unknown value of --skip. Use: %s.', 'wm-warp' ), implode( ', ', array_diff( DbOptions::FILTERS, array( DbOptions::LOGS ) ) ) ) );
		}
		$input['skip'] = $skip;

		foreach ( array(
			'guid'         => $flag( 'guid', true ),
			'keep_plugins' => $flag( 'keep-plugins', false ),
			'keep_users'   => $flag( 'keep-users', false ),
			'skip_logs'    => $flag( 'skip-logs', false ),
			'keep_env'     => $flag( 'keep-env', true ),
			'protect'      => $flag( 'protect', Runner::PUSH === $kind ),
		) as $name => $on ) {
			if ( $on ) {
				$input[ $name ] = '1';
			}
		}

		return self::excludes( array_merge( $input, self::media( $assoc_args ), self::items( Groups::THEMES, $assoc_args ), self::items( Groups::PLUGINS, $assoc_args ) ), $assoc_args );
	}

	/**
	 * Adds the patterns of --exclude to the exclusions of every chosen file group, after the
	 * exclusions of the form or of the saved settings.
	 *
	 * @param array<string, string|list<string>> $input      Fields of the migration form.
	 * @param array<string, string|bool>         $assoc_args Options.
	 * @return array<string, string|list<string>>
	 * @throws \InvalidArgumentException When no file group is chosen.
	 */
	public static function excludes( array $input, array $assoc_args ): array {
		$patterns = self::list( self::text( $assoc_args, 'exclude' ) );

		if ( array() === $patterns ) {
			return $input;
		}

		$chosen = false;

		foreach ( Groups::ALL as $group ) {
			if ( '1' !== ( $input[ 'files_' . $group ] ?? '' ) ) {
				continue;
			}

			$key           = $group . '_excludes';
			$current       = is_string( $input[ $key ] ?? null ) ? trim( $input[ $key ] ) : '';
			$input[ $key ] = trim( $current . "\n" . implode( "\n", $patterns ) );
			$chosen        = true;
		}

		if ( ! $chosen ) {
			throw new \InvalidArgumentException( __( 'The option --exclude needs files: add --media, --themes or --plugins.', 'wm-warp' ) );
		}

		return $input;
	}

	/**
	 * Fields of media presets (--media-skip, --media-larger-than, --media-only), also for backups.
	 *
	 * @param array<string, string|bool> $assoc_args Options.
	 * @return array<string, string|list<string>>
	 * @throws \InvalidArgumentException When an option is invalid.
	 */
	public static function media_presets( array $assoc_args ): array {
		$input = array();
		$skip  = self::list( self::text( $assoc_args, 'media-skip' ) );

		if ( array() !== array_diff( $skip, array_keys( Presets::SKIP ) ) ) {
			/* translators: %s: list of values. */
			throw new \InvalidArgumentException( sprintf( __( 'Unknown value of --media-skip. Use: %s.', 'wm-warp' ), implode( ', ', array_keys( Presets::SKIP ) ) ) );
		}

		$larger = self::text( $assoc_args, 'media-larger-than' );
		if ( '' !== $larger ) {
			$skip[]                  = Presets::BIG;
			$input['uploads_big_mb'] = $larger;
		}
		$input['uploads_skip'] = $skip;

		$only = self::text( $assoc_args, 'media-only' );
		if ( '' !== $only ) {
			$input['uploads_only'] = isset( Presets::ONLY[ $only ] ) ? $only : Presets::CUSTOM;
			if ( ! isset( Presets::ONLY[ $only ] ) ) {
				$input['uploads_only_custom'] = $only;
			}
		}

		return $input;
	}

	/**
	 * Fields of media files.
	 *
	 * @param array<string, string|bool> $assoc_args Options.
	 * @return array<string, string|list<string>>
	 * @throws \InvalidArgumentException When an option is invalid.
	 */
	private static function media( array $assoc_args ): array {
		$media = $assoc_args['media'] ?? null;
		$since = self::text( $assoc_args, 'media-since' );

		if ( null === $media && '' === $since ) {
			return array();
		}

		$mode = '' !== $since ? 'since' : ( is_string( $media ) ? $media : 'sync' );

		if ( ! in_array( $mode, array( 'sync', 'since', 'mirror' ), true ) ) {
			throw new \InvalidArgumentException( __( 'Unknown value of --media. Use: sync, mirror or since.', 'wm-warp' ) );
		}

		$input = array(
			'files_uploads'    => '1',
			'uploads_mode'     => $mode,
			'uploads_since'    => $since,
			'uploads_excludes' => implode( "\n", Groups::default_excludes( Groups::UPLOADS ) ),
		) + self::media_presets( $assoc_args );

		if ( true === Utils\get_flag_value( $assoc_args, 'media-php', false ) ) {
			$input['uploads_php'] = '1';
		}

		return $input;
	}

	/**
	 * Fields of themes or plugins.
	 *
	 * @param string                     $group      Groups::THEMES or Groups::PLUGINS.
	 * @param array<string, string|bool> $assoc_args Options.
	 * @return array<string, string|list<string>>
	 */
	private static function items( string $group, array $assoc_args ): array {
		$chosen = $assoc_args[ $group ] ?? null;
		$except = self::text( $assoc_args, $group . '-except' );

		if ( null === $chosen && '' === $except ) {
			return array();
		}

		$input = self::group( $group );

		if ( '' !== $except ) {
			$input[ $group . '_mode' ]  = 'except';
			$input[ $group . '_items' ] = self::list( $except );
		} elseif ( is_string( $chosen ) && in_array( $chosen, array( 'all', 'active' ), true ) ) {
			$input[ $group . '_mode' ] = $chosen;
		} elseif ( is_string( $chosen ) && '' !== $chosen ) {
			$input[ $group . '_mode' ]  = 'selected';
			$input[ $group . '_items' ] = self::list( $chosen );
		}

		return $input;
	}

	/**
	 * Fields of a file group with the defaults of the form.
	 *
	 * @param string $group Group.
	 * @return array<string, string>
	 */
	public static function group( string $group ): array {
		if ( Groups::UPLOADS === $group ) {
			return array(
				'files_uploads'    => '1',
				'uploads_mode'     => 'sync',
				'uploads_excludes' => implode( "\n", Groups::default_excludes( Groups::UPLOADS ) ),
			);
		}

		return array(
			'files_' . $group    => '1',
			$group . '_excludes' => implode( "\n", Groups::default_excludes( $group ) ),
			$group . '_markdown' => 'keep',
			$group . '_mode'     => Groups::THEMES === $group ? 'active' : 'all',
		);
	}

	/**
	 * Text option.
	 *
	 * @param array<string, string|bool> $assoc_args    Options.
	 * @param string                     $name          Option name.
	 * @param string                     $default_value Default.
	 */
	public static function text( array $assoc_args, string $name, string $default_value = '' ): string {
		$value = $assoc_args[ $name ] ?? $default_value;

		return is_string( $value ) ? trim( $value ) : $default_value;
	}

	/**
	 * Values separated by commas.
	 *
	 * @param string $text      Text.
	 * @param bool   $non_empty Whether to leave out empty values.
	 * @return list<string>
	 */
	public static function list( string $text, bool $non_empty = true ): array {
		if ( '' === $text ) {
			return array();
		}

		$values = array_map( 'trim', explode( ',', $text ) );

		return $non_empty ? array_values( array_filter( $values, static fn( string $value ): bool => '' !== $value ) ) : $values;
	}
}
