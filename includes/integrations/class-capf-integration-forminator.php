<?php
/**
 * Forminator integration.
 *
 * @package captain-funnel
 * @license     GPL-2.0-or-later https://www.gnu.org/licenses/gpl-2.0.html
 * @copyright   Copyright (C) 2024 devangvachheta
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class CAPF_Integration_Forminator
 *
 * Site-wide first cut, same reasoning as Ninja Forms/Formidable above.
 * Hook + args confirmed from Forminator's own documented source
 * (forminator_custom_form_submit_before_set_fields), but the exact keys
 * inside $field_data_array should be confirmed against a live install
 * since it wasn't available to test here.
 */
class CAPF_Integration_Forminator extends CAPF_Integration_Base {

	/**
	 * {@inheritDoc}
	 */
	public function get_slug(): string {
		return 'forminator';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_label(): string {
		return 'Forminator';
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
		return 'forminator/forminator.php';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_triggers(): array {
		return array(
			'forminator_form_submitted' => array(
				'label'       => __( 'Form Submitted', 'captain-funnel' ),
				'description' => __( 'Fires when any Forminator form is submitted. Add a Phone field so it is detected (matched by field ID prefix "phone"); name/email matched from field ID prefixes "name"/"email".', 'captain-funnel' ),
				'variables'   => array(
					'{form_name}'    => __( 'Form name', 'captain-funnel' ),
					'{form_id}'      => __( 'Form ID', 'captain-funnel' ),
					'{entry_id}'     => __( 'Entry ID', 'captain-funnel' ),
					'{sender_name}'  => __( 'Submitter name. Matched from a field ID starting with "name".', 'captain-funnel' ),
					'{sender_email}' => __( 'Submitter email. Matched from a field ID starting with "email".', 'captain-funnel' ),
					'{sender_phone}' => __( 'Submitter phone. Matched from a field ID starting with "phone".', 'captain-funnel' ),
					'{site_name}'    => __( 'Website name', 'captain-funnel' ),
				),
			),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function register_hooks(): void {
		// Fires just before Forminator writes the entry to the DB -
		// documented in Forminator's own source (front-action.php).
		add_action( 'forminator_custom_form_submit_before_set_fields', array( $this, 'on_submit' ), 20, 3 );
	}

	/**
	 * Handle a Forminator form submission.
	 *
	 * @param object $entry           Forminator_Form_Entry_Model (entry not yet saved).
	 * @param int    $form_id         Form ID.
	 * @param array  $field_data_array Submitted field data, each item shaped
	 *                                 like [ 'name' => 'phone-1', 'value' => '...' ].
	 */
	public function on_submit( $entry, $form_id, array $field_data_array ): void {
		$form_id = (int) $form_id;

		$phone = '';
		$name  = '';
		$email = '';

		foreach ( $field_data_array as $field ) {
			$field_name = strtolower( (string) ( $field['name'] ?? '' ) );
			$value      = $field['value'] ?? '';
			$value      = is_array( $value ) ? implode( ' ', $value ) : (string) $value;

			if ( 0 === strpos( $field_name, 'phone' ) && empty( $phone ) ) {
				$phone = preg_replace( '/[^0-9]/', '', $value );
			} elseif ( 0 === strpos( $field_name, 'email' ) && empty( $email ) ) {
				$email = $value;
			} elseif ( 0 === strpos( $field_name, 'name' ) && empty( $name ) ) {
				$name = $value;
			}
		}

		$form_title = '';
		if ( class_exists( 'Forminator_Custom_Form_Model' ) ) {
			$model      = Forminator_Custom_Form_Model::model()->load( $form_id );
			$form_title = $model ? sanitize_text_field( (string) $model->name ) : '';
		}

		$vars = array(
			'{form_name}'    => $form_title,
			'{form_id}'      => (string) $form_id,
			'{entry_id}'     => (string) ( $entry->entry_id ?? '' ),
			'{sender_name}'  => sanitize_text_field( $name ),
			'{sender_email}' => sanitize_email( $email ),
			'{sender_phone}' => sanitize_text_field( $phone ),
		);

		if ( empty( $phone ) ) {
			$this->notify_admin( sprintf( /* translators: %s: form name */ __( 'New Forminator submission on "%s".', 'captain-funnel' ), $form_title ) );
			return;
		}

		$this->fire_trigger( 'forminator_form_submitted', $phone, $vars, $form_id );
	}
}
