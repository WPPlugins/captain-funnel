<?php
/**
 * WPForms integration.
 *
 * @package captain-funnel
 * @license     GPL-2.0-or-later https://www.gnu.org/licenses/gpl-2.0.html
 * @copyright   Copyright (C) 2024 devangvachheta
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class CAPF_Integration_WPForms
 */
class CAPF_Integration_WPForms extends CAPF_Integration_Base {

	public function get_slug(): string     { return 'wpforms'; }
	public function get_label(): string    { return 'WPForms'; }
	public function get_category(): string { return 'Form Submissions'; }
	public function get_plugin_file(): string { return 'wpforms-lite/wpforms.php|wpforms/wpforms.php'; }

	public function get_triggers(): array {
		return array(
			'wpforms_submitted' => array(
				'label'       => __( 'Form Submitted', 'captain-funnel' ),
				'description' => __( 'Fires when any WPForms form is submitted. Add a dedicated Phone field (type Phone) so it is detected; name field is matched by field name "name", "first-name" or "full-name".', 'captain-funnel' ),
				'variables'   => $this->get_common_form_vars(),
			),
		);
	}

	public function register_hooks(): void {
		add_action( 'wpforms_process_complete', array( $this, 'on_submit' ), 10, 4 );

		// Add a "WhatsApp" section to WPForms' own Settings panel in the form
		// builder — the documented way to extend that panel (the same
		// mechanism WPForms' own Notifications/Confirmations tabs use).
		// Fields render with wpforms_panel_field() below and are saved
		// automatically into $form_data['settings'][...] whenever the form
		// is saved, exactly like every other Settings-panel field.
		add_filter( 'wpforms_builder_settings_sections', array( $this, 'add_settings_section' ), 20, 2 );
		add_action( 'wpforms_form_settings_panel_content', array( $this, 'render_settings_section' ), 20 );
	}

	/**
	 * Register the "WhatsApp" tab inside the form builder's Settings panel.
	 *
	 * @param array $sections  Existing sections ( slug => label ).
	 * @param array $form_data Current form data.
	 * @return array
	 */
	public function add_settings_section( array $sections, array $form_data ): array {
		$sections['capf_whatsapp'] = __( 'WhatsApp', 'captain-funnel' );
		return $sections;
	}

	/**
	 * Render the "WhatsApp" tab's content: enable/disable this form, and pick
	 * which named template (from WA Funnel → Integrations → WPForms) it sends.
	 *
	 * @param \WPForms_Builder_Panel_Settings $instance Builder Settings panel instance.
	 */
	public function render_settings_section( $instance ): void {
		if ( ! function_exists( 'wpforms_panel_field' ) ) {
			return;
		}

		$form_data = $instance->form_data;
		$labels    = CAPF_Integration_Registry::instance()->get_active_template_labels( 'wpforms', 'wpforms_submitted' );

		$options = array();
		foreach ( $labels as $label ) {
			$options[ $label ] = ucwords( str_replace( array( '-', '_' ), ' ', $label ) );
		}

		echo '<div class="wpforms-panel-content-section wpforms-panel-content-section-capf_whatsapp">';
		echo '<div class="wpforms-panel-content-section-title">' . esc_html__( 'WhatsApp (Captain Funnel)', 'captain-funnel' ) . '</div>';

		wpforms_panel_field(
			'checkbox',
			'settings',
			'capf_whatsapp_enabled',
			$form_data,
			__( 'Send WhatsApp notification', 'captain-funnel' ),
			array(
				'default' => 1, // Unset (existing forms before this update) still behaves as enabled - no regression.
				'tooltip' => __( 'Enabled for this form', 'captain-funnel' ),
			)
		);

		if ( empty( $options ) ) {
			echo '<p>' . esc_html__( 'No active templates yet. Create one in WA Funnel → Integrations → WPForms.', 'captain-funnel' ) . '</p>';
		} else {
			wpforms_panel_field(
				'select',
				'settings',
				'capf_whatsapp_template',
				$form_data,
				__( 'Template', 'captain-funnel' ),
				array(
					'options' => $options,
					'default' => 'default',
				)
			);
		}

		echo '</div>';
	}

	public function on_submit( array $fields, array $entry, array $form_data, int $entry_id ): void {
		// A form owner can turn this off per-form from Settings → WhatsApp.
		$settings = (array) ( $form_data['settings'] ?? array() );
		if ( isset( $settings['capf_whatsapp_enabled'] ) && ! $settings['capf_whatsapp_enabled'] ) {
			return;
		}

		// Guard against wpforms_process_complete firing more than once for the
		// same entry — same defensive guard used for Gravity Forms.
		if ( $entry_id ) {
			$guard_key = 'capf_wpf_sent_' . $entry_id;
			if ( get_transient( $guard_key ) ) {
				return;
			}
			set_transient( $guard_key, 1, MINUTE_IN_SECONDS );
		}

		$phone = $this->extract_phone_from_fields( $fields );
		$vars  = array(
			'{form_name}'  => sanitize_text_field( $form_data['settings']['form_title'] ?? '' ),
			'{form_id}'    => (string) ( $form_data['id'] ?? '' ),
			'{entry_id}'   => (string) $entry_id,
			'{sender_name}'  => sanitize_text_field( $this->find_field( $fields, array( 'name', 'first-name', 'full-name' ) ) ),
			'{sender_email}' => sanitize_email( $this->find_field( $fields, array( 'email' ) ) ),
			'{sender_phone}' => sanitize_text_field( $phone ),
		);

		if ( empty( $phone ) ) {
			$this->notify_admin( sprintf( /* translators: %s: form name */ __( 'New WPForms submission on "%s".', 'captain-funnel' ), $vars['{form_name}'] ) );
			return;
		}

		$template_label = sanitize_key( $settings['capf_whatsapp_template'] ?? 'default' ) ?: 'default';

		$this->fire_trigger( 'wpforms_submitted', $phone, $vars, $entry_id, $template_label );
	}

	private function extract_phone_from_fields( array $fields ): string {
		$phone_types = array( 'phone', 'tel' );
		foreach ( $fields as $field ) {
			if ( in_array( $field['type'] ?? '', $phone_types, true ) && ! empty( $field['value'] ) ) {
				return preg_replace( '/[^0-9]/', '', $field['value'] );
			}
		}
		return '';
	}

	private function find_field( array $fields, array $slugs ): string {
		foreach ( $fields as $field ) {
			if ( in_array( strtolower( $field['name'] ?? '' ), $slugs, true ) ) {
				return $field['value'] ?? '';
			}
		}
		return '';
	}

	private function get_common_form_vars(): array {
		return array(
			'{form_name}'    => __( 'Form title', 'captain-funnel' ),
			'{form_id}'      => __( 'Form ID', 'captain-funnel' ),
			'{entry_id}'     => __( 'Submission entry ID', 'captain-funnel' ),
			'{sender_name}'  => __( 'Submitter name. Matched by field name: name, first-name, or full-name.', 'captain-funnel' ),
			'{sender_email}' => __( 'Submitter email. Matched by field name: email.', 'captain-funnel' ),
			'{sender_phone}' => __( 'Submitter phone. Requires a Phone-type field in the form.', 'captain-funnel' ),
			'{site_name}'    => __( 'Website name', 'captain-funnel' ),
		);
	}
}
