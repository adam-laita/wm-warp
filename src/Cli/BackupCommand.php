<?php
/**
 * WP-CLI commands of backups (build plan 5, 9).
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Cli;

use WM\Warp\Admin\BackupActions;
use WM\Warp\Admin\MediaPresets;
use WM\Warp\Admin\MigrationForm;
use WM\Warp\Api\Environment;
use WM\Warp\Backup\Backups;
use WM\Warp\Backup\DatabaseBackup;
use WM\Warp\Backup\FileBackup;
use WM\Warp\Database\Schema;
use WM\Warp\Files\Groups;
use WM\Warp\Migration\Runner;
use WM\Warp\Package\PackageReader;
use WM\Warp\Package\Packages;
use WM\Warp\Sites\SiteIdentity;
use WM\Warp\Support\Log;
use WM\Warp\Support\Memory;
use WP_CLI;
use WP_CLI\Utils;

/**
 * Creates, lists, restores and deletes backups of this site, as the Backups tab.
 *
 * ## EXAMPLES
 *
 *     # Back up the whole site: database, media, plugins, themes, core and configuration.
 *     $ wp warp backup create
 *
 *     # Back up the database every night from cron and keep the last 7 of these backups.
 *     $ wp warp backup create --database --keep=7 --note="Nightly"
 */
final class BackupCommand {

	/**
	 * Author of the backups made from WP-CLI.
	 */
	private const BY = 'WP-CLI';

	/**
	 * Constructor.
	 *
	 * @param SiteIdentity $identity Identity of this site.
	 * @param Runs         $runs     Runs of migrations (restore).
	 */
	public function __construct( private SiteIdentity $identity, private Runs $runs ) {}

