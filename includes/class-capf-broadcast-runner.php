<?php
/**
 * Bulk WhatsApp Broadcast runner.
 *
 * Sends a broadcast campaign's contacts in small batches — called either
 * directly from the "Send Now" button (via AJAX, one batch per click so a
 * 100-200 contact list never times out a single request) or automatically
 * from the plugin's existing hourly cron for scheduled/recurring campaigns
 * (e.g. "1st of every month", "Black Friday").
 *
 * @package captain-funnel
 * @license     GPL-2.0-or-later https://www.gnu.org/licenses/gpl-2.0.html
 * @copyright   Copyright (C) 2024 devangvachheta
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class CAPF_Broadcast_Runner
 */
class CAPF_Broadcast_Runner {

	/**
	 * How many contacts to send per batch (per AJAX call or per cron tick).
	 *
	 * @var int
	 */
	const BATCH_SIZE = 15;

	/**
	 * Hook into the plugin's existing hourly cron.
	 */
	public static function init() {
		add_action( 'capf_process_scheduled_messages', array( __CLASS__, 'process_due_broadcasts' ) );
	}

	/**
	 * Cron tick — pick up any broadcast whose scheduled time has arrived
	 * (or is already mid-send) and push it forward by one batch.
	 */
	public static function process_due_broadcasts(): void {
		global $wpdb;
		$table = $wpdb->prefix . 'capf_broadcasts';

		$due = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				"SELECT id FROM %i WHERE schedule_type = 'scheduled' AND status IN ('scheduled','sending') AND scheduled_at <= %s",
				$table,
				current_time( 'mysql' )
			)
		);

		foreach ( $due as $row ) {
			self::send_batch( (int) $row->id, self::BATCH_SIZE, 'cron' );
		}
	}

	/**
	 * Build the credentials array for a broadcast row — either its own
	 * custom WhatsApp Cloud API app, or the plugin's global Settings.
	 *
	 * @param object $broadcast Row from wp_capf_broadcasts.
	 * @return array
	 */
	private static function get_credentials( $broadcast ): array {
		if ( 'custom' === $broadcast->credentials_mode ) {
			return array(
				'access_token'          => $broadcast->access_token,
				'phone_number_id'       => $broadcast->phone_number_id,
				'message_type'          => $broadcast->message_type,
				'template_name'         => $broadcast->template_name,
				'template_language'     => $broadcast->template_language,
				'template_no_variables' => (bool) $broadcast->template_no_variables,
			);
		}

		$settings = (array) get_option( 'capf_settings', array() );
		return array(
			'access_token'          => $settings['access_token']    ?? '',
			'phone_number_id'       => $settings['phone_number_id'] ?? '',
			'message_type'          => $broadcast->message_type,
			'template_name'         => $broadcast->template_name,
			'template_language'     => $broadcast->template_language,
			'template_no_variables' => (bool) $broadcast->template_no_variables,
		);
	}

	/**
	 * Send the next batch of pending contacts for a broadcast.
	 *
	 * Shared by the manual "Send Now" AJAX action (called repeatedly from
	 * the browser until remaining = 0) and the hourly cron tick above.
	 *
	 * @param int    $broadcast_id Broadcast ID.
	 * @param int    $limit        Max contacts to send this call.
	 * @param string $trigger      'manual' (Send Now button) or 'cron' (hourly tick) — recorded in run history.
	 * @return array Progress snapshot.
	 */
	public static function send_batch( int $broadcast_id, int $limit = self::BATCH_SIZE, string $trigger = 'manual' ): array {
		global $wpdb;
		$b_table = $wpdb->prefix . 'capf_broadcasts';
		$c_table = $wpdb->prefix . 'capf_broadcast_contacts';

		$broadcast = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $b_table, $broadcast_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( ! $broadcast ) {
			return array( 'success' => false, 'message' => __( 'Broadcast not found.', 'captain-funnel' ) );
		}

		if ( 'draft' === $broadcast->status || 'completed' === $broadcast->status ) {
			$wpdb->update( $b_table, array( 'status' => 'sending' ), array( 'id' => $broadcast_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		}

		$contacts = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare( 'SELECT * FROM %i WHERE broadcast_id = %d AND status = %s ORDER BY id ASC LIMIT %d', $c_table, $broadcast_id, 'pending', max( 1, $limit ) )
		);

		$creds        = self::get_credentials( $broadcast );
		$sent_now     = 0;
		$failed_now   = 0;
		$message_body = (string) $broadcast->message_body;

		foreach ( $contacts as $contact ) {
			// Allow {name} and {phone} inside the message body/template variables.
			$personalised = str_replace(
				array( '{name}', '{phone}' ),
				array( $contact->name, $contact->phone ),
				$message_body
			);

			$result = CAPF_WhatsApp_API::send_broadcast_message( $contact->phone, $personalised, $creds );

			$new_status = $result['success'] ? 'sent' : 'failed';
			$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$c_table,
				array(
					'status'   => $new_status,
					'response' => is_string( $result['response'] ?? '' ) ? $result['response'] : wp_json_encode( $result['response'] ?? '' ),
					'sent_at'  => current_time( 'mysql' ),
				),
				array( 'id' => $contact->id )
			);

			if ( $result['success'] ) {
				++$sent_now;
			} else {
				++$failed_now;
			}

			if ( class_exists( 'CAPF_Logger' ) ) {
				CAPF_Logger::log(
					array(
						'order_id'         => 0,
						'customer_phone'   => $contact->phone,
						'message'          => $personalised,
						'status'           => $new_status,
						'response'         => is_string( $result['response'] ?? '' ) ? $result['response'] : '',
						'integration_slug' => 'broadcast',
						'trigger_key'      => sanitize_title( $broadcast->name ),
					)
				);
			}
		}

		if ( $sent_now || $failed_now ) {
			$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->prepare(
					'UPDATE %i SET sent_count = sent_count + %d, failed_count = failed_count + %d WHERE id = %d',
					$b_table,
					$sent_now,
					$failed_now,
					$broadcast_id
				)
			);

			// Record this "event call" in the run history — when it fired,
			// by what trigger, and how many it sent/failed in that call.
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->prefix . 'capf_broadcast_runs',
				array(
					'broadcast_id' => $broadcast_id,
					'run_at'       => current_time( 'mysql' ),
					'trigger_type' => ( 'cron' === $trigger ) ? 'cron' : 'manual',
					'sent_count'   => $sent_now,
					'failed_count' => $failed_now,
				)
			);
		}

		$remaining = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE broadcast_id = %d AND status = %s', $c_table, $broadcast_id, 'pending' )
		);

		if ( 0 === $remaining ) {
			self::finish_broadcast( $broadcast, $b_table, $c_table );
		}

		$fresh = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $b_table, $broadcast_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		return array(
			'success'   => true,
			'sent_now'  => $sent_now,
			'failed_now'=> $failed_now,
			'remaining' => $remaining,
			'status'    => $fresh->status,
			'sent'      => (int) $fresh->sent_count,
			'failed'    => (int) $fresh->failed_count,
			'total'     => (int) $fresh->total_count,
		);
	}

	/**
	 * Mark a broadcast completed, and re-schedule it if it repeats monthly.
	 *
	 * @param object $broadcast Row from wp_capf_broadcasts (pre-update).
	 * @param string $b_table   Broadcasts table name.
	 * @param string $c_table   Contacts table name.
	 */
	private static function finish_broadcast( $broadcast, string $b_table, string $c_table ): void {
		global $wpdb;

		if ( 'none' === $broadcast->recurrence || empty( $broadcast->recurrence ) ) {
			$wpdb->update( $b_table, array( 'status' => 'completed' ), array( 'id' => $broadcast->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			return;
		}

		// Recurring (monthly_start / monthly_end) — reset every contact to
		// pending and roll scheduled_at to next month, same time-of-day.
		$next = self::next_recurrence_time( $broadcast->recurrence, $broadcast->scheduled_at );

		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$b_table,
			array(
				'status'       => 'scheduled',
				'scheduled_at' => $next,
				'sent_count'   => 0,
				'failed_count' => 0,
			),
			array( 'id' => $broadcast->id )
		);

		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET status = %s, response = %s, sent_at = NULL WHERE broadcast_id = %d', $c_table, 'pending', '', $broadcast->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Work out the next run time for a recurring broadcast.
	 *
	 * @param string $recurrence   'monthly_start' | 'monthly_end'.
	 * @param string $scheduled_at Previous scheduled_at (MySQL datetime), for time-of-day.
	 * @return string MySQL datetime.
	 */
	private static function next_recurrence_time( string $recurrence, string $scheduled_at ): string {
		$time_part = gmdate( 'H:i:s', strtotime( $scheduled_at ) ?: time() );
		$base      = current_time( 'timestamp' ); // phpcs:ignore WordPress.DateTime.RestrictedFunctions.date_date

		if ( 'monthly_end' === $recurrence ) {
			$day = gmdate( 't', strtotime( gmdate( 'Y-m-01', $base ) . ' +1 month' ) );
			$ym  = gmdate( 'Y-m', strtotime( gmdate( 'Y-m-01', $base ) . ' +1 month' ) );
			return "{$ym}-{$day} {$time_part}";
		}

		// monthly_start — 1st of next month.
		$ym = gmdate( 'Y-m', strtotime( gmdate( 'Y-m-01', $base ) . ' +1 month' ) );
		return "{$ym}-01 {$time_part}";
	}
}
