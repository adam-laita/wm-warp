<?php
/**
 * Presets of media files: kinds of files to leave out or the only kind to transfer (build plan 4.13 A).
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Files;

/**
 * Turns the presets of the form into exclusion patterns in the format of .gitignore (Excludes).
 *
 * Patterns travel to the other site like the ones typed by the user, so a preset works with an older Warp
 * there as well: both sides list only the files the patterns let through. Files of other kinds on the
 * target are not listed either, so even "Replace all" leaves them alone.
 *
 * Pure logic without WordPress calls.
 */
final class Presets {

	/**
	 * Kinds of files that can be left out, by their key.
	 */
	public const SKIP = array(
		'video'    => array( 'mp4', 'm4v', 'mov', 'webm', 'ogv', 'avi', 'wmv', 'mkv', 'flv', '3gp', 'mpg', 'mpeg' ),
		'audio'    => array( 'mp3', 'wav', 'ogg', 'oga', 'm4a', 'flac', 'aac', 'wma' ),
		'archives' => array( 'zip', 'gz', 'tgz', 'tar', 'rar', '7z', 'sql', 'bak', 'wpress' ),
	);

	/**
	 * The only kind of files to transfer, by its key; "custom" takes the extensions from the user.
	 */
	public const ONLY = array(
		'images'    => array( 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'svg', 'ico' ),
		'svg'       => array( 'svg' ),
		'fonts'     => array( 'woff2', 'woff', 'ttf', 'otf', 'eot' ),
		'documents' => array( 'pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'odt', 'ods', 'csv', 'txt' ),
	);

	public const CUSTOM = 'custom';

	/**
	 * Default limit of "Leave out files larger than", in MB.
	 */
	public const DEFAULT_MB = 50;

	/**
	 * Key of "Leave out files larger than" among the kinds to leave out.
	 */
	public const BIG = 'big';

	/**
	 * Patterns of the chosen presets. They go before the patterns of the user, so the user's exclusions
	 * still apply inside the files a whitelist lets through.
	 *
	 * @param string[] $skip   Keys of self::SKIP.
	 * @phpstan-param list<string> $skip
	 * @param string   $only   Key of self::ONLY, self::CUSTOM or empty for all files.
	 * @param string   $custom Extensions typed by the user, for self::CUSTOM.
	 * @param string   $base   Folder of the media from the root of the patterns ("wp-content/uploads" in a
	 *                         backup); empty when the patterns start in the media folder itself.
	 * @return list<string>
	 */
	public static function patterns( array $skip, string $only, string $custom, string $base = '' ): array {
		$patterns = array();
		$allowed  = self::CUSTOM === $only ? self::extensions( $custom ) : ( self::ONLY[ $only ] ?? array() );
		$base     = trim( $base, '/' );
		$all      = '' === $base ? '*' : $base . '/**';
		$any      = '' === $base ? '*.' : $base . '/**/*.';

		if ( array() !== $allowed ) {
			// Everything out, folders back in, then the allowed extensions back in.
			$patterns = array( $all, '!' . $all . '/' );
			foreach ( $allowed as $extension ) {
				$patterns[] = '!' . $any . $extension;
			}
		}

		foreach ( array_unique( $skip ) as $key ) {
			foreach ( self::SKIP[ $key ] ?? array() as $extension ) {
				$patterns[] = $any . $extension;
			}
		}

		return $patterns;
	}

	/**
	 * Choice of the form with known keys and values only.
	 *
	 * @param array<mixed> $choice Choice: skip (kinds and "big"), only, custom, mb.
	 * @return array{skip: list<string>, only: string, custom: string, mb: int}
	 */
	public static function normalize( array $choice ): array {
		$skip = array_values( array_intersect( array_merge( array_keys( self::SKIP ), array( self::BIG ) ), array_map( 'strval', (array) ( $choice['skip'] ?? array() ) ) ) );
		$only = (string) ( $choice['only'] ?? '' );
		$only = self::CUSTOM === $only || isset( self::ONLY[ $only ] ) ? $only : '';

		return array(
			'skip'   => $skip,
			'only'   => $only,
			'custom' => self::CUSTOM === $only ? implode( ', ', self::extensions( (string) ( $choice['custom'] ?? '' ) ) ) : '',
			'mb'     => in_array( self::BIG, $skip, true ) ? max( 1, (int) ( $choice['mb'] ?? self::DEFAULT_MB ) ) : 0,
		);
	}

	/**
	 * Whether a choice limits the files at all.
	 *
	 * @param array{skip: list<string>, only: string, custom: string, mb: int} $choice Normalized choice.
	 */
	public static function active( array $choice ): bool {
		return array() !== $choice['skip'] || '' !== $choice['only'];
	}

	/**
	 * Patterns of a normalized choice.
	 *
	 * @param array{skip: list<string>, only: string, custom: string, mb: int} $choice Normalized choice.
	 * @param string                                                           $base   See patterns().
	 * @return list<string>
	 */
	public static function patterns_of( array $choice, string $base = '' ): array {
		return self::patterns( array_values( array_diff( $choice['skip'], array( self::BIG ) ) ), $choice['only'], $choice['custom'], $base );
	}

	/**
	 * Largest size of a file in bytes of a normalized choice, 0 = no limit.
	 *
	 * @param array{skip: list<string>, only: string, custom: string, mb: int} $choice Normalized choice.
	 */
	public static function max_bytes( array $choice ): int {
		return $choice['mb'] * 1048576;
	}

	/**
	 * Extensions from text typed by the user: "jpg, .png *.webp" → jpg, png, webp. Anything else is dropped.
	 *
	 * @param string $text Text.
	 * @return list<string>
	 */
	public static function extensions( string $text ): array {
		$extensions = array();
		$words      = preg_split( '/[\s,;]+/', strtolower( $text ) );

		foreach ( false === $words ? array() : $words as $word ) {
			$word = ltrim( $word, '*.' );

			if ( 1 === preg_match( '/^[a-z0-9]{1,10}$/', $word ) ) {
				$extensions[] = $word;
			}
		}

		return array_values( array_unique( $extensions ) );
	}

	/**
	 * Manifest without files larger than a limit.
	 *
	 * @param array<string, array{0: int, 1: int}> $manifest Path → [size, mtime].
	 * @param int                                  $max      Largest size in bytes; 0 = no limit.
	 * @return array<string, array{0: int, 1: int}>
	 */
	public static function within( array $manifest, int $max ): array {
		return $max > 0 ? array_filter( $manifest, static fn( array $entry ): bool => $entry[0] <= $max ) : $manifest;
	}
}
