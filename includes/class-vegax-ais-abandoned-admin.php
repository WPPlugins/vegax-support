<?php
/**
 * Admin screen for abandoned cart recovery (1.1.0).
 *
 * Kept in its own file and its own submenu so the 1.0.9 settings screen is untouched: a
 * merchant who does not want cart reminders never sees a new checkbox on the page they
 * already know, and the feature can be switched off without editing anything else.
 *
 * @package Vegax_Support
 */

defined( 'ABSPATH' ) || exit;

/**
 * Settings, statistics and maintenance actions for the reminder ladder.
 */
class Vegax_AIS_Abandoned_Admin {

	const PAGE = 'vegax-cart-recovery';

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 20 );
		add_action( 'admin_post_vegax_ac_save', array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_post_vegax_ac_run', array( __CLASS__, 'handle_run' ) );
		add_action( 'admin_post_vegax_ac_purge', array( __CLASS__, 'handle_purge' ) );
	}

	/**
	 * Submenu entry next to the existing Vegax Support screen.
	 *
	 * @return void
	 */
	public static function menu() {
		add_submenu_page(
			'woocommerce',
			__( 'Vegax Cart Recovery', 'vegax-support' ),
			__( 'Vegax Cart Recovery', 'vegax-support' ),
			'manage_woocommerce',
			self::PAGE,
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * Capability + nonce guard.
	 *
	 * @param string $action Nonce action.
	 * @return void
	 */
	protected static function guard( $action ) {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to change these settings.', 'vegax-support' ) );
		}
		check_admin_referer( $action );
	}

	/**
	 * URL of this screen.
	 *
	 * @param array $args Extra query args.
	 * @return string
	 */
	protected static function page_url( array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::PAGE ), $args ), admin_url( 'admin.php' ) );
	}

	/**
	 * Save the feature settings.
	 *
	 * Only `ac_*` keys are written, so saving this screen can never disturb the chat,
	 * catalogue or connection settings from 1.0.9.
	 *
	 * @return void
	 */
	public static function handle_save() {
		self::guard( 'vegax_ac_save' );

		$steps = array();
		foreach ( preg_split( '/[^0-9]+/', Vegax_AIS_Safe::post_text( 'ac_steps', '1,24,48' ), -1, PREG_SPLIT_NO_EMPTY ) as $part ) {
			$hours = (int) $part;
			if ( $hours >= 1 && $hours <= 720 && ! in_array( $hours, $steps, true ) ) {
				$steps[] = $hours;
			}
		}
		sort( $steps );
		if ( count( $steps ) > Vegax_AIS_Abandoned::MAX_STEPS ) {
			$steps = array_slice( $steps, 0, Vegax_AIS_Abandoned::MAX_STEPS );
		}
		if ( empty( $steps ) ) {
			$steps = array( 1, 24, 48 );
		}

		$subject = Vegax_AIS_Safe::post_text( 'ac_subject', '' );
		if ( '' === trim( $subject ) ) {
			$subject = __( 'You left something in your cart at {store}', 'vegax-support' );
		}

		$patch = array(
			'ac_enabled'          => Vegax_AIS_Safe::post_bool( 'ac_enabled' ),
			'ac_steps'            => implode( ',', $steps ),
			'ac_max_per_hour'     => Vegax_AIS_Safe::post_int( 'ac_max_per_hour', 25, 1, Vegax_AIS_Abandoned::MAX_PER_HOUR ),
			'ac_expire_days'      => Vegax_AIS_Safe::post_int( 'ac_expire_days', 14, 1, 90 ),
			'ac_delete_days'      => Vegax_AIS_Safe::post_int( 'ac_delete_days', 90, 7, 365 ),
			'ac_subject'          => $subject,
			'ac_require_opt_in'   => Vegax_AIS_Safe::post_bool( 'ac_require_opt_in' ),
			'ac_wp_mail_fallback' => Vegax_AIS_Safe::post_bool( 'ac_wp_mail_fallback' ),
		);

		Vegax_AIS_Settings::update( $patch );
		self::sync_schedule( (int) $patch['ac_enabled'] );

		wp_safe_redirect( self::page_url( array( 'vegax_msg' => 'saved' ) ) );
		exit;
	}

	/**
	 * Run the ladder now (used while testing a store).
	 *
	 * @return void
	 */
	public static function handle_run() {
		self::guard( 'vegax_ac_run' );
		$report = Vegax_AIS_Abandoned::run();
		set_transient( 'vegax_ac_last_report_msg', $report, 120 );
		wp_safe_redirect( self::page_url( array( 'vegax_msg' => 'ran' ) ) );
		exit;
	}

	/**
	 * Delete every stored cart.
	 *
	 * @return void
	 */
	public static function handle_purge() {
		self::guard( 'vegax_ac_purge' );
		$deleted = Vegax_AIS_Abandoned::purge();
		set_transient( 'vegax_ac_purged', (int) $deleted, 120 );
		wp_safe_redirect( self::page_url( array( 'vegax_msg' => 'purged' ) ) );
		exit;
	}

	/**
	 * Create or remove the hourly job to match the switch.
	 *
	 * @param int $enabled Whether the feature is on.
	 * @return void
	 */
	public static function sync_schedule( $enabled ) {
		$next = wp_next_scheduled( Vegax_AIS_Abandoned::CRON );
		if ( $enabled ) {
			if ( ! $next ) {
				wp_schedule_event( time() + 300, 'hourly', Vegax_AIS_Abandoned::CRON );
			}
			return;
		}
		// Only touch the cron option when there is really something to remove: this method
		// runs on every request, and an unconditional clear would rewrite the option each time.
		if ( $next ) {
			wp_clear_scheduled_hook( Vegax_AIS_Abandoned::CRON );
		}
	}

	/**
	 * Render the screen.
	 *
	 * @return void
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$s       = Vegax_AIS_Settings::all();
		$status  = Vegax_AIS_Settings::status();
		$stats   = Vegax_AIS_Abandoned::stats();
		$recent  = Vegax_AIS_Abandoned::recent( 10 );
		$steps   = Vegax_AIS_Abandoned::steps();
		$msg     = isset( $_GET['vegax_msg'] ) ? sanitize_text_field( wp_unslash( $_GET['vegax_msg'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only, whitelisted below.
		$purged  = (int) get_transient( 'vegax_ac_purged' );
		$report  = get_transient( 'vegax_ac_last_report_msg' );
		$notes   = array(
			'saved'  => __( 'Cart recovery settings saved.', 'vegax-support' ),
			'ran'    => __( 'Reminder scan finished.', 'vegax-support' ),
			'purged' => sprintf(
				/* translators: %d: number of deleted rows. */
				__( 'Deleted %d stored cart(s).', 'vegax-support' ),
				$purged
			),
		);
		delete_transient( 'vegax_ac_purged' );
		delete_transient( 'vegax_ac_last_report_msg' );

		$connected = Vegax_AIS_Settings::is_connected();
		$consent   = 1 === (int) $s['consent_sync'];
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Vegax Cart Recovery', 'vegax-support' ); ?></h1>

			<?php if ( '' !== $msg && isset( $notes[ $msg ] ) ) : ?>
				<div class="notice <?php echo 'saved' === $msg ? 'notice-success' : 'notice-info'; ?> is-dismissible">
					<p><?php echo esc_html( $notes[ $msg ] ); ?></p>
					<?php if ( 'ran' === $msg && is_array( $report ) ) : ?>
						<p>
							<?php
							printf(
								/* translators: 1: scanned, 2: sent, 3: failed, 4: skipped. */
								esc_html__( 'Scanned %1$d cart(s), sent %2$d reminder(s), %3$d failed, %4$d skipped.', 'vegax-support' ),
								(int) ( $report['scanned'] ?? 0 ),
								(int) ( $report['sent'] ?? 0 ),
								(int) ( $report['failed'] ?? 0 ),
								(int) ( $report['skipped'] ?? 0 )
							);
							?>
						</p>
					<?php endif; ?>
				</div>
			<?php endif; ?>

			<?php if ( ! $connected || ! $consent ) : ?>
				<div class="notice notice-warning">
					<p><?php esc_html_e( 'Cart reminders are sent through the Vegax service, so the store must be connected and data sharing must be ticked on the Vegax Support screen. Cart data is still collected while the switch below is on.', 'vegax-support' ); ?></p>
				</div>
			<?php endif; ?>

			<table class="widefat striped" style="max-width:760px;margin-bottom:18px">
				<tbody>
					<tr>
						<td><strong><?php esc_html_e( 'Feature', 'vegax-support' ); ?></strong></td>
						<td><?php echo Vegax_AIS_Abandoned::enabled() ? esc_html__( 'On', 'vegax-support' ) : esc_html__( 'Off', 'vegax-support' ); ?></td>
					</tr>
					<tr>
						<td><strong><?php esc_html_e( 'Reminder ladder', 'vegax-support' ); ?></strong></td>
						<td>
							<?php
							$labels = array();
							foreach ( $steps as $hours ) {
								/* translators: %d: hours after the cart was left. */
								$labels[] = sprintf( __( '%d h', 'vegax-support' ), (int) $hours );
							}
							echo esc_html( implode( ' → ', $labels ) );
							?>
						</td>
					</tr>
					<tr>
						<td><strong><?php esc_html_e( 'Last run', 'vegax-support' ); ?></strong></td>
						<td>
							<?php
							echo ! empty( $status['ac_last_run'] )
								? esc_html( date_i18n( 'Y-m-d H:i', (int) $status['ac_last_run'] ) )
								: esc_html__( 'never', 'vegax-support' );
							?>
						</td>
					</tr>
					<tr>
						<td><strong><?php esc_html_e( 'Next run', 'vegax-support' ); ?></strong></td>
						<td>
							<?php
							$next = wp_next_scheduled( Vegax_AIS_Abandoned::CRON );
							echo $next
								? esc_html( date_i18n( 'Y-m-d H:i', (int) $next ) )
								: esc_html__( 'not scheduled (feature off)', 'vegax-support' );
							?>
						</td>
					</tr>
				</tbody>
			</table>

			<h2><?php esc_html_e( 'Statistics', 'vegax-support' ); ?></h2>
			<table class="widefat striped" style="max-width:760px;margin-bottom:18px">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Carts saved', 'vegax-support' ); ?></th>
						<th><?php esc_html_e( 'Waiting for a reminder', 'vegax-support' ); ?></th>
						<th><?php esc_html_e( 'Reminded', 'vegax-support' ); ?></th>
						<th><?php esc_html_e( 'Recovery link opened', 'vegax-support' ); ?></th>
						<th><?php esc_html_e( 'Recovered (ordered)', 'vegax-support' ); ?></th>
						<th><?php esc_html_e( 'Unsubscribed', 'vegax-support' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<tr>
						<td><?php echo (int) $stats['saved']; ?></td>
						<td><?php echo (int) $stats['waiting']; ?></td>
						<td><?php echo (int) $stats['reminded']; ?></td>
						<td><?php echo (int) $stats['clicked']; ?></td>
						<td><?php echo (int) $stats['recovered']; ?></td>
						<td><?php echo (int) $stats['unsubscribed']; ?></td>
					</tr>
				</tbody>
			</table>

			<h2><?php esc_html_e( 'Settings', 'vegax-support' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="vegax_ac_save" />
				<?php wp_nonce_field( 'vegax_ac_save' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Cart recovery', 'vegax-support' ); ?></th>
						<td>
							<label><input type="checkbox" name="ac_enabled" value="1" <?php checked( 1, (int) $s['ac_enabled'] ); ?> /> <?php esc_html_e( 'Save abandoned carts and send reminders', 'vegax-support' ); ?></label>
							<p class="description"><?php esc_html_e( 'Off by default. Nothing is stored and no mail is sent until you tick this box.', 'vegax-support' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ac_steps"><?php esc_html_e( 'Reminder steps (hours)', 'vegax-support' ); ?></label></th>
						<td>
							<input name="ac_steps" id="ac_steps" type="text" class="regular-text" value="<?php echo esc_attr( (string) $s['ac_steps'] ); ?>" placeholder="1,24,48" />
							<p class="description"><?php esc_html_e( 'Comma separated hours after the cart was left. Up to five steps, minimum 1 hour. Example: 1,24,48 sends a first reminder after one hour, a second after a day and a last one after two days.', 'vegax-support' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ac_subject"><?php esc_html_e( 'Subject line', 'vegax-support' ); ?></label></th>
						<td>
							<input name="ac_subject" id="ac_subject" type="text" class="large-text" value="<?php echo esc_attr( (string) $s['ac_subject'] ); ?>" />
							<p class="description"><?php esc_html_e( 'Placeholders: {store}, {first_name}, {cart_total}, {item_count}.', 'vegax-support' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ac_max_per_hour"><?php esc_html_e( 'Maximum mails per hour', 'vegax-support' ); ?></label></th>
						<td>
							<input name="ac_max_per_hour" id="ac_max_per_hour" type="number" min="1" max="<?php echo (int) Vegax_AIS_Abandoned::MAX_PER_HOUR; ?>" value="<?php echo (int) $s['ac_max_per_hour']; ?>" />
							<p class="description"><?php esc_html_e( 'Hard cap per clock hour, so a busy day can never turn into a mail flood.', 'vegax-support' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Retention', 'vegax-support' ); ?></th>
						<td>
							<label><?php esc_html_e( 'Stop reminding after', 'vegax-support' ); ?>
								<input name="ac_expire_days" type="number" min="1" max="90" value="<?php echo (int) $s['ac_expire_days']; ?>" style="width:70px" /> <?php esc_html_e( 'days', 'vegax-support' ); ?>
							</label><br />
							<label><?php esc_html_e( 'Delete finished carts after', 'vegax-support' ); ?>
								<input name="ac_delete_days" type="number" min="7" max="365" value="<?php echo (int) $s['ac_delete_days']; ?>" style="width:70px" /> <?php esc_html_e( 'days', 'vegax-support' ); ?>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Consent', 'vegax-support' ); ?></th>
						<td>
							<label><input type="checkbox" name="ac_require_opt_in" value="1" <?php checked( 1, (int) $s['ac_require_opt_in'] ); ?> /> <?php esc_html_e( 'Only mail shoppers who recorded a marketing opt-in', 'vegax-support' ); ?></label>
							<p class="description"><?php esc_html_e( 'When on, a reminder is only sent if the shopper ticked a marketing consent box at checkout or on their account. Turn it on if your store relies on explicit opt-in; leave it off if you rely on the consent you collect at checkout.', 'vegax-support' ); ?></p>
							<p class="description"><?php esc_html_e( 'Every reminder always contains a one-click unsubscribe link, and unsubscribing is permanent.', 'vegax-support' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Fallback sending', 'vegax-support' ); ?></th>
						<td>
							<label><input type="checkbox" name="ac_wp_mail_fallback" value="1" <?php checked( 1, (int) $s['ac_wp_mail_fallback'] ); ?> /> <?php esc_html_e( 'Use this site’s wp_mail() if the Vegax service cannot be reached', 'vegax-support' ); ?></label>
							<p class="description"><?php esc_html_e( 'Off by default. Turn it on only if this store already sends transactional mail reliably from WordPress; otherwise leave sending to Vegax.', 'vegax-support' ); ?></p>
						</td>
					</tr>
				</table>
				<p><button class="button button-primary" type="submit"><?php esc_html_e( 'Save settings', 'vegax-support' ); ?></button></p>
			</form>

			<h2><?php esc_html_e( 'Maintenance', 'vegax-support' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;margin-right:8px">
				<input type="hidden" name="action" value="vegax_ac_run" />
				<?php wp_nonce_field( 'vegax_ac_run' ); ?>
				<button class="button" type="submit"><?php esc_html_e( 'Run reminder scan now', 'vegax-support' ); ?></button>
			</form>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block">
				<input type="hidden" name="action" value="vegax_ac_purge" />
				<?php wp_nonce_field( 'vegax_ac_purge' ); ?>
				<button class="button button-link-delete" type="submit" onclick="return confirm('<?php echo esc_js( __( 'Delete every stored abandoned cart? This cannot be undone.', 'vegax-support' ) ); ?>')"><?php esc_html_e( 'Delete all cart data', 'vegax-support' ); ?></button>
			</form>

			<h2 style="margin-top:24px"><?php esc_html_e( 'Recent carts', 'vegax-support' ); ?></h2>
			<table class="widefat striped" style="max-width:900px">
				<thead>
					<tr>
						<th><?php esc_html_e( 'E-mail', 'vegax-support' ); ?></th>
						<th><?php esc_html_e( 'Cart', 'vegax-support' ); ?></th>
						<th><?php esc_html_e( 'Left at', 'vegax-support' ); ?></th>
						<th><?php esc_html_e( 'Reminders', 'vegax-support' ); ?></th>
						<th><?php esc_html_e( 'Status', 'vegax-support' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( empty( $recent ) ) : ?>
						<tr><td colspan="5"><?php esc_html_e( 'No carts stored yet.', 'vegax-support' ); ?></td></tr>
					<?php else : ?>
						<?php foreach ( $recent as $row ) : ?>
							<?php
							$items = json_decode( (string) $row->cart_contents, true );
							$count = is_array( $items ) ? count( $items ) : 0;

							if ( ! empty( $row->recovered_at ) ) {
								$state = __( 'Recovered', 'vegax-support' );
							} elseif ( ! empty( $row->unsubscribed_at ) ) {
								$state = __( 'Unsubscribed', 'vegax-support' );
							} elseif ( (int) $row->reminders_sent >= count( $steps ) ) {
								$state = __( 'Finished', 'vegax-support' );
							} elseif ( $row->last_error ) {
								$state = sprintf(
									/* translators: %s: short error reason. */
									__( 'Held: %s', 'vegax-support' ),
									(string) $row->last_error
								);
							} else {
								$state = __( 'Waiting', 'vegax-support' );
							}
							?>
							<tr>
								<td><?php echo esc_html( (string) $row->email ); ?></td>
								<td>
									<?php
									echo esc_html(
										sprintf(
											/* translators: 1: number of items, 2: cart total. */
											__( '%1$d item(s), %2$s', 'vegax-support' ),
											$count,
											html_entity_decode( wp_strip_all_tags( wc_price( (float) $row->cart_total, array( 'currency' => (string) $row->currency ) ) ), ENT_QUOTES, 'UTF-8' )
										)
									);
									?>
								</td>
								<td><?php echo esc_html( date_i18n( 'Y-m-d H:i', strtotime( $row->created_at . ' UTC' ) ) ); ?></td>
								<td><?php echo (int) $row->reminders_sent; ?> / <?php echo (int) count( $steps ); ?></td>
								<td><?php echo esc_html( $state ); ?></td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>

			<p class="description" style="max-width:760px;margin-top:18px">
				<?php esc_html_e( 'Stored per cart: e-mail address, first name, the cart contents and total, and the timestamps of the reminders. No address, phone number or payment data is stored, and the table is emptied when the plugin is uninstalled.', 'vegax-support' ); ?>
			</p>
		</div>
		<?php
	}
}
