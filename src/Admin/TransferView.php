<?php
/**
 * Export / Import tab.
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Admin;

use WM\Warp\Package\PackageReader;
use WM\Warp\Package\Packages;
use WM\Warp\Support\Log;

/**
 * Manual transfer with a package (4.10, 6): start an export, upload a package for import and the
 * list of packages on the server with Download, Import and Delete.
 */
final class TransferView {

	/**
	 * Renders the tab.
	 */
	public function render(): void {
		$export = AdminPage::url(
			array(
				'tab'  => 'transfer',
				'view' => 'export',
			)
		);
		?>
		<p class="wm-warp__lead"><?php esc_html_e( 'Manual transfer with a package, when the connection between the sites does not work: export this site into a ZIP package and import it on the other site.', 'wm-warp' ); ?></p>

		<div class="wm-warp__transfer">
			<section class="wm-warp__card wm-warp__transfer-action">
				<h2><span class="dashicons dashicons-archive" aria-hidden="true"></span> <?php esc_html_e( 'Export', 'wm-warp' ); ?></h2>
				<p><?php esc_html_e( 'The database and chosen files of this site in one ZIP package to download. WordPress core files are not included.', 'wm-warp' ); ?></p>
				<p><a class="button button-primary button-hero" href="<?php echo esc_url( $export ); ?>"><?php esc_html_e( 'Export this site', 'wm-warp' ); ?></a></p>
			</section>

			<section class="wm-warp__card wm-warp__transfer-action" data-wm-warp-upload data-ajax="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>" data-nonce="<?php echo esc_attr( wp_create_nonce( PackageActions::AJAX ) ); ?>" data-chunk="<?php echo esc_attr( (string) PackageActions::chunk_size() ); ?>" data-leave="<?php esc_attr_e( 'The package is still uploading. Leaving the page stops it.', 'wm-warp' ); ?>">
				<h2><span class="dashicons dashicons-upload" aria-hidden="true"></span> <?php esc_html_e( 'Import', 'wm-warp' ); ?></h2>
				<p><?php esc_html_e( 'Before anything changes, you choose what to import and check the find & replace.', 'wm-warp' ); ?></p>
				<div class="wm-warp__import-choices">
					<div>
						<p><strong><?php esc_html_e( 'Upload a ZIP package exported by Warp', 'wm-warp' ); ?></strong><br><span class="wm-warp__muted"><?php esc_html_e( 'The database and files of the site, as chosen at the export.', 'wm-warp' ); ?></span></p>
						<p>
							<label class="button button-primary button-hero wm-warp__file">
								<input type="file" accept=".zip,application/zip" data-wm-warp-upload-file>
								<?php esc_html_e( 'Choose a ZIP package', 'wm-warp' ); ?>
							</label>
						</p>
					</div>
					<div>
						<p><strong><?php esc_html_e( 'Or upload an SQL file alone', 'wm-warp' ); ?></strong><br><span class="wm-warp__muted"><?php esc_html_e( 'Only the database (.sql or .sql.gz) from phpMyAdmin, mysqldump, WP-CLI or another tool. The file is checked first; only tables and their rows are imported.', 'wm-warp' ); ?></span></p>
						<p>
							<label class="button button-hero wm-warp__file">
								<input type="file" accept=".sql,.gz,application/sql,application/gzip" data-wm-warp-upload-file>
								<?php esc_html_e( 'Choose an SQL file', 'wm-warp' ); ?>
							</label>
						</p>
					</div>
				</div>
				<div data-wm-warp-upload-progress hidden>
					<progress max="100" value="0"></progress>
					<p class="wm-warp__muted" data-wm-warp-upload-text data-uploading="<?php /* translators: 1: file name, 2: percentage uploaded. */ esc_attr_e( 'Uploading %1$s: %2$s', 'wm-warp' ); ?>" data-checking="<?php esc_attr_e( 'Checking the package…', 'wm-warp' ); ?>"></p>
				</div>
				<div class="notice notice-error inline" data-wm-warp-upload-error hidden role="alert"><p></p></div>
				<p class="description"><?php esc_html_e( 'A very large package can be uploaded by FTP instead: put it into wp-content/wm-warp/packages and reload this page.', 'wm-warp' ); ?></p>
			</section>
		</div>

		<?php $this->render_packages(); ?>
		<?php
	}

