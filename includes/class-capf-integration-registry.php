<?php
/**
 * Integration Registry - discovers, loads, and exposes all CAPF integrations.
 *
 * @package captain-funnel
 * @license     GPL-2.0-or-later https://www.gnu.org/licenses/gpl-2.0.html
 * @copyright   Copyright (C) 2024 devangvachheta
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class CAPF_Integration_Registry
 */
class CAPF_Integration_Registry {

	/**
	 * All registered integration instances.
	 *
	 * @var CAPF_Integration_Base[]
	 */
	private array $integrations = array();

	/**
	 * Only active (plugin installed + enabled) integrations.
	 *
	 * @var CAPF_Integration_Base[]
	 */
	private array $active_integrations = array();

	/**
	 * Singleton instance.
	 *
	 * @var self|null
	 */
	private static ?self $instance = null;

	/**
	 * Get singleton.
	 *
	 * @return self
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Register all integration classes and boot the active ones.
	 */
	public function init(): void {
		$this->register_all();
		$this->boot_active();
	}

	/**
	 * Require and instantiate every integration class.
	 */
	private function register_all(): void {
		$dir = CAPF_PLUGIN_DIR . 'includes/integrations/';

		$classes = array(
			'class-capf-integration-woocommerce.php'       => 'CAPF_Integration_WooCommerce',
			'class-capf-integration-edd.php'               => 'CAPF_Integration_EDD',
			'class-capf-integration-cf7.php'               => 'CAPF_Integration_CF7',
			'class-capf-integration-wpforms.php'           => 'CAPF_Integration_WPForms',
			'class-capf-integration-fluent-forms.php'      => 'CAPF_Integration_FluentForms',
			'class-capf-integration-gravity-forms.php'     => 'CAPF_Integration_GravityForms',
			'class-capf-integration-ninja-forms.php'       => 'CAPF_Integration_NinjaForms',
			'class-capf-integration-formidable.php'        => 'CAPF_Integration_Formidable',
			'class-capf-integration-forminator.php'        => 'CAPF_Integration_Forminator',
			'class-capf-integration-elementor.php'         => 'CAPF_Integration_Elementor',
			'class-capf-integration-user-registration.php' => 'CAPF_Integration_UserRegistration',
			'class-capf-integration-bookly.php'            => 'CAPF_Integration_Bookly',
			'class-capf-integration-amelia.php'            => 'CAPF_Integration_Amelia',
			'class-capf-integration-motopress.php'         => 'CAPF_Integration_MotoPress',
			'class-capf-integration-memberpress.php'       => 'CAPF_Integration_MemberPress',
			'class-capf-integration-pmpro.php'             => 'CAPF_Integration_PMPro',
			'class-capf-integration-restrict-content.php'  => 'CAPF_Integration_RestrictContent',
			'class-capf-integration-learndash.php'         => 'CAPF_Integration_LearnDash',
			'class-capf-integration-tutor-lms.php'         => 'CAPF_Integration_TutorLMS',
			'class-capf-integration-lifterlms.php'         => 'CAPF_Integration_LifterLMS',
			'class-capf-integration-custom.php'            => 'CAPF_Integration_Custom',
		);

		foreach ( $classes as $file => $class ) {
			$path = $dir . $file;
			if ( file_exists( $path ) ) {
				require_once $path;
				if ( class_exists( $class ) ) {
					$instance                                    = new $class();
					$this->integrations[ $instance->get_slug() ] = $instance;
				}
			}
		}

		/**
		 * Allow third-party plugins to register their own CAPF integrations.
		 *
		 * @param CAPF_Integration_Registry $registry Registry instance.
		 */
		do_action( 'capf_register_integrations', $this );
	}

	/**
	 * Register a custom integration from outside the plugin.
	 *
	 * @param CAPF_Integration_Base $integration Integration instance.
	 */
	public function register( CAPF_Integration_Base $integration ): void {
		$this->integrations[ $integration->get_slug() ] = $integration;
	}

