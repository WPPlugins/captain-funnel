<?php
/**
 * Fluent Forms native "Integration Feed" provider for Captain Funnel.
 *
 * This is what makes a "WhatsApp (Captain Funnel)" option appear under a
 * Fluent Forms form's own Settings → Integrations → Add New Integration -
 * the same mechanism Fluent Forms' own Mailchimp/CRM/Slack add-ons use.
 * Only loaded when Fluent Forms itself is active (guarded by the caller).
 *
 * @package captain-funnel
 * @license     GPL-2.0-or-later https://www.gnu.org/licenses/gpl-2.0.html
 * @copyright   Copyright (C) 2024 devangvachheta
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( '\FluentForm\App\Services\Integrations\IntegrationManager' ) ) {
	return;
}

// Method, parameter and property names below are defined by the Fluent Forms
// IntegrationManager parent class, so they keep its camelCase spelling.
// phpcs:disable WordPress.NamingConventions.ValidVariableName, WordPress.NamingConventions.ValidFunctionName, Universal.NamingConventions.NoReservedKeywordParameterNames

/**
 * Class CAPF_FluentForms_Provider
 */
class CAPF_FluentForms_Provider extends \FluentForm\App\Services\Integrations\IntegrationManager {

	/**
	 * Construct.
	 *
	 * @param mixed $application Application.
	 * @return void
	 */
	public function __construct( $application ) {
		parent::__construct(
			$application,
			'WhatsApp (Captain Funnel)',
			'captain_funnel_whatsapp',
			'_captain_funnel_whatsapp_settings',
			'captain_funnel_whatsapp_feeds',
			24
		);

		$this->description = __( 'Send an automatic WhatsApp message when this form is submitted.', 'captain-funnel' );
		$this->logo        = CAPF_PLUGIN_URL . 'assets/svg/logo/capf-logo-t.svg';
		$this->registerAdminHooks();
	}

	/**
	 * Whether Captain Funnel's WhatsApp API is connected. Credentials live
	 * in Captain Funnel → Settings (shared across every integration) - there is
	 * nothing separate to "connect" here, so this just reflects that
	 * connection instead of asking for a duplicate API key.
	 */
	private function is_capf_connected(): bool {
		$opts = get_option( 'capf_settings', array() );
		return ! empty( $opts['access_token'] ) && ! empty( $opts['phone_number_id'] );
	}

	/**
	 * Get global fields.
	 *
	 * @param mixed $fields Fields.
	 * @return mixed
	 */
	public function getGlobalFields( $fields ) {
		return array(
			'logo'             => $this->logo,
			'menu_title'       => __( 'WhatsApp (Captain Funnel) Settings', 'captain-funnel' ),
			'menu_description' => __( 'WhatsApp is connected once, site-wide, in Captain Funnel → Settings - there is nothing to configure here.', 'captain-funnel' ),
			'valid_message'    => __( 'Connected via Captain Funnel → Settings.', 'captain-funnel' ),
			'invalid_message'  => __( 'Not connected yet - go to Captain Funnel → Settings first.', 'captain-funnel' ),
			'save_button_text' => __( 'Save Settings', 'captain-funnel' ),
			'fields'           => array(),
			'hide_on_valid'    => false,
			'discard_settings' => array(
				'section_description' => __( 'WhatsApp (Captain Funnel) is connected.', 'captain-funnel' ),
				'button_text'         => __( 'Disconnect', 'captain-funnel' ),
				'data'                => array( 'status' => false ),
				'show_verify'         => false,
			),
		);
	}

	/**
	 * Get global settings.
	 *
	 * @param mixed $settings Settings.
	 * @return mixed
	 */
	public function getGlobalSettings( $settings ) {
		return array( 'status' => $this->is_capf_connected() );
	}

