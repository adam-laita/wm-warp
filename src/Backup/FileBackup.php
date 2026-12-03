<?php
/**
 * Backup of the files of the site into a ZIP file.
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Backup;

use WM\Warp\Database\Schema;
use WM\Warp\Files\Excludes;
use WM\Warp\Files\Fs;
use WM\Warp\Files\Groups;
use WM\Warp\Files\Items;
use WM\Warp\Files\Paths;
use WM\Warp\Files\Presets;
use WM\Warp\Files\Reader;
use WM\Warp\Migration\Runner;
use WM\Warp\Package\Packages;
use WM\Warp\Package\ZipWriter;
use WM\Warp\Support\Log;
use WM\Warp\Support\Storage;
use const WM\Warp\VERSION;

/**
 * Writes files of the site into "<id>.zip" in steps of a few seconds (9.2, 9.10).
 *
 * The files keep the layout of the site (paths from the WordPress folder: wp-config.php,
 * wp-content/plugins/…), so the unpacked ZIP can be uploaded by FTP without Warp. The ZIP is at the
 * same time a Warp package (warp-manifest.json, warp-index/<group>.json for media, plugins and
 * themes), so the Import restores those groups with Confirm and Undo (6.6). Configuration, WordPress
 * itself and other files are restored by hand.
 *
 * Steps: "scan" walks the folders and writes the list of files into "<id>.list" (one JSON line per
 * file), "files" adds them to the ZIP (large files in parts), "close" writes the indexes, README.md
 * and the manifest. Links and junctions are never followed; Warp's own folder wp-content/wm-warp
 * (backups, packages) and staging folders never go into a backup.
 *
 * The complete backup (9.1, 9.11) is the preset "complete": the files of the whole site with the
 * default exclusions, and before them the whole database as an embedded DatabaseBackup ("database"
 * phase), stored in the root of the ZIP as warp-database.sql.gz. The restore turns it into a package
 * by the Import of SQL and reads the files from this ZIP (SqlConverter, PackageReader).
 */
final class FileBackup {

	public const FILES = 'files';

	public const PRESET_SITE    = 'site';
	public const PRESET_CONTENT = 'content';
	public const PRESET_MEDIA   = 'media';
	public const PRESET_PLUGINS = 'plugins';
	public const PRESET_THEMES  = 'themes';
	public const PRESET_CODE    = 'code';
	public const PRESET_CONFIG  = 'config';
	public const PRESET_CUSTOM  = 'custom';

	public const PRESET_COMPLETE = 'complete';

	/**
	 * Name of the database in the ZIP of a complete backup.
	 */
	public const DATABASE_ENTRY = 'warp-database.sql.gz';

	public const PART_UPLOADS = 'uploads';
	public const PART_PLUGINS = 'plugins';
	public const PART_THEMES  = 'themes';
	public const PART_OTHER   = 'other';
	public const PART_CONFIG  = 'config';
	public const PART_CORE    = 'core';
	public const PART_REST    = 'rest';

	public const PART_DATABASE = 'database';

	/**
	 * Parts of each preset (Custom: chosen by the user from CUSTOM_PARTS).
	 */
	public const PRESETS = array(
		self::PRESET_SITE     => array( self::PART_CORE, self::PART_CONFIG, self::PART_UPLOADS, self::PART_PLUGINS, self::PART_THEMES, self::PART_OTHER, self::PART_REST ),
		self::PRESET_CONTENT  => array( self::PART_CONFIG, self::PART_UPLOADS, self::PART_PLUGINS, self::PART_THEMES, self::PART_OTHER ),
		self::PRESET_MEDIA    => array( self::PART_UPLOADS ),
		self::PRESET_PLUGINS  => array( self::PART_PLUGINS ),
		self::PRESET_THEMES   => array( self::PART_THEMES ),
		self::PRESET_CODE     => array( self::PART_PLUGINS, self::PART_THEMES ),
		self::PRESET_CONFIG   => array( self::PART_CONFIG ),
		self::PRESET_CUSTOM   => array(),
		self::PRESET_COMPLETE => array( self::PART_CORE, self::PART_CONFIG, self::PART_UPLOADS, self::PART_PLUGINS, self::PART_THEMES, self::PART_OTHER, self::PART_REST ),
	);

	/**
	 * Parts offered in the custom choice.
	 */
	public const CUSTOM_PARTS = array( self::PART_UPLOADS, self::PART_PLUGINS, self::PART_THEMES, self::PART_OTHER, self::PART_CONFIG, self::PART_CORE );

	/**
	 * Files of WordPress itself in its folder (besides wp-admin and wp-includes).
	 */
	private const CORE_FILES = array( 'index.php', 'license.txt', 'readme.html', 'wp-activate.php', 'wp-blog-header.php', 'wp-comments-post.php', 'wp-config-sample.php', 'wp-cron.php', 'wp-links-opml.php', 'wp-load.php', 'wp-login.php', 'wp-mail.php', 'wp-settings.php', 'wp-signup.php', 'wp-trackback.php', 'xmlrpc.php' );

	/**
	 * Configuration files in the WordPress folder.
	 */
	private const CONFIG_FILES = array( 'wp-config.php', '.htaccess', '.htpasswd', '.user.ini', 'php.ini', 'robots.txt', 'web.config' );

	/**
	 * Drop-ins in wp-content (they belong to the configuration).
	 */
	private const DROPINS = array( 'advanced-cache.php', 'db.php', 'db-error.php', 'install.php', 'maintenance.php', 'object-cache.php', 'php-error.php', 'fatal-error-handler.php', 'sunrise.php', 'blog-deleted.php', 'blog-inactive.php', 'blog-suspended.php' );

	/**
	 * Folders of other backup plugins inside wp-content (excluded by default, 9.8).
	 */
	private const BACKUP_FOLDERS = array( 'updraft', 'ai1wm-backups', 'backups-dup-lite', 'backups-dup-pro', 'wpvividbackups', 'backup-db', 'backups', 'uploads/backwpup*', 'uploads/wp-migrate-db', 'uploads/backup-guard', 'uploads/ai1wm-backups', 'uploads/wpvivid*', 'uploads/wp-staging*' );

	private const STATE_DIR  = 'runs';
	private const STATE_NAME = 'backup-files';

	private const STEP_SECONDS = 5.0;
	private const WHOLE_LIMIT  = 16 * 1024 * 1024;
	private const PART_BYTES   = 8 * 1024 * 1024;
	private const STALE        = 120;
	private const NOTES_MAX    = 100;