	/**
	 * Packages on the server.
	 */
	private function render_packages(): void {
		self::adopt_uploaded();
		$packages = Packages::all();
		?>
		<h2 class="wm-warp__section-title"><?php esc_html_e( 'Packages on the server', 'wm-warp' ); ?></h2>
		<?php if ( array() === $packages ) : ?>
			<p class="wm-warp__muted"><?php esc_html_e( 'There are no packages on this server.', 'wm-warp' ); ?></p>
			<?php
			return;
		endif;
		?>
		<table class="widefat striped wm-warp__packages">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Package', 'wm-warp' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Contents', 'wm-warp' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Size', 'wm-warp' ); ?></th>
					<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'wm-warp' ); ?></span></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $packages as $package ) : ?>
					<?php
					$manifest = $package['manifest'];
					$source   = is_array( $manifest['source'] ?? null ) ? $manifest['source'] : array();
					$import   = AdminPage::url(
						array(
							'tab'     => 'transfer',
							'view'    => 'import',
							'package' => $package['id'],
						)
					);
					?>
					<tr>
						<td>
							<?php if ( null === $manifest ) : ?>
								<strong><?php esc_html_e( 'Unknown file', 'wm-warp' ); ?></strong>
								<br><span class="wm-warp__muted"><?php echo esc_html( $package['error'] ); ?></span>
							<?php else : ?>
								<?php $from_sql = 'sql' === ( $source['origin'] ?? '' ) && is_string( $source['file'] ?? null ); ?>
								<strong><?php echo esc_html( '' !== (string) ( $source['home'] ?? '' ) ? AdminPage::host( (string) $source['home'] ) : ( $from_sql ? (string) $source['file'] : '' ) ); ?></strong>
								<br><span class="wm-warp__muted"><?php echo esc_html( AdminPage::date( (int) ( $manifest['created'] ?? 0 ) ) ); ?></span>
								<?php if ( $from_sql ) : ?>
									<br><span class="wm-warp__muted">
									<?php
									/* translators: %s: name of the SQL file. */
									echo esc_html( sprintf( __( 'from the SQL file %s', 'wm-warp' ), (string) $source['file'] ) );
									?>
									</span>
								<?php endif; ?>
							<?php endif; ?>
						</td>
						<td><?php echo esc_html( null === $manifest ? '—' : self::contents( $manifest ) ); ?></td>
						<td><?php echo esc_html( (string) size_format( $package['size'], 1 ) ); ?></td>
						<td class="wm-warp__packages-actions">
							<?php if ( null !== $manifest ) : ?>
								<a class="button" href="<?php echo esc_url( PackageActions::download_url( $package['id'] ) ); ?>"><?php esc_html_e( 'Download', 'wm-warp' ); ?></a>
								<?php if ( self::complete_backup( $manifest ) ) : ?>
									<button type="button" class="button" data-wm-warp-convert="<?php echo esc_attr( $package['id'] ); ?>" data-name="<?php echo esc_attr( AdminPage::host( (string) ( $source['home'] ?? '' ) ) . '.zip' ); ?>"><?php esc_html_e( 'Import', 'wm-warp' ); ?></button>
								<?php else : ?>
									<a class="button" href="<?php echo esc_url( $import ); ?>"><?php esc_html_e( 'Import', 'wm-warp' ); ?></a>
								<?php endif; ?>
							<?php endif; ?>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-wm-warp-confirm="<?php esc_attr_e( 'Delete the package from the server?', 'wm-warp' ); ?>">
								<input type="hidden" name="action" value="<?php echo esc_attr( PackageActions::DELETE ); ?>">
								<input type="hidden" name="package" value="<?php echo esc_attr( $package['id'] ); ?>">
								<?php wp_nonce_field( PackageActions::DELETE ); ?>
								<button type="submit" class="button-link wm-warp__danger"><?php esc_html_e( 'Delete', 'wm-warp' ); ?></button>
							</form>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<p class="description"><?php esc_html_e( 'Packages are deleted automatically 7 days after they were created or uploaded.', 'wm-warp' ); ?></p>
		<?php
	}

	/**
	 * Gives a ZIP file uploaded by FTP into the packages folder a package ID.
	 */
	private static function adopt_uploaded(): void {
		foreach ( Packages::glob( '*.zip' ) as $path ) {
			$name = basename( $path, '.zip' );

			if ( Packages::is_id( $name ) || file_exists( $path . '.cd' ) ) {
				continue;
			}

			try {
				Packages::read_manifest( $path );
			} catch ( \UnexpectedValueException $error ) {
				Log::warning(
					'package',
					$error->getMessage(),
					array(
						'command' => 'ftp',
						'file'    => basename( $path ),
					)
				);
				continue;
			}

			$target = Packages::path( Packages::new_id() );

			// FTP clients and unpacking keep the original time; the 7 days count from the upload.
			if ( rename( $path, $target ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Local package file.
				touch( $target ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- Local package file.
			}
		}
	}

	/**
	 * Whether a package is the ZIP of a complete backup: its database is SQL, turned into a package at
	 * the import (SqlConverter).
	 *
	 * @param array<string, mixed> $manifest Manifest.
	 */
	private static function complete_backup( array $manifest ): bool {
		return is_array( $manifest['backup'] ?? null ) && is_array( $manifest['backup']['database'] ?? null ) && array() === PackageReader::tables( $manifest );
	}

	/**
	 * Short description of what a package contains.
	 *
	 * @param array<string, mixed> $manifest Manifest.
	 */
	private static function contents( array $manifest ): string {
		$parts  = array();
		$tables = PackageReader::tables( $manifest );

		if ( self::complete_backup( $manifest ) ) {
			$count = (int) ( $manifest['backup']['database']['tables'] ?? 0 );
			/* translators: %d: number of tables. */
			$parts[] = sprintf( _n( 'complete backup: database (%d table, prepared at the import)', 'complete backup: database (%d tables, prepared at the import)', $count, 'wm-warp' ), $count );
		} elseif ( array() !== $tables ) {
			/* translators: %d: number of tables. */
			$parts[] = sprintf( _n( 'database (%d table)', 'database (%d tables)', count( $tables ), 'wm-warp' ), count( $tables ) );
		}

		$labels = array(
			'uploads' => __( 'media', 'wm-warp' ),
			'themes'  => __( 'themes', 'wm-warp' ),
			'plugins' => __( 'plugins', 'wm-warp' ),
		);

		foreach ( PackageReader::files( $manifest ) as $group => $info ) {
			/* translators: 1: name of a file group, 2: number of files. */
			$parts[] = sprintf( __( '%1$s (%2$s files)', 'wm-warp' ), $labels[ $group ] ?? $group, number_format_i18n( (int) ( $info['count'] ?? 0 ) ) );
		}

		return implode( ', ', $parts );
	}
}
