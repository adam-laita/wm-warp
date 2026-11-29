<?php
/**
 * Tests for writing and reading ZIP packages.
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Tests\Package;

use PHPUnit\Framework\TestCase;
use WM\Warp\Package\ZipReader;
use WM\Warp\Package\ZipWriter;

/**
 * A package written in steps is a valid ZIP that other tools and our reader open.
 */
final class ZipTest extends TestCase {

	/**
	 * Path of the archive of the current test.
	 *
	 * @var string
	 */
	private string $path = '';

	/**
	 * Creates a temporary path.
	 */
	protected function setUp(): void {
		$this->path = sys_get_temp_dir() . '/wm-warp-zip-' . bin2hex( random_bytes( 4 ) ) . '.zip';
	}

	/**
	 * Removes the archive.
	 */
	protected function tearDown(): void {
		foreach ( array( $this->path, $this->path . '.cd' ) as $file ) {
			if ( is_file( $file ) ) {
				unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			}
		}
	}

	/**
	 * Whole, deflated and streamed entries survive, written across several "steps".
	 */
	public function test_round_trip_across_steps(): void {
		$text   = str_repeat( 'Žluťoučký kůň úpěl ďábelské ódy. ', 2000 );
		$binary = random_bytes( 5000 );
		$large  = random_bytes( 300000 );

		$writer = new ZipWriter( ZipWriter::create( $this->path ) );
		$first  = $writer->add( 'files/uploads/a.txt', $text, 1700000000, true, array( 'kind' => 'file' ) );
		$writer->add( 'files/uploads/empty.txt', '', 1700000000, true );
		$writer->add( 'database/wp_posts/1.rows', $binary, 1700000000, true );

		// A new request continues from the saved state.
		$writer = new ZipWriter( $writer->state() );
		$writer->begin( 'files/uploads/big/video.bin', strlen( $large ), 1700000500, array( 'hash' => 'x' ) );
		self::assertFalse( $writer->append( 0, substr( $large, 0, 100000 ) ) );

		$writer = new ZipWriter( $writer->state() );
		// A repeated part is skipped.
		self::assertFalse( $writer->append( 0, substr( $large, 0, 100000 ) ) );
		self::assertFalse( $writer->append( 100000, substr( $large, 100000, 100000 ) ) );
		self::assertTrue( $writer->append( 200000, substr( $large, 200000 ) ) );
		self::assertNull( $writer->open_entry() );

		$records = $writer->records();
		self::assertCount( 4, $records );
		self::assertSame( array( 'hash' => 'x' ), $records[3]['meta'] );
		self::assertSame( ZipWriter::DEFLATED, $first['method'] );

		$writer->close();
		self::assertFileDoesNotExist( $this->path . '.cd' );

		$reader  = new ZipReader( $this->path );
		$entries = $reader->entries();

		self::assertSame( array( 'files/uploads/a.txt', 'files/uploads/empty.txt', 'database/wp_posts/1.rows', 'files/uploads/big/video.bin' ), array_keys( $entries ) );
		self::assertSame( $text, $reader->read( $entries['files/uploads/a.txt'] ) );
		self::assertSame( '', $reader->read( $entries['files/uploads/empty.txt'] ) );
		self::assertSame( $binary, $reader->read( $entries['database/wp_posts/1.rows'] ) );
		self::assertSame( $large, $reader->read( $entries['files/uploads/big/video.bin'] ) );
		self::assertSame( $first['data'], $reader->data_offset( $entries['files/uploads/a.txt'] ) );

		$offset = $reader->data_offset( $entries['files/uploads/big/video.bin'] );
		self::assertSame( substr( $large, 1000, 500 ), $reader->range( $offset + 1000, 500 ) );
		self::assertSame( hash( 'xxh128', $large ), $reader->hash_range( $offset, strlen( $large ) ) );
	}

	/**
	 * Bytes written by a step that died before its state was saved are cut away.
	 */
	public function test_unsaved_bytes_are_cut(): void {
		$writer = new ZipWriter( ZipWriter::create( $this->path ) );
		$writer->add( 'a.txt', 'first', 1700000000, false );
		$saved = $writer->state();

		$writer->add( 'b.txt', 'lost', 1700000000, false );

		$writer = new ZipWriter( $saved );
		$writer->add( 'c.txt', 'second', 1700000000, false );
		$writer->close();

		$reader = new ZipReader( $this->path );
		self::assertSame( array( 'a.txt', 'c.txt' ), array_keys( $reader->entries() ) );
	}

	/**
	 * ZipArchive opens the package and checks every CRC.
	 */
	public function test_zip_archive_opens_the_package(): void {
		if ( ! class_exists( \ZipArchive::class ) ) {
			self::markTestSkipped( 'ZipArchive is not available.' );
		}

		$writer = new ZipWriter( ZipWriter::create( $this->path ) );
		$writer->add( 'README.md', "# Package\n", 1700000000, true );
		$writer->begin( 'files/x.bin', 10, 1700000000 );
		$writer->append( 0, '0123456789' );
		$writer->close();

		$zip = new \ZipArchive();
		self::assertTrue( $zip->open( $this->path, \ZipArchive::CHECKCONS ) );
		self::assertSame( "# Package\n", $zip->getFromName( 'README.md' ) );
		self::assertSame( '0123456789', $zip->getFromName( 'files/x.bin' ) );
		$zip->close();
	}

	/**
	 * A damaged entry is refused.
	 */
	public function test_damaged_entry_is_refused(): void {
		$writer = new ZipWriter( ZipWriter::create( $this->path ) );
		$writer->add( 'a.txt', str_repeat( 'a', 100 ), 1700000000, false );
		$writer->close();

		$reader  = new ZipReader( $this->path );
		$entries = $reader->entries();
		$offset  = $reader->data_offset( $entries['a.txt'] );

		$handle = fopen( $this->path, 'r+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		self::assertNotFalse( $handle );
		fseek( $handle, $offset + 10 );
		fwrite( $handle, 'b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		$this->expectException( \UnexpectedValueException::class );
		$reader->read( $entries['a.txt'] );
	}

	/**
	 * Something that is not a ZIP is refused.
	 */
	public function test_not_a_zip(): void {
		file_put_contents( $this->path, str_repeat( 'x', 100 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		$this->expectException( \UnexpectedValueException::class );
		( new ZipReader( $this->path ) )->entries();
	}
}
