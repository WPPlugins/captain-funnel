<?php
/**
 * WhatsApp Cloud API handler.
 *
 * @package captain-funnel
 * @license     GPL-2.0-or-later https://www.gnu.org/licenses/gpl-2.0.html
 * @copyright   Copyright (C) 2024 devangvachheta
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class CAPF_WhatsApp_API
 *
 * Handles all communication with the WhatsApp Cloud API.
 */
class CAPF_WhatsApp_API {

	/**
	 * WhatsApp Cloud API base URL.
	 *
	 * @var string
	 */
	const API_BASE = 'https://graph.facebook.com/v25.0/';

	/**
	 * Get plugin settings.
	 *
	 * @return array
	 */
	private static function get_settings(): array {
		return (array) get_option( 'capf_settings', array() );
	}

	/**
	 * Get access token.
	 *
	 * @return string
	 */
	private static function get_token(): string {
		$settings = self::get_settings();
		return sanitize_text_field( $settings['access_token'] ?? '' );
	}

	/**
	 * Get Phone Number ID.
	 *
	 * @return string
	 */
	private static function get_phone_number_id(): string {
		$settings = self::get_settings();
		return sanitize_text_field( $settings['phone_number_id'] ?? '' );
	}

	/**
	 * Get configured message type: 'text' or 'template'.
	 *
	 * Defaults to 'text' to preserve existing behaviour for sites that
	 * haven't picked a value yet.
	 *
	 * @return string
	 */
		private static function get_integration_settings( string $slug ): array {
		$all = (array) get_option( 'capf_integration_settings', array() );
		return (array) ( $all[ $slug ] ?? array() );
	}

	private static function get_message_type( string $slug = '' ): string {
		if ( $slug ) {
			$int = self::get_integration_settings( $slug );
			if ( isset( $int['message_type'] ) ) {
				return ( 'template' === $int['message_type'] ) ? 'template' : 'text';
			}
		}
		$settings = self::get_settings();
		$type     = sanitize_text_field( $settings['message_type'] ?? 'text' );
		return 'template' === $type ? 'template' : 'text';
	}

	private static function get_template_name( string $slug = '' ): string {
		if ( $slug ) {
			$int = self::get_integration_settings( $slug );
			if ( ! empty( $int['template_name'] ) ) {
				return sanitize_text_field( $int['template_name'] );
			}
		}
		$settings = self::get_settings();
		return sanitize_text_field( $settings['template_name'] ?? '' );
	}

	private static function get_template_language( string $slug = '' ): string {
		if ( $slug ) {
			$int = self::get_integration_settings( $slug );
			if ( ! empty( $int['template_language'] ) ) {
				return sanitize_text_field( $int['template_language'] );
			}
		}
		$settings = self::get_settings();
		$lang     = sanitize_text_field( $settings['template_language'] ?? '' );
		return $lang ? $lang : 'en_US';
	}

	private static function is_template_no_variables( string $slug = '' ): bool {
		if ( $slug ) {
			$int = self::get_integration_settings( $slug );
			if ( isset( $int['template_no_variables'] ) ) {
				return ! empty( $int['template_no_variables'] );
			}
		}
		$settings = self::get_settings();
		return ! empty( $settings['template_no_variables'] );
	}

	/**
	 * Send a message via WhatsApp Cloud API.
	 *
	 * Dispatches to a free-form text message or an approved template
	 * message depending on the saved "Message Type" setting.
	 *
	 * IMPORTANT — WhatsApp 24-hour customer service window:
	 * Free-form "text" messages can ONLY be delivered if the recipient
	 * has messaged your business number within the last 24 hours.
	 * Outside that window, Meta will still accept the API call (you'll
	 * get a wamid back and the log will show "sent") but the message
	 * will silently fail to deliver. Use 'template' type to reliably
	 * reach customers outside the 24-hour window.
	 *
	 * @param string $to      Recipient phone (E.164 format, e.g. 919876543210).
	 * @param string $message Plain text message. Used as the template's
	 *                        body variable {{1}} when message_type is 'template'
	 *                        and the template has a single body placeholder;
	 *                        ignored if the template has no variables.
	 * @return array          Response array with 'success' bool and 'response' string.
	 */
	public static function send_message( string $to, string $message, string $integration_slug = '' ): array {
		return self::send_with_settings(
			$to,
			$message,
			array(
				'message_type'          => self::get_message_type( $integration_slug ),
				'template_name'         => self::get_template_name( $integration_slug ),
				'template_language'     => self::get_template_language( $integration_slug ),
				'template_no_variables' => self::is_template_no_variables( $integration_slug ),
			)
		);
	}

