<?php
/**
 * Privacy integration - policy text, personal data exporter and eraser.
 *
 * The message log stores recipient phone numbers and message text. This class
 * lets site owners answer export and erase requests made through
 * Tools → Export Personal Data / Erase Personal Data.
 *
 * @package captain-funnel
 * @license     GPL-2.0-or-later https://www.gnu.org/licenses/gpl-2.0.html
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class CAPF_Privacy
 */
class CAPF_Privacy {

	/**
	 * Rows handled per exporter page.
	 */
	const PER_PAGE = 50;

	/**
	 * Register hooks.
	 */
	public function init() {
		add_action( 'admin_init', array( $this, 'add_policy_content' ) );
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'register_eraser' ) );
	}

	/**
	 * Suggested privacy policy text.
	 */
	public function add_policy_content() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}

		$days = (int) apply_filters( 'capf_log_retention_days', 90 );

		$text  = '<h3>' . esc_html__( 'WhatsApp messages', 'captain-funnel' ) . '</h3>';
		$text .= '<p>' . esc_html__( 'When an order, a form submission or another event on this site triggers a WhatsApp message, the recipient phone number, the message text and any values inserted into it (for example a name or an order number) are sent to the WhatsApp Cloud API provided by Meta Platforms, Inc. so that the message can be delivered.', 'captain-funnel' ) . '</p>';
		$text .= '<p>' . esc_html__( 'The site keeps a log of these messages in its database. Each entry contains the phone number, the message text, the delivery status and the response returned by the API.', 'captain-funnel' ) . '</p>';

		$text .= '<p>' . esc_html__( 'The plugin author runs a small service that receives information only through three optional features, after an administrator action: the welcome screen (site details, only when Continue is clicked), the rating prompt (the rating, and site details only with the consent box ticked) and the deactivation feedback form (the answer and site details, only when Submit and Deactivate is clicked). No information about visitors or customers is sent.', 'captain-funnel' ) . '</p>';

		if ( $days > 0 ) {
			$text .= '<p>' . esc_html(
				sprintf(
					/* translators: %d: number of days */
					__( 'Log entries are deleted automatically after %d days.', 'captain-funnel' ),
					$days
				)
			) . '</p>';
		} else {
			$text .= '<p>' . esc_html__( 'Log entries are kept until they are deleted by a site administrator.', 'captain-funnel' ) . '</p>';
		}

		wp_add_privacy_policy_content( 'Captain Funnel', wp_kses_post( $text ) );
	}

	/**
	 * Register the exporter.
	 *
	 * @param array $exporters Registered exporters.
	 * @return array
	 */
	public function register_exporter( $exporters ) {
		$exporters['captain-funnel'] = array(
			'exporter_friendly_name' => __( 'Captain Funnel WhatsApp messages', 'captain-funnel' ),
			'callback'               => array( $this, 'export_data' ),
		);

		return $exporters;
	}

	/**
	 * Register the eraser.
	 *
	 * @param array $erasers Registered erasers.
	 * @return array
	 */
	public function register_eraser( $erasers ) {
		$erasers['captain-funnel'] = array(
			'eraser_friendly_name' => __( 'Captain Funnel WhatsApp messages', 'captain-funnel' ),
			'callback'             => array( $this, 'erase_data' ),
		);

		return $erasers;
	}

	/**
	 * Export log entries that belong to an email address.
	 *
	 * @param string $email_address Email address of the requester.
	 * @param int    $page          Page number, starting at 1.
	 * @return array
	 */
	public function export_data( $email_address, $page = 1 ) {
		global $wpdb;

		$page   = max( 1, (int) $page );
		$phones = $this->get_phones_for_email( (string) $email_address );
		$items  = array();
		$rows   = array();

		if ( ! empty( $phones ) ) {
			list( $where, $args ) = $this->build_where( $phones );

			$args = array_merge( array( $wpdb->prefix . 'capf_logs' ), $args, array( self::PER_PAGE, ( $page - 1 ) * self::PER_PAGE ) );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE {$where} ORDER BY id ASC LIMIT %d OFFSET %d", $args ) );
		}

		foreach ( $rows as $row ) {
			$items[] = array(
				'group_id'    => 'capf-messages',
				'group_label' => __( 'WhatsApp messages', 'captain-funnel' ),
				'item_id'     => 'capf-log-' . (int) $row->id,
				'data'        => array(
					array(
						'name'  => __( 'Phone number', 'captain-funnel' ),
						'value' => $row->customer_phone,
					),
					array(
						'name'  => __( 'Message', 'captain-funnel' ),
						'value' => $row->message,
					),
					array(
						'name'  => __( 'Status', 'captain-funnel' ),
						'value' => $row->status,
					),
					array(
						'name'  => __( 'Date', 'captain-funnel' ),
						'value' => $row->created_at,
					),
				),
			);
		}

		return array(
			'data' => $items,
			'done' => count( $rows ) < self::PER_PAGE,
		);
	}

	/**
	 * Erase log entries that belong to an email address.
	 *
	 * @param string $email_address Email address of the requester.
	 * @param int    $page          Page number (unused, everything is erased in one pass).
	 * @return array
	 */
	public function erase_data( $email_address, $page = 1 ) {
		global $wpdb;

		unset( $page );

		$phones  = $this->get_phones_for_email( (string) $email_address );
		$removed = 0;

		if ( ! empty( $phones ) ) {
			list( $where, $args ) = $this->build_where( $phones );

			$args = array_merge( array( $wpdb->prefix . 'capf_logs' ), $args );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			$removed = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE {$where}", $args ) );
		}

		return array(
			'items_removed'  => $removed > 0,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
	}

	/**
	 * Phone numbers linked to an email address: the account's billing phone
	 * and the billing phone of WooCommerce orders placed with that email.
	 *
	 * @param string $email Email address.
	 * @return string[] Digits only.
	 */
	private function get_phones_for_email( string $email ): array {
		$email = sanitize_email( $email );
		if ( '' === $email ) {
			return array();
		}

		$phones = array();

		$user = get_user_by( 'email', $email );
		if ( $user ) {
			$phones[] = (string) get_user_meta( $user->ID, 'billing_phone', true );
		}

		if ( function_exists( 'wc_get_orders' ) ) {
			$orders = wc_get_orders(
				array(
					'billing_email' => $email,
					'limit'         => 100,
					'return'        => 'objects',
				)
			);
			foreach ( (array) $orders as $order ) {
				$phones[] = (string) $order->get_billing_phone();
			}
		}

		$clean = array();
		foreach ( $phones as $phone ) {
			$digits = preg_replace( '/[^0-9]/', '', $phone );
			if ( strlen( $digits ) >= 7 ) {
				$clean[] = $digits;
			}
		}

		return array_values( array_unique( $clean ) );
	}

	/**
	 * Build the WHERE clause for a list of phone numbers.
	 *
	 * Logged numbers can be stored with or without the country code, so the
	 * match is on the last nine digits (or the whole number when shorter).
	 *
	 * @param string[] $phones Digits only phone numbers.
	 * @return array{0:string,1:string[]} WHERE clause with placeholders and its arguments.
	 */
	private function build_where( array $phones ): array {
		global $wpdb;

		$parts = array();
		$args  = array();

		foreach ( $phones as $phone ) {
			$tail    = substr( $phone, -9 );
			$parts[] = 'customer_phone LIKE %s';
			$args[]  = '%' . $wpdb->esc_like( $tail );
		}

		return array( '(' . implode( ' OR ', $parts ) . ')', $args );
	}
}
