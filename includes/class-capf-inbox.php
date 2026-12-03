<?php
/**
 * WhatsApp Inbox handler - manages conversations, messages, and retention.
 *
 * @package captain-funnel
 * @license     GPL-2.0-or-later https://www.gnu.org/licenses/gpl-2.0.html
 * @copyright   Copyright (C) 2024 devangvachheta
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class CAPF_Inbox
 */
class CAPF_Inbox {

	/**
	 * Get table name for conversations.
	 *
	 * @return string
	 */
	public static function get_conversations_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'capf_conversations';
	}

	/**
	 * Get table name for messages.
	 *
	 * @return string
	 */
	public static function get_messages_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'capf_messages';
	}

	/**
	 * Normalize phone digits to wa_id.
	 *
	 * @param string $raw Raw phone number.
	 * @return string Digits only.
	 */
	public static function normalize_wa_id( string $raw ): string {
		return preg_replace( '/[^0-9]/', '', $raw );
	}

	/**
	 * Get or create a conversation by customer WhatsApp ID (phone digits).
	 *
	 * @param string $wa_id        Digits only phone number.
	 * @param string $contact_name Optional profile name.
	 * @return object|null Conversation row object or null on failure.
	 */
	public static function get_or_create_conversation( string $wa_id, string $contact_name = '' ) {
		global $wpdb;

		$wa_id = self::normalize_wa_id( $wa_id );
		if ( empty( $wa_id ) ) {
			return null;
		}

		$table = self::get_conversations_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$conv = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE wa_id = %s LIMIT 1', $table, $wa_id )
		);

		if ( $conv ) {
			if ( ! empty( $contact_name ) && ( empty( $conv->contact_name ) || $conv->contact_name === $conv->wa_id ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->update(
					$table,
					array( 'contact_name' => sanitize_text_field( $contact_name ) ),
					array( 'id' => $conv->id ),
					array( '%s' ),
					array( '%d' )
				);
				$conv->contact_name = sanitize_text_field( $contact_name );
			}
			return $conv;
		}

		$display_name = ! empty( $contact_name ) ? sanitize_text_field( $contact_name ) : $wa_id;
		$now          = current_time( 'mysql' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$inserted = $wpdb->insert(
			$table,
			array(
				'wa_id'                => $wa_id,
				'contact_name'         => $display_name,
				'last_message_at'      => $now,
				'last_inbound_at'      => null,
				'last_message_preview' => '',
				'unread_count'         => 0,
				'created_at'           => $now,
			),
			array( '%s', '%s', '%s', null, '%s', '%d', '%s' )
		);

		if ( false === $inserted ) {
			return null;
		}

		$conv_id = (int) $wpdb->insert_id;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		return $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE id = %d LIMIT 1', $table, $conv_id )
		);
	}

	/**
	 * Record an inbound message from Meta webhook.
	 *
	 * Idempotent: duplicate wa_message_id is skipped.
	 *
	 * @param array $msg_data     Parsed message data (id, from, type, body, media_id, timestamp).
	 * @param array $contact_data Optional contact profile data (name).
	 * @return int|false Message row ID, 0 if duplicate, or false on error.
	 */
	public static function record_inbound_message( array $msg_data, array $contact_data = array() ) {
		global $wpdb;

		$wa_id         = self::normalize_wa_id( (string) ( $msg_data['from'] ?? '' ) );
		$wa_message_id = sanitize_text_field( $msg_data['id'] ?? '' );

		if ( empty( $wa_id ) || empty( $wa_message_id ) ) {
			return false;
		}

		$conv_table = self::get_conversations_table();
		$msg_table  = self::get_messages_table();

		// Idempotency check.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$existing = $wpdb->get_var(
			$wpdb->prepare( 'SELECT id FROM %i WHERE wa_message_id = %s LIMIT 1', $msg_table, $wa_message_id )
		);
		if ( ! empty( $existing ) ) {
			return 0; // Already recorded.
		}

		$contact_name = sanitize_text_field( $contact_data['name'] ?? '' );
		$conv         = self::get_or_create_conversation( $wa_id, $contact_name );
		if ( ! $conv ) {
			return false;
		}

		$msg_type = sanitize_key( $msg_data['type'] ?? 'text' );
		$body     = wp_strip_all_tags( (string) ( $msg_data['body'] ?? '' ) );
		$media_id = ! empty( $msg_data['media_id'] ) ? sanitize_text_field( $msg_data['media_id'] ) : null;
		$msg_time = ! empty( $msg_data['timestamp'] ) ? wp_date( 'Y-m-d H:i:s', (int) $msg_data['timestamp'] ) : current_time( 'mysql' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$inserted = $wpdb->insert(
			$msg_table,
			array(
				'conversation_id' => $conv->id,
				'wa_message_id'   => $wa_message_id,
				'direction'       => 'in',
				'msg_type'        => $msg_type,
				'body'            => $body,
				'media_id'        => $media_id,
				'status'          => 'received',
				'error_text'      => null,
				'source'          => 'webhook',
				'created_at'      => $msg_time,
			),
			array( '%d', '%s', '%s', '%s', '%s', '%s', '%s', null, '%s', '%s' )
		);

		if ( false === $inserted ) {
			return false;
		}

		$msg_id  = (int) $wpdb->insert_id;
		$preview = function_exists( 'mb_substr' ) ? mb_substr( $body, 0, 100 ) : substr( $body, 0, 100 );

		// Update conversation: last_message_at, last_inbound_at, last_message_preview, unread_count + 1.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET last_message_at = %s, last_inbound_at = %s, last_message_preview = %s, unread_count = unread_count + 1 WHERE id = %d',
				$conv_table,
				$msg_time,
				$msg_time,
				$preview,
				$conv->id
			)
		);

		return $msg_id;
	}

	/**
	 * Update message delivery status from Meta status webhook.
	 *
	 * @param string $wa_message_id Meta message ID.
	 * @param string $status        Status: sent, delivered, read, failed.
	 * @param string $error_text    Optional error detail string.
	 * @return bool
	 */
	public static function record_status_update( string $wa_message_id, string $status, string $error_text = '' ): bool {
		global $wpdb;

		$wa_message_id = sanitize_text_field( $wa_message_id );
		$status        = sanitize_key( $status );

		if ( empty( $wa_message_id ) || empty( $status ) ) {
			return false;
		}

		$valid_statuses = array( 'sent', 'delivered', 'read', 'failed' );
		if ( ! in_array( $status, $valid_statuses, true ) ) {
			return false;
		}

		$table = self::get_messages_table();

		// Check current status to avoid backwards regression (e.g. delivered after read).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$current = $wpdb->get_var(
			$wpdb->prepare( 'SELECT status FROM %i WHERE wa_message_id = %s LIMIT 1', $table, $wa_message_id )
		);

		if ( null === $current ) {
			return false;
		}

		if ( 'read' === $current && in_array( $status, array( 'sent', 'delivered' ), true ) ) {
			return true; // Keep 'read' status.
		}

		$data   = array( 'status' => $status );
		$format = array( '%s' );

		if ( 'failed' === $status && ! empty( $error_text ) ) {
			$data['error_text'] = sanitize_textarea_field( $error_text );
			$format[]           = '%s';
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$updated = $wpdb->update(
			$table,
			$data,
			array( 'wa_message_id' => $wa_message_id ),
			$format,
			array( '%s' )
		);

		return false !== $updated;
	}

	/**
	 * Single shared listener to record outbound messages sent by any feature.
	 *
	 * Hooked to 'capf_whatsapp_message_dispatched'.
	 * Never throws or fails the caller.
	 *
	 * @param array $data Outbound message data: to, body, msg_type, wamid, source, status.
	 * @return void
	 */
	public static function record_outbound_message( array $data ): void {
		try {
			$settings = CAPF_WhatsApp_API::get_settings();
			if ( empty( $settings['inbox_enabled'] ) ) {
				return;
			}

			global $wpdb;

			$to            = (string) ( $data['to'] ?? '' );
			$wa_id         = self::normalize_wa_id( $to );
			$wa_message_id = ! empty( $data['wamid'] ) ? sanitize_text_field( $data['wamid'] ) : null;

			if ( empty( $wa_id ) ) {
				return;
			}

			// Don't record duplicate if wa_message_id already exists.
			if ( ! empty( $wa_message_id ) ) {
				$msg_table = self::get_messages_table();
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$exists = $wpdb->get_var(
					$wpdb->prepare( 'SELECT id FROM %i WHERE wa_message_id = %s LIMIT 1', $msg_table, $wa_message_id )
				);
				if ( ! empty( $exists ) ) {
					return;
				}
			}

			$conv = self::get_or_create_conversation( $wa_id );
			if ( ! $conv ) {
				return;
			}

			$msg_table  = self::get_messages_table();
			$conv_table = self::get_conversations_table();

			$body     = (string) ( $data['body'] ?? '' );
			$msg_type = sanitize_key( $data['msg_type'] ?? 'text' );
			$source   = sanitize_key( $data['source'] ?? 'inbox' );
			$status   = sanitize_key( $data['status'] ?? 'sent' );
			$now      = current_time( 'mysql' );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$wpdb->insert(
				$msg_table,
				array(
					'conversation_id' => $conv->id,
					'wa_message_id'   => $wa_message_id,
					'direction'       => 'out',
					'msg_type'        => $msg_type,
					'body'            => $body,
					'media_id'        => null,
					'status'          => $status,
					'error_text'      => null,
					'source'          => $source,
					'created_at'      => $now,
				),
				array( '%d', '%s', '%s', '%s', '%s', null, '%s', null, '%s', '%s' )
			);

			$preview = function_exists( 'mb_substr' ) ? mb_substr( $body, 0, 100 ) : substr( $body, 0, 100 );

			// Update conversation last_message_at and last_message_preview.
			// Outbound messages DO NOT change last_inbound_at or unread_count.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET last_message_at = %s, last_message_preview = %s WHERE id = %d',
					$conv_table,
					$now,
					$preview,
					$conv->id
				)
			);
		} catch ( \Throwable $e ) {
			// Fail-safe: recording outbound message must NEVER interrupt or break sends.
		}
	}

	/**
	 * Calculate 24-hour customer service window status for a conversation.
	 *
	 * Uses site timezone to parse stored datetime and compares against current time,
	 * returning ISO-8601 string to avoid double timezone offset in browsers.
	 *
	 * @param string|null $last_inbound_at MySQL datetime string.
	 * @return array{window_open: bool, window_expires_at: string|null}
	 */
	public static function get_window_status( ?string $last_inbound_at ): array {
		if ( empty( $last_inbound_at ) ) {
			return array(
				'window_open'       => false,
				'window_expires_at' => null,
			);
		}

		$dt    = date_create( $last_inbound_at, wp_timezone() );
		$epoch = $dt ? $dt->getTimestamp() : 0;

		if ( $epoch <= 0 ) {
			return array(
				'window_open'       => false,
				'window_expires_at' => null,
			);
		}

		$diff        = time() - $epoch;
		$window_open = ( $diff >= 0 && $diff < DAY_IN_SECONDS );

		return array(
			'window_open'       => $window_open,
			'window_expires_at' => $window_open ? wp_date( 'c', $epoch + DAY_IN_SECONDS ) : null,
		);
	}

	/**
	 * Get paginated conversation list.
	 *
	 * @param array $args Options: search, unread_only, per_page, paged.
	 * @return array
	 */
	public static function get_conversations( array $args = array() ): array {
		global $wpdb;

		$table = self::get_conversations_table();

		$search      = sanitize_text_field( $args['search'] ?? '' );
		$unread_only = ! empty( $args['unread_only'] );
		$per_page    = max( 1, min( 100, (int) ( $args['per_page'] ?? 20 ) ) );
		$paged       = max( 1, (int) ( $args['paged'] ?? 1 ) );
		$offset      = ( $paged - 1 ) * $per_page;

		$where = '1=1';
		$params = array( $table );

		if ( ! empty( $search ) ) {
			$like    = '%' . $wpdb->esc_like( $search ) . '%';
			$where  .= ' AND (contact_name LIKE %s OR wa_id LIKE %s)';
			$params[] = $like;
			$params[] = $like;
		}

		if ( $unread_only ) {
			$where .= ' AND unread_count > 0';
		}

		// Count total matching.
		$count_params = $params;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$total = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE {$where}", $count_params ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);

		// Count total unread sitewide.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$total_unread = (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT SUM(unread_count) FROM %i', $table )
		);

		$params[] = $per_page;
		$params[] = $offset;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE {$where} ORDER BY last_message_at DESC LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$params
			)
		);

		$items  = array();

		foreach ( (array) $rows as $row ) {
			$window = self::get_window_status( $row->last_inbound_at );

			$items[] = array(
				'id'                   => (int) $row->id,
				'wa_id'                => (string) $row->wa_id,
				'contact_name'         => (string) $row->contact_name,
				'last_message_at'      => (string) $row->last_message_at,
				'last_inbound_at'      => (string) $row->last_inbound_at,
				'last_message_preview' => (string) $row->last_message_preview,
				'unread_count'         => (int) $row->unread_count,
				'created_at'           => (string) $row->created_at,
				'window_open'          => $window['window_open'],
				'window_expires_at'    => $window['window_expires_at'],
			);
		}

		return array(
			'items'        => $items,
			'total'        => $total,
			'total_unread' => $total_unread,
			'paged'        => $paged,
			'per_page'     => $per_page,
			'total_pages'  => ceil( $total / $per_page ),
		);
	}

	/**
	 * Get messages for a specific conversation.
	 *
	 * Supports polling via `since_id`.
	 *
	 * @param int   $conversation_id Conversation ID.
	 * @param array $args            Options: since_id, per_page, paged.
	 * @return array
	 */
	public static function get_messages( int $conversation_id, array $args = array() ): array {
		global $wpdb;

		$table = self::get_messages_table();

		$since_id = ! empty( $args['since_id'] ) ? absint( $args['since_id'] ) : 0;
		$per_page = max( 1, min( 200, (int) ( $args['per_page'] ?? 50 ) ) );
		$paged    = max( 1, (int) ( $args['paged'] ?? 1 ) );
		$offset   = ( $paged - 1 ) * $per_page;

		if ( $since_id > 0 ) {
			// Polling query: fetch only newer messages.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT * FROM %i WHERE conversation_id = %d AND id > %d ORDER BY id ASC LIMIT %d',
					$table,
					$conversation_id,
					$since_id,
					$per_page
				)
			);
		} else {
			// Initial/paginated query: fetch recent messages in ascending order.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$sub = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT * FROM %i WHERE conversation_id = %d ORDER BY id DESC LIMIT %d OFFSET %d',
					$table,
					$conversation_id,
					$per_page,
					$offset
				)
			);
			$rows = array_reverse( (array) $sub );
		}

		$messages = array();
		foreach ( (array) $rows as $r ) {
			$messages[] = array(
				'id'              => (int) $r->id,
				'conversation_id' => (int) $r->conversation_id,
				'wa_message_id'   => (string) $r->wa_message_id,
				'direction'       => (string) $r->direction,
				'msg_type'        => (string) $r->msg_type,
				'body'            => (string) $r->body,
				'media_id'        => $r->media_id ? (string) $r->media_id : null,
				'status'          => (string) $r->status,
				'error_text'      => (string) $r->error_text,
				'source'          => (string) $r->source,
				'created_at'      => (string) $r->created_at,
			);
		}

		// Also get current conversation window state.
		$conv_table = self::get_conversations_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$conv = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE id = %d LIMIT 1', $conv_table, $conversation_id )
		);

		$conv_data = null;
		if ( $conv ) {
			$window = self::get_window_status( $conv->last_inbound_at );

			$conv_data = array(
				'id'                   => (int) $conv->id,
				'wa_id'                => (string) $conv->wa_id,
				'contact_name'         => (string) $conv->contact_name,
				'last_message_at'      => (string) $conv->last_message_at,
				'last_inbound_at'      => (string) $conv->last_inbound_at,
				'last_message_preview' => (string) $conv->last_message_preview,
				'unread_count'         => (int) $conv->unread_count,
				'window_open'          => $window['window_open'],
				'window_expires_at'    => $window['window_expires_at'],
			);
		}

		return array(
			'messages'     => $messages,
			'conversation' => $conv_data,
		);
	}

	/**
	 * Mark a conversation as read (reset unread_count to 0).
	 *
	 * @param int $conversation_id Conversation ID.
	 * @return bool
	 */
	public static function mark_as_read( int $conversation_id ): bool {
		global $wpdb;

		$table = self::get_conversations_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$updated = $wpdb->update(
			$table,
			array( 'unread_count' => 0 ),
			array( 'id' => $conversation_id ),
			array( '%d' ),
			array( '%d' )
		);

		return false !== $updated;
	}

	/**
	 * Remove messages older than retention days (called via WP-Cron).
	 *
	 * @return void
	 */
	public static function purge_expired(): void {
		if ( false !== get_transient( 'capf_inbox_purge_ran' ) ) {
			return;
		}
		set_transient( 'capf_inbox_purge_ran', 1, DAY_IN_SECONDS );

		$settings = (array) get_option( 'capf_settings', array() );
		$days     = isset( $settings['inbox_retention_days'] ) ? (int) $settings['inbox_retention_days'] : 90;

		$days = (int) apply_filters( 'capf_inbox_retention_days', $days );
		if ( $days <= 0 ) {
			return; // 0 = keep forever.
		}

		global $wpdb;
		$msg_table  = self::get_messages_table();
		$conv_table = self::get_conversations_table();
		$cutoff     = wp_date( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );

		// 1. Delete messages older than retention cutoff.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			$wpdb->prepare( 'DELETE FROM %i WHERE created_at < %s', $msg_table, $cutoff )
		);

		// 2. Delete empty conversations (no remaining messages).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE id NOT IN ( SELECT DISTINCT conversation_id FROM %i )',
				$conv_table,
				$msg_table
			)
		);

		// 3. For remaining conversations, refresh last_message_at and last_message_preview from latest remaining message.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$remaining_convs = $wpdb->get_results(
			$wpdb->prepare( 'SELECT id FROM %i', $conv_table )
		);

		if ( ! empty( $remaining_convs ) ) {
			foreach ( $remaining_convs as $c ) {
				$conv_id = (int) $c->id;
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$latest = $wpdb->get_row(
					$wpdb->prepare(
						'SELECT body, created_at FROM %i WHERE conversation_id = %d ORDER BY id DESC LIMIT 1',
						$msg_table,
						$conv_id
					)
				);
				if ( $latest ) {
					$preview = mb_substr( (string) $latest->body, 0, 100 );
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
					$wpdb->update(
						$conv_table,
						array(
							'last_message_at'      => $latest->created_at,
							'last_message_preview' => $preview,
						),
						array( 'id' => $conv_id ),
						array( '%s', '%s' ),
						array( '%d' )
					);
				}
			}
		}
	}
}
