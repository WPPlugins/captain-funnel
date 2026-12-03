<?php
/**
 * WhatsApp Cloud API Webhook Handler.
 *
 * Handles Meta webhook verification (GET) and inbound events (POST).
 *
 * @package captain-funnel
 * @license     GPL-2.0-or-later https://www.gnu.org/licenses/gpl-2.0.html
 * @copyright   Copyright (C) 2024 devangvachheta
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class CAPF_Webhook
 */
class CAPF_Webhook {

	/**
	 * Register the REST API route: capf/v1/webhook.
	 *
	 * @return void
	 */
	public static function register_routes(): void {
		register_rest_route(
			'capf/v1',
			'/webhook',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( __CLASS__, 'handle_verification' ),
					'permission_callback' => '__return_true',
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( __CLASS__, 'handle_incoming' ),
					'permission_callback' => '__return_true',
				),
			)
		);
	}

	/**
	 * Meta webhook verification challenge (GET).
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|void
	 */
	public static function handle_verification( WP_REST_Request $request ) {
		$settings = CAPF_WhatsApp_API::get_settings();

		// Webhook must do nothing when Inbox toggle is off.
		if ( empty( $settings['inbox_enabled'] ) ) {
			return new WP_REST_Response( array( 'error' => 'Inbox is disabled.' ), 403 );
		}

		// Support both dot and underscore query parameter syntax from Meta / PHP.
		$mode         = $request->get_param( 'hub.mode' ) ?? $request->get_param( 'hub_mode' ) ?? ( $_GET['hub_mode'] ?? ( $_GET['hub.mode'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$verify_token = $request->get_param( 'hub.verify_token' ) ?? $request->get_param( 'hub_verify_token' ) ?? ( $_GET['hub_verify_token'] ?? ( $_GET['hub.verify_token'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$challenge    = $request->get_param( 'hub.challenge' ) ?? $request->get_param( 'hub_challenge' ) ?? ( $_GET['hub_challenge'] ?? ( $_GET['hub.challenge'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		$stored_token = (string) ( $settings['webhook_verify_token'] ?? '' );

		if ( 'subscribe' === $mode && ! empty( $stored_token ) && hash_equals( $stored_token, (string) $verify_token ) ) {
			// Plain text HTTP 200 response required by Meta (not JSON-encoded).
			header( 'Content-Type: text/plain; charset=utf-8' );
			status_header( 200 );
			echo esc_html( (string) $challenge );
			exit;
		}

		return new WP_REST_Response( array( 'error' => 'Verification failed.' ), 403 );
	}

	/**
	 * Meta webhook payload handler (POST).
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public static function handle_incoming( WP_REST_Request $request ): WP_REST_Response {
		$settings = CAPF_WhatsApp_API::get_settings();

		// Do nothing when Inbox toggle is off. Return 200 so Meta does not retry/disable webhook.
		if ( empty( $settings['inbox_enabled'] ) ) {
			return new WP_REST_Response( array( 'status' => 'ignored', 'reason' => 'inbox_disabled' ), 200 );
		}

		$raw_body = $request->get_body();

		// Body size limit (max 1 MB).
		if ( strlen( $raw_body ) > 1048576 ) {
			return new WP_REST_Response( array( 'error' => 'Payload too large.' ), 403 );
		}

		// App Secret verification via HMAC SHA256.
		$raw_secret = (string) ( $settings['app_secret'] ?? '' );
		$app_secret = ( 0 === strpos( $raw_secret, 'capf_enc:' ) )
			? CAPF_WhatsApp_API::decrypt_token( $raw_secret )
			: $raw_secret;
		if ( empty( $app_secret ) ) {
			return new WP_REST_Response( array( 'error' => 'App Secret not configured.' ), 403 );
		}

		$signature = $request->get_header( 'x_hub_signature_256' ) ?? $request->get_header( 'X-Hub-Signature-256' ) ?? ( $_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? '' );

		if ( empty( $signature ) || 0 !== strpos( $signature, 'sha256=' ) ) {
			return new WP_REST_Response( array( 'error' => 'Invalid or missing signature header.' ), 403 );
		}

		$sig_hash      = substr( $signature, 7 );
		$expected_hash = hash_hmac( 'sha256', $raw_body, $app_secret );

		if ( ! hash_equals( $expected_hash, $sig_hash ) ) {
			return new WP_REST_Response( array( 'error' => 'Signature verification failed.' ), 403 );
		}

		$payload = json_decode( $raw_body, true );
		if ( ! is_array( $payload ) ) {
			return new WP_REST_Response( array( 'status' => 'invalid_json' ), 200 );
		}

		// Process entry changes.
		if ( ! empty( $payload['entry'] ) && is_array( $payload['entry'] ) ) {
			foreach ( $payload['entry'] as $entry ) {
				if ( empty( $entry['changes'] ) || ! is_array( $entry['changes'] ) ) {
					continue;
				}

				foreach ( $entry['changes'] as $change ) {
					$val = $change['value'] ?? array();
					if ( ! is_array( $val ) ) {
						continue;
					}

					// Phone Number ID Isolation: If configured, ignore changes for other phone numbers.
					$configured_phone_id = trim( (string) ( $settings['phone_number_id'] ?? '' ) );
					$incoming_phone_id   = trim( (string) ( $val['metadata']['phone_number_id'] ?? '' ) );
					if ( ! empty( $configured_phone_id ) && ! empty( $incoming_phone_id ) && $configured_phone_id !== $incoming_phone_id ) {
						continue;
					}

					// Build contacts profile map by wa_id.
					$contacts_map = array();
					if ( ! empty( $val['contacts'] ) && is_array( $val['contacts'] ) ) {
						foreach ( $val['contacts'] as $contact ) {
							$c_wa_id = CAPF_Inbox::normalize_wa_id( (string) ( $contact['wa_id'] ?? '' ) );
							if ( ! empty( $c_wa_id ) ) {
								$contacts_map[ $c_wa_id ] = array(
									'name' => (string) ( $contact['profile']['name'] ?? '' ),
								);
							}
						}
					}

					// 1. Process inbound messages.
					if ( ! empty( $val['messages'] ) && is_array( $val['messages'] ) ) {
						foreach ( $val['messages'] as $msg ) {
							self::process_inbound_message( $msg, $contacts_map );
						}
					}

					// 2. Process outbound message status receipts.
					if ( ! empty( $val['statuses'] ) && is_array( $val['statuses'] ) ) {
						foreach ( $val['statuses'] as $status_item ) {
							self::process_status_update( $status_item );
						}
					}
				}
			}
		}

		return new WP_REST_Response( array( 'success' => true ), 200 );
	}

	/**
	 * Process a single inbound message item.
	 *
	 * @param array $msg          Message payload item.
	 * @param array $contacts_map Profile map by wa_id.
	 * @return void
	 */
	private static function process_inbound_message( array $msg, array $contacts_map ): void {
		$wamid = sanitize_text_field( $msg['id'] ?? '' );
		$from  = CAPF_Inbox::normalize_wa_id( (string) ( $msg['from'] ?? '' ) );
		$type  = sanitize_key( $msg['type'] ?? 'text' );
		$ts    = ! empty( $msg['timestamp'] ) ? (int) $msg['timestamp'] : time();

		if ( empty( $wamid ) || empty( $from ) ) {
			return;
		}

		$body     = '';
		$media_id = null;

		switch ( $type ) {
			case 'text':
				$body = (string) ( $msg['text']['body'] ?? '' );
				break;

			case 'image':
				$media_id = $msg['image']['id'] ?? null;
				$caption  = trim( (string) ( $msg['image']['caption'] ?? '' ) );
				$body     = $caption !== '' ? '[Image] ' . $caption : '[Image]';
				break;

			case 'video':
				$media_id = $msg['video']['id'] ?? null;
				$caption  = trim( (string) ( $msg['video']['caption'] ?? '' ) );
				$body     = $caption !== '' ? '[Video] ' . $caption : '[Video]';
				break;

			case 'audio':
				$media_id = $msg['audio']['id'] ?? null;
				$body     = '[Audio]';
				break;

			case 'document':
				$media_id = $msg['document']['id'] ?? null;
				$filename = trim( (string) ( $msg['document']['filename'] ?? '' ) );
				$caption  = trim( (string) ( $msg['document']['caption'] ?? '' ) );
				$prefix   = $filename !== '' ? '[Document: ' . $filename . ']' : '[Document]';
				$body     = $caption !== '' ? $prefix . ' ' . $caption : $prefix;
				break;

			case 'sticker':
				$media_id = $msg['sticker']['id'] ?? null;
				$body     = '[Sticker]';
				break;

			case 'location':
				$loc      = $msg['location'] ?? array();
				$loc_name = $loc['name'] ?? ( ( $loc['latitude'] ?? '' ) . ', ' . ( $loc['longitude'] ?? '' ) );
				$body     = '[Location: ' . $loc_name . ']';
				break;

			case 'button':
				$btn_text = $msg['button']['text'] ?? '';
				$body     = '[Button: ' . $btn_text . ']';
				break;

			case 'interactive':
				$interactive = $msg['interactive'] ?? array();
				$reply_type  = $interactive['type'] ?? '';
				$title       = $interactive[ $reply_type ]['title'] ?? ( $interactive[ $reply_type ]['id'] ?? '' );
				$body        = '[Interactive: ' . $title . ']';
				break;

			case 'reaction':
				$emoji = $msg['reaction']['emoji'] ?? '';
				$body  = '[Reaction: ' . $emoji . ']';
				break;

			default:
				$body = '[' . ucfirst( $type ) . ']';
				break;
		}

		$contact_info = $contacts_map[ $from ] ?? array();

		CAPF_Inbox::record_inbound_message(
			array(
				'id'        => $wamid,
				'from'      => $from,
				'type'      => $type,
				'body'      => $body,
				'media_id'  => $media_id,
				'timestamp' => $ts,
			),
			$contact_info
		);
	}

	/**
	 * Process a single outbound status update receipt.
	 *
	 * @param array $status_item Status payload item.
	 * @return void
	 */
	private static function process_status_update( array $status_item ): void {
		$wamid  = sanitize_text_field( $status_item['id'] ?? '' );
		$status = sanitize_key( $status_item['status'] ?? '' );

		if ( empty( $wamid ) || empty( $status ) ) {
			return;
		}

		$error_text = '';
		if ( 'failed' === $status && ! empty( $status_item['errors'] ) && is_array( $status_item['errors'] ) ) {
			$err_parts = array();
			foreach ( $status_item['errors'] as $err ) {
				$code    = $err['code'] ?? '';
				$title   = $err['title'] ?? ( $err['message'] ?? '' );
				$details = $err['error_data']['details'] ?? '';
				$part    = $code ? "[#{$code}] {$title}" : $title;
				if ( $details ) {
					$part .= " ({$details})";
				}
				$err_parts[] = $part;
			}
			$error_text = implode( '; ', $err_parts );
		}

		CAPF_Inbox::record_status_update( $wamid, $status, $error_text );
	}
}
