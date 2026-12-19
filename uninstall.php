<?php
/**
 * Fired when the plugin is uninstalled.
 *
 * Removes all plugin data: custom DB tables, options, transients, and cron events.
 *
 * @package captain-funnel
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// To keep the data when the plugin is deleted, add this line to wp-config.php:
// define( 'CAPF_KEEP_DATA_ON_UNINSTALL', true );
if ( defined( 'CAPF_KEEP_DATA_ON_UNINSTALL' ) && CAPF_KEEP_DATA_ON_UNINSTALL ) {
	return;
}

global $wpdb;

// ── Drop custom tables ────────────────────────────────────────────────────────
$tables = array(
	$wpdb->prefix . 'capf_logs',
	$wpdb->prefix . 'capf_funnels',
	$wpdb->prefix . 'capf_funnel_steps',
	$wpdb->prefix . 'capf_templates',
	$wpdb->prefix . 'capf_broadcasts',
	$wpdb->prefix . 'capf_broadcast_contacts',
	$wpdb->prefix . 'capf_broadcast_runs',
);

foreach ( $tables as $table ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
}

// ── Delete plugin options ─────────────────────────────────────────────────────
delete_option( 'capf_settings' );
delete_option( 'capf_db_version' );
delete_option( 'capf_integration_settings' );
delete_option( 'capf_chat_widget_settings' );
delete_option( 'capf_chat_widget_clicks' );

// Rating prompt and welcome screen state.
delete_option( 'capf_install_time' );
delete_option( 'capf_rating_submitted' );
delete_option( 'capf_rating_dismissed_never' );
delete_option( 'capf_rating_dismissed_later' );
delete_option( 'capf_rating_dismiss_count' );
delete_option( 'capf_rating_dismissed_version' );
delete_metadata( 'user', 0, 'capf_onboarding_dismissed', '', true );

// Contact Form 7 per-form settings.
delete_post_meta_by_key( '_capf_whatsapp_enabled' );
delete_post_meta_by_key( '_capf_whatsapp_template' );

// Per-upgrade-notice options use a dynamic 'capf_notice_show_<key>' /
// 'capf_notice_dismissed_<key>' name (see capf_flag_upgrade_notices() in
// captain-funnel.php), so a fixed delete_option() list would miss whichever
// keys have been flagged - clean them up with a LIKE match instead.
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( 'capf_notice_show_' ) . '%', $wpdb->esc_like( 'capf_notice_dismissed_' ) . '%' ) );

// ── Remove transients ─────────────────────────────────────────────────────────
// Includes the per number rate limit counters, which use a hashed name.
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
$wpdb->query(
	$wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
		$wpdb->esc_like( '_transient_capf_' ) . '%',
		$wpdb->esc_like( '_transient_timeout_capf_' ) . '%'
	)
);

// ── Remove scheduled cron events ─────────────────────────────────────────────
// wp_unschedule_hook() also removes events that were scheduled with arguments
// (queued messages hold a phone number and the message text).
$cron_hooks = array(
	'capf_process_scheduled_messages',
	'capf_send_funnel_step',
	'capf_batch_process',
	'capf_dispatch_message',
	'capf_broadcast_tick',
);

foreach ( $cron_hooks as $hook ) {
	wp_unschedule_hook( $hook );
}
