<?php
/**
 * Reading a ZIP archive.
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Package;

/**
 * Reads the central directory and entries of a ZIP file, ZIP64 included. Entries can be read whole
 * (stored or deflated, the CRC is checked) or in ranges (stored only), so a large file never has to
 * fit into memory. Pure PHP without WordPress; works also when ZipArchive is missing.
 */
final class ZipReader {

	private const MAX32 = 0xFFFFFFFF;
	private const MAX16 = 0xFFFF;

	private const MAX_WHOLE = 256 * 1024 * 1024;

	/**
	 * Constructor.
	 *
	 * @param string $path Absolute path of the archive.
	 */
	public function __construct( private string $path ) {}

	/**
	 * Open file of the archive, kept for all reads of one request.
	 *
	 * @var resource|null
	 */
	private $handle = null;

	/**
	 * Closes the archive.
	 */
	public function __destruct() {
		if ( is_resource( $this->handle ) ) {
			fclose( $this->handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Local package file.
		}
	}

	/**
	 * Entries by name.
	 *
	 * @return array<string, array{method: int, crc: int, length: int, size: int, header: int}>
	 * @throws \UnexpectedValueException When the file is not a ZIP archive or it is damaged.
	 */
	public function entries(): array {
		[ $count, $size, $start ] = $this->directory();

		$central = $this->range( $start, $size );
		$entries = array();
		$offset  = 0;

		for ( $i = 0; $i < $count; $i++ ) {
			if ( $offset + 46 > strlen( $central ) || "PK\x01\x02" !== substr( $central, $offset, 4 ) ) {
				throw new \UnexpectedValueException( 'The central directory of the package is damaged.' );
			}

			$head = self::unpack( 'vmethod/vtime/vdate/Vcrc/Vlength/Vsize/vname/vextra/vcomment/vdisk/vinternal/Vexternal/Vheader', substr( $central, $offset + 10, 36 ) );
			$name = substr( $central, $offset + 46, $head['name'] );
			$data = array(
				'method' => $head['method'],
				'crc'    => $head['crc'],
				'length' => $head['length'],
				'size'   => $head['size'],
				'header' => $head['header'],
			);

			$extra = substr( $central, $offset + 46 + $head['name'], $head['extra'] );
			$data  = self::zip64( $extra, $data );

			$entries[ $name ] = $data;
			$offset          += 46 + $head['name'] + $head['extra'] + $head['comment'];
		}

		return $entries;
	}

	/**
	 * Offset where the contents of an entry start.
	 *
	 * @param array{header: int} $entry Entry from entries().
	 * @throws \UnexpectedValueException When the local header is damaged.
	 */
	public function data_offset( array $entry ): int {
		$local = $this->range( $entry['header'], 30 );

		if ( "PK\x03\x04" !== substr( $local, 0, 4 ) ) {
			throw new \UnexpectedValueException( 'An entry of the package is damaged.' );
		}

		$lengths = self::unpack( 'vname/vextra', substr( $local, 26, 4 ) );

		return $entry['header'] + 30 + $lengths['name'] + $lengths['extra'];
	}

	/**
	 * Whole contents of an entry, with the CRC checked.
	 *
	 * @param array{method: int, crc: int, length: int, size: int, header: int} $entry Entry from entries().
	 * @throws \UnexpectedValueException When the entry is damaged, too large or uses another method.
	 */
	public function read( array $entry ): string {
		if ( $entry['size'] > self::MAX_WHOLE || $entry['length'] > self::MAX_WHOLE ) {
			throw new \UnexpectedValueException( 'An entry of the package is too large to read at once.' );
		}

		return self::decode( $this->range( $this->data_offset( $entry ), $entry['length'] ), $entry['method'], $entry['crc'], $entry['size'] );
	}

	/**
	 * Decodes stored bytes of an entry and checks them.
	 *
	 * @param string   $bytes  Stored bytes.
	 * @param int      $method Method.
	 * @param int|null $crc    Expected CRC-32, null to skip the check.
	 * @param int      $size   Expected size.
	 * @throws \UnexpectedValueException When the bytes are damaged or the method is unknown.
	 */
	public static function decode( string $bytes, int $method, ?int $crc, int $size ): string {
		if ( ZipWriter::DEFLATED === $method ) {
			$data = '' === $bytes ? '' : gzinflate( $bytes );
		} elseif ( ZipWriter::STORED === $method ) {
			$data = $bytes;
		} else {
			throw new \UnexpectedValueException( 'The package uses an unknown compression; create it again with Warp.' );
		}

		if ( false === $data || strlen( $data ) !== $size || ( null !== $crc && crc32( $data ) !== $crc ) ) {
			throw new \UnexpectedValueException( 'An entry of the package is damaged.' );
		}

		return $data;
	}

	/**
	 * Bytes of the archive.
	 *
	 * @param int $offset Start.
	 * @param int $length Length.
	 * @throws \UnexpectedValueException When the range lies outside the archive.
	 */
	public function range( int $offset, int $length ): string {
		if ( $length <= 0 ) {
			return '';
		}

		if ( ! is_resource( $this->handle ) ) {
			$handle = is_file( $this->path ) ? fopen( $this->path, 'rb' ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Local package file.

			if ( false === $handle ) {
				throw new \UnexpectedValueException( 'The package cannot be read.' );
			}

			$this->handle = $handle;
		}

		$handle = $this->handle;
		$size   = fstat( $handle )['size'] ?? 0;

		if ( $offset < 0 || $offset + $length > $size ) {
			throw new \UnexpectedValueException( 'The package is shorter than expected; it may be incomplete.' );
		}

		fseek( $handle, $offset );
		$data = '';
		$read = 0;

		while ( $read < $length ) {
			$chunk = fread( $handle, max( 1, min( 8 * 1024 * 1024, $length - $read ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Local package file.

			if ( false === $chunk || '' === $chunk ) {
				throw new \UnexpectedValueException( 'The package cannot be read.' );
			}

			$data .= $chunk;
			$read += strlen( $chunk );
		}

		return $data;
	}

	/**
	 * Hash (xxh128) of a range of the archive.
	 *
	 * @param int $offset Start.
	 * @param int $length Length.
	 */
	public function hash_range( int $offset, int $length ): string {
		$context = hash_init( 'xxh128' );
		$done    = 0;

		while ( $done < $length ) {
			$chunk = min( 8 * 1024 * 1024, $length - $done );
			hash_update( $context, $this->range( $offset + $done, $chunk ) );
			$done += $chunk;
		}

		return hash_final( $context );
	}

	/**
	 * Number of entries, size and start of the central directory.
	 *
	 * @return array{0: int, 1: int, 2: int}
	 * @throws \UnexpectedValueException When the end of the archive is not found.
	 */
	private function directory(): array {
		clearstatcache( true, $this->path );
		$size = is_file( $this->path ) ? (int) filesize( $this->path ) : 0;

		if ( $size < 22 ) {
			throw new \UnexpectedValueException( 'The file is not a ZIP package.' );
		}

		$tail     = min( $size, 22 + self::MAX16 );
		$end      = $this->range( $size - $tail, $tail );
		$position = strrpos( $end, "PK\x05\x06" );

		if ( false === $position || $position + 22 > strlen( $end ) ) {
			throw new \UnexpectedValueException( 'The file is not a ZIP package, or it is incomplete.' );
		}

		$record = self::unpack( 'vdisk/vstart/vlocal/vcount/Vsize/Voffset', substr( $end, $position + 4, 16 ) );
		$count  = $record['count'];
		$length = $record['size'];
		$start  = $record['offset'];

		if ( self::MAX16 === $count || self::MAX32 === $length || self::MAX32 === $start ) {
			$locator = $position >= 20 ? substr( $end, $position - 20, 20 ) : $this->range( $size - $tail + $position - 20, 20 );

			if ( "PK\x06\x07" !== substr( $locator, 0, 4 ) ) {
				throw new \UnexpectedValueException( 'The ZIP64 end of the package is missing.' );
			}

			$where = self::unpack( 'Vdisk/Poffset', substr( $locator, 4, 12 ) );
			$zip64 = $this->range( $where['offset'], 56 );

			if ( "PK\x06\x06" !== substr( $zip64, 0, 4 ) ) {
				throw new \UnexpectedValueException( 'The ZIP64 end of the package is damaged.' );
			}

			$big    = self::unpack( 'Plocal/Pcount/Psize/Poffset', substr( $zip64, 24, 32 ) );
			$count  = $big['count'];
			$length = $big['size'];
			$start  = $big['offset'];
		}

		return array( $count, $length, $start );
	}

	/**
	 * Values from the ZIP64 extra field of a central header.
	 *
	 * @param string                                                            $extra Extra fields.
	 * @param array{method: int, crc: int, length: int, size: int, header: int} $data  Values of the header.
	 * @return array{method: int, crc: int, length: int, size: int, header: int}
	 */
	private static function zip64( string $extra, array $data ): array {
		$offset = 0;
		$length = strlen( $extra );

		while ( $offset + 4 <= $length ) {
			$field   = self::unpack( 'vid/vlength', substr( $extra, $offset, 4 ) );
			$body    = substr( $extra, $offset + 4, $field['length'] );
			$offset += 4 + $field['length'];

			if ( 0x0001 !== $field['id'] ) {
				continue;
			}

			$position = 0;
			foreach ( array( 'size', 'length', 'header' ) as $key ) {
				if ( self::MAX32 === $data[ $key ] && $position + 8 <= strlen( $body ) ) {
					$data[ $key ] = self::unpack( 'Pvalue', substr( $body, $position, 8 ) )['value'];
					$position    += 8;
				}
			}
		}

		return $data;
	}

	/**
	 * Unpacks binary data, failing on short input.
	 *
	 * @param string $format Format of unpack().
	 * @param string $bytes  Bytes.
	 * @return array<string, int>
	 * @throws \UnexpectedValueException When the bytes are too short.
	 */
	private static function unpack( string $format, string $bytes ): array {
		$values = @unpack( $format, $bytes ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Short input is reported below.

		if ( ! is_array( $values ) ) {
			throw new \UnexpectedValueException( 'The package is damaged.' );
		}

		$result = array();
		foreach ( $values as $key => $value ) {
			$result[ (string) $key ] = (int) $value;
		}

		return $result;
	}
}
