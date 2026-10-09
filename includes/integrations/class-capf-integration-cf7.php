<?php
/**
 * Contact Form 7 integration.
 *
 * @package captain-funnel
 * @license     GPL-2.0-or-later https://www.gnu.org/licenses/gpl-2.0.html
 * @copyright   Copyright (C) 2024 devangvachheta
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class CAPF_Integration_CF7
 */
class CAPF_Integration_CF7 extends CAPF_Integration_Base {

	/**
	 * Form field names that are read as the phone number, in order.
	 */
	const PHONE_KEYS = array( 'your-phone', 'phone', 'tel', 'mobile', 'whatsapp', 'phone-number' );

	/**
	 * {@inheritDoc}
	 */
	public function get_slug(): string {
		return 'cf7';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_label(): string {
		return 'Contact Form 7';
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
		return 'contact-form-7/wp-contact-form-7.php';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_triggers(): array {
		$vars = array(
			'{form_name}'    => __( 'Form title', 'captain-funnel' ),
			'{form_id}'      => __( 'CF7 form ID', 'captain-funnel' ),
			'{sender_name}'  => __( 'your-name field value', 'captain-funnel' ),
			'{sender_email}' => __( 'your-email field value', 'captain-funnel' ),
			'{sender_phone}' => __( 'Phone field value. Name the field one of: your-phone, phone, tel, mobile, whatsapp, phone-number (field name in CF7, e.g. [tel* your-phone]).', 'captain-funnel' ),
			'{message}'      => __( 'your-message field value', 'captain-funnel' ),
			'{site_name}'    => __( 'Website name', 'captain-funnel' ),
		);

		return array(
			'cf7_mail_sent'   => array(
				'label'       => __( 'Form Submitted (Mail Sent)', 'captain-funnel' ),
				'description' => __( 'Fires after CF7 successfully sends its mail. Name your phone field your-phone, phone, tel, mobile, whatsapp, or phone-number so it is detected. Enable/disable this form and pick its named template from the form\'s own "WhatsApp" tab.', 'captain-funnel' ),
				'variables'   => $vars,
			),
			'cf7_mail_failed' => array(
				'label'       => __( 'Form Submitted (Mail Failed)', 'captain-funnel' ),
				'description' => __( 'Fires when CF7 form is submitted but mail fails. Name your phone field your-phone, phone, tel, mobile, whatsapp, or phone-number so it is detected. Uses the same form-level "WhatsApp" tab settings as Mail Sent.', 'captain-funnel' ),
				'variables'   => $vars,
			),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function register_hooks(): void {
		add_action( 'wpcf7_mail_sent', array( $this, 'on_mail_sent' ) );
		add_action( 'wpcf7_mail_failed', array( $this, 'on_mail_failed' ) );

		// Per-form "WhatsApp" tab in the CF7 form editor. CF7 does have a
		// documented extension point for this (unlike the plain text
		// directive originally considered) - wpcf7_editor_panels lets an
		// add-on register a full tab next to Form/Mail/Messages/Additional
		// Settings, so the toggle + named-template dropdown can live there
		// instead of being typed into the Additional Settings box.
		add_filter( 'wpcf7_editor_panels', array( $this, 'add_editor_panel' ) );
		add_action( 'wpcf7_after_save', array( $this, 'save_panel_settings' ) );
	}

	/**
	 * Register the "WhatsApp" tab in the CF7 form editor.
	 *
	 * @param array $panels Existing editor panels, keyed by panel id.
	 * @return array
	 */
	public function add_editor_panel( array $panels ): array {
		$panels['capf-whatsapp'] = array(
			'title'    => __( 'WhatsApp', 'captain-funnel' ),
			'callback' => array( $this, 'render_editor_panel' ),
		);
		return $panels;
	}

	/**
	 * Render the "WhatsApp" tab: enable/disable this form, and pick which
	 * named template (from Captain Funnel → Integrations → Contact Form 7) it
	 * sends. Applies to both the Mail Sent and Mail Failed triggers.
	 *
	 * @param WPCF7_ContactForm $cf7 The form being edited.
	 */
	public function render_editor_panel( WPCF7_ContactForm $cf7 ): void {
		$form_id = $cf7->id();

		$enabled  = metadata_exists( 'post', $form_id, '_capf_whatsapp_enabled' )
			? (bool) get_post_meta( $form_id, '_capf_whatsapp_enabled', true )
			: true; // Default to enabled for forms that have never touched this tab.
		$selected = (string) get_post_meta( $form_id, '_capf_whatsapp_template', true );
		$selected = '' !== $selected ? $selected : 'default';

		$labels = CAPF_Integration_Registry::instance()->get_active_template_labels( 'cf7', 'cf7_mail_sent' );
		?>
		<h2><?php esc_html_e( 'WhatsApp (Captain Funnel)', 'captain-funnel' ); ?></h2>
		<input type="hidden" name="capf_whatsapp_panel" value="1" />
		<table class="form-table">
			<tr>
				<th scope="row"><?php esc_html_e( 'Send WhatsApp notification', 'captain-funnel' ); ?></th>
				<td><label><input type="checkbox" name="capf_whatsapp_enabled" value="1" <?php checked( $enabled ); ?> /> <?php esc_html_e( 'Enabled for this form', 'captain-funnel' ); ?></label></td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Template', 'captain-funnel' ); ?></th>
				<td>
					<?php if ( empty( $labels ) ) : ?>
						<p>
							<?php esc_html_e( 'No active templates yet.', 'captain-funnel' ); ?>
							<a href="<?php echo esc_url( admin_url( 'admin.php?page=capf-dashboard#/integrations/cf7' ) ); ?>"><?php esc_html_e( 'Create one in Captain Funnel → Integrations.', 'captain-funnel' ); ?></a>
						</p>
					<?php else : ?>
						<select name="capf_whatsapp_template">
							<?php foreach ( $labels as $label ) : ?>
								<option value="<?php echo esc_attr( $label ); ?>" <?php selected( $selected, $label ); ?>><?php echo esc_html( ucwords( str_replace( array( '-', '_' ), ' ', $label ) ) ); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="description"><?php esc_html_e( 'Manage templates in Captain Funnel → Integrations → Contact Form 7. Applies to both Mail Sent and Mail Failed.', 'captain-funnel' ); ?></p>
					<?php endif; ?>
				</td>
			</tr>
		</table>
		<?php
	}

	/**
	 * Persist the "WhatsApp" tab's fields. Runs on every CF7 form save; the
	 * capf_whatsapp_panel marker confirms our panel was actually present in
	 * the submitted form (it always is on a normal edit-screen save, since
	 * all panels share one outer <form>) before writing meta, so a save
	 * triggered some other way can't silently wipe existing settings.
	 *
	 * @param WPCF7_ContactForm $cf7 The form that was just saved.
	 */
	public function save_panel_settings( WPCF7_ContactForm $cf7 ): void {
		// CF7 verifies its own edit-screen nonce before this action fires, so
		// only the marker and the user's right to edit this form are checked.
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		if ( ! isset( $_POST['capf_whatsapp_panel'] ) ) {
			return;
		}

		$form_id = $cf7->id();
		if ( ! current_user_can( 'wpcf7_edit_contact_form', $form_id ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Contact Form 7 meta capability.
			return;
		}

		$template = sanitize_key( wp_unslash( $_POST['capf_whatsapp_template'] ?? 'default' ) );

		update_post_meta( $form_id, '_capf_whatsapp_enabled', isset( $_POST['capf_whatsapp_enabled'] ) ? 1 : 0 );
		update_post_meta( $form_id, '_capf_whatsapp_template', '' !== $template ? $template : 'default' );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}

	/**
	 * Handle the mail sent event.
	 *
	 * @param WPCF7_ContactForm $cf7 Contact Form 7.
	 */
	public function on_mail_sent( WPCF7_ContactForm $cf7 ): void {
		$this->handle( $cf7, 'cf7_mail_sent' );
	}

	/**
	 * Handle the mail failed event.
	 *
	 * @param WPCF7_ContactForm $cf7 Contact Form 7.
	 */
	public function on_mail_failed( WPCF7_ContactForm $cf7 ): void {
		$this->handle( $cf7, 'cf7_mail_failed' );
	}

	/**
	 * Handle the trigger and send the matching message.
	 *
	 * @param WPCF7_ContactForm $cf7         Contact Form 7.
	 * @param string            $trigger_key Trigger key.
	 */
	private function handle( WPCF7_ContactForm $cf7, string $trigger_key ): void {
		// A form owner can turn this off per-form from the form's own
		// "WhatsApp" tab. Unset (never touched) still behaves as enabled.
		$form_id = $cf7->id();
		if ( metadata_exists( 'post', $form_id, '_capf_whatsapp_enabled' ) && ! get_post_meta( $form_id, '_capf_whatsapp_enabled', true ) ) {
			return;
		}

		$submission = WPCF7_Submission::get_instance();
		if ( ! $submission ) {
			return;
		}

		$posted = $submission->get_posted_data();

		// Guard against wpcf7_mail_sent/wpcf7_mail_failed firing more than
		// once for the same submission (same rationale as the Gravity
		// Forms/WPForms transient guards). The guard is keyed on the form, the
		// trigger and the submitted values. CF7's unit_tag cannot be used for
		// this: it is the same for every submission of a form on a page, so it
		// would drop the messages of every other visitor for a minute.
		$guard_key = 'capf_cf7_sent_' . md5( $form_id . '|' . $trigger_key . '|' . wp_json_encode( $posted ) );
		if ( get_transient( $guard_key ) ) {
			return;
		}
		set_transient( $guard_key, 1, MINUTE_IN_SECONDS );

		$vars = $this->build_variables( $cf7, $posted );

		// Get phone from submitted data - check common field names.
		$phone = $this->extract_phone( $posted );
		if ( empty( $phone ) ) {
			// No phone in form - notify admin instead.
			$admin_msg = sprintf(
				/* translators: %1$s: sender name, %2$s: form name */
				__( 'New form submission from %1$s on form "%2$s".', 'captain-funnel' ),
				$vars['{sender_name}'],
				$vars['{form_name}']
			);
			$this->notify_admin( $admin_msg );
			return;
		}

		$template_label = sanitize_key( get_post_meta( $form_id, '_capf_whatsapp_template', true ) );
		$template_label = '' !== $template_label ? $template_label : 'default';

		$this->fire_trigger( $trigger_key, $phone, $vars, $form_id, $template_label );
	}

	/**
	 * First non-empty value among the given field names, as plain text.
	 *
	 * @param array    $posted Posted form data.
	 * @param string[] $keys   Field names to try, in order.
	 * @return string
	 */
	private function first_value( array $posted, array $keys ): string {
		foreach ( $keys as $key ) {
			if ( isset( $posted[ $key ] ) && is_scalar( $posted[ $key ] ) && '' !== trim( (string) $posted[ $key ] ) ) {
				return (string) $posted[ $key ];
			}
		}

		return '';
	}

	/**
	 * Build variables.
	 *
	 * @param WPCF7_ContactForm $cf7    Contact Form 7.
	 * @param array             $posted Posted.
	 * @return array
	 */
	private function build_variables( WPCF7_ContactForm $cf7, array $posted ): array {
		return array(
			'{form_name}'    => $cf7->title(),
			'{form_id}'      => (string) $cf7->id(),
			'{sender_name}'  => sanitize_text_field( $this->first_value( $posted, array( 'your-name', 'name' ) ) ),
			'{sender_email}' => sanitize_email( $this->first_value( $posted, array( 'your-email', 'email' ) ) ),
			'{sender_phone}' => sanitize_text_field( $this->first_value( $posted, self::PHONE_KEYS ) ),
			'{message}'      => sanitize_textarea_field( $this->first_value( $posted, array( 'your-message', 'message' ) ) ),
		);
	}

	/**
	 * Extract phone.
	 *
	 * @param array $posted Posted.
	 * @return string
	 */
	private function extract_phone( array $posted ): string {
		return CAPF_WhatsApp_API::normalize_phone( $this->first_value( $posted, self::PHONE_KEYS ) );
	}
}
