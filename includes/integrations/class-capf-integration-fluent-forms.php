<?php
/**
 * Fluent Forms integration.
 *
 * @package captain-funnel
 * @license     GPL-2.0-or-later https://www.gnu.org/licenses/gpl-2.0.html
 * @copyright   Copyright (C) 2024 devangvachheta
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class CAPF_Integration_FluentForms
 */
class CAPF_Integration_FluentForms extends CAPF_Integration_Base {

	public function get_slug(): string     { return 'fluent_forms'; }
	public function get_label(): string    { return 'Fluent Forms'; }
	public function get_category(): string { return 'Form Submissions'; }
	public function get_plugin_file(): string { return 'fluentform/fluentform.php'; }

	public function get_triggers(): array {
		return array(
			'fluent_form_submitted' => array(
				'label'       => __( 'Form Submitted', 'captain-funnel' ),
				'description' => __( 'Fires after a Fluent Forms submission is inserted. In the form editor, set the phone field\'s "Name/Slug" to phone, phone_number, or mobile so it is detected; name field slug should be "name" (or a Name field with first_name).', 'captain-funnel' ),
				'variables'   => array(
					'{form_name}'    => __( 'Form title', 'captain-funnel' ),
					'{form_id}'      => __( 'Form ID', 'captain-funnel' ),
					'{entry_id}'     => __( 'Entry ID', 'captain-funnel' ),
					'{sender_name}'  => __( 'Submitter name. Field slug must be "name", or a Name-type field (uses its first_name).', 'captain-funnel' ),
					'{sender_email}' => __( 'Submitter email. Field slug must be "email".', 'captain-funnel' ),
					'{sender_phone}' => __( 'Submitter phone. Field slug must be one of: phone, phone_number, mobile.', 'captain-funnel' ),
					'{site_name}'    => __( 'Website name', 'captain-funnel' ),
				),
			),
		);
	}

	public function register_hooks(): void {
		add_action( 'fluentform_submission_inserted', array( $this, 'on_submit' ), 10, 3 );
	}

	public function on_submit( int $entry_id, array $form_data, object $form ): void {
		$phone = preg_replace( '/[^0-9]/', '', $form_data['phone'] ?? $form_data['phone_number'] ?? $form_data['mobile'] ?? '' );

		$vars = array(
			'{form_name}'    => sanitize_text_field( $form->title ?? '' ),
			'{form_id}'      => (string) $form->id,
			'{entry_id}'     => (string) $entry_id,
			'{sender_name}'  => sanitize_text_field( $form_data['names']['first_name'] ?? $form_data['name'] ?? '' ),
			'{sender_email}' => sanitize_email( $form_data['email'] ?? '' ),
			'{sender_phone}' => sanitize_text_field( $phone ),
		);

		if ( empty( $phone ) ) {
			$this->notify_admin( sprintf( /* translators: %s: form name */ __( 'New Fluent Forms submission on "%s".', 'captain-funnel' ), $vars['{form_name}'] ) );
			return;
		}

		$this->fire_trigger( 'fluent_form_submitted', $phone, $vars, $entry_id );
	}
}
