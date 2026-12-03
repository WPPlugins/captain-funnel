<?php
/**
 * Admin menu - registers Captain Funnel's top-level and submenu pages.
 *
 * Split out of admin/class-capf-admin.php into its own file so the menu
 * registration (and the plugins-list links in class-capf-plugin-links.php,
 * alongside it) can be found and maintained on their own.
 *
 * @package captain-funnel
 * @license     GPL-2.0-or-later https://www.gnu.org/licenses/gpl-2.0.html
 * @copyright   Copyright (C) 2024 devangvachheta
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class CAPF_Menu
 */
class CAPF_Menu {

	/**
	 * Register hooks.
	 */
	public function init() {
		add_action( 'admin_menu', array( $this, 'register_menu_pages' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_menu_icon_css' ) );
	}

	/**
	 * The WP admin left-hand menu draws icons at 20px by default. Size ours
	 * at 24px specifically, on every admin page (the top-level menu item is
	 * present sitewide, not just on our own pages).
	 *
	 * The menu icon itself is set here as a background-image (rather than
	 * being passed to add_menu_page()) so WP core doesn't recolor it via its
	 * CSS filter for the active admin colour scheme - our logo ships with
	 * its own fixed colours. The two-ID selector already outranks core's
	 * menu icon rules, so no !important is needed.
	 */
	public function enqueue_menu_icon_css() {
		$icon_url = esc_url_raw( CAPF_PLUGIN_URL . 'assets/svg/logo/capf-logo-t.svg' );
		$css      = '#adminmenu #toplevel_page_capf-dashboard .wp-menu-image {'
			. 'background-image: url("' . $icon_url . '");'
			. 'background-repeat: no-repeat;'
			. 'background-position: center;'
			. 'background-size: 24px 24px;'
			. '}'
			. '#adminmenu #toplevel_page_capf-dashboard .wp-menu-image::before { content: ""; }';

		wp_register_style( 'capf-admin-menu', false, array(), CAPF_VERSION );
		wp_enqueue_style( 'capf-admin-menu' );
		wp_add_inline_style( 'capf-admin-menu', $css );
	}

	/**
	 * Register admin menu pages.
	 */
	public function register_menu_pages() {
		add_menu_page(
			esc_html__( 'Captain Funnel', 'captain-funnel' ),
			esc_html__( 'Captain Funnel', 'captain-funnel' ),
			'manage_options',
			'capf-dashboard',
			array( $this, 'render_app_page' ),
			// Fix: pass 'none' here - WP core recolors base64/SVG icon_url
			// menu icons via CSS filter to match the active admin colour
			// scheme. The real icon is set via background-image CSS in
			// print_menu_icon_css() instead, so our logo keeps its own colours.
			'none',
			69
		);

		add_submenu_page( 'capf-dashboard', esc_html__( 'Integrations', 'captain-funnel' ), esc_html__( 'Integrations', 'captain-funnel' ), 'manage_options', 'capf-dashboard', array( $this, 'render_app_page' ) );
		add_submenu_page( 'capf-dashboard', esc_html__( 'Inbox', 'captain-funnel' ), esc_html__( 'Inbox', 'captain-funnel' ), 'manage_options', 'capf-inbox', array( $this, 'render_app_page' ) );
		add_submenu_page( 'capf-dashboard', esc_html__( 'Chat Widget', 'captain-funnel' ), esc_html__( 'Chat Widget', 'captain-funnel' ), 'manage_options', 'capf-chat-widget', array( $this, 'render_app_page' ) );
		add_submenu_page( 'capf-dashboard', esc_html__( 'Settings', 'captain-funnel' ), esc_html__( 'Settings', 'captain-funnel' ), 'manage_options', 'capf-settings', array( $this, 'render_app_page' ) );
		add_submenu_page( 'capf-dashboard', esc_html__( 'Broadcasts', 'captain-funnel' ), esc_html__( 'Broadcasts', 'captain-funnel' ), 'manage_options', 'capf-broadcasts', array( $this, 'render_app_page' ) );
		add_submenu_page( 'capf-dashboard', esc_html__( 'Funnels', 'captain-funnel' ), esc_html__( 'Funnels', 'captain-funnel' ), 'manage_options', 'capf-funnels', array( $this, 'render_app_page' ) );
		add_submenu_page( 'capf-dashboard', esc_html__( 'MCP', 'captain-funnel' ), esc_html__( 'MCP', 'captain-funnel' ), 'manage_options', 'capf-mcp', array( $this, 'render_app_page' ) );
		add_submenu_page( 'capf-dashboard', esc_html__( 'Message Logs', 'captain-funnel' ), esc_html__( 'Logs', 'captain-funnel' ), 'manage_options', 'capf-logs', array( $this, 'render_app_page' ) );

		// Extra Options & fallback routes - hidden (no parent menu), so WP hooks these as admin_page_*.
		add_submenu_page( '', esc_html__( 'Integrations', 'captain-funnel' ), esc_html__( 'Integrations', 'captain-funnel' ), 'manage_options', 'capf-integrations', array( $this, 'render_app_page' ) );
		add_submenu_page( '', esc_html__( 'Templates', 'captain-funnel' ), esc_html__( 'Templates', 'captain-funnel' ), 'manage_options', 'capf-templates', array( $this, 'render_app_page' ) );
		add_submenu_page( '', esc_html__( 'Help', 'captain-funnel' ), esc_html__( 'Help', 'captain-funnel' ), 'manage_options', 'capf-help', array( $this, 'render_app_page' ) );
		add_submenu_page( '', esc_html__( 'Roll Back', 'captain-funnel' ), esc_html__( 'Roll Back', 'captain-funnel' ), 'manage_options', 'capf-rollback', array( $this, 'render_app_page' ) );
		add_submenu_page( '', esc_html__( 'Our Products', 'captain-funnel' ), esc_html__( 'Our Products', 'captain-funnel' ), 'manage_options', 'capf-our-products', array( $this, 'render_app_page' ) );
	}

	/**
	 * Render the single-page React app container.
	 */
	public function render_app_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		echo '<div id="capf-react-app"></div>';
	}
}