	/**
	 * State of the running backup, null when none runs.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function current(): ?array {
		$state = Storage::read_json( self::STATE_DIR, self::STATE_NAME );

		return null !== $state && Backups::is_id( (string) ( $state['id'] ?? '' ) ) ? $state : null;
	}

	/**
	 * Whether a backup runs right now (it was active within the last two minutes).
	 */
	public static function running(): bool {
		$state = self::current();

		return null !== $state && time() - (int) ( $state['updated'] ?? 0 ) < self::STALE;
	}

	/**
	 * Kind of the running backup of this class: Backups::COMPLETE or Backups::FILES; empty when none runs.
	 */
	public static function running_type(): string {
		if ( ! self::running() ) {
			return '';
		}

		return self::PRESET_COMPLETE === ( self::current()['preset'] ?? '' ) ? Backups::COMPLETE : Backups::FILES;
	}

	/**
	 * Parts of a preset; Custom takes the chosen parts.
	 *
	 * @param string   $preset Preset.
	 * @param string[] $chosen Parts chosen for Custom.
	 * @phpstan-param list<string> $chosen
	 * @return list<string>
	 */
	public static function parts( string $preset, array $chosen ): array {
		if ( self::PRESET_CUSTOM === $preset ) {
			return array_values( array_intersect( self::CUSTOM_PARTS, $chosen ) );
		}

		return self::PRESETS[ $preset ] ?? array();
	}

	/**
	 * Editable exclusions offered in the form (paths from the WordPress folder, as in the ZIP).
	 *
	 * @return list<string>
	 */
	public static function default_excludes(): array {
		$content = self::zip_name( self::slash( WP_CONTENT_DIR ), self::roots() ) ?? 'wp-content';
		$list    = array( '.git/', 'node_modules/', '.DS_Store', 'Thumbs.db', '*.log', $content . '/cache/', $content . '/uploads/cache/' );

		foreach ( self::BACKUP_FOLDERS as $folder ) {
			$list[] = $content . '/' . $folder . '/';
		}

		return $list;
	}

	/**
	 * Starts a backup.
	 *
	 * @param string               $preset   Preset (self::PRESET_*).
	 * @param string[]             $chosen   Parts for the Custom preset.
	 * @phpstan-param list<string> $chosen
	 * @param string[]             $excludes Exclusions in the format of .gitignore, paths from the WordPress folder.
	 * @phpstan-param list<string> $excludes
	 * @param string               $note     Note of the user.
	 * @param string               $by       Who started it (user login, "WP-CLI").
	 * @param array<string, mixed> $source Description of this site (Environment::describe).
	 * @param array                $media  Presets of media files (Presets::normalize), applied when media are backed up.
	 * @phpstan-param array{skip: list<string>, only: string, custom: string, mb: int}|array{} $media
	 * @return array{done: bool, percent: int, text: string}
	 * @throws \RuntimeException When the backup cannot start.
	 */
	public static function start( string $preset, array $chosen, array $excludes, string $note, string $by, array $source, array $media = array() ): array {
		if ( self::running() || DatabaseBackup::running() ) {
			throw new \RuntimeException( __( 'Another backup is running on this site. Wait until it ends or cancel it.', 'wm-warp' ) );
		}

		$run = Runner::current();

		if ( null !== $run && Runner::RUNNING === $run['status'] && time() - (int) $run['updated'] < self::STALE ) {
			throw new \RuntimeException( __( 'A migration is running on this site. Wait until it ends or cancel it.', 'wm-warp' ) );
		}

		$preset = isset( self::PRESETS[ $preset ] ) ? $preset : self::PRESET_SITE;
		$parts  = self::parts( $preset, $chosen );

		if ( array() === $parts ) {
			throw new \RuntimeException( __( 'Choose at least one group of files.', 'wm-warp' ) );
		}

		self::discard();

		$complete = self::PRESET_COMPLETE === $preset;

		// The complete backup has no choice: the default exclusions (9.11).
		if ( $complete ) {
			$excludes = self::default_excludes();
		}

		$id    = Backups::new_id();
		$dir   = Backups::dir();
		$roots = self::roots();

		// Presets of media (9.2): patterns from the folder of the media, before the user's; the size when listing.
		$media   = array() === $media || $complete ? array() : Presets::normalize( $media );
		$uploads = self::zip_name( (string) $roots['uploads'], $roots );
		if ( array() === $media || ! Presets::active( $media ) || ! in_array( self::PART_UPLOADS, $parts, true ) || null === $uploads || '' === $uploads ) {
			$media = array();
		} else {
			$excludes = array_merge( Presets::patterns_of( $media, $uploads ), $excludes );
		}
		$tops  = self::tops( $roots );
		$extra = self::outer_config( $parts );
		$state = array(
			'id'       => $id,
			'dir'      => $dir,
			'preset'   => $preset,
			'parts'    => $parts,
			'excludes' => $excludes,
			'media'    => $media,
			'big'      => 0,
			'roots'    => $roots,
			'stack'    => array_reverse( $tops ),
			'extra'    => $extra,
			'phase'    => $complete ? 'database' : 'scan',
			'database' => null,
			'db_step'  => array(
				'percent' => 0,
				'text'    => '',
			),
			'count'    => 0,
			'bytes'    => 0,
			'position' => 0,
			'written'  => 0,
			'done'     => 0,
			'file'     => null,
			'links'    => array(),
			'skipped'  => array(),
			'writer'   => null,
			'source'   => $source,
			'note'     => $note,
			'by'       => $by,
			'created'  => time(),
			'updated'  => time(),
		);

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Local backup file.
		if ( false === file_put_contents( self::list_path( $state ), '' ) ) {
			throw new \RuntimeException( __( 'The backup could not be saved; the disk may be full.', 'wm-warp' ) );
		}

		self::save( $state );

		return self::step();
	}

	/**
	 * Works on the running backup for a few seconds.
	 *
	 * @return array{done: bool, percent: int, text: string, id?: string, size?: int}
	 * @throws \RuntimeException When the backup failed (it is removed and written into the history).
	 */
	public static function step(): array {
		$state = self::current();

		if ( null === $state ) {
			throw new \RuntimeException( __( 'No backup is running.', 'wm-warp' ) );
		}

		$deadline = microtime( true ) + self::STEP_SECONDS;

		try {
			// The database of a complete backup takes whole steps of its own.
			if ( 'database' === $state['phase'] ) {
				$state    = self::database( $state );
				$deadline = 0.0;
			}

			if ( 'scan' === $state['phase'] && microtime( true ) < $deadline ) {
				$state = self::scan( $state, $deadline );
			}

			if ( 'files' === $state['phase'] && microtime( true ) < $deadline ) {
				$state = self::write( $state, $deadline );
			}

			if ( 'close' === $state['phase'] ) {
				return self::finish( $state );
			}
		} catch ( \Throwable $error ) {
			self::fail( $state, $error );

			throw new \RuntimeException( self::message( $error ), 0, $error );
		}

		$state['updated'] = time();
		self::save( $state );

		return array(
			'done'    => false,
			'percent' => self::percent( $state ),
			'text'    => self::text( $state ),
		);
	}

