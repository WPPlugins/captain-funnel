<?php
/**
 * Bookly integration.
 *
 * @package captain-funnel
 * @license     GPL-2.0-or-later https://www.gnu.org/licenses/gpl-2.0.html
 * @copyright   Copyright (C) 2024 devangvachheta
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class CAPF_Integration_Bookly
 */
class CAPF_Integration_Bookly extends CAPF_Integration_Base {

	/**
	 * {@inheritDoc}
	 */
	public function get_slug(): string {
		return 'bookly';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_label(): string {
		return 'Bookly';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_category(): string {
		return 'Booking Systems';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_plugin_file(): string {
		return 'bookly-responsive-appointment-booking-tool/main.php';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_triggers(): array {
		$vars = $this->get_booking_vars();
		return array(
			'bookly_appointment_created'   => array(
				'label'       => __( 'Appointment Created', 'captain-funnel' ),
				'description' => __( 'Fires when a Bookly appointment is created.', 'captain-funnel' ),
				'variables'   => $vars,
			),
			'bookly_appointment_confirmed' => array(
				'label'       => __( 'Appointment Confirmed', 'captain-funnel' ),
				'description' => __( 'Fires when appointment status becomes approved.', 'captain-funnel' ),
				'variables'   => $vars,
			),
			'bookly_appointment_cancelled' => array(
				'label'       => __( 'Appointment Cancelled', 'captain-funnel' ),
				'description' => __( 'Fires when a Bookly appointment is cancelled.', 'captain-funnel' ),
				'variables'   => $vars,
			),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function register_hooks(): void {
		add_action( 'bookly_appointment_created', array( $this, 'on_created' ) );
		add_action( 'bookly_appointment_status_changed', array( $this, 'on_status_changed' ), 10, 2 );
	}

	/**
	 * Handle the created event.
	 *
	 * @param mixed $appointment Appointment.
	 */
	public function on_created( $appointment ): void {
		$this->handle( $appointment, 'bookly_appointment_created' );
	}

	/**
	 * Handle the status changed event.
	 *
	 * @param mixed  $appointment Appointment.
	 * @param string $status      Status.
	 */
	public function on_status_changed( $appointment, string $status ): void {
		$map     = array(
			'approved'  => 'bookly_appointment_confirmed',
			'cancelled' => 'bookly_appointment_cancelled',
		);
		$trigger = $map[ $status ] ?? '';
		if ( $trigger ) {
			$this->handle( $appointment, $trigger );
		}
	}

	/**
	 * Handle the trigger and send the matching message.
	 *
	 * @param mixed  $appointment Appointment.
	 * @param string $trigger_key Trigger key.
	 */
	private function handle( $appointment, string $trigger_key ): void {
		if ( ! is_object( $appointment ) ) {
			return;
		}

		// Bookly's entity classes differ between versions, so each getter is
		// only called when it exists.
		$phone = CAPF_WhatsApp_API::normalize_phone( (string) $this->safe_call( $appointment, 'getPhone' ) );
		$vars  = array(
			'{customer_name}'  => sanitize_text_field( (string) $this->safe_call( $appointment, 'getCustomerFullName' ) ),
			'{customer_phone}' => $phone,
			'{customer_email}' => sanitize_email( (string) $this->safe_call( $appointment, 'getCustomerEmail' ) ),
			'{service_name}'   => sanitize_text_field( (string) $this->safe_call( $appointment, 'getServiceTitle' ) ),
			'{staff_name}'     => sanitize_text_field( (string) $this->safe_call( $appointment, 'getStaffFullName' ) ),
			'{booking_date}'   => sanitize_text_field( (string) $this->safe_call( $appointment, 'getStartDate' ) ),
			'{booking_time}'   => sanitize_text_field( (string) $this->safe_call( $appointment, 'getStartTime' ) ),
			'{booking_status}' => sanitize_text_field( (string) $this->safe_call( $appointment, 'getStatus' ) ),
		);

		if ( empty( $phone ) ) {
			return;
		}

		$this->fire_trigger( $trigger_key, $phone, $vars );
	}

	/**
	 * Get booking vars.
	 *
	 * @return array
	 */
	private function get_booking_vars(): array {
		return array(
			'{customer_name}'  => __( 'Customer full name', 'captain-funnel' ),
			'{customer_phone}' => __( 'Customer phone', 'captain-funnel' ),
			'{customer_email}' => __( 'Customer email', 'captain-funnel' ),
			'{service_name}'   => __( 'Booked service name', 'captain-funnel' ),
			'{staff_name}'     => __( 'Staff / provider name', 'captain-funnel' ),
			'{booking_date}'   => __( 'Appointment date', 'captain-funnel' ),
			'{booking_time}'   => __( 'Appointment time', 'captain-funnel' ),
			'{booking_status}' => __( 'Appointment status', 'captain-funnel' ),
			'{site_name}'      => __( 'Website name', 'captain-funnel' ),
		);
	}
}
