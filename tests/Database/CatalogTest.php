<?php
/**
 * Tests for the catalog of the smart options.
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Tests\Database;

use PHPUnit\Framework\TestCase;
use WM\Warp\Database\Catalog;
use WM\Warp\Database\DbOptions;

/**
 * Kept tables and options, labels, the finished actions of Action Scheduler.
 */
final class CatalogTest extends TestCase {

	/**
	 * Tables of the source of the Ofigo site (shortened).
	 *
	 * @var list<string>
	 */
	private const TABLES = array(
		'wp_actionscheduler_actions',
		'wp_actionscheduler_logs',
		'wp_aryo_activity_log',
		'wp_comments',
		'wp_commentmeta',
		'wp_ff_scheduled_actions',
		'wp_fluentform_forms',
		'wp_fluentform_logs',
		'wp_fluentform_submissions',
		'wp_fsmpt_email_logs',
		'wp_options',
		'wp_posts',
		'wp_wfconfig',
		'wp_wfhits',
		'wp_2_comments',
		'other_comments',
	);

	/**
	 * Each kind keeps only its own known tables, never unknown ones or core content.
	 */
	public function test_kept_tables_by_kind(): void {
		self::assertSame(
			array( 'wp_actionscheduler_logs', 'wp_aryo_activity_log', 'wp_fluentform_logs', 'wp_fsmpt_email_logs', 'wp_wfhits' ),
			Catalog::kept_tables( self::TABLES, 'wp_', array( Catalog::LOGS ) )
		);
		self::assertSame( array( 'wp_wfconfig' ), Catalog::kept_tables( self::TABLES, 'wp_', array( Catalog::ENV ) ) );
		self::assertSame(
			array( 'wp_comments', 'wp_commentmeta', 'wp_ff_scheduled_actions', 'wp_fluentform_submissions', 'wp_2_comments' ),
			Catalog::kept_tables( self::TABLES, 'wp_', array( Catalog::PROTECT ) )
		);
		self::assertSame( array(), Catalog::kept_tables( self::TABLES, 'wp_', array() ) );
	}

	/**
	 * A table of another prefix in the same database is not matched.
	 */
	public function test_other_prefix(): void {
		self::assertFalse( Catalog::matches( 'other_comments', 'wp_', array( 'comments' ) ) );
		self::assertTrue( Catalog::matches( 'cwp_comments', 'cwp_', array( 'comments' ) ) );
		self::assertTrue( Catalog::matches( 'wp_12_comments', 'wp_', array( 'comments' ) ) );
		self::assertFalse( Catalog::matches( 'wp_old_comments', 'wp_', array( 'comments' ) ) );
	}

	/**
	 * The connection to MainWP is kept even when the settings of the environment are not.
	 */
	public function test_kept_options(): void {
		self::assertSame( array( 'mainwp_%' ), Catalog::kept_options( false ) );
		self::assertContains( 'acf_pro_license', Catalog::kept_options( true ) );
		self::assertContains( 'fluentmail-settings', Catalog::kept_options( true ) );
		self::assertSame( "`option_name` LIKE 'mainwp|_%' ESCAPE '|'", Catalog::options_condition( false ) );
		self::assertStringContainsString( "`option_name` = 'wp_installer_settings'", Catalog::options_condition( true ) );
	}

	/**
	 * Elementor Pro: form entries of the target are protected, its licence and connection kept, events are logs.
	 */
	public function test_elementor(): void {
		$tables = array( 'wp_e_events', 'wp_e_notes', 'wp_e_submissions', 'wp_e_submissions_values', 'wp_e_submissions_actions_log', 'wp_posts' );

		self::assertSame( array( 'wp_e_submissions', 'wp_e_submissions_values', 'wp_e_submissions_actions_log' ), Catalog::kept_tables( $tables, 'wp_', array( Catalog::PROTECT ) ) );
		self::assertSame( array( 'wp_e_events' ), Catalog::kept_tables( $tables, 'wp_', array( Catalog::LOGS ) ) );
		self::assertSame( array( 'Elementor Pro' ), Catalog::labels_by_tables( Catalog::PROTECT, $tables, 'wp_' ) );
		self::assertSame( array( 'Elementor', 'Elementor Pro' ), Catalog::labels_by_plugins( array( 'elementor/elementor.php', 'elementor-pro/elementor-pro.php' ) ) );
		self::assertContains( 'elementor_pro_license_key', Catalog::kept_options( true ) );
		self::assertStringContainsString( "`option_name` LIKE '|_elementor|_pro|_license|_%' ESCAPE '|'", Catalog::options_condition( true ) );
		self::assertStringContainsString( "`option_name` = 'elementor_connect_site_key'", Catalog::options_condition( true ) );
		self::assertNotContains( 'elementor_connect_site_key', Catalog::kept_options( false ) );
	}

