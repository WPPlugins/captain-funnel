<?php
/**
 * Cross-Promotion Admin Notice for Captain Media Shield.
 *
 * Designed with ecosystem-wide conflict prevention:
 * 1. Runtime Singleton Guard (CAPTAIN_PROMO_MEDIA_SHIELD_RENDERED constant) prevents
 *    multiple Captain plugins from rendering duplicate notices on the same page.
 * 2. Shared Global User Meta (captain_promo_media_shield_dismissed) ensures dismissing
 *    once in ANY Captain plugin dismisses it everywhere.
 * 3. Smart Active Check: Suppresses notice completely if Captain Media Shield is active.
 *
 * @package    captain-funnel
 * @subpackage captain-funnel
 * @since      1.4.3
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Capf_Media_Shield_Notice' ) ) {

	/**
	 * Class Capf_Media_Shield_Notice
	 */
	class Capf_Media_Shield_Notice {

		/**
		 * Target plugin file relative to WP_PLUGIN_DIR.
		 */
		const TARGET_PLUGIN_FILE = 'captain-media-shield/captain-media-shield.php';

		/**
		 * Target plugin slug on WordPress.org.
		 */
		const TARGET_PLUGIN_SLUG = 'captain-media-shield';

		/**
		 * Shared dismissal user-meta key (ecosystem-wide).
		 */
		const DISMISS_META_KEY = 'captain_promo_media_shield_dismissed';

		/**
		 * Constructor.
		 */
		public function __construct() {
			add_action( 'admin_notices', array( $this, 'display_notice' ) );
			add_action( 'wp_ajax_captain_dismiss_media_shield_promo', array( $this, 'ajax_dismiss' ) );
		}

		/**
		 * Check whether the notice should be displayed on the current screen.
		 *
		 * @return bool
		 */
		private function should_display() {
			// Only for admins who can install/activate plugins.
			if ( ! is_admin() || ! current_user_can( 'install_plugins' ) ) {
				return false;
			}

			// 1. Runtime Singleton: Prevent multiple notices if another Captain plugin already rendered it.
			if ( defined( 'CAPTAIN_PROMO_MEDIA_SHIELD_RENDERED' ) ) {
				return false;
			}

			// 2. Global Dismissal: If dismissed anywhere in the ecosystem, never show again.
			if ( get_user_meta( get_current_user_id(), self::DISMISS_META_KEY, true ) ) {
				return false;
			}

			// 3. Active Check: If Captain Media Shield is already active, suppress the notice.
			if ( ! function_exists( 'is_plugin_active' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			if ( is_plugin_active( self::TARGET_PLUGIN_FILE ) ) {
				return false;
			}

			// 4. Targeted Screens: Media Library (upload.php), Add New Media (media-new.php),
			// Plugins (plugins.php), Dashboard (index.php), or Captain plugin admin pages.
			global $pagenow;
			$allowed_pages = array( 'upload.php', 'media-new.php', 'plugins.php', 'index.php' );
			if ( isset( $pagenow ) && in_array( $pagenow, $allowed_pages, true ) ) {
				return true;
			}

			$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
			if ( $screen ) {
				$allowed_base_screens = array( 'upload', 'media-new', 'media', 'plugins', 'dashboard' );
				if ( in_array( $screen->base, $allowed_base_screens, true ) || in_array( $screen->id, $allowed_base_screens, true ) ) {
					return true;
				}
			}

			$is_captain_page = isset( $_GET['page'] ) && strpos( sanitize_text_field( wp_unslash( $_GET['page'] ) ), 'captain-' ) === 0;

			return $is_captain_page;
		}

		/**
		 * Render the promotional admin notice.
		 */
		public function display_notice() {
			if ( ! $this->should_display() ) {
				return;
			}

			// Mark as rendered for this HTTP request so no other Captain plugin duplicates it.
			define( 'CAPTAIN_PROMO_MEDIA_SHIELD_RENDERED', true );

			$is_installed = file_exists( WP_PLUGIN_DIR . '/' . self::TARGET_PLUGIN_FILE );

			if ( $is_installed ) {
				$action_url   = wp_nonce_url( admin_url( 'plugins.php?action=activate&plugin=' . self::TARGET_PLUGIN_FILE ), 'activate-plugin_' . self::TARGET_PLUGIN_FILE );
				$action_label = __( 'Activate Captain Media Shield', 'captain-funnel' );
			} else {
				$action_url   = wp_nonce_url( self_admin_url( 'update.php?action=install-plugin&plugin=' . self::TARGET_PLUGIN_SLUG ), 'install-plugin_' . self::TARGET_PLUGIN_SLUG );
				$action_label = __( 'Install & Activate Free', 'captain-funnel' );
			}

			$dismiss_nonce = wp_create_nonce( 'captain_promo_media_shield_nonce' );
			?>
			<div class="notice captain-promo-media-shield-notice" data-nonce="<?php echo esc_attr( $dismiss_nonce ); ?>">
				<div class="captain-promo-inner">
					<div class="captain-promo-icon-col">
						<div class="captain-promo-icon-badge">
							<svg width="22" height="22" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
								<path d="M12 2L3 6V12C3 17.5 6.8 22.5 12 24C17.2 22.5 21 17.5 21 12V6L12 2Z" fill="white" fill-opacity="0.25"/>
								<path d="M12 4L5 7.5V12C5 16.3 8 20.2 12 21.5C16 20.2 19 16.3 19 12V7.5L12 4Z" fill="white"/>
								<path d="M10.5 14.8L7.7 12L6.6 13.1L10.5 17L17.5 10L16.4 8.9L10.5 14.8Z" fill="#2563EB"/>
							</svg>
						</div>
					</div>
					<div class="captain-promo-body">
						<h3 class="captain-promo-title">
							<?php esc_html_e( 'Speed Up Your Website with Next Generation WebP Images & Video Optimization', 'captain-funnel' ); ?>
						</h3>
						<p class="captain-promo-desc">
							<?php esc_html_e( 'Automatically convert your uploaded media to next generation WebP & AVIF formats, compress images & videos, and save up to 80% server storage with Captain Media Shield - 100% Free.', 'captain-funnel' ); ?>
						</p>
						<div class="captain-promo-actions">
							<a href="<?php echo esc_url( $action_url ); ?>" class="captain-promo-btn captain-promo-btn-primary">
								<?php echo esc_html( $action_label ); ?>
							</a>
							<button type="button" class="captain-promo-btn captain-promo-btn-secondary captain-promo-dismiss-trigger">
								<?php esc_html_e( 'No thanks', 'captain-funnel' ); ?>
							</button>
						</div>
					</div>
					<button type="button" class="captain-promo-close-btn captain-promo-dismiss-trigger" aria-label="<?php esc_attr_e( 'Dismiss this notice', 'captain-funnel' ); ?>" title="<?php esc_attr_e( 'Dismiss', 'captain-funnel' ); ?>">
						<svg width="13" height="13" viewBox="0 0 14 14" fill="none" xmlns="http://www.w3.org/2000/svg">
							<path d="M1.5 1.5L12.5 12.5M12.5 1.5L1.5 12.5" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/>
						</svg>
					</button>
				</div>

				<style>
					.notice.captain-promo-media-shield-notice {
						background: #ffffff !important;
						border: 1px solid #c3c4c7 !important;
						border-left: 4px solid #2563eb !important;
						box-shadow: 0 1px 1px rgba(0, 0, 0, 0.04) !important;
						margin: 15px 0 !important;
						padding: 16px 20px !important;
						position: relative !important;
						box-sizing: border-box !important;
					}
					.captain-promo-inner {
						display: flex;
						align-items: flex-start;
						gap: 16px;
						position: relative;
						box-sizing: border-box;
					}
					.captain-promo-icon-col {
						flex-shrink: 0;
						padding-top: 1px;
					}
					.captain-promo-icon-badge {
						width: 40px;
						height: 40px;
						border-radius: 8px;
						background: #2563eb;
						display: flex;
						align-items: center;
						justify-content: center;
						box-shadow: 0 2px 8px rgba(37, 99, 235, 0.28);
					}
					.captain-promo-body {
						flex: 1;
						min-width: 0;
						padding-right: 32px;
					}
					.captain-promo-title {
						margin: 0 0 5px 0 !important;
						padding: 0 !important;
						font-size: 14.5px !important;
						font-weight: 700 !important;
						color: #1e293b !important;
						line-height: 1.35 !important;
						letter-spacing: -0.01em !important;
					}
					.captain-promo-desc {
						margin: 0 0 14px 0 !important;
						padding: 0 !important;
						font-size: 13px !important;
						color: #50575e !important;
						line-height: 1.5 !important;
					}
					.captain-promo-actions {
						display: flex;
						align-items: center;
						gap: 10px;
						flex-wrap: wrap;
					}
					.notice.captain-promo-media-shield-notice .captain-promo-btn {
						display: inline-flex !important;
						align-items: center !important;
						justify-content: center !important;
						padding: 6px 16px !important;
						font-size: 13px !important;
						font-weight: 600 !important;
						line-height: 1.4 !important;
						border-radius: 3px !important;
						text-decoration: none !important;
						cursor: pointer !important;
						transition: all 0.15s ease !important;
						box-sizing: border-box !important;
						box-shadow: none !important;
						outline: none !important;
					}
					.notice.captain-promo-media-shield-notice a.captain-promo-btn,
					.notice.captain-promo-media-shield-notice a.captain-promo-btn:hover,
					.notice.captain-promo-media-shield-notice a.captain-promo-btn:focus,
					.notice.captain-promo-media-shield-notice a.captain-promo-btn:active {
						text-decoration: none !important;
					}
					.notice.captain-promo-media-shield-notice .captain-promo-btn-primary {
						background: #2563eb !important;
						color: #ffffff !important;
						border: 1px solid #2563eb !important;
					}
					.notice.captain-promo-media-shield-notice .captain-promo-btn-primary:hover,
					.notice.captain-promo-media-shield-notice .captain-promo-btn-primary:focus {
						background: #1d4ed8 !important;
						border-color: #1d4ed8 !important;
						color: #ffffff !important;
						text-decoration: none !important;
					}
					.notice.captain-promo-media-shield-notice .captain-promo-btn-secondary {
						background: #ffffff !important;
						color: #2563eb !important;
						border: 1px solid #2563eb !important;
					}
					.notice.captain-promo-media-shield-notice .captain-promo-btn-secondary:hover,
					.notice.captain-promo-media-shield-notice .captain-promo-btn-secondary:focus {
						background: #eff6ff !important;
						color: #1d4ed8 !important;
						border-color: #1d4ed8 !important;
						text-decoration: none !important;
					}
					.captain-promo-close-btn {
						position: absolute;
						top: 0;
						right: 0;
						background: transparent;
						border: none;
						padding: 6px;
						cursor: pointer;
						color: #787c82;
						display: inline-flex;
						align-items: center;
						justify-content: center;
						line-height: 1;
						border-radius: 3px;
						transition: color 0.15s ease, background-color 0.15s ease;
					}
					.captain-promo-close-btn:hover,
					.captain-promo-close-btn:focus {
						color: #1e293b;
						background-color: #f0f0f1;
						outline: none;
					}
					.captain-promo-close-btn svg {
						display: block;
						width: 13px;
						height: 13px;
					}
					@media (max-width: 600px) {
						.captain-promo-inner {
							flex-direction: column;
						}
						.captain-promo-body {
							padding-right: 0;
						}
						.captain-promo-close-btn {
							top: -6px;
							right: -6px;
						}
					}
				</style>

				<script>
					(function() {
						function initCaptainPromo() {
							var notice = document.querySelector('.captain-promo-media-shield-notice');
							if (!notice) return;

							function dismissNotice(e) {
								if (e) {
									e.preventDefault();
									e.stopPropagation();
								}
								var nonce = notice.getAttribute('data-nonce');
								
								notice.style.transition = 'opacity 0.2s ease, margin 0.25s ease, padding 0.25s ease, max-height 0.25s ease';
								notice.style.opacity = '0';
								setTimeout(function() {
									if (notice.parentNode) {
										notice.parentNode.removeChild(notice);
									}
								}, 220);

								var data = new FormData();
								data.append('action', 'captain_dismiss_media_shield_promo');
								data.append('nonce', nonce);

								fetch(ajaxurl, {
									method: 'POST',
									body: data
								}).catch(function(err) {
									console.error('Dismiss error:', err);
								});
							}

							var triggers = notice.querySelectorAll('.captain-promo-dismiss-trigger');
							for (var i = 0; i < triggers.length; i++) {
								triggers[i].addEventListener('click', dismissNotice);
							}
						}

						if (document.readyState === 'loading') {
							document.addEventListener('DOMContentLoaded', initCaptainPromo);
						} else {
							initCaptainPromo();
						}
					})();
				</script>
			</div>
			<?php
		}

		/**
		 * AJAX handler for dismissing the notice ecosystem-wide.
		 */
		public function ajax_dismiss() {
			check_ajax_referer( 'captain_promo_media_shield_nonce', 'nonce' );

			if ( ! current_user_can( 'install_plugins' ) ) {
				wp_send_json_error( array( 'message' => 'Unauthorized' ), 403 );
			}

			// Store globally for this user - all Captain plugins check this same key.
			update_user_meta( get_current_user_id(), self::DISMISS_META_KEY, 1 );

			wp_send_json_success( array( 'dismissed' => true ) );
		}
	}

	// Instantiate the notice handler.
	new Capf_Media_Shield_Notice();
}