	/**
	 * Send a message using an already-resolved settings array — used by the
	 * named-template trigger path, where each named template (e.g. "Welcome",
	 * "Follow-up") carries its own message_type/template_name/language/
	 * no_variables instead of one shared set per integration. Skips the
	 * option-based lookup that send_message() does by slug.
	 *
	 * @param string $to       Recipient phone.
	 * @param string $message  Plain text message / template body variable.
	 * @param array  $settings message_type, template_name, template_language, template_no_variables.
	 * @return array
	 */
	public static function send_message_with_settings( string $to, string $message, array $settings ): array {
		return self::send_with_settings(
			$to,
			$message,
			array(
				'message_type'          => ( 'template' === ( $settings['message_type'] ?? 'text' ) ) ? 'template' : 'text',
				'template_name'         => sanitize_text_field( $settings['template_name'] ?? '' ),
				'template_language'     => sanitize_text_field( $settings['template_language'] ?? 'en_US' ),
				'template_no_variables' => ! empty( $settings['template_no_variables'] ),
			)
		);
	}

	/**
	 * Shared send path once message-format settings are resolved, regardless
	 * of whether they came from the per-integration option (send_message) or
	 * a named template row (send_message_with_settings).
	 *
	 * @param string $to       Recipient phone.
	 * @param string $message  Plain text message / template body variable.
	 * @param array  $settings message_type, template_name, template_language, template_no_variables.
	 * @return array
	 */
	private static function send_with_settings( string $to, string $message, array $settings ): array {
		$token           = self::get_token();
		$phone_number_id = self::get_phone_number_id();

		if ( empty( $token ) || empty( $phone_number_id ) ) {
			$missing = empty( $token ) ? 'Access Token' : 'Phone Number ID';
			return array(
				'success'  => false,
				'response' => sprintf(
					/* translators: %s: name of the missing credential */
					__( 'WhatsApp API credentials are not configured. Missing: %s. Please go to WA Funnel → Settings and save your credentials.', 'captain-funnel' ),
					$missing
				),
			);
		}

		if ( 'template' === $settings['message_type'] ) {
			return self::send_template_message_with_settings( $to, $message, $token, $phone_number_id, $settings );
		}

		return self::send_text_message( $to, $message, $token, $phone_number_id );
	}

	/**
	 * Send a free-form text message (only deliverable within the 24h window).
	 *
	 * @param string $to              Recipient phone.
	 * @param string $message         Message body.
	 * @param string $token           Access token.
	 * @param string $phone_number_id Phone Number ID.
	 * @return array
	 */
	private static function send_text_message( string $to, string $message, string $token, string $phone_number_id ): array {
		$endpoint = self::API_BASE . $phone_number_id . '/messages';

		$body = wp_json_encode(
			array(
				'messaging_product' => 'whatsapp',
				'to'                => sanitize_text_field( $to ),
				'type'              => 'text',
				'text'              => array(
					'body' => wp_strip_all_tags( $message ),
				),
			)
		);

		return self::post_message( $endpoint, $body, $token );
	}

	/**
	 * Send an approved template message (deliverable outside the 24h window).
	 *
	 * @param string $to              Recipient phone.
	 * @param string $message         Body variable for {{1}} if the template expects one.
	 * @param string $token           Access token.
	 * @param string $phone_number_id Phone Number ID.
	 * @param array  $settings        template_name, template_language, template_no_variables (already resolved).
	 * @return array
	 */
	private static function send_template_message_with_settings( string $to, string $message, string $token, string $phone_number_id, array $settings ): array {
		$template_name = $settings['template_name'] ?? '';

		if ( empty( $template_name ) ) {
			return array(
				'success'  => false,
				'response' => __( 'Message Type is set to "Template" but no Template Name is configured. Please go to WA Funnel → Settings (or this named template\'s settings).', 'captain-funnel' ),
			);
		}

		$endpoint = self::API_BASE . $phone_number_id . '/messages';

		$template_payload = array(
			'name'     => $template_name,
			'language' => array(
				'code' => $settings['template_language'] ?? 'en_US',
			),
		);

		// If user marked "Template has no variables", send bare template — no components.
		// This is required for templates like 'hello_world' that have zero placeholders.
		// If variables are expected, split message by | to support multiple variables:
		//   "Hello {name}|{phone}" → {{1}} = name, {{2}} = phone
		if ( empty( $settings['template_no_variables'] ) && '' !== trim( wp_strip_all_tags( $message ) ) ) {
			$raw_parts  = explode( '|', wp_strip_all_tags( $message ) );
			$parameters = array();
			foreach ( $raw_parts as $part ) {
				$part = trim( $part );
				// Keep the position even when a variable resolved empty —
				// dropping it here shifts every parameter after it out of
				// place and causes Meta's "(#132000) Number of parameters
				// does not match the expected number of params" error.
				// WhatsApp also rejects a literal empty string, so fall
				// back to a single space rather than omitting the entry.
				$parameters[] = array(
					'type' => 'text',
					'text' => ( '' !== $part ) ? $part : ' ',
				);
			}
			if ( ! empty( $parameters ) ) {
				$template_payload['components'] = array(
					array(
						'type'       => 'body',
						'parameters' => $parameters,
					),
				);
			}
		}

		$body = wp_json_encode(
			array(
				'messaging_product' => 'whatsapp',
				'to'                => sanitize_text_field( $to ),
				'type'              => 'template',
				'template'          => $template_payload,
			)
		);

		return self::post_message( $endpoint, $body, $token );
	}