	/**
	 * Boot active integrations: check availability + register hooks.
	 */
	private function boot_active(): void {
		$enabled = $this->get_enabled_slugs();

		foreach ( $this->integrations as $slug => $integration ) {
			$available  = $integration->is_available();
			$is_enabled = in_array( $slug, $enabled, true );
			if ( $available && $is_enabled ) {
				$this->active_integrations[ $slug ] = $integration;
				$integration->register_hooks();
				$this->guard_callbacks( $integration );
			}
		}
	}

	/**
	 * Wrap every hook callback an integration just registered so that an error
	 * inside it cannot break the request it runs in.
	 *
	 * Integrations run inside other plugins' requests (a checkout, a form
	 * submission, a post save). A fatal error or exception in one of them, for
	 * example from a changed method in the third party plugin, would otherwise
	 * stop that request. The error is written to the message log instead and
	 * the original value is passed on, so filters keep working.
	 *
	 * @param CAPF_Integration_Base $integration Integration whose hooks were just registered.
	 */
	private function guard_callbacks( CAPF_Integration_Base $integration ): void {
		global $wp_filter;

		$slug = $integration->get_slug();

		foreach ( $wp_filter as $hook_name => $hook ) {
			if ( ! ( $hook instanceof WP_Hook ) ) {
				continue;
			}

			foreach ( $hook->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $id => $callback ) {
					$function = $callback['function'];

					if ( ! is_array( $function ) || ! isset( $function[0] ) || $function[0] !== $integration ) {
						continue;
					}

					$hook->callbacks[ $priority ][ $id ]['function'] = function ( ...$args ) use ( $function, $slug, $hook_name ) {
						try {
							return call_user_func_array( $function, $args );
						} catch ( \Throwable $e ) {
							self::report_error( $slug, (string) $hook_name, $e );
							return isset( $args[0] ) ? $args[0] : null;
						}
					};
				}
			}
		}
	}

	/**
	 * Record an error caught by guard_callbacks(), at most once an hour per hook.
	 *
	 * @param string     $slug      Integration slug.
	 * @param string     $hook_name Hook the callback was running on.
	 * @param \Throwable $e         Caught error.
	 */
	public static function report_error( string $slug, string $hook_name, \Throwable $e ): void {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG && defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
			error_log( sprintf( 'Captain Funnel [%s] error on %s: %s in %s:%d', $slug, $hook_name, $e->getMessage(), $e->getFile(), $e->getLine() ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}

		$key = 'capf_err_' . md5( $slug . '|' . $hook_name );
		if ( false !== get_transient( $key ) ) {
			return;
		}
		set_transient( $key, 1, HOUR_IN_SECONDS );

		try {
			CAPF_Logger::log(
				array(
					'order_id'         => 0,
					'customer_phone'   => '',
					'message'          => '',
					'status'           => 'failed',
					'response'         => sprintf( 'Internal error on "%s": %s (%s:%d)', $hook_name, $e->getMessage(), basename( $e->getFile() ), $e->getLine() ),
					'integration_slug' => $slug,
					'trigger_key'      => 'internal_error',
				)
			);
		} catch ( \Throwable $ignored ) {
			unset( $ignored );
		}
	}

	/**
	 * Get slugs that the user has explicitly enabled in settings.
	 *
	 * @return string[]
	 */
	public function get_enabled_slugs(): array {
		$settings = (array) get_option( 'capf_settings', array() );

		// If the key doesn't exist yet (fresh install / never saved Integrations page),
		// default to only the E-commerce category so the plugin doesn't start firing
		// WhatsApp messages for every possible integration before the user has
		// reviewed and chosen which ones they actually want.
		if ( ! array_key_exists( 'enabled_integrations', $settings ) ) {
			$default_categories = array( 'E-commerce' );
			$defaults           = array();

			foreach ( $this->integrations as $slug => $integration ) {
				if ( in_array( $integration->get_category(), $default_categories, true ) ) {
					$defaults[] = $slug;
				}
			}

			return $defaults;
		}

		$enabled = (array) $settings['enabled_integrations'];

		// Backward compat: empty array means user saved with nothing checked - respect that.
		return $enabled;
	}

	/**
	 * Get all registered integrations (for admin UI listing).
	 *
	 * @return array[]
	 */
	public function get_all_for_api(): array {
		$enabled = $this->get_enabled_slugs();
		$result  = array();

		foreach ( $this->integrations as $slug => $integration ) {
			$result[] = array(
				'slug'        => $slug,
				'label'       => $integration->get_label(),
				'category'    => $integration->get_category(),
				'available'   => $integration->is_available(),
				'enabled'     => in_array( $slug, $enabled, true ),
				'plugin_file' => $integration->get_plugin_file(),
			);
		}

		return $result;
	}

	/**
	 * Get all available triggers from active + available integrations.
	 * Used by React Funnels UI to dynamically populate trigger dropdown.
	 *
	 * @return array[]
	 */
	public function get_available_triggers(): array {
		$result  = array();
		$enabled = $this->get_enabled_slugs();

		foreach ( $this->integrations as $slug => $integration ) {
			if ( ! $integration->is_available() ) {
				continue;
			}
			if ( ! in_array( $slug, $enabled, true ) ) {
				continue;
			}

			foreach ( $integration->get_triggers() as $key => $trigger ) {
				$result[] = array(
					'key'             => $key,
					'label'           => $trigger['label'],
					'description'     => $trigger['description'] ?? '',
					'variables'       => array_keys( $trigger['variables'] ?? array() ),
					'variable_labels' => $trigger['variables'] ?? array(),
					'integration'     => $slug,
					'category'        => $integration->get_category(),
					'int_label'       => $integration->get_label(),
				);
			}
		}

		return $result;
	}

	/**
	 * Get all NAMED templates for a specific integration, grouped by trigger.
	 *
	 * Each trigger can have several named templates (e.g. "Welcome",
	 * "Follow-up"), each with its own body and its own message settings -
	 * a form/action picks one by label rather than one shared template
	 * applying to every form.
	 *
	 * @param string $integration_slug Integration slug.
	 * @return array [ trigger_key => [ [ id, label, body, status, message_type,
	 *                template_name, template_language, template_no_variables ], ... ] ]
	 */
	public function get_templates_for_integration( string $integration_slug ): array {
		global $wpdb;
		$table = $wpdb->prefix . 'capf_templates';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, trigger_key, template_label, template_body, status, message_type, template_name, template_language, template_no_variables
				FROM %i WHERE integration_slug = %s ORDER BY id ASC',
				$table,
				$integration_slug
			)
		);

		$result = array();
		foreach ( $rows as $row ) {
			$result[ $row->trigger_key ][] = array(
				'id'                    => (int) $row->id,
				'label'                 => $row->template_label,
				'body'                  => $row->template_body,
				'status'                => $row->status,
				'message_type'          => $row->message_type,
				'template_name'         => $row->template_name,
				'template_language'     => $row->template_language,
				'template_no_variables' => (bool) $row->template_no_variables,
			);
		}

		return $result;
	}

	/**
	 * Lightweight lookup used by per-form action panels (e.g. Elementor's
	 * "WhatsApp (Captain Funnel)" action settings) to build a "which
	 * template should this form use" dropdown - just active labels, no
	 * bodies or credentials.
	 *
	 * @param string $integration_slug Integration slug.
	 * @param string $trigger_key      Trigger key.
	 * @return string[] Active template labels for this integration + trigger.
	 */
	public function get_active_template_labels( string $integration_slug, string $trigger_key ): array {
		global $wpdb;
		$table = $wpdb->prefix . 'capf_templates';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		return $wpdb->get_col(
			$wpdb->prepare(
				"SELECT template_label FROM %i WHERE integration_slug = %s AND trigger_key = %s AND status = 'active' ORDER BY id ASC",
				$table,
				$integration_slug,
				$trigger_key
			)
		);
	}

	/**
	 * Get a specific active integration instance.
	 *
	 * @param string $slug Integration slug.
	 * @return CAPF_Integration_Base|null
	 */
	public function get( string $slug ): ?CAPF_Integration_Base {
		return $this->active_integrations[ $slug ] ?? null;
	}

	/**
	 * Get any registered integration instance, enabled or not.
	 *
	 * @param string $slug Integration slug.
	 * @return CAPF_Integration_Base|null
	 */
	public function get_registered( string $slug ): ?CAPF_Integration_Base {
		return $this->integrations[ $slug ] ?? null;
	}
}
