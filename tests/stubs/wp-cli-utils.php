<?php
/**
 * Stand-in for the flag helper of WP-CLI, for tests of the command options outside WP-CLI.
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WP_CLI\Utils;

if ( ! function_exists( 'WP_CLI\Utils\get_flag_value' ) ) {
	/**
	 * Stand-in for WP_CLI\Utils\get_flag_value().
	 *
	 * @param array<string, mixed> $assoc_args    Options.
	 * @param string               $flag          Name of the flag.
	 * @param mixed                $default_value Default.
	 * @return mixed
	 */
	function get_flag_value( $assoc_args, $flag, $default_value = null ) {
		return $assoc_args[ $flag ] ?? $default_value;
	}
}
