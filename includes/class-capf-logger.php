<?php
/**
 * Logger - stores WhatsApp message logs in DB.
 *
 * @package captain-funnel
 * @license     GPL-2.0-or-later https://www.gnu.org/licenses/gpl-2.0.html
 * @copyright   Copyright (C) 2024 devangvachheta
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class CAPF_Logger
 */
class CAPF_Logger {

	/**
	 * Insert a log entry.
	 *
	 * @param array $data Log data.
	 * @return int|false Inserted row ID or false on failure.
	 */
	public static function log( array $data ) {
		global $wpdb;

		$table = $wpdb->prefix . 'capf_logs';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table, no core API exists for it.
		$inserted = $wpdb->insert(
			$table,
			array(
				'order_id'         => absint( $data['order_id'] ?? 0 ),
				'customer_phone'   => sanitize_text_field( $data['customer_phone'] ?? '' ),
				'message'          => wp_kses_post( $data['message'] ?? '' ),
				'status'           => sanitize_text_field( $data['status'] ?? 'pending' ),
				'response'         => wp_kses_post( $data['response'] ?? '' ),
				'integration_slug' => sanitize_key( $data['integration_slug'] ?? 'woocommerce' ),
				'trigger_key'      => sanitize_key( $data['trigger_key'] ?? '' ),
				'created_at'       => current_time( 'mysql' ),
			),
			array( '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
		);

		if ( false === $inserted ) {
			return false;
		}

		return $wpdb->insert_id;
	}

	/**
	 * Update a log entry status.
	 *
	 * @param int    $log_id  Log row ID.
	 * @param string $status  New status.
	 * @param string $response API response string.
	 */
	public static function update_status( int $log_id, string $status, string $response = '' ) {
		global $wpdb;

		$table = $wpdb->prefix . 'capf_logs';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table, no core API exists for it.
		$wpdb->update(
			$table,
			array(
				'status'   => sanitize_text_field( $status ),
				'response' => wp_kses_post( $response ),
			),
			array( 'id' => absint( $log_id ) ),
			array( '%s', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Get paginated logs.
	 *
	 * @param int $per_page Rows per page.
	 * @param int $paged    Current page number.
	 * @return array
	 */
	public static function get_logs( int $per_page = 20, int $paged = 1 ): array {
		global $wpdb;

		$table  = $wpdb->prefix . 'capf_logs';
		$offset = ( $paged - 1 ) * $per_page;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Simple paginated admin query; no user-provided variables in table name.
		return $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i ORDER BY created_at DESC LIMIT %d OFFSET %d',
				$table,
				$per_page,
				$offset
			)
		);
	}

	/**
	 * Get message stats for dashboard.
	 *
	 * @return array
	 */
	public static function get_stats(): array {
		global $wpdb;
		$table = $wpdb->prefix . 'capf_logs';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Admin dashboard stats; acceptable without caching.
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT status, COUNT(*) as cnt FROM %i GROUP BY status', $table )
		);

		$stats = array(
			'sent'    => 0,
			'failed'  => 0,
			'pending' => 0,
		);

		foreach ( $rows as $row ) {
			if ( isset( $stats[ $row->status ] ) ) {
				$stats[ $row->status ] = (int) $row->cnt;
			}
		}

		return $stats;
	}

	/**
	 * Delete ALL log entries.
	 *
	 * @return int|false Number of rows deleted, or false on failure.
	 */
	public static function clear_all() {
		global $wpdb;
		$table = $wpdb->prefix . 'capf_logs';
		// DELETE instead of TRUNCATE: TRUNCATE restarts the AUTO_INCREMENT counter,
		// and queued messages hold the id of the log row they must update. A reused
		// id would let a message that is still queued write its result to a newer,
		// unrelated row.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Admin-triggered bulk delete; table name uses $wpdb->prefix only.
		return $wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $table ) );
	}

	/**
	 * Remove log entries older than the retention period.
	 *
	 * Runs from the hourly cron event but only does work once a day. The
	 * period defaults to 90 days and can be changed with the
	 * capf_log_retention_days filter. Return 0 from the filter to keep logs
	 * indefinitely.
	 */
	public static function purge_expired() {
		if ( false !== get_transient( 'capf_log_purge_ran' ) ) {
			return;
		}
		set_transient( 'capf_log_purge_ran', 1, DAY_IN_SECONDS );

		$days = (int) apply_filters( 'capf_log_retention_days', 90 );
		if ( $days > 0 ) {
			self::clear_older_than( $days );
		}
	}

	/**
	 * Delete log entries older than a given number of days.
	 *
	 * @param int $days Entries older than this many days will be deleted.
	 * @return int|false Number of rows deleted, or false on failure.
	 */
	public static function clear_older_than( int $days ) {
		global $wpdb;
		$table = $wpdb->prefix . 'capf_logs';

		// created_at holds the site's local time (current_time( 'mysql' )), so
		// the cutoff is built the same way rather than with the database
		// server's NOW(), which can be in a different time zone.
		$cutoff = wp_date( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Admin-triggered bulk delete; table name uses $wpdb->prefix only.
		return $wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE created_at < %s',
				$table,
				$cutoff
			)
		);
	}
}
