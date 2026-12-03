<?php
/**
 * Deactivation Feedback Modal Handler for Captain Funnel
 *
 * @package    captain-funnel
 * @subpackage captain-funnel/admin
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Capf_Deactivate_Feedback' ) ) {

	/**
	 * Capf_Deactivate_Feedback
	 */
	class Capf_Deactivate_Feedback {

		/**
		 * Singleton instance.
		 *
		 * @var Capf_Deactivate_Feedback
		 */
		private static $instance;

		/**
		 * Initiator.
		 *
		 * @return Capf_Deactivate_Feedback
		 */
		public static function get_instance() {
			if ( ! isset( self::$instance ) ) {
				self::$instance = new self();
			}
			return self::$instance;
		}

		/**
		 * Constructor.
		 */
		public function __construct() {
			add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
			add_action( 'admin_footer', array( $this, 'render_modal' ) );
		}

		/**
		 * Enqueue assets on plugins.php screen only.
		 *
		 * @param string $hook
		 */
		public function enqueue_assets( $hook ) {
			if ( 'plugins.php' !== $hook ) {
				return;
			}

			wp_enqueue_style(
				'capf-deactivate-feedback',
				CAPF_PLUGIN_URL . 'assets/css/deactivate-feedback.css',
				array(),
				CAPF_VERSION
			);

			wp_enqueue_script(
				'capf-deactivate-feedback',
				CAPF_PLUGIN_URL . 'assets/js/deactivate-feedback.js',
				array( 'jquery' ),
				CAPF_VERSION,
				true
			);

			wp_localize_script(
				'capf-deactivate-feedback',
				'capfDeactivate',
				array(
					'ajax_url' => admin_url( 'admin-ajax.php' ),
					'nonce'    => wp_create_nonce( 'capf_deactivate_nonce' ),
				)
			);
		}

		/**
		 * Render modal HTML in admin footer.
		 */
		public function render_modal() {
			$screen = get_current_screen();

			if ( ! $screen || 'plugins' !== $screen->id ) {
				return;
			}
			?>
			<div id="capf-deactivate-overlay" style="display:none;" aria-hidden="true">
				<div id="capf-deactivate-modal" role="dialog" aria-modal="true" aria-labelledby="capf-modal-title">

					<!-- Header -->
					<div class="capf-modal-header">
						<span class="capf-modal-title" id="capf-modal-title"><?php esc_html_e( 'Quick Feedback', 'captain-funnel' ); ?></span>
						<button type="button" class="capf-modal-close" id="capf-modal-close" aria-label="<?php esc_attr_e( 'Close', 'captain-funnel' ); ?>">&times;</button>
					</div>

					<!-- Body -->
					<div class="capf-modal-body">
						<p class="capf-modal-subtitle">
							<?php esc_html_e( 'If you have a moment, please share why you are deactivating', 'captain-funnel' ); ?>
							<strong><?php esc_html_e( 'Captain Funnel', 'captain-funnel' ); ?></strong>:
						</p>

						<!-- Professional Thumbs Row -->
						<div class="capf-thumb-grid">
							<button type="button" class="capf-thumb-card capf-thumb-active" id="capf-thumb-like" data-val="like">
								<svg class="capf-thumb-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
									<path d="M14 9V5a3 3 0 0 0-3-3l-4 9v11h11.28a2 2 0 0 0 2-1.7l1.38-9a2 2 0 0 0-2-2.3zM7 22H4a2 2 0 0 1-2-2v-7a2 2 0 0 1 2-2h3"></path>
								</svg>
								<span class="capf-thumb-text"><?php esc_html_e( 'Like it', 'captain-funnel' ); ?></span>
							</button>

							<button type="button" class="capf-thumb-card" id="capf-thumb-notlike" data-val="notlike">
								<svg class="capf-thumb-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
									<path d="M10 15v4a3 3 0 0 0 3 3l4-9V2H5.72a2 2 0 0 0-2 1.7l-1.38 9a2 2 0 0 0 2 2.3zm7-13h3a2 2 0 0 1 2 2v7a2 2 0 0 1-2 2h-3"></path>
								</svg>
								<span class="capf-thumb-text"><?php esc_html_e( 'Not Like it', 'captain-funnel' ); ?></span>
							</button>
						</div>

						<!-- Like it View -->
						<div id="capf-like-view" class="capf-view-section">
							<textarea
								id="capf-like-message"
								class="capf-textarea"
								rows="3"
								placeholder="<?php esc_attr_e( 'Want to share anything else? (optional)', 'captain-funnel' ); ?>"
							></textarea>
						</div>

						<!-- Not Like it View: Sleek Reasons -->
						<div id="capf-reason-view" class="capf-view-section" style="display:none;">
							<div class="capf-reason-list" role="radiogroup">
								<label class="capf-reason-item">
									<input type="radio" name="capf_reason" value="missing_features" />
									<span class="capf-radio-mark"></span>
									<span class="capf-reason-label"><?php esc_html_e( 'Missing triggers or message features I need', 'captain-funnel' ); ?></span>
								</label>

								<label class="capf-reason-item">
									<input type="radio" name="capf_reason" value="found_better" />
									<span class="capf-radio-mark"></span>
									<span class="capf-reason-label"><?php esc_html_e( 'I found a better WhatsApp automation plugin', 'captain-funnel' ); ?></span>
								</label>

								<label class="capf-reason-item">
									<input type="radio" name="capf_reason" value="could_not_work" />
									<span class="capf-radio-mark"></span>
									<span class="capf-reason-label"><?php esc_html_e( 'Trouble connecting Meta WhatsApp Cloud API', 'captain-funnel' ); ?></span>
								</label>

								<label class="capf-reason-item">
									<input type="radio" name="capf_reason" value="meta_approval" />
									<span class="capf-radio-mark"></span>
									<span class="capf-reason-label"><?php esc_html_e( 'Meta Cloud API or template approval issues', 'captain-funnel' ); ?></span>
								</label>

								<label class="capf-reason-item">
									<input type="radio" name="capf_reason" value="temporary_deactivation" />
									<span class="capf-radio-mark"></span>
									<span class="capf-reason-label"><?php esc_html_e( 'It’s a temporary deactivation', 'captain-funnel' ); ?></span>
								</label>

								<label class="capf-reason-item">
									<input type="radio" name="capf_reason" value="other" />
									<span class="capf-radio-mark"></span>
									<span class="capf-reason-label"><?php esc_html_e( 'Other', 'captain-funnel' ); ?></span>
								</label>
							</div>

							<div id="capf-reason-message-wrap" style="display:none;">
								<textarea
									id="capf-reason-message"
									class="capf-textarea"
									rows="2"
									placeholder="<?php esc_attr_e( 'Tell us a bit more (optional)', 'captain-funnel' ); ?>"
								></textarea>
							</div>
						</div>
					</div>

					<!-- Footer Actions -->
					<div class="capf-modal-footer">
						<button type="button" class="capf-btn capf-btn-primary" id="capf-submit-btn">
							<span class="capf-btn-text"><?php esc_html_e( 'Submit & Deactivate', 'captain-funnel' ); ?></span>
							<span class="capf-btn-spinner" style="display:none;"></span>
						</button>
						<button type="button" class="capf-btn capf-btn-link" id="capf-skip-btn">
							<?php esc_html_e( 'Skip & Deactivate', 'captain-funnel' ); ?>
						</button>
					</div>

				</div>
			</div>
			<?php
		}
	}
}
