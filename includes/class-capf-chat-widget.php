<?php
/**
 * Floating WhatsApp Chat Widget - front-end button + popup.
 *
 * This is the plugin's only front-end-facing feature; everything else in
 * Captain Funnel runs server-side. Kept deliberately separate from the React
 * admin bundle: the widget ships its own tiny CSS/JS pair so visiting a page
 * never loads the admin dashboard's assets.
 *
 * @package captain-funnel
 * @license     GPL-2.0-or-later https://www.gnu.org/licenses/gpl-2.0.html
 * @copyright   Copyright (C) 2024 devangvachheta
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class CAPF_Chat_Widget
 */
class CAPF_Chat_Widget {

	const OPTION_KEY = 'capf_chat_widget_settings';

	/**
	 * Option holding the click counter. It is kept apart from the settings so a
	 * visitor click does not rewrite (and autoload) the whole settings array.
	 */
	const CLICKS_OPTION_KEY = 'capf_chat_widget_clicks';

	/**
	 * Wire up all front-end hooks. Safe to call unconditionally - every
	 * hook below re-checks settings before doing any work.
	 */
	public function init(): void {
		add_action( 'wp_enqueue_scripts', array( $this, 'maybe_enqueue_assets' ) );
		add_action( 'wp_footer', array( $this, 'maybe_render' ) );

		// Click tracking must work for logged-out visitors too, and must not
		// require the admin's manage_options nonce, so it gets its own
		// lightweight, unauthenticated-friendly action.
		add_action( 'wp_ajax_capf_track_chat_widget_click', array( $this, 'ajax_track_click' ) );
		add_action( 'wp_ajax_nopriv_capf_track_chat_widget_click', array( $this, 'ajax_track_click' ) );
	}

	// ── Settings ──────────────────────────────────────────────────────────────

	/**
	 * Default settings - every option the admin UI exposes has a safe default
	 * here so a fresh install renders nothing until the admin turns it on.
	 *
	 * @return array
	 */
	public static function defaults(): array {
		$days           = array( 'mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun' );
		$business_hours = array();
		foreach ( $days as $day ) {
			$business_hours[ $day ] = array(
				'enabled' => in_array( $day, array( 'mon', 'tue', 'wed', 'thu', 'fri' ), true ),
				'from'    => '09:00',
				'to'      => '18:00',
			);
		}

		return array(
			// General.
			'enabled'                => false,
			'agents'                 => array(), // Each agent has a name, phone, department and photo.

			// Appearance.
			'widget_style'           => 'classic', // classic | minimal-glass | team-card | message-card.
			'position'               => 'right',   // right | left.
			'button_size'            => 'medium',  // small | medium | large.
			'button_color'           => '#25D366',
			'icon_color'             => '#ffffff',
			'shape'                  => 'circle',  // circle | rounded.
			'icon_style'             => 'whatsapp', // whatsapp | bubble-outline | bubble-filled | chat-dots | custom.
			'custom_icon'            => '',        // attachment URL, used when icon_style = custom.
			'animation'              => 'pulse',   // none | pulse | bounce.
			'offset_x'               => 20,
			'offset_y'               => 20,

			// Greeting popup.
			'popup_enabled'          => true,
			'popup_style'            => 'card',    // card | plain.
			'popup_title'            => __( 'Chat with us', 'captain-funnel' ),
			'popup_subtitle'         => __( 'We typically reply within a few minutes', 'captain-funnel' ),
			'greeting_message'       => __( "Hi! I'd like to know more.", 'captain-funnel' ),
			'popup_trigger'          => 'click',   // click | delay.
			'popup_delay'            => 5,

			// Business hours.
			'business_hours_enabled' => false,
			'business_hours'         => $business_hours,
			'timezone'               => wp_timezone_string(),
			'offline_behavior'       => 'hide',    // hide | message.
			'offline_message'        => __( "We're offline right now. Leave us a message and we'll reply as soon as we're back.", 'captain-funnel' ),

			// Visibility.
			'visibility_mode'        => 'all',     // all | include | exclude.
			'visibility_pages'       => array(),   // page/post IDs.
			'device'                 => 'both',    // both | desktop | mobile.
			'user_visibility'        => 'all',     // all | logged_in | logged_out.

			// Analytics.
			'click_count'            => 0,
			'ga_enabled'             => false,

			// Advanced.
			'custom_css_class'       => '',
		);
	}

