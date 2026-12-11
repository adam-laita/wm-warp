<?php
/**
 * Saved settings of migrations (build plan 4.8, WP Migrate: profiles).
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Sites;

/**
 * Named settings of a pull or push with one connected site: the fields of the migration form as
 * name and value pairs, exactly as the browser sends them. The form fills itself from them, so a
 * new field of the form needs no change here.
 *
 * Stored in an option with the prefix of Warp: a migration never replaces it on the target
 * (Importer keeps wm_warp_* options) and never sends it (Exporter).
 */
final class SavedSettings {

	public const OPTION = 'wm_warp_saved';

	/**
	 * Most saved settings of all sites.
	 */
	public const MAX = 200;

	/**
	 * Most fields of one saved setting.
	 */
	private const MAX_FIELDS = 5000;

	/**
	 * Form fields never stored: they belong to the page, not to the settings.
	 */
	private const SKIP = array( 'connection', 'direction', 'kind', 'package', 'token', 'saved', 'nonce', 'command', 'action', 'overwrite_orders' );

	/**
	 * All saved settings, or those of one site, in the order they were created.
	 *
	 * @param string $connection Connection ID; empty = all.
	 * @return list<array{id: string, connection: string, direction: string, name: string, fields: list<array{0: string, 1: string}>, created: int, updated: int}>
	 */
	public static function all( string $connection = '' ): array {
		$stored = get_option( self::OPTION, array() );
		$list   = array();

		foreach ( is_array( $stored ) ? $stored : array() as $entry ) {
			if ( ! is_array( $entry ) || ! is_string( $entry['id'] ?? null ) ) {
				continue;
			}

			$entry = self::clean( $entry );

			if ( '' === $connection || $connection === $entry['connection'] ) {
				$list[] = $entry;
			}
		}

		return $list;
	}

	/**
	 * One saved setting.
	 *
	 * @param string $id ID.
	 * @return array{id: string, connection: string, direction: string, name: string, fields: list<array{0: string, 1: string}>, created: int, updated: int}|null
	 */
	public static function get( string $id ): ?array {
		foreach ( self::all() as $entry ) {
			if ( $entry['id'] === $id ) {
				return $entry;
			}
		}

		return null;
	}

	/**
	 * Saves new settings, or replaces those with the ID.
	 *
	 * @param string $id         ID of the settings to replace; empty = new.
	 * @param string $connection Connection ID.
	 * @param string $direction  "pull" or "push".
	 * @param string $name       Name.
	 * @param array  $fields     Form fields as name and value pairs.
	 * @phpstan-param list<mixed> $fields
	 * @return string ID.
	 * @throws \RuntimeException When the name is empty, the settings are unknown or there are too many.
	 */
	public static function save( string $id, string $connection, string $direction, string $name, array $fields ): string {
		$name = trim( $name );

		if ( '' === $name ) {
			throw new \RuntimeException( __( 'Enter a name for the settings.', 'wm-warp' ) );
		}

		$list = self::all();
		$now  = time();
		$new  = self::clean(
			array(
				'id'         => '' === $id ? bin2hex( random_bytes( 8 ) ) : $id,
				'connection' => $connection,
				'direction'  => $direction,
				'name'       => $name,
				'fields'     => $fields,
				'created'    => $now,
				'updated'    => $now,
			)
		);

		if ( '' === $id ) {
			if ( count( $list ) >= self::MAX ) {
				throw new \RuntimeException( __( 'There are too many saved settings. Delete some first.', 'wm-warp' ) );
			}

			$list[] = $new;
		} else {
			$found = false;

			foreach ( $list as $index => $entry ) {
				if ( $entry['id'] === $id ) {
					$new['created'] = $entry['created'];
					$list[ $index ] = $new;
					$found          = true;
				}
			}

			if ( ! $found ) {
				throw new \RuntimeException( __( 'These saved settings no longer exist.', 'wm-warp' ) );
			}
		}

		self::write( $list );

		return $new['id'];
	}

	/**
	 * Deletes saved settings.
	 *
	 * @param string $id ID.
	 */
	public static function delete( string $id ): void {
		self::write( array_values( array_filter( self::all(), static fn( array $entry ): bool => $entry['id'] !== $id ) ) );
	}

	/**
	 * Deletes all saved settings of a site (it was disconnected).
	 *
	 * @param string $connection Connection ID.
	 */
	public static function delete_site( string $connection ): void {
		self::write( array_values( array_filter( self::all(), static fn( array $entry ): bool => $entry['connection'] !== $connection ) ) );
	}

	/**
	 * Values of a field.
	 *
	 * @param list<array{0: string, 1: string}> $fields Fields.
	 * @param string                            $name   Field name.
	 * @return list<string>
	 */
	public static function values( array $fields, string $name ): array {
		$values = array();

		foreach ( $fields as [ $field, $value ] ) {
			if ( $field === $name ) {
				$values[] = $value;
			}
		}

		return $values;
	}

	/**
	 * Fields from the browser: name and value pairs of the form, without those of the page.
	 *
	 * @param array<mixed> $fields Raw pairs.
	 * @return list<array{0: string, 1: string}>
	 */
	public static function clean_fields( array $fields ): array {
		$clean = array();

		foreach ( $fields as $pair ) {
			if ( ! is_array( $pair ) || ! is_string( $pair[0] ?? null ) || ! is_scalar( $pair[1] ?? null ) ) {
				continue;
			}

			$name = $pair[0];

			if ( 1 !== preg_match( '/^[a-z][a-z0-9_]{0,63}(\[\])?$/', $name ) || in_array( rtrim( $name, '[]' ), self::SKIP, true ) ) {
				continue;
			}

			$clean[] = array( $name, substr( (string) $pair[1], 0, 4096 ) );

			if ( count( $clean ) >= self::MAX_FIELDS ) {
				break;
			}
		}

		return $clean;
	}

	/**
	 * Entry with known keys and types.
	 *
	 * @param array<mixed> $entry Raw entry.
	 * @return array{id: string, connection: string, direction: string, name: string, fields: list<array{0: string, 1: string}>, created: int, updated: int}
	 */
	private static function clean( array $entry ): array {
		return array(
			'id'         => is_string( $entry['id'] ?? null ) ? $entry['id'] : '',
			'connection' => is_string( $entry['connection'] ?? null ) ? $entry['connection'] : '',
			'direction'  => 'push' === ( $entry['direction'] ?? '' ) ? 'push' : 'pull',
			'name'       => is_string( $entry['name'] ?? null ) ? mb_substr( $entry['name'], 0, 100 ) : '',
			'fields'     => self::clean_fields( is_array( $entry['fields'] ?? null ) ? $entry['fields'] : array() ),
			'created'    => is_int( $entry['created'] ?? null ) ? $entry['created'] : 0,
			'updated'    => is_int( $entry['updated'] ?? null ) ? $entry['updated'] : 0,
		);
	}

	/**
	 * Stores the list.
	 *
	 * @param list<array{id: string, connection: string, direction: string, name: string, fields: list<array{0: string, 1: string}>, created: int, updated: int}> $entries Saved settings.
	 */
	private static function write( array $entries ): void {
		if ( array() === $entries ) {
			delete_option( self::OPTION );
			return;
		}

		update_option( self::OPTION, $entries, false );
	}
}
