<?php
/**
 * Abstract base class for all CAPF integrations.
 *
 * Every integration extends this class and implements the required methods.
 * The registry loads only integrations whose plugin is actually active.
 *
 * @package captain-funnel
 * @license     GPL-2.0-or-later https://www.gnu.org/licenses/gpl-2.0.html
 * @copyright   Copyright (C) 2024 devangvachheta
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Abstract Class CAPF_Integration_Base
 */
abstract class CAPF_Integration_Base {

	/**
	 * Unique slug, e.g. 'woocommerce', 'cf7', 'learndash'.
	 *
	 * @return string
	 */
	abstract public function get_slug(): string;

	/**
	 * Human-readable label shown in the UI.
	 *
	 * @return string
	 */
	abstract public function get_label(): string;

	/**
	 * Category label shown in UI grouping.
	 *
	 * @return string
	 */
	abstract public function get_category(): string;

	/**
	 * Return the main plugin file path relative to plugins dir.
	 * Used by registry to check is_plugin_active().
	 * Return empty string for WordPress core integrations (always active).
	 *
	 * @return string e.g. 'woocommerce/woocommerce.php'
	 */
	abstract public function get_plugin_file(): string;

	/**
	 * Return all triggers this integration provides.
	 *
	 * Format:
	 * [
	 *   'trigger_key' => [
	 *     'label'       => 'Human label',
	 *     'description' => 'When this fires',
	 *     'variables'   => [ '{var}' => 'Description', ... ],
	 *   ],
	 * ]
	 *
	 * @return array
	 */
	abstract public function get_triggers(): array;

	/**
	 * Register WordPress hooks for this integration.
	 * Called only when the integration's plugin is active.
	 */
	abstract public function register_hooks(): void;

