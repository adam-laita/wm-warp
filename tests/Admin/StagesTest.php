<?php
/**
 * Tests for the stages of a running migration.
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Tests\Admin;

use PHPUnit\Framework\TestCase;
use WM\Warp\Admin\MigrationAjax;

/**
 * Which stage is pending, active or done.
 */
final class StagesTest extends TestCase {

	/**
	 * State of a migration with the database, media and plugins.
	 *
	 * @param string               $phase  Runner phase.
	 * @param array<string, mixed> $files  File state overrides.
	 * @param string               $status Runner status.
	 * @return array<string, mixed>
	 */
	private function state( string $phase, array $files = array(), string $status = 'running' ): array {
		return array(
			'status'   => $status,
			'phase'    => $phase,
			'database' => true,
			'files'    => $files + array(
				'jobs'    => array( array( 'group' => 'uploads' ), array( 'group' => 'plugins' ) ),
				'step'    => 'scan',
				'job'     => 0,
				'current' => 0,
			),
		);
	}

	/**
	 * Status of every stage.
	 *
	 * @param array<string, mixed> $state State.
	 * @return array<string, string>
	 */
	private function statuses( array $state ): array {
		$result = array();

		foreach ( MigrationAjax::stages( $state ) as $stage ) {
			$result[ $stage['label'] ] = $stage['status'];
		}

		return $result;
	}

	/**
	 * Stages in the order they run.
	 */
	public function test_order_and_start(): void {
		$this->assertSame(
			array(
				'Database'      => 'active',
				'Media Uploads' => 'pending',
				'Plugins'       => 'pending',
				'Finish'        => 'pending',
			),
			$this->statuses( $this->state( 'prepare' ) )
		);
	}

	/**
	 * Comparing: every group compared so far is active.
	 */
	public function test_scan(): void {
		$this->assertSame(
			array(
				'Database'      => 'done',
				'Media Uploads' => 'active',
				'Plugins'       => 'active',
				'Finish'        => 'pending',
			),
			$this->statuses( $this->state( 'files', array( 'job' => 1 ) ) )
		);
	}

	/**
	 * Transfer: groups go one after another.
	 */
	public function test_transfer(): void {
		$this->assertSame(
			array(
				'Database'      => 'done',
				'Media Uploads' => 'done',
				'Plugins'       => 'active',
				'Finish'        => 'pending',
			),
			$this->statuses(
				$this->state(
					'files',
					array(
						'step'    => 'transfer',
						'current' => 1,
					)
				)
			)
		);
	}

	/**
	 * Replacing files and tables, then the end.
	 */
	public function test_finish_and_done(): void {
		$this->assertSame( 'active', $this->statuses( $this->state( 'swap' ) )['Finish'] );
		$this->assertSame( 'done', $this->statuses( $this->state( 'files', array( 'step' => 'plan' ) ) )['Plugins'] );
		$this->assertSame( array( 'done' ), array_values( array_unique( $this->statuses( $this->state( 'done', array(), 'done' ) ) ) ) );
	}

	/**
	 * Files only: the first group starts while preparing.
	 */
	public function test_files_only(): void {
		$state             = $this->state( 'prepare' );
		$state['database'] = false;

		$this->assertSame(
			array(
				'Media Uploads' => 'active',
				'Plugins'       => 'pending',
				'Finish'        => 'pending',
			),
			$this->statuses( $state )
		);
	}
}
