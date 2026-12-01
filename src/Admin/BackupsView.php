<?php
/**
 * Backups tab.
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Admin;

use WM\Warp\Backup\Backups;
use WM\Warp\Backup\DatabaseBackup;
use WM\Warp\Database\Schema;

/**
 * Backups of this site (9): the three kinds of backups, the backups on the server and the history.
 * This version makes database backups; files and complete backups follow (9.9).
 */
final class BackupsView {

	/**
	 * Renders the tab.
	 */
	public function render(): void {
		global $wpdb;

		$tables   = Schema::tables();
		$prefix   = (string) $wpdb->base_prefix;
		$prefixed = array_filter( $tables, static fn( array $table ): bool => str_starts_with( $table['name'], $prefix ) );
		$running  = DatabaseBackup::running();
		?>
		<p class="wm-warp__lead"><?php esc_html_e( 'Backups of this site stored on the server. Download them to keep a copy elsewhere; a backup can be restored here at any time.', 'wm-warp' ); ?></p>

		<div
			class="wm-warp__transfer wm-warp__backups"
			data-wm-warp-backups
			data-ajax="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>"
			data-nonce="<?php echo esc_attr( wp_create_nonce( BackupActions::AJAX ) ); ?>"
			data-leave="<?php esc_attr_e( 'The backup is still running. Leaving the page stops it.', 'wm-warp' ); ?>"
			<?php echo $running ? 'data-running' : ''; ?>
		>
			<section class="wm-warp__card wm-warp__transfer-action">
				<h2><span class="dashicons dashicons-database" aria-hidden="true"></span> <?php esc_html_e( 'Database', 'wm-warp' ); ?></h2>
				<p><?php esc_html_e( 'An SQL file with the tables of this site. It can be restored here, or by phpMyAdmin, WP-CLI or another tool.', 'wm-warp' ); ?></p>

				<form data-wm-warp-backup-form>
					<fieldset class="wm-warp__backup-tables">
						<legend class="screen-reader-text"><?php esc_html_e( 'Tables', 'wm-warp' ); ?></legend>
						<label class="wm-warp__choice">
							<input type="radio" name="mode" value="<?php echo esc_attr( Schema::MODE_ALL ); ?>" checked>
							<?php
							/* translators: %d: number of tables. */
							echo esc_html( sprintf( __( 'All tables in the database (%d)', 'wm-warp' ), count( $tables ) ) );
							?>
						</label>
						<label class="wm-warp__choice">
							<input type="radio" name="mode" value="<?php echo esc_attr( Schema::MODE_PREFIX ); ?>">
							<?php
							/* translators: 1: table prefix, 2: number of tables. */
							echo esc_html( sprintf( __( 'All tables with the prefix %1$s (%2$d)', 'wm-warp' ), $prefix, count( $prefixed ) ) );
							?>
						</label>
						<label class="wm-warp__choice">
							<input type="radio" name="mode" value="<?php echo esc_attr( Schema::MODE_SELECTED ); ?>">
							<?php esc_html_e( 'Only selected tables', 'wm-warp' ); ?>
						</label>
						<div class="wm-warp__tables" data-wm-warp-backup-tables hidden>
							<select name="tables[]" multiple size="10" aria-label="<?php esc_attr_e( 'Tables', 'wm-warp' ); ?>">
								<?php foreach ( $tables as $table ) : ?>
									<option value="<?php echo esc_attr( $table['name'] ); ?>"><?php echo esc_html( $table['name'] . ' · ' . size_format( $table['bytes'], 1 ) ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="description"><?php esc_html_e( 'Hold Ctrl (Cmd on a Mac) to select more tables.', 'wm-warp' ); ?></p>
						</div>
					</fieldset>
					<p>
						<label><input type="checkbox" name="compress" value="1" checked> <?php esc_html_e( 'Compress (.sql.gz)', 'wm-warp' ); ?></label>
					</p>
					<p>
						<label for="wm-warp-backup-note"><?php esc_html_e( 'Note (optional)', 'wm-warp' ); ?></label><br>
						<input type="text" id="wm-warp-backup-note" name="note" class="regular-text" maxlength="200" placeholder="<?php esc_attr_e( 'e.g. before updating plugins', 'wm-warp' ); ?>">
					</p>
					<p class="description"><?php esc_html_e( 'The backup is an exact copy of the tables. The tables are read one after another, so back up when nobody edits the site.', 'wm-warp' ); ?></p>
					<p><button type="submit" class="button button-primary button-hero" disabled data-wm-warp-ready><?php esc_html_e( 'Back up the database', 'wm-warp' ); ?></button></p>
				</form>

				<div data-wm-warp-backup-progress hidden>
					<progress max="100" value="0"></progress>
					<p class="wm-warp__muted" data-wm-warp-backup-text><?php esc_html_e( 'Starting…', 'wm-warp' ); ?></p>
					<p><button type="button" class="button" data-wm-warp-backup-cancel><?php esc_html_e( 'Cancel', 'wm-warp' ); ?></button></p>
				</div>

				<div data-wm-warp-backup-result hidden>
					<p><strong><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span> <?php esc_html_e( 'The backup is ready', 'wm-warp' ); ?></strong><br><span class="wm-warp__muted" data-wm-warp-backup-summary></span></p>
					<p class="wm-warp__buttons">
						<a class="button button-primary" href="#" data-wm-warp-backup-download><span class="dashicons dashicons-download" aria-hidden="true"></span> <?php esc_html_e( 'Download and keep', 'wm-warp' ); ?></a>
						<a class="button" href="#" data-wm-warp-backup-download-delete><?php esc_html_e( 'Download and delete', 'wm-warp' ); ?></a>
					</p>
					<p class="description"><?php esc_html_e( '“Download and delete” removes the backup from the server once the whole file has been downloaded. Without downloading, the backup stays on the server.', 'wm-warp' ); ?></p>
					<p><a class="button-link" href="<?php echo esc_url( AdminPage::url( array( 'tab' => 'backups' ) ) ); ?>"><?php esc_html_e( 'Back to the backups', 'wm-warp' ); ?></a></p>
				</div>

				<div class="notice notice-error inline" data-wm-warp-backup-error hidden role="alert"><p></p></div>
			</section>

			<?php $this->render_later( 'media-archive', __( 'Files', 'wm-warp' ), __( 'All files of the site, or a part of them: media, plugins, themes, configuration.', 'wm-warp' ) ); ?>
			<?php $this->render_later( 'backup', __( 'Complete backup', 'wm-warp' ), __( 'The whole site: all files including WordPress and the whole database, without choosing anything.', 'wm-warp' ) ); ?>
		</div>

		<?php
		$this->render_backups();
		$this->render_history();
	}

	/**
	 * Card of a kind of backup that comes in a later version.
	 *
	 * @param string $icon  Dashicon name without the prefix.
	 * @param string $title Title.
	 * @param string $text  Description.
	 */
	private function render_later( string $icon, string $title, string $text ): void {
		?>
		<section class="wm-warp__card wm-warp__transfer-action wm-warp__later" aria-disabled="true">
			<h2><span class="dashicons dashicons-<?php echo esc_attr( $icon ); ?>" aria-hidden="true"></span> <?php echo esc_html( $title ); ?> <span class="wm-warp__badge"><?php esc_html_e( 'Coming soon', 'wm-warp' ); ?></span></h2>
			<p><?php echo esc_html( $text ); ?></p>
		</section>
		<?php
	}

	/**
	 * Backups on the server.
	 */
	private function render_backups(): void {
		$backups = Backups::all();
		$free    = Backups::free();
		?>
		<h2 class="wm-warp__section-title"><?php esc_html_e( 'Backups on the server', 'wm-warp' ); ?></h2>
		<p class="wm-warp__muted">
			<?php
			$used = size_format( Backups::used(), 1 );
			echo esc_html(
				null === $free
					/* translators: %s: disk space taken by the backups. */
					? sprintf( __( 'Backups take %s.', 'wm-warp' ), $used )
					/* translators: 1: disk space taken by the backups, 2: free disk space. */
					: sprintf( __( 'Backups take %1$s, %2$s of disk space is free.', 'wm-warp' ), $used, size_format( $free, 1 ) )
			);
			echo ' ';
			echo esc_html(
				Backups::is_outside()
					? __( 'They are stored outside the public folder of the site, so they cannot be reached from the web.', 'wm-warp' )
					: __( 'They are stored in wp-content/wm-warp/backups under names that cannot be guessed; they can be downloaded only here.', 'wm-warp' )
			);
			?>
		</p>
		<?php if ( array() === $backups ) : ?>
			<p class="wm-warp__muted"><?php esc_html_e( 'There are no backups on this server.', 'wm-warp' ); ?></p>
			<?php
			return;
		endif;
		?>
		<div class="notice notice-error inline" data-wm-warp-restore-error hidden role="alert"><p></p></div>
		<table class="widefat striped wm-warp__packages wm-warp__backup-list">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Backup', 'wm-warp' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Contents', 'wm-warp' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Size', 'wm-warp' ); ?></th>
					<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'wm-warp' ); ?></span></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $backups as $backup ) : ?>
					<?php $manifest = $backup['manifest']; ?>
					<tr>
						<td>
							<span class="wm-warp__type"><?php echo esc_html( self::type( (string) ( $manifest['type'] ?? '' ) ) ); ?></span>
							<strong><?php echo esc_html( AdminPage::date( (int) ( $manifest['created'] ?? 0 ) ) ); ?></strong>
							<?php if ( '' !== (string) ( $manifest['note'] ?? '' ) ) : ?>
								<br><span><?php echo esc_html( (string) $manifest['note'] ); ?></span>
							<?php endif; ?>
							<br><span class="wm-warp__muted"><?php echo esc_html( self::by( (string) ( $manifest['by'] ?? '' ) ) ); ?></span>
						</td>
						<td><?php echo esc_html( self::contents( $manifest ) ); ?></td>
						<td><?php echo esc_html( (string) size_format( $backup['size'], 1 ) ); ?></td>
						<td class="wm-warp__packages-actions">
							<a class="button" href="<?php echo esc_url( BackupActions::download_url( $backup['id'] ) ); ?>"><?php esc_html_e( 'Download', 'wm-warp' ); ?></a>
							<button type="button" class="button" data-wm-warp-restore="<?php echo esc_attr( $backup['id'] ); ?>" data-confirm="<?php esc_attr_e( 'Restore this backup? First you choose the tables and check the find & replace; the current tables are kept aside until you confirm the restore.', 'wm-warp' ); ?>"><?php esc_html_e( 'Restore', 'wm-warp' ); ?></button>
							<button type="button" class="button-link wm-warp__danger" data-wm-warp-backup-delete="<?php echo esc_attr( $backup['id'] ); ?>" data-confirm="<?php esc_attr_e( 'Delete the backup from the server? This cannot be undone.', 'wm-warp' ); ?>"><?php esc_html_e( 'Delete', 'wm-warp' ); ?></button>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<div data-wm-warp-restore-progress hidden>
			<progress max="100" value="0"></progress>
			<p class="wm-warp__muted" data-wm-warp-restore-text><?php esc_html_e( 'Preparing the restore…', 'wm-warp' ); ?></p>
		</div>
		<p class="description"><?php esc_html_e( 'Backups are never deleted automatically; they stay until you delete them.', 'wm-warp' ); ?></p>
		<?php
	}

	/**
	 * History of backups, including those no longer on the server.
	 */
	private function render_history(): void {
		$history = array_slice( Backups::history(), 0, 50 );

		if ( array() === $history ) {
			return;
		}

		$fates = array(
			Backups::KEPT       => __( 'On the server', 'wm-warp' ),
			Backups::DOWNLOADED => __( 'Downloaded and deleted', 'wm-warp' ),
			Backups::DELETED    => __( 'Deleted', 'wm-warp' ),
			Backups::FAILED     => __( 'Failed', 'wm-warp' ),
			Backups::CANCELLED  => __( 'Cancelled', 'wm-warp' ),
		);
		?>
		<h2 class="wm-warp__section-title wm-warp__history-title"><?php esc_html_e( 'History', 'wm-warp' ); ?></h2>
		<table class="widefat striped wm-warp__packages wm-warp__history">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Date', 'wm-warp' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Type', 'wm-warp' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Size', 'wm-warp' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Result', 'wm-warp' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Started by', 'wm-warp' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $history as $entry ) : ?>
					<?php $fate = (string) ( $entry['fate'] ?? '' ); ?>
					<tr>
						<td>
							<?php echo esc_html( AdminPage::date( (int) ( $entry['created'] ?? 0 ) ) ); ?>
							<?php if ( '' !== (string) ( $entry['note'] ?? '' ) ) : ?>
								<br><span class="wm-warp__muted"><?php echo esc_html( (string) $entry['note'] ); ?></span>
							<?php endif; ?>
						</td>
						<td><?php echo esc_html( self::type( (string) ( $entry['type'] ?? '' ) ) ); ?></td>
						<td><?php echo esc_html( (int) ( $entry['size'] ?? 0 ) > 0 ? (string) size_format( (int) $entry['size'], 1 ) : '—' ); ?></td>
						<td>
							<span class="<?php echo in_array( $fate, array( Backups::FAILED, Backups::CANCELLED ), true ) ? 'wm-warp__danger' : ''; ?>"><?php echo esc_html( $fates[ $fate ] ?? $fate ); ?></span>
							<?php if ( '' !== (string) ( $entry['error'] ?? '' ) && Backups::CANCELLED !== $fate ) : ?>
								<br><span class="wm-warp__muted"><?php echo esc_html( (string) $entry['error'] ); ?></span>
							<?php endif; ?>
						</td>
						<td><?php echo esc_html( self::by( (string) ( $entry['by'] ?? '' ) ) ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Name of a kind of backup.
	 *
	 * @param string $type Type from the manifest.
	 */
	private static function type( string $type ): string {
		return Backups::DATABASE === $type ? __( 'Database', 'wm-warp' ) : $type;
	}

	/**
	 * Who started a backup.
	 *
	 * @param string $by Login or "WP-CLI".
	 */
	private static function by( string $by ): string {
		/* translators: %s: user login. */
		return '' === $by ? '' : sprintf( __( 'by %s', 'wm-warp' ), $by );
	}

	/**
	 * Short description of what a backup contains.
	 *
	 * @param array<string, mixed> $manifest Manifest.
	 */
	private static function contents( array $manifest ): string {
		$tables = is_array( $manifest['tables'] ?? null ) ? count( $manifest['tables'] ) : 0;
		$labels = array(
			Schema::MODE_ALL      => __( 'all tables', 'wm-warp' ),
			Schema::MODE_PREFIX   => __( 'tables with the prefix of the site', 'wm-warp' ),
			Schema::MODE_SELECTED => __( 'selected tables', 'wm-warp' ),
		);

		return sprintf(
			/* translators: 1: number of tables, 2: which tables, e.g. "all tables", 3: number of rows. */
			_n( '%1$d table (%2$s), %3$s rows', '%1$d tables (%2$s), %3$s rows', $tables, 'wm-warp' ),
			$tables,
			$labels[ (string) ( $manifest['mode'] ?? '' ) ] ?? '',
			number_format_i18n( (int) ( $manifest['rows'] ?? 0 ) )
		);
	}
}
