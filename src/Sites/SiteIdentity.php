<?php
/**
 * Identity of this site.
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Sites;

use WM\Warp\Protocol;
use WM\Warp\Security\Crypto;
use WM\Warp\Security\Vault;

/**
 * Site ID and pairing secret of this site, and the key built from them.
 */
final class SiteIdentity {

	public const OPTION = 'wm_warp_site';

	/**
	 * Vault for the pairing secret.
	 *
	 * @var Vault
	 */
	private Vault $vault;

	/**
	 * Constructor.
	 *
	 * @param Vault $vault Vault.
	 */
	public function __construct( Vault $vault ) {
		$this->vault = $vault;
	}

	/**
	 * Site ID (32 hex characters), created on first use.
	 */
	public function site_id(): string {
		return $this->data()['id'];
	}

	/**
	 * Pairing secret, created on first use.
	 *
	 * When the stored secret cannot be opened (the salts in wp-config.php changed), a new one is created;
	 * the old key then stops working, which is the same as generating a new key.
	 */
	public function pairing_secret(): string {
		$data   = $this->data();
		$secret = $this->vault->open( $data['secret'] );

		if ( null === $secret ) {
			$secret = $this->regenerate();
		}

		return $secret;
	}

	/**
	 * Key of this site for connecting another site.
	 */
	public function key(): PairingKey {
		return new PairingKey(
			home_url(),
			self::own_rest_url(),
			$this->site_id(),
			$this->pairing_secret()
		);
	}

	/**
	 * REST base URL of the Warp API of this site, with a trailing slash.
	 *
	 * Not rest_url(): language plugins add the language of the admin to it (WPML: /en/wp-json/), and
	 * such an address may not answer at all. The address is built like rest_url() from the stored home.
	 */
	private static function own_rest_url(): string {
		global $wp_rewrite;

		$prefix = rest_get_url_prefix();

		if ( $wp_rewrite instanceof \WP_Rewrite && $wp_rewrite->using_index_permalinks() ) {
			$prefix = $wp_rewrite->index . '/' . $prefix;
		}

		$pretty = '' !== get_option( 'permalink_structure', '' );
		$home   = (string) get_option( 'home' );

		if ( is_ssl() ) {
			$home = set_url_scheme( $home, 'https' ); // The same rule as for the home URL.
		}

		return self::rest_base( $home, $prefix, $pretty );
	}

	/**
	 * REST base URL of the Warp API, with a trailing slash.
	 *
	 * @param string $home   Home URL of the site.
	 * @param string $prefix REST prefix (wp-json, or index.php/wp-json).
	 * @param bool   $pretty Whether the site uses pretty permalinks.
	 */
	public static function rest_base( string $home, string $prefix, bool $pretty ): string {
		$home = rtrim( $home, '/' );
		$path = '/' . Protocol::REST_NAMESPACE . '/';

		if ( $pretty ) {
			return $home . '/' . trim( $prefix, '/' ) . $path;
		}

		return $home . '/index.php?rest_route=' . $path;
	}

	/**
	 * Creates a new pairing secret. The old key stops working; existing connections keep working.
	 *
	 * @return string New secret.
	 */
	public function regenerate(): string {
		$data           = $this->data();
		$secret         = Crypto::random_secret();
		$data['secret'] = $this->vault->seal( $secret );
		update_option( self::OPTION, $data, false );

		return $secret;
	}

	/**
	 * Stored data, created on first use.
	 *
	 * @return array{id: string, secret: string}
	 */
	private function data(): array {
		$data = get_option( self::OPTION );

		if ( is_array( $data ) && isset( $data['id'], $data['secret'] ) && is_string( $data['id'] ) && is_string( $data['secret'] ) ) {
			return array(
				'id'     => $data['id'],
				'secret' => $data['secret'],
			);
		}

		$data = array(
			'id'     => bin2hex( random_bytes( 16 ) ),
			'secret' => $this->vault->seal( Crypto::random_secret() ),
		);
		update_option( self::OPTION, $data, false );

		return $data;
	}
}
