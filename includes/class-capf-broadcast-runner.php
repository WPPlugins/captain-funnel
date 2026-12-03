<?php
/**
 * Bulk WhatsApp Broadcast runner.
 *
 * Sends a broadcast campaign's contacts in small batches - called either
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
	 * Hook into the plugin's existing hourly cron, and into a short follow-up
	 * event used to finish large lists without waiting for the next hour.
	 */
	public static function init() {
		add_action( 'capf_process_scheduled_messages', array( __CLASS__, 'process_due_broadcasts' ) );
		add_action( 'capf_broadcast_tick', array( __CLASS__, 'process_due_broadcasts' ) );
	}

	/**
	 * Cron tick - pick up any broadcast whose scheduled time has arrived
	 * (or is already mid-send) and keep sending batches until the list is
	 * done or the time budget for this request is used up.
	 *
	 * When the budget runs out first, a one-off follow-up event is scheduled
	 * a minute later, so a 300 contact list finishes in a few minutes instead
	 * of one batch per hour.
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

		if ( empty( $due ) ) {
			return;
		}

		$max_exec = (int) ini_get( 'max_execution_time' );
		$seconds  = ( $max_exec > 0 ) ? min( 25, max( 5, $max_exec - 5 ) ) : 25;
		$seconds  = (int) apply_filters( 'capf_broadcast_tick_seconds', $seconds );
		$deadline = microtime( true ) + $seconds;
		$more     = false;

		foreach ( $due as $row ) {
			do {
				$result = self::send_batch( (int) $row->id, self::BATCH_SIZE, 'cron' );

				// Stop on errors such as bad credentials, and when another
				// process holds the remaining contacts.
				if ( empty( $result['success'] ) || ( 0 === (int) $result['sent_now'] + (int) $result['failed_now'] ) ) {
					break;
				}

				if ( (int) $result['remaining'] > 0 && microtime( true ) >= $deadline ) {
					$more = true;
					break 2;
				}
			} while ( (int) $result['remaining'] > 0 );
		}

		if ( $more && ! wp_next_scheduled( 'capf_broadcast_tick' ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, 'capf_broadcast_tick' );
		}
	}

	/**
	 * Build the credentials array for a broadcast row - either its own
	 * custom WhatsApp Cloud API app, or the plugin's global Settings.
	 *
	 * @param object $broadcast Row from wp_capf_broadcasts.
	 * @return array
	 */
	private static function get_credentials( $broadcast ): array {
		if ( 'custom' === $broadcast->credentials_mode ) {
			return array(
				'access_token'          => CAPF_WhatsApp_API::decrypt_token( (string) $broadcast->access_token ),
				'phone_number_id'       => $broadcast->phone_number_id,
				'message_type'          => $broadcast->message_type,
				'template_name'         => $broadcast->template_name,
				'template_language'     => $broadcast->template_language,
				'template_no_variables' => (bool) $broadcast->template_no_variables,
				'notify_expiry'         => false,
			);
		}

		$settings = CAPF_WhatsApp_API::get_settings();
		return array(
			'access_token'          => $settings['access_token'] ?? '',
			'phone_number_id'       => $settings['phone_number_id'] ?? '',
			'message_type'          => $broadcast->message_type,
			'template_name'         => $broadcast->template_name,
			'template_language'     => $broadcast->template_language,
			'template_no_variables' => (bool) $broadcast->template_no_variables,
			'notify_expiry'         => true,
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
	 * @param string $trigger      'manual' (Send Now button) or 'cron' (hourly tick) - recorded in run history.
	 * @return array Progress snapshot.
	 */
	public static function send_batch( int $broadcast_id, int $limit = self::BATCH_SIZE, string $trigger = 'manual' ): array {
		global $wpdb;
		$b_table = $wpdb->prefix . 'capf_broadcasts';
		$c_table = $wpdb->prefix . 'capf_broadcast_contacts';

		$broadcast = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $b_table, $broadcast_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( ! $broadcast ) {
			return array(
				'success' => false,
				'message' => __( 'Broadcast not found.', 'captain-funnel' ),
			);
		}

		if ( 'draft' === $broadcast->status || 'completed' === $broadcast->status ) {
			$wpdb->update( $b_table, array( 'status' => 'sending' ), array( 'id' => $broadcast_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		}

		// A request that died in the middle of a send leaves its contacts in the
		// "sending" state. Put the ones untouched for ten minutes back in the queue.
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				"UPDATE %i SET status = 'pending' WHERE broadcast_id = %d AND status = 'sending' AND sent_at < %s",
				$c_table,
				$broadcast_id,
				wp_date( 'Y-m-d H:i:s', time() - 10 * MINUTE_IN_SECONDS )
			)
		);

		$contacts = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare( 'SELECT * FROM %i WHERE broadcast_id = %d AND status = %s ORDER BY id ASC LIMIT %d', $c_table, $broadcast_id, 'pending', max( 1, $limit ) )
		);

		$creds         = self::get_credentials( $broadcast );
		$sent_now      = 0;
		$failed_now    = 0;
		$abort_message = '';
		$message_body  = (string) $broadcast->message_body;
		$is_template   = ( 'text' !== $broadcast->message_type );

		foreach ( $contacts as $contact ) {
			// Claim the contact before sending. If another request (a second
			// tab, a double click or the cron event) already took it, the
			// update affects no row and this request skips it, so nobody is
			// messaged twice.
			$claimed = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->prepare(
					"UPDATE %i SET status = 'sending', sent_at = %s WHERE id = %d AND status = 'pending'",
					$c_table,
					current_time( 'mysql' ),
					$contact->id
				)
			);
			if ( 1 !== (int) $claimed ) {
				continue;
			}

			$personalised = '';

			// E.164 numbers have 7 to 15 digits. Do not send anything else to the API.
			$digits = preg_replace( '/[^0-9]/', '', (string) $contact->phone );
			if ( strlen( $digits ) < 7 || strlen( $digits ) > 15 ) {
				$result = array(
					'success'  => false,
					'response' => __( 'Invalid phone number.', 'captain-funnel' ),
				);
			} else {
				// Allow {name} and {phone} inside the message body/template variables.
				// In template messages "|" separates parameters, so it is not allowed in a name.
				$name         = $is_template ? str_replace( '|', '/', (string) $contact->name ) : (string) $contact->name;
				$personalised = str_replace(
					array( '{name}', '{phone}' ),
					array( $name, $contact->phone ),
					$message_body
				);

				$result = CAPF_WhatsApp_API::send_broadcast_message( $contact->phone, $personalised, $creds );
			}

			// A credentials problem is not the recipient's fault. Put the
			// contact back in the queue and stop, instead of marking the whole
			// list as failed.
			if ( ! $result['success'] && ! empty( $result['fatal'] ) ) {
				$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
					$wpdb->prepare( "UPDATE %i SET status = 'pending', sent_at = NULL WHERE id = %d", $c_table, $contact->id )
				);
				$abort_message = is_string( $result['response'] ?? '' ) ? (string) $result['response'] : '';
				break;
			}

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

			// Record this "event call" in the run history - when it fired,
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

		if ( '' !== $abort_message ) {
			if ( class_exists( 'CAPF_Logger' ) ) {
				CAPF_Logger::log(
					array(
						'order_id'         => 0,
						'customer_phone'   => '',
						'message'          => '',
						'status'           => 'failed',
						'response'         => sprintf(
							/* translators: 1: broadcast name, 2: error message */
							__( 'Broadcast "%1$s" stopped: %2$s', 'captain-funnel' ),
							$broadcast->name,
							$abort_message
						),
						'integration_slug' => 'broadcast',
						'trigger_key'      => sanitize_title( $broadcast->name ),
					)
				);
			}

			return array(
				'success'    => false,
				'message'    => $abort_message,
				'sent_now'   => $sent_now,
				'failed_now' => $failed_now,
				'remaining'  => 0,
			);
		}

		$remaining = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE broadcast_id = %d AND status = %s', $c_table, $broadcast_id, 'pending' )
		);
		$in_flight = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE broadcast_id = %d AND status = %s', $c_table, $broadcast_id, 'sending' )
		);

		// Contacts still being sent by another request keep the broadcast open.
		if ( 0 === $remaining && 0 === $in_flight ) {
			self::finish_broadcast( $broadcast, $b_table, $c_table );
		}

		$fresh = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $b_table, $broadcast_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		return array(
			'success'    => true,
			'sent_now'   => $sent_now,
			'failed_now' => $failed_now,
			'remaining'  => $remaining,
			'status'     => $fresh->status,
			'sent'       => (int) $fresh->sent_count,
			'failed'     => (int) $fresh->failed_count,
			'total'      => (int) $fresh->total_count,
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

		// Recurring (monthly_start / monthly_end) - reset every contact to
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
		// scheduled_at holds local site time, so "now" is compared in the same
		// local timestamp form that strtotime() gives for it.
		$previous  = strtotime( $scheduled_at );
		$now       = current_time( 'timestamp' ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested
		$previous  = $previous ? $previous : $now;
		$time_part = gmdate( 'H:i:s', $previous );

		// Count forward from the month of the run that just finished, not from
		// today. If a long list finished after midnight on the 1st, counting from
		// today would skip a whole month. The loop keeps moving forward until the
		// date is in the future, so a campaign that was paused for months does
		// not fire several times in a row.
		$cursor    = gmdate( 'Y-m-01', $previous );
		$candidate = '';

		for ( $i = 0; $i < 36; $i++ ) {
			$cursor = gmdate( 'Y-m-01', strtotime( $cursor . ' +1 month' ) );
			$day    = ( 'monthly_end' === $recurrence ) ? gmdate( 'Y-m-t', strtotime( $cursor ) ) : $cursor;

			$candidate = $day . ' ' . $time_part;
			if ( strtotime( $candidate ) > $now ) {
				break;
			}
		}

		return $candidate;
	}
}
