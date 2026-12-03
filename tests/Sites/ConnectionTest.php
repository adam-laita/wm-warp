<?php
/**
 * Tests of the name and environment of a connected site.
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Tests\Sites;

use PHPUnit\Framework\TestCase;
use WM\Warp\Sites\Connection;

/**
 * Connection: own name before the name of the other site, label of the environment.
 */
final class ConnectionTest extends TestCase {

	/**
	 * Connection with a name, own name and environment.
	 *
	 * @param string $label       Own name.
	 * @param string $environment Environment.
	 */
	private static function connection( string $label, string $environment ): Connection {
		return new Connection( 'id', 'site', 'https://example.com', '', 'Example', 'secret', 1, remote: array(), label: $label, environment: $environment );
	}

	/**
	 * The own name wins; without it the name of the other site is shown.
	 */
	public function test_display_name(): void {
		$this->assertSame( 'Example', self::connection( '', '' )->display_name() );
		$this->assertSame( 'Shop production', self::connection( 'Shop production', '' )->display_name() );
	}

	/**
	 * Known environments have a label, anything else none.
	 */
	public function test_environment_label(): void {
		$this->assertSame( 'Production', self::connection( '', Connection::PRODUCTION )->environment_label() );
		$this->assertSame( 'Development', self::connection( '', Connection::DEVELOPMENT )->environment_label() );
		$this->assertSame( '', self::connection( '', '' )->environment_label() );
		$this->assertSame( '', self::connection( '', 'live' )->environment_label() );
	}
}