	/**
	 * Cancels the running backup.
	 */
	public static function cancel(): void {
		$state = self::current();

		if ( null !== $state ) {
			$entry = self::entry( $state, Backups::CANCELLED, 0, __( 'Cancelled.', 'wm-warp' ) );
			Backups::add_history( $entry );
			Log::result( 'backup', 'cancelled', array( 'backup' => $entry ) );
		}

		self::discard();
	}

	/**
	 * Removes an unfinished backup with its state (and the database of a complete backup).
	 */
	private static function discard(): void {
		$state = self::current();

		if ( null !== $state ) {
			foreach ( array( self::zip_path( $state ), self::zip_path( $state ) . '.cd', self::list_path( $state ), self::database_path( $state ) ) as $file ) {
				if ( file_exists( $file ) ) {
					wp_delete_file( $file );
				}
			}

			if ( ( DatabaseBackup::current()['id'] ?? '' ) === $state['id'] ) {
				DatabaseBackup::discard();
			}
		}

		Storage::delete_json( self::STATE_DIR, self::STATE_NAME );
	}

	/**
	 * One step of the database of a complete backup: all tables, compressed. When it is done, the
	 * file goes first into the list of files.
	 *
	 * @param array<string, mixed> $state State.
	 * @return array<string, mixed>
	 * @throws \RuntimeException When the database backup failed.
	 */
	private static function database( array $state ): array {
		$running = DatabaseBackup::current();
		$result  = null !== $running && $running['id'] === $state['id']
			? DatabaseBackup::step()
			: DatabaseBackup::start( Schema::MODE_ALL, array(), true, (string) $state['note'], (string) $state['by'], (string) $state['id'] );

		$state['db_step'] = array(
			'percent' => (int) $result['percent'],
			'text'    => (string) $result['text'],
		);

		if ( ! $result['done'] ) {
			return $state;
		}

		$path = self::database_path( $state );
		$stat = Fs::stat( $path );

		if ( null === $stat ) {
			throw new \RuntimeException( __( 'The backup could not be saved; the disk may be full.', 'wm-warp' ) );
		}

		$state['database'] = array(
			'size'   => $stat[0],
			'tables' => (int) ( $result['tables'] ?? 0 ),
			'rows'   => (int) ( $result['rows'] ?? 0 ),
		);
		self::append_list( $state, self::line( $path, self::DATABASE_ENTRY, self::PART_DATABASE, $stat, '', '' ) );
		$state          = self::count( $state, $stat[0] );
		$state['phase'] = 'scan';

		return $state;
	}

	/**
	 * Walks the folders and appends the files to the list.
	 *
	 * @param array<string, mixed> $state    State.
	 * @param float                $deadline End of the step.
	 * @return array<string, mixed>
	 * @throws \RuntimeException When the list cannot be written or the disk is too small.
	 */
	private static function scan( array $state, float $deadline ): array {
		$roots    = (array) $state['roots'];
		$parts    = array_values( array_map( 'strval', (array) $state['parts'] ) );
		$excludes = new Excludes( array_values( array_map( 'strval', (array) $state['excludes'] ) ) );
		$stack    = array_values( array_map( 'strval', (array) $state['stack'] ) );
		$max      = is_array( $state['media'] ?? null ) && array() !== $state['media'] ? Presets::max_bytes( Presets::normalize( $state['media'] ) ) : 0;
		$lines    = '';

		// wp-config.php one folder above WordPress (allowed by WordPress), when the configuration is chosen.
		foreach ( (array) $state['extra'] as $file ) {
			$stat = Fs::stat( (string) $file );

			if ( null !== $stat ) {
				$lines .= self::line( (string) $file, 'wp-config.php', self::PART_CONFIG, $stat, '', '' );
				$state  = self::count( $state, $stat[0] );
			}
		}
		$state['extra'] = array();

		while ( array() !== $stack && microtime( true ) < $deadline ) {
			$dir = (string) array_pop( $stack );

			foreach ( Fs::names( $dir ) as $name ) {
				$path = $dir . '/' . $name;
				$zip  = self::zip_name( $path, $roots );

				if ( null === $zip || null === Paths::normalize( $zip ) || self::skipped( $path, $name, $roots ) ) {
					continue;
				}

				if ( Fs::is_link( $path ) ) {
					if ( count( (array) $state['links'] ) < self::NOTES_MAX ) {
						$state['links'][] = $zip;
					}
					continue;
				}

				if ( is_dir( $path ) ) {
					if ( ! $excludes->matches( $zip, true ) && self::wanted( $path, $parts, $roots ) && ! in_array( $path, (array) $roots['tops'], true ) ) {
						$stack[] = $path;
					}
					continue;
				}

				$part = self::classify( $path, $roots );

				if ( ! in_array( $part, $parts, true ) || $excludes->matches( $zip, false ) ) {
					continue;
				}

				$stat = Fs::stat( $path );

				if ( null === $stat ) {
					continue;
				}

				if ( self::PART_UPLOADS === $part && $max > 0 && $stat[0] > $max ) {
					$state['big'] = (int) ( $state['big'] ?? 0 ) + 1;
					continue;
				}

				$group  = self::group( $path, $roots );
				$lines .= self::line( $path, $zip, $part, $stat, $group[0], $group[1] );
				$state  = self::count( $state, $stat[0] );
			}

			if ( strlen( $lines ) > 1048576 ) {
				self::append_list( $state, $lines );
				$lines = '';
			}
		}

		self::append_list( $state, $lines );
		$state['stack'] = $stack;

		if ( array() !== $stack ) {
			return $state;
		}

		if ( 0 === (int) $state['count'] ) {
			throw new \RuntimeException( __( 'There are no files to back up in the chosen groups.', 'wm-warp' ) );
		}

		$free = Fs::free( (string) $state['dir'] );

		if ( $free >= 0 && $free < (int) $state['bytes'] ) {
			/* translators: 1: size of the files, 2: free space. */
			throw new \RuntimeException( sprintf( __( 'There is not enough free disk space on this server: the files take %1$s, only %2$s is free.', 'wm-warp' ), self::size( (int) $state['bytes'] ), self::size( $free ) ) );
		}

		$state['writer'] = ZipWriter::create( self::zip_path( $state ) );
		$state['phase']  = 'files';

		return $state;
	}

