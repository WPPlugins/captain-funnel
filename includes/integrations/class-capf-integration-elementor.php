<?php
/**
 * Elementor (Pro) Forms integration.
 *
 * @package captain-funnel
 * @license     GPL-2.0-or-later https://www.gnu.org/licenses/gpl-2.0.html
 * @copyright   Copyright (C) 2024 devangvachheta
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class CAPF_Integration_Elementor
 */
class CAPF_Integration_Elementor extends CAPF_Integration_Base {

	/**
	 * {@inheritDoc}
	 */
	public function get_slug(): string {
		return 'elementor_forms';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_label(): string {
		return 'Elementor Forms';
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
		return 'elementor-pro/elementor-pro.php';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_triggers(): array {
		return array(
			'elementor_form_submitted' => array(
				'label'       => __( 'Form Submitted', 'captain-funnel' ),
				'description' => __( 'Fires when a form that has the "WhatsApp (Captain Funnel)" action added is submitted. Add this action from that form\'s "Actions After Submit" panel in the Elementor editor - only forms with the action added will trigger this. To be picked up correctly: set your Phone field\'s Elementor field type to "Tel" (preferred), or name its Field ID / Label one of: phone, whatsapp, mobile, tel, phone_number. Name field ID/Label should be one of: name, full_name, your_name, fname. Forms with no detected phone number will only notify the admin, not the visitor.', 'captain-funnel' ),
				'variables'   => array(
					'{form_name}'    => __( 'Form name (set in Elementor form widget)', 'captain-funnel' ),
					'{form_id}'      => __( 'Elementor form widget ID', 'captain-funnel' ),
					'{page_title}'   => __( 'Title of the page containing the form', 'captain-funnel' ),
					'{sender_name}'  => __( 'Name field value. Detected from a field with ID/Label: name, full_name, your_name, or fname.', 'captain-funnel' ),
					'{sender_email}' => __( 'Email field value. Detected from an Email-type field, or a field with ID/Label "email".', 'captain-funnel' ),
					'{sender_phone}' => __( 'Phone / tel field value. Detected from a Tel-type field first; otherwise a field with ID/Label: phone, whatsapp, mobile, tel, or phone_number.', 'captain-funnel' ),
					'{message}'      => __( 'Message / textarea field value. Detected from a Textarea-type field, or a field with ID/Label: message or comments.', 'captain-funnel' ),
					'{site_name}'    => __( 'Website name', 'captain-funnel' ),
				),
			),
		);
	}

	/**
	 * Register hooks. Unlike other integrations, Elementor does NOT hook a
	 * site-wide "any form submitted" event - it registers a native Elementor
	 * Pro form action ("WhatsApp (Captain Funnel)") that the site owner adds
	 * per-form, from that form's own "Actions After Submit" panel in the
	 * Elementor editor. Only forms with the action attached will fire.
	 */
	public function register_hooks(): void {
		add_action( 'elementor_pro/forms/actions/register', array( $this, 'register_elementor_action' ) );
	}

	/**
	 * Register our custom "WhatsApp (Captain Funnel)" action with Elementor
	 * Pro's per-form "Actions After Submit" system.
	 *
	 * @param mixed $action_registrar Elementor's \ElementorPro\Modules\Forms\Registrars\Form_Actions_Registrar.
	 */
	public function register_elementor_action( $action_registrar ): void {
		if ( ! class_exists( '\ElementorPro\Modules\Forms\Classes\Action_Base' ) ) {
			return;
		}

		require_once __DIR__ . '/class-capf-elementor-whatsapp-action.php';
		$action_registrar->register( new CAPF_Elementor_WhatsApp_Action( $this ) );
	}

	/**
	 * Handle a form submission coming from our "WhatsApp (Captain Funnel)"
	 * per-form action. Public (rather than the old private on_submit) so
	 * CAPF_Elementor_WhatsApp_Action::run() can call it - only for forms
	 * that actually have this action attached.
	 *
	 * @param \ElementorPro\Modules\Forms\Classes\Form_Record $record Submission record.
	 */
	public function handle_submission( $record ): void {
		if ( ! is_object( $record ) || ! method_exists( $record, 'get' ) ) {
			return;
		}

		$raw_fields = (array) $record->get( 'fields' );
		$settings   = (array) $record->get( 'form_settings' );

		$fields = array();
		foreach ( $raw_fields as $id => $field ) {
			$fields[ $id ] = array(
				'type'  => $field['type'] ?? '',
				'title' => $field['title'] ?? $id,
				'value' => is_array( $field['value'] ?? null ) ? implode( ', ', $field['value'] ) : ( $field['value'] ?? '' ),
			);
		}

		$phone = $this->extract_phone( $fields );

		$post_id        = $record->get( 'post_id' );
		$form_name      = sanitize_text_field( $settings['form_name'] ?? '' );
		$page_title     = $post_id ? get_the_title( $post_id ) : '';
		$template_label = sanitize_key( $settings['capf_whatsapp_template'] ?? 'default' );

		$vars = array(
			'{form_name}'    => $form_name,
			'{form_id}'      => sanitize_text_field( $settings['id'] ?? '' ),
			'{page_title}'   => sanitize_text_field( $page_title ),
			'{sender_name}'  => sanitize_text_field( $this->find_field( $fields, array( 'name', 'full_name', 'your_name', 'fname' ) ) ),
			'{sender_email}' => sanitize_email( $this->find_field( $fields, array( 'email' ), array( 'email' ) ) ),
			'{sender_phone}' => sanitize_text_field( $phone ),
			'{message}'      => sanitize_textarea_field( $this->find_field( $fields, array( 'message', 'comments' ), array( 'textarea' ) ) ),
		);

		if ( empty( $phone ) ) {
			$this->notify_admin(
				sprintf(
					/* translators: %s: form name */
					__( 'New Elementor form submission on "%s".', 'captain-funnel' ),
					$form_name
				)
			);
			return;
		}

		$this->fire_trigger( 'elementor_form_submitted', $phone, $vars, (int) $post_id, '' !== (string) $template_label ? (string) $template_label : 'default' );
	}

	/**
	 * Look for a phone-type field first, then fall back to common field name/id matches.
	 *
	 * @param array $fields Normalized fields keyed by field id.
	 * @return string
	 */
	private function extract_phone( array $fields ): string {
		foreach ( $fields as $field ) {
			if ( 'tel' === $field['type'] && ! empty( $field['value'] ) ) {
				return preg_replace( '/[^0-9]/', '', $field['value'] );
			}
		}

		$value = $this->find_field( $fields, array( 'phone', 'whatsapp', 'mobile', 'tel', 'phone_number' ) );
		return $value ? preg_replace( '/[^0-9]/', '', $value ) : '';
	}

	/**
	 * Find a field's value by matching its id/title (case-insensitive) or its type.
	 *
	 * @param array $fields     Normalized fields keyed by field id.
	 * @param array $name_slugs Candidate ids/titles to match (lowercased, underscores for spaces).
	 * @param array $types      Optional candidate field types to match.
	 * @return string
	 */
	private function find_field( array $fields, array $name_slugs, array $types = array() ): string {
		foreach ( $fields as $id => $field ) {
			$id_slug    = strtolower( str_replace( ' ', '_', $id ) );
			$title_slug = strtolower( str_replace( ' ', '_', $field['title'] ?? '' ) );

			if ( in_array( $id_slug, $name_slugs, true ) || in_array( $title_slug, $name_slugs, true ) ) {
				return $field['value'] ?? '';
			}
		}

		if ( ! empty( $types ) ) {
			foreach ( $fields as $field ) {
				if ( in_array( $field['type'] ?? '', $types, true ) && ! empty( $field['value'] ) ) {
					return $field['value'];
				}
			}
		}

		return '';
	}
}
