<?php
/**
 * Plugins list screen — action link & row meta.
 *
 * Adds:
 *   - Action link (next to Deactivate): "Settings" → the plugin's own dashboard.
 *   - Row meta (next to Version | By ... | View details): "Video
 *     Tutorials", "Join Community", "Request Feature".
 *
 * No "Upgrade to Pro" action link here — unlike the other Captain
 * plugins, Captain Funnel has no separate Pro add-on yet.
 *
 * @package captain-funnel
 * @license     GPL-2.0-or-later https://www.gnu.org/licenses/gpl-2.0.html
 * @copyright   Copyright (C) 2024 devangvachheta
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class CAPF_Plugin_Links
 */
class CAPF_Plugin_Links {

	/**
	 * Register hooks.
	 */
	public function init() {
		add_filter( 'plugin_action_links_' . CAPF_PLUGIN_BASENAME, array( $this, 'action_links' ) );
		add_filter( 'plugin_row_meta', array( $this, 'row_meta' ), 10, 2 );
	}

	/**
	 * Add "Settings" to the plugin's action links (the row under the
	 * plugin name: Deactivate | Settings | ...) — takes the user straight
	 * to the plugin's own dashboard.
	 *
	 * @param array $links Existing action links.
	 * @return array
	 */
	public function action_links( $links ) {
		$settings_link = sprintf(
			'<a href="%1$s">%2$s</a>',
			esc_url( admin_url( 'admin.php?page=capf-dashboard' ) ),
			esc_html__( 'Settings', 'captain-funnel' )
		);

		// Prepend so it reads "Deactivate | Settings", matching the WP convention.
		array_unshift( $links, $settings_link );

		return $links;
	}

	/**
	 * Add Video Tutorials / Join Community / Request Feature to the
	 * plugin's row meta.
	 *
	 * @param array  $links Existing row meta links.
	 * @param string $file  Plugin file the current row belongs to.
	 * @return array
	 */
	public function row_meta( $links, $file ) {
		if ( CAPF_PLUGIN_BASENAME !== $file ) {
			return $links;
		}

		$links['capf-video-tutorials'] = sprintf(
			'<a href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a>',
			esc_url( 'https://www.youtube.com/@captaininfotech' ),
			esc_html__( 'Video Tutorials', 'captain-funnel' )
		);

		$links['capf-join-community'] = sprintf(
			'<a href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a>',
			esc_url( 'https://www.facebook.com/people/Captain-InfoTech/61590753579945/' ),
			esc_html__( 'Join Community', 'captain-funnel' )
		);

		// Points at the plugin's own WordPress.org support forum (same URL
		// the in-app Quick Support widget uses as its supportUrl) so
		// feature requests land in one place instead of Discord.
		$links['capf-request-feature'] = sprintf(
			'<a href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a>',
			esc_url( 'https://wordpress.org/support/plugin/captain-funnel/' ),
			esc_html__( 'Request Feature', 'captain-funnel' )
		);

		return $links;
	}
}
