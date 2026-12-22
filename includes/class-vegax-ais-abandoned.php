<?php
/**
 * Abandoned cart recovery (1.1.0).
 *
 * A shopper who reaches checkout and leaves an e-mail address is remembered in the plugin's
 * own table. An hourly WP-Cron job then walks the reminder ladder configured by the merchant
 * (1 h / 24 h / 48 h by default) and asks the Vegax service to send the mail. The service does
 * the sending, so the store never needs SMTP credentials and never sends bulk mail from the
 * web server.
 *
 * Design notes:
 * - Nothing here is store specific. Every value (step hours, subject, limits, store name,
 *   links) is read from the site itself, so the same file runs on every customer store.
 * - The plugin never mails a shopper unless the merchant switched the feature on AND the
 *   store's data-sharing consent is still ticked (the service call itself enforces that).
 * - Every mail carries a working unsubscribe link; an unsubscribe is final and is checked
 *   again immediately before every send.
 * - Personal data is minimised: e-mail, first name and the cart snapshot. No address, no
 *   phone number, no payment data.
 *
 * @package Vegax_Support
 */

defined( 'ABSPATH' ) || exit;

/**
 * Capture, remind, recover, unsubscribe.
 */
class Vegax_AIS_Abandoned {

	/**
	 * Cron hook that walks the reminder ladder.
	 */
	const CRON = 'vegax_ais_cron_abandoned';

	/**
	 * Database schema version, so dbDelta only runs when the table actually changed.
	 */
	const DB_VERSION = '1.0';

	/**
	 * Option holding the schema version.
	 */
	const DB_OPTION = 'vegax_ais_abandoned_db';

	/**
	 * Hard ceilings. A store can lower them in the settings, never raise them: an
	 * unbounded reminder loop is a spam cannon, not a feature.
	 */
	const MAX_STEPS        = 5;
	const MAX_PER_HOUR     = 200;
	const MAX_ROWS_PER_RUN = 50;
	const MAX_ATTEMPTS     = 3;

	/**
	 * How long a recovery / unsubscribe token stays valid.
	 */
	const TOKEN_TTL_DAYS = 30;