	/**
	 * Creates a backup of this site, as the Backups tab.
	 *
	 * Without options it backs up the whole site in one ZIP: the whole database and all files including WordPress and the configuration (Complete backup). --database or an option of the database backs up only the database, --files or an option of the files only the files.
	 *
	 * ## OPTIONS
	 *
	 * [--database]
	 * : Only the database (.sql.gz).
	 *
	 * [--files]
	 * : Only the files (ZIP), with --preset; the whole site by default.
	 *
	 * [--tables=<tables>]
	 * : Database: all (default), prefix (tables with the prefix of WordPress), or a comma-separated list of tables.
	 *
	 * [--[no-]compress]
	 * : Database: compress the file (.sql.gz). On by default.
	 *
	 * [--preset=<preset>]
	 * : Files: site (default), content, media, plugins, themes, code, config or custom (with --parts).
	 *
	 * [--parts=<parts>]
	 * : Files with --preset=custom: uploads, plugins, themes, other, config, core; separated by commas.
	 *
	 * [--exclude=<patterns>]
	 * : Files: more patterns to leave out (format of .gitignore, paths from the WordPress folder), separated by commas.
	 *
	 * [--media-skip=<kinds>]
	 * : Files with media: leave out video, audio, archives; separated by commas.
	 *
	 * [--media-larger-than=<mb>]
	 * : Files with media: leave out media files larger than this size in MB.
	 *
	 * [--media-only=<kind>]
	 * : Files with media: only images, svg, fonts, documents, or a comma-separated list of extensions.
	 *
	 * [--note=<note>]
	 * : Note of the backup.
	 *
	 * [--keep=<number>]
	 * : After the backup, keep only this number of the newest backups of the same kind made from WP-CLI and delete the older ones (for cron). The same kind: database, files with the same preset, or the whole site. Backups made in the Backups tab are never deleted.
	 *
	 * [--type=<type>]
	 * : Older form of --database and --files: database, files or complete.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp warp backup create --note="Before the update"
	 *     $ wp warp backup create --database --tables=prefix
	 *     $ wp warp backup create --preset=media --media-skip=video
	 *     $ wp warp backup create --database --keep=7
	 *
	 * @param string[]                   $args       Positional arguments.
	 * @param array<string, string|bool> $assoc_args Options.
	 */
	public function create( array $args, array $assoc_args ): void {
		try {
			$type = self::kind( $assoc_args );
			$keep = self::keep( $assoc_args );
		} catch ( \InvalidArgumentException $error ) {
			WP_CLI::error( $error->getMessage() );
		}

		$note = mb_substr( sanitize_text_field( Options::text( $assoc_args, 'note' ) ), 0, 200 );
		$by   = self::BY;

		// A fatal error of PHP (memory) ends the running backup as failed and goes into the log.
		Log::on_fatal( static fn(): ?string => BackupActions::fatal_json( 'step' ) );
		// WordPress then prints its general "critical error": print the reason of Warp instead.
		add_filter(
			'wp_php_error_message',
			static function ( mixed $message ): mixed {
				$answer = json_decode( (string) BackupActions::fatal_json( 'step' ), true );
				$reason = is_array( $answer ) ? (string) ( $answer['data']['message'] ?? '' ) : '';

				return '' !== $reason ? $reason . ' ' . __( 'Details: wp warp log', 'wm-warp' ) : $message;
			},
			20
		);

		try {
			Memory::prepare();

			if ( Backups::COMPLETE === $type ) {
				$result = FileBackup::start( FileBackup::PRESET_COMPLETE, array(), array(), $note, $by, Environment::describe( $this->identity->site_id() ) );
			} elseif ( FileBackup::FILES === $type ) {
				$preset = Options::text( $assoc_args, 'preset', FileBackup::PRESET_SITE );

				if ( ! isset( FileBackup::PRESETS[ $preset ] ) || FileBackup::PRESET_COMPLETE === $preset ) {
					/* translators: %s: list of values. */
					WP_CLI::error( sprintf( __( 'Unknown value of --preset. Use: %s.', 'wm-warp' ), implode( ', ', array_diff( array_keys( FileBackup::PRESETS ), array( FileBackup::PRESET_COMPLETE ) ) ) ) );
				}

				$parts = Options::list( Options::text( $assoc_args, 'parts' ) );

				if ( FileBackup::PRESET_CUSTOM === $preset && array() === array_intersect( FileBackup::CUSTOM_PARTS, $parts ) ) {
					/* translators: %s: list of values. */
					WP_CLI::error( sprintf( __( 'Choose the parts to back up with --parts: %s.', 'wm-warp' ), implode( ', ', FileBackup::CUSTOM_PARTS ) ) );
				}

				$excludes = array_merge( FileBackup::default_excludes(), Options::list( Options::text( $assoc_args, 'exclude' ) ) );
				$media    = MediaPresets::from_input( Options::media_presets( $assoc_args ) );
				$result   = FileBackup::start( $preset, $parts, $excludes, $note, $by, Environment::describe( $this->identity->site_id() ), $media );
			} else {
				$tables   = Options::text( $assoc_args, 'tables', Schema::MODE_ALL );
				$mode     = in_array( $tables, array( Schema::MODE_ALL, Schema::MODE_PREFIX ), true ) ? $tables : Schema::MODE_SELECTED;
				$selected = Schema::MODE_SELECTED === $mode ? Options::list( $tables ) : array();
				$compress = (bool) Utils\get_flag_value( $assoc_args, 'compress', true );
				$result   = DatabaseBackup::start( $mode, $selected, $compress, $note, $by );
			}

			$last = '';

			while ( ! $result['done'] ) {
				$line = sprintf( '%3d %% · %s', $result['percent'], $result['text'] );

				if ( $line !== $last ) {
					WP_CLI::log( $line );
					$last = $line;
				}

				$result = null !== FileBackup::current() ? FileBackup::step() : DatabaseBackup::step();
			}
		} catch ( \InvalidArgumentException $error ) {
			WP_CLI::error( $error->getMessage() );
		} catch ( \Throwable $error ) {
			// A failed step is logged by the backup itself, with its state.
			if ( null === $error->getPrevious() ) {
				Log::exception(
					'backup',
					$error,
					array(
						'command' => 'start',
						'cli'     => true,
					)
				);
			}

			WP_CLI::error( $error->getMessage() );
		}

		$id = (string) ( $result['id'] ?? '' );

		try {
			$backup = Backups::get( $id );
		} catch ( \UnexpectedValueException $error ) {
			WP_CLI::success( $result['text'] );
			return;
		}

		/* translators: 1: ID of the backup, 2: size, 3: path of the file. */
		WP_CLI::success( sprintf( __( 'Backup %1$s created (%2$s): %3$s', 'wm-warp' ), $id, size_format( $backup['size'], 1 ), $backup['path'] ) );

		if ( null !== $keep ) {
			self::prune( $backup, $keep );
		}
	}

