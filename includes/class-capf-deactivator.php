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
		// Remove every scheduled event of this plugin. wp_unschedule_hook()
		// removes events whatever arguments they were scheduled with. The
		// queued one-off events (message dispatches, funnel steps) are all
		// scheduled with arguments, so wp_clear_scheduled_hook() without
		// arguments would leave them behind, along with the phone numbers
		// and message text stored in their arguments.
		$hooks = array(
			'capf_process_scheduled_messages',
			'capf_send_funnel_step',
			'capf_dispatch_message',
			'capf_broadcast_tick',
			'capf_batch_process',
		);

		foreach ( $hooks as $hook ) {
			wp_unschedule_hook( $hook );
		}

		// The queued messages are gone, so close their log rows instead of
		// leaving them as pending indefinitely.
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET status = 'failed', response = %s WHERE status = 'pending'",
				$wpdb->prefix . 'capf_logs',
				'Plugin was deactivated before this message was sent.'
			)
		);
	}
}
