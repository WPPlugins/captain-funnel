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

	/**
	 * {@inheritDoc}
	 */
	public function get_slug(): string {
		return 'gravity_forms';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_label(): string {
		return 'Gravity Forms';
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
		return 'gravityforms/gravityforms.php';
	}

	/**
	 * {@inheritDoc}
	 */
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

	/**
	 * {@inheritDoc}
	 */
	public function register_hooks(): void {
		add_action( 'gform_after_submission', array( $this, 'on_submit' ), 10, 2 );

		// Per-form "WhatsApp" settings tab - Gravity Forms has no per-field
		// "Add Action" step like Elementor Pro, so the equivalent place for a
		// "which named template should this form use" picker is the form's
		// own Settings page. Selection is stored on the form object itself
		// (capf_whatsapp_enabled / capf_whatsapp_template), same idea as
		// Elementor storing it in the widget's own settings.
		add_filter( 'gform_form_settings_menu', array( $this, 'add_settings_menu_item' ), 10, 2 );
		add_action( 'gform_form_settings_page_capf_whatsapp', array( $this, 'render_settings_page' ) );
	}

	/**
	 * Add a "WhatsApp" tab to Form Settings → (form).
	 *
	 * @param array $menu_items Existing tabs.
	 * @param int   $form_id    Current form ID.
	 * @return array
	 */
	public function add_settings_menu_item( array $menu_items, int $form_id ): array {
		$menu_items[] = array(
			'name'  => 'capf_whatsapp',
			'label' => __( 'WhatsApp', 'captain-funnel' ),
			'icon'  => 'dashicons-format-chat',
		);
		return $menu_items;
	}

	/**
	 * Render the "WhatsApp" form-settings tab: enable/disable this form, and
	 * pick which named template (from Captain Funnel → Integrations → Gravity
	 * Forms) it sends.
	 */
	public function render_settings_page(): void {
		$form_id = absint( rgget( 'id' ) );
		$form    = GFAPI::get_form( $form_id );

		if ( ! $form ) {
			return;
		}

		if ( rgpost( 'capf_whatsapp_save' ) && check_admin_referer( 'capf_whatsapp_settings_' . $form_id ) && GFCommon::current_user_can_any( 'gravityforms_edit_forms' ) ) {
			$template                       = sanitize_key( wp_unslash( $_POST['capf_whatsapp_template'] ?? 'default' ) );
			$form['capf_whatsapp_enabled']  = isset( $_POST['capf_whatsapp_enabled'] ) ? 1 : 0;
			$form['capf_whatsapp_template'] = '' !== $template ? $template : 'default';
			GFAPI::update_form( $form );
			GFCommon::add_message( __( 'WhatsApp settings saved.', 'captain-funnel' ) );
		}

		// Default to enabled+"default" for forms that have never touched this
		// tab, so existing sites keep working exactly as before this update.
		$enabled  = ! isset( $form['capf_whatsapp_enabled'] ) || (bool) $form['capf_whatsapp_enabled'];
		$selected = $form['capf_whatsapp_template'] ?? 'default';
		$labels   = CAPF_Integration_Registry::instance()->get_active_template_labels( 'gravity_forms', 'gf_form_submitted' );

		GFFormSettings::page_header();
		?>
		<h3><span><?php esc_html_e( 'WhatsApp (Captain Funnel)', 'captain-funnel' ); ?></span></h3>
		<form method="post">
			<?php wp_nonce_field( 'capf_whatsapp_settings_' . $form_id ); ?>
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
								<a href="<?php echo esc_url( admin_url( 'admin.php?page=capf-dashboard#/integrations/gravity_forms' ) ); ?>"><?php esc_html_e( 'Create one in Captain Funnel → Integrations.', 'captain-funnel' ); ?></a>
							</p>
						<?php else : ?>
							<select name="capf_whatsapp_template">
								<?php foreach ( $labels as $label ) : ?>
									<option value="<?php echo esc_attr( $label ); ?>" <?php selected( $selected, $label ); ?>><?php echo esc_html( ucwords( str_replace( array( '-', '_' ), ' ', $label ) ) ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="description"><?php esc_html_e( 'Manage templates in Captain Funnel → Integrations → Gravity Forms.', 'captain-funnel' ); ?></p>
						<?php endif; ?>
					</td>
				</tr>
			</table>
			<?php submit_button( __( 'Save Settings', 'captain-funnel' ), 'primary', 'capf_whatsapp_save' ); ?>
		</form>
		<?php
		GFFormSettings::page_footer();
	}

	/**
	 * Handle the submit event.
	 *
	 * @param array $entry Entry.
	 * @param array $form  Form.
	 */
	public function on_submit( array $entry, array $form ): void {
		// A form owner can turn this off per-form from Form Settings → WhatsApp.
		if ( isset( $form['capf_whatsapp_enabled'] ) && ! $form['capf_whatsapp_enabled'] ) {
			return;
		}

		// Guard against gform_after_submission firing more than once for the
		// same entry - a known Gravity Forms/browser quirk (double-click
		// submit, some Ajax + confirmation-redirect combinations) that would
		// otherwise send the same WhatsApp message twice for one real
		// submission. Uses a transient (not a static in-memory flag) so the
		// guard also holds across genuinely separate HTTP requests, not just
		// duplicate hook calls within the same request.
		$entry_id = (int) ( $entry['id'] ?? 0 );
		if ( $entry_id ) {
			$guard_key = 'capf_gf_sent_' . $entry_id;
			if ( get_transient( $guard_key ) ) {
				return;
			}
			set_transient( $guard_key, 1, MINUTE_IN_SECONDS );
		}

		$phone = '';
		$name  = '';
		$email = '';

		// Walk form fields to find phone, name, email by type.
		foreach ( $form['fields'] ?? array() as $field ) {
			$field_id    = $field->id;
			$field_type  = $field->type;
			$field_value = $entry[ $field_id ] ?? '';

			if ( 'phone' === $field_type && empty( $phone ) ) {
				$raw = $field_value;

				// GF's "International (formatted)" Phone field (GF 2.9+/3.0)
				// stores its value as JSON: {"country":"IN","national":"...",
				// "formatted":"...","e164":"+91..."}. The "e164" key is
				// already the fully combined, dial-code-included number -
				// use it directly instead of the plain national-only digits,
				// which is what a blind strip-non-digits on the raw JSON
				// (or on the "national"/"formatted" values) would give us.
				if ( is_string( $raw ) && isset( $raw[0] ) && '{' === $raw[0] ) {
					$decoded = json_decode( $raw, true );
					if ( is_array( $decoded ) && ! empty( $decoded['e164'] ) ) {
						$raw = $decoded['e164'];
					}
				}

				$phone = preg_replace( '/[^0-9]/', '', $raw );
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

		$template_label = sanitize_key( $form['capf_whatsapp_template'] ?? 'default' );
		$template_label = '' !== $template_label ? $template_label : 'default';

		$this->fire_trigger( 'gf_form_submitted', $phone, $vars, (int) ( $entry['id'] ?? 0 ), $template_label );
	}
}
