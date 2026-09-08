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
				'description' => __( 'Fires when a form with a "WhatsApp (Captain Funnel)" feed added is submitted. Add the feed from that form\'s Settings → Integrations → Add New Integration. Set the phone field\'s Name/Slug to phone, phone_number, or mobile so it is detected; name field slug should be "name" (or a Name field with first_name).', 'captain-funnel' ),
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
		// Fluent Forms' native per-form extension point is its "Integration
		// Feed" system (the same mechanism its Mailchimp/CRM/Slack add-ons
		// use) — a form can add a "WhatsApp (Captain Funnel)" feed under its
		// own Settings → Integrations tab and pick a template there, instead
		// of a single site-wide hook firing for every form.
		//
		// Bootstrapped on fluentform_loaded (Fluent Forms' own "I'm fully
		// initialized" hook) rather than here directly, so this never runs
		// before Fluent Forms' own classes exist regardless of plugin load
		// order.
		add_action( 'fluentform_loaded', array( $this, 'bootstrap_provider' ) );
	}

	/**
	 * Register our Fluent Forms Integration Feed provider. Runs on
	 * fluentform_loaded, so Fluent Forms' own classes are guaranteed to
	 * already exist.
	 *
	 * @param mixed $app Fluent Forms' Application container, if passed by the hook.
	 */
	public function bootstrap_provider( $app = null ): void {
		if ( ! class_exists( '\FluentForm\App\Services\Integrations\IntegrationManager' ) ) {
			return;
		}

		if ( ! $app && function_exists( 'wpFluentForm' ) ) {
			$app = wpFluentForm();
		}

		if ( ! $app ) {
			return;
		}

		require_once CAPF_PLUGIN_DIR . 'includes/integrations/class-capf-fluentforms-provider.php';

		if ( class_exists( 'CAPF_FluentForms_Provider' ) ) {
			new CAPF_FluentForms_Provider( $app );
		}
	}

	/**
	 * Called by CAPF_FluentForms_Provider::notify() for each enabled
	 * "WhatsApp (Captain Funnel)" feed configured on a form. Public because
	 * the provider is a separate class (extending Fluent Forms' own
	 * IntegrationManager, not CAPF_Integration_Base) and so cannot call the
	 * protected fire_trigger() directly.
	 *
	 * @param array  $feed_settings This feed's own settings (name, template_label, enabled).
	 * @param array  $form_data     Submitted field values, keyed by field name/slug.
	 * @param mixed  $entry         Fluent Forms entry object/array.
	 * @param object $form          Fluent Forms form object.
	 */
	public function handle_feed_submission( array $feed_settings, array $form_data, $entry, $form ): void {
		if ( isset( $feed_settings['enabled'] ) && ! $feed_settings['enabled'] ) {
			return;
		}

		$entry_id = is_object( $entry ) ? (int) ( $entry->id ?? 0 ) : (int) ( $entry['id'] ?? 0 );
		$phone    = preg_replace( '/[^0-9]/', '', $form_data['phone'] ?? $form_data['phone_number'] ?? $form_data['mobile'] ?? '' );

		$vars = array(
			'{form_name}'    => sanitize_text_field( $form->title ?? '' ),
			'{form_id}'      => (string) ( $form->id ?? '' ),
			'{entry_id}'     => (string) $entry_id,
			'{sender_name}'  => sanitize_text_field( $form_data['names']['first_name'] ?? $form_data['name'] ?? '' ),
			'{sender_email}' => sanitize_email( $form_data['email'] ?? '' ),
			'{sender_phone}' => sanitize_text_field( $phone ),
		);

		if ( empty( $phone ) ) {
			$this->notify_admin( sprintf( /* translators: %s: form name */ __( 'New Fluent Forms submission on "%s".', 'captain-funnel' ), $vars['{form_name}'] ) );
			return;
		}

		// Guard against notify() firing more than once for the same entry —
		// same defensive guard used for Gravity Forms and WPForms.
		if ( $entry_id ) {
			$guard_key = 'capf_ff_sent_' . $entry_id;
			if ( get_transient( $guard_key ) ) {
				return;
			}
			set_transient( $guard_key, 1, MINUTE_IN_SECONDS );
		}

		$template_label = sanitize_key( $feed_settings['template_label'] ?? 'default' ) ?: 'default';

		$this->fire_trigger( 'fluent_form_submitted', $phone, $vars, $entry_id, $template_label );
	}
}