	/**
	 * Shared POST helper for both text and template sends.
	 *
	 * @param string $endpoint Full API endpoint URL.
	 * @param string $body     JSON-encoded request body.
	 * @param string $token    Access token.
	 * @return array
	 */
	/**
	 * Retryable HTTP status codes (rate limit / server errors).
	 *
	 * @var int[]
	 */
	private const RETRYABLE_CODES = array( 429, 500, 502, 503, 504 );

	/**
	 * Maximum retry attempts on transient failures.
	 *
	 * @var int
	 */
	private const MAX_RETRIES = 2;

	private static function post_message( string $endpoint, string $body, string $token ): array {
		$attempt  = 0;
		$last_err = '';

		while ( $attempt <= self::MAX_RETRIES ) {
			// Exponential back-off: 0s, 2s, 4s
			if ( $attempt > 0 ) {
				sleep( $attempt * 2 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.sleep_sleep
			}

			$response = wp_remote_post(
				$endpoint,
				array(
					'headers' => array(
						'Authorization' => 'Bearer ' . $token,
						'Content-Type'  => 'application/json',
					),
					'body'    => $body,
					'timeout' => 30,
				)
			);

			if ( is_wp_error( $response ) ) {
				$last_err = $response->get_error_message();
				$attempt++;
				continue;
			}

			$code          = (int) wp_remote_retrieve_response_code( $response );
			$response_body = wp_remote_retrieve_body( $response );

			// Success
			if ( 200 === $code ) {
				return array( 'success' => true, 'response' => $response_body );
			}

			// Retryable error (rate limit / server error)
			if ( in_array( $code, self::RETRYABLE_CODES, true ) ) {
				$last_err = "HTTP {$code} - retrying";
				$attempt++;
				continue;
			}

			// Non-retryable — parse error and return immediately
			$decoded    = json_decode( $response_body, true );
			$api_msg    = $decoded['error']['message'] ?? $response_body;
			$error_code = (int) ( $decoded['error']['code'] ?? 0 );

			// Token expired — notify admin by email
			if ( 190 === $error_code ) {
				$api_msg = esc_html__( 'Access Token expired or invalid. Please generate a new token.', 'captain-funnel' );
				self::maybe_notify_token_expiry();
			}

			return array( 'success' => false, 'response' => $api_msg );
		}

		// All retries exhausted
		return array(
			'success'  => false,
			'response' => sprintf( 'Failed after %d attempts. Last: %s', self::MAX_RETRIES + 1, $last_err ),
		);
	}

	/**
	 * Email admin once per day when token expires.
	 */
	private static function maybe_notify_token_expiry(): void {
		if ( get_transient( 'capf_token_expiry_notified' ) ) {
			return;
		}
		set_transient( 'capf_token_expiry_notified', 1, DAY_IN_SECONDS );

		$site = get_bloginfo( 'name' );
		wp_mail(
			get_option( 'admin_email' ),
			sprintf( '[%s] WhatsApp Token Expired - Action Required', $site ),
			sprintf(
				"Hello,

Your WhatsApp Cloud API token for %s has expired.
Messages are NOT being sent.

Update it here:
%s

-- Captain Funnel",
				$site,
				admin_url( 'admin.php?page=capf-dashboard#/settings' )
			)
		);
	}

	/**
	 * Send a message using EXPLICIT credentials/template settings instead of
	 * the global plugin Settings or a per-integration lookup.
	 *
	 * Used by Bulk Broadcasts (WA Funnel → Broadcasts), where each broadcast
	 * campaign can either use the global WhatsApp connection or its own
	 * separate Access Token / Phone Number ID / Business Account ID — e.g.
	 * when a different WhatsApp Business app/number (and its own Meta
	 * billing) should be used just for that campaign.
	 *
	 * @param string $to      Recipient phone (E.164, no plus, e.g. 919876543210).
	 * @param string $message Body text — used as template {{1}}/{{2}}… variables
	 *                        (pipe-separated) when message_type is 'template',
	 *                        or as the literal text body otherwise.
	 * @param array  $creds   {
	 *     @type string $access_token           Access token to use.
	 *     @type string $phone_number_id        Phone Number ID to use.
	 *     @type string $message_type           'template' (default) or 'text'.
	 *     @type string $template_name          Approved template name.
	 *     @type string $template_language      e.g. en_US.
	 *     @type bool   $template_no_variables  Send bare template with no components.
	 * }
	 * @return array Response array with 'success' bool and 'response' string.
	 */
	public static function send_broadcast_message( string $to, string $message, array $creds ): array {
		$token           = sanitize_text_field( $creds['access_token']    ?? '' );
		$phone_number_id = sanitize_text_field( $creds['phone_number_id'] ?? '' );

		if ( empty( $token ) || empty( $phone_number_id ) ) {
			$missing = empty( $token ) ? 'Access Token' : 'Phone Number ID';
			return array(
				'success'  => false,
				'response' => sprintf(
					/* translators: %s: name of the missing credential */
					__( 'WhatsApp API credentials are not configured for this broadcast. Missing: %s.', 'captain-funnel' ),
					$missing
				),
			);
		}

		$message_type = ( 'text' === ( $creds['message_type'] ?? 'template' ) ) ? 'text' : 'template';

		if ( 'text' === $message_type ) {
			return self::send_text_message( $to, $message, $token, $phone_number_id );
		}

		$template_name = sanitize_text_field( $creds['template_name'] ?? '' );
		if ( empty( $template_name ) ) {
			return array(
				'success'  => false,
				'response' => __( 'No Template Name configured for this broadcast.', 'captain-funnel' ),
			);
		}

		$endpoint = self::API_BASE . $phone_number_id . '/messages';

		$template_payload = array(
			'name'     => $template_name,
			'language' => array(
				'code' => sanitize_text_field( $creds['template_language'] ?? 'en_US' ),
			),
		);

		if ( empty( $creds['template_no_variables'] ) && '' !== trim( wp_strip_all_tags( $message ) ) ) {
			$raw_parts  = explode( '|', wp_strip_all_tags( $message ) );
			$parameters = array();
			foreach ( $raw_parts as $part ) {
				$part = trim( $part );
				// Same fix as send_template_message_with_settings() — keep
				// the position instead of dropping empty variables, which
				// otherwise shifts later parameters and triggers Meta's
				// #132000 "Number of parameters does not match" error.
				$parameters[] = array(
					'type' => 'text',
					'text' => ( '' !== $part ) ? $part : ' ',
				);
			}
			if ( ! empty( $parameters ) ) {
				$template_payload['components'] = array(
					array(
						'type'       => 'body',
						'parameters' => $parameters,
					),
				);
			}
		}

		$body = wp_json_encode(
			array(
				'messaging_product' => 'whatsapp',
				'to'                => sanitize_text_field( $to ),
				'type'              => 'template',
				'template'          => $template_payload,
			)
		);

		return self::post_message( $endpoint, $body, $token );
	}

	/**
	 * Test API connection with saved credentials.
	 *
	 * @return array
	 */
	public static function test_connection(): array {
		$settings = self::get_settings();
		return self::test_connection_with(
			sanitize_text_field( $settings['access_token']   ?? '' ),
			sanitize_text_field( $settings['phone_number_id'] ?? '' )
		);
	}

	/**
	 * Test with explicitly provided credentials (live form values).
	 *
	 * Uses the Phone Number ID GET endpoint — only requires
	 * whatsapp_business_messaging permission on the token.
	 *
	 * @param string $token           Access token.
	 * @param string $phone_number_id Phone number ID.
	 * @return array
	 */
	public static function test_connection_with( string $token, string $phone_number_id ): array {
		if ( empty( $token ) || empty( $phone_number_id ) ) {
			return array(
				'success' => false,
				'message' => __( 'Please enter Access Token and Phone Number ID first.', 'captain-funnel' ),
			);
		}

		// ── Step 1: Check token expiry via Meta debug endpoint ───────────────────
		// Fix: use the same versioned base URL as every other API call for consistency.
		$debug_endpoint = self::API_BASE . 'debug_token?input_token=' . urlencode( $token ) . '&access_token=' . urlencode( $token );
		$debug_response = wp_remote_get( $debug_endpoint, array( 'timeout' => 10 ) );
		$token_info     = array(
			'expires_at'  => 0,
			'is_valid'    => true,
			'type'        => 'unknown',
		);

		if ( ! is_wp_error( $debug_response ) ) {
			$debug_body = json_decode( wp_remote_retrieve_body( $debug_response ), true );
			$data       = $debug_body['data'] ?? array();
			if ( ! empty( $data ) ) {
				$token_info['is_valid']   = ! empty( $data['is_valid'] );
				$token_info['expires_at'] = (int) ( $data['expires_at'] ?? 0 );
				$token_info['type']       = sanitize_text_field( $data['type'] ?? 'unknown' );
			}
		}

		// ── Step 2: Validate phone number ID ─────────────────────────────────────
		$endpoint = self::API_BASE . $phone_number_id . '?fields=display_phone_number,verified_name,code_verification_status';
		$response = wp_remote_get(
			$endpoint,
			array(
				'headers' => array( 'Authorization' => 'Bearer ' . $token ),
				'timeout' => 15,
			)
		);

		if ( is_wp_error( $response ) ) {
			return array(
				'success' => false,
				'message' => $response->get_error_message(),
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( 200 === $code ) {
			$name  = sanitize_text_field( $body['verified_name']        ?? '' );
			$phone = sanitize_text_field( $body['display_phone_number'] ?? '' );

			// ── Build token status message ────────────────────────────────────────
			$token_status = '';
			$expires_at   = $token_info['expires_at'];

			if ( 0 === $expires_at ) {
				// expires_at = 0 means NEVER expires (permanent/system user token)
				$token_status = '🟢 ' . __( 'Token: Never expires (Permanent)', 'captain-funnel' );
			} else {
				$now        = time();
				$diff       = $expires_at - $now;
				$token_type = $token_info['type'];

				if ( $diff <= 0 ) {
					$token_status = '🔴 ' . __( 'Token: EXPIRED - please generate a new token!', 'captain-funnel' );
				} elseif ( $diff < 3600 ) {
					// Less than 1 hour
					$mins         = round( $diff / 60 );
					$token_status = '🔴 ' . sprintf( /* translators: %d: number of minutes */ __( 'Token expires in %d minutes - update soon!', 'captain-funnel' ), $mins );
				} elseif ( $diff < 86400 ) {
					// Less than 24 hours
					$hours        = round( $diff / 3600 );
					$token_status = '🟡 ' . sprintf( /* translators: %d: number of hours */ __( 'Token expires in %d hours - update soon!', 'captain-funnel' ), $hours );
				} elseif ( $diff < 604800 ) {
					// Less than 7 days
					$days         = round( $diff / 86400 );
					$token_status = '🟡 ' . sprintf( /* translators: %d: number of days */ __( 'Token expires in %d days', 'captain-funnel' ), $days );
				} else {
					$date         = gmdate( 'd M Y', $expires_at );
					$days         = round( $diff / 86400 );
					$token_status = '🟢 ' . sprintf( /* translators: 1: number of days, 2: expiry date string */ __( 'Token valid for %1$d days (expires %2$s)', 'captain-funnel' ), $days, $date );
				}
			}

			$base_msg = ! empty( $name )
				? sprintf( /* translators: 1: business name, 2: phone number */ __( 'Connected! Business: %1$s | Phone: %2$s', 'captain-funnel' ), $name, $phone )
				: __( 'Connection successful!', 'captain-funnel' );

			return array(
				'success' => true,
				'message' => $base_msg . ' | ' . $token_status,
			);
		}

		// ── Connection failed — check if token expired ────────────────────────────
		$api_error  = sanitize_text_field( $body['error']['message'] ?? '' );
		$error_code = (int) ( $body['error']['code'] ?? 0 );

		// Error 190 = token expired / invalid
		if ( 190 === $error_code ) {
			$expires_at = $token_info['expires_at'];
			if ( $expires_at > 0 && $expires_at < time() ) {
				$date    = gmdate( 'd M Y H:i', $expires_at );
				$message = sprintf(
					/* translators: %s: token expiry date and time */
					__( '🔴 Token expired on %s. Go to Meta Business Manager → System Users → Generate New Token.', 'captain-funnel' ),
					$date
				);
			} else {
				$message = __( '🔴 Token is invalid or expired. Go to Meta Business Manager → System Users → Generate New Token.', 'captain-funnel' );
			}
			return array( 'success' => false, 'message' => $message );
		}

		$message = $api_error
			? $api_error
			: __( 'Connection failed. Please check your credentials.', 'captain-funnel' );

		return array( 'success' => false, 'message' => $message );
	}
}
