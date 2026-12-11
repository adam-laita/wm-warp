<?php
/**
 * Known tables and options of plugins for the smart options of a migration (build plan 4.13 B, C, 4.14).
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Database;

/**
 * Internal catalog: logs, statistics and caches (left out, the target keeps its own), settings of the
 * environment (licences, connections, SMTP, cache: the target keeps its own) and data of visitors created
 * on the target (form entries, comments: the target keeps its own). Unknown tables are never included.
 *
 * Tables are named without the table prefix; on a multisite they match every site (wp_2_…). Options are
 * exact names or LIKE patterns with %. Pure logic; the lists can be changed with filters on a site.
 */
final class Catalog {

	public const LOGS    = 'logs';
	public const ENV     = 'env';
	public const PROTECT = 'protect';

	/**
	 * Statuses of Action Scheduler actions that are history: left out with the logs, pending ones stay.
	 */
	public const DONE_ACTIONS = array( 'complete', 'failed', 'canceled' );

	/**
	 * Entries of the catalog.
	 *
	 * @return list<array{kind: string, label: string, plugins: list<string>, tables: list<string>, options: list<string>, always: bool}>
	 */
	public static function entries(): array {
		$entries = array(
			// Logs, statistics and caches (4.13 B).
			self::entry( self::LOGS, 'Action Scheduler', array(), array( 'actionscheduler_logs' ) ),
			self::entry( self::LOGS, 'Activity Log', array( 'aryo-activity-log' ), array( 'aryo_activity_log' ) ),
			self::entry( self::LOGS, 'FluentSMTP', array( 'fluent-smtp' ), array( 'fsmpt_email_logs' ) ),
			self::entry( self::LOGS, 'Elementor', array( 'elementor' ), array( 'e_events' ) ),
			self::entry( self::LOGS, 'Fluent Forms', array( 'fluentform' ), array( 'fluentform_logs', 'fluentform_form_analytics' ) ),
			self::entry( self::LOGS, 'Rank Math', array( 'seo-by-rank-math' ), array( 'rank_math_404_logs', 'rank_math_analytics_gsc', 'rank_math_analytics_ga', 'rank_math_analytics_adsense', 'rank_math_analytics_inspections' ) ),
			self::entry(
				self::LOGS,
				'Wordfence',
				array( 'wordfence' ),
				array( 'wfhits', 'wflogins', 'wfblockediplog', 'wfstatus', 'wflivetraffichuman', 'wfissues', 'wfpendingissues', 'wfsecurityevents', 'wfauditevents', 'wffilemods', 'wfknownfilelist', 'wffilechanges', 'wfsnipcache', 'wfreversecache', 'wfcrawlers', 'wftrafficrates', 'wfwaffailures', 'wfnotifications', 'wfhoover', 'wflocs' )
			),
			self::entry( self::LOGS, 'Broken Link Checker', array( 'broken-link-checker' ), array( 'blc_instances', 'blc_links', 'blc_synch' ) ),
			self::entry( self::LOGS, 'WP Rocket', array( 'wp-rocket' ), array( 'wpr_rucss_used_css', 'wpr_above_the_fold', 'wpr_lazy_render_content', 'wpr_preconnect_external_domains', 'wpr_preload_fonts', 'wpr_rocket_cache' ) ),
			self::entry( self::LOGS, 'FlyingPress', array( 'flying-press' ), array( 'flying_press_queue' ) ),
			self::entry( self::LOGS, 'Complianz', array( 'complianz-gdpr', 'complianz-gdpr-premium' ), array( 'cmplz_statistics' ) ),
			self::entry( self::LOGS, 'MainWP Child', array( 'mainwp-child' ), array( 'mainwp_child_changes_logs', 'mainwp_child_changes_meta' ) ),
			self::entry( self::LOGS, 'WooCommerce', array( 'woocommerce' ), array( 'woocommerce_sessions', 'woocommerce_log', 'wc_rate_limits', 'wc_reserved_stock' ) ),

			// Settings of the environment (4.13 C); the connection to MainWP is kept always.
			self::entry( self::ENV, 'MainWP Child', array( 'mainwp-child' ), array(), array( 'mainwp_%' ), true ),
			self::entry( self::ENV, 'WPML', array( 'sitepress-multilingual-cms' ), array(), array( 'wp_installer_settings' ) ),
			self::entry( self::ENV, 'ACF Pro', array( 'advanced-custom-fields-pro' ), array(), array( 'acf_pro_license', 'acf_pro_license_status' ) ),
			self::entry( self::ENV, 'Elementor', array( 'elementor' ), array(), array( 'elementor_connect_site_key', 'elementor_connect_common_data' ) ),
			self::entry( self::ENV, 'Elementor Pro', array( 'elementor-pro' ), array(), array( 'elementor_pro_license_key', '_elementor_pro_license_%' ) ),
			self::entry( self::ENV, 'Fluent Forms Pro', array( 'fluentformpro' ), array(), array( '__fluentformpro_license', '_ff_fluentform_pro_license_status_checking' ) ),
			self::entry( self::ENV, 'Complianz', array( 'complianz-gdpr-premium' ), array(), array( 'cmplz_license%' ) ),
			self::entry( self::ENV, 'FlyingPress', array( 'flying-press' ), array(), array( 'flyingpress_license_options', 'FLYING_PRESS_CONFIG' ) ),
			self::entry( self::ENV, 'WP Rocket', array( 'wp-rocket' ), array(), array( 'wp_rocket_settings' ) ),
			self::entry( self::ENV, 'Rank Math', array( 'seo-by-rank-math', 'seo-by-rank-math-pro' ), array(), array( 'rank_math_connect_data' ) ),
			self::entry( self::ENV, 'FluentSMTP', array( 'fluent-smtp' ), array(), array( 'fluentmail-settings', '_fluent_smtp_notify_settings' ) ),
			self::entry( self::ENV, 'Wordfence', array( 'wordfence' ), array( 'wfconfig', 'wfblocks7', 'wfls_settings' ) ),
			// Keys of the REST API, webhooks and payment gateways: test keys of a development site never replace live ones.
			self::entry( self::ENV, 'WooCommerce', array( 'woocommerce' ), array( 'woocommerce_api_keys', 'wc_webhooks' ), array( 'woocommerce_paypal_settings' ) ),
			self::entry( self::ENV, 'WooCommerce Stripe', array( 'woocommerce-gateway-stripe' ), array(), array( 'woocommerce_stripe_settings' ) ),
			self::entry( self::ENV, 'WooCommerce PayPal Payments', array( 'woocommerce-paypal-payments' ), array(), array( 'woocommerce-ppcp-settings', 'woocommerce-ppcp-data-%' ) ),
			self::entry( self::ENV, 'WooPayments', array( 'woocommerce-payments' ), array(), array( 'woocommerce_woocommerce_payments_settings', 'wcpay_account_data' ) ),
			self::entry( self::ENV, 'Jetpack', array( 'jetpack', 'woocommerce-payments' ), array(), array( 'jetpack_options', 'jetpack_private_options' ) ),

			// Data of visitors created on the target (4.14).
			self::entry(
				self::PROTECT,
				'Fluent Forms',
				array( 'fluentform' ),
				array( 'fluentform_submissions', 'fluentform_submission_meta', 'fluentform_entry_details', 'fluentform_draft_submissions', 'ff_scheduled_actions', 'fluentform_transactions', 'fluentform_order_items', 'fluentform_subscriptions' )
			),
			self::entry( self::PROTECT, 'Elementor Pro', array( 'elementor-pro' ), array( 'e_submissions', 'e_submissions_values', 'e_submissions_actions_log' ) ),
			self::entry( self::PROTECT, 'Complianz', array( 'complianz-gdpr', 'complianz-gdpr-premium' ), array( 'cmplz_dnsmpd' ) ),
			self::entry( self::PROTECT, __( 'Comments', 'wm-warp' ), array(), array( 'comments', 'commentmeta' ) ),
		);

		if ( function_exists( 'apply_filters' ) ) {
			/**
			 * Filters the catalog of known tables and options (logs, environment, data of visitors).
			 *
			 * @param list<array{kind: string, label: string, plugins: list<string>, tables: list<string>, options: list<string>, always: bool}> $entries Entries.
			 */
			$entries = self::valid( apply_filters( 'wm_warp_catalog', $entries ), $entries );
		}

		return $entries;
	}