	/**
	 * Save global settings.
	 *
	 * @param mixed $settings Settings.
	 * @return void
	 */
	public function saveGlobalSettings( $settings ) {
		wp_send_json_success(
			array(
				'message' => __( 'WhatsApp (Captain Funnel) is managed from Captain Funnel → Settings.', 'captain-funnel' ),
				'status'  => $this->is_capf_connected(),
			),
			200
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function isConfigured() {
		return $this->is_capf_connected();
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param mixed $integrations Integrations.
	 * @param mixed $formId Form ID.
	 */
	public function pushIntegration( $integrations, $formId ) {
		$integrations[ $this->integrationKey ] = array(
			'title'                 => $this->title,
			'logo'                  => $this->logo,
			'is_active'             => $this->isConfigured(),
			'configure_title'       => __( 'WhatsApp not connected yet', 'captain-funnel' ),
			'global_configure_url'  => admin_url( 'admin.php?page=capf-dashboard#/settings' ),
			'configure_message'     => __( 'Connect your WhatsApp API credentials in Captain Funnel → Settings first.', 'captain-funnel' ),
			'configure_button_text' => __( 'Go to Settings', 'captain-funnel' ),
		);
		return $integrations;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param mixed $settings Settings.
	 * @param mixed $formId Form ID.
	 */
	public function getIntegrationDefaults( $settings, $formId ) {
		return array(
			'name'           => '',
			'template_label' => 'default',
			'enabled'        => true,
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param mixed $settings Settings.
	 * @param mixed $formId Form ID.
	 */
	public function getSettingsFields( $settings, $formId ) {
		$labels  = class_exists( 'CAPF_Integration_Registry' )
			? CAPF_Integration_Registry::instance()->get_active_template_labels( 'fluent_forms', 'fluent_form_submitted' )
			: array();
		$options = array();
		foreach ( $labels as $label ) {
			$options[ $label ] = ucwords( str_replace( array( '-', '_' ), ' ', $label ) );
		}

		return array(
			'fields'            => array(
				array(
					'key'         => 'name',
					'label'       => __( 'Feed Name', 'captain-funnel' ),
					'required'    => true,
					'placeholder' => __( 'e.g. Send Welcome WhatsApp', 'captain-funnel' ),
					'component'   => 'text',
				),
				array(
					'key'       => 'template_label',
					'label'     => __( 'Template', 'captain-funnel' ),
					'required'  => true,
					'options'   => $options,
					'tips'      => __( 'Manage templates in Captain Funnel → Integrations → Fluent Forms.', 'captain-funnel' ),
					'component' => 'select',
				),
				array(
					'key'            => 'enabled',
					'label'          => __( 'Status', 'captain-funnel' ),
					'component'      => 'checkbox-single',
					'checkbox_label' => __( 'Enable This feed', 'captain-funnel' ),
				),
			),
			'integration_title' => $this->title,
		);
	}

	/**
	 * Fluent Forms' IntegrationManagerController requires this for providers
	 * that offer a dynamic list of remote merge/list fields (e.g. a
	 * Mailchimp list's custom fields). Captain Funnel has no such remote
	 * list - templates are managed entirely in Captain Funnel → Integrations -
	 * so this is a no-op that returns nothing to merge.
	 *
	 * @param array $list   Existing merge fields, if any.
	 * @param mixed $listId Remote list/resource ID, if applicable.
	 * @param mixed $formId Fluent Forms form ID.
	 */
	public function getMergeFields( $list = array(), $listId = null, $formId = null ) {
		return array();
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param mixed $feed Feed.
	 * @param mixed $formData Form data.
	 * @param mixed $entry Entry.
	 * @param mixed $form Form.
	 */
	public function notify( $feed, $formData, $entry, $form ) {
		$settings = is_array( $feed ) && isset( $feed['settings'] ) ? $feed['settings'] : (array) $feed;

		if ( ! class_exists( 'CAPF_Integration_Registry' ) ) {
			return;
		}

		$bridge = CAPF_Integration_Registry::instance()->get( 'fluent_forms' );
		if ( $bridge && method_exists( $bridge, 'handle_feed_submission' ) ) {
			$bridge->handle_feed_submission( $settings, (array) $formData, $entry, $form );
		}
	}
}
