<?php
/**
 * Test bootstrap: Composer autoloader and minimal stand-ins for WordPress functions used by pure classes.
 *
 * @package WM\Warp
 */

declare(strict_types=1);

require dirname( __DIR__ ) . '/vendor/autoload.php';

if ( ! function_exists( 'wp_json_encode' ) ) {
	/**
	 * Stand-in for wp_json_encode().
	 *
	 * @param mixed $value Value.
	 * @param int   $flags Flags.
	 * @return string|false
	 */
	function wp_json_encode( $value, $flags = 0 ) {
		return json_encode( $value, $flags ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
	}
}

if ( ! function_exists( 'wp_parse_url' ) ) {
	/**
	 * Stand-in for wp_parse_url().
	 *
	 * @param string $url       URL.
	 * @param int    $component Component.
	 * @return mixed
	 */
	function wp_parse_url( $url, $component = -1 ) {
		return parse_url( $url, $component ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
	}
}

if ( ! function_exists( '__' ) ) {
	/**
	 * Stand-in for __(): returns the text untranslated.
	 *
	 * @param string $text   Text.
	 * @param string $domain Text domain.
	 */
	function __( $text, $domain = 'default' ): string { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.FunctionNameInvalid -- Stand-in for the WordPress function.
		unset( $domain );

		return $text;
	}
}

if ( ! function_exists( 'sanitize_key' ) ) {
	/**
	 * Stand-in for sanitize_key().
	 *
	 * @param string $key Key.
	 */
	function sanitize_key( $key ): string {
		return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
	}
}

if ( ! function_exists( 'sanitize_text_field' ) ) {
	/**
	 * Stand-in for sanitize_text_field(): one line without tags and surrounding spaces.
	 *
	 * @param string $text Text.
	 */
	function sanitize_text_field( $text ): string {
		return trim( (string) preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $text ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags
	}
}

if ( ! function_exists( 'sanitize_textarea_field' ) ) {
	/**
	 * Stand-in for sanitize_textarea_field(): text without tags, lines kept.
	 *
	 * @param string $text Text.
	 */
	function sanitize_textarea_field( $text ): string {
		return trim( strip_tags( (string) $text ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags
	}
}

if ( ! function_exists( 'absint' ) ) {
	/**
	 * Stand-in for absint().
	 *
	 * @param mixed $value Value.
	 * @return int<0, max>
	 */
	function absint( $value ): int {
		return abs( (int) $value );
	}
}

require __DIR__ . '/stubs/wp-cli-utils.php';
