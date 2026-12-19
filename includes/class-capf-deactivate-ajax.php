<?php
/**
 * Deactivation Feedback - WordPress AJAX Handler for Captain Funnel
 *
 * @package    captain-funnel
 * @subpackage captain-funnel/includes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'CAPF_Deactivate_Ajax' ) ) {

	/**
	 * CAPF_Deactivate_Ajax
	 */
	class CAPF_Deactivate_Ajax {

		/**
		 * Remote API base URL.
		 *
		 * @var string
		 */
		public $api_base = '';

		/**
		 * Singleton instance.
		 *
		 * @var CAPF_Deactivate_Ajax
		 */
		private static $instance;

		/**
		 * Initiator.
		 *
		 * @return CAPF_Deactivate_Ajax
		 */
		public static function get_instance() {
			if ( ! isset( self::$instance ) ) {
				self::$instance = new self();
			}
			return self::$instance;
		}

		/**
		 * Constructor.
		 */
		public function __construct() {
			$this->api_base = defined( 'CAPF_API_BASE' ) ? CAPF_API_BASE : 'https://captain-data-4o8w.onrender.com/api/';
			add_action( 'wp_ajax_capf_deactive_feedback', array( $this, 'handle_feedback' ) );
		}

		/**
		 * Verify request.
		 */
		private function verify_request() {
			check_ajax_referer( 'capf_deactivate_nonce', 'nonce' );

			if ( ! current_user_can( 'activate_plugins' ) ) {
				wp_send_json_error( array( 'message' => 'Unauthorized' ), 403 );
			}
		}

		/**
		 * Handle AJAX feedback submission.
		 */
		public function handle_feedback() {
			$this->verify_request();

			global $wp_version;

			// Skip & Deactivate sends nothing. Site details are only shared when the
			// admin chooses Submit & Deactivate.
			if ( isset( $_POST['like_it'] ) && 'skip' === sanitize_text_field( wp_unslash( $_POST['like_it'] ) ) ) {
				wp_send_json_success();
			}

			$like_it     = isset( $_POST['like_it'] ) ? sanitize_text_field( wp_unslash( $_POST['like_it'] ) ) : 'like';
			$message     = isset( $_POST['message'] ) ? sanitize_textarea_field( wp_unslash( $_POST['message'] ) ) : '';
			$issue_type  = isset( $_POST['issue_type'] ) ? sanitize_text_field( wp_unslash( $_POST['issue_type'] ) ) : '';

			$payload = array(
				'wp_version'     => $wp_version,
				'php_version'    => PHP_VERSION,
				'site_url'       => esc_url( home_url( '/' ) ),
				'like_it'        => $like_it,
				'message'        => $message,
				'issue_type'     => $issue_type,
				'plugin_name'    => 'captain-funnel',
				'plugin_version' => defined( 'CAPF_VERSION' ) ? CAPF_VERSION : '1.3.0',
				'browser'        => $this->get_browser_name(),
				'date'           => gmdate( 'Y-m-d\TH:i:s\Z' ),
			);

			$endpoint = trailingslashit( $this->api_base ) . 'v1/captfyt/deactive';

			// Non-blocking fire-and-forget request
			wp_remote_post(
				$endpoint,
				array(
					'timeout'  => 3,
					'blocking' => false,
					'headers'  => array(
						'Content-Type' => 'application/json',
					),
					'body'     => wp_json_encode( $payload ),
				)
			);

			wp_send_json_success();
		}

		/**
		 * Detect clean browser name.
		 *
		 * @return string
		 */
		private function get_browser_name() {
			$agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';

			if ( empty( $agent ) ) {
				return 'Unknown';
			}

			if ( stripos( $agent, 'Edg' ) !== false ) {
				return 'Edge';
			} elseif ( stripos( $agent, 'Chrome' ) !== false ) {
				return 'Chrome';
			} elseif ( stripos( $agent, 'Safari' ) !== false ) {
				return 'Safari';
			} elseif ( stripos( $agent, 'Firefox' ) !== false ) {
				return 'Firefox';
			} elseif ( stripos( $agent, 'Opera' ) !== false || stripos( $agent, 'OPR' ) !== false ) {
				return 'Opera';
			}

			return 'Other';
		}
	}
}
