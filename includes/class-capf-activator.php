<?php
/**
 * Fired during plugin activation.
 *
 * @package captain-funnel
 * @license     GPL-2.0-or-later https://www.gnu.org/licenses/gpl-2.0.html
 * @copyright   Copyright (C) 2024 devangvachheta
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class CAPF_Activator
 */
class CAPF_Activator {

	/**
	 * Run on activation.
	 */
	public static function activate() {
		self::create_tables();
		self::maybe_upgrade_tables();
		self::schedule_cron();
	}

	/**
	 * Create custom database tables.
	 */
	private static function create_tables() {
		global $wpdb;
		$charset_collate = $wpdb->get_charset_collate();

		// ── wp_capf_logs ──────────────────────────────────────────────────────
		$table_logs = $wpdb->prefix . 'capf_logs';
		$sql_logs   = "CREATE TABLE IF NOT EXISTS {$table_logs} (
			id                BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			order_id          BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			customer_phone    VARCHAR(30)  NOT NULL DEFAULT '',
			message           TEXT         NOT NULL,
			status            VARCHAR(20)  NOT NULL DEFAULT 'pending',
			response          TEXT,
			integration_slug  VARCHAR(50)  NOT NULL DEFAULT '',
			trigger_key       VARCHAR(100) NOT NULL DEFAULT '',
			created_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			KEY order_id (order_id),
			KEY status (status),
			KEY integration_slug (integration_slug)
		) {$charset_collate};";

