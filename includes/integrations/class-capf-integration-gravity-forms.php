<?php
/**
 * Gravity Forms integration.
 *
 * @package captain-funnel
 * @license     GPL-2.0-or-later https://www.gnu.org/licenses/gpl-2.0.html
 * @copyright   Copyright (C) 2024 devangvachheta
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class CAPF_Integration_GravityForms
 */
class CAPF_Integration_GravityForms extends CAPF_Integration_Base {

	public function get_slug(): string     { return 'gravity_forms'; }
	public function get_label(): string    { return 'Gravity Forms'; }
	public function get_category(): string { return 'Form Submissions'; }
	public function get_plugin_file(): string { return 'gravityforms/gravityforms.php'; }

	public function get_triggers(): array {
		return array(
			'gf_form_submitted' => array(
				'label'       => __( 'Form Submitted', 'captain-funnel' ),
				'description' => __( 'Fires after Gravity Forms submission. Detection is by field TYPE, not label: add a Phone field (not a plain Single Line Text field) or the phone will not be picked up and only the admin gets notified.', 'captain-funnel' ),
				'variables'   => array(
					'{form_name}'    => __( 'Form title', 'captain-funnel' ),
					'{form_id}'      => __( 'Form ID', 'captain-funnel' ),
					'{entry_id}'     => __( 'Entry ID', 'captain-funnel' ),
					'{sender_name}'  => __( 'Submitter name. Requires a Name-type field (uses its First + Last inputs).', 'captain-funnel' ),
					'{sender_email}' => __( 'Submitter email. Requires an Email-type field.', 'captain-funnel' ),
					'{sender_phone}' => __( 'Submitter phone. Requires a Phone-type field.', 'captain-funnel' ),
					'{site_name}'    => __( 'Website name', 'captain-funnel' ),
				),
			),
		);
	}

	public function register_hooks(): void {
		add_action( 'gform_after_submission', array( $this, 'on_submit' ), 10, 2 );
	}

	public function on_submit( array $entry, array $form ): void {
		$phone = '';
		$name  = '';
		$email = '';

		// Walk form fields to find phone, name, email by type.
		foreach ( $form['fields'] ?? array() as $field ) {
			$field_id    = $field->id;
			$field_type  = $field->type;
			$field_value = $entry[ $field_id ] ?? '';

			if ( 'phone' === $field_type && empty( $phone ) ) {
				$phone = preg_replace( '/[^0-9]/', '', $field_value );
			} elseif ( 'name' === $field_type && empty( $name ) ) {
				$name = trim(
					( $entry[ $field_id . '.3' ] ?? '' ) . ' ' .
					( $entry[ $field_id . '.6' ] ?? '' )
				);
			} elseif ( 'email' === $field_type && empty( $email ) ) {
				$email = $entry[ $field_id ] ?? '';
			}
		}

		$vars = array(
			'{form_name}'    => sanitize_text_field( $form['title'] ?? '' ),
			'{form_id}'      => (string) ( $form['id'] ?? '' ),
			'{entry_id}'     => (string) ( $entry['id'] ?? '' ),
			'{sender_name}'  => sanitize_text_field( $name ),
			'{sender_email}' => sanitize_email( $email ),
			'{sender_phone}' => sanitize_text_field( $phone ),
		);

		if ( empty( $phone ) ) {
			$this->notify_admin( sprintf( /* translators: %s: form name */ __( 'New Gravity Forms submission on "%s".', 'captain-funnel' ), $vars['{form_name}'] ) );
			return;
		}

		$this->fire_trigger( 'gf_form_submitted', $phone, $vars, (int) ( $entry['id'] ?? 0 ) );
	}
}
