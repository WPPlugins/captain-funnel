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

	/**
	 * {@inheritDoc}
	 */
	public function get_slug(): string {
		return 'wpforms';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_label(): string {
		return 'WPForms';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_category(): string {
		return 'Form Submissions';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_plugin_file(): string {
		return 'wpforms-lite/wpforms.php|wpforms/wpforms.php';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_triggers(): array {
		return array(
			'wpforms_submitted' => array(
				'label'       => __( 'Form Submitted', 'captain-funnel' ),
				'description' => __( 'Fires when any WPForms form is submitted. Add a dedicated Phone field (type Phone) so it is detected; name field is matched by field name "name", "first-name" or "full-name".', 'captain-funnel' ),
				'variables'   => $this->get_common_form_vars(),
			),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function register_hooks(): void {
		add_action( 'wpforms_process_complete', array( $this, 'on_submit' ), 10, 4 );

		// Add a "WhatsApp" section to WPForms' own Settings panel in the form
		// builder - the documented way to extend that panel (the same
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
	 * Find a submitted value by field type first, then by field label.
	 *
	 * The label ("name" in the WPForms field array) is whatever the form
	 * builder typed, so it is only a fallback for forms that use a generic
	 * field with a matching label.
	 *
	 * @param array    $fields Submitted fields.
	 * @param string[] $types  WPForms field types to look for, e.g. 'name', 'email'.
	 * @param string[] $labels Lower case labels to fall back to.
	 * @return string
	 */
	private function find_field( array $fields, array $types, array $labels ): string {
		foreach ( $fields as $field ) {
			if ( in_array( $field['type'] ?? '', $types, true ) && isset( $field['value'] ) && is_scalar( $field['value'] ) && '' !== trim( (string) $field['value'] ) ) {
				return (string) $field['value'];
			}
		}

		foreach ( $fields as $field ) {
			if ( in_array( strtolower( trim( (string) ( $field['name'] ?? '' ) ) ), $labels, true ) && isset( $field['value'] ) && is_scalar( $field['value'] ) ) {
				return (string) $field['value'];
			}
		}

		return '';
	}

	/**
	 * Get common form vars.
	 *
	 * @return array
	 */
	private function get_common_form_vars(): array {
		return array(
			'{form_name}'    => __( 'Form title', 'captain-funnel' ),
			'{form_id}'      => __( 'Form ID', 'captain-funnel' ),
			'{entry_id}'     => __( 'Submission entry ID', 'captain-funnel' ),
			'{sender_name}'  => __( 'Submitter name. Taken from the Name field, or a field labelled name, first-name or full-name.', 'captain-funnel' ),
			'{sender_email}' => __( 'Submitter email. Taken from the Email field, or a field labelled email.', 'captain-funnel' ),
			'{sender_phone}' => __( 'Submitter phone. Requires a Phone-type field in the form.', 'captain-funnel' ),
			'{site_name}'    => __( 'Website name', 'captain-funnel' ),
		);
	}
}
