<?php
/**
 * Tests for the choices of wp warp backup create.
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Tests\Cli;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WM\Warp\Backup\Backups;
use WM\Warp\Cli\BackupCommand;

/**
 * Without options the whole site is backed up; options of one kind choose that kind; --keep counts
 * only backups of the same kind made from WP-CLI.
 */
final class BackupCommandTest extends TestCase {

	/**
	 * Options and the kind of backup they mean.
	 *
	 * @return array<string, array{0: array<string, string|bool>, 1: string}>
	 */
	public static function kinds(): array {
		return array(
			'nothing'            => array( array(), Backups::COMPLETE ),
			'note only'          => array( array( 'note' => 'Before' ), Backups::COMPLETE ),
			'database'           => array( array( 'database' => true ), Backups::DATABASE ),
			'tables'             => array( array( 'tables' => 'prefix' ), Backups::DATABASE ),
			'no compress'        => array( array( 'compress' => false ), Backups::DATABASE ),
			'files'              => array( array( 'files' => true ), Backups::FILES ),
			'preset'             => array( array( 'preset' => 'media' ), Backups::FILES ),
			'media filter'       => array( array( 'media-skip' => 'video' ), Backups::FILES ),
			'database flag'      => array(
				array(
					'database' => true,
					'tables'   => 'all',
				),
				Backups::DATABASE,
			),
			'older type'         => array(
				array(
					'type'   => 'files',
					'preset' => 'code',
				),
				Backups::FILES,
			),
			'older complete'     => array( array( 'type' => 'complete' ), Backups::COMPLETE ),
			'same flag and type' => array(
				array(
					'type'     => 'database',
					'database' => true,
				),
				Backups::DATABASE,
			),
		);
	}

	/**
	 * The kind follows the flags, the older --type and the options of one kind.
	 *
	 * @param array<string, string|bool> $assoc_args Options.
	 * @param string                     $expected   Kind.
	 */
	#[DataProvider( 'kinds' )]
	public function test_kind( array $assoc_args, string $expected ): void {
		$this->assertSame( $expected, BackupCommand::kind( $assoc_args ) );
	}

	/**
	 * Options that do not fit together.
	 *
	 * @return array<string, array{0: array<string, string|bool>}>
	 */
	public static function conflicts(): array {
		return array(
			'both flags'           => array(
				array(
					'database' => true,
					'files'    => true,
				),
			),
			'flag and other type'  => array(
				array(
					'database' => true,
					'type'     => 'files',
				),
			),
			'database with preset' => array(
				array(
					'database' => true,
					'preset'   => 'media',
				),
			),
			'files with tables'    => array(
				array(
					'files'  => true,
					'tables' => 'all',
				),
			),
			'options of both'      => array(
				array(
					'tables' => 'all',
					'preset' => 'media',
				),
			),
			'complete with tables' => array(
				array(
					'type'   => 'complete',
					'tables' => 'all',
				),
			),
			'unknown type'         => array( array( 'type' => 'everything' ) ),
		);
	}

	/**
	 * Options that do not fit together end with an error before anything is backed up.
	 *
	 * @param array<string, string|bool> $assoc_args Options.
	 */
	#[DataProvider( 'conflicts' )]
	public function test_kind_conflicts( array $assoc_args ): void {
		$this->expectException( \InvalidArgumentException::class );
		BackupCommand::kind( $assoc_args );
	}

	/**
	 * --keep counts the backups of the same type and preset made from WP-CLI, newest first.
	 */
	public function test_same_kind(): void {
		$backup  = static fn( string $id, string $type, string $preset, string $by ): array => array(
			'id'       => $id,
			'path'     => '/backups/' . $id,
			'size'     => 1,
			'manifest' => array(
				'type'   => $type,
				'preset' => $preset,
				'by'     => $by,
			),
		);
		$backups = array(
			$backup( 'a', 'database', '', 'WP-CLI' ),
			$backup( 'b', 'database', '', 'admin' ),
			$backup( 'c', 'files', 'media', 'WP-CLI' ),
			$backup( 'd', 'database', '', 'WP-CLI' ),
			$backup( 'e', 'files', 'code', 'WP-CLI' ),
			$backup( 'f', 'files', 'media', 'WP-CLI' ),
		);

		$this->assertSame(
			array( 'a', 'd' ),
			array_column(
				BackupCommand::same_kind(
					array(
						'type' => 'database',
						'by'   => 'WP-CLI',
					),
					$backups
				),
				'id'
			)
		);
		$this->assertSame(
			array( 'c', 'f' ),
			array_column(
				BackupCommand::same_kind(
					array(
						'type'   => 'files',
						'preset' => 'media',
					),
					$backups
				),
				'id'
			)
		);
	}
}