		// ── wp_capf_funnels ───────────────────────────────────────────────────
		$table_funnels = $wpdb->prefix . 'capf_funnels';
		$sql_funnels   = "CREATE TABLE IF NOT EXISTS {$table_funnels} (
			id                BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			funnel_name       VARCHAR(200) NOT NULL DEFAULT '',
			trigger_event     VARCHAR(100) NOT NULL DEFAULT '',
			integration_slug  VARCHAR(50)  NOT NULL DEFAULT '',
			status            VARCHAR(10)  NOT NULL DEFAULT 'active',
			created_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id)
		) {$charset_collate};";

		// ── wp_capf_funnel_steps ──────────────────────────────────────────────
		$table_steps = $wpdb->prefix . 'capf_funnel_steps';
		$sql_steps   = "CREATE TABLE IF NOT EXISTS {$table_steps} (
			id                BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			funnel_id         BIGINT(20) UNSIGNED NOT NULL,
			step_name         VARCHAR(200) NOT NULL DEFAULT '',
			delay_value       INT(11)      NOT NULL DEFAULT 0,
			delay_unit        VARCHAR(10)  NOT NULL DEFAULT 'days',
			message_template  TEXT         NOT NULL,
			status            VARCHAR(10)  NOT NULL DEFAULT 'active',
			sort_order        INT(11)      NOT NULL DEFAULT 0,
			PRIMARY KEY (id),
			KEY funnel_id (funnel_id)
		) {$charset_collate};";

		// ── wp_capf_templates — NEW unified template store ────────────────────
		$table_templates = $wpdb->prefix . 'capf_templates';
		$sql_templates   = "CREATE TABLE IF NOT EXISTS {$table_templates} (
			id                BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			integration_slug  VARCHAR(50)  NOT NULL DEFAULT '',
			trigger_key       VARCHAR(100) NOT NULL DEFAULT '',
			template_body     TEXT         NOT NULL,
			status            VARCHAR(10)  NOT NULL DEFAULT 'active',
			updated_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			UNIQUE KEY integration_trigger (integration_slug, trigger_key)
		) {$charset_collate};";

		// ── wp_capf_broadcasts — Bulk WhatsApp broadcast campaigns ─────────────
		// (e.g. "Black Friday Sale", "Monthly Newsletter") with their own
		// optional WhatsApp Cloud API credentials, template, and schedule.
		$table_broadcasts = $wpdb->prefix . 'capf_broadcasts';
		$sql_broadcasts   = "CREATE TABLE IF NOT EXISTS {$table_broadcasts} (
			id                     BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			name                   VARCHAR(200) NOT NULL DEFAULT '',
			credentials_mode       VARCHAR(10)  NOT NULL DEFAULT 'global',
			access_token           TEXT,
			phone_number_id        VARCHAR(50)  NOT NULL DEFAULT '',
			business_account_id    VARCHAR(50)  NOT NULL DEFAULT '',
			message_type           VARCHAR(10)  NOT NULL DEFAULT 'template',
			template_name          VARCHAR(200) NOT NULL DEFAULT '',
			template_language      VARCHAR(20)  NOT NULL DEFAULT 'en_US',
			template_no_variables  TINYINT(1)   NOT NULL DEFAULT 0,
			message_body           TEXT,
			schedule_type          VARCHAR(10)  NOT NULL DEFAULT 'manual',
			scheduled_at           DATETIME     NULL,
			recurrence             VARCHAR(20)  NOT NULL DEFAULT 'none',
			status                 VARCHAR(20)  NOT NULL DEFAULT 'draft',
			total_count            INT(11)      NOT NULL DEFAULT 0,
			sent_count             INT(11)      NOT NULL DEFAULT 0,
			failed_count           INT(11)      NOT NULL DEFAULT 0,
			created_at             DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at             DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			KEY status (status)
		) {$charset_collate};";

		// ── wp_capf_broadcast_contacts — recipients for a broadcast ────────────
		$table_bcontacts = $wpdb->prefix . 'capf_broadcast_contacts';
		$sql_bcontacts   = "CREATE TABLE IF NOT EXISTS {$table_bcontacts} (
			id            BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			broadcast_id  BIGINT(20) UNSIGNED NOT NULL,
			phone         VARCHAR(30)  NOT NULL DEFAULT '',
			name          VARCHAR(200) NOT NULL DEFAULT '',
			status        VARCHAR(20)  NOT NULL DEFAULT 'pending',
			response      TEXT,
			sent_at       DATETIME     NULL,
			created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			KEY broadcast_id (broadcast_id),
			KEY status (status)
		) {$charset_collate};";

		// ── wp_capf_broadcast_runs — history of every batch send "call" for a
		// broadcast (manual click or automatic/cron tick), with when + counts,
		// so users can see exactly which day/time an event fired and filter it.
		$table_bruns = $wpdb->prefix . 'capf_broadcast_runs';
		$sql_bruns   = "CREATE TABLE IF NOT EXISTS {$table_bruns} (
			id            BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			broadcast_id  BIGINT(20) UNSIGNED NOT NULL,
			run_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
			trigger_type  VARCHAR(10)  NOT NULL DEFAULT 'manual',
			sent_count    INT(11)      NOT NULL DEFAULT 0,
			failed_count  INT(11)      NOT NULL DEFAULT 0,
			PRIMARY KEY (id),
			KEY broadcast_id (broadcast_id),
			KEY run_at (run_at)
		) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql_logs );
		dbDelta( $sql_funnels );
		dbDelta( $sql_steps );
		dbDelta( $sql_templates );
		dbDelta( $sql_broadcasts );
		dbDelta( $sql_bcontacts );
		dbDelta( $sql_bruns );

		update_option( 'capf_db_version', CAPF_VERSION );
	}

	/**
	 * Add new columns to existing tables (for updates from older versions).
	 */
	private static function maybe_upgrade_tables() {
		global $wpdb;

		// Add integration_slug + trigger_key to capf_logs if missing (fresh installs
		// before v0.0.1 used an older schema without these columns).
		$col = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare( "SHOW COLUMNS FROM %i LIKE 'integration_slug'", $wpdb->prefix . 'capf_logs' )
		);
		if ( empty( $col ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange
			$wpdb->query(
				$wpdb->prepare(
					'ALTER TABLE %i ADD COLUMN `integration_slug` VARCHAR(50) NOT NULL DEFAULT %s AFTER `response`, ADD COLUMN `trigger_key` VARCHAR(100) NOT NULL DEFAULT %s AFTER `integration_slug`',
					$wpdb->prefix . 'capf_logs',
					'',
					''
				)
			);
		}

		// Add integration_slug to capf_funnels if missing.
		$col2 = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare( "SHOW COLUMNS FROM %i LIKE 'integration_slug'", $wpdb->prefix . 'capf_funnels' )
		);
		if ( empty( $col2 ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange
			$wpdb->query(
				$wpdb->prepare(
					'ALTER TABLE %i ADD COLUMN `integration_slug` VARCHAR(50) NOT NULL DEFAULT %s AFTER `trigger_event`',
					$wpdb->prefix . 'capf_funnels',
					''
				)
			);
		}
	}

	/**
	 * Schedule WP-Cron event.
	 */
	private static function schedule_cron() {
		if ( ! wp_next_scheduled( 'capf_process_scheduled_messages' ) ) {
			wp_schedule_event( time(), 'hourly', 'capf_process_scheduled_messages' );
		}
	}
}
