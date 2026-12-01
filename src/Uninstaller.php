<?php
/**
 * Removal of the plugin's data.
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp;

use WM\Warp\Backup\Backups;
use WM\Warp\Database\TableNames;
use WM\Warp\Files\Groups;

/**
 * Deletes everything Warp keeps on a site when the plugin is deleted in WordPress (uninstall.php):
 * options and transients, the folder wp-content/wm-warp (logs, runs, packages, nonces), the must-use
 * loader, the daily task and what an unconfirmed migration set aside (tables and staging folders).
 *
 * Deleting the plugin gives up Undo of a migration waiting for confirmation, just as Confirm does.
 */
final class Uninstaller {

	/**
	 * Option names owned by Warp (LIKE patterns).
	 */
	private const OPTION_PATTERNS = array(
		'wm\_warp\_%',
		'\_transient\_wm\_warp\_%',
		'\_transient\_timeout\_wm\_warp\_%',
		'\_site\_transient\_wm\_warp\_%',
		'\_site\_transient\_timeout\_wm\_warp\_%',
	);

	/**
	 * Removes the data of Warp from this site, or from every site of a network.
	 */
	public static function run(): void {
		Loader::remove();

		if ( is_multisite() ) {
			foreach ( get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			) as $site_id ) {
				switch_to_blog( (int) $site_id );
				self::site();
				restore_current_blog();
			}
			self::network_options();
		} else {
			self::site();
		}

		self::tables();
		self::remove_tree( trailingslashit( WP_CONTENT_DIR ) . 'wm-warp' );

		// Backups left next to the WordPress folder by Warp 0.7.0; those in wp-content/wm-warp went above.
		$outside = Backups::legacy_path();
		if ( null !== $outside ) {
			self::remove_tree( rtrim( $outside, '/' ) );
		}
	}

	/**
	 * Options, the daily task and staging folders of the current site.
	 */
	private static function site(): void {
		global $wpdb;

		wp_clear_scheduled_hook( Maintenance::HOOK );

		foreach ( self::OPTION_PATTERNS as $pattern ) {
			foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $pattern ) ) as $name ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Listing the plugin's own options once.
				delete_option( (string) $name );
			}
		}

		foreach ( array( Groups::UPLOADS, Groups::THEMES, Groups::PLUGINS ) as $group ) {
			$root    = Groups::root( $group );
			$staging = glob( $root . '/' . Groups::STAGING_PREFIX . '*', GLOB_ONLYDIR );

			foreach ( false === $staging ? array() : $staging as $dir ) {
				self::remove_tree( $dir );
			}
		}
	}

	/**
	 * Network options of a multisite (site transients are stored there).
	 */
	private static function network_options(): void {
		global $wpdb;

		foreach ( self::OPTION_PATTERNS as $pattern ) {
			foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT meta_key FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s", $pattern ) ) as $name ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Listing the plugin's own network options once.
				delete_site_option( (string) $name );
			}
		}
	}

	/**
	 * Temporary and set-aside tables of this installation. Tables of another installation sharing the
	 * database (another table prefix) are left alone.
	 */
	private static function tables(): void {
		global $wpdb;

		foreach ( array( TableNames::TEMP_PREFIX, TableNames::BACKUP_PREFIX, TableNames::SCAN_PREFIX ) as $prefix ) {
			$like = $wpdb->esc_like( $prefix . $wpdb->base_prefix ) . '%';

			foreach ( $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $like ) ) as $table ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Finding the plugin's own leftover tables.
				$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', (string) $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Name read from SHOW TABLES.
			}
		}
	}

	/**
	 * Deletes a folder with its content; links are removed, never followed.
	 *
	 * @param string $dir Folder.
	 */
	private static function remove_tree( string $dir ): void {
		if ( is_link( $dir ) ) {
			wp_delete_file( $dir );
			return;
		}

		if ( ! is_dir( $dir ) ) {
			return;
		}

		$items = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ( $items as $item ) {
			if ( ! $item instanceof \SplFileInfo ) {
				continue;
			}
			$path = $item->getPathname();
			if ( $item->isDir() && ! $item->isLink() ) {
				rmdir( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Plugin's own folder.
			} else {
				wp_delete_file( $path );
			}
		}

		rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Plugin's own folder.
	}
}
