<?php
/**
 * In-app rating prompt for Captain Funnel.
 *
 * Schedule: first shown 1 hour after the plugin is installed. After the user
 * closes it with "Maybe Later": again after 1 day, then 7 days, then every 30
 * days. "Don't show again" and a submitted rating stop it for good.
 *
 * @package    captain-funnel
 * @subpackage captain-funnel/includes/admin
 * @since      1.3.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'CAPF_Rating_Prompt' ) ) {

	/**
	 * Class CAPF_Rating_Prompt
	 */
	class CAPF_Rating_Prompt {

		/**
		 * Singleton instance.
		 *
		 * @var CAPF_Rating_Prompt
		 */
		private static $instance = null;

		/**
		 * Initiator.
		 *
		 * @return CAPF_Rating_Prompt
		 */
		public static function get_instance() {
			if ( null === self::$instance ) {
				self::$instance = new self();
			}
			return self::$instance;
		}

		/**
		 * Constructor.
		 */
		public function __construct() {
			add_action( 'admin_init', array( $this, 'check_install_time' ) );
			add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
			add_action( 'admin_footer', array( $this, 'render_card' ) );
		}

		/**
		 * Ensure installation timestamp is tracked.
		 *
		 * @return void
		 */
		public function check_install_time() {
			if ( isset( $_GET['capf_reset_rating'] ) && current_user_can( 'manage_options' ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				delete_option( 'capf_rating_submitted' );
				delete_option( 'capf_rating_dismissed_never' );
				delete_option( 'capf_rating_dismissed_later' );
				delete_option( 'capf_rating_dismiss_count' );
				delete_option( 'capf_rating_dismissed_version' );
				update_option( 'capf_install_time', time() - ( HOUR_IN_SECONDS + 120 ) );
			}

			$install_time = get_option( 'capf_install_time' );
			if ( ! $install_time ) {
				add_option( 'capf_install_time', time() );
			}
		}

		/**
		 * Check whether the current admin screen belongs to this plugin.
		 *
		 * @return bool
		 */
		private function is_plugin_screen() {
			$page = isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( 0 === strpos( $page, 'capf' ) || false !== strpos( $page, 'captain-funnel' ) ) {
				return true;
			}

			$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
			if ( $screen && ( false !== strpos( $screen->id, 'capf' ) || false !== strpos( $screen->id, 'captain-funnel' ) ) ) {
				return true;
			}

			return false;
		}

		/**
		 * Check whether the rating card should be displayed.
		 *
		 * @return bool
		 */
		public function should_display() {
			if ( ! is_user_logged_in() || ! current_user_can( 'manage_options' ) ) {
				return false;
			}

			if ( isset( $_GET['capf_preview_rating'] ) && current_user_can( 'manage_options' ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				return true;
			}

			// Only show on this plugin's own dashboard / admin screens
			if ( ! $this->is_plugin_screen() ) {
				return false;
			}

			$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
			if ( $screen && ( $screen->is_block_editor() || 'customize' === $screen->base ) ) {
				return false;
			}

			if ( get_option( 'capf_rating_submitted' ) ) {
				return false;
			}

			if ( get_option( 'capf_rating_dismissed_never' ) ) {
				return false;
			}

			$install_time = get_option( 'capf_install_time' );
			if ( ! $install_time ) {
				add_option( 'capf_install_time', time() );
				return false;
			}

			// Schedule progression:
			// 1) Show 1 hour after plugin installation
			if ( ( time() - $install_time ) < HOUR_IN_SECONDS ) {
				return false;
			}

			// 2) If closed/dismissed earlier, follow graduated intervals:
			//    - 1st dismissal: 24 hours
			//    - 2nd dismissal: 1 week (7 days)
			//    - 3rd+ dismissal: every month (30 days)
			$dismissed_later = (int) get_option( 'capf_rating_dismissed_later' );
			if ( $dismissed_later ) {
				$dismiss_count = (int) get_option( 'capf_rating_dismiss_count', 1 );

				if ( 1 === $dismiss_count ) {
					$cooldown = DAY_IN_SECONDS;
				} elseif ( 2 === $dismiss_count ) {
					$cooldown = 7 * DAY_IN_SECONDS;
				} else {
					$cooldown = 30 * DAY_IN_SECONDS;
				}

				if ( ( time() - $dismissed_later ) < $cooldown ) {
					return false;
				}
			}

			return true;
		}

		/**
		 * Enqueue styles and scripts.
		 *
		 * @return void
		 */
		public function enqueue_assets() {
			if ( ! $this->should_display() ) {
				return;
			}

			$ver = ( defined( 'WP_DEBUG' ) && WP_DEBUG ) ? time() : CAPF_VERSION;

			wp_enqueue_style(
				'capf-rating-prompt',
				CAPF_PLUGIN_URL . 'assets/css/rating-prompt.css',
				array(),
				$ver
			);

			wp_enqueue_script(
				'capf-rating-prompt',
				CAPF_PLUGIN_URL . 'assets/js/rating-prompt.js',
				array( 'jquery' ),
				$ver,
				true
			);

			wp_localize_script(
				'capf-rating-prompt',
				'capfRatingData',
				array(
					'ajax_url'  => admin_url( 'admin-ajax.php' ),
					'nonce'     => wp_create_nonce( 'capf_rating_nonce' ),
					'wporg_url' => 'https://wordpress.org/support/plugin/captain-funnel/reviews/#new-post',
				)
			);
		}

		/**
		 * Render card.
		 *
		 * @return void
		 */
		public function render_card() {
			if ( ! $this->should_display() ) {
				return;
			}

			$current_user = wp_get_current_user();
			$user_email   = ( $current_user && ! empty( $current_user->user_email ) ) ? $current_user->user_email : get_option( 'admin_email' );
			?>
			<div id="capf-rating-card" class="capf-rating-card" role="dialog" aria-labelledby="capf-rate-title" aria-modal="false">
				<button type="button" class="capf-rating-close" id="capf-rate-close" title="<?php esc_attr_e( 'Close', 'captain-funnel' ); ?>" aria-label="<?php esc_attr_e( 'Close', 'captain-funnel' ); ?>">&times;</button>

				<div class="capf-rating-body">
					<!-- Step 1: Initial Question & 1-5 Rating -->
					<div class="capf-rating-step capf-rating-step--ask" id="capf-step-ask">
						<div class="capf-rating-header">
							<span class="capf-rating-badge"><?php esc_html_e( 'Feedback', 'captain-funnel' ); ?></span>
							<h4 class="capf-rating-title" id="capf-rate-title">
								<?php
								/* translators: %s: Plugin name */
								printf( esc_html__( 'How is your experience with %s?', 'captain-funnel' ), '<strong>Captain Funnel</strong>' );
								?>
							</h4>
							<p class="capf-rating-sub">
								<?php esc_html_e( 'Your feedback helps us improve Captain Funnel.', 'captain-funnel' ); ?>
							</p>
						</div>

						<div class="capf-rating-scale" role="radiogroup" aria-label="<?php esc_attr_e( 'Rate 1 to 5', 'captain-funnel' ); ?>">
							<?php for ( $i = 1; $i <= 5; $i++ ) : ?>
								<button type="button" class="capf-scale-btn" data-rating="<?php echo esc_attr( $i ); ?>" title="<?php echo esc_attr( sprintf( __( 'Rate %d of 5', 'captain-funnel' ), $i ) ); ?>">
									<span class="capf-scale-num"><?php echo esc_html( $i ); ?></span>
									<span class="capf-scale-star">★</span>
								</button>
							<?php endfor; ?>
						</div>

						<label class="capf-rating-consent" for="capf-consent-checkbox">
							<input type="checkbox" id="capf-consent-checkbox" />
							<span class="capf-consent-text">
								<?php
								/* translators: %s: user email */
								printf( esc_html__( 'Allow sharing my email (%s) and site URL so you can follow up on this feedback.', 'captain-funnel' ), esc_html( $user_email ) );
								?>
							</span>
						</label>

						<div class="capf-rating-footer">
							<button type="button" class="capf-action-link capf-action-later" id="capf-action-later">
								<?php esc_html_e( 'Maybe Later', 'captain-funnel' ); ?>
							</button>
							<button type="button" class="capf-action-link capf-action-never" id="capf-action-never">
								<?php esc_html_e( "Don't show again", 'captain-funnel' ); ?>
							</button>
						</div>
					</div>

					<!-- Step 2: High Rating (4 or 5) -->
					<div class="capf-rating-step capf-rating-step--high" id="capf-step-high" style="display:none;">
						<div class="capf-rating-header">
							<span class="capf-rating-badge capf-badge-success"><?php esc_html_e( 'Thank you', 'captain-funnel' ); ?></span>
							<h4 class="capf-rating-title">
								<?php esc_html_e( 'Would you mind helping us with a review?', 'captain-funnel' ); ?>
							</h4>
							<p class="capf-rating-sub">
								<?php esc_html_e( 'A review on WordPress.org helps other people find Captain Funnel.', 'captain-funnel' ); ?>
							</p>
						</div>

						<div class="capf-step-actions">
							<a href="https://wordpress.org/support/plugin/captain-funnel/reviews/#new-post" target="_blank" rel="noopener noreferrer" class="capf-btn-primary" id="capf-btn-wporg">
								<?php esc_html_e( 'Leave a 5-Star Review', 'captain-funnel' ); ?>
							</a>
							<button type="button" class="capf-btn-secondary" id="capf-btn-high-done">
								<?php esc_html_e( "I've already done it / Done", 'captain-funnel' ); ?>
							</button>
						</div>
					</div>

					<!-- Step 3: Low Rating (1, 2, or 3) -->
					<div class="capf-rating-step capf-rating-step--low" id="capf-step-low" style="display:none;">
						<div class="capf-rating-header">
							<span class="capf-rating-badge capf-badge-muted"><?php esc_html_e( 'We appreciate it', 'captain-funnel' ); ?></span>
							<h4 class="capf-rating-title">
								<?php esc_html_e( 'How can we make it better?', 'captain-funnel' ); ?>
							</h4>
							<p class="capf-rating-sub">
								<?php esc_html_e( 'Tell us what was missing or what we should improve.', 'captain-funnel' ); ?>
							</p>
						</div>

						<textarea class="capf-rating-textarea" id="capf-feedback-text" rows="3" placeholder="<?php esc_attr_e( 'What went wrong or what feature would help you? (optional)', 'captain-funnel' ); ?>"></textarea>

						<div class="capf-step-actions">
							<button type="button" class="capf-btn-primary" id="capf-btn-submit-feedback">
								<?php esc_html_e( 'Send Feedback', 'captain-funnel' ); ?>
							</button>
							<button type="button" class="capf-btn-secondary" id="capf-btn-low-done">
								<?php esc_html_e( 'Close', 'captain-funnel' ); ?>
							</button>
						</div>
					</div>
				</div>
			</div>
			<?php
		}
	}
}