	/**
	 * Get settings merged with defaults - always returns a complete array.
	 *
	 * @return array
	 */
	public static function get_settings(): array {
		$saved    = (array) get_option( self::OPTION_KEY, array() );
		$settings = array_replace_recursive( self::defaults(), $saved );

		$settings['click_count'] = self::get_click_count();

		return $settings;
	}

	/**
	 * Sanitize incoming settings from the React admin UI before saving.
	 *
	 * @param array $incoming Raw settings from the browser.
	 * @return array Sanitized, ready to store.
	 */
	public static function sanitize_settings( array $incoming ): array {
		$defaults = self::defaults();
		$out      = array();

		$out['enabled'] = ! empty( $incoming['enabled'] );

		// Agents - each needs at least a phone number to be kept.
		$out['agents'] = array();
		foreach ( (array) ( $incoming['agents'] ?? array() ) as $agent ) {
			// wa.me links need the full international number. Local numbers get the
			// Default Country Code from Settings, if one is set.
			$phone = CAPF_WhatsApp_API::normalize_phone( (string) ( $agent['phone'] ?? '' ) );
			if ( '' === $phone ) {
				continue;
			}
			$out['agents'][] = array(
				'name'       => sanitize_text_field( $agent['name'] ?? '' ),
				'phone'      => $phone,
				'department' => sanitize_text_field( $agent['department'] ?? '' ),
				'photo'      => esc_url_raw( $agent['photo'] ?? '' ),
			);
		}

		// Appearance.
		$out['widget_style'] = in_array( $incoming['widget_style'] ?? '', array( 'classic', 'minimal-glass', 'team-card', 'message-card' ), true ) ? $incoming['widget_style'] : $defaults['widget_style'];
		$out['position']     = in_array( $incoming['position'] ?? '', array( 'left', 'right' ), true ) ? $incoming['position'] : $defaults['position'];
		$out['button_size']  = in_array( $incoming['button_size'] ?? '', array( 'small', 'medium', 'large' ), true ) ? $incoming['button_size'] : $defaults['button_size'];
		$out['button_color'] = self::sanitize_color( $incoming['button_color'] ?? '', $defaults['button_color'] );
		$out['icon_color']   = self::sanitize_color( $incoming['icon_color'] ?? '', $defaults['icon_color'] );
		$out['shape']        = in_array( $incoming['shape'] ?? '', array( 'circle', 'rounded' ), true ) ? $incoming['shape'] : $defaults['shape'];
		$out['icon_style']   = in_array( $incoming['icon_style'] ?? '', array( 'whatsapp', 'bubble-outline', 'bubble-filled', 'chat-dots', 'custom' ), true ) ? $incoming['icon_style'] : $defaults['icon_style'];
		$out['custom_icon']  = esc_url_raw( $incoming['custom_icon'] ?? '' );
		$out['animation']    = in_array( $incoming['animation'] ?? '', array( 'none', 'pulse', 'bounce' ), true ) ? $incoming['animation'] : $defaults['animation'];
		$out['offset_x']     = max( 0, min( 200, absint( $incoming['offset_x'] ?? $defaults['offset_x'] ) ) );
		$out['offset_y']     = max( 0, min( 200, absint( $incoming['offset_y'] ?? $defaults['offset_y'] ) ) );

		// Popup.
		$out['popup_enabled']    = ! empty( $incoming['popup_enabled'] );
		$out['popup_style']      = in_array( $incoming['popup_style'] ?? '', array( 'card', 'plain' ), true ) ? $incoming['popup_style'] : $defaults['popup_style'];
		$out['popup_title']      = sanitize_text_field( $incoming['popup_title'] ?? $defaults['popup_title'] );
		$out['popup_subtitle']   = sanitize_text_field( $incoming['popup_subtitle'] ?? $defaults['popup_subtitle'] );
		$out['greeting_message'] = sanitize_textarea_field( $incoming['greeting_message'] ?? $defaults['greeting_message'] );
		$out['popup_trigger']    = in_array( $incoming['popup_trigger'] ?? '', array( 'click', 'delay' ), true ) ? $incoming['popup_trigger'] : $defaults['popup_trigger'];
		$out['popup_delay']      = max( 0, min( 120, absint( $incoming['popup_delay'] ?? $defaults['popup_delay'] ) ) );

		// Business hours.
		$out['business_hours_enabled'] = ! empty( $incoming['business_hours_enabled'] );
		$out['business_hours']         = array();
		foreach ( $defaults['business_hours'] as $day => $default_day ) {
			$day_in                        = (array) ( $incoming['business_hours'][ $day ] ?? array() );
			$out['business_hours'][ $day ] = array(
				'enabled' => ! empty( $day_in['enabled'] ),
				'from'    => self::sanitize_time( $day_in['from'] ?? $default_day['from'], $default_day['from'] ),
				'to'      => self::sanitize_time( $day_in['to'] ?? $default_day['to'], $default_day['to'] ),
			);
		}
		$out['timezone']         = sanitize_text_field( $incoming['timezone'] ?? $defaults['timezone'] );
		$out['offline_behavior'] = in_array( $incoming['offline_behavior'] ?? '', array( 'hide', 'message' ), true ) ? $incoming['offline_behavior'] : $defaults['offline_behavior'];
		$out['offline_message']  = sanitize_textarea_field( $incoming['offline_message'] ?? $defaults['offline_message'] );

		// Visibility.
		$out['visibility_mode']  = in_array( $incoming['visibility_mode'] ?? '', array( 'all', 'include', 'exclude' ), true ) ? $incoming['visibility_mode'] : $defaults['visibility_mode'];
		$out['visibility_pages'] = array_map( 'absint', (array) ( $incoming['visibility_pages'] ?? array() ) );
		$out['device']           = in_array( $incoming['device'] ?? '', array( 'both', 'desktop', 'mobile' ), true ) ? $incoming['device'] : $defaults['device'];
		$out['user_visibility']  = in_array( $incoming['user_visibility'] ?? '', array( 'all', 'logged_in', 'logged_out' ), true ) ? $incoming['user_visibility'] : $defaults['user_visibility'];

		// Analytics - click_count is server-incremented only, never accepted from the client.
		$out['click_count'] = self::get_click_count();
		$out['ga_enabled']  = ! empty( $incoming['ga_enabled'] );

		// Advanced.
		$out['custom_css_class'] = sanitize_html_class( $incoming['custom_css_class'] ?? '' );

		return $out;
	}

