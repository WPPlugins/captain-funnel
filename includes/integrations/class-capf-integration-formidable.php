<?php
/**
 * Formidable Forms integration.
 *
 * @package captain-funnel
 * @license     GPL-2.0-or-later https://www.gnu.org/licenses/gpl-2.0.html
 * @copyright   Copyright (C) 2024 devangvachheta
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class CAPF_Integration_Formidable
 *
 * Site-wide first cut, same reasoning as Ninja Forms above. Flagged
 * higher-risk than Gravity Forms/WPForms/CF7 (same caveat already noted for
 * Fluent Forms in this codebase): FrmEntryMeta/FrmField's exact return shape
 * should be confirmed against a live Formidable install before relying on
 * it in production, since it wasn't available to test here.
 */
class CAPF_Integration_Formidable extends CAPF_Integration_Base {

	/**
	 * {@inheritDoc}
	 */
	public function get_slug(): string {
		return 'formidable';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_label(): string {
		return 'Formidable Forms';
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
		return 'formidable/formidable.php';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_triggers(): array {
		return array(
			'frm_form_submitted' => array(
				'label'       => __( 'Form Submitted', 'captain-funnel' ),
				'description' => __( 'Fires when any Formidable Forms entry is created. Add a Phone-type field so it is detected; name/email are matched from Name/Email-type fields.', 'captain-funnel' ),
				'variables'   => array(
					'{form_name}'    => __( 'Form name', 'captain-funnel' ),
					'{form_id}'      => __( 'Form ID', 'captain-funnel' ),
					'{entry_id}'     => __( 'Entry ID', 'captain-funnel' ),
					'{sender_name}'  => __( 'Submitter name. Requires a Name-type field.', 'captain-funnel' ),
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
		// Fires after Formidable finishes saving a new entry.
		add_action( 'frm_after_create_entry', array( $this, 'on_submit' ), 30, 2 );
	}

	/**
	 * Handle the submit event.
	 *
	 * @param mixed $entry_id Entry ID.
	 * @param mixed $form_id  Form ID.
	 */
	public function on_submit( $entry_id, $form_id ): void {
		$entry_id = (int) $entry_id;
		$form_id  = (int) $form_id;

		$guard_key = 'capf_frm_sent_' . $entry_id;
		if ( get_transient( $guard_key ) ) {
			return;
		}
		set_transient( $guard_key, 1, MINUTE_IN_SECONDS );

		if ( ! class_exists( 'FrmEntryMeta' ) || ! class_exists( 'FrmField' ) || ! class_exists( 'FrmForm' ) ) {
			return;
		}

		$phone = '';
		$name  = '';
		$email = '';

		// [ field_id => value ]. The helper is looked up first, with the entry
		// object as a fallback, because Formidable has changed this API before.
		$values = array();
		if ( method_exists( 'FrmEntryMeta', 'get_entry_meta' ) ) {
			$values = (array) FrmEntryMeta::get_entry_meta( $entry_id );
		} elseif ( class_exists( 'FrmEntry' ) && method_exists( 'FrmEntry', 'getOne' ) ) {
			$entry  = FrmEntry::getOne( $entry_id, true );
			$values = ( is_object( $entry ) && isset( $entry->metas ) ) ? (array) $entry->metas : array();
		}
		$fields = FrmField::get_all_types_for_form( $form_id );

		foreach ( $fields as $field ) {
			$field_id = is_object( $field ) ? $field->id : ( $field['id'] ?? 0 );
			$type     = strtolower( (string) ( is_object( $field ) ? $field->type : ( $field['type'] ?? '' ) ) );
			$value    = $values[ $field_id ] ?? '';

			if ( 'phone' === $type && empty( $phone ) ) {
				$phone = CAPF_WhatsApp_API::normalize_phone( is_array( $value ) ? implode( '', $value ) : (string) $value );
			} elseif ( 'email' === $type && empty( $email ) ) {
				$email = (string) $value;
			} elseif ( 'name' === $type && empty( $name ) ) {
				$name = is_array( $value ) ? implode( ' ', $value ) : (string) $value;
			}
		}

		$form       = FrmForm::getOne( $form_id );
		$form_title = sanitize_text_field( (string) ( $form->name ?? '' ) );

		$vars = array(
			'{form_name}'    => $form_title,
			'{form_id}'      => (string) $form_id,
			'{entry_id}'     => (string) $entry_id,
			'{sender_name}'  => sanitize_text_field( $name ),
			'{sender_email}' => sanitize_email( $email ),
			'{sender_phone}' => sanitize_text_field( $phone ),
		);

		if ( empty( $phone ) ) {
			$this->notify_admin( sprintf( /* translators: %s: form name */ __( 'New Formidable Forms submission on "%s".', 'captain-funnel' ), $form_title ) );
			return;
		}

		$this->fire_trigger( 'frm_form_submitted', $phone, $vars, $entry_id );
	}
}
