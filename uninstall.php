<?php
/**
 * Runs when the plugin is deleted in WordPress: removes the plugin's data.
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp;

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// The main plugin file is not loaded during uninstall; load the classes from src/ the same way.
spl_autoload_register(
	static function ( string $class_name ): void {
		$prefix = __NAMESPACE__ . '\\';

		if ( ! str_starts_with( $class_name, $prefix ) ) {
			return;
		}

		$file = __DIR__ . '/src/' . str_replace( '\\', '/', substr( $class_name, strlen( $prefix ) ) ) . '.php';

		if ( is_readable( $file ) ) {
			require $file;
		}
	}
);

Uninstaller::run();