	/**
	 * Adds files from the list to the ZIP.
	 *
	 * @param array<string, mixed> $state    State.
	 * @param float                $deadline End of the step.
	 * @return array<string, mixed>
	 * @throws \RuntimeException When the list cannot be read.
	 */
	private static function write( array $state, float $deadline ): array {
		$writer = new ZipWriter( (array) $state['writer'] );
		$list   = fopen( self::list_path( $state ), 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Local backup file.

		if ( false === $list ) {
			throw new \RuntimeException( __( 'The backup could not be saved; the disk may be full.', 'wm-warp' ) );
		}

		try {
			fseek( $list, (int) $state['position'] );

			while ( microtime( true ) < $deadline ) {
				if ( is_array( $state['file'] ) ) {
					$state = self::continue_file( $state, $writer );
					continue;
				}

				$line = fgets( $list );

				if ( false === $line ) {
					$state['phase'] = 'close';
					break;
				}

				$state['position'] = (int) ftell( $list );
				$entry             = json_decode( $line, true );

				if ( is_array( $entry ) ) {
					$state = self::add_file( $state, $writer, $entry );
				}
			}
		} finally {
			fclose( $list ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Local backup file.
		}

		$state['writer'] = $writer->state();

		return $state;
	}

	/**
	 * Adds one file: whole, or starts a large one.
	 *
	 * @param array<string, mixed> $state  State.
	 * @param ZipWriter            $writer ZIP.
	 * @param array<mixed>         $entry  Line of the list: absolute path, name in the ZIP, part, size, time, group, path in the group.
	 * @return array<string, mixed>
	 */
	private static function add_file( array $state, ZipWriter $writer, array $entry ): array {
		$path   = (string) ( $entry[0] ?? '' );
		$zip    = (string) ( $entry[1] ?? '' );
		$listed = (int) ( $entry[3] ?? 0 );
		$stat   = Fs::stat( $path );

		if ( null === $stat || ! is_readable( $path ) ) {
			return self::skip( $state, $zip, $listed );
		}

		$meta = array(
			'kind'   => 'file',
			'part'   => (string) ( $entry[2] ?? '' ),
			'group'  => (string) ( $entry[5] ?? '' ),
			'path'   => (string) ( $entry[6] ?? '' ),
			'size'   => $stat[0],
			'mtime'  => $stat[1],
			'hash'   => '',
			'listed' => $listed,
		);

		if ( $stat[0] <= self::WHOLE_LIMIT ) {
			$data = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file of the site.

			if ( false === $data || strlen( $data ) !== $stat[0] ) {
				return self::skip( $state, $zip, $listed );
			}

			$meta['hash'] = hash( 'xxh128', $data );
			$writer->add( $zip, $data, $stat[1], Reader::compressible( $zip ), $meta );
			++$state['written'];
			$state['done'] = (int) $state['done'] + $listed;

			return $state;
		}

		$hash = Fs::hash( $path );

		if ( null === $hash ) {
			return self::skip( $state, $zip, $listed );
		}

		$meta['hash'] = $hash;
		$writer->begin( $zip, $stat[0], $stat[1], $meta );
		$state['file'] = array(
			'path'   => $path,
			'zip'    => $zip,
			'offset' => 0,
			'size'   => $stat[0],
			'listed' => $listed,
		);

		return $state;
	}

	/**
	 * Appends the next part of a large file.
	 *
	 * @param array<string, mixed> $state  State.
	 * @param ZipWriter            $writer ZIP.
	 * @return array<string, mixed>
	 * @throws \RuntimeException When the file changed while it was being written.
	 */
	private static function continue_file( array $state, ZipWriter $writer ): array {
		$file   = (array) $state['file'];
		$offset = (int) $file['offset'];
		$size   = (int) $file['size'];
		$length = min( self::PART_BYTES, $size - $offset );
		$data   = Fs::read( (string) $file['path'], $offset, $length );

		if ( strlen( $data ) !== $length ) {
			/* translators: %s: path of the file. */
			throw new \RuntimeException( sprintf( __( 'The file %s changed during the backup. Try the backup again.', 'wm-warp' ), (string) $file['zip'] ) );
		}

		$complete       = $writer->append( $offset, $data );
		$file['offset'] = $offset + $length;
		$state['file']  = $file;

		if ( $complete ) {
			$state['file'] = null;
			++$state['written'];
			$state['done'] = (int) $state['done'] + (int) $file['listed'];
		}

		return $state;
	}

	/**
	 * Notes a file that disappeared or cannot be read since the list was made.
	 *
	 * @param array<string, mixed> $state  State.
	 * @param string               $zip    Name in the ZIP.
	 * @param int                  $listed Size in the list.
	 * @return array<string, mixed>
	 */
	private static function skip( array $state, string $zip, int $listed ): array {
		if ( count( (array) $state['skipped'] ) < self::NOTES_MAX ) {
			$state['skipped'][] = $zip;
		}

		$state['done'] = (int) $state['done'] + $listed;

		return $state;
	}

	/**
	 * Writes the indexes, README.md and the manifest, finishes the ZIP and saves the backup.
	 *
	 * @param array<string, mixed> $state State.
	 * @return array{done: bool, percent: int, text: string, id: string, size: int}
	 * @throws \RuntimeException When the ZIP cannot be finished.
	 */
	private static function finish( array $state ): array {
		$writer = new ZipWriter( (array) $state['writer'] );
		$index  = array();
		$counts = array();
		$parts  = array();

		foreach ( $writer->records() as $record ) {
			$meta = is_array( $record['meta'] ?? null ) ? $record['meta'] : array();

			if ( 'file' !== ( $meta['kind'] ?? '' ) ) {
				continue;
			}

			$part           = (string) $meta['part'];
			$parts[ $part ] = array(
				'count' => (int) ( $parts[ $part ]['count'] ?? 0 ) + 1,
				'bytes' => (int) ( $parts[ $part ]['bytes'] ?? 0 ) + (int) $meta['size'],
			);

			$group = (string) $meta['group'];

			if ( '' === $group ) {
				continue;
			}

			// The same layout as an export package: size, time, hash, data offset, stored length, method.
			$index[ $group ][ (string) $meta['path'] ] = array( (int) $meta['size'], (int) $meta['mtime'], (string) $meta['hash'], (int) $record['data'], (int) $record['length'], (int) $record['method'] );
			$counts[ $group ]                          = array(
				'count' => (int) ( $counts[ $group ]['count'] ?? 0 ) + 1,
				'bytes' => (int) ( $counts[ $group ]['bytes'] ?? 0 ) + (int) $meta['size'],
			);
		}

		$files = array();
		foreach ( $index as $group => $map ) {
			$name = 'warp-index/' . $group . '.json';
			$writer->add( $name, (string) wp_json_encode( (object) $map, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ), time(), true );

			$files[ $group ] = array(
				'mode'  => 'backup',
				'count' => $counts[ $group ]['count'],
				'bytes' => $counts[ $group ]['bytes'],
				'index' => $name,
				'items' => self::items( $group, array_keys( $map ) ),
			);
		}

		$id       = (string) $state['id'];
		$complete = self::PRESET_COMPLETE === $state['preset'];
		$type     = $complete ? Backups::COMPLETE : self::FILES;
		$database = is_array( $state['database'] ) ? $state['database'] : null;
		$backup   = array(
			'type'     => $type,
			'preset'   => (string) $state['preset'],
			'parts'    => (object) $parts,
			'excludes' => array_values( (array) $state['excludes'] ),
			'roots'    => self::root_names( (array) $state['roots'] ),
			'links'    => array_values( (array) $state['links'] ),
			'skipped'  => array_values( (array) $state['skipped'] ),
			'note'     => (string) $state['note'],
		);

		if ( is_array( $state['media'] ?? null ) && array() !== $state['media'] ) {
			$backup['media'] = $state['media'];
			$backup['big']   = (int) ( $state['big'] ?? 0 );
		}

		if ( null !== $database ) {
			$backup['database'] = array(
				'entry'  => self::DATABASE_ENTRY,
				'size'   => (int) $database['size'],
				'tables' => (int) $database['tables'],
				'rows'   => (int) $database['rows'],
			);
		}

		$package = array(
			'format'    => Packages::FORMAT,
			'version'   => Packages::VERSION,
			'warp'      => VERSION,
			'created'   => (int) $state['created'],
			'source'    => (array) $state['source'],
			'selection' => array(
				'database' => false,
				'files'    => array_keys( $files ),
			),
			'tables'    => array(),
			'files'     => (object) $files,
			'backup'    => $backup,
		);

		$writer->add( 'README.md', self::readme( $package, $parts ), time(), true );
		$writer->add( Packages::MANIFEST, (string) wp_json_encode( $package, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ), time(), true );
		$writer->close();

		$dir  = (string) $state['dir'];
		$size = (int) filesize( self::zip_path( $state ) );

		$manifest = array(
			'format'   => Backups::FORMAT,
			'version'  => Backups::VERSION,
			'id'       => $id,
			'type'     => $type,
			'file'     => $id . '.zip',
			'created'  => (int) $state['created'],
			'finished' => time(),
			'home'     => home_url(),
			'warp'     => VERSION,
			'preset'   => (string) $state['preset'],
			'parts'    => array_keys( $parts ),
			'groups'   => array_keys( $files ),
			'files'    => max( 0, (int) $state['written'] - ( null !== $database ? 1 : 0 ) ),
			'bytes'    => array_sum( array_column( $parts, 'bytes' ) ) - (int) ( $database['size'] ?? 0 ),
			'skipped'  => count( (array) $state['skipped'] ),
			'big'      => (int) ( $state['big'] ?? 0 ),
			'media'    => is_array( $state['media'] ?? null ) && array() !== $state['media'],
			'note'     => (string) $state['note'],
			'by'       => (string) $state['by'],
		);

		if ( null !== $database ) {
			$manifest['database'] = $backup['database'];
		}

		Backups::save_manifest( $dir, $manifest );

		wp_delete_file( self::list_path( $state ) );

		if ( file_exists( self::database_path( $state ) ) ) {
			wp_delete_file( self::database_path( $state ) );
		}
		$entry = self::entry( $state, Backups::KEPT, $size );
		Backups::add_history( $entry );
		Log::result( 'backup', 'done', array( 'backup' => $entry + array( 'seconds' => max( 1, time() - (int) $state['created'] ) ) ) );
		Storage::delete_json( self::STATE_DIR, self::STATE_NAME );

		return array(
			'done'    => true,
			'percent' => 100,
			'text'    => null !== $database
				/* translators: 1: number of tables, 2: number of files, 3: size of the backup, 4: duration in seconds. */
				? sprintf( __( '%1$d tables and %2$s files, %3$s, %4$d s', 'wm-warp' ), (int) $database['tables'], self::number( (int) $manifest['files'] ), self::size( $size ), max( 1, time() - (int) $state['created'] ) )
				/* translators: 1: number of files, 2: size of the backup, 3: duration in seconds. */
				: sprintf( __( '%1$s files, %2$s, %3$d s', 'wm-warp' ), self::number( (int) $state['written'] ), self::size( $size ), max( 1, time() - (int) $state['created'] ) ),
			'id'      => $id,
			'size'    => $size,
		);
	}

	/**
	 * Plugins or themes found in the backup, with their names and versions.
	 *
	 * @param string   $group Group.
	 * @param string[] $paths Paths in the group.
	 * @phpstan-param list<string> $paths
	 * @return list<array<string, mixed>>
	 */
	private static function items( string $group, array $paths ): array {
		if ( Groups::UPLOADS === $group ) {
			return array();
		}

		$found = array_fill_keys( array_map( array( Paths::class, 'item' ), $paths ), true );
		$all   = Groups::PLUGINS === $group ? Items::plugins() : Items::themes();

		return array_values( array_filter( $all, static fn( array $item ): bool => isset( $found[ $item['item'] ] ) ) );
	}

	/**
	 * README.md for people who open the backup.
	 *
	 * @param array<string, mixed>                         $package Manifest of the package.
	 * @param array<string, array{count: int, bytes: int}> $parts   Files by part.
	 */
	private static function readme( array $package, array $parts ): string {
		$source   = (array) $package['source'];
		$backup   = (array) $package['backup'];
		$names    = array(
			self::PART_CORE    => 'WordPress (wp-admin, wp-includes and the files of WordPress in its folder)',
			self::PART_CONFIG  => 'Configuration (wp-config.php, .htaccess, .user.ini, drop-ins…)',
			self::PART_UPLOADS => 'Media (uploads)',
			self::PART_PLUGINS => 'Plugins (plugins, mu-plugins)',
			self::PART_THEMES  => 'Themes',
			self::PART_OTHER   => 'Other files in wp-content',
			self::PART_REST    => 'Other files in the WordPress folder',
		);
		$database = is_array( $backup['database'] ?? null ) ? $backup['database'] : null;
		$lines    = array(
			null !== $database ? '# WM Warp complete backup' : '# WM Warp backup of files',
			'',
			'- Site: ' . (string) ( $source['name'] ?? '' ) . ' (' . (string) ( $source['home'] ?? '' ) . ')',
			'- Created: ' . gmdate( 'Y-m-d H:i', (int) $package['created'] ) . ' UTC, Warp ' . (string) $package['warp'],
			'- WordPress ' . (string) ( $source['wp'] ?? '' ) . ', PHP ' . (string) ( $source['php'] ?? '' ),
			'- Preset: ' . (string) $backup['preset'],
			'',
			'## Contents',
			'',
		);

		foreach ( $parts as $part => $info ) {
			if ( self::PART_DATABASE === $part ) {
				$lines[] = '- Database: `' . self::DATABASE_ENTRY . '`, ' . (int) ( $database['tables'] ?? 0 ) . ' tables, ' . (int) ( $database['rows'] ?? 0 ) . ' rows, ' . $info['bytes'] . ' bytes';
				continue;
			}

			$lines[] = '- ' . ( $names[ $part ] ?? $part ) . ': ' . $info['count'] . ' files, ' . $info['bytes'] . ' bytes';
		}

		$lines[] = '';
		$lines[] = 'The files keep the layout of the site: the root of this ZIP is the WordPress folder.';

		foreach ( (array) $backup['roots'] as $name => $where ) {
			if ( 'outside' === $where ) {
				$lines[] = 'The folder `' . (string) $name . '` was outside the WordPress folder on the site; it is stored under its usual name.';
			}
		}

		if ( array() !== (array) $backup['excludes'] ) {
			$lines[] = '';
			$lines[] = 'Left out (.gitignore format): `' . implode( '`, `', array_map( 'strval', (array) $backup['excludes'] ) ) . '`.';
		}

		if ( isset( $backup['media'] ) ) {
			$lines[] = '';
			$lines[] = 'Not all media are in this backup: it was made with presets of media files' . ( (int) ( $backup['big'] ?? 0 ) > 0 ? ' (' . (int) $backup['big'] . ' files over ' . (int) ( $backup['media']['mb'] ?? 0 ) . ' MB left out)' : '' ) . '. Restore it without deleting the other media of the site.';
		}

		if ( array() !== (array) $backup['links'] ) {
			$lines[] = '';
			$lines[] = 'Links and junctions are not backed up: `' . implode( '`, `', array_map( 'strval', (array) $backup['links'] ) ) . '`.';
		}

		$lines[] = '';
		$lines[] = '## Restore';
		$lines[] = '';
		if ( null !== $database ) {
			$lines[] = '- With Warp: Tools → Warp → Backups → Restore, or upload this ZIP in Export / Import. Warp restores the database, media, plugins and themes at once, with Confirm and Undo.';
			$lines[] = '- By hand: unpack the ZIP and upload the files by FTP into the WordPress folder (configuration and WordPress itself are restored only this way). Import `' . self::DATABASE_ENTRY . '` (gzip-compressed SQL, TIMESTAMP values in UTC) by phpMyAdmin, Adminer, WP-CLI (`gunzip -c ' . self::DATABASE_ENTRY . ' | wp db import -`) or mysql.';
			$lines[] = '- `warp-manifest.json`, `' . self::DATABASE_ENTRY . '` and the folder `warp-index` are for Warp; they are not part of the site.';
		} else {
			$lines[] = '- With Warp: Tools → Warp → Backups → Restore, or upload this ZIP in Export / Import. Warp restores media, plugins and themes with Confirm and Undo.';
			$lines[] = '- By hand: unpack the ZIP and upload the files you need by FTP into the WordPress folder (configuration and WordPress itself are restored only this way).';
			$lines[] = '- `warp-manifest.json` and the folder `warp-index` are for Warp; they are not part of the site.';
		}

		return implode( "\n", $lines ) . "\n";
	}

	/**
	 * Roots of the site: the WordPress folder, wp-content and the folders of the groups.
	 *
	 * @return array<string, mixed>
	 */
	private static function roots(): array {
		$roots = array(
			'abspath' => self::slash( ABSPATH ),
			'content' => self::slash( WP_CONTENT_DIR ),
			'uploads' => self::slash( Groups::root( Groups::UPLOADS ) ),
			'plugins' => self::slash( WP_PLUGIN_DIR ),
			'mu'      => self::slash( WPMU_PLUGIN_DIR ),
			'themes'  => self::slash( get_theme_root() ),
			'warp'    => self::slash( WP_CONTENT_DIR ) . '/wm-warp',
		);

		$roots['tops'] = self::tops( $roots );

		return $roots;
	}

	/**
	 * Folders to walk: the WordPress folder and the roots that lie outside it (each only once).
	 *
	 * @param array<string, mixed> $roots Roots.
	 * @return list<string>
	 */
	private static function tops( array $roots ): array {
		$tops = array( (string) $roots['abspath'] );

		foreach ( array( 'content', 'uploads', 'plugins', 'mu', 'themes' ) as $key ) {
			$root   = (string) $roots[ $key ];
			$inside = false;

			foreach ( $tops as $top ) {
				if ( $root === $top || str_starts_with( $root, $top . '/' ) ) {
					$inside = true;
					break;
				}
			}

			if ( ! $inside && is_dir( $root ) ) {
				$tops[] = $root;
			}
		}

		return $tops;
	}

	/**
	 * Where the roots were, for the manifest: "inside" the WordPress folder, or "outside".
	 *
	 * @param array<string, mixed> $roots Roots.
	 * @return array<string, string>
	 */
	private static function root_names( array $roots ): array {
		$names = array();

		foreach ( array( 'content', 'uploads', 'plugins', 'mu', 'themes' ) as $key ) {
			$zip = self::zip_name( (string) $roots[ $key ], $roots );

			if ( null !== $zip ) {
				$names[ $zip ] = self::inside( (string) $roots[ $key ], (string) $roots['abspath'] ) ? 'inside' : 'outside';
			}
		}

		return $names;
	}

	/**
	 * The file wp-config.php one folder above WordPress, when WordPress uses it and the configuration is chosen.
	 *
	 * @param string[] $parts Chosen parts.
	 * @phpstan-param list<string> $parts
	 * @return list<string>
	 */
	private static function outer_config( array $parts ): array {
		$abspath = self::slash( ABSPATH );
		$outer   = dirname( $abspath ) . '/wp-config.php';

		if ( ! in_array( self::PART_CONFIG, $parts, true ) || file_exists( $abspath . '/wp-config.php' ) || file_exists( dirname( $abspath ) . '/wp-settings.php' ) || ! is_file( $outer ) || is_link( $outer ) ) {
			return array();
		}

		return array( $outer );
	}

	/**
	 * Name of a path in the ZIP: from the WordPress folder; roots outside it under their usual names.
	 *
	 * @param string               $path  Absolute path.
	 * @param array<string, mixed> $roots Roots.
	 */
	private static function zip_name( string $path, array $roots ): ?string {
		$abspath = (string) ( $roots['abspath'] ?? self::slash( ABSPATH ) );

		if ( self::inside( $path, $abspath ) ) {
			return $path === $abspath ? '' : substr( $path, strlen( $abspath ) + 1 );
		}

		$usual = array(
			'uploads' => 'wp-content/uploads',
			'plugins' => 'wp-content/plugins',
			'mu'      => 'wp-content/mu-plugins',
			'themes'  => 'wp-content/themes',
			'content' => 'wp-content',
		);

		foreach ( $usual as $key => $name ) {
			$root = (string) ( $roots[ $key ] ?? '' );

			if ( '' !== $root && self::inside( $path, $root ) ) {
				return $path === $root ? $name : $name . substr( $path, strlen( $root ) );
			}
		}

		return null;
	}

	/**
	 * Part a file belongs to.
	 *
	 * @param string               $path  Absolute path.
	 * @param array<string, mixed> $roots Roots.
	 */
	private static function classify( string $path, array $roots ): string {
		foreach ( array(
			'uploads' => self::PART_UPLOADS,
			'plugins' => self::PART_PLUGINS,
			'mu'      => self::PART_PLUGINS,
			'themes'  => self::PART_THEMES,
		) as $key => $part ) {
			if ( self::inside( $path, (string) $roots[ $key ] ) && $path !== $roots[ $key ] ) {
				return $part;
			}
		}

		$content = (string) $roots['content'];

		if ( self::inside( $path, $content ) && $path !== $content ) {
			return dirname( $path ) === $content && in_array( basename( $path ), self::DROPINS, true ) ? self::PART_CONFIG : self::PART_OTHER;
		}

		$abspath  = (string) $roots['abspath'];
		$relative = self::inside( $path, $abspath ) ? substr( $path, strlen( $abspath ) + 1 ) : '';
		$first    = explode( '/', $relative )[0];

		if ( in_array( $first, array( 'wp-admin', 'wp-includes' ), true ) ) {
			return self::PART_CORE;
		}

		if ( $first === $relative && in_array( $relative, self::CORE_FILES, true ) ) {
			return self::PART_CORE;
		}

		if ( $first === $relative && in_array( $relative, self::CONFIG_FILES, true ) ) {
			return self::PART_CONFIG;
		}

		return self::PART_REST;
	}

	/**
	 * Group of the migration a file belongs to (for the restore by the Import) and its path in the group.
	 *
	 * @param string               $path  Absolute path.
	 * @param array<string, mixed> $roots Roots.
	 * @return array{0: string, 1: string}
	 */
	private static function group( string $path, array $roots ): array {
		foreach ( array( Groups::UPLOADS, Groups::PLUGINS, Groups::THEMES ) as $group ) {
			$root = (string) $roots[ $group ];

			if ( self::inside( $path, $root ) && $path !== $root ) {
				return array( $group, substr( $path, strlen( $root ) + 1 ) );
			}
		}

		return array( '', '' );
	}

	/**
	 * Whether a folder may contain files of the chosen parts.
	 *
	 * @param string               $dir   Absolute path of the folder.
	 * @param string[]             $parts Chosen parts.
	 * @phpstan-param list<string> $parts
	 * @param array<string, mixed> $roots Roots.
	 */
	private static function wanted( string $dir, array $parts, array $roots ): bool {
		// Everything below the folder belongs to its part, unless a root of another part lies below it.
		if ( in_array( self::classify( $dir . '/x', $roots ), $parts, true ) ) {
			return true;
		}

		$below = array(
			'uploads' => self::PART_UPLOADS,
			'plugins' => self::PART_PLUGINS,
			'mu'      => self::PART_PLUGINS,
			'themes'  => self::PART_THEMES,
			'content' => in_array( self::PART_OTHER, $parts, true ) ? self::PART_OTHER : self::PART_CONFIG,
		);

		foreach ( $below as $key => $part ) {
			$root = (string) $roots[ $key ];

			if ( in_array( $part, $parts, true ) && ( $root === $dir || str_starts_with( $root, $dir . '/' ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a path never goes into a backup: Warp's own folder and staging folders.
	 *
	 * @param string               $path  Absolute path.
	 * @param string               $name  Name.
	 * @param array<string, mixed> $roots Roots.
	 */
	private static function skipped( string $path, string $name, array $roots ): bool {
		return str_starts_with( $name, Groups::STAGING_PREFIX ) || self::inside( $path, (string) $roots['warp'] );
	}

	/**
	 * Whether a path is a root or lies inside it.
	 *
	 * @param string $path Absolute path.
	 * @param string $root Absolute root.
	 */
	private static function inside( string $path, string $root ): bool {
		if ( '' === $root ) {
			return false;
		}

		if ( Groups::case_insensitive() ) {
			$path = strtolower( $path );
			$root = strtolower( $root );
		}

		return $path === $root || str_starts_with( $path, $root . '/' );
	}

	/**
	 * Line of the list of files.
	 *
	 * @param string                $path  Absolute path.
	 * @param string                $zip   Name in the ZIP.
	 * @param string                $part  Part.
	 * @param array{0: int, 1: int} $stat Size and time.
	 * @param string                $group Group of the migration ('' = none).
	 * @param string                $in    Path in the group.
	 */
	private static function line( string $path, string $zip, string $part, array $stat, string $group, string $in ): string {
		return (string) wp_json_encode( array( $path, $zip, $part, $stat[0], $stat[1], $group, $in ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE ) . "\n";
	}

	/**
	 * Counts a listed file.
	 *
	 * @param array<string, mixed> $state State.
	 * @param int                  $size Size.
	 * @return array<string, mixed>
	 */
	private static function count( array $state, int $size ): array {
		++$state['count'];
		$state['bytes'] = (int) $state['bytes'] + $size;

		return $state;
	}

	/**
	 * Appends lines to the list of files.
	 *
	 * @param array<string, mixed> $state State.
	 * @param string               $lines Lines.
	 * @throws \RuntimeException When the disk is full.
	 */
	private static function append_list( array $state, string $lines ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Local backup file.
		if ( '' !== $lines && strlen( $lines ) !== file_put_contents( self::list_path( $state ), $lines, FILE_APPEND ) ) {
			throw new \RuntimeException( __( 'The backup could not be saved; the disk may be full.', 'wm-warp' ) );
		}
	}

	/**
	 * Removes a failed backup and writes the reason into the history.
	 *
	 * @param array<string, mixed> $state State.
	 * @param \Throwable           $error Error.
	 * @param array<string, mixed> $details More details for the log.
	 */
	private static function fail( array $state, \Throwable $error, array $details = array() ): void {
		$entry = self::entry( $state, Backups::FAILED, 0, self::message( $error ) );
		Backups::add_history( $entry );
		Log::exception(
			'backup',
			$error,
			array(
				'backup'  => $entry,
				'phase'   => (string) ( $state['phase'] ?? '' ),
				'details' => $details,
			),
			self::message( $error )
		);
		self::discard();
	}

	/**
	 * Ends the running backup as failed after PHP stopped its step (shutdown function); the reason goes
	 * into the history and the log.
	 *
	 * @param array{message: string, file: string, line: int} $fatal Fatal error of PHP.
	 * @param string                                          $limit memory_limit of PHP before the shutdown.
	 * @return string|null Reason for the user, null when no backup was running.
	 */
	public static function crashed( array $fatal, string $limit ): ?string {
		$state = self::current();

		if ( null === $state ) {
			return null;
		}

		$text = match ( true ) {
			/* translators: %s: memory_limit of PHP, e.g. 256M. */
			str_contains( $fatal['message'], 'Allowed memory size' ) => sprintf( __( 'PHP of this site ran out of memory (memory_limit %s) during the backup.', 'wm-warp' ), $limit ),
			str_contains( $fatal['message'], 'Maximum execution time' ) => __( 'PHP of this site ran out of time during the backup.', 'wm-warp' ),
			/* translators: %s: error message of PHP. */
			default => sprintf( __( 'PHP of this site stopped with an error: %s', 'wm-warp' ), $fatal['message'] ),
		};

		self::fail( $state, new \ErrorException( $text, 0, E_ERROR, $fatal['file'], $fatal['line'] ), array( 'error' => $fatal['message'] ) );

		return $text;
	}

	/**
	 * History entry.
	 *
	 * @param array<string, mixed> $state State.
	 * @param string               $fate  What happened with the backup.
	 * @param int                  $size  Size of the file.
	 * @param string               $error Reason of a failure.
	 * @return array<string, mixed>
	 */
	private static function entry( array $state, string $fate, int $size, string $error = '' ): array {
		return array(
			'id'      => (string) $state['id'],
			'type'    => self::PRESET_COMPLETE === $state['preset'] ? Backups::COMPLETE : self::FILES,
			'preset'  => (string) $state['preset'],
			'created' => (int) $state['created'],
			'size'    => $size,
			// The database of a complete backup is the first entry of the ZIP, not a file of the site.
			'files'   => max( 0, (int) $state['written'] - ( is_array( $state['database'] ?? null ) ? 1 : 0 ) ),
			'result'  => '' === $error ? 'ok' : 'error',
			'error'   => $error,
			'fate'    => $fate,
			'by'      => (string) $state['by'],
			'note'    => (string) $state['note'],
		);
	}

	/**
	 * Percentage done: the list is a small part, the rest by bytes written.
	 *
	 * @param array<string, mixed> $state State.
	 */
	private static function percent( array $state ): int {
		// A complete backup: the database takes the first fifth.
		$base  = self::PRESET_COMPLETE === $state['preset'] ? 20 : 0;
		$share = 100 - $base;

		if ( 'database' === $state['phase'] ) {
			return (int) floor( $base * (int) ( $state['db_step']['percent'] ?? 0 ) / 100 );
		}

		if ( 'scan' === $state['phase'] ) {
			return $base + 1;
		}

		$done = (int) $state['done'] + ( is_array( $state['file'] ) ? (int) $state['file']['offset'] : 0 );

		return (int) min( 99, $base + 2 + floor( ( $share - 3 ) * $done / max( 1, (int) $state['bytes'] ) ) );
	}

	/**
	 * Progress as text.
	 *
	 * @param array<string, mixed> $state State.
	 */
	private static function text( array $state ): string {
		if ( 'database' === $state['phase'] ) {
			$text = (string) ( $state['db_step']['text'] ?? '' );

			if ( '' === $text ) {
				return __( 'Backing up the database…', 'wm-warp' );
			}

			/* translators: %s: progress of the database backup, e.g. "Table 3 of 118: wp_posts (2,000 rows written)". */
			return sprintf( __( 'Database: %s', 'wm-warp' ), $text );
		}

		if ( 'scan' === $state['phase'] ) {
			/* translators: 1: number of files found, 2: their size. */
			return sprintf( __( 'Looking for files: %1$s files, %2$s', 'wm-warp' ), self::number( (int) $state['count'] ), self::size( (int) $state['bytes'] ) );
		}

		/* translators: 1: files written, 2: number of files, 3: size written, 4: size of all files. */
		return sprintf( __( 'File %1$s of %2$s (%3$s of %4$s)', 'wm-warp' ), self::number( (int) $state['written'] ), self::number( (int) $state['count'] ), self::size( (int) $state['done'] ), self::size( (int) $state['bytes'] ) );
	}

	/**
	 * Message of an error for the user.
	 *
	 * @param \Throwable $error Error.
	 */
	private static function message( \Throwable $error ): string {
		return $error instanceof \RuntimeException || $error instanceof \ErrorException ? $error->getMessage() : sprintf(
			/* translators: %s: technical error message. */
			__( 'The backup failed: %s', 'wm-warp' ),
			$error->getMessage()
		);
	}

	/**
	 * Path of the ZIP.
	 *
	 * @param array<string, mixed> $state State.
	 */
	private static function zip_path( array $state ): string {
		return (string) $state['dir'] . (string) $state['id'] . '.zip';
	}

	/**
	 * Path of the database of a complete backup while it waits for the ZIP.
	 *
	 * @param array<string, mixed> $state State.
	 */
	private static function database_path( array $state ): string {
		return (string) $state['dir'] . (string) $state['id'] . '.sql.gz';
	}

	/**
	 * Path of the list of files.
	 *
	 * @param array<string, mixed> $state State.
	 */
	private static function list_path( array $state ): string {
		return (string) $state['dir'] . (string) $state['id'] . '.list';
	}

	/**
	 * Saves the state.
	 *
	 * @param array<string, mixed> $state State.
	 */
	private static function save( array $state ): void {
		Storage::write_json( self::STATE_DIR, self::STATE_NAME, $state );
	}

	/**
	 * Absolute path with forward slashes and without a trailing slash.
	 *
	 * @param string $path Path.
	 */
	private static function slash( string $path ): string {
		return Fs::slashes( $path );
	}

	/**
	 * Number as plain text (number_format_i18n() puts &nbsp; between thousands in some languages).
	 *
	 * @param int $number Number.
	 */
	private static function number( int $number ): string {
		return html_entity_decode( number_format_i18n( $number ), ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * Data size as plain text.
	 *
	 * @param int $bytes Bytes.
	 */
	private static function size( int $bytes ): string {
		return html_entity_decode( (string) size_format( $bytes, 1 ), ENT_QUOTES, 'UTF-8' );
	}
}
