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

global $wpdb;

// ── Drop custom tables ────────────────────────────────────────────────────────
$tables = array(
	$wpdb->prefix . 'capf_logs',
	$wpdb->prefix . 'capf_funnels',
	$wpdb->prefix . 'capf_funnel_steps',
	$wpdb->prefix . 'capf_templates',
);

foreach ( $tables as $table ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
}

// ── Delete plugin options ─────────────────────────────────────────────────────
delete_option( 'capf_settings' );
delete_option( 'capf_db_version' );
delete_option( 'capf_integration_settings' );

// ── Remove transients ─────────────────────────────────────────────────────────
delete_transient( 'capf_token_expiry_notified' );

// ── Remove scheduled cron events ─────────────────────────────────────────────
$cron_hooks = array(
	'capf_process_scheduled_messages',
	'capf_send_funnel_step',
	'capf_batch_process',
	'capf_dispatch_message',
);

foreach ( $cron_hooks as $hook ) {
	$timestamp = wp_next_scheduled( $hook );
	if ( $timestamp ) {
		wp_unschedule_event( $timestamp, $hook );
	}
	wp_clear_scheduled_hook( $hook );
}
