<?php
/**
 * Presets of media files in the forms of migrations and backups (build plan 4.13 A, 9.2).
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Admin;

use WM\Warp\Files\Presets;

/**
 * The box "Leave out / Transfer" and reading its fields from the request.
 */
final class MediaPresets {

	/**
	 * Renders the box.
	 *
	 * @param bool                                                                  $target Whether files go to a site (not to a package or backup), so its files left out stay there.
	 * @param array{skip: list<string>, only: string, custom: string, mb: int}|null $chosen Choice to fill in, null for the defaults.
	 * @param string                                                                $verb   Label of the kinds to keep, empty for "Transfer".
	 */
	public static function render( bool $target, ?array $chosen = null, string $verb = '' ): void {
		$chosen = $chosen ?? Presets::normalize( array() );
		$skip   = array(
			'video'    => __( 'Videos', 'wm-warp' ),
			'audio'    => __( 'Audio', 'wm-warp' ),
			'archives' => __( 'Archives and backups', 'wm-warp' ),
		);
		$only   = array(
			''              => __( 'All kinds of files', 'wm-warp' ),
			'images'        => __( 'Only images', 'wm-warp' ),
			'svg'           => __( 'Only SVG', 'wm-warp' ),
			'fonts'         => __( 'Only fonts', 'wm-warp' ),
			'documents'     => __( 'Only documents', 'wm-warp' ),
			Presets::CUSTOM => __( 'Only these extensions…', 'wm-warp' ),
		);
		$mb     = $chosen['mb'] > 0 ? $chosen['mb'] : Presets::DEFAULT_MB;
		?>
		<div class="wm-warp__presets" data-wm-warp-presets>
			<fieldset class="wm-warp__presets-row">
				<legend><?php esc_html_e( 'Leave out', 'wm-warp' ); ?></legend>
				<?php foreach ( $skip as $key => $label ) : ?>
					<label title="<?php echo esc_attr( implode( ', ', Presets::SKIP[ $key ] ) ); ?>"><input type="checkbox" name="uploads_skip[]" value="<?php echo esc_attr( $key ); ?>"<?php checked( in_array( $key, $chosen['skip'], true ) ); ?>> <?php echo esc_html( $label ); ?></label>
				<?php endforeach; ?>
				<label class="wm-warp__presets-big">
					<input type="checkbox" name="uploads_skip[]" value="<?php echo esc_attr( Presets::BIG ); ?>"<?php checked( in_array( Presets::BIG, $chosen['skip'], true ) ); ?>>
					<?php
					printf(
						/* translators: %s: field with the size in MB. */
						esc_html__( 'Files larger than %s MB', 'wm-warp' ),
						'<input type="number" name="uploads_big_mb" value="' . esc_attr( (string) $mb ) . '" min="1" step="1" class="small-text" aria-label="' . esc_attr__( 'Size in MB', 'wm-warp' ) . '">'
					);
					?>
				</label>
			</fieldset>
			<div class="wm-warp__presets-row">
				<label for="wm-warp-uploads-only"><?php echo esc_html( '' === $verb ? __( 'Transfer', 'wm-warp' ) : $verb ); ?></label>
				<select id="wm-warp-uploads-only" name="uploads_only" data-wm-warp-only>
					<?php foreach ( $only as $key => $label ) : ?>
						<option value="<?php echo esc_attr( $key ); ?>"<?php selected( $chosen['only'], $key ); ?><?php echo isset( Presets::ONLY[ $key ] ) ? ' title="' . esc_attr( implode( ', ', Presets::ONLY[ $key ] ) ) . '"' : ''; ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
				<input type="text" name="uploads_only_custom" value="<?php echo esc_attr( $chosen['custom'] ); ?>" class="regular-text" placeholder="<?php esc_attr_e( 'e.g. jpg, png, webp', 'wm-warp' ); ?>" aria-label="<?php esc_attr_e( 'Extensions to transfer', 'wm-warp' ); ?>" data-wm-warp-only-custom hidden>
			</div>
			<?php if ( $target ) : ?>
				<p class="description"><?php esc_html_e( 'Files left out stay on the target as they are, even with Replace all.', 'wm-warp' ); ?></p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Choice from the request. The caller has checked the nonce.
	 *
	 * @return array{skip: list<string>, only: string, custom: string, mb: int}
	 * @throws \RuntimeException When the extensions or the size are missing.
	 */
	public static function from_post(): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Checked by the caller; every field is sanitized in from_input().
		return self::from_input( wp_unslash( $_POST ) );
	}

	/**
	 * Choice from form fields: the request or saved settings (WP-CLI).
	 *
	 * @param array<mixed> $input Fields without slashes.
	 * @return array{skip: list<string>, only: string, custom: string, mb: int}
	 * @throws \RuntimeException When the extensions or the size are missing.
	 */
	public static function from_input( array $input ): array {
		$skip   = is_array( $input['uploads_skip'] ?? null ) ? array_values( array_map( static fn( mixed $value ): string => sanitize_key( (string) $value ), array_filter( $input['uploads_skip'], 'is_scalar' ) ) ) : array();
		$only   = is_scalar( $input['uploads_only'] ?? null ) ? sanitize_key( (string) $input['uploads_only'] ) : '';
		$custom = is_scalar( $input['uploads_only_custom'] ?? null ) ? sanitize_text_field( (string) $input['uploads_only_custom'] ) : '';
		$mb     = is_scalar( $input['uploads_big_mb'] ?? null ) ? absint( $input['uploads_big_mb'] ) : 0;

		if ( Presets::CUSTOM === $only && array() === Presets::extensions( $custom ) ) {
			throw new \RuntimeException( __( 'Enter the extensions of the media files to transfer, e.g. jpg, png.', 'wm-warp' ) );
		}

		if ( in_array( Presets::BIG, $skip, true ) && $mb < 1 ) {
			throw new \RuntimeException( __( 'Enter the size in MB above which media files are left out.', 'wm-warp' ) );
		}

		return Presets::normalize(
			array(
				'skip'   => $skip,
				'only'   => $only,
				'custom' => $custom,
				'mb'     => $mb,
			)
		);
	}
}