	/**
	 * The type of the backup from the options: --database, --files, the older --type, or the options
	 * that belong to one type; none of them = the whole site.
	 *
	 * @param array<string, string|bool> $assoc_args Options.
	 * @return string Backups::DATABASE, Backups::FILES or Backups::COMPLETE.
	 * @throws \InvalidArgumentException When the options do not fit together.
	 */
	public static function kind( array $assoc_args ): string {
		$database = array_values( array_intersect( array( 'tables', 'compress' ), array_keys( $assoc_args ) ) );
		$files    = array_values( array_intersect( array( 'preset', 'parts', 'exclude', 'media-skip', 'media-larger-than', 'media-only' ), array_keys( $assoc_args ) ) );
		$chosen   = array();

		if ( true === Utils\get_flag_value( $assoc_args, 'database', false ) ) {
			$chosen[] = Backups::DATABASE;
		}
		if ( true === Utils\get_flag_value( $assoc_args, 'files', false ) ) {
			$chosen[] = Backups::FILES;
		}

		$type = Options::text( $assoc_args, 'type' );
		if ( '' !== $type ) {
			if ( ! in_array( $type, array( Backups::DATABASE, Backups::FILES, Backups::COMPLETE ), true ) ) {
				/* translators: %s: list of values. */
				throw new \InvalidArgumentException( sprintf( __( 'Unknown value of --type. Use: %s.', 'wm-warp' ), implode( ', ', array( Backups::DATABASE, Backups::FILES, Backups::COMPLETE ) ) ) );
			}
			$chosen[] = $type;
		}

		$chosen = array_values( array_unique( $chosen ) );

		if ( count( $chosen ) > 1 ) {
			throw new \InvalidArgumentException( __( 'Choose one kind of backup: --database, --files, or none of them for the whole site.', 'wm-warp' ) );
		}

		$kind  = $chosen[0] ?? ( array() !== $files ? Backups::FILES : ( array() !== $database ? Backups::DATABASE : Backups::COMPLETE ) );
		$wrong = match ( $kind ) {
			Backups::DATABASE => $files,
			Backups::FILES    => $database,
			default           => array_merge( $database, $files ),
		};

		if ( array() !== $wrong ) {
			$message = Backups::COMPLETE === $kind
				/* translators: %s: list of options. */
				? __( 'The backup of the whole site has nothing to choose; --%s belongs to the backup of the database or of the files.', 'wm-warp' )
				/* translators: %s: list of options. */
				: __( 'The option --%s does not belong to this kind of backup.', 'wm-warp' );
			throw new \InvalidArgumentException( sprintf( $message, implode( ', --', $wrong ) ) );
		}

		return $kind;
	}

	/**
	 * The number of backups to keep (--keep), or null.
	 *
	 * @param array<string, string|bool> $assoc_args Options.
	 * @throws \InvalidArgumentException When it is not a whole number from 1.
	 */
	private static function keep( array $assoc_args ): ?int {
		if ( ! isset( $assoc_args['keep'] ) ) {
			return null;
		}

		$keep = Options::text( $assoc_args, 'keep' );

		if ( 1 !== preg_match( '/^[1-9]\d{0,3}$/', $keep ) ) {
			throw new \InvalidArgumentException( __( 'The value of --keep must be a whole number from 1.', 'wm-warp' ) );
		}

		return (int) $keep;
	}

	/**
	 * Deletes the older backups of the same kind made from WP-CLI beyond the newest $keep.
	 *
	 * The kind is the type and, for the files, the preset. Backups made in the Backups tab stay.
	 *
	 * @param array{id: string, path: string, size: int, manifest: array<string, mixed>} $backup The new backup.
	 * @param int                                                                        $keep   How many to keep.
	 */
	private static function prune( array $backup, int $keep ): void {
		$same    = self::same_kind( $backup['manifest'], Backups::all() );
		$deleted = 0;

		foreach ( array_slice( $same, $keep ) as $old ) {
			try {
				Backups::delete( $old['id'] );
				++$deleted;
			} catch ( \Throwable $error ) {
				Log::exception(
					'backup',
					$error,
					array(
						'command' => 'keep',
						'backup'  => $old['id'],
						'cli'     => true,
					)
				);
				WP_CLI::warning( $error->getMessage() );
			}
		}

		if ( $deleted > 0 ) {
			/* translators: 1: number of deleted backups, 2: number of kept backups. */
			WP_CLI::log( sprintf( _n( 'Deleted %1$d older backup of the same kind, %2$d kept.', 'Deleted %1$d older backups of the same kind, %2$d kept.', $deleted, 'wm-warp' ), $deleted, $keep ) );
		}
	}

