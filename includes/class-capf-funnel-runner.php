<?php
/**
 * Funnel Runner - schedules and processes funnel steps.
 *
 * @package captain-funnel
 * @license     GPL-2.0-or-later https://www.gnu.org/licenses/gpl-2.0.html
 * @copyright   Copyright (C) 2024 devangvachheta
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class CAPF_Funnel_Runner
 */
class CAPF_Funnel_Runner {

	/**
	 * Register hooks.
	 */
	public function init() {
		add_action( 'capf_process_scheduled_messages', array( $this, 'process_scheduled_messages' ) );

		// Fix: actual outbound send for triggers fired via fire_trigger()/
		// notify_admin() - decoupled from the checkout/form-submit request
		// that fired them. Not WC-gated: form integrations (CF7, WPForms,
		// etc.) use this path too.
		add_action( 'capf_dispatch_message', array( $this, 'dispatch_message' ), 10, 4 );

		if ( ! function_exists( 'WC' ) ) {
			return;
		}

		// Fires after every order status change (from WooCommerce integration).
		add_action( 'capf_order_completed_trigger', array( $this, 'maybe_run_funnels' ), 10, 2 );
		add_action( 'capf_send_funnel_step', array( $this, 'send_funnel_step_message' ), 10, 2 );
	}

	/**
	 * Called after every WooCommerce order status change.
	 * Checks if any active funnel matches the trigger_event and schedules its steps.
	 *
	 * @param int      $order_id Order ID.
	 * @param WC_Order $order    Order object.
	 */
	public function maybe_run_funnels( int $order_id, $order ): void {
		if ( ! is_a( $order, 'WC_Abstract_Order' ) ) {
			$order = wc_get_order( $order_id );
		}
		if ( ! is_a( $order, 'WC_Abstract_Order' ) ) {
			return;
		}

		// Current order status → trigger key (same as WooCommerce integration).
		$status_map = array(
			'pending'    => 'wc_order_pending',
			'processing' => 'wc_order_processing',
			'on-hold'    => 'wc_order_on_hold',
			'completed'  => 'wc_order_completed',
			'cancelled'  => 'wc_order_cancelled',
			'refunded'   => 'wc_order_refunded',
			'failed'     => 'wc_order_failed',
		);

		$current_status = $order->get_status();
		$trigger_key    = $status_map[ $current_status ] ?? '';

		if ( empty( $trigger_key ) ) {
			return;
		}

		// Find active funnels that match this trigger_event.
		$funnels = $this->get_active_funnels_by_trigger( $trigger_key );
		if ( empty( $funnels ) ) {
			return;
		}

		foreach ( $funnels as $funnel ) {
			$this->schedule_funnel_steps( (int) $funnel->id, $order_id );
		}
	}

