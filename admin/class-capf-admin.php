<?php
/**
 * Admin - registers menu pages, enqueues React app, handles unified AJAX.
 *
 * @package captain-funnel
 * @license     GPL-2.0-or-later https://www.gnu.org/licenses/gpl-2.0.html
 * @copyright   Copyright (C) 2024 devangvachheta
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class CAPF_Admin
 */
class CAPF_Admin {

	/**
	 * Register all admin hooks.
	 */
	public function init() {
		// Menu registration now lives in its own class - see
		// admin/wp-menu/class-capf-menu.php - instantiated from the loader
		// alongside this one.
		add_action( 'admin_init', array( $this, 'maybe_redirect_after_activation' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'wp_ajax_capf_react_ajax', array( $this, 'handle_react_ajax' ) );
		add_action( 'admin_notices', array( $this, 'maybe_render_token_decryption_warning' ) );
	}

	/**
	 * Display warning notice if stored WhatsApp token could not be decrypted.
	 *
	 * Occurs when WordPress AUTH_KEY / salt changes, invalidating AES ciphertext.
	 *
	 * @return void
	 */
	public function maybe_render_token_decryption_warning() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( ! get_transient( 'capf_token_decryption_failed' ) ) {
			return;
		}
		$settings_url = admin_url( 'admin.php?page=capf-dashboard#/settings' );
		?>
		<div class="notice notice-error is-dismissible">
			<p>
				<strong><?php esc_html_e( 'Captain Funnel Notice:', 'captain-funnel' ); ?></strong>
				<?php
				printf(
					/* translators: %s: link to Captain Funnel Settings */
					esc_html__( 'The saved WhatsApp Access Token could not be decrypted because your WordPress security keys (AUTH_KEY) have changed. Please %s to resume WhatsApp automations.', 'captain-funnel' ),
					'<a href="' . esc_url( $settings_url ) . '">' . esc_html__( 're-enter and save your token in Settings', 'captain-funnel' ) . '</a>'
				);
				?>
			</p>
		</div>
		<?php
	}

	/**
	 * Redirect to Integrations on initial activation.
	 *
	 * @return void
	 */
	public function maybe_redirect_after_activation() {
		if ( get_transient( 'capf_activation_redirect' ) ) {
			delete_transient( 'capf_activation_redirect' );
			if ( ! isset( $_GET['activate-multi'] ) && current_user_can( 'manage_options' ) ) {
				wp_safe_redirect( admin_url( 'admin.php?page=capf-dashboard#/integrations' ) );
				exit;
			}
		}
	}