	/**
	 * Backups of the same kind as the manifest made from WP-CLI, newest first.
	 *
	 * @param array<string, mixed>                                                             $manifest Manifest of the new backup.
	 * @param list<array{id: string, path: string, size: int, manifest: array<string, mixed>}> $backups  All backups, newest first.
	 * @return list<array{id: string, path: string, size: int, manifest: array<string, mixed>}>
	 */
	public static function same_kind( array $manifest, array $backups ): array {
		return array_values(
			array_filter(
				$backups,
				static fn( array $other ): bool => self::BY === ( $other['manifest']['by'] ?? '' )
					&& ( $manifest['type'] ?? '' ) === ( $other['manifest']['type'] ?? '' )
					&& ( $manifest['preset'] ?? '' ) === ( $other['manifest']['preset'] ?? '' )
			)
		);
	}

	/**
	 * Lists the backups of this site, from the newest.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format; json and yaml add the path of the file.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 * ---
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function list( array $args, array $assoc_args ): void {
		$format = $assoc_args['format'] ?? 'table';
		$items  = array_map(
			static fn( array $backup ): array => array(
				'id'      => $backup['id'],
				'created' => self::time( (int) ( $backup['manifest']['created'] ?? 0 ) ),
				'type'    => self::text( $backup['manifest'], 'type' ),
				'preset'  => self::text( $backup['manifest'], 'preset' ),
				'size'    => size_format( $backup['size'], 1 ),
				'note'    => self::text( $backup['manifest'], 'note' ),
				'by'      => self::text( $backup['manifest'], 'by' ),
				'path'    => $backup['path'],
			),
			Backups::all()
		);

		if ( array() === $items && 'table' === $format ) {
			WP_CLI::log( __( 'There are no backups yet.', 'wm-warp' ) );
			return;
		}

		$fields = array( 'id', 'created', 'type', 'preset', 'size', 'note', 'by' );
		Utils\format_items( $format, $items, in_array( $format, array( 'json', 'yaml' ), true ) ? array_merge( $fields, array( 'path' ) ) : $fields );
	}

	/**
	 * Restores a backup into this site, as Restore in the Backups tab.
	 *
	 * Brings back what the backup holds: all its tables, and its media, plugins and themes (new and changed files; files added since stay). Core and configuration are only in the ZIP, restore them by hand.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : ID of the backup (wp warp backup list).
	 *
	 * [--only=<parts>]
	 * : Only these parts: database, uploads, plugins, themes; separated by commas.
	 *
	 * [--confirm]
	 * : Confirm the finished restore at once; it cannot be undone then.
	 *
	 * [--yes]
	 * : Do not ask before the data of this site are replaced.
	 *
	 * @param string[]                   $args       Positional arguments.
	 * @param array<string, string|bool> $assoc_args Options.
	 */
	public function restore( array $args, array $assoc_args ): void {
		$backup = self::backup( $args[0] ?? '' );
		$only   = Options::list( Options::text( $assoc_args, 'only' ) );
		$parts  = array_merge( array( 'database' ), Groups::ALL );

		if ( array() !== array_diff( $only, $parts ) ) {
			/* translators: %s: list of values. */
			WP_CLI::error( sprintf( __( 'Unknown value of --only. Use: %s.', 'wm-warp' ), implode( ', ', $parts ) ) );
		}

		/* translators: %s: date and time of the backup. */
		Question::ask( sprintf( __( 'Restore the backup from %s into this site? Its current data are replaced.', 'wm-warp' ), self::time( (int) ( $backup['manifest']['created'] ?? 0 ) ) ), $assoc_args, 'backup' );

		try {
			$prepared = BackupActions::restore_package( $backup['id'] );
			$package  = $prepared['convert'] ? Runs::convert( $prepared['package'], $prepared['name'] ) : $prepared['package'];
			$manifest = Packages::manifest( $package );
		} catch ( \Throwable $error ) {
			Log::exception(
				'backup',
				$error,
				array(
					'command' => 'restore',
					'backup'  => $backup['id'],
					'cli'     => true,
				)
			);
			WP_CLI::error( $error->getMessage() );
		}

		$wanted = array() === $only ? $parts : $only;
		$input  = array(
			'guid' => '1',
			'mode' => Schema::MODE_ALL,
		);

		if ( in_array( 'database', $wanted, true ) && array() !== PackageReader::tables( $manifest ) ) {
			$input['database'] = '1';
		}

		$items = PackageReader::items( $manifest );

		foreach ( array_keys( PackageReader::files( $manifest ) ) as $group ) {
			// A group of plugins or themes without an item (only Warp itself was there) has nothing to restore.
			if ( in_array( $group, $wanted, true ) && ( Groups::UPLOADS === $group || array() !== ( $items[ $group ] ?? array() ) ) ) {
				$input = array_merge( $input, Options::group( $group ), Groups::UPLOADS === $group ? array() : array( $group . '_mode' => 'all' ) );
			}
		}

		// Media presets of the backup: media left out of it on purpose are not touched.
		$media = is_array( $manifest['backup']['media'] ?? null ) ? $manifest['backup']['media'] : array();
		if ( isset( $input['files_uploads'] ) && array() !== $media ) {
			$input['uploads_skip']        = array_values( array_map( 'strval', (array) ( $media['skip'] ?? array() ) ) );
			$input['uploads_only']        = (string) ( $media['only'] ?? '' );
			$input['uploads_only_custom'] = (string) ( $media['custom'] ?? '' );
			$input['uploads_big_mb']      = (string) ( $media['mb'] ?? '' );
		}

		try {
			$form = MigrationForm::from_input( $input );
		} catch ( \RuntimeException $error ) {
			WP_CLI::error( $error->getMessage() );
		}

		$state = $this->runs->run( Runner::IMPORT, static fn( Runner $runner ): array => $runner->start_import( $package, $form->database, $form->mode, $form->selected, false, array(), $form->files, $form->options ), '', $package );
		$this->runs->finish( $state, $assoc_args );
	}

