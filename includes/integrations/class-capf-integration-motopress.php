<?php
/**
 * MotoPress Hotel Booking integration.
 *
 * @package captain-funnel
 * @license     GPL-2.0-or-later https://www.gnu.org/licenses/gpl-2.0.html
 * @copyright   Copyright (C) 2024 devangvachheta
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class CAPF_Integration_MotoPress
 */
class CAPF_Integration_MotoPress extends CAPF_Integration_Base {

	/**
	 * {@inheritDoc}
	 */
	public function get_slug(): string {
		return 'motopress';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_label(): string {
		return 'MotoPress Booking';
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
		return 'motopress-hotel-booking/motopress-hotel-booking.php';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_triggers(): array {
		$vars = array(
			'{customer_name}'  => __( 'Guest full name', 'captain-funnel' ),
			'{customer_phone}' => __( 'Guest phone', 'captain-funnel' ),
			'{customer_email}' => __( 'Guest email', 'captain-funnel' ),
			'{accommodation}'  => __( 'Accommodation / room name', 'captain-funnel' ),
			'{check_in}'       => __( 'Check-in date', 'captain-funnel' ),
			'{check_out}'      => __( 'Check-out date', 'captain-funnel' ),
			'{booking_total}'  => __( 'Booking total price', 'captain-funnel' ),
			'{site_name}'      => __( 'Website name', 'captain-funnel' ),
		);

		return array(
			'mphb_booking_confirmed' => array(
				'label'       => __( 'Booking Confirmed', 'captain-funnel' ),
				'description' => __( 'Fires when MotoPress booking is confirmed.', 'captain-funnel' ),
				'variables'   => $vars,
			),
			'mphb_booking_cancelled' => array(
				'label'       => __( 'Booking Cancelled', 'captain-funnel' ),
				'description' => __( 'Fires when MotoPress booking is cancelled.', 'captain-funnel' ),
				'variables'   => $vars,
			),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function register_hooks(): void {
		add_action( 'mphb_booking_confirmed', array( $this, 'on_confirmed' ) );
		add_action( 'mphb_booking_cancelled', array( $this, 'on_cancelled' ) );
	}

	/**
	 * Handle the confirmed event.
	 *
	 * @param mixed $booking Booking.
	 */
	public function on_confirmed( $booking ): void {
		$this->handle( $booking, 'mphb_booking_confirmed' );
	}

	/**
	 * Handle the cancelled event.
	 *
	 * @param mixed $booking Booking.
	 */
	public function on_cancelled( $booking ): void {
		$this->handle( $booking, 'mphb_booking_cancelled' );
	}

	/**
	 * Handle the trigger and send the matching message.
	 *
	 * @param mixed  $booking     Booking.
	 * @param string $trigger_key Trigger key.
	 */
	private function handle( $booking, string $trigger_key ): void {
		if ( ! method_exists( $booking, 'getCustomer' ) ) {
			return;
		}
		$customer = $booking->getCustomer();
		$phone    = preg_replace( '/[^0-9]/', '', method_exists( $customer, 'getPhone' ) ? $customer->getPhone() : '' );

		$reserved = $booking->getReservedAccommodations();
		$acc_name = '';
		if ( ! empty( $reserved ) ) {
			$first    = reset( $reserved );
			$acc_name = $first->getAccommodationType() ? $first->getAccommodationType()->getTitle() : '';
		}

		$vars = array(
			'{customer_name}'  => sanitize_text_field( $customer->getName() ?? '' ),
			'{customer_phone}' => $phone,
			'{customer_email}' => sanitize_email( method_exists( $customer, 'getEmail' ) ? $customer->getEmail() : '' ),
			'{accommodation}'  => sanitize_text_field( $acc_name ),
			'{check_in}'       => sanitize_text_field( $booking->getCheckInDate() ? $booking->getCheckInDate()->format( 'Y-m-d' ) : '' ),
			'{check_out}'      => sanitize_text_field( $booking->getCheckOutDate() ? $booking->getCheckOutDate()->format( 'Y-m-d' ) : '' ),
			'{booking_total}'  => sanitize_text_field( (string) $booking->getTotalPrice() ),
		);

		if ( empty( $phone ) ) {
			return;
		}
		$this->fire_trigger( $trigger_key, $phone, $vars );
	}
}
