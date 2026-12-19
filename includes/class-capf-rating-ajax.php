<?php
/**
 * Rating Prompt AJAX Handler for Captain Funnel.
 *
 * @package    captain-funnel
 * @subpackage captain-funnel/includes
 * @since      1.3.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'CAPF_Rating_Ajax' ) ) {

	/**
	 * Class CAPF_Rating_Ajax
	 */
	class CAPF_Rating_Ajax {

		/**
		 * Singleton instance.
		 *
		 * @var CAPF_Rating_Ajax
		 */
		private static $instance = null;

		/**
		 * Initiator.
		 *
		 * @return CAPF_Rating_Ajax
		 */
		public static function get_instance() {
			if ( null === self::$instance ) {
				self::$instance = new self();
			}
			return self::$instance;
		}

		/**
		 * Constructor.
		 */
		public function __construct() {
			add_action( 'wp_ajax_capf_submit_rating', array( $this, 'submit_rating' ) );
			add_action( 'wp_ajax_capf_dismiss_rating', array( $this, 'dismiss_rating' ) );
		}

		/**
		 * Handle rating submission via AJAX.
		 *
		 * @return void
		 */
		public function submit_rating() {
			check_ajax_referer( 'capf_rating_nonce', 'nonce' );

			if ( ! current_user_can( 'manage_options' ) ) {
				wp_send_json_error( array( 'message' => 'Unauthorized' ), 403 );
			}

			$rating   = isset( $_POST['rating'] ) ? absint( $_POST['rating'] ) : 0;
			$consent  = isset( $_POST['consent'] ) && '1' === $_POST['consent'];
			$feedback = isset( $_POST['feedback'] ) ? sanitize_textarea_field( wp_unslash( $_POST['feedback'] ) ) : '';

			if ( $rating < 1 || $rating > 5 ) {
				wp_send_json_error( array( 'message' => 'Invalid rating value' ) );
			}

			global $wp_version;

			$payload = array(
				'rating'         => $rating,
				'plugin_name'    => 'captain-funnel',
				'plugin_version' => defined( 'CAPF_VERSION' ) ? CAPF_VERSION : '1.3.0',
			);

			if ( ! empty( $feedback ) ) {
				$payload['feedback'] = $feedback;
			}

			if ( $consent ) {
				$current_user = wp_get_current_user();
				$user_email   = ( $current_user && ! empty( $current_user->user_email ) ) ? $current_user->user_email : get_option( 'admin_email' );

				$payload['site_url']    = esc_url( home_url( '/' ) );
				$payload['email']       = sanitize_email( $user_email );
				$payload['wp_version']  = $wp_version;
				$payload['php_version'] = PHP_VERSION;
			}

			if ( defined( 'CAPF_API_BASE' ) ) {
				wp_safe_remote_post(
					CAPF_API_BASE . 'v1/rating',
					array(
						'headers'  => array( 'Content-Type' => 'application/json' ),
						'body'     => wp_json_encode( $payload ),
						'timeout'  => 3,
						'blocking' => false,
					)
				);
			}

			update_option( 'capf_rating_submitted', time() );

			wp_send_json_success( array( 'message' => 'Rating submitted successfully' ) );
		}

		/**
		 * Handle dismiss.
		 *
		 * @return void
		 */
		public function dismiss_rating() {
			check_ajax_referer( 'capf_rating_nonce', 'nonce' );

			if ( ! current_user_can( 'manage_options' ) ) {
				wp_send_json_error( array( 'message' => 'Unauthorized' ), 403 );
			}

			$type = isset( $_POST['type'] ) ? sanitize_key( $_POST['type'] ) : 'later';

			if ( 'never' === $type ) {
				update_option( 'capf_rating_dismissed_never', 1 );
			} else {
				$current_count = (int) get_option( 'capf_rating_dismiss_count', 0 );
				update_option( 'capf_rating_dismiss_count', $current_count + 1 );
				update_option( 'capf_rating_dismissed_later', time() );
				update_option( 'capf_rating_dismissed_version', defined( 'CAPF_VERSION' ) ? CAPF_VERSION : '1.3.0' );
			}

			wp_send_json_success( array( 'message' => 'Dismissed' ) );
		}
	}
}
