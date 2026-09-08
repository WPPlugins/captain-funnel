<?php
/**
 * Fired during plugin deactivation.
 *
 * @package captain-funnel
 * @license     GPL-2.0-or-later https://www.gnu.org/licenses/gpl-2.0.html
 * @copyright   Copyright (C) 2024 devangvachheta
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class CAPF_Deactivator
 */
class CAPF_Deactivator {

	/**
	 * Run on deactivation.
	 */
	public static function deactivate() {
		// Clear the recurring cron event.
		$timestamp = wp_next_scheduled( 'capf_process_scheduled_messages' );
		if ( $timestamp ) {
			wp_unschedule_event( $timestamp, 'capf_process_scheduled_messages' );
		}

		// Fix: also clear any pending one-off events (queued funnel steps,
		// queued message dispatches) so they don't sit in wp-cron forever
		// firing to no listener while the plugin is inactive.
		wp_clear_scheduled_hook( 'capf_send_funnel_step' );
		wp_clear_scheduled_hook( 'capf_dispatch_message' );
	}
}