	/**
	 * Check if the required plugin is active.
	 *
	 * get_plugin_file() may return several candidate paths separated by "|"
	 * for plugins that ship as separate free/pro builds under different
	 * folder names (e.g. wpforms-lite/wpforms.php vs wpforms/wpforms.php).
	 * The integration is considered available if any one of them is active.
	 *
	 * @return bool
	 */
	public function is_available(): bool {
		$plugin_file = $this->get_plugin_file();

		// WordPress core events — always available.
		if ( empty( $plugin_file ) ) {
			return true;
		}

		$candidates = array_filter( array_map( 'trim', explode( '|', $plugin_file ) ) );

		foreach ( $candidates as $candidate ) {
			if ( $this->is_single_plugin_active( $candidate ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Check whether one specific plugin file is active.
	 *
	 * @param string $plugin_file Relative plugin file, e.g. 'wpforms/wpforms.php'.
	 * @return bool
	 */
	private function is_single_plugin_active( string $plugin_file ): bool {
		// Primary check: use is_plugin_active() if available (always works in admin).
		if ( function_exists( 'is_plugin_active' ) ) {
			return is_plugin_active( $plugin_file );
		}

		// Front-end fallback: is_plugin_active() requires wp-admin/includes/plugin.php
		// which isn't loaded on the front-end. Manually requiring it can fail on some
		// hosts. Instead, check the active_plugins option directly — same data source,
		// no file dependency.
		$active_plugins = (array) get_option( 'active_plugins', array() );

		// Also check network-activated plugins for multisite.
		if ( is_multisite() ) {
			$network_plugins = array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) );
			$active_plugins  = array_merge( $active_plugins, $network_plugins );
		}

		return in_array( $plugin_file, $active_plugins, true );
	}

	/**
	 * Fire a trigger: resolve named template → send WhatsApp → log it.
	 *
	 * @param string $trigger_key    Trigger key, e.g. 'order_completed'.
	 * @param string $phone          Recipient phone in E.164 format.
	 * @param array  $variables      Key-value pairs for template replacement.
	 * @param int    $ref_id         Optional reference ID (order ID, form entry ID, etc.).
	 * @param string $template_label Which named template to use (e.g. 'welcome', 'follow_up').
	 *                               Defaults to 'default' — the template created before named
	 *                               templates existed, or a site's first/only template.
	 */
	protected function fire_trigger( string $trigger_key, string $phone, array $variables, int $ref_id = 0, string $template_label = 'default' ): void {

		if ( empty( $phone ) ) {
			return;
		}

		// Sanitize phone — digits only.
		$phone = preg_replace( '/[^0-9]/', '', $phone );
		if ( empty( $phone ) ) {
			return;
		}

		// ── Check enabled_statuses (WooCommerce only) ────────────────────────────
		// If this is a WooCommerce order-status trigger, verify the admin has
		// enabled notifications for this particular status in Settings.
		if ( 'woocommerce' === $this->get_slug() && 0 === strpos( $trigger_key, 'wc_order_' ) ) {
			$settings         = (array) get_option( 'capf_settings', array() );
			$enabled_statuses = (array) ( $settings['enabled_statuses'] ?? array() );

			// Map trigger key back to WC status slug
			$status_from_trigger = str_replace( 'wc_order_', '', $trigger_key );
			$status_from_trigger = str_replace( '_', '-', $status_from_trigger );

			if ( ! empty( $enabled_statuses ) && ! in_array( $status_from_trigger, $enabled_statuses, true ) ) {
				// Status not enabled — silently skip (no log spam)
				return;
			}
		}

		// ── Add {site_name} to every trigger's variables ─────────────────────────
		$variables['{site_name}'] = get_bloginfo( 'name' );

		$template = $this->get_template( $trigger_key, $template_label );
		if ( empty( $template ) ) {
			// Log the skip so admins can see it in WA Funnel → Logs and diagnose easily.
			CAPF_Logger::log(
				array(
					'order_id'         => $ref_id,
					'customer_phone'   => $phone,
					'message'          => '',
					'status'           => 'skipped',
					'response'         => 'No active "' . $template_label . '" template found for integration "' . $this->get_slug() . '" / trigger "' . $trigger_key . '". Go to WA Funnel → Integrations to create one.',
					'integration_slug' => $this->get_slug(),
					'trigger_key'      => $trigger_key,
				)
			);
			return;
		}

		$message = $this->parse_variables( $template['template_body'], $variables );

		// Fix: log as pending and dispatch the actual API call via WP-Cron
		// instead of sending synchronously here. This request may be a
		// checkout or form submission — a slow or erroring WhatsApp Cloud
		// API (including the built-in retry/backoff sleeps) must never
		// block it. CAPF_Funnel_Runner::dispatch_message() performs the
		// real send and updates this log entry's status.
		$log_id = CAPF_Logger::log(
			array(
				'order_id'         => $ref_id,
				'customer_phone'   => $phone,
				'message'          => $message,
				'status'           => 'pending',
				'response'         => '',
				'integration_slug' => $this->get_slug(),
				'trigger_key'      => $trigger_key,
			)
		);

		// Pass this named template's own message settings straight through to
		// the dispatcher (as an array) instead of just the integration slug —
		// each named template can point at a different Meta-approved template,
		// so the send step must not re-resolve "the" settings for this slug.
		wp_schedule_single_event(
			time(),
			'capf_dispatch_message',
			array(
				(int) $log_id,
				$phone,
				$message,
				array(
					'message_type'          => $template['message_type'],
					'template_name'         => $template['template_name'],
					'template_language'     => $template['template_language'],
					'template_no_variables' => $template['template_no_variables'],
				),
			)
		);

		// Dispatch to funnel runner.
		do_action( 'capf_trigger_fired', $this->get_slug(), $trigger_key, $variables, $ref_id );
	}

	/**
	 * Retrieve a saved NAMED template for this integration + trigger.
	 *
	 * @param string $trigger_key    Trigger key.
	 * @param string $template_label Which named template (e.g. 'default', 'welcome').
	 * @return array Empty array if none found/active, otherwise the full row:
	 *               template_body, message_type, template_name, template_language,
	 *               template_no_variables.
	 */
	protected function get_template( string $trigger_key, string $template_label = 'default' ): array {
		global $wpdb;
		$table = $wpdb->prefix . 'capf_templates';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT template_body, message_type, template_name, template_language, template_no_variables
				FROM %i WHERE integration_slug = %s AND trigger_key = %s AND template_label = %s AND status = 'active' LIMIT 1",
				$table,
				$this->get_slug(),
				$trigger_key,
				$template_label
			)
		);

		if ( ! $row ) {
			return array();
		}

		return array(
			'template_body'         => sanitize_textarea_field( $row->template_body ),
			'message_type'          => ( 'template' === $row->message_type ) ? 'template' : 'text',
			'template_name'         => sanitize_text_field( $row->template_name ),
			'template_language'     => $row->template_language ? sanitize_text_field( $row->template_language ) : 'en_US',
			'template_no_variables' => (bool) $row->template_no_variables,
		);
	}

	/**
	 * Replace template variable placeholders with actual values.
	 *
	 * @param string $template  Template string with {variable} placeholders.
	 * @param array  $variables Key-value map: [ '{var}' => 'value' ].
	 * @return string
	 */
	protected function parse_variables( string $template, array $variables ): string {
		// Always inject site name.
		$variables['{site_name}'] = get_bloginfo( 'name' );
		$variables['{site_url}']  = home_url();

		return str_replace(
			array_keys( $variables ),
			array_values( $variables ),
			$template
		);
	}

	/**
	 * Send admin notification WhatsApp message.
	 *
	 * @param string $message Message body.
	 */
	protected function notify_admin( string $message ): void {
		$settings    = (array) get_option( 'capf_settings', array() );
		$admin_phone = sanitize_text_field( $settings['admin_phone'] ?? '' );

		if ( empty( $admin_phone ) ) {
			return;
		}

		$phone = preg_replace( '/[^0-9]/', '', $admin_phone );
		if ( empty( $phone ) ) {
			return;
		}

		// Fix: same async dispatch as fire_trigger() — do not block the
		// current request on the outbound API call.
		$log_id = CAPF_Logger::log(
			array(
				'order_id'         => 0,
				'customer_phone'   => $phone,
				'message'          => $message,
				'status'           => 'pending',
				'response'         => '',
				'integration_slug' => $this->get_slug(),
				'trigger_key'      => 'admin_notification',
			)
		);

		wp_schedule_single_event(
			time(),
			'capf_dispatch_message',
			array( (int) $log_id, $phone, $message, $this->get_slug() )
		);
	}
}
