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
	 * Active send source ('inbox', 'broadcast', 'funnel', 'integration').
	 *
	 * @var string
	 */
	public static $current_source = '';

	/**
	 * Determine the source of an outbound send.
	 *
	 * @return string
	 */
	public static function determine_current_source(): string {
		if ( ! empty( self::$current_source ) ) {
			return self::$current_source;
		}
		if ( function_exists( 'doing_action' ) && doing_action( 'capf_send_funnel_step' ) ) {
			return 'funnel';
		}
		return 'integration';
	}

	/**
	 * Encrypt a token using AES-256-CBC and WordPress auth salt.
	 *
	 * @param string $plaintext Token to encrypt.
	 * @return string
	 */
	public static function encrypt_token( string $plaintext ): string {
		if ( empty( $plaintext ) ) {
			return '';
		}
		if ( 0 === strpos( $plaintext, 'capf_enc:' ) ) {
			return $plaintext;
		}
		if ( ! extension_loaded( 'openssl' ) ) {
			return $plaintext;
		}
		$salt = defined( 'AUTH_KEY' ) && '' !== AUTH_KEY ? AUTH_KEY : ( function_exists( 'wp_salt' ) ? wp_salt( 'auth' ) : 'capf-fallback-salt' );
		$key  = hash( 'sha256', $salt, true );
		$iv   = openssl_random_pseudo_bytes( 16 );
		$raw  = openssl_encrypt( $plaintext, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv );
		if ( false === $raw ) {
			return $plaintext;
		}
		return 'capf_enc:' . base64_encode( $iv . $raw );
	}

	/**
	 * Decrypt a token using AES-256-CBC and WordPress auth salt.
	 *
	 * @param string $ciphertext Encrypted token (or plaintext if not yet encrypted).
	 * @return string
	 */
	public static function decrypt_token( string $ciphertext ): string {
		if ( empty( $ciphertext ) ) {
			return '';
		}
		if ( 0 !== strpos( $ciphertext, 'capf_enc:' ) ) {
			return $ciphertext; // Plaintext token (backwards compatible).
		}
		if ( ! extension_loaded( 'openssl' ) ) {
			return '';
		}
		$data = base64_decode( substr( $ciphertext, 9 ), true );
		if ( false === $data || strlen( $data ) <= 16 ) {
			if ( function_exists( 'set_transient' ) ) {
				set_transient( 'capf_token_decryption_failed', 1, DAY_IN_SECONDS );
			}
			return '';
		}
		$salt  = defined( 'AUTH_KEY' ) && '' !== AUTH_KEY ? AUTH_KEY : ( function_exists( 'wp_salt' ) ? wp_salt( 'auth' ) : 'capf-fallback-salt' );
		$key   = hash( 'sha256', $salt, true );
		$iv    = substr( $data, 0, 16 );
		$raw   = substr( $data, 16 );
		$plain = openssl_decrypt( $raw, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv );
		if ( false === $plain ) {
			if ( function_exists( 'set_transient' ) ) {
				set_transient( 'capf_token_decryption_failed', 1, DAY_IN_SECONDS );
			}
			error_log( 'Captain Funnel: WhatsApp access token decryption failed. AUTH_KEY or salt may have changed.' );
			return '';
		}
		return $plain;
	}

	/**
	 * Get plugin settings.
	 *
	 * @return array
	 */
	public static function get_settings(): array {
		$settings = (array) get_option( 'capf_settings', array() );
		if ( ! empty( $settings['access_token'] ) ) {
			$settings['access_token'] = self::decrypt_token( (string) $settings['access_token'] );
		}
		if ( ! empty( $settings['app_secret'] ) ) {
			$settings['app_secret'] = self::decrypt_token( (string) $settings['app_secret'] );
		}
		return $settings;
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
		return trim( sanitize_text_field( $settings['phone_number_id'] ?? '' ) );
	}

	/**
	 * Phone Number IDs are numeric. Reject anything else before it is put in a URL.
	 *
	 * @param string $phone_number_id Phone Number ID.
	 * @return bool
	 */
	private static function is_valid_phone_number_id( string $phone_number_id ): bool {
		return (bool) preg_match( '/^[0-9]{5,25}$/', $phone_number_id );
	}

	/**
	 * Normalise a phone number to digits with the country code.
	 *
	 * Numbers typed with a leading plus or 00 are treated as international and
	 * only have the symbols removed. Local numbers (a leading zero, or 10 digits
	 * or fewer) get the country code added. The code comes from the argument
	 * or, when empty, from the Default Country Code setting. With no code
	 * available the digits are returned unchanged.
	 *
	 * @param string $raw          Phone number as entered.
	 * @param string $country_code Optional calling code, with or without plus.
	 * @return string Digits only, empty when the input has no digits.
	 */
	public static function normalize_phone( string $raw, string $country_code = '' ): string {
		$raw    = trim( $raw );
		$digits = preg_replace( '/[^0-9]/', '', $raw );

		if ( '' === $digits ) {
			return '';
		}

		if ( '+' === substr( $raw, 0, 1 ) ) {
			return $digits;
		}

		if ( 0 === strpos( $digits, '00' ) ) {
			return substr( $digits, 2 );
		}

		if ( '' === $country_code ) {
			$settings     = self::get_settings();
			$country_code = (string) ( $settings['default_country_code'] ?? '' );
		}

		$code = preg_replace( '/[^0-9]/', '', $country_code );
		if ( '' === $code ) {
			return $digits;
		}

		if ( 0 === strpos( $digits, '0' ) ) {
			return $code . ltrim( $digits, '0' );
		}

		if ( strlen( $digits ) <= 10 ) {
			return $code . $digits;
		}

		return $digits;
	}

	/**
	 * Make one template parameter acceptable to the Cloud API.
	 *
	 * Meta rejects parameters with new lines, tabs or four or more spaces in a
	 * row, rejects an empty string and limits the length to 1024 characters.
	 *
	 * @param string $part Raw parameter text.
	 * @return string
	 */
	private static function clean_template_param( string $part ): string {
		$part = preg_replace( '/[\r\n\t]+/', ' ', $part );
		$part = preg_replace( '/ {2,}/', ' ', $part );
		$part = trim( $part );

		if ( function_exists( 'mb_substr' ) ) {
			$part = mb_substr( $part, 0, 1024 );
		} elseif ( preg_match( '/^.{0,1024}/su', $part, $cut ) ) {
			// No mbstring: cut on a character boundary so the JSON stays valid.
			$part = $cut[0];
		}

		return '' !== $part ? $part : ' ';
	}

	/**
	 * Site name as plain text for WhatsApp messages and emails.
	 *
	 * The stored site title is HTML-escaped (an "&" is saved as "&amp;"), and
	 * WhatsApp shows text exactly as sent, so the entities are decoded here.
	 *
	 * @return string
	 */
	public static function get_site_name(): string {
		return wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES );
	}

	/**
	 * Message settings saved for one integration on the Integrations screen.
	 *
	 * @param string $slug Integration slug.
	 * @return array
	 */
	private static function get_integration_settings( string $slug ): array {
		$all = (array) get_option( 'capf_integration_settings', array() );
		return (array) ( $all[ $slug ] ?? array() );
	}

	/**
	 * Get configured message type: 'text' or 'template'.
	 *
	 * Defaults to 'text' to preserve existing behaviour for sites that
	 * haven't picked a value yet.
	 *
	 * @param string $slug Optional integration slug whose own setting wins.
	 * @return string
	 */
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

	/**
	 * Get the approved template name.
	 *
	 * @param string $slug Optional integration slug whose own setting wins.
	 * @return string
	 */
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

	/**
	 * Get template language.
	 *
	 * @param string $slug Slug.
	 * @return string
	 */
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

	/**
	 * Whether the template is sent without body variables.
	 *
	 * @param string $slug Optional integration slug whose own setting wins.
	 * @return bool
	 */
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
	 * IMPORTANT - WhatsApp 24-hour customer service window:
	 * Free-form "text" messages can ONLY be delivered if the recipient
	 * has messaged your business number within the last 24 hours.
	 * Outside that window, Meta will still accept the API call (you'll
	 * get a wamid back and the log will show "sent") but the message
	 * will silently fail to deliver. Use 'template' type to reliably
	 * reach customers outside the 24-hour window.
	 *
	 * @param string $to               Recipient phone (E.164 format, e.g. 919876543210).
	 * @param string $message          Plain text message. Used as the template's
	 *                                 body variable {{1}} when message_type is 'template'
	 *                                 and the template has a single body placeholder;
	 *                                 ignored if the template has no variables.
	 * @param string $integration_slug Optional integration whose message settings apply.
	 * @return array                   Response array with 'success' bool and 'response' string.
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
	 * Send a message using an already-resolved settings array - used by the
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
			$missing = empty( $token ) ? __( 'Access Token', 'captain-funnel' ) : __( 'Phone Number ID', 'captain-funnel' );
			return array(
				'success'  => false,
				'response' => sprintf(
					/* translators: %s: name of the missing credential */
					__( 'WhatsApp API credentials are not configured. Missing: %s. Please go to Captain Funnel → Settings and save your credentials.', 'captain-funnel' ),
					$missing
				),
				'fatal'    => true,
			);
		}

		if ( ! self::is_valid_phone_number_id( $phone_number_id ) ) {
			return array(
				'success'  => false,
				'response' => __( 'Phone Number ID must contain digits only. Please check it in Captain Funnel → Settings.', 'captain-funnel' ),
				'fatal'    => true,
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
	 * @param bool   $notify_expiry   Email the admin when the token has expired.
	 * @return array
	 */
	private static function send_text_message( string $to, string $message, string $token, string $phone_number_id, bool $notify_expiry = true ): array {
		$endpoint = self::API_BASE . $phone_number_id . '/messages';

		$body = wp_json_encode(
			array(
				'messaging_product' => 'whatsapp',
				'to'                => self::normalize_phone( $to ),
				'type'              => 'text',
				'text'              => array(
					'body' => wp_strip_all_tags( $message ),
				),
			)
		);

		return self::post_message( $endpoint, $body, $token, $notify_expiry );
	}

	/**
	 * Send an approved template message (deliverable outside the 24h window).
	 *
	 * @param string $to              Recipient phone.
	 * @param string $message         Body variable for {{1}} if the template expects one.
	 * @param string $token           Access token.
	 * @param string $phone_number_id Phone Number ID.
	 * @param array  $settings        template_name, template_language, template_no_variables (already resolved).
	 * @param bool   $notify_expiry   Email the admin when the token has expired.
	 * @return array
	 */
	private static function send_template_message_with_settings( string $to, string $message, string $token, string $phone_number_id, array $settings, bool $notify_expiry = true ): array {
		$template_name = sanitize_text_field( $settings['template_name'] ?? '' );

		if ( empty( $template_name ) ) {
			return array(
				'success'  => false,
				'response' => __( 'Message Type is set to "Template" but no Template Name is configured. Please go to Captain Funnel → Settings (or this named template\'s settings).', 'captain-funnel' ),
			);
		}

		$endpoint = self::API_BASE . $phone_number_id . '/messages';

		$template_payload = array(
			'name'     => $template_name,
			'language' => array(
				'code' => sanitize_text_field( $settings['template_language'] ?? 'en_US' ),
			),
		);

		// If user marked "Template has no variables", send bare template - no components.
		// This is required for templates like 'hello_world' that have zero placeholders.
		// If variables are expected, split message by | to support multiple variables:
		// "Hello {name}|{phone}" → {{1}} = name, {{2}} = phone.
		if ( empty( $settings['template_no_variables'] ) && '' !== trim( wp_strip_all_tags( $message ) ) ) {
			$raw_parts  = explode( '|', wp_strip_all_tags( $message ) );
			$parameters = array();
			foreach ( $raw_parts as $part ) {
				$part = self::clean_template_param( $part );
				// Keep the position even when a variable resolved empty -
				// dropping it here shifts every parameter after it out of
				// place and causes Meta's "(#132000) Number of parameters
				// does not match the expected number of params" error.
				// WhatsApp also rejects a literal empty string, so fall
				// back to a single space rather than omitting the entry.
				$parameters[] = array(
					'type' => 'text',
					'text' => $part,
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
				'to'                => self::normalize_phone( $to ),
				'type'              => 'template',
				'template'          => $template_payload,
			)
		);

		return self::post_message( $endpoint, $body, $token, $notify_expiry );
	}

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

	/**
	 * Shared POST helper for both text and template sends.
	 *
	 * @param string $endpoint      Full API endpoint URL.
	 * @param string $body          JSON-encoded request body.
	 * @param string $token         Access token.
	 * @param bool   $notify_expiry Email the admin when the token has expired.
	 * @return array
	 */
	private static function post_message( string $endpoint, string $body, string $token, bool $notify_expiry = true ): array {
		$attempt  = 0;
		$last_err = '';

		while ( $attempt <= self::MAX_RETRIES ) {
			// Exponential back-off: 0s, 2s, 4s.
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
				++$attempt;
				continue;
			}

			$code          = (int) wp_remote_retrieve_response_code( $response );
			$response_body = wp_remote_retrieve_body( $response );

			// Success.
			if ( 200 === $code ) {
				$decoded = json_decode( $response_body, true );
				$wamid   = (string) ( $decoded['messages'][0]['id'] ?? '' );

				// Dispatch single hook in the shared sender for recording outbound messages.
				try {
					$req_body = json_decode( $body, true );
					$to_num   = (string) ( $req_body['to'] ?? '' );
					$type_val = (string) ( $req_body['type'] ?? 'text' );
					$preview  = '';

					if ( 'text' === $type_val ) {
						$preview = (string) ( $req_body['text']['body'] ?? '' );
					} elseif ( 'template' === $type_val ) {
						$tmpl_name = (string) ( $req_body['template']['name'] ?? '' );
						$params    = array();
						if ( ! empty( $req_body['template']['components'] ) ) {
							foreach ( (array) $req_body['template']['components'] as $comp ) {
								if ( 'body' === ( $comp['type'] ?? '' ) && ! empty( $comp['parameters'] ) ) {
									foreach ( (array) $comp['parameters'] as $p ) {
										$params[] = $p['text'] ?? '';
									}
								}
							}
						}
						$preview = $params ? implode( ' | ', $params ) : '[Template: ' . $tmpl_name . ']';
					}

					$source = self::determine_current_source();

					do_action(
						'capf_whatsapp_message_dispatched',
						array(
							'to'       => $to_num,
							'body'     => $preview,
							'msg_type' => $type_val,
							'wamid'    => $wamid,
							'source'   => $source,
							'status'   => 'sent',
						)
					);
				} catch ( \Throwable $e ) {
					// Failure to record must never break or delay a send.
				}

				return array(
					'success'  => true,
					'response' => $response_body,
					'wamid'    => $wamid,
				);
			}

			// Retryable error (rate limit / server error).
			if ( in_array( $code, self::RETRYABLE_CODES, true ) ) {
				$last_err = 'HTTP ' . $code;
				++$attempt;
				continue;
			}

			// Non-retryable - parse error and return immediately.
			$decoded    = json_decode( $response_body, true );
			$api_msg    = $decoded['error']['message'] ?? $response_body;
			$error_code = (int) ( $decoded['error']['code'] ?? 0 );

			// Token expired - notify admin by email.
			if ( 190 === $error_code ) {
				$api_msg = __( 'Access Token expired or invalid. Please generate a new token.', 'captain-funnel' );

				// The expiry email points at the global token in Settings, so
				// only send it when the failing request used that token.
				if ( $notify_expiry ) {
					self::maybe_notify_token_expiry();
				}
			}

			return array(
				'success'    => false,
				'response'   => $api_msg,
				'error_code' => $error_code,
				'fatal'      => ( 190 === $error_code ),
			);
		}

		// All retries exhausted.
		return array(
			'success'  => false,
			'response' => sprintf(
				/* translators: 1: number of attempts, 2: last error message */
				__( 'Failed after %1$d attempts. Last error: %2$s', 'captain-funnel' ),
				self::MAX_RETRIES + 1,
				$last_err
			),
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

		$site = self::get_site_name();
		wp_mail(
			get_option( 'admin_email' ),
			sprintf(
				/* translators: %s: site name */
				__( '[%s] WhatsApp Token Expired - Action Required', 'captain-funnel' ),
				$site
			),
			sprintf(
				/* translators: 1: site name, 2: Captain Funnel settings URL */
				__( "Hello,\n\nYour WhatsApp Cloud API token for %1\$s has expired.\nMessages are NOT being sent.\n\nUpdate it here:\n%2\$s\n\n-- Captain Funnel", 'captain-funnel' ),
				$site,
				admin_url( 'admin.php?page=capf-dashboard#/settings' )
			)
		);
	}

	/**
	 * Send a message using EXPLICIT credentials/template settings instead of
	 * the global plugin Settings or a per-integration lookup.
	 *
	 * Used by Bulk Broadcasts (Captain Funnel → Broadcasts), where each broadcast
	 * campaign can either use the global WhatsApp connection or its own
	 * separate Access Token / Phone Number ID / Business Account ID - e.g.
	 * when a different WhatsApp Business app/number (and its own Meta
	 * billing) should be used just for that campaign.
	 *
	 * @param string $to      Recipient phone (E.164, no plus, e.g. 919876543210).
	 * @param string $message Body text - used as template {{1}}/{{2}}… variables
	 *                        (pipe-separated) when message_type is 'template',
	 *                        or as the literal text body otherwise.
	 * @param array  $creds   Credentials and template settings: access_token,
	 *                        phone_number_id, message_type ('template' by
	 *                        default, or 'text'), template_name,
	 *                        template_language (e.g. en_US),
	 *                        template_no_variables (send the bare template)
	 *                        and notify_expiry (email the admin on an
	 *                        expired token).
	 * @return array Response array with 'success' bool and 'response' string.
	 */
	public static function send_broadcast_message( string $to, string $message, array $creds ): array {
		$token           = sanitize_text_field( $creds['access_token'] ?? '' );
		$phone_number_id = sanitize_text_field( $creds['phone_number_id'] ?? '' );

		if ( empty( $token ) || empty( $phone_number_id ) ) {
			$missing = empty( $token ) ? __( 'Access Token', 'captain-funnel' ) : __( 'Phone Number ID', 'captain-funnel' );
			return array(
				'success'  => false,
				'response' => sprintf(
					/* translators: %s: name of the missing credential */
					__( 'WhatsApp API credentials are not configured for this broadcast. Missing: %s.', 'captain-funnel' ),
					$missing
				),
				'fatal'    => true,
			);
		}

		$phone_number_id = trim( $phone_number_id );
		if ( ! self::is_valid_phone_number_id( $phone_number_id ) ) {
			return array(
				'success'  => false,
				'response' => __( 'Phone Number ID must contain digits only.', 'captain-funnel' ),
				'fatal'    => true,
			);
		}

		$notify_expiry = ! empty( $creds['notify_expiry'] );

		$message_type = ( 'text' === ( $creds['message_type'] ?? 'template' ) ) ? 'text' : 'template';

		self::$current_source = 'broadcast';
		try {
			if ( 'text' === $message_type ) {
				return self::send_text_message( $to, $message, $token, $phone_number_id, $notify_expiry );
			}

			if ( '' === trim( (string) ( $creds['template_name'] ?? '' ) ) ) {
				return array(
					'success'  => false,
					'response' => __( 'No Template Name configured for this broadcast.', 'captain-funnel' ),
				);
			}

			return self::send_template_message_with_settings( $to, $message, $token, $phone_number_id, $creds, $notify_expiry );
		} finally {
			self::$current_source = '';
		}
	}

	/**
	 * Test API connection with saved credentials.
	 *
	 * @return array
	 */
	public static function test_connection(): array {
		$settings = self::get_settings();
		return self::test_connection_with(
			sanitize_text_field( $settings['access_token'] ?? '' ),
			sanitize_text_field( $settings['phone_number_id'] ?? '' )
		);
	}

	/**
	 * Test with explicitly provided credentials (live form values).
	 *
	 * Uses the Phone Number ID GET endpoint - only requires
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

		$phone_number_id = trim( $phone_number_id );
		if ( ! self::is_valid_phone_number_id( $phone_number_id ) ) {
			return array(
				'success' => false,
				'message' => __( 'Phone Number ID must contain digits only.', 'captain-funnel' ),
			);
		}

		// ── Step 1: Check token expiry via Meta debug endpoint ───────────────────
		// Use POST exclusively so token is never exposed in URL query parameters or access logs.
		$debug_response = wp_remote_post(
			self::API_BASE . 'debug_token',
			array(
				'headers' => array( 'Authorization' => 'Bearer ' . $token ),
				'body'    => array( 'input_token' => $token ),
				'timeout' => 10,
			)
		);

		$token_info     = array(
			'expires_at' => 0,
			'is_valid'   => true,
			'type'       => 'unknown',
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
			$name  = sanitize_text_field( $body['verified_name'] ?? '' );
			$phone = sanitize_text_field( $body['display_phone_number'] ?? '' );

			// ── Build token status message ────────────────────────────────────────
			$token_status = '';
			$expires_at   = $token_info['expires_at'];

			if ( 0 === $expires_at ) {
				// expires_at = 0 means NEVER expires (permanent/system user token).
				$token_status = __( 'Token: Never expires (Permanent)', 'captain-funnel' );
			} else {
				$now        = time();
				$diff       = $expires_at - $now;
				$token_type = $token_info['type'];

				if ( $diff <= 0 ) {
					$token_status = __( 'Token: EXPIRED - please generate a new token.', 'captain-funnel' );
				} elseif ( $diff < 3600 ) {
					// Less than 1 hour.
					$mins         = round( $diff / 60 );
					$token_status = sprintf( /* translators: %d: number of minutes */ __( 'Token expires in %d minutes - update soon.', 'captain-funnel' ), $mins );
				} elseif ( $diff < 86400 ) {
					// Less than 24 hours.
					$hours        = round( $diff / 3600 );
					$token_status = sprintf( /* translators: %d: number of hours */ __( 'Token expires in %d hours - update soon.', 'captain-funnel' ), $hours );
				} elseif ( $diff < 604800 ) {
					// Less than 7 days.
					$days         = round( $diff / 86400 );
					$token_status = sprintf( /* translators: %d: number of days */ __( 'Token expires in %d days', 'captain-funnel' ), $days );
				} else {
					$date         = wp_date( get_option( 'date_format' ), $expires_at );
					$days         = round( $diff / 86400 );
					$token_status = sprintf( /* translators: 1: number of days, 2: expiry date string */ __( 'Token valid for %1$d days (expires %2$s)', 'captain-funnel' ), $days, $date );
				}
			}

			$base_msg = ! empty( $name )
				? sprintf( /* translators: 1: business name, 2: phone number */ __( 'Connected. Business: %1$s | Phone: %2$s', 'captain-funnel' ), $name, $phone )
				: __( 'Connection successful.', 'captain-funnel' );

			return array(
				'success' => true,
				'message' => $base_msg . ' | ' . $token_status,
			);
		}

		// ── Connection failed - check if token expired ────────────────────────────
		$api_error  = sanitize_text_field( $body['error']['message'] ?? '' );
		$error_code = (int) ( $body['error']['code'] ?? 0 );

		// Error 190 = token expired / invalid.
		if ( 190 === $error_code ) {
			$expires_at = $token_info['expires_at'];
			if ( $expires_at > 0 && $expires_at < time() ) {
				$date    = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $expires_at );
				$message = sprintf(
					/* translators: %s: token expiry date and time */
					__( 'Token expired on %s. Go to Meta Business Manager → System Users → Generate New Token.', 'captain-funnel' ),
					$date
				);
			} else {
				$message = __( 'Token is invalid or expired. Go to Meta Business Manager → System Users → Generate New Token.', 'captain-funnel' );
			}
			return array(
				'success' => false,
				'message' => $message,
			);
		}

		$message = $api_error
			? $api_error
			: __( 'Connection failed. Please check your credentials.', 'captain-funnel' );

		return array(
			'success' => false,
			'message' => $message,
		);
	}

	/**
	 * Send a free-form text message from the Inbox using global credentials.
	 *
	 * Returns array with success, response, and wamid.
	 *
	 * @param string $to      Recipient phone number.
	 * @param string $message Text message body.
	 * @return array
	 */
	public static function send_inbox_text( string $to, string $message ): array {
		self::$current_source = 'inbox';
		try {
			return self::send_with_settings(
				$to,
				$message,
				array(
					'message_type'          => 'text',
					'template_name'         => '',
					'template_language'     => 'en_US',
					'template_no_variables' => true,
				)
			);
		} finally {
			self::$current_source = '';
		}
	}

	/**
	 * Alias for send_inbox_text.
	 *
	 * @param string $to      Recipient phone number.
	 * @param string $message Text message body.
	 * @return array
	 */
	public static function send_freeform_text( string $to, string $message ): array {
		return self::send_inbox_text( $to, $message );
	}

	/**
	 * Send an approved template message from the Inbox using global credentials.
	 *
	 * Returns array with success, response, and wamid.
	 *
	 * @param string       $to            Recipient phone number.
	 * @param string       $template_name Name of the Meta-approved template.
	 * @param string       $language      Template language code (e.g. 'en_US').
	 * @param string|array $variables     Parameters as array or comma/pipe separated string.
	 * @return array
	 */
	public static function send_inbox_template( string $to, string $template_name, string $language = 'en_US', $variables = '' ): array {
		self::$current_source = 'inbox';

		$vars_string = '';
		if ( is_array( $variables ) ) {
			$vars_string = implode( '|', array_map( 'strval', $variables ) );
		} else {
			$vars_string = trim( (string) $variables );
			// If comma-separated without pipes, convert to pipe format for parameter splitting.
			if ( false !== strpos( $vars_string, ',' ) && false === strpos( $vars_string, '|' ) ) {
				$parts       = array_map( 'trim', explode( ',', $vars_string ) );
				$vars_string = implode( '|', $parts );
			}
		}

		$no_vars = ( '' === trim( $vars_string ) );

		try {
			return self::send_with_settings(
				$to,
				$vars_string,
				array(
					'message_type'          => 'template',
					'template_name'         => sanitize_text_field( $template_name ),
					'template_language'     => sanitize_text_field( $language ? $language : 'en_US' ),
					'template_no_variables' => $no_vars,
				)
			);
		} finally {
			self::$current_source = '';
		}
	}

	/**
	 * Alias for send_inbox_template.
	 *
	 * @param string       $to            Recipient phone.
	 * @param string       $template_name Template name.
	 * @param string       $language      Language code.
	 * @param string|array $variables     Variables.
	 * @return array
	 */
	public static function send_template( string $to, string $template_name, string $language = 'en_US', $variables = '' ): array {
		return self::send_inbox_template( $to, $template_name, $language, $variables );
	}
}
