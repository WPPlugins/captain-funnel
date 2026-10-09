<?php
/**
 * "WhatsApp (Captain Funnel)" - a native Elementor Pro form action.
 *
 * Registers into Elementor Pro's own "Actions After Submit" system (the
 * same extension point Email, Webhook, MailChimp, etc. use). Only forms
 * that have this action explicitly added, from that form's own "Actions
 * After Submit" panel in the Elementor editor, will send a WhatsApp
 * message on submit - this is what makes the connection per-form instead
 * of site-wide.
 *
 * @package captain-funnel
 * @license     GPL-2.0-or-later https://www.gnu.org/licenses/gpl-2.0.html
 * @copyright   Copyright (C) 2024 devangvachheta
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class CAPF_Elementor_WhatsApp_Action
 */
class CAPF_Elementor_WhatsApp_Action extends \ElementorPro\Modules\Forms\Classes\Action_Base {

	/**
	 * The Captain Funnel Elementor integration instance - holds the actual
	 * field-extraction + WhatsApp-send logic (fire_trigger etc. live on the
	 * shared CAPF_Integration_Base, which this action class does not
	 * extend, so submissions are delegated back to it).
	 *
	 * @var CAPF_Integration_Elementor
	 */
	private $integration;

	/**
	 * Keep a reference to the integration that registered this action.
	 *
	 * @param CAPF_Integration_Elementor $integration Owning integration instance.
	 */
	public function __construct( $integration ) {
		$this->integration = $integration;
	}

	/**
	 * Unique action name, used internally by Elementor.
	 *
	 * @return string
	 */
	public function get_name() {
		return 'capf_whatsapp';
	}

	/**
	 * Label shown in the "Add Action" dropdown inside the Elementor editor.
	 *
	 * @return string
	 */
	public function get_label() {
		return __( 'WhatsApp (Captain Funnel)', 'captain-funnel' );
	}

	/**
	 * Runs when a form that has this action attached is submitted.
	 * Deliberately holds no credentials or template content - those stay
	 * exclusively in Captain Funnel's own admin-only Settings/Integrations
	 * pages. This just hands the raw submission record back to the
	 * integration, the same way the old site-wide hook used to.
	 *
	 * @param \ElementorPro\Modules\Forms\Classes\Form_Record  $record       Submission record.
	 * @param \ElementorPro\Modules\Forms\Classes\Ajax_Handler $ajax_handler Ajax handler instance.
	 */
	public function run( $record, $ajax_handler ) {
		$this->integration->handle_submission( $record );
	}

	/**
	 * Settings fields shown inside this action's own panel in the Elementor
	 * editor once it's added to a form. Simply adding the action to a form is
	 * the on/off toggle; this section adds a "Template" dropdown so the site
	 * owner can pick which of Captain Funnel's named templates (e.g.
	 * "Welcome", "Follow-up") this specific form should use. Never shows
	 * credentials or message content here - only the template's name, which
	 * stays inside the third-party editor's own settings, same as the
	 * on/off toggle.
	 *
	 * @param \Elementor\Widget_Base $widget Form widget instance.
	 */
	public function register_settings_section( $widget ) {
		$labels = CAPF_Integration_Registry::instance()->get_active_template_labels( 'elementor_forms', 'elementor_form_submitted' );

		// Nothing to choose from yet - no active templates created. Skip
		// adding the section rather than showing an empty/broken dropdown.
		if ( empty( $labels ) ) {
			return;
		}

		$options = array();
		foreach ( $labels as $label ) {
			$options[ $label ] = ucwords( str_replace( array( '-', '_' ), ' ', $label ) );
		}

		$widget->start_controls_section(
			'capf_whatsapp_section',
			array(
				'label'     => __( 'WhatsApp (Captain Funnel)', 'captain-funnel' ),
				'condition' => array(
					'submit_actions' => $this->get_name(),
				),
			)
		);

		$widget->add_control(
			'capf_whatsapp_template',
			array(
				'label'       => __( 'Template', 'captain-funnel' ),
				'type'        => \Elementor\Controls_Manager::SELECT,
				'options'     => $options,
				'default'     => isset( $options['default'] ) ? 'default' : $labels[0],
				'description' => __( 'Which named Captain Funnel template this form sends. Manage templates under Captain Funnel → Integrations → Elementor Forms.', 'captain-funnel' ),
			)
		);

		$widget->end_controls_section();
	}

	/**
	 * Field(s) to include when a form (with this action) is exported as an
	 * Elementor template. Nothing to carry over yet.
	 *
	 * @param array $element Exported element data.
	 */
	public function on_export( $element ) {
		return $element;
	}

	/**
	 * Nothing to remap on import - no per-form settings stored yet.
	 *
	 * @param array $element Imported element data.
	 */
	public function on_import( $element ) {
		return $element;
	}
}