	/**
	 * Hook everything up.
	 *
	 * @return void
	 */
	public static function init() {
		// Capture. Both the classic (shortcode) checkout and the block checkout are covered.
		add_action( 'woocommerce_checkout_update_order_review', array( __CLASS__, 'capture_from_order_review' ), 20 );
		add_action( 'woocommerce_after_checkout_validation', array( __CLASS__, 'capture_from_validation' ), 20, 2 );
		add_action( 'woocommerce_store_api_checkout_update_customer_from_request', array( __CLASS__, 'capture_from_store_api' ), 20, 2 );
		// The order object exists by now, but the cart is still the shopper's cart: this is the
		// last point where a failed payment can still leave a recoverable cart behind.
		add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'capture_from_order' ), 20, 2 );

		// Recovery: a completed order kills every open reminder for that shopper.
		add_action( 'woocommerce_thankyou', array( __CLASS__, 'mark_recovered_by_order' ), 20 );
		add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'mark_recovered_by_order' ), 20 );
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'mark_recovered_by_order' ), 20 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( __CLASS__, 'mark_recovered_from_store_api' ), 20, 2 );

		// The reminder ladder.
		add_action( self::CRON, array( __CLASS__, 'run' ) );

		// The recovery link a shopper clicks in the mail.
		add_action( 'template_redirect', array( __CLASS__, 'maybe_restore_cart' ) );

		// Unsubscribe endpoint (token protected, no login required).
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );

		// Table creation / upgrade.
		// Runs on init, not plugins_loaded: init() itself is called from plugins_loaded, so a
		// hook registered here for the same action would never fire after an in-place update.
		add_action( 'init', array( __CLASS__, 'maybe_install' ), 5 );
	}

	/*
	 * -------------------------------------------------------------------------
	 * Schema
	 * -------------------------------------------------------------------------
	 */

	/**
	 * Fully qualified table name for this site's prefix.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'vegax_abandoned';
	}

	/**
	 * Create or upgrade the table when the plugin was updated without deactivation.
	 *
	 * @return void
	 */
	public static function maybe_install() {
		if ( self::DB_VERSION === (string) get_option( self::DB_OPTION, '' ) ) {
			return;
		}
		self::install();
	}

	/**
	 * Create the table.
	 *
	 * @return void
	 */
	public static function install() {
		global $wpdb;
		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}
		$table   = self::table();
		$collate = $wpdb->get_charset_collate();
		$sql     = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			email varchar(190) NOT NULL,
			first_name varchar(190) NOT NULL DEFAULT '',
			cart_hash char(64) NOT NULL DEFAULT '',
			cart_contents longtext NULL,
			cart_total decimal(18,6) NOT NULL DEFAULT 0,
			currency varchar(10) NOT NULL DEFAULT '',
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			session_key varchar(64) NOT NULL DEFAULT '',
			marketing_consent tinyint(3) unsigned NOT NULL DEFAULT 0,
			unsubscribe_token char(64) NOT NULL DEFAULT '',
			created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			updated_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			recovered_at datetime NULL DEFAULT NULL,
			unsubscribed_at datetime NULL DEFAULT NULL,
			clicked_at datetime NULL DEFAULT NULL,
			reminders_sent tinyint(3) unsigned NOT NULL DEFAULT 0,
			attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
			last_reminder_at datetime NULL DEFAULT NULL,
			last_error varchar(190) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			UNIQUE KEY email_cart (email,cart_hash),
			UNIQUE KEY unsubscribe_token (unsubscribe_token),
			KEY created_at (created_at),
			KEY recovered_at (recovered_at)
		) {$collate};";
		dbDelta( $sql );
		update_option( self::DB_OPTION, self::DB_VERSION, false );
	}

	/**
	 * Drop the table (uninstall).
	 *
	 * @return void
	 */
	public static function drop_table() {
		global $wpdb;
		$table = self::table(); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name is $wpdb->prefix + a fixed suffix, never user input.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange -- table name is built from $wpdb->prefix.
		$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
		delete_option( self::DB_OPTION );
	}

	/*
	 * -------------------------------------------------------------------------
	 * Settings helpers (all overridable per store in wp-admin)
	 * -------------------------------------------------------------------------
	 */

	/**
	 * Is the feature switched on for this store?
	 *
	 * @return bool
	 */
	public static function enabled() {
		return 1 === (int) Vegax_AIS_Settings::get( 'ac_enabled', 0 );
	}

	/**
	 * The reminder ladder in hours, ascending, clamped and de-duplicated.
	 *
	 * @return int[]
	 */
	public static function steps() {
		$raw   = (string) Vegax_AIS_Settings::get( 'ac_steps', '1,24,48' );
		$parts = preg_split( '/[^0-9]+/', $raw, -1, PREG_SPLIT_NO_EMPTY );
		$out   = array();
		foreach ( (array) $parts as $part ) {
			$hours = (int) $part;
			if ( $hours >= 1 && $hours <= 720 && ! in_array( $hours, $out, true ) ) {
				$out[] = $hours;
			}
		}
		sort( $out );
		if ( count( $out ) > self::MAX_STEPS ) {
			$out = array_slice( $out, 0, self::MAX_STEPS );
		}
		if ( empty( $out ) ) {
			$out = array( 1, 24, 48 );
		}
		return $out;
	}

	/**
	 * Maximum mails per clock hour for this store.
	 *
	 * @return int
	 */
	public static function max_per_hour() {
		$max = (int) Vegax_AIS_Settings::get( 'ac_max_per_hour', 25 );
		if ( $max < 1 ) {
			$max = 1;
		}
		return min( $max, self::MAX_PER_HOUR );
	}

	/**
	 * Days after which an abandoned cart is no longer worth a reminder.
	 *
	 * @return int
	 */
	public static function expire_days() {
		$days = (int) Vegax_AIS_Settings::get( 'ac_expire_days', 14 );
		return ( $days >= 1 && $days <= 90 ) ? $days : 14;
	}

	/**
	 * Days after which a finished cart row is deleted.
	 *
	 * @return int
	 */
	public static function retention_days() {
		$days = (int) Vegax_AIS_Settings::get( 'ac_delete_days', 90 );
		return ( $days >= 7 && $days <= 365 ) ? $days : 90;
	}

	/*
	 * -------------------------------------------------------------------------
	 * Capture
	 * -------------------------------------------------------------------------
	 */

	/**
	 * Classic checkout: WooCommerce posts the checkout fields on every refresh of the
	 * order-review panel, which is the earliest moment we can see an e-mail address.
	 *
	 * @param string $post_data URL-encoded checkout form data.
	 * @return void
	 */
	public static function capture_from_order_review( $post_data ) {
		if ( ! self::enabled() ) {
			return;
		}
		$fields = array();
		if ( is_string( $post_data ) ) {
			wp_parse_str( $post_data, $fields );
		}
		$email  = isset( $fields['billing_email'] ) ? $fields['billing_email'] : '';
		$first  = isset( $fields['billing_first_name'] ) ? $fields['billing_first_name'] : '';
		$opt_in = ! empty( $fields['vegax_marketing_consent'] ) || ! empty( $fields['buyer_accepts_marketing'] );
		self::capture( $email, $first, $opt_in );
	}

	/**
	 * Classic checkout: the submitted checkout form, validated by WooCommerce.
	 *
	 * @param array    $data   Posted checkout data.
	 * @param WP_Error $errors Validation errors (unused).
	 * @return void
	 */
	public static function capture_from_validation( $data, $errors = null ) {
		unset( $errors );
		if ( ! self::enabled() ) {
			return;
		}
		$email  = isset( $data['billing_email'] ) ? (string) $data['billing_email'] : '';
		$first  = isset( $data['billing_first_name'] ) ? (string) $data['billing_first_name'] : '';
		$opt_in = false;
		if ( WC()->session ) {
			$opt_in = (bool) WC()->session->get( 'vegax_marketing_consent' );
		}
		self::capture( $email, $first, $opt_in );
	}

	/**
	 * Block checkout (Store API): the customer object carries the billing e-mail.
	 *
	 * @param WC_Customer $customer Customer being updated.
	 * @param mixed       $request  Store API request (unused).
	 * @return void
	 */
	public static function capture_from_store_api( $customer, $request = null ) {
		unset( $request );
		if ( ! self::enabled() || ! is_object( $customer ) || ! method_exists( $customer, 'get_billing_email' ) ) {
			return;
		}
		$opt_in = false;
		if ( method_exists( $customer, 'get_meta' ) ) {
			$flag   = (string) $customer->get_meta( 'vegax_marketing_consent' );
			$opt_in = in_array( $flag, array( '1', 'yes', 'true' ), true );
		}
		self::capture(
			(string) $customer->get_billing_email(),
			(string) $customer->get_billing_first_name(),
			$opt_in
		);
	}

	/**
	 * Classic checkout: the order is being created from the shopper's cart.
	 *
	 * We store the cart here (a failed payment then still leaves something to recover) and
	 * the thankyou / processing hooks close it again when the order really went through.
	 *
	 * @param WC_Order $order Order being created.
	 * @param array    $data  Posted checkout data.
	 * @return void
	 */
	public static function capture_from_order( $order, $data = array() ) {
		unset( $data );
		if ( ! self::enabled() || ! is_object( $order ) || ! method_exists( $order, 'get_billing_email' ) ) {
			return;
		}
		self::capture( (string) $order->get_billing_email(), (string) $order->get_billing_first_name(), false );
	}

	/**
	 * Store one cart snapshot for an e-mail address.
	 *
	 * Dedupe rule: one row per (e-mail, cart hash). A newer, different cart for the same
	 * shopper closes the older open rows, so nobody receives two reminder ladders at once.
	 *
	 * @param string $email      E-mail as typed by the shopper.
	 * @param string $first_name Billing first name.
	 * @param bool   $opt_in     Whether the shopper opted in to marketing mail.
	 * @return int Row id, or 0 when nothing was stored.
	 */
	public static function capture( $email, $first_name = '', $opt_in = false ) {
		global $wpdb;

		// Belt and braces: the hooks already check this, but a direct caller (a theme, a
		// custom checkout, a future integration) must not be able to store shopper data
		// while the merchant has the feature switched off.
		if ( ! self::enabled() ) {
			return 0;
		}

		$email = strtolower( trim( (string) $email ) );
		if ( '' === $email || ! is_email( $email ) ) {
			return 0;
		}
		if ( ! function_exists( 'WC' ) || ! WC()->cart || WC()->cart->is_empty() ) {
			return 0;
		}

		$snapshot = self::cart_snapshot();
		if ( empty( $snapshot['items'] ) ) {
			return 0;
		}

		$table = self::table(); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name is $wpdb->prefix + a fixed suffix, never user input.
		$now   = gmdate( 'Y-m-d H:i:s' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is $wpdb->prefix + constant.
		$existing = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE email = %s AND cart_hash = %s LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$email,
				$snapshot['hash']
			)
		);

		$user_id   = get_current_user_id();
		$consent   = $opt_in ? 1 : 0;
		if ( ! $consent && $user_id ) {
			// Honour a marketing opt-in the customer already recorded on the account.
			$flag    = strtolower( (string) get_user_meta( $user_id, 'buyer_accepts_marketing', true ) );
			$consent = in_array( $flag, array( '1', 'yes', 'true' ), true ) ? 1 : 0;
		}
		$first_name = sanitize_text_field( (string) $first_name );
		if ( '' === $first_name && $user_id ) {
			$first_name = (string) get_user_meta( $user_id, 'billing_first_name', true );
		}

		if ( $existing ) {
			// Same cart came back: refresh it, keep the ladder where it is (never re-spam a step).
			$wpdb->update(
				$table,
				array(
					'cart_contents'     => wp_json_encode( $snapshot['items'] ),
					'cart_total'        => $snapshot['total'],
					'currency'          => $snapshot['currency'],
					'first_name'        => $first_name,
					'marketing_consent' => $consent,
					'updated_at'        => $now,
					'user_id'           => $user_id,
				),
				array( 'id' => (int) $existing->id ),
				array( '%s', '%f', '%s', '%s', '%d', '%s', '%d' ),
				array( '%d' )
			);
			return (int) $existing->id;
		}

		// A different cart for the same shopper: the newest cart wins. The older row is
		// retired (not marked recovered — it was not bought), so the recovery statistics
		// keep meaning "this shopper actually ordered".
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET reminders_sent = %d, last_error = %s, updated_at = %s WHERE email = %s AND recovered_at IS NULL AND unsubscribed_at IS NULL", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				count( self::steps() ),
				'superseded',
				$now,
				$email
			)
		);

		$token = self::new_token();
		$ok    = $wpdb->insert(
			$table,
			array(
				'email'             => $email,
				'first_name'        => $first_name,
				'cart_hash'         => $snapshot['hash'],
				'cart_contents'     => wp_json_encode( $snapshot['items'] ),
				'cart_total'        => $snapshot['total'],
				'currency'          => $snapshot['currency'],
				'user_id'           => $user_id,
				'session_key'       => ( WC()->session && method_exists( WC()->session, 'get_customer_id' ) ) ? substr( (string) WC()->session->get_customer_id(), 0, 64 ) : '',
				'marketing_consent' => $consent,
				'unsubscribe_token' => $token,
				'created_at'        => $now,
				'updated_at'        => $now,
				'reminders_sent'    => 0,
				'attempts'          => 0,
			),
			array( '%s', '%s', '%s', '%s', '%f', '%s', '%d', '%s', '%d', '%s', '%s', '%s', '%d', '%d' )
		);

		return $ok ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Minimal, JSON-safe snapshot of the current cart.
	 *
	 * Capped at 50 lines so one pathological cart cannot bloat the table.
	 *
	 * @return array{hash:string,items:array,total:float,currency:string}
	 */
	protected static function cart_snapshot() {
		$items  = array();
		$finger = array();
		$count  = 0;

		foreach ( (array) WC()->cart->get_cart() as $key => $line ) {
			++$count;
			if ( $count > 50 ) {
				break;
			}
			$product_id   = isset( $line['product_id'] ) ? (int) $line['product_id'] : 0;
			$variation_id = isset( $line['variation_id'] ) ? (int) $line['variation_id'] : 0;
			$quantity     = isset( $line['quantity'] ) ? (int) $line['quantity'] : 1;
			$product      = isset( $line['data'] ) && is_object( $line['data'] ) ? $line['data'] : null;
			$name         = $product && method_exists( $product, 'get_name' ) ? $product->get_name() : '';
			$line_total   = isset( $line['line_total'] ) ? (float) $line['line_total'] : 0.0;

			$items[] = array(
				'product_id'       => $product_id,
				'variation_id'     => $variation_id,
				'quantity'         => max( 1, $quantity ),
				'name'             => substr( wp_strip_all_tags( (string) $name ), 0, 190 ),
				'line_total'       => $line_total,
				'variation'        => isset( $line['variation'] ) && is_array( $line['variation'] ) ? array_map( 'strval', $line['variation'] ) : array(),
				'variation_id_key' => is_string( $key ) ? substr( $key, 0, 64 ) : '',
			);

			$finger[] = $product_id . ':' . $variation_id . ':' . max( 1, $quantity );
		}

		sort( $finger );

		return array(
			'hash'     => hash( 'sha256', implode( '|', $finger ) ),
			'items'    => $items,
			'total'    => (float) WC()->cart->get_total( 'edit' ),
			'currency' => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '',
		);
	}

	/*
	 * -------------------------------------------------------------------------
	 * Recovery detection
	 * -------------------------------------------------------------------------
	 */

	/**
	 * Order id → close the shopper's open reminders.
	 *
	 * @param int $order_id Order id.
	 * @return void
	 */
	public static function mark_recovered_by_order( $order_id ) {
		if ( ! function_exists( 'wc_get_order' ) ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		self::mark_recovered( (string) $order->get_billing_email() );
	}

	/**
	 * Block checkout: the order exists, close the reminders for its billing e-mail.
	 *
	 * @param WC_Order $order   Order.
	 * @param mixed    $request Store API request (unused).
	 * @return void
	 */
	public static function mark_recovered_from_store_api( $order, $request = null ) {
		unset( $request );
		if ( is_object( $order ) && method_exists( $order, 'get_billing_email' ) ) {
			self::mark_recovered( (string) $order->get_billing_email() );
		}
	}

	/**
	 * Mark every open cart of this e-mail as recovered.
	 *
	 * @param string $email Customer e-mail.
	 * @return int Rows touched.
	 */
	public static function mark_recovered( $email ) {
		global $wpdb;
		$email = strtolower( trim( (string) $email ) );
		if ( '' === $email || ! is_email( $email ) ) {
			return 0;
		}
		$table = self::table(); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name is $wpdb->prefix + a fixed suffix, never user input.
		$now   = gmdate( 'Y-m-d H:i:s' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET recovered_at = %s, updated_at = %s WHERE email = %s AND recovered_at IS NULL", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$now,
				$now,
				$email
			)
		);
		return (int) $rows;
	}

	/*
	 * -------------------------------------------------------------------------
	 * The reminder ladder
	 * -------------------------------------------------------------------------
	 */

	/**
	 * Hourly job: find due carts and ask the Vegax service to send the next reminder.
	 *
	 * Returns a small report so the admin screen can show what the last run did.
	 *
	 * @return array{sent:int,failed:int,skipped:int,scanned:int}
	 */
	public static function run() {
		global $wpdb;

		$report = array(
			'sent'    => 0,
			'failed'  => 0,
			'skipped' => 0,
			'scanned' => 0,
		);

		if ( ! self::enabled() ) {
			return $report;
		}

		$table  = self::table(); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name is $wpdb->prefix + a fixed suffix, never user input.
		$steps  = self::steps();
		$max    = self::max_per_hour();
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( self::expire_days() * DAY_IN_SECONDS ) );

		// Candidates: open, not expired, ladder not finished. The exact age test is per row
		// in PHP because each rung has its own hour offset.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table}
				 WHERE recovered_at IS NULL
				   AND unsubscribed_at IS NULL
				   AND reminders_sent < %d
				   AND created_at >= %s
				 ORDER BY created_at ASC
				 LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				count( $steps ),
				$cutoff,
				self::MAX_ROWS_PER_RUN
			)
		);

		foreach ( (array) $rows as $row ) {
			++$report['scanned'];

			if ( self::hourly_budget_spent( $max ) ) {
				++$report['skipped'];
				continue;
			}

			$index = (int) $row->reminders_sent;
			if ( ! isset( $steps[ $index ] ) ) {
				continue;
			}
			$hours = (int) $steps[ $index ];
			$age   = time() - strtotime( $row->created_at . ' UTC' );
			if ( $age < $hours * HOUR_IN_SECONDS ) {
				continue;
			}

			$result = self::send_reminder( $row, $index, $hours );
			if ( 'sent' === $result ) {
				++$report['sent'];
			} elseif ( 'failed' === $result ) {
				++$report['failed'];
			} else {
				++$report['skipped'];
			}
		}

		self::cleanup();
		Vegax_AIS_Settings::set_status(
			array(
				'ac_last_run'     => time(),
				'ac_last_report'  => $report,
			)
		);

		return $report;
	}

	/**
	 * Has this store used up its mail budget for the current clock hour?
	 *
	 * @param int $max Maximum mails per hour.
	 * @return bool
	 */
	protected static function hourly_budget_spent( $max ) {
		$key   = 'vegax_ais_ac_' . gmdate( 'YmdH' );
		$count = (int) get_transient( $key );
		return $count >= $max;
	}

	/**
	 * Count one sent mail against the hourly budget.
	 *
	 * @return void
	 */
	protected static function spend_hourly_budget() {
		$key   = 'vegax_ais_ac_' . gmdate( 'YmdH' );
		$count = (int) get_transient( $key );
		set_transient( $key, $count + 1, 2 * HOUR_IN_SECONDS );
	}

	/**
	 * Send one rung of the ladder.
	 *
	 * @param object $row   Cart row.
	 * @param int    $index Zero-based rung.
	 * @param int    $hours Rung offset in hours.
	 * @return string 'sent' | 'failed' | 'skipped'
	 */
	protected static function send_reminder( $row, $index, $hours ) {
		global $wpdb;

		// Consent, checked again here so a shopper who unsubscribed seconds ago is honoured.
		if ( ! empty( $row->unsubscribed_at ) || ! empty( $row->recovered_at ) ) {
			return 'skipped';
		}
		if ( 1 === (int) Vegax_AIS_Settings::get( 'ac_require_opt_in', 0 ) && 1 !== (int) $row->marketing_consent ) {
			// Write the reason once; re-writing it every hour would be an update per row
			// per run for a condition that cannot change on its own.
			if ( 'no_marketing_consent' !== (string) $row->last_error ) {
				self::record_skip( $row, 'no_marketing_consent' );
			}
			return 'skipped';
		}

		$message = self::compose( $row, $index, $hours );

		$sent = self::send_via_service( $row, $message, $index, $hours );
		if ( is_wp_error( $sent ) && 1 === (int) Vegax_AIS_Settings::get( 'ac_wp_mail_fallback', 0 ) ) {
			// Explicit opt-in only: the store asked for a local fallback when the service
			// cannot be reached, so a reminder is never silently lost.
			$sent = self::send_via_wp_mail( $row, $message );
		}

		$table = self::table(); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name is $wpdb->prefix + a fixed suffix, never user input.
		$now   = gmdate( 'Y-m-d H:i:s' );

		if ( is_wp_error( $sent ) ) {
			$attempts = (int) $row->attempts + 1;
			$skip     = $attempts >= self::MAX_ATTEMPTS;
			$wpdb->update(
				$table,
				array(
					'attempts'      => $attempts,
					'last_error'    => substr( $sent->get_error_code() . ': ' . $sent->get_error_message(), 0, 190 ),
					'updated_at'    => $now,
					// After the third failure we move past this rung instead of retrying for ever.
					'reminders_sent' => $skip ? $index + 1 : $index,
				),
				array( 'id' => (int) $row->id ),
				array( '%d', '%s', '%s', '%d' ),
				array( '%d' )
			);
			return 'failed';
		}

		$wpdb->update(
			$table,
			array(
				'reminders_sent'   => $index + 1,
				'attempts'         => 0,
				'last_reminder_at' => $now,
				'updated_at'       => $now,
				'last_error'       => '',
			),
			array( 'id' => (int) $row->id ),
			array( '%d', '%d', '%s', '%s', '%s' ),
			array( '%d' )
		);
		self::spend_hourly_budget();

		return 'sent';
	}

	/**
	 * Remember why a row was skipped without marking it failed.
	 *
	 * @param object $row    Cart row.
	 * @param string $reason Short machine reason.
	 * @return void
	 */
	protected static function record_skip( $row, $reason ) {
		global $wpdb;
		$table = self::table(); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name is $wpdb->prefix + a fixed suffix, never user input.
		$wpdb->update(
			$table,
			array(
				'last_error' => substr( (string) $reason, 0, 190 ),
				'updated_at' => gmdate( 'Y-m-d H:i:s' ),
			),
			array( 'id' => (int) $row->id ),
			array( '%s', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Ask the Vegax service to send the mail.
	 *
	 * The service does the actual sending (deliverability, retries, provider rotation), so
	 * the store needs no SMTP credentials and its web server never sends bulk mail.
	 *
	 * @param object $row     Cart row.
	 * @param array  $message Composed message.
	 * @param int    $index   Rung index.
	 * @param int    $hours   Rung offset.
	 * @return array|WP_Error
	 */
	protected static function send_via_service( $row, array $message, $index, $hours ) {
		$items = json_decode( (string) $row->cart_contents, true );
		$items = is_array( $items ) ? $items : array();

		$payload = array(
			'store'          => Vegax_AIS_Settings::store_id(),
			'ts'             => time(),
			'event'          => 'abandoned_cart',
			'cart_id'        => (int) $row->id,
			'to'             => (string) $row->email,
			'first_name'     => (string) $row->first_name,
			'currency'       => (string) $row->currency,
			'cart_total'     => (float) $row->cart_total,
			'item_count'     => count( $items ),
			'items'          => $items,
			'step'           => array(
				'index' => (int) $index + 1,
				'hours' => (int) $hours,
			),
			'subject'        => $message['subject'],
			'body_text'      => $message['text'],
			'body_html'      => $message['html'],
			'recovery_url'   => $message['recovery_url'],
			'unsubscribe_url' => $message['unsubscribe_url'],
			'store'          => (string) wp_parse_url( home_url(), PHP_URL_HOST ),
			'site_name'      => get_bloginfo( 'name' ),
			'site_url'       => home_url(),
			'locale'         => get_locale(),
			'plugin_version' => VEGAX_AIS_VERSION,
		);

		/**
		 * Filter the abandoned-cart payload before it is signed and sent to Vegax.
		 *
		 * @param array  $payload Payload.
		 * @param object $row     Cart row.
		 */
		$payload = (array) apply_filters( 'vegax_ais_abandoned_payload', $payload, $row );

		$out = Vegax_AIS_Cloud::post( '/api/woo/abandoned-cart', $payload );
		if ( is_wp_error( $out ) ) {
			return $out;
		}
		if ( isset( $out['ok'] ) && ! $out['ok'] ) {
			return new WP_Error( 'vegax_ac_rejected', (string) ( $out['detail'] ?? 'rejected' ) );
		}
		return $out;
	}

	/**
	 * Local fallback, only when the merchant ticked the box.
	 *
	 * @param object $row     Cart row.
	 * @param array  $message Composed message.
	 * @return true|WP_Error
	 */
	protected static function send_via_wp_mail( $row, array $message ) {
		$headers = array( 'Content-Type: text/html; charset=UTF-8' );
		$from    = (string) get_option( 'woocommerce_email_from_address', '' );
		if ( $from && is_email( $from ) ) {
			$headers[] = 'From: ' . wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ) . ' <' . $from . '>';
		}
		$ok = wp_mail( (string) $row->email, $message['subject'], $message['html'], $headers );
		if ( ! $ok ) {
			return new WP_Error( 'vegax_ac_wp_mail', __( 'wp_mail() refused the message.', 'vegax-support' ) );
		}
		return true;
	}

	/*
	 * -------------------------------------------------------------------------
	 * Message composition
	 * -------------------------------------------------------------------------
	 */

	/**
	 * Build the subject, plain body, HTML body and the two links.
	 *
	 * @param object $row   Cart row.
	 * @param int    $index Rung index.
	 * @param int    $hours Rung offset.
	 * @return array{subject:string,text:string,html:string,recovery_url:string,unsubscribe_url:string}
	 */
	public static function compose( $row, $index, $hours ) {
		unset( $index, $hours );

		$items   = json_decode( (string) $row->cart_contents, true );
		$items   = is_array( $items ) ? $items : array();
		$store   = (string) get_bloginfo( 'name' );
		$total   = html_entity_decode( wp_strip_all_tags( wc_price( (float) $row->cart_total, array( 'currency' => (string) $row->currency ) ) ), ENT_QUOTES, 'UTF-8' );
		$count   = count( $items );
		$first   = trim( (string) $row->first_name );
		$token   = (string) $row->unsubscribe_token;

		$recovery    = self::recovery_url( $token );
		$unsubscribe = self::unsubscribe_url( $token );

		$template = (string) Vegax_AIS_Settings::get( 'ac_subject', '' );
		if ( '' === trim( $template ) ) {
			$template = __( 'You left something in your cart at {store}', 'vegax-support' );
		}
		$subject = str_replace(
			array( '{store}', '{first_name}', '{cart_total}', '{item_count}' ),
			array( $store, $first, $total, (string) $count ),
			$template
		);

		$greeting = '' !== $first
			/* translators: %s: customer first name. */
			? sprintf( __( 'Hi %s,', 'vegax-support' ), $first )
			: __( 'Hi there,', 'vegax-support' );

		$lines = array( $greeting, '' );
		$lines[] = sprintf(
			/* translators: 1: number of items, 2: store name. */
			_n( 'You left %1$d item in your cart at %2$s.', 'You left %1$d items in your cart at %2$s.', $count, 'vegax-support' ),
			$count,
			$store
		);
		$lines[] = '';

		$rows_html = '';
		foreach ( $items as $item ) {
			$qty   = isset( $item['quantity'] ) ? (int) $item['quantity'] : 1;
			$name  = isset( $item['name'] ) ? (string) $item['name'] : '';
			$price = isset( $item['line_total'] ) ? (float) $item['line_total'] : 0.0;
			$lines[] = '• ' . $qty . ' × ' . $name . ' — ' . html_entity_decode( wp_strip_all_tags( wc_price( $price, array( 'currency' => (string) $row->currency ) ) ), ENT_QUOTES, 'UTF-8' );

			$rows_html .= '<tr><td style="padding:4px 12px 4px 0">' . esc_html( (string) $qty ) . ' × ' . esc_html( $name ) . '</td>'
				. '<td style="padding:4px 0;text-align:right">' . wp_kses_post( wc_price( $price, array( 'currency' => (string) $row->currency ) ) ) . '</td></tr>';
		}

		$lines[] = '';
		/* translators: %s: cart total. */
		$lines[] = sprintf( __( 'Cart total: %s', 'vegax-support' ), $total );
		$lines[] = '';
		$lines[] = __( 'Pick up where you left off:', 'vegax-support' );
		$lines[] = $recovery;
		$lines[] = '';
		$lines[] = sprintf(
			/* translators: %s: store name. */
			__( 'You are receiving this one-off reminder because a checkout was started at %s.', 'vegax-support' ),
			$store
		);
		$lines[] = __( 'Stop these reminders:', 'vegax-support' ) . ' ' . $unsubscribe;

		$html = '<div style="font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.55;color:#222;max-width:560px">'
			. '<p>' . esc_html( $greeting ) . '</p>'
			. '<p>' . esc_html(
				sprintf(
					/* translators: 1: number of items, 2: store name. */
					_n( 'You left %1$d item in your cart at %2$s.', 'You left %1$d items in your cart at %2$s.', $count, 'vegax-support' ),
					$count,
					$store
				)
			) . '</p>'
			. '<table style="border-collapse:collapse;margin:12px 0">' . $rows_html
			. '<tr><td style="padding-top:8px;font-weight:bold">' . esc_html__( 'Total', 'vegax-support' ) . '</td>'
			. '<td style="padding-top:8px;text-align:right;font-weight:bold">' . wp_kses_post( wc_price( (float) $row->cart_total, array( 'currency' => (string) $row->currency ) ) ) . '</td></tr>'
			. '</table>'
			. '<p><a href="' . esc_url( $recovery ) . '" style="display:inline-block;background:#07A87F;color:#fff;padding:11px 20px;border-radius:6px;text-decoration:none">'
			. esc_html__( 'Return to my cart', 'vegax-support' ) . '</a></p>'
			. '<p style="font-size:12px;color:#666">'
			. esc_html(
				sprintf(
					/* translators: %s: store name. */
					__( 'You are receiving this one-off reminder because a checkout was started at %s.', 'vegax-support' ),
					$store
				)
			)
			. '<br /><a href="' . esc_url( $unsubscribe ) . '" style="color:#666">' . esc_html__( 'Stop these reminders', 'vegax-support' ) . '</a></p>'
			. '</div>';

		return array(
			'subject'         => $subject,
			'text'            => implode( "\n", $lines ),
			'html'            => $html,
			'recovery_url'    => $recovery,
			'unsubscribe_url' => $unsubscribe,
		);
	}

	/*
	 * -------------------------------------------------------------------------
	 * Links
	 * -------------------------------------------------------------------------
	 */

	/**
	 * A fresh, unguessable token.
	 *
	 * @return string 64 hex characters.
	 */
	protected static function new_token() {
		return bin2hex( random_bytes( 32 ) );
	}

	/**
	 * Public recovery URL for a token.
	 *
	 * @param string $token Token.
	 * @return string
	 */
	public static function recovery_url( $token ) {
		return add_query_arg( 'vegax_recover', rawurlencode( (string) $token ), home_url( '/' ) );
	}

	/**
	 * Public unsubscribe URL for a token.
	 *
	 * @param string $token Token.
	 * @return string
	 */
	public static function unsubscribe_url( $token ) {
		return add_query_arg( 'token', rawurlencode( (string) $token ), rest_url( 'vegax/v1/unsubscribe' ) );
	}

	/**
	 * Is this a well-formed token?
	 *
	 * @param string $token Candidate.
	 * @return bool
	 */
	protected static function is_token( $token ) {
		return is_string( $token ) && 1 === preg_match( '/^[a-f0-9]{64}$/', $token );
	}

	/**
	 * Find one row by token, ignoring rows older than the token lifetime.
	 *
	 * @param string $token Token.
	 * @return object|null
	 */
	protected static function row_by_token( $token ) {
		global $wpdb;
		if ( ! self::is_token( $token ) ) {
			return null;
		}
		$table  = self::table(); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name is $wpdb->prefix + a fixed suffix, never user input.
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( self::TOKEN_TTL_DAYS * DAY_IN_SECONDS ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE unsubscribe_token = %s AND created_at >= %s LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$token,
				$cutoff
			)
		);
		return $row ? $row : null;
	}

	/**
	 * Restore a cart from a recovery link, then send the shopper to checkout.
	 *
	 * @return void
	 */
	public static function maybe_restore_cart() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- storefront recovery flag from the customer's own e-mailed link; no privilege, no nonce can exist for an anonymous shopper.
		if ( is_admin() || wp_doing_ajax() || ! isset( $_GET['vegax_recover'] ) ) {
			return;
		}
		$token = sanitize_text_field( wp_unslash( $_GET['vegax_recover'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- token is the credential; validated below.
		if ( ! self::is_token( $token ) ) {
			return;
		}
		$row = self::row_by_token( $token );
		if ( ! $row ) {
			return;
		}
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return;
		}

		$added = self::restore_cart( $row );
		if ( 0 === $added ) {
			// Không nạp được món nào (hết hàng/ngừng bán) → về trang chủ, KHÔNG báo "đã khôi phục".
			return;
		}

		self::mark_clicked( (int) $row->id );

		/*
		 * Hướng B (chốt 19/10/2026) — TRANG TRUNG GIAN thay cho wp_safe_redirect().
		 * Đo thật: redirect + exit làm cookie giỏ có nhưng checkout vẫn RỖNG, vì request
		 * kết thúc trước khi WooCommerce ghi phiên. Ở đây ta:
		 *   1) ép Woo đặt cookie phiên cho khách vãng lai,
		 *   2) ghi thẳng giỏ vào session rồi save_data(),
		 *   3) trả HTML có meta refresh + JS location.replace để trình duyệt tự sang checkout.
		 * Trang trung gian chạy trọn vẹn ⇒ phiên được lưu ⇒ giỏ còn khi tới checkout.
		 */
		if ( WC()->session ) {
			if ( method_exists( WC()->session, 'set_customer_session_cookie' ) ) {
				WC()->session->set_customer_session_cookie( true );
			}
			WC()->session->set( 'cart', WC()->cart->get_cart_for_session() );
			WC()->session->set( 'cart_totals', null );
			if ( method_exists( WC()->session, 'save_data' ) ) {
				WC()->session->save_data();
			}
		}
		if ( WC()->cart ) {
			WC()->cart->calculate_totals();
		}
		if ( WC()->customer && method_exists( WC()->customer, 'save' ) ) {
			WC()->customer->save();
		}

		$go = add_query_arg( 'vegax_restored', '1', wc_get_checkout_url() );
		nocache_headers();
		status_header( 200 );
		echo '<!doctype html><html lang="en"><head><meta charset="utf-8">'
			. '<meta name="robots" content="noindex,nofollow">'
			. '<meta http-equiv="refresh" content="0;url=' . esc_url( $go ) . '">'
			. '<title>Restoring your cart</title></head><body>'
			. '<p><a href="' . esc_url( $go ) . '">Continue to checkout</a></p>'
			. '<script>window.location.replace(' . wp_json_encode( $go ) . ');</script>'
			. '</body></html>';
		exit;
	}

	/**
	 * Put a stored cart back into the live WooCommerce cart.
	 *
	 * Products that were deleted, are no longer purchasable or are out of stock are skipped
	 * rather than failing the whole link, so a shopper still gets the rest of their cart.
	 *
	 * @param object $row Cart row.
	 * @return int Number of lines added.
	 */
	public static function restore_cart( $row ) {
		if ( ! function_exists( 'WC' ) || ! WC()->cart || ! is_object( $row ) ) {
			return 0;
		}
		$items = json_decode( (string) $row->cart_contents, true );
		if ( ! is_array( $items ) || empty( $items ) ) {
			return 0;
		}

		WC()->cart->empty_cart();
		$added = 0;
		foreach ( $items as $item ) {
			$product_id   = isset( $item['product_id'] ) ? (int) $item['product_id'] : 0;
			$variation_id = isset( $item['variation_id'] ) ? (int) $item['variation_id'] : 0;
			$quantity     = isset( $item['quantity'] ) ? max( 1, (int) $item['quantity'] ) : 1;
			$variation    = isset( $item['variation'] ) && is_array( $item['variation'] ) ? $item['variation'] : array();
			if ( $product_id <= 0 ) {
				continue;
			}
			$product = wc_get_product( $variation_id > 0 ? $variation_id : $product_id );
			if ( ! $product || ! $product->is_purchasable() || ! $product->is_in_stock() ) {
				continue;
			}
			if ( WC()->cart->add_to_cart( $product_id, $quantity, $variation_id, $variation ) ) {
				++$added;
			}
		}

		if ( 0 === $added ) {
			return 0;
		}

		// Pre-fill the checkout with the address the cart belongs to. The token proves the
		// shopper controls the mailbox the link was sent to.
		if ( WC()->customer && is_email( (string) $row->email ) ) {
			WC()->customer->set_billing_email( (string) $row->email );
			if ( '' !== (string) $row->first_name ) {
				WC()->customer->set_billing_first_name( (string) $row->first_name );
			}
			WC()->customer->save();
		}

		WC()->cart->calculate_totals();
		return $added;
	}

	/**
	 * Remember that the recovery link was used (kept apart from "recovered", which means paid).
	 *
	 * @param int $id Row id.
	 * @return void
	 */
	protected static function mark_clicked( $id ) {
		global $wpdb;
		$table = self::table(); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name is $wpdb->prefix + a fixed suffix, never user input.
		$wpdb->update(
			$table,
			array(
				'clicked_at' => gmdate( 'Y-m-d H:i:s' ),
				'updated_at' => gmdate( 'Y-m-d H:i:s' ),
			),
			array( 'id' => (int) $id ),
			array( '%s', '%s' ),
			array( '%d' )
		);
	}

	/*
	 * -------------------------------------------------------------------------
	 * Unsubscribe
	 * -------------------------------------------------------------------------
	 */

	/**
	 * Register the public unsubscribe route.
	 *
	 * @return void
	 */
	public static function register_routes() {
		register_rest_route(
			'vegax/v1',
			'/unsubscribe',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'unsubscribe' ),
				// Public by design: the token in the link is the credential and grants nothing
				// but the right to stop mail to that one address. Every other route stays
				// signature protected.
				'permission_callback' => '__return_true',
				'args'                => array(
					'token' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);
	}

	/**
	 * Stop every reminder for the cart behind a token.
	 *
	 * Split out of the route so the behaviour can be verified without rendering a page.
	 * Idempotent: a second click says the same thing and writes nothing new.
	 *
	 * @param string $token Raw token from the link.
	 * @return array{status:int,title:string,body:string}
	 */
	public static function unsubscribe_by_token( $token ) {
		global $wpdb;

		$row   = self::row_by_token( (string) $token );
		$store = (string) get_bloginfo( 'name' );

		if ( ! $row ) {
			return array(
				'status' => 404,
				'title'  => __( 'Link expired', 'vegax-support' ),
				'body'   => sprintf(
					/* translators: %s: store name. */
					__( 'This link is no longer valid. If you still receive reminders from %s, reply to that e-mail and ask to be removed.', 'vegax-support' ),
					$store
				),
			);
		}

		if ( empty( $row->unsubscribed_at ) ) {
			$table = self::table(); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name is $wpdb->prefix + a fixed suffix, never user input.
			$now   = gmdate( 'Y-m-d H:i:s' );
			$wpdb->update(
				$table,
				array(
					'unsubscribed_at' => $now,
					'updated_at'      => $now,
				),
				array( 'id' => (int) $row->id ),
				array( '%s', '%s' ),
				array( '%d' )
			);
		}

		return array(
			'status' => 200,
			'title'  => __( 'Reminders stopped', 'vegax-support' ),
			'body'   => sprintf(
				/* translators: %s: store name. */
				__( 'You will not receive any more cart reminders from %s. Your cart itself is unchanged.', 'vegax-support' ),
				$store
			),
		);
	}

	/**
	 * Handle GET /wp-json/vegax/v1/unsubscribe?token=…
	 *
	 * Renders a small HTML page (a shopper clicks this from a mail, not an API client) and
	 * never echoes the token back.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return void
	 */
	public static function unsubscribe( $request ) {
		$result = self::unsubscribe_by_token( (string) $request->get_param( 'token' ) );
		$title  = $result['title'];
		$body   = $result['body'];
		$code   = $result['status'];
		$store  = (string) get_bloginfo( 'name' );

		$html = '<!DOCTYPE html><html lang="' . esc_attr( get_bloginfo( 'language' ) ) . '"><head><meta charset="utf-8" />'
			. '<meta name="viewport" content="width=device-width,initial-scale=1" />'
			. '<meta name="robots" content="noindex,nofollow" />'
			. '<title>' . esc_html( $title ) . '</title></head>'
			. '<body style="font-family:Arial,Helvetica,sans-serif;background:#f6f7f7;margin:0;padding:48px 16px">'
			. '<div style="max-width:520px;margin:0 auto;background:#fff;border-radius:8px;padding:28px 30px">'
			. '<h1 style="font-size:20px;margin:0 0 12px">' . esc_html( $title ) . '</h1>'
			. '<p style="font-size:15px;line-height:1.55;color:#333">' . esc_html( $body ) . '</p>'
			. '<p><a href="' . esc_url( home_url( '/' ) ) . '" style="color:#07A87F">' . esc_html( $store ) . '</a></p>'
			. '</div></body></html>';

		if ( ! headers_sent() ) {
			status_header( $code );
			header( 'Content-Type: text/html; charset=utf-8' );
			header( 'X-Robots-Tag: noindex, nofollow', true );
			header( 'Cache-Control: no-store, max-age=0' );
		}
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every dynamic part is escaped above.
		exit;
	}

	/*
	 * -------------------------------------------------------------------------
	 * Housekeeping and stats
	 * -------------------------------------------------------------------------
	 */

	/**
	 * Delete rows that are finished and past the retention window.
	 *
	 * Bounded by design: the table cannot grow for ever on a busy store.
	 *
	 * @return int Rows deleted.
	 */
	public static function cleanup() {
		global $wpdb;
		$table  = self::table(); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name is $wpdb->prefix + a fixed suffix, never user input.
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( self::retention_days() * DAY_IN_SECONDS ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$table}
				 WHERE created_at < %s
				   AND ( recovered_at IS NOT NULL OR unsubscribed_at IS NOT NULL OR reminders_sent >= %d )
				 LIMIT 500", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$cutoff,
				count( self::steps() )
			)
		);
		return (int) $rows;
	}

	/**
	 * Delete every row (admin action).
	 *
	 * @return int Rows deleted.
	 */
	public static function purge() {
		global $wpdb;
		$table = self::table(); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name is $wpdb->prefix + a fixed suffix, never user input.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->query( "DELETE FROM {$table}" );
	}

	/**
	 * Counters for the admin screen.
	 *
	 * @return array{saved:int,waiting:int,reminded:int,recovered:int,unsubscribed:int,clicked:int}
	 */
	public static function stats() {
		global $wpdb;
		$table = self::table(); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name is $wpdb->prefix + a fixed suffix, never user input.
		$steps = count( self::steps() );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT
					COUNT(*) AS saved,
					SUM( CASE WHEN recovered_at IS NULL AND unsubscribed_at IS NULL AND reminders_sent < %d THEN 1 ELSE 0 END ) AS waiting,
					SUM( CASE WHEN reminders_sent > 0 THEN 1 ELSE 0 END ) AS reminded,
					SUM( CASE WHEN recovered_at IS NOT NULL THEN 1 ELSE 0 END ) AS recovered,
					SUM( CASE WHEN unsubscribed_at IS NOT NULL THEN 1 ELSE 0 END ) AS unsubscribed,
					SUM( CASE WHEN clicked_at IS NOT NULL THEN 1 ELSE 0 END ) AS clicked
				 FROM {$table}", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$steps
			),
			ARRAY_A
		);

		$out = array(
			'saved'        => 0,
			'waiting'      => 0,
			'reminded'     => 0,
			'recovered'    => 0,
			'unsubscribed' => 0,
			'clicked'      => 0,
		);
		if ( is_array( $row ) ) {
			foreach ( $out as $key => $unused ) {
				$out[ $key ] = isset( $row[ $key ] ) ? (int) $row[ $key ] : 0;
			}
		}
		return $out;
	}

	/**
	 * The most recent rows, for the admin table.
	 *
	 * @param int $limit How many.
	 * @return array
	 */
	public static function recent( $limit = 10 ) {
		global $wpdb;
		$table = self::table(); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name is $wpdb->prefix + a fixed suffix, never user input.
		$limit = max( 1, min( 50, (int) $limit ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$table} ORDER BY id DESC LIMIT %d", $limit ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
		return is_array( $rows ) ? $rows : array();
	}
}