	/**
	 * Tables of the source the target keeps: they are not migrated, the target keeps its own.
	 *
	 * @param string[] $names  Table names on the source.
	 * @phpstan-param list<string> $names
	 * @param string   $prefix Base table prefix of the source.
	 * @param string[] $kinds  Kinds turned on (self::LOGS, self::ENV, self::PROTECT).
	 * @phpstan-param list<string> $kinds
	 * @return list<string>
	 */
	public static function kept_tables( array $names, string $prefix, array $kinds ): array {
		$kept = array();

		foreach ( self::entries() as $entry ) {
			if ( ! in_array( $entry['kind'], $kinds, true ) ) {
				continue;
			}

			foreach ( $names as $name ) {
				if ( ! in_array( $name, $kept, true ) && self::matches( $name, $prefix, $entry['tables'] ) ) {
					$kept[] = $name;
				}
			}
		}

		return array_values( array_intersect( $names, $kept ) );
	}

	/**
	 * Option names (or LIKE patterns) the target keeps.
	 *
	 * @param bool $env Whether the settings of the environment are kept; the always kept ones are kept anyway.
	 * @return list<string>
	 */
	public static function kept_options( bool $env ): array {
		$options = array();

		foreach ( self::entries() as $entry ) {
			if ( self::ENV === $entry['kind'] && ( $env || $entry['always'] ) ) {
				$options = array_merge( $options, $entry['options'] );
			}
		}

		return array_values( array_unique( $options ) );
	}

	/**
	 * SQL condition matching the kept options (option_name), or empty.
	 *
	 * @param bool $env Whether the settings of the environment are kept.
	 */
	public static function options_condition( bool $env ): string {
		$parts = array();

		foreach ( self::kept_options( $env ) as $option ) {
			$parts[] = str_contains( $option, '%' )
				? '`option_name` LIKE ' . self::quote( str_replace( '_', '|_', $option ) ) . " ESCAPE '|'"
				: '`option_name` = ' . self::quote( $option );
		}

		return implode( ' OR ', $parts );
	}