	/**
	 * Enqueue React app assets - only on plugin pages.
	 * FIX: Correct WP submenu hook format: {parent_slug}_page_{submenu_slug}
	 * FIX: Use wp-element (not react/react-dom) so WP 6.x React globals are available.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public function enqueue_assets( string $hook ) {
		$capf_pages = array(
			'toplevel_page_capf-dashboard',
			'capf-dashboard_page_capf-inbox',
			'capf-dashboard_page_capf-chat-widget',
			'capf-dashboard_page_capf-settings',
			'capf-dashboard_page_capf-integrations',
			'capf-dashboard_page_capf-templates',
			'capf-dashboard_page_capf-funnels',
			'capf-dashboard_page_capf-broadcasts',
			'capf-dashboard_page_capf-logs',
			'capf-dashboard_page_capf-mcp',
			'admin_page_capf-mcp',
			// Extra Options pages - hidden (no parent menu), so WP hooks these as admin_page_*.
			'admin_page_capf-help',
			'admin_page_capf-rollback',
			'admin_page_capf-our-products',
		);

		if ( ! in_array( $hook, $capf_pages, true ) ) {
			return;
		}

		// Cache-bust against the actual file's last-modified time, not just
		// CAPF_VERSION - otherwise rebuilding the JS/CSS without bumping the
		// plugin version (e.g. patch fixes between releases) means browsers
		// keep serving an old cached copy of the same ?ver=X.Y.Z URL.
		$capf_css_path = CAPF_PLUGIN_DIR . 'build/capf-react-app.css';
		$capf_js_path  = CAPF_PLUGIN_DIR . 'build/capf-react-app.js';
		$capf_css_ver  = file_exists( $capf_css_path ) ? filemtime( $capf_css_path ) : CAPF_VERSION;
		$capf_js_ver   = file_exists( $capf_js_path ) ? filemtime( $capf_js_path ) : CAPF_VERSION;

		wp_register_style( 'capf-react-app-css', CAPF_PLUGIN_URL . 'build/capf-react-app.css', array(), $capf_css_ver );
		wp_enqueue_style( 'capf-react-app-css' );

		// The compiled bundle (capf-react-app.js) ships with React 18 bundled inside.
		// DO NOT list wp-element here - that would load a second React instance from
		// WordPress core (potentially React 19 in WP 7.x), causing the fatal
		// "recentlyCreatedOwnerStacks" conflict. wp-i18n is safe as it has no React dep.
		wp_register_script( 'capf-react-app-js', CAPF_PLUGIN_URL . 'build/capf-react-app.js', array( 'wp-i18n' ), $capf_js_ver, true );
		wp_enqueue_script( 'capf-react-app-js' );

		wp_localize_script(
			'capf-react-app-js',
			'capf_data',
			array(
				'ajax_url'      => admin_url( 'admin-ajax.php' ),
				'admin_url'     => admin_url(),
				'nonce'         => wp_create_nonce( 'capf_react_nonce' ),
				'plugin_url'    => CAPF_PLUGIN_URL,
				'version'       => CAPF_VERSION,
				'home_url'      => home_url(),
				'wp_version'    => get_bloginfo( 'version' ),
				'site_timezone'       => wp_timezone_string(),
				'page'                => sanitize_key( $_GET['page'] ?? 'capf-dashboard' ), // phpcs:ignore WordPress.Security.NonceVerification.Recommended,
				'abilities_supported' => class_exists( 'WP_Ability' ) || function_exists( 'wp_register_ability' ),
				'mcp_adapter_active'  => class_exists( 'WP\\MCP\\Core\\McpAdapter' ) || class_exists( 'EasyMCPAI' ) || defined( 'EASY_MCP_AI_VERSION' ),
				'site_name'           => get_bloginfo( 'name' ),
				'rest_url'            => rest_url(),
				'server_url'          => class_exists( 'Elementor\MCP\Composer\Mcp\Registry' ) ? rest_url( 'elementor/mcp/' ) : rest_url(),
				'server_name'         => ( sanitize_title( get_bloginfo( 'name' ) ) ? sanitize_title( get_bloginfo( 'name' ) ) . '-captain-funnel' : 'captain-funnel' ),
				'has_elementor_mcp'   => class_exists( 'Elementor\MCP\Composer\Mcp\Registry' ),
				'current_user_login'  => wp_get_current_user() && wp_get_current_user()->exists() ? wp_get_current_user()->user_login : '',
			)
		);

		wp_set_script_translations( 'capf-react-app-js', 'captain-funnel', CAPF_PLUGIN_DIR . 'languages' );
	}

	// =========================================================================
	// Unified AJAX - single endpoint, routed by 'type' field.
	// FIX: wp_die() only once at the end - removed duplicate calls inside methods.
	// =========================================================================

	/**
	 * Main AJAX router.
	 */
	public function handle_react_ajax() {
		check_ajax_referer( 'capf_react_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Permission denied.', 'captain-funnel' ) ) );
			wp_die();
		}

		$type = sanitize_key( wp_unslash( $_POST['type'] ?? '' ) );

		switch ( $type ) {
			case 'get_stats':
				$this->ajax_get_stats();
				break;
			case 'get_recent_logs':
				$this->ajax_get_recent_logs();
				break;
			case 'get_settings':
				$this->ajax_get_settings();
				break;
			case 'save_settings':
				$this->ajax_save_settings();
				break;
			case 'test_connection':
				$this->ajax_test_connection();
				break;
			case 'send_test_message':
				$this->ajax_send_test_message();
				break;
			case 'get_templates':
				$this->ajax_get_templates();
				break;
			case 'save_templates':
				$this->ajax_save_templates();
				break;
			case 'get_funnels':
				$this->ajax_get_funnels();
				break;
			case 'save_funnel':
				$this->ajax_save_funnel();
				break;
			case 'delete_funnel':
				$this->ajax_delete_funnel();
				break;
			case 'get_logs':
				$this->ajax_get_logs();
				break;
			case 'clear_logs':
				$this->ajax_clear_logs();
				break;
			case 'get_integrations':
				$this->ajax_get_integrations();
				break;
			case 'save_integrations':
				$this->ajax_save_integrations();
				break;
			case 'get_integration_msg_settings':
				$this->ajax_get_integration_msg_settings();
				break;
			case 'save_integration_msg_settings':
				$this->ajax_save_integration_msg_settings();
				break;
			case 'get_available_triggers':
				$this->ajax_get_available_triggers();
				break;
			case 'get_integration_templates':
				$this->ajax_get_integration_templates();
				break;
			case 'save_integration_template':
				$this->ajax_save_integration_template();
				break;
			case 'save_named_template':
				$this->ajax_save_named_template();
				break;
			case 'delete_named_template':
				$this->ajax_delete_named_template();
				break;
			case 'rollback_install':
				$this->ajax_rollback_install();
				break;
			case 'inbox_get_conversations':
				$this->ajax_inbox_get_conversations();
				break;
			case 'inbox_get_messages':
				$this->ajax_inbox_get_messages();
				break;
			case 'inbox_mark_read':
				$this->ajax_inbox_mark_read();
				break;
			case 'inbox_send_reply':
				$this->ajax_inbox_send_reply();
				break;
			case 'inbox_regenerate_verify_token':
				$this->ajax_inbox_regenerate_verify_token();
				break;
			case 'get_broadcasts':
				$this->ajax_get_broadcasts();
				break;
			case 'get_broadcast':
				$this->ajax_get_broadcast();
				break;
			case 'save_broadcast':
				$this->ajax_save_broadcast();
				break;
			case 'delete_broadcast':
				$this->ajax_delete_broadcast();
				break;
			case 'add_broadcast_contacts':
				$this->ajax_add_broadcast_contacts();
				break;
			case 'remove_broadcast_contact':
				$this->ajax_remove_broadcast_contact();
				break;
			case 'clear_broadcast_contacts':
				$this->ajax_clear_broadcast_contacts();
				break;
			case 'resend_broadcast':
				$this->ajax_resend_broadcast();
				break;
			case 'resend_failed_broadcast':
				$this->ajax_resend_failed_broadcast();
				break;
			case 'send_broadcast_batch':
				$this->ajax_send_broadcast_batch();
				break;
			case 'get_broadcast_runs':
				$this->ajax_get_broadcast_runs();
				break;
			case 'test_broadcast_connection':
				$this->ajax_test_broadcast_connection();
				break;
			case 'get_webhook_info':
				$this->ajax_get_webhook_info();
				break;
			case 'regenerate_webhook_key':
				$this->ajax_regenerate_webhook_key();
				break;
			case 'get_chat_widget_settings':
				$this->ajax_get_chat_widget_settings();
				break;
			case 'save_chat_widget_settings':
				$this->ajax_save_chat_widget_settings();
				break;
			case 'get_products_status':
				$this->ajax_get_products_status();
				break;
			case 'install_activate_product':
				$this->ajax_install_activate_product();
				break;
			case 'get_mcp_settings':
				$this->ajax_get_mcp_settings();
				break;
			case 'save_mcp_setting':
				$this->ajax_save_mcp_setting();
				break;
			case 'generate_mcp_credentials':
				$this->ajax_generate_mcp_credentials();
				break;
			case 'validate_mcp_response':
				$this->ajax_validate_mcp_response();
				break;
			default:
				wp_send_json_error( array( 'message' => esc_html__( 'Unknown request type.', 'captain-funnel' ) ) );
		}

		wp_die(); // Single wp_die() at the end - no duplicates in private methods.
	}

	// The private ajax_* handlers below are only reachable through
	// handle_react_ajax(), which checks the nonce and the capability first.
	// They read and write the plugin's own tables, which have no core API
	// or object cache group, so direct queries are expected here.
	// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

	// ── Stats ─────────────────────────────────────────────────────────────────

	/**
	 * AJAX handler: get stats.
	 *
	 * @return void
	 */
	private function ajax_get_stats() {
		wp_send_json_success( CAPF_Logger::get_stats() );
	}

	/**
	 * AJAX handler: get recent logs.
	 *
	 * @return void
	 */
	private function ajax_get_recent_logs() {
		wp_send_json_success( CAPF_Logger::get_logs( 5, 1 ) );
	}

	// ── Settings ──────────────────────────────────────────────────────────────

	/**
	 * Mask a sensitive token for display - shows only last 4 chars.
	 *
	 * @param string $token Raw token value.
	 * @return string
	 */
	private function mask_token( string $token ): string {
		if ( empty( $token ) ) {
			return '';
		}
		$visible = substr( $token, -4 );
		return str_repeat( '*', max( 8, strlen( $token ) - 4 ) ) . $visible;
	}

	/**
	 * AJAX handler: get settings.
	 *
	 * @return void
	 */
	private function ajax_get_settings() {
		$settings   = (array) get_option( 'capf_settings', array() );
		$token      = CAPF_WhatsApp_API::decrypt_token( sanitize_text_field( $settings['access_token'] ?? '' ) );
		$app_secret = CAPF_WhatsApp_API::decrypt_token( sanitize_text_field( $settings['app_secret'] ?? '' ) );

		$verify_token = sanitize_text_field( $settings['webhook_verify_token'] ?? '' );
		if ( empty( $verify_token ) ) {
			$verify_token = wp_generate_password( 32, false );
			$settings['webhook_verify_token'] = $verify_token;
			update_option( 'capf_settings', $settings );
		}

		// WooCommerce-only sections (order status notifications, checkout phone
		// requirement) should only show when WooCommerce is actually active.
		$registry           = CAPF_Integration_Registry::instance();
		$woocommerce        = $registry->get_registered( 'woocommerce' );
		$woocommerce_active = $woocommerce ? $woocommerce->is_available() : false;

		wp_send_json_success(
			array(
				// Fix #4: Never send the raw token to the browser - send a masked version.
				// The React UI shows this for UX confirmation; actual token stays server-side.
				'access_token'          => $this->mask_token( $token ),
				'access_token_is_set'   => ! empty( $token ),
				'app_secret'            => $this->mask_token( $app_secret ),
				'app_secret_is_set'     => ! empty( $app_secret ),
				'inbox_enabled'         => ! empty( $settings['inbox_enabled'] ),
				'webhook_verify_token'  => $verify_token,
				'webhook_callback_url'  => rest_url( 'capf/v1/webhook' ),
				'inbox_retention_days'  => isset( $settings['inbox_retention_days'] ) ? (int) $settings['inbox_retention_days'] : 90,
				'phone_number_id'       => sanitize_text_field( $settings['phone_number_id'] ?? '' ),
				'business_account_id'   => sanitize_text_field( $settings['business_account_id'] ?? '' ),
				'admin_phone'           => sanitize_text_field( $settings['admin_phone'] ?? '' ),
				// Until the settings are saved for the first time every status is active,
				// so show every status as selected. A saved empty list means none.
				'enabled_statuses'      => array_key_exists( 'enabled_statuses', $settings )
					? (array) $settings['enabled_statuses']
					: array( 'pending', 'processing', 'on-hold', 'completed', 'cancelled', 'refunded', 'failed' ),
				'default_country_code'  => sanitize_text_field( $settings['default_country_code'] ?? '' ),
				'require_phone'         => ! empty( $settings['require_phone'] ),
				'woocommerce_active'    => $woocommerce_active,
				// Fix: Message Type toggle - 'text' (free-form, requires 24h customer
				// service window) or 'template' (pre-approved, deliverable anytime).
				'message_type'          => ( 'template' === ( $settings['message_type'] ?? 'text' ) ) ? 'template' : 'text',
				'template_name'         => sanitize_text_field( $settings['template_name'] ?? '' ),
				'template_language'     => sanitize_text_field( $settings['template_language'] ?? 'en_US' ),
				'template_no_variables' => ! empty( $settings['template_no_variables'] ),
			)
		);
	}

	/**
	 * AJAX handler: save settings.
	 *
	 * @return void
	 */
	private function ajax_save_settings() {
		$raw      = isset( $_POST['settings'] ) ? wp_unslash( $_POST['settings'] ) : '{}'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$incoming = json_decode( $raw, true );

		if ( ! is_array( $incoming ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Invalid settings data.', 'captain-funnel' ) ) );
			return;
		}

		$settings       = (array) get_option( 'capf_settings', array() );
		$incoming_token = sanitize_text_field( $incoming['access_token'] ?? '' );

		// Fix #4: If the React UI sends back the masked placeholder (starts with '***'),
		// the user did not change the token - preserve the existing stored value.
		if ( ! empty( $incoming_token ) && strpos( $incoming_token, '***' ) !== 0 ) {
			$settings['access_token'] = CAPF_WhatsApp_API::encrypt_token( $incoming_token );
		}

		// App Secret (stored encrypted like the access token, never returned to browser in full).
		$incoming_secret = sanitize_text_field( $incoming['app_secret'] ?? '' );
		if ( ! empty( $incoming_secret ) && strpos( $incoming_secret, '***' ) !== 0 ) {
			$settings['app_secret'] = CAPF_WhatsApp_API::encrypt_token( $incoming_secret );
		}

		$settings['inbox_enabled']        = ! empty( $incoming['inbox_enabled'] );
		$settings['inbox_retention_days'] = isset( $incoming['inbox_retention_days'] ) ? max( 0, (int) $incoming['inbox_retention_days'] ) : 90;

		if ( ! empty( $incoming['webhook_verify_token'] ) ) {
			$settings['webhook_verify_token'] = sanitize_text_field( $incoming['webhook_verify_token'] );
		}

		$settings['phone_number_id']     = sanitize_text_field( $incoming['phone_number_id'] ?? '' );
		$settings['business_account_id'] = sanitize_text_field( $incoming['business_account_id'] ?? '' );
		$settings['admin_phone']         = sanitize_text_field( $incoming['admin_phone'] ?? '' );
		$settings['enabled_statuses']    = array_map( 'sanitize_key', (array) ( $incoming['enabled_statuses'] ?? array() ) );
		$settings['require_phone']       = ! empty( $incoming['require_phone'] );

		// Calling code added to local phone numbers (digits only, e.g. 91 or 1).
		$settings['default_country_code'] = substr( preg_replace( '/[^0-9]/', '', (string) ( $incoming['default_country_code'] ?? '' ) ), 0, 4 );

		// Fix: Message Type toggle - 'text' or 'template'.
		$incoming_type                     = sanitize_text_field( $incoming['message_type'] ?? 'text' );
		$settings['message_type']          = ( 'template' === $incoming_type ) ? 'template' : 'text';
		$settings['template_name']         = sanitize_text_field( $incoming['template_name'] ?? '' );
		$settings['template_language']     = sanitize_text_field( $incoming['template_language'] ?? 'en_US' );
		$settings['template_no_variables'] = ! empty( $incoming['template_no_variables'] );

		update_option( 'capf_settings', $settings );
		delete_transient( 'capf_token_decryption_failed' );
		wp_send_json_success( array( 'message' => esc_html__( 'Settings saved successfully.', 'captain-funnel' ) ) );
	}

	/**
	 * Send a test WhatsApp message to the admin phone number.
	 */
	private function ajax_send_test_message(): void {
		$phone_raw = sanitize_text_field( wp_unslash( $_POST['phone'] ?? '' ) );
		$phone     = CAPF_WhatsApp_API::normalize_phone( $phone_raw );

		if ( empty( $phone ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Please enter an Admin WhatsApp Number in Settings first.', 'captain-funnel' ) ) );
			return;
		}

		// Plain text for WhatsApp, so no HTML escaping or entities here.
		$message = sprintf(
			/* translators: %s: site name */
			__( 'Hello from %s. Your WhatsApp notifications are working correctly. This is a test message from Captain Funnel.', 'captain-funnel' ),
			CAPF_WhatsApp_API::get_site_name()
		);

		$result = CAPF_WhatsApp_API::send_message( $phone, $message, 'test' );

		if ( $result['success'] ) {
			wp_send_json_success( array( 'message' => esc_html__( 'Test message sent successfully.', 'captain-funnel' ) ) );
		} else {
			wp_send_json_error( array( 'message' => esc_html( $result['response'] ?? __( 'Failed to send test message.', 'captain-funnel' ) ) ) );
		}
	}

	/**
	 * Test API connection.
	 *
	 * React sends back the masked token (***...XXXX) when the user hasn't typed
	 * a new one - in that case we must use the token stored in the DB, not the
	 * masked display value which would fail authentication.
	 */
	private function ajax_test_connection() {
		$settings    = (array) get_option( 'capf_settings', array() );
		$saved_token = sanitize_text_field( $settings['access_token'] ?? '' );

		$live_token = isset( $_POST['access_token'] ) ? sanitize_text_field( wp_unslash( $_POST['access_token'] ) ) : '';
		$live_phone = isset( $_POST['phone_number_id'] ) ? sanitize_text_field( wp_unslash( $_POST['phone_number_id'] ) ) : '';

		// If React sent back the masked placeholder, use the real saved token.
		$token = ( ! empty( $live_token ) && strpos( $live_token, '***' ) !== 0 )
			? $live_token
			: CAPF_WhatsApp_API::decrypt_token( $saved_token );

		// Phone: prefer live form value, fall back to saved.
		$phone = ! empty( $live_phone )
			? $live_phone
			: sanitize_text_field( $settings['phone_number_id'] ?? '' );

		$result = CAPF_WhatsApp_API::test_connection_with( $token, $phone );

		if ( $result['success'] ) {
			wp_send_json_success( array( 'message' => esc_html( $result['message'] ) ) );
		} else {
			wp_send_json_error( array( 'message' => esc_html( $result['message'] ) ) );
		}
	}

	// ── Templates ─────────────────────────────────────────────────────────────

	/**
	 * AJAX handler: get templates.
	 *
	 * @return void
	 */
	private function ajax_get_templates() {
		$settings  = (array) get_option( 'capf_settings', array() );
		$statuses  = array( 'pending', 'processing', 'on-hold', 'completed', 'cancelled', 'refunded', 'failed' );
		$templates = array();

		foreach ( $statuses as $status ) {
			$templates[ $status ] = sanitize_textarea_field( $settings[ 'template_' . sanitize_key( $status ) ] ?? '' );
		}

		wp_send_json_success( $templates );
	}

	/**
	 * AJAX handler: save templates.
	 *
	 * @return void
	 */
	private function ajax_save_templates() {
		$raw      = isset( $_POST['templates'] ) ? wp_unslash( $_POST['templates'] ) : '{}'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$incoming = json_decode( $raw, true );

		if ( ! is_array( $incoming ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Invalid template data.', 'captain-funnel' ) ) );
			return;
		}

		$settings = (array) get_option( 'capf_settings', array() );
		$statuses = array( 'pending', 'processing', 'on-hold', 'completed', 'cancelled', 'refunded', 'failed' );

		foreach ( $statuses as $status ) {
			if ( array_key_exists( $status, $incoming ) ) {
				$settings[ 'template_' . sanitize_key( $status ) ] = sanitize_textarea_field( $incoming[ $status ] );
			}
		}

		update_option( 'capf_settings', $settings );
		wp_send_json_success( array( 'message' => esc_html__( 'Templates saved successfully.', 'captain-funnel' ) ) );
	}

	// ── Funnels ───────────────────────────────────────────────────────────────

	/**
	 * AJAX handler: get funnels.
	 *
	 * @return void
	 */
	private function ajax_get_funnels() {
		global $wpdb;
		$table = $wpdb->prefix . 'capf_funnels';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$funnels = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC', $table ) );
		wp_send_json_success( $funnels ? $funnels : array() );
	}

	/**
	 * AJAX handler: save funnel.
	 *
	 * @return void
	 */
	private function ajax_save_funnel() {
		global $wpdb;

		$funnel_id   = absint( $_POST['funnel_id'] ?? 0 );
		$funnel_name = sanitize_text_field( wp_unslash( $_POST['funnel_name'] ?? '' ) );
		$trigger     = sanitize_key( wp_unslash( $_POST['trigger_event'] ?? '' ) );
		$status      = sanitize_key( wp_unslash( $_POST['funnel_status'] ?? 'active' ) );

		if ( empty( $funnel_name ) || empty( $trigger ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Funnel name and trigger are required.', 'captain-funnel' ) ) );
			return;
		}

		$table = $wpdb->prefix . 'capf_funnels';

		if ( $funnel_id > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update(
				$table,
				array(
					'funnel_name'   => $funnel_name,
					'trigger_event' => $trigger,
					'status'        => $status,
				),
				array( 'id' => $funnel_id ),
				array( '%s', '%s', '%s' ),
				array( '%d' )
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->insert(
				$table,
				array(
					'funnel_name'   => $funnel_name,
					'trigger_event' => $trigger,
					'status'        => $status,
				),
				array( '%s', '%s', '%s' )
			);
			$funnel_id = $wpdb->insert_id;
		}

		// ── Save funnel steps ────────────────────────────────────────────────────
		// Fix: this is a JSON-encoded string, not plain text - sanitize_text_field()
		// would strip tags from the raw JSON before it's decoded, corrupting any
		// step message containing '<' or '>'. Unslash only; each field is already
		// sanitized individually below after json_decode().
		$steps_raw = isset( $_POST['funnel_steps'] ) ? wp_unslash( $_POST['funnel_steps'] ) : '[]'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$steps     = json_decode( $steps_raw, true );

		if ( is_array( $steps ) ) {
			$table_steps = $wpdb->prefix . 'capf_funnel_steps';

			// Update steps in place, matched by position, instead of deleting and
			// re-inserting them. Queued follow-ups refer to a step by its ID, so
			// new IDs would make every pending message of an edited funnel do
			// nothing. Extra old steps are removed, extra new steps are added.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$existing_ids = array_map(
				'intval',
				(array) $wpdb->get_col(
					$wpdb->prepare( 'SELECT id FROM %i WHERE funnel_id = %d ORDER BY sort_order ASC, id ASC', $table_steps, $funnel_id )
				)
			);

			$position = 0;
			foreach ( $steps as $step ) {
				if ( ! is_array( $step ) ) {
					continue;
				}

				// The browser sends JSON that was unslashed once above, so the
				// message is only sanitized here. A second wp_unslash() would
				// remove real backslashes from the text.
				$row = array(
					'delay_value'      => absint( $step['delay_value'] ?? 0 ),
					'delay_unit'       => sanitize_key( $step['delay_unit'] ?? 'minutes' ),
					'message_template' => sanitize_textarea_field( (string) ( $step['message_template'] ?? '' ) ),
					'sort_order'       => $position,
					'status'           => 'active',
				);

				if ( isset( $existing_ids[ $position ] ) ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
					$wpdb->update( $table_steps, $row, array( 'id' => $existing_ids[ $position ] ), array( '%d', '%s', '%s', '%d', '%s' ), array( '%d' ) );
				} else {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
					$wpdb->insert( $table_steps, array_merge( array( 'funnel_id' => $funnel_id ), $row ), array( '%d', '%d', '%s', '%s', '%d', '%s' ) );
				}

				++$position;
			}

			foreach ( array_slice( $existing_ids, $position ) as $old_id ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				$wpdb->delete( $table_steps, array( 'id' => $old_id ), array( '%d' ) );
			}
		}

		wp_send_json_success(
			array(
				'message'    => esc_html__( 'Funnel saved successfully.', 'captain-funnel' ),
				'funnel_id'  => absint( $funnel_id ),
				'created_at' => current_time( 'mysql' ),
			)
		);
	}

	/**
	 * AJAX handler: delete funnel.
	 *
	 * @return void
	 */
	private function ajax_delete_funnel() {
		global $wpdb;

		$funnel_id = absint( $_POST['funnel_id'] ?? 0 );
		if ( ! $funnel_id ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Invalid funnel ID.', 'captain-funnel' ) ) );
			return;
		}

		$wpdb->delete( $wpdb->prefix . 'capf_funnel_steps', array( 'funnel_id' => $funnel_id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( $wpdb->prefix . 'capf_funnels', array( 'id' => $funnel_id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		wp_send_json_success( array( 'message' => esc_html__( 'Funnel deleted.', 'captain-funnel' ) ) );
	}

	// ── Logs ──────────────────────────────────────────────────────────────────

	/**
	 * AJAX handler: get logs.
	 *
	 * @return void
	 */
	private function ajax_get_logs() {
		// A page of 0 would give a negative OFFSET (an SQL error), and an
		// unbounded page size would load the whole table in one request.
		$per_page      = min( 100, max( 1, absint( $_POST['per_page'] ?? 20 ) ) );
		$paged         = max( 1, absint( $_POST['paged'] ?? 1 ) );
		$filter_status = sanitize_key( wp_unslash( $_POST['filter_status'] ?? 'all' ) );

		global $wpdb;
		$table  = $wpdb->prefix . 'capf_logs';
		$offset = ( $paged - 1 ) * $per_page;

		if ( 'all' !== $filter_status ) {
			$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE status = %s', $table, $filter_status ) );
			$logs  = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE status = %s ORDER BY created_at DESC LIMIT %d OFFSET %d', $table, $filter_status, $per_page, $offset ) );
		} else {
			$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) );
			$logs  = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY created_at DESC LIMIT %d OFFSET %d', $table, $per_page, $offset ) );
		}

		// Resolve each log's integration_slug/trigger_key into a human label
		// (e.g. "WooCommerce", "Fluent Forms") so the UI can show which
		// plugin/source fired the message - useful once multiple triggers
		// are active and an admin needs to tell them apart at a glance.
		$registry    = CAPF_Integration_Registry::instance();
		$label_cache = array();
		foreach ( (array) $logs as $log ) {
			$slug = $log->integration_slug ?? '';
			if ( '' === $slug ) {
				$log->source_label = __( 'Unknown', 'captain-funnel' );
				continue;
			}
			if ( ! isset( $label_cache[ $slug ] ) ) {
				// Look up every registered integration, not only the enabled
				// ones, so older log rows keep their label after an
				// integration is switched off.
				$integration          = $registry->get_registered( $slug );
				$label_cache[ $slug ] = $integration
					? $integration->get_label()
					: ucwords( str_replace( array( '-', '_' ), ' ', $slug ) );
			}
			$log->source_label = $label_cache[ $slug ];
		}

		wp_send_json_success(
			array(
				'logs'  => $logs ? $logs : array(),
				'total' => $total,
			)
		);
	}

	/**
	 * Clear logs - either all logs, or only logs older than N days.
	 *
	 * POST params:
	 *   mode = 'all' | 'older_than'  (default 'all')
	 *   days = int                  (used only when mode === 'older_than')
	 */
	private function ajax_clear_logs() {
		$mode = sanitize_key( wp_unslash( $_POST['mode'] ?? 'all' ) );

		if ( 'older_than' === $mode ) {
			$days = absint( $_POST['days'] ?? 30 );
			if ( $days < 1 ) {
				wp_send_json_error( array( 'message' => esc_html__( 'Please enter a valid number of days.', 'captain-funnel' ) ) );
				return;
			}
			$result = CAPF_Logger::clear_older_than( $days );
		} else {
			$result = CAPF_Logger::clear_all();
		}

		if ( false === $result ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Failed to clear logs. Please try again.', 'captain-funnel' ) ) );
			return;
		}

		wp_send_json_success(
			array(
				'message' => esc_html__( 'Logs cleared successfully.', 'captain-funnel' ),
				'deleted' => (int) $result,
			)
		);
	}

	// ── Integrations ──────────────────────────────────────────────────────────

	/**
	 * AJAX handler: get integrations.
	 *
	 * @return void
	 */
	private function ajax_get_integrations() {
		$registry = CAPF_Integration_Registry::instance();
		wp_send_json_success( $registry->get_all_for_api() );
	}

	/**
	 * AJAX handler: save integrations.
	 *
	 * @return void
	 */
	private function ajax_save_integrations() {
		$raw      = isset( $_POST['enabled'] ) ? wp_unslash( $_POST['enabled'] ) : '[]'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$incoming = json_decode( $raw, true );

		if ( ! is_array( $incoming ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Invalid data.', 'captain-funnel' ) ) );
			return;
		}

		$settings                         = (array) get_option( 'capf_settings', array() );
		$settings['enabled_integrations'] = array_map( 'sanitize_key', $incoming );
		update_option( 'capf_settings', $settings );

		wp_send_json_success( array( 'message' => esc_html__( 'Integrations saved.', 'captain-funnel' ) ) );
	}


	/**
	 * AJAX handler: get integration msg settings.
	 *
	 * @return void
	 */
	private function ajax_get_integration_msg_settings() {
		$all = (array) get_option( 'capf_integration_settings', array() );
		wp_send_json_success( $all );
	}

	/**
	 * AJAX handler: save integration msg settings.
	 *
	 * @return void
	 */
	private function ajax_save_integration_msg_settings() {
		$raw      = isset( $_POST['integration_settings'] ) ? wp_unslash( $_POST['integration_settings'] ) : '{}'; // phpcs:ignore
		$incoming = json_decode( $raw, true );

		if ( ! is_array( $incoming ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Invalid data.', 'captain-funnel' ) ) );
			return;
		}

		$sanitized = array();
		foreach ( $incoming as $slug => $cfg ) {
			$slug = sanitize_key( $slug );
			if ( ! $slug || ! is_array( $cfg ) ) {
				continue;
			}
			$sanitized[ $slug ] = array(
				'message_type'          => ( 'template' === ( $cfg['message_type'] ?? 'text' ) ) ? 'template' : 'text',
				'template_name'         => sanitize_text_field( $cfg['template_name'] ?? '' ),
				'template_language'     => sanitize_text_field( $cfg['template_language'] ?? 'en_US' ),
				'template_no_variables' => ! empty( $cfg['template_no_variables'] ),
			);
		}

		update_option( 'capf_integration_settings', $sanitized );
		wp_send_json_success( array( 'message' => esc_html__( 'Integration message settings saved.', 'captain-funnel' ) ) );
	}

	/**
	 * AJAX handler: get available triggers.
	 *
	 * @return void
	 */
	private function ajax_get_available_triggers() {
		$registry = CAPF_Integration_Registry::instance();
		wp_send_json_success( $registry->get_available_triggers() );
	}

	/**
	 * AJAX handler: get integration templates.
	 *
	 * @return void
	 */
	private function ajax_get_integration_templates() {
		$slug     = sanitize_key( wp_unslash( $_POST['integration_slug'] ?? '' ) );
		$registry = CAPF_Integration_Registry::instance();
		wp_send_json_success( $registry->get_templates_for_integration( $slug ) );
	}

	/**
	 * AJAX handler: save integration template.
	 *
	 * @return void
	 */
	private function ajax_save_integration_template() {
		global $wpdb;

		$slug        = sanitize_key( wp_unslash( $_POST['integration_slug'] ?? '' ) );
		$trigger_key = sanitize_key( wp_unslash( $_POST['trigger_key'] ?? '' ) );
		$body        = sanitize_textarea_field( wp_unslash( $_POST['template_body'] ?? '' ) );
		$status      = sanitize_key( wp_unslash( $_POST['status'] ?? 'active' ) );

		if ( empty( $slug ) || empty( $trigger_key ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Integration slug and trigger key are required.', 'captain-funnel' ) ) );
			return;
		}

		$table = $wpdb->prefix . 'capf_templates';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$existing = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE integration_slug = %s AND trigger_key = %s',
				$table,
				$slug,
				$trigger_key
			)
		);

		if ( $existing ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update(
				$table,
				array(
					'template_body' => $body,
					'status'        => $status,
				),
				array(
					'integration_slug' => $slug,
					'trigger_key'      => $trigger_key,
				),
				array( '%s', '%s' ),
				array( '%s', '%s' )
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->insert(
				$table,
				array(
					'integration_slug' => $slug,
					'trigger_key'      => $trigger_key,
					'template_body'    => $body,
					'status'           => $status,
				),
				array( '%s', '%s', '%s', '%s' )
			);
		}

		wp_send_json_success( array( 'message' => esc_html__( 'Template saved.', 'captain-funnel' ) ) );
	}

	/**
	 * Create or update a single NAMED template row - its label, body, and its
	 * own message settings (message_type/template_name/template_language/
	 * template_no_variables), independent of every other named template on
	 * the same integration + trigger.
	 *
	 * Pass `id` to update an existing named template (including renaming its
	 * label). Omit `id` to create a new one.
	 */
	private function ajax_save_named_template() {
		global $wpdb;
		$table = $wpdb->prefix . 'capf_templates';

		$id          = absint( wp_unslash( $_POST['id'] ?? 0 ) );
		$slug        = sanitize_key( wp_unslash( $_POST['integration_slug'] ?? '' ) );
		$trigger_key = sanitize_key( wp_unslash( $_POST['trigger_key'] ?? '' ) );
		$label       = sanitize_key( wp_unslash( $_POST['label'] ?? '' ) );
		$body        = sanitize_textarea_field( wp_unslash( $_POST['template_body'] ?? '' ) );
		$status      = ( 'inactive' === sanitize_key( wp_unslash( $_POST['status'] ?? 'active' ) ) ) ? 'inactive' : 'active';

		$data = array(
			'integration_slug'      => $slug,
			'trigger_key'           => $trigger_key,
			'template_label'        => $label,
			'template_body'         => $body,
			'status'                => $status,
			'message_type'          => ( 'template' === sanitize_key( wp_unslash( $_POST['message_type'] ?? 'text' ) ) ) ? 'template' : 'text',
			'template_name'         => sanitize_text_field( wp_unslash( $_POST['template_name'] ?? '' ) ),
			'template_language'     => sanitize_text_field( wp_unslash( $_POST['template_language'] ?? 'en_US' ) ),
			'template_no_variables' => empty( $_POST['template_no_variables'] ) ? 0 : 1,
		);

		if ( empty( $slug ) || empty( $trigger_key ) || empty( $label ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Integration, trigger, and a template name are required.', 'captain-funnel' ) ) );
			return;
		}

		// A different row already using this exact label on this integration+trigger? Block it -
		// labels must stay unique per trigger so the per-form dropdown isn't ambiguous.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$clash = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE integration_slug = %s AND trigger_key = %s AND template_label = %s AND id != %d',
				$table,
				$slug,
				$trigger_key,
				$label,
				$id
			)
		);
		if ( $clash ) {
			wp_send_json_error( array( 'message' => esc_html__( 'A template with this name already exists for this trigger. Choose a different name.', 'captain-funnel' ) ) );
			return;
		}

		if ( $id ) {
			$wpdb->update( $table, $data, array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		} else {
			$wpdb->insert( $table, $data ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$id = (int) $wpdb->insert_id;
		}

		wp_send_json_success(
			array(
				'message' => esc_html__( 'Template saved.', 'captain-funnel' ),
				'id'      => $id,
			)
		);
	}

	/**
	 * Delete a single named template row.
	 */
	private function ajax_delete_named_template() {
		global $wpdb;
		$id = absint( wp_unslash( $_POST['id'] ?? 0 ) );

		if ( ! $id ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Missing template id.', 'captain-funnel' ) ) );
			return;
		}

		$wpdb->delete( $wpdb->prefix . 'capf_templates', array( 'id' => $id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		wp_send_json_success( array( 'message' => esc_html__( 'Template deleted.', 'captain-funnel' ) ) );
	}

	// ── Rollback ──────────────────────────────────────────────────────────────

	/**
	 * Install a specific past version of this plugin from the WordPress.org
	 * SVN repository, then re-activate it if it was active before.
	 *
	 * The zip URL is not trusted as-is from the client - it must resolve to
	 * downloads.wordpress.org and to this exact plugin's slug, so a tampered
	 * request can't be used to install an arbitrary package.
	 */
	private function ajax_rollback_install() {
		// This installs a package, so manage_options is not enough. The user
		// must be allowed to install and update plugins, and file changes must
		// not be disabled for the site.
		if ( ! current_user_can( 'install_plugins' ) || ! current_user_can( 'update_plugins' ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'You are not allowed to install plugins.', 'captain-funnel' ) ) );
			return;
		}

		if ( defined( 'DISALLOW_FILE_MODS' ) && DISALLOW_FILE_MODS ) {
			wp_send_json_error( array( 'message' => esc_html__( 'File modifications are disabled on this site (DISALLOW_FILE_MODS).', 'captain-funnel' ) ) );
			return;
		}

		$version = sanitize_text_field( wp_unslash( $_POST['version'] ?? '' ) );

		if ( ! preg_match( '/^[0-9]+(\.[0-9]+){1,3}$/', $version ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Invalid version.', 'captain-funnel' ) ) );
			return;
		}

		// The package URL is built here from the validated version. A URL sent by
		// the browser is ignored, so the request cannot point at another package.
		$zip_url = 'https://downloads.wordpress.org/plugin/captain-funnel.' . $version . '.zip';

		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		require_once ABSPATH . 'wp-admin/includes/class-plugin-upgrader.php';
		require_once ABSPATH . 'wp-admin/includes/class-automatic-upgrader-skin.php';
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';

		$was_active = is_plugin_active( CAPF_PLUGIN_BASENAME );

		$skin     = new Automatic_Upgrader_Skin();
		$upgrader = new Plugin_Upgrader( $skin );
		$result   = $upgrader->install( $zip_url, array( 'overwrite_package' => true ) );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
			return;
		}

		if ( is_wp_error( $skin->result ) ) {
			wp_send_json_error( array( 'message' => $skin->result->get_error_message() ) );
			return;
		}

		if ( ! $result ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Installation failed. Check that WordPress has direct filesystem write access.', 'captain-funnel' ) ) );
			return;
		}

		if ( $was_active ) {
			$activated = activate_plugin( CAPF_PLUGIN_BASENAME );
			if ( is_wp_error( $activated ) ) {
				wp_send_json_error( array( 'message' => esc_html__( 'Version installed, but re-activation failed. Please activate it manually from the Plugins page.', 'captain-funnel' ) ) );
				return;
			}
		}

		wp_send_json_success(
			array(
				/* translators: %s: plugin version number. */
				'message' => sprintf( esc_html__( 'Version %s installed and activated successfully.', 'captain-funnel' ), $version ),
			)
		);
	}

	// =========================================================================
	// Bulk Broadcasts - campaigns of WhatsApp messages sent to many contacts
	// at once (e.g. Black Friday sale, start/end-of-month reminders), each
	// with its own credentials, template, and manual or scheduled sending.
	// =========================================================================

	/**
	 * AJAX handler: get broadcasts.
	 *
	 * @return void
	 */
	private function ajax_get_broadcasts() {
		global $wpdb;
		$table = $wpdb->prefix . 'capf_broadcasts';

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				'SELECT id, name, credentials_mode, message_type, template_name, schedule_type, scheduled_at, recurrence, status, total_count, sent_count, failed_count, created_at, updated_at FROM %i ORDER BY id DESC',
				$table
			)
		);

		wp_send_json_success( $rows );
	}

	/**
	 * AJAX handler: get broadcast.
	 *
	 * @return void
	 */
	private function ajax_get_broadcast() {
		global $wpdb;
		$id = absint( $_POST['id'] ?? 0 );

		if ( ! $id ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Invalid broadcast.', 'captain-funnel' ) ) );
			return;
		}

		$b_table   = $wpdb->prefix . 'capf_broadcasts';
		$c_table   = $wpdb->prefix . 'capf_broadcast_contacts';
		$broadcast = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $b_table, $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( ! $broadcast ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Broadcast not found.', 'captain-funnel' ) ) );
			return;
		}

		// Never send the raw custom token to the browser - mask it, same as Settings.
		$decrypted_token                = CAPF_WhatsApp_API::decrypt_token( (string) $broadcast->access_token );
		$broadcast->access_token        = $this->mask_token( $decrypted_token );
		$broadcast->access_token_is_set = ! empty( $decrypted_token );

		$contacts = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare( 'SELECT id, phone, name, status, response, sent_at FROM %i WHERE broadcast_id = %d ORDER BY id ASC LIMIT 1000', $c_table, $id )
		);

		wp_send_json_success(
			array(
				'broadcast' => $broadcast,
				'contacts'  => $contacts,
			)
		);
	}

	/**
	 * AJAX handler: save broadcast.
	 *
	 * @return void
	 */
	private function ajax_save_broadcast() {
		global $wpdb;
		$table = $wpdb->prefix . 'capf_broadcasts';

		$raw  = isset( $_POST['broadcast'] ) ? wp_unslash( $_POST['broadcast'] ) : '{}'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$data = json_decode( $raw, true );

		if ( ! is_array( $data ) || empty( $data['name'] ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Broadcast name is required.', 'captain-funnel' ) ) );
			return;
		}

		// Read each value once with its default, so a missing key never
		// reaches the whitelist result as an undefined index.
		$id            = absint( $data['id'] ?? 0 );
		$creds_mode    = (string) ( $data['credentials_mode'] ?? 'global' );
		$creds_mode    = in_array( $creds_mode, array( 'global', 'custom' ), true ) ? $creds_mode : 'global';
		$schedule_type = ( 'scheduled' === ( $data['schedule_type'] ?? 'manual' ) ) ? 'scheduled' : 'manual';
		$recurrence    = (string) ( $data['recurrence'] ?? 'none' );
		$recurrence    = in_array( $recurrence, array( 'none', 'monthly_start', 'monthly_end' ), true ) ? $recurrence : 'none';

		// The schedule is entered in the site's time zone (Settings → General) and
		// stored as typed, which is how the cron tick compares it. A value that
		// cannot be read would become 1970 and make the broadcast due at once.
		$scheduled_ts = false;
		if ( 'scheduled' === $schedule_type ) {
			$scheduled_ts = ! empty( $data['scheduled_at'] ) ? strtotime( (string) $data['scheduled_at'] ) : false;
			if ( false === $scheduled_ts || $scheduled_ts < strtotime( '2000-01-01' ) ) {
				wp_send_json_error( array( 'message' => esc_html__( 'Please enter a valid date and time for the schedule.', 'captain-funnel' ) ) );
				return;
			}
		}

		$fields = array(
			'name'                  => sanitize_text_field( $data['name'] ),
			'credentials_mode'      => $creds_mode,
			'phone_number_id'       => sanitize_text_field( $data['phone_number_id'] ?? '' ),
			'business_account_id'   => sanitize_text_field( $data['business_account_id'] ?? '' ),
			'message_type'          => ( 'text' === ( $data['message_type'] ?? 'template' ) ) ? 'text' : 'template',
			'template_name'         => sanitize_text_field( $data['template_name'] ?? '' ),
			'template_language'     => sanitize_text_field( $data['template_language'] ?? 'en_US' ),
			'template_no_variables' => empty( $data['template_no_variables'] ) ? 0 : 1,
			'message_body'          => sanitize_textarea_field( $data['message_body'] ?? '' ),
			'schedule_type'         => $schedule_type,
			'scheduled_at'          => ( false !== $scheduled_ts ) ? gmdate( 'Y-m-d H:i:s', $scheduled_ts ) : null,
			'recurrence'            => $recurrence,
		);

		// Only overwrite the stored token if the browser actually sent a fresh
		// one - the "Edit" screen shows a masked value for the existing token,
		// so a masked string coming back means "unchanged, keep the real one".
		$incoming_token = isset( $data['access_token'] ) ? sanitize_text_field( $data['access_token'] ) : '';
		if ( 'custom' === $creds_mode && '' !== $incoming_token && false === strpos( $incoming_token, '*' ) ) {
			$fields['access_token'] = CAPF_WhatsApp_API::encrypt_token( $incoming_token );
		}

		if ( $id ) {
			$wpdb->update( $table, $fields, array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		} else {
			$fields['status'] = ( 'scheduled' === $schedule_type ) ? 'scheduled' : 'draft';
			$wpdb->insert( $table, $fields ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$id = $wpdb->insert_id;
		}

		// Keep status in sync with the schedule toggle for existing, not-yet-sending broadcasts.
		$current_status = $wpdb->get_var( $wpdb->prepare( 'SELECT status FROM %i WHERE id = %d', $table, $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( 'scheduled' === $schedule_type && in_array( $current_status, array( 'draft', 'completed' ), true ) ) {
			$wpdb->update( $table, array( 'status' => 'scheduled' ), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		} elseif ( 'manual' === $schedule_type && 'scheduled' === $current_status ) {
			$wpdb->update( $table, array( 'status' => 'draft' ), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		}

		wp_send_json_success( array( 'id' => $id ) );
	}

	/**
	 * AJAX handler: delete broadcast.
	 *
	 * @return void
	 */
	private function ajax_delete_broadcast() {
		global $wpdb;
		$id = absint( $_POST['id'] ?? 0 );

		if ( ! $id ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Invalid broadcast.', 'captain-funnel' ) ) );
			return;
		}

		$wpdb->delete( $wpdb->prefix . 'capf_broadcasts', array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( $wpdb->prefix . 'capf_broadcast_contacts', array( 'broadcast_id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( $wpdb->prefix . 'capf_broadcast_runs', array( 'broadcast_id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		wp_send_json_success();
	}

	/**
	 * Bulk-add contacts - one per line, "phone" or "phone, Name" /
	 * "phone<TAB>Name". Used for both pasted bulk numbers and a simple
	 * CSV/TXT paste, and for adding a single contact manually (one line).
	 */
	private function ajax_add_broadcast_contacts() {
		global $wpdb;
		$broadcast_id = absint( $_POST['broadcast_id'] ?? 0 );
		$raw          = isset( $_POST['contacts'] ) ? wp_unslash( $_POST['contacts'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		if ( ! $broadcast_id || '' === trim( $raw ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'No numbers to add.', 'captain-funnel' ) ) );
			return;
		}

		$c_table = $wpdb->prefix . 'capf_broadcast_contacts';
		$b_table = $wpdb->prefix . 'capf_broadcasts';

		$existing = $wpdb->get_col( $wpdb->prepare( 'SELECT phone FROM %i WHERE broadcast_id = %d', $c_table, $broadcast_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$existing = array_flip( $existing );

		$lines   = preg_split( '/\r\n|\r|\n/', $raw );
		$added   = 0;
		$skipped = 0;

		foreach ( $lines as $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}

			$parts     = preg_split( '/[\t,]/', $line, 2 );
			$phone_raw = trim( $parts[0] ?? '' );
			$name      = isset( $parts[1] ) ? sanitize_text_field( trim( $parts[1] ) ) : '';
			$phone     = preg_replace( '/[^0-9]/', '', $phone_raw );

			if ( strlen( $phone ) < 8 || isset( $existing[ $phone ] ) ) {
				++$skipped;
				continue;
			}

			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$c_table,
				array(
					'broadcast_id' => $broadcast_id,
					'phone'        => $phone,
					'name'         => $name,
					'status'       => 'pending',
					'created_at'   => current_time( 'mysql' ),
				)
			);
			$existing[ $phone ] = true;
			++$added;
		}

		$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE broadcast_id = %d', $c_table, $broadcast_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update( $b_table, array( 'total_count' => $total ), array( 'id' => $broadcast_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		wp_send_json_success(
			array(
				'added'   => $added,
				'skipped' => $skipped,
				'total'   => $total,
			)
		);
	}

	/**
	 * AJAX handler: remove broadcast contact.
	 *
	 * @return void
	 */
	private function ajax_remove_broadcast_contact() {
		global $wpdb;
		$contact_id   = absint( $_POST['contact_id'] ?? 0 );
		$broadcast_id = absint( $_POST['broadcast_id'] ?? 0 );

		if ( ! $contact_id || ! $broadcast_id ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Invalid contact.', 'captain-funnel' ) ) );
			return;
		}

		$c_table = $wpdb->prefix . 'capf_broadcast_contacts';
		$b_table = $wpdb->prefix . 'capf_broadcasts';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete(
			$c_table,
			array(
				'id'           => $contact_id,
				'broadcast_id' => $broadcast_id,
			)
		);

		$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE broadcast_id = %d', $c_table, $broadcast_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update( $b_table, array( 'total_count' => $total ), array( 'id' => $broadcast_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		wp_send_json_success( array( 'total' => $total ) );
	}

	/**
	 * AJAX handler: clear broadcast contacts.
	 *
	 * @return void
	 */
	private function ajax_clear_broadcast_contacts() {
		global $wpdb;
		$broadcast_id = absint( $_POST['broadcast_id'] ?? 0 );

		if ( ! $broadcast_id ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Invalid broadcast.', 'captain-funnel' ) ) );
			return;
		}

		$c_table = $wpdb->prefix . 'capf_broadcast_contacts';
		$b_table = $wpdb->prefix . 'capf_broadcasts';

		$wpdb->delete( $c_table, array( 'broadcast_id' => $broadcast_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$b_table,
			array(
				'total_count'  => 0,
				'sent_count'   => 0,
				'failed_count' => 0,
			),
			array( 'id' => $broadcast_id )
		);

		wp_send_json_success();
	}

	/**
	 * Reset only the FAILED contacts of a broadcast back to 'pending' so
	 * the next Send Now / cron tick retries just those - successfully
	 * delivered contacts are left untouched, unlike "Resend to All".
	 */
	private function ajax_resend_failed_broadcast() {
		global $wpdb;
		$broadcast_id = absint( $_POST['broadcast_id'] ?? 0 );

		if ( ! $broadcast_id ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Invalid broadcast.', 'captain-funnel' ) ) );
			return;
		}

		$c_table = $wpdb->prefix . 'capf_broadcast_contacts';
		$b_table = $wpdb->prefix . 'capf_broadcasts';

		$failed_before = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE broadcast_id = %d AND status = %s', $c_table, $broadcast_id, 'failed' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET status = %s, response = %s, sent_at = NULL WHERE broadcast_id = %d AND status = %s', $c_table, 'pending', '', $broadcast_id, 'failed' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET failed_count = 0, status = %s WHERE id = %d', $b_table, 'sending', $broadcast_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		$fresh = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $b_table, $broadcast_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( ! $fresh ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Broadcast not found.', 'captain-funnel' ) ) );
			return;
		}

		wp_send_json_success(
			array(
				'requeued' => $failed_before,
				'sent'     => (int) $fresh->sent_count,
				'failed'   => 0,
				'total'    => (int) $fresh->total_count,
				'status'   => $fresh->status,
			)
		);
	}

	/**
	 * Reset a completed broadcast so it can be sent again - puts every
	 * contact back to 'pending' and zeroes sent/failed counts, without
	 * touching the contact list itself. Used by the "Resend to All"
	 * button once a one-time broadcast has finished sending.
	 */
	private function ajax_resend_broadcast() {
		global $wpdb;
		$broadcast_id = absint( $_POST['broadcast_id'] ?? 0 );

		if ( ! $broadcast_id ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Invalid broadcast.', 'captain-funnel' ) ) );
			return;
		}

		$c_table = $wpdb->prefix . 'capf_broadcast_contacts';
		$b_table = $wpdb->prefix . 'capf_broadcasts';

		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET status = %s, response = %s, sent_at = NULL WHERE broadcast_id = %d', $c_table, 'pending', '', $broadcast_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$b_table,
			array(
				'sent_count'   => 0,
				'failed_count' => 0,
			),
			array( 'id' => $broadcast_id )
		);

		$fresh = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $b_table, $broadcast_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( ! $fresh ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Broadcast not found.', 'captain-funnel' ) ) );
			return;
		}

		wp_send_json_success(
			array(
				'sent'   => 0,
				'failed' => 0,
				'total'  => (int) $fresh->total_count,
				'status' => $fresh->status,
			)
		);
	}

	/**
	 * Send one batch (CAPF_Broadcast_Runner::BATCH_SIZE contacts) right now.
	 * The React "Send Now" button calls this repeatedly, showing a progress
	 * bar, until 'remaining' comes back 0 - this keeps a 100-200 contact
	 * broadcast from ever needing one single, timeout-prone request.
	 */
	private function ajax_send_broadcast_batch() {
		$broadcast_id = absint( $_POST['broadcast_id'] ?? 0 );

		if ( ! $broadcast_id ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Invalid broadcast.', 'captain-funnel' ) ) );
			return;
		}

		$result = CAPF_Broadcast_Runner::send_batch( $broadcast_id, CAPF_Broadcast_Runner::BATCH_SIZE, 'manual' );

		if ( empty( $result['success'] ) ) {
			wp_send_json_error( $result );
			return;
		}

		wp_send_json_success( $result );
	}

	/**
	 * Run history for a broadcast - "which day/time did this event fire, and
	 * how many did it send/fail that time" - filterable by day/week/month.
	 */
	private function ajax_get_broadcast_runs() {
		global $wpdb;
		$broadcast_id = absint( $_POST['broadcast_id'] ?? 0 );
		$filter       = sanitize_key( wp_unslash( $_POST['filter'] ?? 'all' ) );

		if ( ! $broadcast_id ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Invalid broadcast.', 'captain-funnel' ) ) );
			return;
		}

		$table = $wpdb->prefix . 'capf_broadcast_runs';

		// run_at is stored in the site's time zone, so the ranges are built
		// in that time zone too.
		$today = new DateTimeImmutable( 'today', wp_timezone() );

		$since = null;
		if ( 'day' === $filter ) {
			$since = $today->format( 'Y-m-d H:i:s' );
		} elseif ( 'week' === $filter ) {
			$since = $today->modify( 'monday this week' )->format( 'Y-m-d H:i:s' );
		} elseif ( 'month' === $filter ) {
			$since = $today->format( 'Y-m-01 00:00:00' );
		}

		if ( $since ) {
			$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->prepare( 'SELECT id, run_at, trigger_type, sent_count, failed_count FROM %i WHERE broadcast_id = %d AND run_at >= %s ORDER BY run_at DESC LIMIT 200', $table, $broadcast_id, $since )
			);
		} else {
			$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->prepare( 'SELECT id, run_at, trigger_type, sent_count, failed_count FROM %i WHERE broadcast_id = %d ORDER BY run_at DESC LIMIT 200', $table, $broadcast_id )
			);
		}

		wp_send_json_success( $rows );
	}

	/**
	 * AJAX handler: test broadcast connection.
	 *
	 * @return void
	 */
	private function ajax_test_broadcast_connection() {
		global $wpdb;
		$token           = sanitize_text_field( wp_unslash( $_POST['access_token'] ?? '' ) );
		$phone_number_id = sanitize_text_field( wp_unslash( $_POST['phone_number_id'] ?? '' ) );
		$broadcast_id    = absint( $_POST['broadcast_id'] ?? 0 );

		// A masked token means "unchanged" - pull the real, saved one for the test.
		if ( '' !== $token && false !== strpos( $token, '*' ) && $broadcast_id ) {
			$token = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT access_token FROM %i WHERE id = %d', $wpdb->prefix . 'capf_broadcasts', $broadcast_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		}

		// Fall back to the plugin's global Settings connection if this broadcast uses it.
		if ( '' === $token || '' === $phone_number_id ) {
			$settings        = CAPF_WhatsApp_API::get_settings();
			$token           = '' !== $token ? $token : sanitize_text_field( $settings['access_token'] ?? '' );
			$phone_number_id = '' !== $phone_number_id ? $phone_number_id : sanitize_text_field( $settings['phone_number_id'] ?? '' );
		}

		$result = CAPF_WhatsApp_API::test_connection_with( CAPF_WhatsApp_API::decrypt_token( $token ), $phone_number_id );

		if ( $result['success'] ) {
			wp_send_json_success( array( 'message' => $result['message'] ) );
		} else {
			wp_send_json_error( array( 'message' => $result['message'] ) );
		}
	}

	// ── Chat Widget ───────────────────────────────────────────────────────────

	/**
	 * Webhook endpoint details for the Custom Automation integration.
	 * The key itself is never returned here, only whether one is set.
	 */
	private function ajax_get_webhook_info() {
		$settings = (array) get_option( 'capf_settings', array() );

		wp_send_json_success(
			array(
				'endpoint' => rest_url( 'capf/v1/trigger' ),
				'header'   => 'X-CAPF-API-Key',
				'key_set'  => ! empty( $settings['webhook_api_key'] ),
			)
		);
	}

	/**
	 * Create a new webhook API key. The full key is returned once, in this
	 * response, and is not shown again.
	 */
	private function ajax_regenerate_webhook_key() {
		$settings                    = (array) get_option( 'capf_settings', array() );
		$key                         = wp_generate_password( 40, false, false );
		$settings['webhook_api_key'] = $key;

		update_option( 'capf_settings', $settings );

		wp_send_json_success( array( 'key' => $key ) );
	}

	/**
	 * AJAX handler: get chat widget settings.
	 *
	 * @return void
	 */
	private function ajax_get_chat_widget_settings() {
		$settings = CAPF_Chat_Widget::get_settings();

		// WooCommerce-only visibility scope (specific products/categories) should
		// only be offered when WooCommerce is actually active.
		$registry                       = CAPF_Integration_Registry::instance();
		$woocommerce                    = $registry->get_registered( 'woocommerce' );
		$settings['woocommerce_active'] = $woocommerce ? $woocommerce->is_available() : false;

		// Give the React UI a simple page picker to build the include/exclude list from.
		$pages                       = get_pages(
			array(
				'sort_column' => 'post_title',
				'number'      => 200,
			)
		);
		$settings['available_pages'] = $pages ? wp_list_pluck( $pages, 'post_title', 'ID' ) : array();

		wp_send_json_success( $settings );
	}

	/**
	 * AJAX handler: save chat widget settings.
	 *
	 * @return void
	 */
	private function ajax_save_chat_widget_settings() {
		$raw      = isset( $_POST['settings'] ) ? wp_unslash( $_POST['settings'] ) : '{}'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$incoming = json_decode( $raw, true );

		if ( ! is_array( $incoming ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Invalid settings data.', 'captain-funnel' ) ) );
			return;
		}

		update_option( 'capf_chat_widget_settings', CAPF_Chat_Widget::sanitize_settings( $incoming ) );
		wp_send_json_success( array( 'message' => esc_html__( 'Chat widget settings saved successfully.', 'captain-funnel' ) ) );
	}

	/**
	 * AJAX handler: check install/active status of sibling plugins.
	 *
	 * @return void
	 */
	private function ajax_get_products_status() {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Permission denied.', 'captain-funnel' ) ) );
		}

		$slugs_raw = isset( $_POST['slugs'] ) ? sanitize_text_field( wp_unslash( $_POST['slugs'] ) ) : '';
		$slugs     = array_filter( array_map( 'sanitize_key', explode( ',', $slugs_raw ) ) );

		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$installed = get_plugins();
		$statuses  = array();

		foreach ( $slugs as $slug ) {
			$status      = 'not_installed';
			$plugin_file = '';

			foreach ( array_keys( $installed ) as $file ) {
				if ( 0 === strpos( $file, $slug . '/' ) ) {
					$plugin_file = $file;
					break;
				}
			}

			if ( $plugin_file ) {
				$status = is_plugin_active( $plugin_file ) ? 'active' : 'installed';
			}

			$statuses[ $slug ] = $status;
		}

		wp_send_json_success( $statuses );
	}

	/**
	 * AJAX handler: get MCP settings.
	 *
	 * @return void
	 */
	private function ajax_get_mcp_settings() {
		$settings = get_option( 'capf_mcp_settings', array() );
		$settings = is_array( $settings ) ? $settings : array();

		$user_id   = get_current_user_id();
		$user      = wp_get_current_user();
		$site_name = get_bloginfo( 'name' );

		$can_app_pwd     = class_exists( 'WP_Application_Passwords' );
		$app_pwd_warning = null;
		if ( ! $can_app_pwd ) {
			$app_pwd_warning = __( 'Application passwords are not available on this site.', 'captain-funnel' );
		} elseif ( function_exists( 'wp_is_application_passwords_available' ) && ! wp_is_application_passwords_available() ) {
			$can_app_pwd     = false;
			$app_pwd_warning = __( 'Application passwords are not available on this site. Your site may require HTTPS, or a plugin may have disabled them.', 'captain-funnel' );
		} elseif ( $user && function_exists( 'wp_is_application_password_available_for_user' ) && ! wp_is_application_password_available_for_user( $user ) ) {
			$can_app_pwd     = false;
			$app_pwd_warning = __( 'Application passwords are turned off for your user account. Enable them on your profile page before connecting.', 'captain-funnel' );
		}

		$test_completed = get_user_meta( $user_id, 'capf_mcp_test_completed', true );
		$server_url     = class_exists( 'Elementor\MCP\Composer\Mcp\Registry' ) ? rest_url( 'elementor/mcp/' ) : rest_url();
		$server_name    = ( sanitize_title( $site_name ) ? sanitize_title( $site_name ) . '-captain-funnel' : 'captain-funnel' );

		$data = array(
			'settings'                          => $settings,
			'site_name'                         => $site_name,
			'site_url'                          => site_url(),
			'rest_url'                          => rest_url(),
			'server_url'                        => $server_url,
			'server_name'                       => $server_name,
			'has_elementor_mcp'                 => class_exists( 'Elementor\MCP\Composer\Mcp\Registry' ),
			'current_user_login'                => $user && $user->exists() ? $user->user_login : '',
			'test_completed'                    => ! empty( $test_completed ) ? $test_completed : null,
			'can_generate_application_password' => $can_app_pwd,
			'application_password_warning'      => $app_pwd_warning,
		);

		wp_send_json_success( $data );
	}

	/**
	 * AJAX handler: generate MCP Application Password credentials.
	 *
	 * @return void
	 */
	private function ajax_generate_mcp_credentials() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'You are not allowed to generate credentials.', 'captain-funnel' ) ) );
			return;
		}

		$user = wp_get_current_user();
		if ( ! $user || ! $user->exists() ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Could not determine the current user.', 'captain-funnel' ) ) );
			return;
		}

		if ( ! class_exists( 'WP_Application_Passwords' ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Application passwords are not available on this site.', 'captain-funnel' ) ) );
			return;
		}

		$client = ! empty( $_POST['client'] ) ? sanitize_text_field( wp_unslash( $_POST['client'] ) ) : 'cursor';

		$created = WP_Application_Passwords::create_new_application_password(
			$user->ID,
			array(
				'name' => sprintf(
					'Captain Funnel MCP - %s (%s)',
					ucwords( str_replace( '-', ' ', $client ) ),
					gmdate( 'Y-m-d H:i:s' )
				),
			)
		);

		if ( is_wp_error( $created ) ) {
			wp_send_json_error( array( 'message' => $created->get_error_message() ) );
			return;
		}

		list( $password ) = $created;
		$site_name        = get_bloginfo( 'name' );
		$username         = $user->user_login;
		$chunked_pwd      = WP_Application_Passwords::chunk_password( $password );
		$server_url       = class_exists( 'Elementor\MCP\Composer\Mcp\Registry' ) ? rest_url( 'elementor/mcp/' ) : rest_url();
		$server_name      = ( sanitize_title( $site_name ) ? sanitize_title( $site_name ) . '-captain-funnel' : 'captain-funnel' );
		$encoded_creds    = base64_encode( $username . ':' . $password );

		wp_send_json_success(
			array(
				'username'           => $username,
				'password'           => $chunked_pwd,
				'serverUrl'          => $server_url,
				'serverName'         => $server_name,
				'encodedCredentials' => $encoded_creds,
				'client'             => $client,
			)
		);
	}

	/**
	 * AJAX handler: validate client test response.
	 *
	 * @return void
	 */
	private function ajax_validate_mcp_response() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Permission denied.', 'captain-funnel' ) ) );
			return;
		}

		$response_raw = isset( $_POST['response'] ) ? wp_unslash( $_POST['response'] ) : '';
		$trimmed      = trim( (string) $response_raw );

		if ( '' === $trimmed ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Please paste the response from your AI client.', 'captain-funnel' ) ) );
			return;
		}

		$candidate = $trimmed;
		if ( preg_match( '/```(?:json)?\s*(.*?)```/is', $trimmed, $matches ) ) {
			$candidate = trim( $matches[1] );
		}

		$decoded = json_decode( $candidate, true );
		if ( null === $decoded && ( 0 === strpos( $candidate, '{' ) || 0 === strpos( $candidate, '[' ) ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'The pasted response could not be parsed as valid JSON.', 'captain-funnel' ) ) );
			return;
		}

		$user_id   = get_current_user_id();
		$test_data = array(
			'completed' => true,
			'timestamp' => time(),
		);

		update_user_meta( $user_id, 'capf_mcp_test_completed', $test_data );

		wp_send_json_success( $test_data );
	}

	/**
	 * AJAX handler: save single MCP setting.
	 *
	 * @return void
	 */
	private function ajax_save_mcp_setting() {
		$key   = sanitize_key( wp_unslash( $_POST['key'] ?? '' ) );
		$value = sanitize_text_field( wp_unslash( $_POST['value'] ?? '' ) );

		$allowed = array(
			'mcp_enabled',
			'mcp_ability_list_funnels',
			'mcp_ability_get_funnel',
			'mcp_ability_create_funnel',
			'mcp_ability_update_funnel',
			'mcp_ability_delete_funnel',
			'mcp_ability_get_stats',
			'mcp_ability_list_logs',
			'mcp_ability_list_broadcasts',
			'mcp_ability_diagnose',
		);

		if ( ! $key || ! in_array( $key, $allowed, true ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Invalid setting key.', 'captain-funnel' ) ) );
			return;
		}

		$settings         = (array) get_option( 'capf_mcp_settings', array() );
		$settings[ $key ] = $value;
		update_option( 'capf_mcp_settings', $settings );

		wp_send_json_success( array( 'message' => esc_html__( 'Setting saved.', 'captain-funnel' ) ) );
	}

	/**
	 * AJAX handler: install (if needed) and activate a sibling plugin from WordPress.org.
	 *
	 * @return void
	 */
	private function ajax_install_activate_product() {
		if ( ! current_user_can( 'install_plugins' ) || ! current_user_can( 'activate_plugins' ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Permission denied.', 'captain-funnel' ) ) );
		}

		$slug = isset( $_POST['slug'] ) ? sanitize_key( wp_unslash( $_POST['slug'] ) ) : '';

		$allowed_slugs = array(
			'captain-advance-filter',
			'captain-widgets-kit',
			'captain-social-review',
			'captain-feed-for-youtube',
			'captain-live-chat',
			'captain-media-shield',
		);
		if ( ! in_array( $slug, $allowed_slugs, true ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Invalid plugin.', 'captain-funnel' ) ) );
		}

		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		// Already installed? Just activate it.
		$installed   = get_plugins();
		$plugin_file = '';
		foreach ( array_keys( $installed ) as $file ) {
			if ( 0 === strpos( $file, $slug . '/' ) ) {
				$plugin_file = $file;
				break;
			}
		}

		if ( $plugin_file ) {
			if ( is_plugin_active( $plugin_file ) ) {
				wp_send_json_success( array( 'status' => 'active', 'message' => esc_html__( 'Plugin is already active.', 'captain-funnel' ) ) );
			}
			$activated = activate_plugin( $plugin_file );
			if ( is_wp_error( $activated ) ) {
				wp_send_json_error( array( 'message' => $activated->get_error_message() ) );
			}
			wp_send_json_success( array( 'status' => 'active', 'message' => esc_html__( 'Plugin activated successfully.', 'captain-funnel' ) ) );
		}

		// Not installed yet - fetch from WordPress.org and install.
		if ( ! function_exists( 'plugins_api' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
		}
		if ( ! function_exists( 'request_filesystem_credentials' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( ! class_exists( 'Plugin_Upgrader' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		}

		$api = plugins_api(
			'plugin_information',
			array(
				'slug'   => $slug,
				'fields' => array( 'sections' => false ),
			)
		);

		if ( is_wp_error( $api ) || empty( $api->download_link ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Could not find plugin on WordPress.org.', 'captain-funnel' ) ) );
		}

		$skin     = new WP_Ajax_Upgrader_Skin();
		$upgrader = new Plugin_Upgrader( $skin );
		$result   = $upgrader->install( $api->download_link );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}
		if ( false === $result ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Installation failed. Check file permissions.', 'captain-funnel' ) ) );
		}

		$plugin_file = $upgrader->plugin_info();
		if ( ! $plugin_file ) {
			wp_send_json_success( array( 'status' => 'installed', 'message' => esc_html__( 'Installed, but could not determine plugin file to activate.', 'captain-funnel' ) ) );
		}

		$activated = activate_plugin( $plugin_file );
		if ( is_wp_error( $activated ) ) {
			wp_send_json_success( array( 'status' => 'installed', 'message' => $activated->get_error_message() ) );
		}

		wp_send_json_success( array( 'status' => 'active', 'message' => esc_html__( 'Plugin installed and activated successfully.', 'captain-funnel' ) ) );
	}

	/**
	 * AJAX: Get paginated conversations for WhatsApp Inbox.
	 */
	private function ajax_inbox_get_conversations(): void {
		$search      = sanitize_text_field( wp_unslash( $_POST['search'] ?? '' ) );
		$unread_only = ! empty( $_POST['unread_only'] ) && 'false' !== $_POST['unread_only'];
		$paged       = max( 1, (int) ( $_POST['page'] ?? 1 ) );
		$per_page    = max( 1, min( 100, (int) ( $_POST['per_page'] ?? 20 ) ) );

		$result = CAPF_Inbox::get_conversations(
			array(
				'search'      => $search,
				'unread_only' => $unread_only,
				'paged'       => $paged,
				'per_page'    => $per_page,
			)
		);

		wp_send_json_success( $result );
	}

	/**
	 * AJAX: Get messages for one conversation.
	 */
	private function ajax_inbox_get_messages(): void {
		$conversation_id = absint( $_POST['conversation_id'] ?? 0 );
		if ( ! $conversation_id ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Invalid conversation ID.', 'captain-funnel' ) ) );
			return;
		}

		$since_id = absint( $_POST['since_id'] ?? 0 );
		$paged    = max( 1, (int) ( $_POST['page'] ?? 1 ) );
		$per_page = max( 1, min( 200, (int) ( $_POST['per_page'] ?? 50 ) ) );

		$result = CAPF_Inbox::get_messages(
			$conversation_id,
			array(
				'since_id' => $since_id,
				'paged'    => $paged,
				'per_page' => $per_page,
			)
		);

		wp_send_json_success( $result );
	}

	/**
	 * AJAX: Mark conversation as read.
	 */
	private function ajax_inbox_mark_read(): void {
		$conversation_id = absint( $_POST['conversation_id'] ?? 0 );
		if ( ! $conversation_id ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Invalid conversation ID.', 'captain-funnel' ) ) );
			return;
		}

		CAPF_Inbox::mark_as_read( $conversation_id );
		wp_send_json_success( array( 'message' => esc_html__( 'Marked as read.', 'captain-funnel' ) ) );
	}

	/**
	 * AJAX: Send reply from WhatsApp Inbox.
	 */
	private function ajax_inbox_send_reply(): void {
		$conversation_id = absint( $_POST['conversation_id'] ?? 0 );
		if ( ! $conversation_id ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Invalid conversation ID.', 'captain-funnel' ) ) );
			return;
		}

		global $wpdb;
		$conv_table = CAPF_Inbox::get_conversations_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$conv = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE id = %d LIMIT 1', $conv_table, $conversation_id )
		);

		if ( ! $conv ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Conversation not found.', 'captain-funnel' ) ) );
			return;
		}

		$reply_type = sanitize_key( wp_unslash( $_POST['reply_type'] ?? 'text' ) );

		if ( 'template' === $reply_type ) {
			$template_name = sanitize_text_field( wp_unslash( $_POST['template_name'] ?? '' ) );
			$language      = sanitize_text_field( wp_unslash( $_POST['template_language'] ?? 'en_US' ) );
			$variables     = sanitize_text_field( wp_unslash( $_POST['variables'] ?? '' ) );

			if ( empty( $template_name ) ) {
				wp_send_json_error( array( 'message' => esc_html__( 'Template name is required.', 'captain-funnel' ) ) );
				return;
			}

			$result = CAPF_WhatsApp_API::send_inbox_template( $conv->wa_id, $template_name, $language, $variables );

			if ( ! $result['success'] ) {
				wp_send_json_error( array( 'message' => $result['response'] ?? esc_html__( 'Failed to send template message.', 'captain-funnel' ) ) );
				return;
			}

			wp_send_json_success(
				array(
					'message' => esc_html__( 'Template message sent successfully.', 'captain-funnel' ),
					'wamid'   => $result['wamid'] ?? '',
				)
			);
			return;
		}

		// Free-form text reply - enforce 24-hour customer service window rule.
		$window = CAPF_Inbox::get_window_status( $conv->last_inbound_at );

		if ( ! $window['window_open'] ) {
			wp_send_json_error(
				array(
					'code'    => 'window_closed',
					'message' => esc_html__( '24-hour window closed. You can only send an approved template.', 'captain-funnel' ),
				)
			);
			return;
		}

		$message = sanitize_textarea_field( wp_unslash( $_POST['message'] ?? '' ) );
		if ( '' === trim( $message ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Message body cannot be empty.', 'captain-funnel' ) ) );
			return;
		}

		$result = CAPF_WhatsApp_API::send_inbox_text( $conv->wa_id, $message );

		if ( ! $result['success'] ) {
			wp_send_json_error( array( 'message' => $result['response'] ?? esc_html__( 'Failed to send WhatsApp message.', 'captain-funnel' ) ) );
			return;
		}

		wp_send_json_success(
			array(
				'message' => esc_html__( 'Message sent successfully.', 'captain-funnel' ),
				'wamid'   => $result['wamid'] ?? '',
			)
		);
	}

	/**
	 * AJAX: Regenerate webhook verify token.
	 */
	private function ajax_inbox_regenerate_verify_token(): void {
		$new_token = wp_generate_password( 32, false );
		$settings  = (array) get_option( 'capf_settings', array() );
		$settings['webhook_verify_token'] = $new_token;
		update_option( 'capf_settings', $settings );

		wp_send_json_success(
			array(
				'webhook_verify_token' => $new_token,
				'message'              => esc_html__( 'Verify token regenerated.', 'captain-funnel' ),
			)
		);
	}

	// phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
}
