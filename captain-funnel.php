<?php
/**
 * Plugin Name:       Captain Funnel
 * Plugin URI:        https://wordpress.org/plugins/captain-funnel
 * Description:       Send automated WhatsApp messages to customers for WooCommerce orders and form submissions via the official Meta WhatsApp Cloud API.
 * Version:           1.0.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            devangvachheta
 * Author URI:        https://profiles.wordpress.org/devangvachheta/
 * Text Domain:       captain-funnel
 * Domain Path:       /languages
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 *
 * This plugin connects to the Meta WhatsApp Cloud API (https://graph.facebook.com/).
 * By using this plugin, you agree to Meta's Terms of Service:
 * https://www.whatsapp.com/legal/business-policy/
 * and Privacy Policy: https://www.whatsapp.com/legal/privacy-policy-eea
 *
 * @package captain-funnel
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Plugin constants.
define( 'CAPF_VERSION', '1.0.0' );
define( 'CAPF_PLUGIN_FILE', __FILE__ );
define( 'CAPF_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'CAPF_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'CAPF_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );

/**
 * Show admin notice for any enabled integration whose plugin is missing.
 * Only fires if the user has actually enabled that integration in settings.
 * WooCommerce (and every other integration) follows this same pattern —
 * no more hard-coded global WooCommerce notice.
 *
 * Fix: this used to keep its own hardcoded slug => [label, plugin_file] map,
 * separate from the real integration registry. That copy had drifted out of
 * sync — e.g. its key 'contact_form_7' didn't match CAPF_Integration_CF7's
 * actual slug 'cf7' (same mismatch for 'easy_digital' vs the real 'edd'),
 * and it was missing 'motopress' and 'user_registration' entirely — so
 * notices could show, stay stuck, or silently never fire regardless of
 * whether the plugin was actually active. Reading straight from
 * CAPF_Integration_Registry::get_all_for_api() means this always reflects
 * the exact same enabled/available state the Integrations screen shows.
 *
 * Logic:
 *  1. Ask the integration registry for every integration's enabled + available state.
 *  2. If enabled but not available (its parent plugin isn't installed/active) → notice.
 */
function capf_missing_plugin_notices() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	if ( ! class_exists( 'CAPF_Integration_Registry' ) ) {
		return;
	}

	$registry = CAPF_Integration_Registry::instance();

	foreach ( $registry->get_all_for_api() as $integration ) {
		if ( ! $integration['enabled'] || $integration['available'] ) {
			continue;
		}
		?>
		<div class="notice notice-warning is-dismissible">
			<p>
				<?php
				echo wp_kses_post(
					sprintf(
						/* translators: 1: Plugin label 2: Integration settings link */
						__( '<strong>Captain Funnel</strong>: <strong>%1$s</strong> is enabled in your integrations but the plugin is not installed or activated. <a href="%2$s">Disable it in Integrations</a> or install the plugin.', 'captain-funnel' ),
						esc_html( $integration['label'] ),
						esc_url( admin_url( 'admin.php?page=capf-dashboard#/integrations' ) )
					)
				);
				?>
			</p>
		</div>
		<?php
	}
}

/**
 * Main plugin init — runs after plugins loaded.
 *
 * Fix #1: Only the Loader is required here; it handles all other includes
 * via load_core_classes(). Previously logger, api, funnel-runner etc. were
 * required here AND inside the loader — redundant double-loading removed.
 */
function capf_init_plugin() {
	require_once CAPF_PLUGIN_DIR . 'includes/class-capf-loader.php';

	// Show per-integration missing-plugin notices — only for enabled integrations.
	add_action( 'admin_notices', 'capf_missing_plugin_notices' );

	// Re-run the activator (dbDelta is safe to repeat) when the plugin has
	// been updated in-place without a deactivate/reactivate cycle — e.g. new
	// tables like wp_capf_broadcasts added in a later version wouldn't
	// otherwise get created for sites already active on an older version.
	if ( get_option( 'capf_db_version' ) !== CAPF_VERSION ) {
		require_once CAPF_PLUGIN_DIR . 'includes/class-capf-activator.php';
		CAPF_Activator::activate();
	}

	$loader = new CAPF_Loader();
	$loader->run();
}
add_action( 'plugins_loaded', 'capf_init_plugin' );

/**
 * Plugin activation hook.
 */
function capf_activate_plugin() {
	require_once CAPF_PLUGIN_DIR . 'includes/class-capf-activator.php';
	CAPF_Activator::activate();
}
register_activation_hook( CAPF_PLUGIN_FILE, 'capf_activate_plugin' );

/**
 * Plugin deactivation hook.
 */
function capf_deactivate_plugin() {
	require_once CAPF_PLUGIN_DIR . 'includes/class-capf-deactivator.php';
	CAPF_Deactivator::deactivate();
}
register_deactivation_hook( CAPF_PLUGIN_FILE, 'capf_deactivate_plugin' );
