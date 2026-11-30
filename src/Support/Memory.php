<?php
/**
 * Memory of requests that move data.
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Support;

/**
 * Prepares a request that moves a lot of data (a migration step, a chunk for the other site, SQL conversion).
 */
final class Memory {

	/**
	 * Raises the memory limit like other admin tasks and stops Query Monitor for this request: it keeps
	 * every query with a backtrace including arguments, i.e. all rows of the step, until the memory runs out.
	 */
	public static function prepare(): void {
		wp_raise_memory_limit( 'admin' );
		do_action( 'qm/cease' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound, WordPress.NamingConventions.ValidHookName.UseUnderscores -- Documented action of Query Monitor.
	}
}