	/**
	 * Validate a hex color, falling back to a default when invalid.
	 *
	 * @param string $color   Candidate color value.
	 * @param string $fallback Fallback hex color.
	 * @return string
	 */
	private static function sanitize_color( string $color, string $fallback ): string {
		$color = sanitize_text_field( $color );
		return preg_match( '/^#([A-Fa-f0-9]{3}|[A-Fa-f0-9]{6})$/', $color ) ? $color : $fallback;
	}

	/**
	 * Validate an HH:MM time string, falling back to a default when invalid.
	 *
	 * @param string $time     Candidate time value.
	 * @param string $fallback Fallback HH:MM value.
	 * @return string
	 */
	private static function sanitize_time( string $time, string $fallback ): string {
		return preg_match( '/^([01][0-9]|2[0-3]):[0-5][0-9]$/', $time ) ? $time : $fallback;
	}

	// ── Visibility rules ──────────────────────────────────────────────────────

	/**
	 * ID of the page or post being viewed, for the include/exclude list.
	 *
	 * The get_queried_object_id() function returns a term ID on category and tag archives,
	 * which can collide with the ID of an unrelated page, and 0 on the home
	 * page. The list holds page and post IDs, so only those are matched.
	 *
	 * @return int 0 when the current view is not a single page or post.
	 */
	private function get_current_page_id(): int {
		if ( is_singular() ) {
			return (int) get_queried_object_id();
		}

		if ( function_exists( 'is_shop' ) && is_shop() && function_exists( 'wc_get_page_id' ) ) {
			return (int) wc_get_page_id( 'shop' );
		}

		if ( is_front_page() ) {
			return (int) get_option( 'page_on_front' );
		}

		if ( is_home() ) {
			return (int) get_option( 'page_for_posts' );
		}

		return 0;
	}

