<?php
/**
 * Easy Digital Downloads integration.
 *
 * @package captain-funnel
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class CAPF_Integration_EDD
 */
class CAPF_Integration_EDD extends CAPF_Integration_Base {

	/**
	 * {@inheritDoc}
	 */
	public function get_slug(): string {
		return 'edd';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_label(): string {
		return 'Easy Digital Downloads';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_category(): string {
		return 'E-commerce';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_plugin_file(): string {
		return 'easy-digital-downloads/easy-digital-downloads.php|easy-digital-downloads-pro/easy-digital-downloads.php';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_triggers(): array {
		$vars = array(
			'{customer_name}'  => __( 'Customer full name', 'captain-funnel' ),
			'{customer_email}' => __( 'Customer email', 'captain-funnel' ),
			'{order_total}'    => __( 'Order total with currency', 'captain-funnel' ),
			'{payment_id}'     => __( 'EDD payment ID', 'captain-funnel' ),
			'{download_names}' => __( 'Comma-separated product names', 'captain-funnel' ),
			'{license_keys}'   => __( 'License keys if applicable', 'captain-funnel' ),
			'{site_name}'      => __( 'Website name', 'captain-funnel' ),
		);

		return array(
			'edd_purchase_complete' => array(
				'label'       => __( 'Purchase Complete', 'captain-funnel' ),
				'description' => __( 'Fires when EDD payment is complete.', 'captain-funnel' ),
				'variables'   => $vars,
			),
			'edd_payment_failed'    => array(
				'label'       => __( 'Payment Failed', 'captain-funnel' ),
				'description' => __( 'Fires when EDD payment fails.', 'captain-funnel' ),
				'variables'   => $vars,
			),
			'edd_payment_refunded'  => array(
				'label'       => __( 'Payment Refunded', 'captain-funnel' ),
				'description' => __( 'Fires when EDD payment is refunded.', 'captain-funnel' ),
				'variables'   => $vars,
			),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function register_hooks(): void {
		add_action( 'edd_complete_purchase', array( $this, 'on_purchase_complete' ) );

		if ( defined( 'EDD_VERSION' ) && version_compare( EDD_VERSION, '3.0', '>=' ) ) {
			// EDD 3 stores orders in custom tables. edd_update_payment_status is
			// deprecated there, the order status transition is the current hook.
			add_action( 'edd_transition_order_status', array( $this, 'on_order_transition' ), 10, 3 );
		} else {
			add_action( 'edd_update_payment_status', array( $this, 'on_status_update' ), 10, 3 );
		}
	}

	/**
	 * EDD 3: order status changed.
	 *
	 * @param string $old_status Previous status.
	 * @param string $new_status New status.
	 * @param int    $order_id   Order ID.
	 */
	public function on_order_transition( $old_status, $new_status, $order_id ): void {
		$this->on_status_update( (int) $order_id, (string) $new_status, (string) $old_status );
	}

	/**
	 * License keys are secrets, keep them out of the message log.
	 *
	 * @return string[]
	 */
	protected function get_sensitive_variables(): array {
		return array( '{license_keys}' );
	}

	/**
	 * Handle the purchase complete event.
	 *
	 * @param int $payment_id Payment ID.
	 */
	public function on_purchase_complete( int $payment_id ): void {
		$vars  = $this->build_variables( $payment_id );
		$phone = $this->get_customer_phone( $payment_id );
		$this->fire_trigger( 'edd_purchase_complete', $phone, $vars, $payment_id );
	}

	/**
	 * Handle the status update event.
	 *
	 * @param int    $payment_id Payment ID.
	 * @param string $new_status New status.
	 * @param string $old_status Old status.
	 */
	public function on_status_update( int $payment_id, string $new_status, string $old_status ): void {
		$trigger_map = array(
			'failed'   => 'edd_payment_failed',
			'refunded' => 'edd_payment_refunded',
		);

		$trigger_key = $trigger_map[ $new_status ] ?? '';
		if ( empty( $trigger_key ) ) {
			return;
		}

		$vars  = $this->build_variables( $payment_id );
		$phone = $this->get_customer_phone( $payment_id );
		$this->fire_trigger( $trigger_key, $phone, $vars, $payment_id );
	}

	/**
	 * Get customer phone.
	 *
	 * @param int $payment_id Payment ID.
	 * @return string
	 */
	private function get_customer_phone( int $payment_id ): string {
		$phone = edd_get_payment_user_info( $payment_id )['phone'] ?? '';
		return CAPF_WhatsApp_API::normalize_phone( (string) $phone );
	}

	/**
	 * Build variables.
	 *
	 * @param int $payment_id Payment ID.
	 * @return array
	 */
	private function build_variables( int $payment_id ): array {
		$user_info = edd_get_payment_user_info( $payment_id );
		$downloads = edd_get_payment_meta_downloads( $payment_id );

		$download_names = array();
		$license_keys   = array();

		if ( is_array( $downloads ) ) {
			foreach ( $downloads as $dl ) {
				$download_names[] = get_the_title( $dl['id'] ?? 0 );
			}
		}

		// Keys of the licenses issued for this purchase (EDD Software Licensing).
		if ( function_exists( 'edd_software_licensing' ) ) {
			$licensing = edd_software_licensing();
			if ( is_object( $licensing ) && method_exists( $licensing, 'get_licenses_of_purchase' ) ) {
				foreach ( (array) $licensing->get_licenses_of_purchase( $payment_id ) as $license ) {
					$key = is_object( $license ) ? (string) ( $license->key ?? '' ) : '';
					if ( '' !== $key ) {
						$license_keys[] = $key;
					}
				}
			}
		}

		return array(
			'{customer_name}'  => trim( ( $user_info['first_name'] ?? '' ) . ' ' . ( $user_info['last_name'] ?? '' ) ),
			'{customer_email}' => $user_info['email'] ?? '',
			'{order_total}'    => edd_currency_filter( edd_format_amount( edd_get_payment_amount( $payment_id ) ) ),
			'{payment_id}'     => (string) $payment_id,
			'{download_names}' => implode( ', ', $download_names ),
			'{license_keys}'   => implode( ', ', $license_keys ),
		);
	}
}
