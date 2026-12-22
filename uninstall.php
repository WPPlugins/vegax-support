<?php
/**
 * Removes everything the plugin stored when it is deleted from WordPress.
 *
 * @package Vegax_Support
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'vegax_ais_settings' );
delete_option( 'vegax_ais_status' );
delete_option( 'vegax_ais_version' );
delete_option( 'vegax_ais_agent_ready_log' );
delete_option( 'vegax_ais_abandoned_db' );

// Clear the scheduled jobs and the rate-limit transients.
wp_clear_scheduled_hook( 'vegax_ais_cron_heartbeat' );
wp_clear_scheduled_hook( 'vegax_ais_cron_sync' );
wp_clear_scheduled_hook( 'vegax_ais_cron_refresh' );
wp_clear_scheduled_hook( 'vegax_ais_cron_abandoned' );

global $wpdb;

// 1.1.0 — abandoned carts are personal data (e-mail + cart). Deleting the plugin must
// remove them, not leave an orphan table behind.
$vegax_table = $wpdb->prefix . 'vegax_abandoned'; // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name is $wpdb->prefix + a fixed suffix, never user input.
$wpdb->query( "DROP TABLE IF EXISTS {$vegax_table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is $wpdb->prefix + a constant.

$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient_vegax_ais_%' OR option_name LIKE '_transient_timeout_vegax_ais_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
