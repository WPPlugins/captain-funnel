<?php
/**
 * Plugin loader - wires up all classes, boots Integration Registry.
 *
 * @package captain-funnel
 * @license     GPL-2.0-or-later https://www.gnu.org/licenses/gpl-2.0.html
 * @copyright   Copyright (C) 2024 devangvachheta
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class CAPF_Loader
 */
class CAPF_Loader {

	/**
	 * Bootstrap the plugin.
	 */
	public function run() {
		$this->load_core_classes();
		$this->boot_registry();
		$this->boot_chat_widget();

		// Privacy policy text, personal data export and erase tools.
		$privacy = new CAPF_Privacy();
		$privacy->init();

		// Delete log entries past the retention period (checked once a day).
		add_action( 'capf_process_scheduled_messages', array( 'CAPF_Logger', 'purge_expired' ) );

		// Delete inbox messages past the retention period (checked once a day).
		add_action( 'capf_process_scheduled_messages', array( 'CAPF_Inbox', 'purge_expired' ) );

		// Register 2-way WhatsApp Webhook REST routes.
		add_action( 'rest_api_init', array( 'CAPF_Webhook', 'register_routes' ) );

		// Record outbound messages sent by any feature into Inbox conversations.
		add_action( 'capf_whatsapp_message_dispatched', array( 'CAPF_Inbox', 'record_outbound_message' ) );

		// Fix: the "Require phone at checkout" toggle (Settings → require_phone)
		// was saved and read but never actually applied to the checkout form.
		add_filter( 'woocommerce_billing_fields', array( $this, 'maybe_require_phone' ) );

		if ( is_admin() ) {
			$this->init_admin();
		}
	}

	/**
	 * Require all core class files.
	 */
	private function load_core_classes() {
		require_once CAPF_PLUGIN_DIR . 'includes/class-capf-logger.php';
		require_once CAPF_PLUGIN_DIR . 'includes/class-capf-whatsapp-api.php';
		require_once CAPF_PLUGIN_DIR . 'includes/class-capf-inbox.php';
		require_once CAPF_PLUGIN_DIR . 'includes/class-capf-webhook.php';
		require_once CAPF_PLUGIN_DIR . 'includes/class-capf-funnel-runner.php';
		require_once CAPF_PLUGIN_DIR . 'includes/class-capf-broadcast-runner.php';
		require_once CAPF_PLUGIN_DIR . 'includes/class-capf-integration-base.php';
		require_once CAPF_PLUGIN_DIR . 'includes/class-capf-integration-registry.php';
		require_once CAPF_PLUGIN_DIR . 'includes/class-capf-privacy.php';
		require_once CAPF_PLUGIN_DIR . 'includes/class-capf-abilities.php';
	}

	/**
	 * Boot the integration registry - discovers available plugins,
	 * registers hooks only for active + enabled integrations.
	 */
	private function boot_registry() {
		$registry = CAPF_Integration_Registry::instance();
		$registry->init();

		// Boot funnel runner (listens to capf_trigger_fired action).
		$funnel_runner = new CAPF_Funnel_Runner();
		$funnel_runner->init();

		// Boot bulk broadcast runner (rides the same hourly cron tick).
		CAPF_Broadcast_Runner::init();
	}

	/**
	 * Boot the floating WhatsApp chat widget - the plugin's only front-end
	 * output. Runs on both admin and front-end requests since the widget
	 * itself only ever renders on the front-end (its own checks handle that).
	 */
	private function boot_chat_widget() {
		require_once CAPF_PLUGIN_DIR . 'includes/class-capf-chat-widget.php';
		$chat_widget = new CAPF_Chat_Widget();
		$chat_widget->init();
	}

	/**
	 * Init admin panel.
	 */
	private function init_admin() {
		require_once CAPF_PLUGIN_DIR . 'admin/class-capf-admin.php';
		$admin = new CAPF_Admin();
		$admin->init();

		require_once CAPF_PLUGIN_DIR . 'admin/wp-menu/class-capf-menu.php';
		$menu = new CAPF_Menu();
		$menu->init();

		require_once CAPF_PLUGIN_DIR . 'admin/wp-menu/class-capf-plugin-links.php';
		require_once CAPF_PLUGIN_DIR . 'admin/class-capf-media-shield-notice.php';
		$plugin_links = new CAPF_Plugin_Links();
		$plugin_links->init();
	}

	/**
	 * Make billing phone required at checkout if admin has enabled it.
	 *
	 * @param array $fields WooCommerce billing fields.
	 * @return array
	 */
	public function maybe_require_phone( array $fields ): array {
		$settings = (array) get_option( 'capf_settings', array() );
		if ( ! empty( $settings['require_phone'] ) ) {
			$fields['billing_phone']['required']    = true;
			$fields['billing_phone']['label']       = esc_html__( 'Phone Number', 'captain-funnel' );
			$fields['billing_phone']['placeholder'] = esc_html__( 'e.g. 919876543210 (with country code)', 'captain-funnel' );
			$fields['billing_phone']['class'][]     = 'capf-required-phone';
		}
		return $fields;
	}
}
