<?php
/**
 * Writing a ZIP archive in steps.
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Package;

/**
 * Appends entries to a ZIP file across many requests and writes the central directory at the end.
 *
 * ZipArchive rewrites the whole archive on every close, so adding files in steps would copy a large
 * package again and again. This writer only appends: an entry is either added whole (small files and
 * chunks of rows, optionally deflated) or streamed in parts (large files, stored). The state is a
 * plain array the caller saves between steps; files are cut back to the saved length when opened,
 * so a step that died halfway leaves no damage. The central directory records wait in a side file
 * ("<archive>.cd", one JSON line per entry) together with the caller's own data about the entry.
 * ZIP64 is used when sizes, offsets or the number of entries need it. Pure PHP without WordPress.
 */
final class ZipWriter {

	private const MAX32 = 0xFFFFFFFF;
	private const MAX16 = 0xFFFF;

	private const FLAG_UTF8 = 0x0800;

	public const STORED   = 0;
	public const DEFLATED = 8;

	/**
	 * State: path, size, cd (length of the side file), entries, open (streamed entry) and closed.
	 *
	 * @var array{path: string, size: int, cd: int, entries: int, open: array<string, mixed>|null, closed: bool}
	 */
	private array $state;

	/**
	 * Bytes of the archive not written yet (they end at state['size']).
	 *
	 * @var string
	 */
	private string $buffer = '';

	/**
	 * Lines of the side file not written yet (they end at state['cd']).
	 *
	 * @var string
	 */
	private string $cd_buffer = '';

	/**
	 * Constructor.
	 *
	 * @param array<string, mixed> $state State from state() or create().
	 * @throws \RuntimeException When the archive does not match the state.
	 */
	public function __construct( array $state ) {
		$this->state = array(
			'path'    => (string) ( $state['path'] ?? '' ),
			'size'    => (int) ( $state['size'] ?? 0 ),
			'cd'      => (int) ( $state['cd'] ?? 0 ),
			'entries' => (int) ( $state['entries'] ?? 0 ),
			'open'    => is_array( $state['open'] ?? null ) ? $state['open'] : null,
			'closed'  => true === ( $state['closed'] ?? false ),
		);

		if ( ! $this->state['closed'] ) {
			self::cut( $this->state['path'], $this->state['size'] );
			self::cut( $this->state['path'] . '.cd', $this->state['cd'] );
		}
	}

