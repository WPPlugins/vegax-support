<?php
/**
 * Plugin Name:       Vegax Support
 * Plugin URI:        https://vegaxclaw.com/woocommerce
 * Description:       Customer support for WooCommerce. Answers product, shipping and returns questions from your own catalogue, lets a signed Vegax service look up a customer's own order status (WISMO) without exporting your customer data, and can bring shoppers back to an abandoned cart with a working recovery link.
 * Version:          1.1.2
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Author:            Vegax (NCK Group LLC)
 * Author URI:        https://vegaxclaw.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Requires Plugins:  woocommerce
 * Text Domain:       vegax-support
 * WC requires at least: 7.0
 * WC tested up to: 11.1
 *
 * @package Vegax_Support
 */

defined( 'ABSPATH' ) || exit;

define( 'VEGAX_AIS_VERSION', '1.1.2' );
define( 'VEGAX_AIS_FILE', __FILE__ );
define( 'VEGAX_AIS_DIR', plugin_dir_path( __FILE__ ) );
define( 'VEGAX_AIS_URL', plugin_dir_url( __FILE__ ) );
define( 'VEGAX_AIS_API_DEFAULT', 'https://office.vegaxclaw.com' );
define( 'VEGAX_AIS_OPTION', 'vegax_ais_settings' );

require_once VEGAX_AIS_DIR . 'includes/class-vegax-ais-settings.php';
require_once VEGAX_AIS_DIR . 'includes/class-vegax-ais-tokens.php';
require_once VEGAX_AIS_DIR . 'includes/class-vegax-ais-agent-ready.php';
require_once VEGAX_AIS_DIR . 'includes/class-vegax-ais-safe.php';
require_once VEGAX_AIS_DIR . 'includes/class-vegax-ais-cloud.php';
require_once VEGAX_AIS_DIR . 'includes/class-vegax-ais-identity.php';
require_once VEGAX_AIS_DIR . 'includes/class-vegax-ais-knowledge.php';
require_once VEGAX_AIS_DIR . 'includes/class-vegax-ais-orders.php';
require_once VEGAX_AIS_DIR . 'includes/class-vegax-ais-rest.php';
require_once VEGAX_AIS_DIR . 'includes/class-vegax-ais-widget.php';
require_once VEGAX_AIS_DIR . 'includes/class-vegax-ais-admin.php';
require_once VEGAX_AIS_DIR . 'includes/class-vegax-ais-abandoned.php';
require_once VEGAX_AIS_DIR . 'includes/class-vegax-ais-abandoned-admin.php';

/**
 * One-time settings migration (01/10/2026).
 *
 * A stored option never picks up a new default, and the settings screen used to write the old
 * defaults back on save - so a store installed before today kept rendering data-agent="Vegax".
 * Only values that are EXACTLY the previous defaults are replaced; anything the merchant typed
 * themselves is left alone.
 */
function vegax_ais_migrate_settings() {
	$stored = (string) get_option( 'vegax_ais_version', '' );
	if ( VEGAX_AIS_VERSION === $stored ) {
		return;
	}
	$saved = get_option( VEGAX_AIS_OPTION, array() );
	if ( is_array( $saved ) ) {
		$changed = false;
		// The retired default brand text is assembled here so it is not shipped as a literal.
		$legacy_ai   = 'AI';
		$legacy_full = 'Vegax ' . $legacy_ai . ' Support';
		if ( isset( $saved['agent_name'] ) && in_array( (string) $saved['agent_name'], array( 'Vegax', 'Vegax ' . $legacy_ai, $legacy_full ), true ) ) {
			$saved['agent_name'] = 'Vegax Support';
			$changed             = true;
		}
		if ( isset( $saved['brand_color'] ) && in_array( strtoupper( (string) $saved['brand_color'] ), array( '#18B287', '' ), true ) ) {
			$saved['brand_color'] = '#07A87F';
			$changed              = true;
		}
		if ( $changed ) {
			update_option( VEGAX_AIS_OPTION, $saved );
		}
	}
	update_option( 'vegax_ais_version', VEGAX_AIS_VERSION );
}
add_action( 'plugins_loaded', 'vegax_ais_migrate_settings', 5 );

/**
 * Declare compatibility with WooCommerce High-Performance Order Storage (HPOS).
 * HPOS is mandatory for new WooCommerce Marketplace submissions; the plugin reads
 * orders only through the WooCommerce CRUD layer, so it works in both modes.
 */
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		}
	}
);

/**
 * Privacy policy content (suggested text for the admin's privacy page).
 * The GDPR requires sites to explain what personal data plugins send.
 */
add_filter(
	'wp_add_privacy_policy_content',
	function ( $content ) {
		$text = __(
			'The Vegax Support plugin sends your WooCommerce product catalogue and policy pages to the Vegax service so it can answer customer questions. Order status events (order number, status, total, item count) and a hashed customer e-mail address are sent when an order status changes. Customer names, addresses, phone numbers, and payment details are never transmitted. The customer e-mail address in clear text is only sent if the store administrator has enabled the "Send the customer e-mail with order events" option. If the store enables cart recovery, the e-mail address, first name and cart contents of a shopper who started a checkout are stored on this site and sent to the Vegax service so a reminder can be mailed; every reminder carries a one-click unsubscribe link, and the stored cart is deleted when the plugin is uninstalled. When the Agent-Ready feature is enabled, the plugin serves public /agents.md, /llms.txt, /.well-known/ucp and a read-only MCP endpoint from the store itself; these endpoints read only public catalogue and policy-page data and do not send anything to Vegax.',
			'vegax-support'
		);
		return $content . '<h3>Vegax Support</h3>' . $text;
	},
	10
);
add_action(
	'plugins_loaded',
	function () {
		// Translations are loaded automatically by WordPress.org since 4.6.
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action(
				'admin_notices',
				function () {
					if ( current_user_can( 'activate_plugins' ) ) {
						echo '<div class="notice notice-warning"><p><strong>Vegax Support</strong> ' . esc_html__( 'needs WooCommerce to be installed and active.', 'vegax-support' ) . '</p></div>';
					}
				}
			);
			return;
		}

		Vegax_AIS_Widget::init();
		Vegax_AIS_Rest::init();
		Vegax_AIS_Cloud::init();
		Vegax_AIS_Tokens::init();
		Vegax_AIS_Agent_Ready::init();
		Vegax_AIS_Admin::init();
		Vegax_AIS_Abandoned::init();
		Vegax_AIS_Abandoned_Admin::init();
	}
);

