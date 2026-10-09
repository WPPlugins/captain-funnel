<?php
/**
 * Ninja Forms integration.
 *
 * @package captain-funnel
 * @license     GPL-2.0-or-later https://www.gnu.org/licenses/gpl-2.0.html
 * @copyright   Copyright (C) 2024 devangvachheta
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class CAPF_Integration_NinjaForms
 *
 * First cut, site-wide (not per-form) - same starting point Gravity Forms,
 * WPForms, and CF7 had before their per-form "WhatsApp" tab was added.
 * Ninja Forms' per-form equivalent is its native Actions system (a custom
 * NF_Abstracts_Action registered per form, next to Email/Webhook/Slack
 * actions) - not built here yet since it needs a live Ninja Forms site to
 * verify the field-data shape and Actions registration against.
 */
class CAPF_Integration_NinjaForms extends CAPF_Integration_Base {

	/**
	 * {@inheritDoc}
	 */
	public function get_slug(): string {
		return 'ninja_forms';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_label(): string {
		return 'Ninja Forms';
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
		return 'ninja-forms/ninja-forms.php';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_triggers(): array {
		return array(
			'nf_form_submitted' => array(
				'label'       => __( 'Form Submitted', 'captain-funnel' ),
				'description' => __( 'Fires when any Ninja Forms form is submitted. Add a Phone field (field type "phone") so it is detected; name is matched from a "name"/"firstname" field, email from an "email" field.', 'captain-funnel' ),
				'variables'   => array(
					'{form_name}'    => __( 'Form title', 'captain-funnel' ),
					'{form_id}'      => __( 'Form ID', 'captain-funnel' ),
					'{sub_id}'       => __( 'Submission ID', 'captain-funnel' ),
					'{sender_name}'  => __( 'Submitter name. Requires a Name/First Name-type field.', 'captain-funnel' ),
					'{sender_email}' => __( 'Submitter email. Requires an Email-type field.', 'captain-funnel' ),
					'{sender_phone}' => __( 'Submitter phone. Requires a Phone-type field.', 'captain-funnel' ),
					'{site_name}'    => __( 'Website name', 'captain-funnel' ),
				),
			),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function register_hooks(): void {
		add_action( 'ninja_forms_after_submission', array( $this, 'on_submit' ) );
	}

	/**
	 * Handle a Ninja Forms submission.
	 *
	 * @param array $form_data Ninja Forms' full submission payload:
	 *                         'form_id', 'fields' (list of submitted fields),
	 *                         'actions', 'settings', 'errors'.
	 */
	public function on_submit( array $form_data ): void {
		$form_id = (int) ( $form_data['form_id'] ?? 0 );

		// Guard against the hook firing twice for one real submission.
		$sub_id    = (string) ( $form_data['actions']['save_sub']['sub_id'] ?? $form_data['sub_id'] ?? '' );
		$guard_key = 'capf_nf_sent_' . ( '' !== $sub_id ? $sub_id : ( $form_id . '_' . time() ) );
		if ( $sub_id ) {
			if ( get_transient( $guard_key ) ) {
				return;
			}
			set_transient( $guard_key, 1, MINUTE_IN_SECONDS );
		}

		$phone = '';
		$name  = '';
		$email = '';

		foreach ( $form_data['fields'] ?? array() as $field ) {
			$type  = strtolower( (string) ( $field['type'] ?? '' ) );
			$key   = strtolower( (string) ( $field['key'] ?? '' ) );
			$value = $field['value'] ?? '';

			if ( 'phone' === $type && empty( $phone ) ) {
				$phone = preg_replace( '/[^0-9]/', '', (string) $value );
			} elseif ( in_array( $type, array( 'email' ), true ) && empty( $email ) ) {
				$email = (string) $value;
			} elseif ( empty( $name ) && ( in_array( $type, array( 'name', 'firstname', 'textbox' ), true ) && in_array( $key, array( 'name', 'firstname', 'first_name', 'fullname' ), true ) ) ) {
				$name = (string) $value;
			}
		}

		$form_title = sanitize_text_field( (string) ( $form_data['settings']['title'] ?? '' ) );

		$vars = array(
			'{form_name}'    => $form_title,
			'{form_id}'      => (string) $form_id,
			'{sub_id}'       => $sub_id,
			'{sender_name}'  => sanitize_text_field( $name ),
			'{sender_email}' => sanitize_email( $email ),
			'{sender_phone}' => sanitize_text_field( $phone ),
		);

		if ( empty( $phone ) ) {
			$this->notify_admin( sprintf( /* translators: %s: form name */ __( 'New Ninja Forms submission on "%s".', 'captain-funnel' ), $form_title ) );
			return;
		}

		$this->fire_trigger( 'nf_form_submitted', $phone, $vars, $form_id );
	}
}
