<?php
/**
 * Custom Automation integration - WordPress core events + webhook trigger.
 *
 * @package captain-funnel
 * @license     GPL-2.0-or-later https://www.gnu.org/licenses/gpl-2.0.html
 * @copyright   Copyright (C) 2024 devangvachheta
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class CAPF_Integration_Custom
 */
class CAPF_Integration_Custom extends CAPF_Integration_Base {

	/**
	 * {@inheritDoc}
	 */
	public function get_slug(): string {
		return 'custom';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_label(): string {
		return 'Custom Automation';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_category(): string {
		return 'Custom Automation';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_plugin_file(): string {
		return ''; } // Always active - WordPress core.

	/**
	 * {@inheritDoc}
	 */
	public function get_triggers(): array {
		return array(
			'custom_post_published'    => array(
				'label'       => __( 'Post Published', 'captain-funnel' ),
				'description' => __( 'Fires when any post (or custom post type) is published.', 'captain-funnel' ),
				'variables'   => array(
					'{post_title}'   => __( 'Post title', 'captain-funnel' ),
					'{post_url}'     => __( 'Post permalink', 'captain-funnel' ),
					'{post_type}'    => __( 'Post type (post, page, etc.)', 'captain-funnel' ),
					'{author_name}'  => __( 'Post author display name', 'captain-funnel' ),
					'{publish_date}' => __( 'Publish date', 'captain-funnel' ),
					'{admin_phone}'  => __( 'Admin WhatsApp number', 'captain-funnel' ),
					'{site_name}'    => __( 'Website name', 'captain-funnel' ),
				),
			),
			'custom_comment_approved'  => array(
				'label'       => __( 'Comment Approved', 'captain-funnel' ),
				'description' => __( 'Fires when a comment is approved.', 'captain-funnel' ),
				'variables'   => array(
					'{commenter_name}'  => __( 'Commenter name', 'captain-funnel' ),
					'{commenter_email}' => __( 'Commenter email', 'captain-funnel' ),
					'{post_title}'      => __( 'Post the comment is on', 'captain-funnel' ),
					'{post_url}'        => __( 'Post permalink', 'captain-funnel' ),
					'{comment_content}' => __( 'Comment text (first 100 chars)', 'captain-funnel' ),
					'{site_name}'       => __( 'Website name', 'captain-funnel' ),
				),
			),
			'custom_user_role_changed' => array(
				'label'       => __( 'User Role Changed', 'captain-funnel' ),
				'description' => __( 'Fires when a user\'s role is changed.', 'captain-funnel' ),
				'variables'   => array(
					'{user_name}'  => __( 'User display name', 'captain-funnel' ),
					'{user_email}' => __( 'User email', 'captain-funnel' ),
					'{user_phone}' => __( 'User phone (billing meta)', 'captain-funnel' ),
					'{old_role}'   => __( 'Previous role', 'captain-funnel' ),
					'{new_role}'   => __( 'New role', 'captain-funnel' ),
					'{site_name}'  => __( 'Website name', 'captain-funnel' ),
				),
			),
			'custom_webhook'           => array(
				'label'       => __( 'Webhook Trigger', 'captain-funnel' ),
				'description' => __( 'Trigger via REST API or custom PHP code using do_action(\'capf_webhook_trigger\', $phone, $vars).', 'captain-funnel' ),
				'variables'   => array(
					'{message}'   => __( 'Custom message passed via webhook', 'captain-funnel' ),
					'{site_name}' => __( 'Website name', 'captain-funnel' ),
				),
			),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function register_hooks(): void {
		add_action( 'transition_post_status', array( $this, 'on_post_published' ), 10, 3 );
		add_action( 'transition_comment_status', array( $this, 'on_comment_transition' ), 10, 3 );
		add_action( 'comment_post', array( $this, 'on_comment_posted' ), 10, 2 );
		add_action( 'set_user_role', array( $this, 'on_role_changed' ), 10, 3 );
		add_action( 'capf_webhook_trigger', array( $this, 'on_webhook' ), 10, 2 );

		// REST API endpoint for webhook.
		add_action( 'rest_api_init', array( $this, 'register_rest_route' ) );
	}

	// ── Post Published ────────────────────────────────────────────────────────
	/**
	 * Handle the post published event.
	 *
	 * @param string  $new_status New status.
	 * @param string  $old_status Old status.
	 * @param WP_Post $post       Post.
	 */
	public function on_post_published( string $new_status, string $old_status, WP_Post $post ): void {
		if ( 'publish' !== $new_status || 'publish' === $old_status ) {
			return;
		}
		// Skip content created by an importer.
		if ( defined( 'WP_IMPORTING' ) && WP_IMPORTING ) {
			return;
		}

		// Only public post types (posts, pages and public custom post types).
		// This leaves out revisions, menu items, templates, patterns and
		// other internal content that is also saved with the publish status.
		$post_type_object = get_post_type_object( $post->post_type );
		if ( ! $post_type_object || empty( $post_type_object->public ) || 'attachment' === $post->post_type ) {
			return;
		}

		$author = get_user_by( 'id', $post->post_author );
		$vars   = array(
			'{post_title}'   => $post->post_title,
			'{post_url}'     => get_permalink( $post->ID ),
			'{post_type}'    => $post->post_type,
			'{author_name}'  => $author ? $author->display_name : '',
			'{publish_date}' => wp_date( get_option( 'date_format' ) ),
			'{admin_phone}'  => ( (array) get_option( 'capf_settings', array() ) )['admin_phone'] ?? '',
		);

		// Admin-only notification (no customer phone here).
		$template = $this->get_template( 'custom_post_published' );
		$body     = ! empty( $template['template_body'] ) ? $template['template_body'] : "New post published: {post_title}\n{post_url}";

		$this->notify_admin( $this->parse_variables( $body, $vars ) );
	}

	// ── Comment Approved ─────────────────────────────────────────────────────

	/**
	 * A comment moved to the approved status (for example a moderator
	 * approved it from the Comments screen).
	 *
	 * @param string     $new_status New comment status.
	 * @param string     $old_status Previous comment status.
	 * @param WP_Comment $comment    Comment object.
	 */
	public function on_comment_transition( $new_status, $old_status, $comment ): void {
		if ( 'approved' !== $new_status || 'approved' === $old_status || ! ( $comment instanceof WP_Comment ) ) {
			return;
		}

		$this->notify_comment_approved( $comment );
	}

	/**
	 * A new comment was saved. Covers comments that are approved on submit,
	 * which do not go through a status transition.
	 *
	 * @param int        $comment_id Comment ID.
	 * @param int|string $approved   1, 0 or 'spam'.
	 */
	public function on_comment_posted( $comment_id, $approved ): void {
		if ( 1 !== (int) $approved || 'spam' === $approved ) {
			return;
		}

		$comment = get_comment( (int) $comment_id );
		if ( $comment instanceof WP_Comment ) {
			$this->notify_comment_approved( $comment );
		}
	}

	/**
	 * Send the admin notification for an approved comment, once per comment.
	 *
	 * @param WP_Comment $comment Comment object.
	 */
	private function notify_comment_approved( WP_Comment $comment ): void {
		static $notified = array();

		if ( isset( $notified[ $comment->comment_ID ] ) ) {
			return;
		}
		$notified[ $comment->comment_ID ] = true;

		$post = get_post( $comment->comment_post_ID );
		$vars = array(
			'{commenter_name}'  => sanitize_text_field( $comment->comment_author ),
			'{commenter_email}' => sanitize_email( $comment->comment_author_email ),
			'{post_title}'      => $post ? $post->post_title : '',
			'{post_url}'        => get_permalink( $comment->comment_post_ID ),
			'{comment_content}' => mb_substr( wp_strip_all_tags( $comment->comment_content ), 0, 100 ),
		);

		$template = $this->get_template( 'custom_comment_approved' );
		$body     = ! empty( $template['template_body'] ) ? $template['template_body'] : 'New comment by {commenter_name} on "{post_title}".';

		$this->notify_admin( $this->parse_variables( $body, $vars ) );
	}

	// ── User Role Changed ─────────────────────────────────────────────────────
	/**
	 * Handle the role changed event.
	 *
	 * @param int    $user_id   User ID.
	 * @param string $new_role  New role.
	 * @param array  $old_roles Old roles.
	 */
	public function on_role_changed( int $user_id, string $new_role, array $old_roles ): void {
		// A new user gets a role through the same hook with no previous role.
		// That is a registration, not a role change.
		if ( empty( $old_roles ) ) {
			return;
		}

		$user = get_user_by( 'id', $user_id );
		if ( ! $user ) {
			return;
		}

		$phone = CAPF_WhatsApp_API::normalize_phone( (string) get_user_meta( $user_id, 'billing_phone', true ) );
		$vars  = array(
			'{user_name}'  => $user->display_name,
			'{user_email}' => $user->user_email,
			'{user_phone}' => $phone,
			'{old_role}'   => implode( ', ', $old_roles ),
			'{new_role}'   => $new_role,
		);

		if ( ! empty( $phone ) ) {
			$this->fire_trigger( 'custom_user_role_changed', $phone, $vars, $user_id );
		}
		$this->notify_admin(
			sprintf(
			/* translators: %1$s: username, %2$s: old role, %3$s: new role */
				__( 'User role changed: %1$s - %2$s → %3$s', 'captain-funnel' ),
				$user->display_name,
				implode( ', ', $old_roles ),
				$new_role
			)
		);
	}

	// ── Webhook ───────────────────────────────────────────────────────────────
	/**
	 * Handle the webhook event.
	 *
	 * @param string $phone Phone.
	 * @param array  $vars  Vars.
	 */
	public function on_webhook( string $phone, array $vars ): void {
		$phone = CAPF_WhatsApp_API::normalize_phone( $phone );
		if ( ! empty( $phone ) ) {
			$this->fire_trigger( 'custom_webhook', $phone, $vars );
		}
	}

	// ── REST Endpoint ─────────────────────────────────────────────────────────
	/**
	 * Register the REST route.
	 */
	public function register_rest_route(): void {
		register_rest_route(
			'capf/v1',
			'/trigger',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'rest_trigger_callback' ),
				'permission_callback' => array( $this, 'rest_permission_check' ),
				'args'                => array(
					'phone'   => array(
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
					'message' => array(
						'required'          => true,
						'sanitize_callback' => 'sanitize_textarea_field',
					),
				),
			)
		);
	}

	/**
	 * Get the real client IP address, safely inspecting reverse proxy / CDN headers.
	 *
	 * @return string
	 */
	private function get_client_ip(): string {
		$headers = array(
			'HTTP_CF_CONNECTING_IP', // Cloudflare
			'HTTP_X_REAL_IP',        // Nginx / reverse proxy
			'HTTP_X_FORWARDED_FOR',  // Standard proxy chain
			'REMOTE_ADDR',           // Direct connection
		);

		foreach ( $headers as $header ) {
			if ( empty( $_SERVER[ $header ] ) ) {
				continue;
			}
			$raw = sanitize_text_field( wp_unslash( $_SERVER[ $header ] ) );
			$ips = explode( ',', $raw );
			foreach ( $ips as $ip ) {
				$ip = trim( $ip );
				if ( filter_var( $ip, FILTER_VALIDATE_IP ) ) {
					return $ip;
				}
			}
		}

		return '127.0.0.1';
	}

	/**
	 * REST permission check with brute-force protection and rate limiting.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function rest_permission_check( WP_REST_Request $request ) {
		$client_ip       = $this->get_client_ip();
		$ip_hash         = md5( $client_ip );
		$throttle_key    = 'capf_wh_fail_' . $ip_hash;
		$failed_attempts = (int) get_transient( $throttle_key );

		if ( $failed_attempts >= 15 ) {
			return new WP_Error(
				'rest_too_many_requests',
				esc_html__( 'Too many failed authorization attempts. Please try again later.', 'captain-funnel' ),
				array( 'status' => 429 )
			);
		}

		$api_key  = sanitize_text_field( (string) $request->get_header( 'X-CAPF-API-Key' ) );
		$settings = (array) get_option( 'capf_settings', array() );
		$saved    = sanitize_text_field( (string) ( $settings['webhook_api_key'] ?? '' ) );

		// Enforce minimum key length (at least 16 characters) to prevent weak/empty keys.
		if ( empty( $saved ) || strlen( $saved ) < 16 ) {
			return new WP_Error(
				'rest_forbidden',
				esc_html__( 'Webhook API key is not configured or too short (minimum 16 characters required).', 'captain-funnel' ),
				array( 'status' => 403 )
			);
		}

		if ( empty( $api_key ) || ! hash_equals( $saved, $api_key ) ) {
			set_transient( $throttle_key, $failed_attempts + 1, 5 * MINUTE_IN_SECONDS );
			return new WP_Error(
				'rest_forbidden',
				esc_html__( 'Invalid API key provided.', 'captain-funnel' ),
				array( 'status' => 401 )
			);
		}

		// Reset brute force counter on successful authentication.
		delete_transient( $throttle_key );

		// Rate limit successful calls (maximum 60 requests per minute).
		$rate_limit_key = 'capf_wh_rate_' . substr( md5( $saved . '_' . $client_ip ), 0, 20 );
		$requests_count = (int) get_transient( $rate_limit_key );
		if ( $requests_count >= 60 ) {
			return new WP_Error(
				'rest_too_many_requests',
				esc_html__( 'Rate limit exceeded. Maximum 60 requests per minute allowed.', 'captain-funnel' ),
				array( 'status' => 429 )
			);
		}
		set_transient( $rate_limit_key, $requests_count + 1, MINUTE_IN_SECONDS );

		return true;
	}

	/**
	 * REST trigger callback.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function rest_trigger_callback( WP_REST_Request $request ): WP_REST_Response {
		$phone   = CAPF_WhatsApp_API::normalize_phone( sanitize_text_field( $request->get_param( 'phone' ) ) );
		$message = sanitize_textarea_field( $request->get_param( 'message' ) );

		if ( strlen( $phone ) < 7 || strlen( $phone ) > 15 ) {
			return new WP_REST_Response(
				array(
					'success' => false,
					'message' => __( 'Invalid phone number.', 'captain-funnel' ),
				),
				400
			);
		}

		do_action( 'capf_webhook_trigger', $phone, array( '{message}' => $message ) );
		return new WP_REST_Response( array( 'success' => true ), 200 );
	}
}
