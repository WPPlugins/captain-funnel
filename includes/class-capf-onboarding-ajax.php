<?php
/**
 * Onboarding - WordPress AJAX Handler
 *
 * Handles the server-side AJAX action for the first-run onboarding modal.
 * On "Continue": saves the per-user dismiss flag and proxies basic site
 * environment info (including `plugin_name`) to the Captain Data API via a
 * non-blocking wp_safe_remote_post() call.
 * On "Skip": only saves the dismiss flag without sending site telemetry.
 *
 * Actions registered:
 *   capf_onboarding_dismiss - main handler (nonce: capf_onboarding_nonce)
 *
 * @package    captain-funnel
 * @subpackage captain-funnel/includes
 * @since      1.8.2
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'CAPF_Onboarding_Ajax' ) ) {

	/**
	 * CAPF_Onboarding_Ajax
	 *
	 * Registers the onboarding dismiss AJAX action and proxies optional
	 * basic site info to the Captain Data onboarding API.
	 *
	 * @since 1.3.0
	 */
	class CAPF_Onboarding_Ajax {

		/**
		 * Singleton instance.
		 *
		 * @since 1.3.0
		 * @var CAPF_Onboarding_Ajax|null
		 */
		private static $instance = null;

		/**
		 * Initiator - returns the single instance.
		 *
		 * @since  1.8.2
		 *
		 * @return CAPF_Onboarding_Ajax
		 */
		public static function get_instance() {
			if ( null === self::$instance ) {
				self::$instance = new self();
			}
			return self::$instance;
		}

		/**
		 * Constructor - register AJAX hook.
		 *
		 * @since 1.3.0
		 */
		public function __construct() {
			add_action( 'wp_ajax_capf_onboarding_dismiss', array( $this, 'handle_dismiss' ) );
		}

		/**
		 * AJAX handler: dismiss the onboarding popup.
		 *
		 * Verifies the nonce and capability, saves the per-user dismiss flag,
		 * and - when send_data is '1' - fires a non-blocking POST to the
		 * Captain Data onboarding API with basic site info.
		 *
		 * @since 1.3.0
		 *
		 * @return void Terminates with wp_send_json_success / wp_send_json_error.
		 */
		public function handle_dismiss() {
			check_ajax_referer( 'capf_onboarding_nonce', 'nonce' );

			if ( ! current_user_can( 'manage_options' ) ) {
				wp_send_json_error( array( 'message' => 'Unauthorized.' ), 403 );
			}

			$current_user_id = get_current_user_id();

			if ( ! $current_user_id ) {
				wp_send_json_error( array( 'message' => 'User not logged in.' ), 401 );
			}

			$send_data = isset( $_POST['send_data'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['send_data'] ) );

			if ( $send_data ) {
				$this->send_onboarding_data();
			}

			update_user_meta( $current_user_id, 'capf_onboarding_dismissed', '1' );

			wp_send_json_success( array( 'message' => 'Onboarding dismissed.' ) );
		}

		/**
		 * Collect basic site info and POST it to the Captain Data onboarding API.
		 *
		 * Uses wp_safe_remote_post() with blocking=false so the HTTP call never
		 * delays the admin AJAX response. Failures are silently ignored.
		 *
		 * @since 1.3.0
		 *
		 * @return void
		 */
		private function send_onboarding_data() {
			global $wp_version;

			$server_software = isset( $_SERVER['SERVER_SOFTWARE'] )
				? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) )
				: '';

			$site_data = array(
				'wp_version'  => $wp_version,
				'php_version' => PHP_VERSION,
				'site_url'    => esc_url( home_url( '/' ) ),
				'site_lang'   => get_bloginfo( 'language' ),
				'web_server'  => $server_software,
				'plugin_name' => 'captain-funnel',
				'date'        => gmdate( 'Y-m-d\TH:i:s\Z' ),
			);

			if ( defined( 'CAPF_API_BASE' ) ) {
				wp_safe_remote_post(
					trailingslashit( CAPF_API_BASE ) . 'v1/captfyt/onboarding',
					array(
						'headers'  => array( 'Content-Type' => 'application/json' ),
						'body'     => wp_json_encode( $site_data ),
						'timeout'  => 3,
						'blocking' => false,
					)
				);
			}
		}
	}
}