	/**
	 * Deletes a backup.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : ID of the backup (wp warp backup list).
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 *
	 * @param string[]                   $args       Positional arguments.
	 * @param array<string, string|bool> $assoc_args Options.
	 */
	public function delete( array $args, array $assoc_args ): void {
		$backup = self::backup( $args[0] ?? '' );

		/* translators: %s: date and time of the backup. */
		Question::ask( sprintf( __( 'Delete the backup from %s? It cannot be undone.', 'wm-warp' ), self::time( (int) ( $backup['manifest']['created'] ?? 0 ) ) ), $assoc_args, 'backup' );

		try {
			Backups::delete( $backup['id'] );
		} catch ( \Throwable $error ) {
			Log::exception(
				'backup',
				$error,
				array(
					'command' => 'delete',
					'backup'  => $backup['id'],
					'cli'     => true,
				)
			);
			WP_CLI::error( $error->getMessage() );
		}

		WP_CLI::success( __( 'The backup is deleted.', 'wm-warp' ) );
	}

	/**
	 * Cancels the running backup (e.g. after Ctrl+C).
	 */
	public function cancel(): void {
		if ( null === FileBackup::current() && null === DatabaseBackup::current() ) {
			WP_CLI::error( __( 'No backup is running.', 'wm-warp' ) );
		}

		FileBackup::cancel();
		DatabaseBackup::cancel();
		WP_CLI::success( __( 'The backup is cancelled.', 'wm-warp' ) );
	}

	/**
	 * Backup by its ID.
	 *
	 * @param string $id ID.
	 * @return array{id: string, path: string, size: int, manifest: array<string, mixed>}
	 */
	private static function backup( string $id ): array {
		try {
			return Backups::get( trim( $id ) );
		} catch ( \UnexpectedValueException $error ) {
			/* translators: %s: ID given by the user. */
			WP_CLI::error( sprintf( __( 'There is no backup %s. List them with wp warp backup list.', 'wm-warp' ), $id ) );
		}
	}

	/**
	 * Text value of a manifest.
	 *
	 * @param array<string, mixed> $manifest Manifest.
	 * @param string               $key      Key.
	 */
	private static function text( array $manifest, string $key ): string {
		return is_scalar( $manifest[ $key ] ?? null ) ? (string) $manifest[ $key ] : '';
	}

	/**
	 * Date and time in the time zone of the site.
	 *
	 * @param int $time Unix time.
	 */
	private static function time( int $time ): string {
		return $time > 0 ? (string) wp_date( 'Y-m-d H:i', $time ) : '';
	}
}
