<?php
/**
 * Amelia Booking integration.
 *
 * @package captain-funnel
 * @license     GPL-2.0-or-later https://www.gnu.org/licenses/gpl-2.0.html
 * @copyright   Copyright (C) 2024 devangvachheta
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class CAPF_Integration_Amelia
 */
class CAPF_Integration_Amelia extends CAPF_Integration_Base {

	/**
	 * {@inheritDoc}
	 */
	public function get_slug(): string {
		return 'amelia';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_label(): string {
		return 'Amelia';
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
		return 'ameliabooking/ameliabooking.php';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_triggers(): array {
		$vars = array(
			'{customer_name}'  => __( 'Customer full name', 'captain-funnel' ),
			'{customer_phone}' => __( 'Customer phone', 'captain-funnel' ),
			'{customer_email}' => __( 'Customer email', 'captain-funnel' ),
			'{service_name}'   => __( 'Service name', 'captain-funnel' ),
			'{employee_name}'  => __( 'Employee / staff name', 'captain-funnel' ),
			'{booking_date}'   => __( 'Booking start date & time', 'captain-funnel' ),
			'{booking_status}' => __( 'Booking status', 'captain-funnel' ),
			'{site_name}'      => __( 'Website name', 'captain-funnel' ),
		);

		return array(
			'amelia_booking_added'     => array(
				'label'       => __( 'Booking Added', 'captain-funnel' ),
				'description' => __( 'Fires when a new Amelia booking is made.', 'captain-funnel' ),
				'variables'   => $vars,
			),
			'amelia_booking_approved'  => array(
				'label'       => __( 'Booking Approved', 'captain-funnel' ),
				'description' => __( 'Fires when Amelia booking is approved.', 'captain-funnel' ),
				'variables'   => $vars,
			),
			'amelia_booking_cancelled' => array(
				'label'       => __( 'Booking Cancelled', 'captain-funnel' ),
				'description' => __( 'Fires when Amelia booking is cancelled.', 'captain-funnel' ),
				'variables'   => $vars,
			),
			'amelia_booking_rejected'  => array(
				'label'       => __( 'Booking Rejected', 'captain-funnel' ),
				'description' => __( 'Fires when Amelia booking is rejected.', 'captain-funnel' ),
				'variables'   => $vars,
			),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function register_hooks(): void {
		add_action( 'amelia_booking_added', array( $this, 'on_booking_event' ), 10, 2 );
		add_action( 'amelia_booking_approved', array( $this, 'on_booking_event' ), 10, 2 );
		add_action( 'amelia_booking_cancelled', array( $this, 'on_booking_event' ), 10, 2 );
		add_action( 'amelia_booking_rejected', array( $this, 'on_booking_event' ), 10, 2 );
	}

	/**
	 * Handle a booking event.
	 *
	 * @param array $booking     Booking.
	 * @param array $appointment Appointment.
	 */
	public function on_booking_event( array $booking, array $appointment ): void {
		$current_filter = current_filter();
		$trigger_key    = str_replace( 'amelia_', 'amelia_booking_', '' );
		$trigger_key    = $current_filter; // Use the hook name directly as trigger key.

		$phone = preg_replace( '/[^0-9]/', '', $booking['phone'] ?? '' );
		$vars  = array(
			'{customer_name}'  => sanitize_text_field( trim( ( $booking['firstName'] ?? '' ) . ' ' . ( $booking['lastName'] ?? '' ) ) ),
			'{customer_phone}' => $phone,
			'{customer_email}' => sanitize_email( $booking['info']['email'] ?? '' ),
			'{service_name}'   => sanitize_text_field( $appointment['service']['name'] ?? '' ),
			'{employee_name}'  => sanitize_text_field( trim( ( $appointment['employee']['firstName'] ?? '' ) . ' ' . ( $appointment['employee']['lastName'] ?? '' ) ) ),
			'{booking_date}'   => sanitize_text_field( $appointment['bookingStart'] ?? '' ),
			'{booking_status}' => sanitize_text_field( $booking['status'] ?? '' ),
		);

		if ( empty( $phone ) ) {
			return;
		}

		$this->fire_trigger( $current_filter, $phone, $vars );
	}
}