	/**
	 * WooCommerce: carts and logs are left out, keys of the API, webhooks and payment gateways stay on the
	 * target; orders are never kept as tables (they also live in posts), a push asks for a confirmation.
	 */
	public function test_woocommerce(): void {
		$tables = array( 'wp_wc_orders', 'wp_wc_orders_meta', 'wp_woocommerce_order_items', 'wp_woocommerce_sessions', 'wp_woocommerce_log', 'wp_wc_rate_limits', 'wp_wc_reserved_stock', 'wp_woocommerce_api_keys', 'wp_wc_webhooks', 'wp_posts' );

		self::assertSame( array( 'wp_woocommerce_sessions', 'wp_woocommerce_log', 'wp_wc_rate_limits', 'wp_wc_reserved_stock' ), Catalog::kept_tables( $tables, 'wp_', array( Catalog::LOGS ) ) );
		self::assertSame( array( 'wp_woocommerce_api_keys', 'wp_wc_webhooks' ), Catalog::kept_tables( $tables, 'wp_', array( Catalog::ENV ) ) );
		self::assertSame( array(), Catalog::kept_tables( $tables, 'wp_', array( Catalog::PROTECT ) ) );
		self::assertSame(
			array( 'WooCommerce', 'WooCommerce Stripe', 'WooCommerce PayPal Payments', 'WooPayments', 'Jetpack' ),
			Catalog::labels_by_plugins( array( 'woocommerce/woocommerce.php', 'woocommerce-gateway-stripe/woocommerce-gateway-stripe.php', 'woocommerce-paypal-payments/woocommerce-paypal-payments.php', 'woocommerce-payments/woocommerce-payments.php' ) )
		);
		self::assertStringContainsString( "`option_name` LIKE 'woocommerce-ppcp-data-%' ESCAPE '|'", Catalog::options_condition( true ) );
		self::assertStringContainsString( "`option_name` = 'woocommerce_stripe_settings'", Catalog::options_condition( true ) );
		self::assertNotContains( 'jetpack_private_options', Catalog::kept_options( false ) );
	}

	/**
	 * Labels for the summary in the form.
	 */
	public function test_labels(): void {
		self::assertSame( array( 'Action Scheduler', 'Activity Log', 'FluentSMTP', 'Fluent Forms', 'Wordfence' ), Catalog::labels_by_tables( Catalog::LOGS, self::TABLES, 'wp_' ) );
		self::assertSame( array( 'Fluent Forms', 'Comments' ), Catalog::labels_by_tables( Catalog::PROTECT, self::TABLES, 'wp_' ) );
		self::assertSame(
			array( 'MainWP Child', 'ACF Pro', 'Wordfence' ),
			Catalog::labels_by_plugins( array( 'wordfence/wordfence.php', 'mainwp-child/mainwp-child.php', 'advanced-custom-fields-pro/acf.php', 'query-monitor/query-monitor.php' ) )
		);
	}

	/**
	 * Logs leave out the finished actions of Action Scheduler as rows, also on a site of a multisite.
	 */
	public function test_finished_actions(): void {
		$condition = "`status` NOT IN ('complete', 'failed', 'canceled')";

		self::assertSame( array( $condition ), DbOptions::conditions( 'wp_actionscheduler_actions', 'wp_', array( DbOptions::LOGS ) ) );
		self::assertSame( array( $condition ), DbOptions::conditions( 'wp_3_actionscheduler_actions', 'wp_', array( DbOptions::LOGS ) ) );
		self::assertSame( array(), DbOptions::conditions( 'wp_actionscheduler_actions', 'wp_', array( DbOptions::SPAM ) ) );
		self::assertSame( array( 'wp_actionscheduler_actions', 'wp_posts' ), DbOptions::delete_order( array( 'wp_posts', 'wp_actionscheduler_actions', 'wp_actionscheduler_logs' ), 'wp_' ) );
	}

	/**
	 * Tables the target keeps follow the options; the users are handled apart.
	 */
	public function test_catalog_tables_of_options(): void {
		self::assertSame( array(), ( new DbOptions() )->catalog_tables( self::TABLES, 'wp_' ) );

		$options = new DbOptions( array( DbOptions::LOGS ), true, false, false, true, true );
		$kept    = $options->catalog_tables( self::TABLES, 'wp_' );

		self::assertContains( 'wp_wfhits', $kept );
		self::assertContains( 'wp_wfconfig', $kept );
		self::assertContains( 'wp_comments', $kept );
		self::assertNotContains( 'wp_actionscheduler_actions', $kept );
		self::assertNotContains( 'wp_fluentform_forms', $kept );
		self::assertNotContains( 'wp_posts', $kept );
	}

	/**
	 * The options travel between the sites with the kept tables; older data mean nothing kept.
	 */
	public function test_round_trip(): void {
		$options = ( new DbOptions( array( DbOptions::LOGS ), true, false, false, true, true ) )->with_keep( array( 'wp_wfhits' ) );
		$back    = DbOptions::from_array( $options->to_array() );

		self::assertTrue( $back->keep_env );
		self::assertTrue( $back->protect );
		self::assertSame( array( 'wp_wfhits' ), $back->keep );
		self::assertSame( array( DbOptions::LOGS ), $back->filters );
		self::assertTrue( $back->needs_target_support() );
		self::assertSame( array(), $options->without_filters()->filters );

		$old = DbOptions::from_array(
			array(
				'filters'      => array( 'spam' ),
				'keep_plugins' => true,
			)
		);
		self::assertFalse( $old->keep_env );
		self::assertFalse( $old->protect );
		self::assertSame( array(), $old->keep );
		self::assertFalse( $old->needs_target_support() );
	}
}