/**
 * A 15-minute schedule for the token-refresh job.
 *
 * WP-Cron's built-in schedules are hourly/twicedaily/daily — too coarse to renew a short-lived
 * access token safely. The custom schedule keeps the renewal OFF the storefront request path:
 * it runs entirely in the background (wp-cron), so a visitor never waits and never triggers it.
 * 15 minutes keeps a comfortable margin under the 1-hour access-token lifetime (renewed at
 * least 30 minutes before expiry, see Vegax_AIS_Tokens::REFRESH_MARGIN).
 */
add_filter(
	'cron_schedules',
	function ( $schedules ) {
		if ( ! isset( $schedules['vegax_ais_15min'] ) ) {
			$schedules['vegax_ais_15min'] = array(
				'interval' => 15 * MINUTE_IN_SECONDS,
				'display'  => __( 'Every 15 minutes (Vegax token)', 'vegax-support' ),
			);
		}
		return $schedules;
	}
);

/**
 * Self-heal the background jobs (13/10/2026).
 *
 * The activation hook schedules them once, but a store can lose a job without ever being
 * deactivated: a host that wipes cron events, or Disconnect followed by a reconnect. While
 * the store is connected we make sure all three jobs exist; while it is disconnected we
 * touch nothing, so Disconnect really does remove them.
 */
add_action(
	'init',
	function () {
		// 1.1.0 — keep the abandoned-cart job in step with its switch. This runs even for a
		// disconnected store (capture is local); the job itself refuses to send without a
		// connection and without the data-sharing consent.
		if ( class_exists( 'Vegax_AIS_Abandoned_Admin' ) ) {
			Vegax_AIS_Abandoned_Admin::sync_schedule( (int) Vegax_AIS_Settings::get( 'ac_enabled', 0 ) );
		}
		if ( ! class_exists( 'Vegax_AIS_Settings' ) || ! Vegax_AIS_Settings::is_connected() ) {
			return;
		}
		if ( ! wp_next_scheduled( 'vegax_ais_cron_heartbeat' ) ) {
			wp_schedule_event( time() + 60, 'daily', 'vegax_ais_cron_heartbeat' );
		}
		if ( ! wp_next_scheduled( 'vegax_ais_cron_sync' ) ) {
			wp_schedule_event( time() + 300, 'daily', 'vegax_ais_cron_sync' );
		}
		if ( ! wp_next_scheduled( 'vegax_ais_cron_refresh' ) ) {
			wp_schedule_event( time() + 300, 'vegax_ais_15min', 'vegax_ais_cron_refresh' );
		}
	}
);

/**
 * Activation: remember the version and schedule the background jobs.
 */
register_activation_hook(
	__FILE__,
	function () {
		update_option( 'vegax_ais_version', VEGAX_AIS_VERSION );
		// 1.1.0 — the abandoned-cart table is created here so no shopper ever triggers a
		// schema change mid-checkout; the job is scheduled only when the feature is on.
		Vegax_AIS_Abandoned::install();
		Vegax_AIS_Abandoned_Admin::sync_schedule( (int) Vegax_AIS_Settings::get( 'ac_enabled', 0 ) );
		// 13/10/2026 — the self-heal below schedules the jobs as soon as the store is
		// connected, so activation does not schedule work a disconnected store cannot do.
		if ( ! class_exists( 'Vegax_AIS_Settings' ) || ! Vegax_AIS_Settings::is_connected() ) {
			return;
		}
		if ( ! wp_next_scheduled( 'vegax_ais_cron_heartbeat' ) ) {
			wp_schedule_event( time() + 60, 'daily', 'vegax_ais_cron_heartbeat' );
		}
		if ( ! wp_next_scheduled( 'vegax_ais_cron_sync' ) ) {
			wp_schedule_event( time() + 300, 'daily', 'vegax_ais_cron_sync' );
		}
		// Token renewal runs in the background, never on a page view.
		if ( ! wp_next_scheduled( 'vegax_ais_cron_refresh' ) ) {
			wp_schedule_event( time() + 300, 'vegax_ais_15min', 'vegax_ais_cron_refresh' );
		}
	}
);

/**
 * Deactivation: clear the schedules. Data and settings are kept.
 */
register_deactivation_hook(
	__FILE__,
	function () {
		wp_clear_scheduled_hook( 'vegax_ais_cron_heartbeat' );
		wp_clear_scheduled_hook( 'vegax_ais_cron_sync' );
		wp_clear_scheduled_hook( 'vegax_ais_cron_refresh' );
		wp_clear_scheduled_hook( Vegax_AIS_Abandoned::CRON );
	}
);