	/**
	 * Current click count. Falls back to the value stored in the settings
	 * option by earlier versions until the first click is recorded.
	 *
	 * @return int
	 */
	private static function get_click_count(): int {
		$stored = get_option( self::CLICKS_OPTION_KEY, null );
		if ( null !== $stored ) {
			return absint( $stored );
		}

		$legacy = (array) get_option( self::OPTION_KEY, array() );

		return absint( $legacy['click_count'] ?? 0 );
	}

	/**
	 * Decide whether the widget should appear on the page currently being
	 * rendered. Runs on both wp_enqueue_scripts and wp_footer, so it must be
	 * cheap and side-effect free.
	 *
	 * @param array $settings Merged settings.
	 * @return bool
	 */
	private function passes_visibility( array $settings ): bool {
		if ( empty( $settings['enabled'] ) ) {
			return false;
		}

		// Device visibility - best-effort via User-Agent; a device-only CSS
		// class is also added so themes/CSS can hide it defensively too.
		if ( 'desktop' === $settings['device'] && wp_is_mobile() ) {
			return false;
		}
		if ( 'mobile' === $settings['device'] && ! wp_is_mobile() ) {
			return false;
		}

		// Logged-in / logged-out visibility.
		if ( 'logged_in' === $settings['user_visibility'] && ! is_user_logged_in() ) {
			return false;
		}
		if ( 'logged_out' === $settings['user_visibility'] && is_user_logged_in() ) {
			return false;
		}

		// Include / exclude by page.
		if ( 'all' !== $settings['visibility_mode'] ) {
			$current_id = $this->get_current_page_id();
			$in_list    = $current_id && in_array( $current_id, (array) $settings['visibility_pages'], true );

			if ( 'include' === $settings['visibility_mode'] && ! $in_list ) {
				return false;
			}
			if ( 'exclude' === $settings['visibility_mode'] && $in_list ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Work out whether "now" (in the configured timezone) falls inside the
	 * configured business hours for today.
	 *
	 * @param array $settings Merged settings.
	 * @return bool True when online, or when business hours aren't enabled.
	 */
	private function is_online( array $settings ): bool {
		if ( empty( $settings['business_hours_enabled'] ) ) {
			return true;
		}

		try {
			$tz  = new DateTimeZone( '' !== (string) $settings['timezone'] ? (string) $settings['timezone'] : 'UTC' );
			$now = new DateTime( 'now', $tz );
		} catch ( Exception $e ) {
			return true; // Bad timezone string - fail open rather than hide the widget.
		}

		$day_key = strtolower( $now->format( 'D' ) ); // Three-letter day key, e.g. mon.
		$today   = $settings['business_hours'][ $day_key ] ?? null;

		if ( empty( $today ) || empty( $today['enabled'] ) ) {
			return false;
		}

		$current = $now->format( 'H:i' );
		return $current >= $today['from'] && $current <= $today['to'];
	}

	// ── Assets ────────────────────────────────────────────────────────────────

	/**
	 * Enqueue the widget's own small CSS/JS pair - never the admin bundle.
	 */
	public function maybe_enqueue_assets(): void {
		$settings = self::get_settings();

		// Same checks as maybe_render(), so the assets never load on a page
		// where the widget itself is not printed.
		if ( ! $this->passes_visibility( $settings ) || empty( $settings['agents'] ) ) {
			return;
		}

		$is_online = $this->is_online( $settings );
		if ( ! $is_online && 'hide' === $settings['offline_behavior'] && ! empty( $settings['business_hours_enabled'] ) ) {
			return;
		}

		wp_enqueue_style(
			'capf-chat-widget',
			CAPF_PLUGIN_URL . 'assets/chat-widget/capf-chat-widget.css',
			array(),
			CAPF_VERSION
		);

		wp_enqueue_script(
			'capf-chat-widget',
			CAPF_PLUGIN_URL . 'assets/chat-widget/capf-chat-widget.js',
			array(),
			CAPF_VERSION,
			true
		);

		wp_localize_script(
			'capf-chat-widget',
			'capfChatWidget',
			array(
				'ajax_url'     => admin_url( 'admin-ajax.php' ),
				'popupTrigger' => $settings['popup_trigger'],
				'popupDelay'   => (int) $settings['popup_delay'],
				'popupEnabled' => ! empty( $settings['popup_enabled'] ),
				'gaEnabled'    => ! empty( $settings['ga_enabled'] ),
				'agentCount'   => count( $settings['agents'] ),
			)
		);
	}

	// ── Render ────────────────────────────────────────────────────────────────

	/**
	 * Echo the widget markup in the footer, if it should appear here.
	 */
	public function maybe_render(): void {
		$settings = self::get_settings();

		if ( ! $this->passes_visibility( $settings ) ) {
			return;
		}

		if ( empty( $settings['agents'] ) ) {
			return; // Nothing to link to - no point rendering an empty button.
		}

		$is_online = $this->is_online( $settings );
		if ( ! $is_online && 'hide' === $settings['offline_behavior'] && ! empty( $settings['business_hours_enabled'] ) ) {
			return;
		}

		$size_px = array(
			'small'  => 48,
			'medium' => 60,
			'large'  => 72,
		)[ $settings['button_size'] ] ?? 60;
		$radius  = 'circle' === $settings['shape'] ? '50%' : '16px';
		$side    = 'left' === $settings['position'] ? 'left' : 'right';

		$wrapper_style = sprintf(
			'--capf-cw-size:%dpx;--capf-cw-radius:%s;--capf-cw-bg:%s;--capf-cw-fg:%s;--capf-cw-%s:%dpx;--capf-cw-bottom:%dpx;',
			$size_px,
			esc_attr( $radius ),
			esc_attr( $settings['button_color'] ),
			esc_attr( $settings['icon_color'] ),
			esc_attr( $side ),
			absint( $settings['offset_x'] ),
			absint( $settings['offset_y'] )
		);

		$classes = array( 'capf-chat-widget', 'capf-cw-' . $side, 'capf-cw-anim-' . $settings['animation'], 'capf-cw-style-' . $settings['widget_style'] );
		if ( ! empty( $settings['custom_css_class'] ) ) {
			$classes[] = $settings['custom_css_class'];
		}
		if ( ! $is_online ) {
			$classes[] = 'capf-cw-offline';
		}
		// The server-side device check cannot help on a page served from a
		// full-page cache, so the CSS hides the widget by screen width too.
		if ( 'both' !== $settings['device'] ) {
			$classes[] = 'capf-cw-device-' . $settings['device'];
		}

		?>
		<div class="<?php echo esc_attr( implode( ' ', $classes ) ); ?>" style="<?php echo esc_attr( $wrapper_style ); ?>" data-online="<?php echo $is_online ? '1' : '0'; ?>">

			<?php if ( ! empty( $settings['popup_enabled'] ) ) : ?>
			<div id="capf-cw-popup" class="capf-cw-popup capf-cw-popup-style-<?php echo esc_attr( $settings['popup_style'] ); ?>" role="dialog" aria-label="<?php echo esc_attr( $settings['popup_title'] ); ?>" hidden>
				<button type="button" class="capf-cw-popup-close" aria-label="<?php esc_attr_e( 'Close', 'captain-funnel' ); ?>">&times;</button>

				<?php
				if ( 'message-card' === $settings['widget_style'] ) :
					$primary_agent = $settings['agents'][0] ?? array();
					$mc_message    = $is_online ? $settings['greeting_message'] : $settings['offline_message'];
					?>
					<div class="capf-cw-mc-header">
						<div class="capf-cw-mc-avatar-wrap">
							<?php if ( ! empty( $primary_agent['photo'] ) ) : ?>
								<img src="<?php echo esc_url( $primary_agent['photo'] ); ?>" alt="" class="capf-cw-mc-avatar" />
							<?php else : ?>
								<span class="capf-cw-mc-avatar capf-cw-mc-avatar-fallback"><?php echo esc_html( '' !== (string) ( $primary_agent['name'] ?? '' ) ? mb_substr( $primary_agent['name'], 0, 1 ) : '?' ); ?></span>
							<?php endif; ?>
							<span class="capf-cw-mc-status-dot" data-online="<?php echo $is_online ? '1' : '0'; ?>"></span>
						</div>
						<div class="capf-cw-mc-header-text">
							<strong class="capf-cw-mc-name"><?php echo esc_html( '' !== (string) ( $primary_agent['name'] ?? '' ) ? $primary_agent['name'] : $settings['popup_title'] ); ?></strong>
							<span class="capf-cw-mc-status-text"><?php echo $is_online ? esc_html__( 'Online', 'captain-funnel' ) : esc_html__( 'Offline', 'captain-funnel' ); ?></span>
						</div>
					</div>

					<?php if ( $is_online || 'message' === $settings['offline_behavior'] ) : ?>
					<div class="capf-cw-mc-body">
						<span class="capf-cw-mc-time" data-capf-mc-time></span>
						<?php if ( $mc_message ) : ?>
						<div class="capf-cw-mc-bubble">
							<?php echo nl2br( esc_html( $mc_message ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- nl2br() output of an already-escaped string. ?>
						</div>
						<?php endif; ?>

						<?php
						foreach ( $settings['agents'] as $index => $agent ) :
							$wa_link   = sprintf(
								'https://wa.me/%s?text=%s',
								rawurlencode( $agent['phone'] ),
								rawurlencode( $settings['greeting_message'] )
							);
							$cta_label = '' !== $agent['name'] ? sprintf( /* translators: %s: agent name. */ __( 'Chat with %s', 'captain-funnel' ), $agent['name'] ) : __( 'Chat on WhatsApp', 'captain-funnel' );
							?>
							<a href="<?php echo esc_url( $wa_link ); ?>" target="_blank" rel="noopener noreferrer" class="capf-cw-mc-cta" data-agent-index="<?php echo esc_attr( $index ); ?>">
								<?php echo self::icon_svg( 'whatsapp' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed, hardcoded SVG markup, not user input. ?>
								<span><?php echo esc_html( $cta_label ); ?></span>
							</a>
						<?php endforeach; ?>
					</div>
					<?php endif; ?>

				<?php else : ?>

				<div class="capf-cw-popup-header">
					<?php if ( 'team-card' === $settings['widget_style'] && ! empty( $settings['agents'] ) ) : ?>
					<div class="capf-cw-header-avatars" aria-hidden="true">
						<?php foreach ( array_slice( $settings['agents'], 0, 3 ) as $agent ) : ?>
							<?php if ( ! empty( $agent['photo'] ) ) : ?>
								<img src="<?php echo esc_url( $agent['photo'] ); ?>" alt="" class="capf-cw-header-avatar" />
							<?php else : ?>
								<span class="capf-cw-header-avatar capf-cw-header-avatar-fallback"><?php echo esc_html( '' !== $agent['name'] ? mb_substr( $agent['name'], 0, 1 ) : '?' ); ?></span>
							<?php endif; ?>
						<?php endforeach; ?>
					</div>
					<?php endif; ?>
					<strong class="capf-cw-popup-title"><?php echo esc_html( $settings['popup_title'] ); ?></strong>
					<span class="capf-cw-popup-subtitle"><?php echo esc_html( $is_online ? $settings['popup_subtitle'] : $settings['offline_message'] ); ?></span>
				</div>

					<?php if ( $is_online || 'message' === $settings['offline_behavior'] ) : ?>
				<div class="capf-cw-agents">
						<?php
						foreach ( $settings['agents'] as $index => $agent ) :
							$wa_link = sprintf(
								'https://wa.me/%s?text=%s',
								rawurlencode( $agent['phone'] ),
								rawurlencode( $settings['greeting_message'] )
							);
							?>
						<a href="<?php echo esc_url( $wa_link ); ?>" target="_blank" rel="noopener noreferrer" class="capf-cw-agent" data-agent-index="<?php echo esc_attr( $index ); ?>">
							<?php if ( ! empty( $agent['photo'] ) ) : ?>
								<img src="<?php echo esc_url( $agent['photo'] ); ?>" alt="" class="capf-cw-agent-photo" />
							<?php else : ?>
								<span class="capf-cw-agent-photo capf-cw-agent-photo-fallback"><?php echo esc_html( '' !== $agent['name'] ? mb_substr( $agent['name'], 0, 1 ) : '?' ); ?></span>
							<?php endif; ?>
							<span class="capf-cw-agent-info">
								<span class="capf-cw-agent-name"><?php echo esc_html( '' !== $agent['name'] ? $agent['name'] : __( 'Chat on WhatsApp', 'captain-funnel' ) ); ?></span>
								<?php if ( ! empty( $agent['department'] ) ) : ?>
									<span class="capf-cw-agent-dept"><?php echo esc_html( $agent['department'] ); ?></span>
								<?php endif; ?>
							</span>
						</a>
						<?php endforeach; ?>
				</div>
				<?php endif; ?>

				<?php endif; // End of the message-card layout. ?>
			</div>
			<?php endif; ?>

			<button type="button" class="capf-cw-button" aria-label="<?php esc_attr_e( 'Chat on WhatsApp', 'captain-funnel' ); ?>"
				<?php if ( ! empty( $settings['popup_enabled'] ) ) : ?>
					aria-controls="capf-cw-popup" aria-expanded="false"
				<?php endif; ?>
				<?php if ( empty( $settings['popup_enabled'] ) && ! empty( $settings['agents'][0]['phone'] ) ) : ?>
					data-direct-link="<?php echo esc_url( sprintf( 'https://wa.me/%s?text=%s', rawurlencode( $settings['agents'][0]['phone'] ), rawurlencode( $settings['greeting_message'] ) ) ); ?>"
				<?php endif; ?>
			>
				<?php if ( 'custom' === $settings['icon_style'] && ! empty( $settings['custom_icon'] ) ) : ?>
					<img src="<?php echo esc_url( $settings['custom_icon'] ); ?>" alt="" class="capf-cw-icon" />
				<?php else : ?>
					<?php echo self::icon_svg( $settings['icon_style'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed, hardcoded SVG markup, not user input. ?>
				<?php endif; ?>
			</button>
		</div>
		<?php
	}

	/**
	 * Return the inline SVG markup for a built-in launcher icon preset.
	 *
	 * @param string $style One of 'whatsapp', 'bubble-outline', 'bubble-filled', 'chat-dots'.
	 * @return string SVG markup, safe to echo directly (no user input involved).
	 */
	private static function icon_svg( string $style ): string {
		$common = 'viewBox="0 0 32 32" class="capf-cw-icon" aria-hidden="true"';

		switch ( $style ) {
			case 'bubble-outline':
				return '<svg ' . $common . '><path fill="none" stroke="currentColor" stroke-width="2.2" d="M16 5C9.4 5 4 9.7 4 15.5c0 3.1 1.6 5.9 4.1 7.8L7 27l4.6-2c1.4.4 2.9.6 4.4.6 6.6 0 12-4.7 12-10.6C28 9.7 22.6 5 16 5z"/></svg>';

			case 'bubble-filled':
				return '<svg ' . $common . '><path fill="currentColor" d="M16 5C9.4 5 4 9.7 4 15.5c0 3.1 1.6 5.9 4.1 7.8L7 27l4.6-2c1.4.4 2.9.6 4.4.6 6.6 0 12-4.7 12-10.6C28 9.7 22.6 5 16 5z"/></svg>';

			case 'chat-dots':
				return '<svg ' . $common . '><path fill="currentColor" d="M16 5C9.4 5 4 9.7 4 15.5c0 3.1 1.6 5.9 4.1 7.8L7 27l4.6-2c1.4.4 2.9.6 4.4.6 6.6 0 12-4.7 12-10.6C28 9.7 22.6 5 16 5z"/><circle cx="11" cy="15.5" r="1.6" fill="#fff"/><circle cx="16" cy="15.5" r="1.6" fill="#fff"/><circle cx="21" cy="15.5" r="1.6" fill="#fff"/></svg>';

			case 'whatsapp':
			default:
				return '<svg ' . $common . '><path fill="currentColor" d="M16.001 3C9.373 3 4 8.373 4 15c0 2.386.696 4.607 1.897 6.48L4 29l7.72-1.867A11.94 11.94 0 0 0 16.001 27C22.628 27 28 21.627 28 15S22.628 3 16.001 3zm6.505 16.646c-.276.775-1.365 1.42-2.235 1.607-.594.126-1.37.226-3.98-.855-3.338-1.382-5.487-4.77-5.654-4.992-.16-.221-1.35-1.796-1.35-3.427 0-1.63.85-2.43 1.153-2.762.267-.293.582-.366.776-.366.194 0 .388.002.558.01.18.008.42-.068.658.502.267.633.907 2.198.986 2.36.08.16.132.35.026.567-.1.221-.16.358-.318.55-.16.19-.334.427-.478.573-.16.16-.328.335-.14.66.186.322.83 1.372 1.783 2.222 1.225 1.093 2.257 1.43 2.58 1.59.322.16.51.135.7-.083.19-.22.813-.947 1.03-1.273.213-.325.43-.27.72-.16.293.107 1.86.878 2.18 1.037.32.16.532.24.61.372.08.13.08.76-.194 1.535z"/></svg>';
		}
	}

	// ── Click tracking ────────────────────────────────────────────────────────

	/**
	 * Record a click on the widget - a simple, no-PII counter used for the
	 * "clicks" number shown in the admin UI. Runs for logged-out visitors too.
	 */
	public function ajax_track_click(): void {
		$settings = self::get_settings();
		if ( empty( $settings['enabled'] ) ) {
			wp_send_json_error( array( 'message' => 'Widget is disabled.' ), 400 );
			return;
		}

		// Global safety ceiling to prevent options table bloat from distributed bot attacks (max 120/min).
		$global_key   = 'capf_cw_global_rate';
		$global_count = (int) get_transient( $global_key );
		if ( $global_count >= 120 ) {
			wp_send_json_error( array( 'message' => 'Rate limit exceeded.' ), 429 );
			return;
		}
		set_transient( $global_key, $global_count + 1, MINUTE_IN_SECONDS );

		$ip      = sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1' ) );
		$ip_hash = md5( $ip );
		$limit   = 'capf_cw_click_' . $ip_hash;

		if ( false === get_transient( $limit ) ) {
			set_transient( $limit, 1, 10 );

			// A separate non-autoloaded option, not the settings array.
			update_option( self::CLICKS_OPTION_KEY, self::get_click_count() + 1, false );
		}

		wp_send_json_success( array( 'click_count' => self::get_click_count() ) );
	}
}
