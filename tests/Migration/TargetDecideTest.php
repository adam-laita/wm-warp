<?php
/**
 * Tests of Target::decide().
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Tests\Migration;

use PHPUnit\Framework\TestCase;
use WM\Warp\Migration\Target;

/**
 * Confirm and Undo of a run on the target: waiting, ended earlier, unknown.
 */
final class TargetDecideTest extends TestCase {

	/**
	 * A waiting run gets what was asked for.
	 */
	public function test_waiting_run_follows_the_command(): void {
		$this->assertSame(
			array(
				'outcome' => Target::ROLLED_BACK,
				'earlier' => false,
			),
			Target::decide( 'rollback', true, null )
		);
		$this->assertSame(
			array(
				'outcome' => Target::CONFIRMED,
				'earlier' => false,
			),
			Target::decide( 'confirm', true, null )
		);
	}

	/**
	 * A run that ended earlier reports how, whatever was asked for.
	 */
	public function test_ended_run_reports_its_outcome(): void {
		$this->assertSame(
			array(
				'outcome' => Target::ROLLED_BACK,
				'earlier' => true,
			),
			Target::decide( 'rollback', false, Target::ROLLED_BACK )
		);
		$this->assertSame(
			array(
				'outcome' => Target::ROLLED_BACK,
				'earlier' => true,
			),
			Target::decide( 'confirm', false, Target::ROLLED_BACK )
		);
		$this->assertSame(
			array(
				'outcome' => Target::CONFIRMED,
				'earlier' => true,
			),
			Target::decide( 'rollback', false, Target::CONFIRMED )
		);
	}

	/**
	 * An unknown run can be confirmed (nothing changes) but not undone.
	 */
	public function test_unknown_run(): void {
		$this->assertSame(
			array(
				'outcome' => Target::CONFIRMED,
				'earlier' => false,
			),
			Target::decide( 'confirm', false, null )
		);

		$this->expectException( \UnexpectedValueException::class );
		Target::decide( 'rollback', false, null );
	}
}