	/**
	 * Starts a new archive.
	 *
	 * @param string $path Absolute path of the archive.
	 * @return array<string, mixed> State.
	 * @throws \RuntimeException When the file cannot be created.
	 */
	public static function create( string $path ): array {
		foreach ( array( $path, $path . '.cd' ) as $file ) {
			if ( false === file_put_contents( $file, '' ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Local package file.
				throw new \RuntimeException( sprintf( 'The file %s cannot be created.', $file ) );
			}
		}

		return array(
			'path'    => $path,
			'size'    => 0,
			'cd'      => 0,
			'entries' => 0,
			'open'    => null,
			'closed'  => false,
		);
	}

	/**
	 * State to save between steps; writes the waiting bytes first, so the files match it.
	 *
	 * @return array<string, mixed>
	 */
	public function state(): array {
		$this->flush();

		return $this->state;
	}

	/**
	 * Writes the bytes waiting in memory.
	 */
	public function flush(): void {
		if ( '' !== $this->buffer ) {
			self::write_at( $this->state['path'], $this->state['size'] - strlen( $this->buffer ), $this->buffer );
			$this->buffer = '';
		}

		if ( '' !== $this->cd_buffer ) {
			self::write_at( $this->state['path'] . '.cd', $this->state['cd'] - strlen( $this->cd_buffer ), $this->cd_buffer );
			$this->cd_buffer = '';
		}
	}

	/**
	 * Streamed entry waiting for more parts.
	 *
	 * @return array<string, mixed>|null Name, size, written and the caller's meta.
	 */
	public function open_entry(): ?array {
		return $this->state['open'];
	}

	/**
	 * Replaces the caller's data of the open entry (e.g. a hash known only with the last part).
	 *
	 * @param array<string, mixed> $meta Data.
	 * @throws \RuntimeException When no entry is open.
	 */
	public function set_open_meta( array $meta ): void {
		if ( null === $this->state['open'] ) {
			throw new \RuntimeException( 'No entry of the archive is open.' );
		}

		$this->state['open']['meta'] = $meta;
	}

	/**
	 * Adds a whole entry.
	 *
	 * @param string               $name     Name in the archive, with forward slashes.
	 * @param string               $data     Contents.
	 * @param int                  $mtime    Modification time.
	 * @param bool                 $compress Try deflating (kept only when it saves space).
	 * @param array<string, mixed> $meta     Caller's data, kept in the side file.
	 * @return array{data: int, length: int, method: int} Where the contents start, their stored length and method.
	 * @throws \RuntimeException When a streamed entry is open or the archive cannot be written.
	 */
	public function add( string $name, string $data, int $mtime, bool $compress, array $meta = array() ): array {
		$this->require_writable();

		if ( null !== $this->state['open'] ) {
			throw new \RuntimeException( 'Another entry of the archive is still open.' );
		}

		$method = self::STORED;
		$stored = $data;

		if ( $compress && '' !== $data ) {
			$deflated = gzdeflate( $data, 5 );

			if ( false !== $deflated && strlen( $deflated ) < strlen( $data ) ) {
				$method = self::DEFLATED;
				$stored = $deflated;
			}
		}

		$crc    = crc32( $data );
		$header = $this->state['size'];
		$local  = self::local_header( $name, $method, $mtime, $crc, strlen( $stored ), strlen( $data ) );
		$start  = $header + strlen( $local );

		$this->append_bytes( $local . $stored );
		$this->record( $name, $method, $mtime, $crc, strlen( $stored ), strlen( $data ), $header, $start, $meta );

		return array(
			'data'   => $start,
			'length' => strlen( $stored ),
			'method' => $method,
		);
	}

	/**
	 * Starts a streamed (stored) entry of a known size.
	 *
	 * @param string               $name  Name in the archive.
	 * @param int                  $size  Final size.
	 * @param int                  $mtime Modification time.
	 * @param array<string, mixed> $meta  Caller's data, kept in the side file.
	 * @throws \RuntimeException When another entry is open or the archive cannot be written.
	 */
	public function begin( string $name, int $size, int $mtime, array $meta = array() ): void {
		$this->require_writable();

		if ( null !== $this->state['open'] ) {
			throw new \RuntimeException( 'Another entry of the archive is still open.' );
		}

		$header = $this->state['size'];
		$local  = self::local_header( $name, self::STORED, $mtime, 0, $size, $size );

		$this->append_bytes( $local );
		$this->state['open'] = array(
			'name'    => $name,
			'size'    => $size,
			'written' => 0,
			'mtime'   => $mtime,
			'header'  => $header,
			'data'    => $header + strlen( $local ),
			'meta'    => $meta,
		);
	}

	/**
	 * Appends a part of the open entry. A part that was written already (a repeated step) is skipped.
	 *
	 * @param int    $offset Position of the part in the entry.
	 * @param string $data   Bytes.
	 * @return bool Whether the entry is complete (and closed).
	 * @throws \RuntimeException When no entry is open, a part is missing or the entry would grow too large.
	 */
	public function append( int $offset, string $data ): bool {
		$this->require_writable();
		$open = $this->state['open'];

		if ( null === $open ) {
			throw new \RuntimeException( 'No entry of the archive is open.' );
		}

		$written = (int) $open['written'];
		$size    = (int) $open['size'];

		if ( $offset + strlen( $data ) <= $written && strlen( $data ) > 0 ) {
			return false;
		}

		if ( $offset !== $written || $written + strlen( $data ) > $size ) {
			throw new \RuntimeException( sprintf( 'A part of %s is missing or does not fit.', (string) $open['name'] ) );
		}

		$this->append_bytes( $data );
		$open['written']     = $written + strlen( $data );
		$this->state['open'] = $open;

		if ( $open['written'] < $size ) {
			return false;
		}

		$crc = $this->crc( (int) $open['data'], $size );
		$this->patch( (int) $open['header'] + 14, pack( 'V', $crc ) );
		$this->state['open'] = null;
		$this->record( (string) $open['name'], self::STORED, (int) $open['mtime'], $crc, $size, $size, (int) $open['header'], (int) $open['data'], is_array( $open['meta'] ) ? $open['meta'] : array() );

		return true;
	}

	/**
	 * Entries recorded so far with the caller's data, in order.
	 *
	 * @return list<array<string, mixed>> Name, method, crc, length, size, header, data, mtime, meta.
	 */
	public function records(): array {
		$this->flush();
		$records = array();
		$lines   = self::read_range( $this->state['path'] . '.cd', 0, $this->state['cd'] );

		foreach ( explode( "\n", $lines ) as $line ) {
			$record = '' === $line ? null : json_decode( $line, true );

			if ( is_array( $record ) ) {
				$records[] = $record;
			}
		}

		return $records;
	}

	/**
	 * Writes the central directory; the archive is complete afterwards and the side file is removed.
	 *
	 * @throws \RuntimeException When an entry is still open or the archive cannot be written.
	 */
	public function close(): void {
		$this->require_writable();

		if ( null !== $this->state['open'] ) {
			throw new \RuntimeException( 'An entry of the archive is still open.' );
		}

		$records = $this->records();
		$start   = $this->state['size'];
		$central = '';
		$zip64   = count( $records ) >= self::MAX16 || $start >= self::MAX32;

		foreach ( $records as $record ) {
			$entry    = self::central_header( $record );
			$zip64    = $zip64 || $entry['zip64'];
			$central .= $entry['bytes'];

			if ( strlen( $central ) > 4 * 1024 * 1024 ) {
				$this->append_bytes( $central );
				$central = '';
			}
		}

		$this->append_bytes( $central );

		$end   = $this->state['size'];
		$size  = $end - $start;
		$count = count( $records );
		$zip64 = $zip64 || $size >= self::MAX32 || $end >= self::MAX32;
		$tail  = '';

		if ( $zip64 ) {
			$tail .= pack( 'VPvvVVPPPP', 0x06064b50, 44, 45, 45, 0, 0, $count, $count, $size, $start );
			$tail .= pack( 'VVPV', 0x07064b50, 0, $end, 1 );
		}

		$tail .= pack(
			'VvvvvVVv',
			0x06054b50,
			0,
			0,
			min( $count, self::MAX16 ),
			min( $count, self::MAX16 ),
			min( $size, self::MAX32 ),
			min( $start, self::MAX32 ),
			0
		);

		$this->append_bytes( $tail );
		$this->flush();
		$this->state['closed'] = true;

		if ( file_exists( $this->state['path'] . '.cd' ) ) {
			unlink( $this->state['path'] . '.cd' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Local side file.
		}
	}

	/**
	 * Local file header.
	 *
	 * @param string $name   Name.
	 * @param int    $method Method.
	 * @param int    $mtime  Modification time.
	 * @param int    $crc    CRC-32 (patched later for streamed entries).
	 * @param int    $length Stored length.
	 * @param int    $size   Original size.
	 */
	private static function local_header( string $name, int $method, int $mtime, int $crc, int $length, int $size ): string {
		$zip64           = $length >= self::MAX32 || $size >= self::MAX32;
		$extra           = $zip64 ? pack( 'vvPP', 0x0001, 16, $size, $length ) : '';
		[ $time, $date ] = self::dos_time( $mtime );

		return pack(
			'VvvvvvVVVvv',
			0x04034b50,
			$zip64 ? 45 : 20,
			self::FLAG_UTF8,
			$method,
			$time,
			$date,
			$crc,
			$zip64 ? self::MAX32 : $length,
			$zip64 ? self::MAX32 : $size,
			strlen( $name ),
			strlen( $extra )
		) . $name . $extra;
	}

	/**
	 * Central directory header of a recorded entry.
	 *
	 * @param array<string, mixed> $record Record.
	 * @return array{bytes: string, zip64: bool}
	 */
	private static function central_header( array $record ): array {
		$name   = (string) $record['name'];
		$size   = (int) $record['size'];
		$length = (int) $record['length'];
		$offset = (int) $record['header'];
		$extra  = '';

		if ( $size >= self::MAX32 ) {
			$extra .= pack( 'P', $size );
		}
		if ( $length >= self::MAX32 ) {
			$extra .= pack( 'P', $length );
		}
		if ( $offset >= self::MAX32 ) {
			$extra .= pack( 'P', $offset );
		}

		$zip64           = '' !== $extra;
		$extra           = $zip64 ? pack( 'vv', 0x0001, strlen( $extra ) ) . $extra : '';
		[ $time, $date ] = self::dos_time( (int) $record['mtime'] );

		$bytes = pack(
			'VvvvvvvVVVvvvvvVV',
			0x02014b50,
			$zip64 ? 0x032D : 0x0314, // Made by Unix, version 4.5 or 2.0.
			$zip64 ? 45 : 20,
			self::FLAG_UTF8,
			(int) $record['method'],
			$time,
			$date,
			(int) $record['crc'],
			min( $length, self::MAX32 ),
			min( $size, self::MAX32 ),
			strlen( $name ),
			strlen( $extra ),
			0,
			0,
			0,
			0100644 << 16, // Regular file, rw-r--r--.
			min( $offset, self::MAX32 )
		) . $name . $extra;

		return array(
			'bytes' => $bytes,
			'zip64' => $zip64,
		);
	}

	/**
	 * MS-DOS time and date (two-second precision, years 1980–2107).
	 *
	 * @param int $mtime Unix time.
	 * @return array{0: int, 1: int}
	 */
	private static function dos_time( int $mtime ): array {
		$mtime = max( 315532800, min( 4354819198, $mtime ) );
		$parts = getdate( $mtime );

		return array(
			( $parts['hours'] << 11 ) | ( $parts['minutes'] << 5 ) | intdiv( $parts['seconds'], 2 ),
			( ( $parts['year'] - 1980 ) << 9 ) | ( $parts['mon'] << 5 ) | $parts['mday'],
		);
	}

	/**
	 * Records a finished entry in the side file.
	 *
	 * @param string               $name   Name.
	 * @param int                  $method Method.
	 * @param int                  $mtime  Modification time.
	 * @param int                  $crc    CRC-32.
	 * @param int                  $length Stored length.
	 * @param int                  $size   Original size.
	 * @param int                  $header Offset of the local header.
	 * @param int                  $data   Offset of the contents.
	 * @param array<string, mixed> $meta   Caller's data.
	 * @throws \RuntimeException When the side file cannot be written.
	 */
	private function record( string $name, int $method, int $mtime, int $crc, int $length, int $size, int $header, int $data, array $meta ): void {
		$line = json_encode( // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure class without WordPress.
			array(
				'name'   => $name,
				'method' => $method,
				'mtime'  => $mtime,
				'crc'    => $crc,
				'length' => $length,
				'size'   => $size,
				'header' => $header,
				'data'   => $data,
				'meta'   => (object) $meta,
			),
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
		) . "\n";

		$this->cd_buffer   .= $line;
		$this->state['cd'] += strlen( $line );
		++$this->state['entries'];
	}

	/**
	 * Appends bytes to the archive.
	 *
	 * @param string $bytes Bytes.
	 */
	private function append_bytes( string $bytes ): void {
		if ( '' === $bytes ) {
			return;
		}

		$this->buffer        .= $bytes;
		$this->state['size'] += strlen( $bytes );

		if ( strlen( $this->buffer ) >= 16 * 1024 * 1024 ) {
			$this->flush();
		}
	}

	/**
	 * Overwrites bytes inside the archive.
	 *
	 * @param int    $offset Position.
	 * @param string $bytes  Bytes.
	 */
	private function patch( int $offset, string $bytes ): void {
		$this->flush();
		self::write_at( $this->state['path'], $offset, $bytes );
	}

	/**
	 * CRC-32 of a range of the archive.
	 *
	 * @param int $offset Start.
	 * @param int $length Length.
	 * @throws \RuntimeException When the archive cannot be read.
	 */
	private function crc( int $offset, int $length ): int {
		$this->flush();
		$context = hash_init( 'crc32b' );
		$handle  = fopen( $this->state['path'], 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Local package file.

		if ( false === $handle ) {
			throw new \RuntimeException( 'The package cannot be read.' );
		}

		try {
			fseek( $handle, $offset );
			$left = $length;

			while ( $left > 0 ) {
				$chunk = fread( $handle, min( 4 * 1024 * 1024, $left ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Local package file.

				if ( false === $chunk || '' === $chunk ) {
					throw new \RuntimeException( 'The package cannot be read.' );
				}

				hash_update( $context, $chunk );
				$left -= strlen( $chunk );
			}
		} finally {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Local package file.
		}

		return (int) hexdec( hash_final( $context ) );
	}

	/**
	 * Refuses to write into a finished archive.
	 *
	 * @throws \RuntimeException When the archive is closed.
	 */
	private function require_writable(): void {
		if ( $this->state['closed'] ) {
			throw new \RuntimeException( 'The package is already finished.' );
		}
	}

	/**
	 * Cuts a file back to a length (the rest of a step that did not finish).
	 *
	 * @param string $path   Path.
	 * @param int    $length Length.
	 * @throws \RuntimeException When the file is shorter or cannot be opened.
	 */
	private static function cut( string $path, int $length ): void {
		clearstatcache( true, $path );
		$size = is_file( $path ) ? filesize( $path ) : false;

		if ( false === $size || $size < $length ) {
			throw new \RuntimeException( 'The package being written is damaged or missing.' );
		}

		if ( $size === $length ) {
			return;
		}

		$handle = fopen( $path, 'r+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Local package file.

		if ( false === $handle || ! ftruncate( $handle, max( 0, $length ) ) ) {
			throw new \RuntimeException( 'The package being written cannot be repaired.' );
		}

		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Local package file.
	}

	/**
	 * Writes bytes at a position.
	 *
	 * @param string $path   Path.
	 * @param int    $offset Position.
	 * @param string $bytes  Bytes.
	 * @throws \RuntimeException When the file cannot be written.
	 */
	private static function write_at( string $path, int $offset, string $bytes ): void {
		$handle = fopen( $path, 'c+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Local package file.

		if ( false === $handle ) {
			throw new \RuntimeException( 'The package cannot be written.' );
		}

		try {
			if ( 0 !== fseek( $handle, $offset ) ) {
				throw new \RuntimeException( 'The package cannot be written.' );
			}

			$length  = strlen( $bytes );
			$written = 0;

			while ( $written < $length ) {
				$count = fwrite( $handle, substr( $bytes, $written, 8 * 1024 * 1024 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Local package file.

				if ( false === $count || 0 === $count ) {
					throw new \RuntimeException( 'The package cannot be written; the disk may be full.' );
				}

				$written += $count;
			}
		} finally {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Local package file.
		}
	}

	/**
	 * Reads a range of a file.
	 *
	 * @param string $path   Path.
	 * @param int    $offset Start.
	 * @param int    $length Length.
	 */
	private static function read_range( string $path, int $offset, int $length ): string {
		if ( $length <= 0 ) {
			return '';
		}

		$data = file_get_contents( $path, false, null, $offset, $length ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local side file.

		return false === $data ? '' : $data;
	}
}