	/**
	 * Labels of the entries of a kind found among the tables.
	 *
	 * @param string   $kind   Kind.
	 * @param string[] $names  Table names.
	 * @phpstan-param list<string> $names
	 * @param string   $prefix Base table prefix.
	 * @return list<string>
	 */
	public static function labels_by_tables( string $kind, array $names, string $prefix ): array {
		$labels = array();

		foreach ( self::entries() as $entry ) {
			if ( $kind !== $entry['kind'] || array() === $entry['tables'] || in_array( $entry['label'], $labels, true ) ) {
				continue;
			}

			foreach ( $names as $name ) {
				if ( self::matches( $name, $prefix, $entry['tables'] ) ) {
					$labels[] = $entry['label'];
					break;
				}
			}
		}

		return $labels;
	}

	/**
	 * Labels of the settings of the environment kept for the plugins of a site.
	 *
	 * @param string[] $plugins Plugin folders (or files folder/file.php) of the site.
	 * @phpstan-param list<string> $plugins
	 * @return list<string>
	 */
	public static function labels_by_plugins( array $plugins ): array {
		$folders = array_map( static fn( string $plugin ): string => explode( '/', $plugin )[0], $plugins );
		$labels  = array();

		foreach ( self::entries() as $entry ) {
			if ( self::ENV === $entry['kind'] && ! in_array( $entry['label'], $labels, true ) && array() !== array_intersect( $entry['plugins'], $folders ) ) {
				$labels[] = $entry['label'];
			}
		}

		return $labels;
	}

	/**
	 * Whether a table name is one of the tables (without prefix), on the main site or a site of a multisite.
	 *
	 * @param string   $name   Table name.
	 * @param string   $prefix Base table prefix.
	 * @param string[] $tables Table names without prefix.
	 * @phpstan-param list<string> $tables
	 */
	public static function matches( string $name, string $prefix, array $tables ): bool {
		if ( array() === $tables || ! str_starts_with( $name, $prefix ) ) {
			return false;
		}

		$rest = (string) preg_replace( '/^\d+_/', '', substr( $name, strlen( $prefix ) ) );

		return in_array( $rest, $tables, true ) || in_array( substr( $name, strlen( $prefix ) ), $tables, true );
	}

	/**
	 * One entry.
	 *
	 * @param string   $kind    Kind.
	 * @param string   $label   Name shown in the form.
	 * @param string[] $plugins Plugin folders.
	 * @phpstan-param list<string> $plugins
	 * @param string[] $tables  Tables without prefix.
	 * @phpstan-param list<string> $tables
	 * @param string[] $options Option names or LIKE patterns.
	 * @phpstan-param list<string> $options
	 * @param bool     $always  Kept even when the option is off (the connection to MainWP).
	 * @return array{kind: string, label: string, plugins: list<string>, tables: list<string>, options: list<string>, always: bool}
	 */
	private static function entry( string $kind, string $label, array $plugins, array $tables, array $options = array(), bool $always = false ): array {
		return array(
			'kind'    => $kind,
			'label'   => $label,
			'plugins' => $plugins,
			'tables'  => $tables,
			'options' => $options,
			'always'  => $always,
		);
	}

	/**
	 * Valid entries from a filter; anything else than a list keeps the built-in catalog.
	 *
	 * @param mixed $entries  Value returned by the filter.
	 * @param array $fallback Built-in catalog.
	 * @phpstan-param list<array{kind: string, label: string, plugins: list<string>, tables: list<string>, options: list<string>, always: bool}> $fallback
	 * @return list<array{kind: string, label: string, plugins: list<string>, tables: list<string>, options: list<string>, always: bool}>
	 */
	private static function valid( mixed $entries, array $fallback ): array {
		if ( ! is_array( $entries ) ) {
			return $fallback;
		}

		$valid = array();
		$list  = static fn( mixed $value ): array => is_array( $value ) ? array_values( array_filter( $value, static fn( mixed $item ): bool => is_string( $item ) && '' !== $item ) ) : array();

		foreach ( $entries as $entry ) {
			if ( ! is_array( $entry ) || ! in_array( $entry['kind'] ?? '', array( self::LOGS, self::ENV, self::PROTECT ), true ) || ! is_string( $entry['label'] ?? null ) ) {
				continue;
			}

			$valid[] = self::entry( $entry['kind'], $entry['label'], $list( $entry['plugins'] ?? null ), $list( $entry['tables'] ?? null ), $list( $entry['options'] ?? null ), true === ( $entry['always'] ?? false ) );
		}

		return $valid;
	}

	/**
	 * SQL string literal (option names of the catalog: letters, digits, _, -, %).
	 *
	 * @param string $value Value.
	 */
	private static function quote( string $value ): string {
		return "'" . str_replace( array( '\\', "'" ), array( '\\\\', "\\'" ), $value ) . "'";
	}
}