	/**
	 * Schedule individual funnel steps as WP-Cron single events.
	 *
	 * @param int $funnel_id Funnel ID.
	 * @param int $order_id  Order ID.
	 */
	private function schedule_funnel_steps( int $funnel_id, int $order_id ): void {
		global $wpdb;

		$table = $wpdb->prefix . 'capf_funnel_steps';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$steps = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE funnel_id = %d AND status = 'active' ORDER BY sort_order ASC",
				$table,
				$funnel_id
			)
		);

		if ( empty( $steps ) ) {
			return;
		}

		$cumulative_delay = 0;

		foreach ( $steps as $step ) {
			$delay_seconds     = $this->delay_to_seconds( (int) $step->delay_value, $step->delay_unit );
			$cumulative_delay += $delay_seconds;
			$send_at           = time() + $cumulative_delay;

			wp_schedule_single_event(
				$send_at,
				'capf_send_funnel_step',
				array( $order_id, (int) $step->id )
			);
		}
	}

	/**
	 * Send a single funnel step message (called by WP-Cron).
	 *
	 * @param int $order_id WooCommerce order ID.
	 * @param int $step_id  Funnel step row ID.
	 */
	public function send_funnel_step_message( int $order_id, int $step_id ): void {
		global $wpdb;

		// Fetch step from DB, joined to its funnel for integration_slug -
		// Fix: previously omitted, so funnel steps always used the global
		// message-type/template settings instead of the funnel's own
		// integration's override.
		$step = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				'SELECT fs.message_template, fs.status AS step_status, f.integration_slug, f.status AS funnel_status, f.trigger_event FROM %i fs LEFT JOIN %i f ON fs.funnel_id = f.id WHERE fs.id = %d',
				$wpdb->prefix . 'capf_funnel_steps',
				$wpdb->prefix . 'capf_funnels',
				$step_id
			)
		);

		if ( ! $step || empty( $step->message_template ) ) {
			return;
		}

		// The funnel or the step may have been paused or deleted since this
		// event was queued.
		if ( 'active' !== $step->step_status || 'active' !== $step->funnel_status ) {
			return;
		}

		$order = wc_get_order( $order_id );
		if ( ! is_a( $order, 'WC_Abstract_Order' ) ) {
			return;
		}

		// Do not send follow-ups for an order that has since been cancelled,
		// refunded or has failed, unless that is the status this funnel is for.
		$current_status = $order->get_status();
		if ( in_array( $current_status, array( 'cancelled', 'refunded', 'failed' ), true )
			&& 'wc_order_' . str_replace( '-', '_', $current_status ) !== $step->trigger_event ) {
			return;
		}

		$wc_int = new CAPF_Integration_WooCommerce();
		$phone  = CAPF_WhatsApp_API::normalize_phone( (string) $order->get_billing_phone(), $wc_int->get_order_calling_code( $order ) );
		if ( empty( $phone ) ) {
			return;
		}

		// Replace variables in message template. In a pipe separated template
		// message a "|" inside a value would split it into extra parameters.
		$vars = $wc_int->build_variables( $order );
		if ( false !== strpos( $step->message_template, '|' ) ) {
			$vars = array_map(
				static function ( $value ) {
					return str_replace( '|', '/', (string) $value );
				},
				$vars
			);
		}
		$message = str_replace( array_keys( $vars ), array_values( $vars ), $step->message_template );

		// Add {site_name} support.
		$message = str_replace( '{site_name}', CAPF_WhatsApp_API::get_site_name(), $message );

		$result = CAPF_WhatsApp_API::send_message( $phone, $message, (string) ( $step->integration_slug ?? '' ) );

		CAPF_Logger::log(
			array(
				'order_id'       => $order_id,
				'customer_phone' => $phone,
				'message'        => $message,
				'status'         => $result['success'] ? 'sent' : 'failed',
				'response'       => $result['response'],
			)
		);
	}

	/**
	 * Placeholder hook for future batch processing.
	 */
	public function process_scheduled_messages(): void {
		do_action( 'capf_batch_process' );
	}

	/**
	 * Perform the actual WhatsApp Cloud API call for a message that was
	 * logged as 'pending' by CAPF_Integration_Base::fire_trigger() /
	 * notify_admin(), then update that log entry with the real result.
	 *
	 * Runs on WP-Cron, so retry/back-off delays inside
	 * CAPF_WhatsApp_API::send_message() never block the request that
	 * originally triggered the notification.
	 *
	 * @param int          $log_id            Log row ID to update.
	 * @param string       $phone             Recipient phone.
	 * @param string       $message           Message body.
	 * @param string|array $slug_or_settings  Either an integration slug (string - old behaviour,
	 *                                        used by Funnels/admin notifications/test messages,
	 *                                        resolves message settings from the per-integration
	 *                                        option), or an already-resolved named-template
	 *                                        settings array (message_type/template_name/
	 *                                        template_language/template_no_variables - used by
	 *                                        the per-form named-template trigger path).
	 */
	public function dispatch_message( int $log_id, string $phone, string $message, $slug_or_settings = '' ): void {
		// Guard against WP-Cron firing this exact scheduled event more than
		// once - a known WP-Cron quirk under concurrent/overlapping requests
		// where the same event runs twice before it's removed from the
		// schedule. Without this, a single trigger with exactly one log row
		// can still result in two real outbound WhatsApp sends, since
		// update_status() below is idempotent (an UPDATE by id) and would
		// never reveal that the send itself ran twice.
		if ( $log_id ) {
			$guard_key = 'capf_dispatch_sent_' . $log_id;
			if ( get_transient( $guard_key ) ) {
				return;
			}
			set_transient( $guard_key, 1, MINUTE_IN_SECONDS );
		}

		$result = is_array( $slug_or_settings )
			? CAPF_WhatsApp_API::send_message_with_settings( $phone, $message, $slug_or_settings )
			: CAPF_WhatsApp_API::send_message( $phone, $message, (string) $slug_or_settings );

		if ( $log_id ) {
			CAPF_Logger::update_status( $log_id, $result['success'] ? 'sent' : 'failed', $result['response'] );
		}
	}

	/**
	 * Get active funnels matching a trigger_event key.
	 *
	 * @param string $trigger_key Trigger key, e.g. 'wc_order_processing'.
	 * @return array
	 */
	private function get_active_funnels_by_trigger( string $trigger_key ): array {
		global $wpdb;
		$table = $wpdb->prefix . 'capf_funnels';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE trigger_event = %s AND status = 'active'",
				$table,
				$trigger_key
			)
		);
	}

	/**
	 * Convert delay value + unit to seconds.
	 *
	 * @param int    $value Delay amount.
	 * @param string $unit  'minutes', 'hours', 'days', or 'weeks'.
	 * @return int
	 */
	private function delay_to_seconds( int $value, string $unit ): int {
		switch ( $unit ) {
			case 'minutes':
				return $value * MINUTE_IN_SECONDS;
			case 'hours':
				return $value * HOUR_IN_SECONDS;
			case 'weeks':
				return $value * WEEK_IN_SECONDS;
			case 'days':
			default:
				return $value * DAY_IN_SECONDS;
		}
	}
}
