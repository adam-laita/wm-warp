<?php
/**
 * Content changed on the target since the last migration (build plan 4.14, kind 4).
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Database;

use WM\Warp\Migration\History;
use WM\Warp\Migration\Runner;

/**
 * Posts, pages and other content that was changed or added on the target after the last migration
 * with the other site. A migration replaces them, so the form warns before the start; nothing is blocked.
 *
 * A migrated post keeps its time of change from the source, so a later time means a change made on
 * the target. Without an earlier migration only the last change of content on the target is known.
 */
final class ContentChanges {

	/**
	 * Most titles listed.
	 */
	public const MAX_ITEMS = 5;

	private const MAX_TITLE = 80;

	/**
	 * Time of the last finished migration of the database with a site, 0 = none.
	 *
	 * Both directions count: after a pull or a push both sites have the same content.
	 *
	 * @param list<array{direction: string, status: string, database: bool, finished: int}> $entries History of runs with the site, newest first.
	 */
	public static function last_sync( array $entries ): int {
		foreach ( $entries as $entry ) {
			if ( $entry['database'] && $entry['finished'] > 0
				&& in_array( $entry['direction'], array( Runner::PULL, Runner::PUSH ), true )
				&& in_array( $entry['status'], array( Runner::DONE, Runner::CONFIRMED ), true )
			) {
				return $entry['finished'];
			}
		}

		return 0;
	}

	/**
	 * Time of the last finished migration of the database with a connected site, 0 = none.
	 *
	 * @param string $connection Connection ID.
	 */
	public static function last_sync_with( string $connection ): int {
		return self::last_sync( History::entries( $connection ) );
	}

	/**
	 * Content of this site changed since a time.
	 *
	 * @param int $since Unix time of the last migration; 0 = only the last change.
	 * @return array{since: int, total: int, types: list<array{label: string, changed: int, added: int}>, items: list<array{title: string, label: string, modified: int, added: bool}>, last: array{title: string, label: string, modified: int}|null}
	 */
	public static function since( int $since ): array {
		global $wpdb;

		$types = self::types();
		if ( array() === $types ) {
			return self::summarize( $since, array(), array(), null );
		}

		$in    = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
		$where = "post_type IN ($in) AND post_status <> 'auto-draft'";
		$args  = array_keys( $types );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- $where holds one %s placeholder for each post type.

		if ( 0 === $since ) {
			$last = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Fresh state of the site, no cache.
				$wpdb->prepare( "SELECT post_title, post_type, post_date, post_date_gmt, post_modified, post_modified_gmt FROM {$wpdb->posts} WHERE $where ORDER BY post_modified DESC, ID DESC LIMIT 1", $args ),
				ARRAY_A
			);

			return self::summarize( 0, array(), array(), is_array( $last ) ? self::item( $last, $types, 0 ) : null );
		}

