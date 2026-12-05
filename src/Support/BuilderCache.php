<?php
/**
 * Caches of page builders after a migration.
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Support;

/**
 * Clears what page builders generate from their data, so the site builds it again from the migrated
 * database: generated CSS files with addresses written in them and cached HTML of elements, partly
 * stored in base64, which no find & replace reaches (test 2026-12-03, docs/build-plan.md 4.3).
 *
 * Elementor: the same as its Tools → Regenerate CSS & Data (Files\Manager::clear_cache()), written
 * without Elementor, because the steps of a migration run without other plugins.
 * Oxygen 6 and Breakdance: the same as their clearing of the CSS cache after an update
 * (clearAllCssCachesAndDeleteCachedFiles()); both build a missing cache again when a page is shown.
 * Bricks does not build a missing CSS file again (the page would lose its styles), so its own
 * regeneration of all CSS files runs instead, scheduled in WP-Cron (test 2026-12-05, 10.5).
 */
final class BuilderCache {

	/**
	 * Post meta Elementor builds again: CSS of a post, cached HTML of elements, assets of a page.
	 */
	private const ELEMENTOR_META = array( '_elementor_css', '_elementor_element_cache', '_elementor_page_assets' );

	/**
	 * Options Elementor builds again: breakpoint CSS files, assets data.
	 */
	private const ELEMENTOR_OPTIONS = array( 'elementor-custom-breakpoints-files', '_elementor_assets_data' );

	/**
	 * Folder of Elementor's generated CSS inside uploads.
	 */
	private const ELEMENTOR_CSS_DIR = 'elementor/css';

	/**
	 * Oxygen 6 and Breakdance (the same code, different prefixes): post meta of the CSS cache, options of
	 * the global CSS cache and the folder of generated CSS inside uploads.
	 */
	private const BREAKDANCE_META    = array( '_oxygen_css_file_paths_cache', '_oxygen_dependency_cache', '_breakdance_css_file_paths_cache', '_breakdance_dependency_cache' );
	private const BREAKDANCE_OPTIONS = array( 'oxygen_global_css_cache', 'oxygen_dependency_cache', 'breakdance_global_css_cache', 'breakdance_dependency_cache' );
	private const BREAKDANCE_CSS_DIR = array( 'oxygen/css', 'breakdance/css' );

	/**
	 * Bricks: folder of generated CSS inside uploads and the WP-Cron event of its regeneration.
	 */
	private const BRICKS_CSS_DIR    = 'bricks/css';
	private const BRICKS_REGENERATE = 'bricks_regenerate_css_files';

	/**
	 * Clears the caches; a failure is only logged, the migration itself is done.
	 *
	 * @param string               $action  Action for the log ("push", "pull", "import", "rollback"…).
	 * @param array<string, mixed> $context Context for the log (run etc.).
	 * @return int Deleted files and meta rows.
	 */
	public static function clear( string $action, array $context = array() ): int {
		try {
			// The options in memory are from before the swap of tables: the schedule of WP-Cron is read anew.
			wp_cache_flush();

			$uploads = trailingslashit( (string) wp_upload_dir( null, false )['basedir'] );
			$cleared = self::delete_files( $uploads . self::ELEMENTOR_CSS_DIR );

			foreach ( self::BREAKDANCE_CSS_DIR as $dir ) {
				$cleared += self::delete_files( $uploads . $dir );
			}

			foreach ( array_merge( self::ELEMENTOR_META, self::BREAKDANCE_META ) as $key ) {
				$cleared += self::delete_meta( $key );
			}

			foreach ( array_merge( self::ELEMENTOR_OPTIONS, self::BREAKDANCE_OPTIONS ) as $option ) {
				delete_option( $option );
			}

			// Bricks regenerates its CSS files with the migrated data on the next run of WP-Cron.
			if ( is_dir( $uploads . self::BRICKS_CSS_DIR ) && false === wp_next_scheduled( self::BRICKS_REGENERATE ) ) {
				wp_schedule_single_event( time(), self::BRICKS_REGENERATE );
			}

			return $cleared;
		} catch ( \Throwable $error ) {
			Log::exception( $action, $error, $context + array( 'step' => 'builder_cache' ), __( 'The cache of the page builder could not be cleared. Regenerate it in the builder (Elementor: Tools → Regenerate CSS & Data; Bricks: Settings → Performance → Regenerate CSS files).', 'wm-warp' ) );

			return 0;
		}
	}

	/**
	 * Deletes the files directly in a folder; subfolders stay.
	 *
	 * @param string $dir Folder.
	 * @return int Deleted files.
	 */
	public static function delete_files( string $dir ): int {
		$paths = is_dir( $dir ) ? glob( rtrim( $dir, '/\\' ) . '/*' ) : false;

		if ( false === $paths ) {
			return 0;
		}

		$deleted = 0;

		foreach ( $paths as $path ) {
			// A file that vanished in the meantime (another request) is not an error.
			if ( is_file( $path ) && @unlink( $path ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Generated cache file; a failure is counted, not reported.
				++$deleted;
			}
		}

		return $deleted;
	}

	/**
	 * Deletes all post meta with a key.
	 *
	 * @param string $key Meta key.
	 * @return int Deleted rows.
	 */
	private static function delete_meta( string $key ): int {
		global $wpdb;

		// One query instead of delete_post_meta_by_key(), which loads every row first.
		$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key = %s", $key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Cache rows of a page builder; the object cache is flushed by the caller.

		return is_int( $deleted ) ? $deleted : 0;
	}
}