		// Drafts saved outside the editor have no GMT dates, only the local ones.
		$time    = gmdate( 'Y-m-d H:i:s', $since );
		$local   = wp_date( 'Y-m-d H:i:s', $since );
		$zero    = "'0000-00-00 00:00:00'";
		$added   = "IF(post_date_gmt = $zero, post_date > %s, post_date_gmt > %s)";
		$changed = "IF(post_modified_gmt = $zero, post_modified > %s, post_modified_gmt > %s)";
		$counts  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Fresh state of the site, no cache.
			$wpdb->prepare( "SELECT post_type, $added AS added, COUNT(*) AS count FROM {$wpdb->posts} WHERE $where AND $changed GROUP BY post_type, added", array_merge( array( $local, $time ), $args, array( $local, $time ) ) ),
			ARRAY_A
		);
		$rows    = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Fresh state of the site, no cache.
			$wpdb->prepare( "SELECT post_title, post_type, post_date, post_date_gmt, post_modified, post_modified_gmt FROM {$wpdb->posts} WHERE $where AND $changed ORDER BY post_modified DESC, ID DESC LIMIT %d", array_merge( $args, array( $local, $time, self::MAX_ITEMS ) ) ),
			ARRAY_A
		);

		// phpcs:enable

		$items = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$items[] = self::item( $row, $types, $since );
		}

		return self::summarize( $since, self::counts( is_array( $counts ) ? $counts : array(), $types ), $items, null );
	}

	/**
	 * WooCommerce orders of this site created or changed since a time; 0 without WooCommerce.
	 *
	 * A push of the database replaces them, so a push asks for an explicit confirmation. Read straight from
	 * the tables: requests of Warp load no other plugin. With HPOS the orders table is the authoritative one,
	 * otherwise the orders are posts.
	 *
	 * @param int $since Unix time of the last migration; 0 = every order.
	 */
	public static function orders( int $since ): int {
		global $wpdb;

		$time   = gmdate( 'Y-m-d H:i:s', max( 0, $since ) );
		$hidden = array( 'trash', 'auto-draft', 'wc-checkout-draft', 'checkout-draft' );
		$in     = implode( ', ', array_fill( 0, count( $hidden ), '%s' ) );
		$table  = $wpdb->prefix . 'wc_orders';

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders, WordPress.DB.DirectDatabaseQuery -- $in holds one %s placeholder for each status; fresh state of the site, no cache.
		$hpos = 'yes' === get_option( 'woocommerce_custom_orders_table_enabled' )
			&& $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );

		$count = $hpos
			? $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `$table` WHERE type = 'shop_order' AND status NOT IN ($in) AND ( date_created_gmt > %s OR date_updated_gmt > %s )", array_merge( $hidden, array( $time, $time ) ) ) )
			: $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'shop_order' AND post_status NOT IN ($in) AND ( post_date_gmt > %s OR post_modified_gmt > %s )", array_merge( $hidden, array( $time, $time ) ) ) );
		// phpcs:enable

		return (int) $count;
	}

	/**
	 * Counts by type from rows of post_type, added, count.
	 *
	 * @param array<mixed>          $rows  Rows of the query.
	 * @param array<string, string> $types Labels by post type.
	 * @return list<array{label: string, changed: int, added: int}>
	 */
	public static function counts( array $rows, array $types ): array {
		$by_type = array();

		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || ! is_string( $row['post_type'] ?? null ) ) {
				continue;
			}

			$type = $row['post_type'];
			$key  = '1' === (string) ( $row['added'] ?? '' ) ? 'added' : 'changed';

			$by_type[ $type ]        ??= array(
				'label'   => $types[ $type ] ?? $type,
				'changed' => 0,
				'added'   => 0,
			);
			$by_type[ $type ][ $key ] += (int) ( $row['count'] ?? 0 );
		}

		$list = array_values( $by_type );
		usort( $list, static fn( array $a, array $b ): int => ( $b['changed'] + $b['added'] ) <=> ( $a['changed'] + $a['added'] ) );

		return $list;
	}

	/**
	 * Result with known keys and types; also cleans the answer of the other site.
	 *
	 * @param int          $since Time of the last migration.
	 * @param array<mixed> $types Counts by type.
	 * @param array<mixed> $items Changed items, newest first.
	 * @param mixed        $last  Last change without an earlier migration.
	 * @return array{since: int, total: int, types: list<array{label: string, changed: int, added: int}>, items: list<array{title: string, label: string, modified: int, added: bool}>, last: array{title: string, label: string, modified: int}|null}
	 */
	public static function summarize( int $since, array $types, array $items, mixed $last ): array {
		$clean_types = array();
		$total       = 0;

		foreach ( $types as $type ) {
			if ( ! is_array( $type ) || ! is_string( $type['label'] ?? null ) ) {
				continue;
			}

			$changed       = max( 0, (int) ( $type['changed'] ?? 0 ) );
			$added         = max( 0, (int) ( $type['added'] ?? 0 ) );
			$total        += $changed + $added;
			$clean_types[] = array(
				'label'   => self::cut( $type['label'] ),
				'changed' => $changed,
				'added'   => $added,
			);
		}

		$clean_items = array();
		foreach ( array_slice( $items, 0, self::MAX_ITEMS ) as $item ) {
			if ( is_array( $item ) && is_string( $item['title'] ?? null ) && is_string( $item['label'] ?? null ) ) {
				$clean_items[] = array(
					'title'    => self::cut( $item['title'] ),
					'label'    => self::cut( $item['label'] ),
					'modified' => (int) ( $item['modified'] ?? 0 ),
					'added'    => true === ( $item['added'] ?? false ),
				);
			}
		}

		$clean_last = null;
		if ( is_array( $last ) && is_string( $last['title'] ?? null ) && is_string( $last['label'] ?? null ) ) {
			$clean_last = array(
				'title'    => self::cut( $last['title'] ),
				'label'    => self::cut( $last['label'] ),
				'modified' => (int) ( $last['modified'] ?? 0 ),
			);
		}

		return array(
			'since' => max( 0, $since ),
			'total' => $total,
			'types' => $clean_types,
			'items' => $clean_items,
			'last'  => $clean_last,
		);
	}

	/**
	 * Post types of content with their names: those shown in the administration.
	 *
	 * @return array<string, string> Plural names by post type.
	 */
	private static function types(): array {
		$types = array();

		foreach ( get_post_types( array( 'show_ui' => true ), 'objects' ) as $type => $object ) {
			if ( 'revision' === $type ) {
				continue;
			}

			$name           = $object->labels->name ?? '';
			$types[ $type ] = is_string( $name ) && '' !== $name ? $name : $type;
		}

		return $types;
	}

	/**
	 * One changed item.
	 *
	 * @param array<mixed>          $row   Row of the posts table.
	 * @param array<string, string> $types Labels by post type.
	 * @param int                   $since Time of the last migration.
	 * @return array{title: string, label: string, modified: int, added: bool}
	 */
	private static function item( array $row, array $types, int $since ): array {
		$type    = is_string( $row['post_type'] ?? null ) ? $row['post_type'] : '';
		$created = self::time( $row['post_date_gmt'] ?? '', $row['post_date'] ?? '' );

		return array(
			'title'    => is_string( $row['post_title'] ?? null ) ? $row['post_title'] : '',
			'label'    => $types[ $type ] ?? $type,
			'modified' => self::time( $row['post_modified_gmt'] ?? '', $row['post_modified'] ?? '' ),
			'added'    => $since > 0 && $created > $since,
		);
	}

	/**
	 * Unix time of a date of the database: the GMT one, or the local one when the GMT one is empty; 0 when both are.
	 *
	 * @param mixed $gmt   GMT date.
	 * @param mixed $local Local date in the time zone of the site.
	 */
	private static function time( mixed $gmt, mixed $local ): int {
		if ( is_string( $gmt ) && '' !== $gmt && ! str_starts_with( $gmt, '0000' ) ) {
			$time = strtotime( $gmt . ' UTC' );

			return false === $time ? 0 : $time;
		}

		if ( is_string( $local ) && '' !== $local && ! str_starts_with( $local, '0000' ) ) {
			$time = strtotime( get_gmt_from_date( $local ) . ' UTC' );

			return false === $time ? 0 : $time;
		}

		return 0;
	}

	/**
	 * Text shortened for the form.
	 *
	 * @param string $text Text.
	 */
	private static function cut( string $text ): string {
		$text = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );

		return mb_strlen( $text ) > self::MAX_TITLE ? rtrim( mb_substr( $text, 0, self::MAX_TITLE - 1 ) ) . '…' : $text;
	}
}
