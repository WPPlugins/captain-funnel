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
		// The templates migration has to run before the table definitions are
		// applied. If the new columns are added first, the migration would see
		// them, stop early, and never backfill the old rows or replace the old
		// unique key. It does nothing on a fresh install (no table yet).
		self::maybe_upgrade_templates_table();
		self::create_tables();
		self::maybe_upgrade_tables();
		self::maybe_encrypt_stored_tokens();
		self::schedule_cron();

		// Set transient to redirect to Integrations page on activation.
		set_transient( 'capf_activation_redirect', true, 30 );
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
			KEY integration_slug (integration_slug),
			KEY created_at (created_at)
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

		// ── wp_capf_templates - unified template store ─────────────────────────
		// Each row is one NAMED template (e.g. "Welcome", "Follow-up") for a
		// given integration + trigger. A form/action picks a template by its
		// template_label; each named template owns its own full message
		// settings (message_type/template_name/template_language/no_variables)
		// so two named templates on the same trigger can point at two
		// different Meta-approved WhatsApp templates.
		$table_templates = $wpdb->prefix . 'capf_templates';
		$sql_templates   = "CREATE TABLE IF NOT EXISTS {$table_templates} (
			id                     BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			integration_slug       VARCHAR(50)  NOT NULL DEFAULT '',
			trigger_key            VARCHAR(100) NOT NULL DEFAULT '',
			template_label         VARCHAR(100) NOT NULL DEFAULT 'default',
			template_body          TEXT         NOT NULL,
			message_type           VARCHAR(10)  NOT NULL DEFAULT 'text',
			template_name          VARCHAR(200) NOT NULL DEFAULT '',
			template_language      VARCHAR(20)  NOT NULL DEFAULT 'en_US',
			template_no_variables  TINYINT(1)   NOT NULL DEFAULT 0,
			status                 VARCHAR(10)  NOT NULL DEFAULT 'active',
			updated_at             DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			UNIQUE KEY integration_trigger_label (integration_slug, trigger_key, template_label)
		) {$charset_collate};";

		// ── wp_capf_broadcasts - Bulk WhatsApp broadcast campaigns ─────────────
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

		// ── wp_capf_broadcast_contacts - recipients for a broadcast ────────────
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

		// ── wp_capf_broadcast_runs - history of every batch send "call" for a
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

		// ── wp_capf_conversations - 2-way WhatsApp Inbox conversations ────────
		$table_conversations = $wpdb->prefix . 'capf_conversations';
		$sql_conversations   = "CREATE TABLE IF NOT EXISTS {$table_conversations} (
			id                    BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			wa_id                 VARCHAR(30)  NOT NULL DEFAULT '',
			contact_name          VARCHAR(200) NOT NULL DEFAULT '',
			last_message_at       DATETIME     NULL,
			last_inbound_at       DATETIME     NULL,
			last_message_preview  TEXT,
			unread_count          INT(11)      NOT NULL DEFAULT 0,
			created_at            DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			UNIQUE KEY wa_id (wa_id),
			KEY last_message_at (last_message_at)
		) {$charset_collate};";

		// ── wp_capf_messages - 2-way WhatsApp Inbox message threads ───────────
		$table_messages = $wpdb->prefix . 'capf_messages';
		$sql_messages   = "CREATE TABLE IF NOT EXISTS {$table_messages} (
			id               BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			conversation_id  BIGINT(20) UNSIGNED NOT NULL,
			wa_message_id    VARCHAR(100) DEFAULT NULL,
			direction        VARCHAR(10)  NOT NULL DEFAULT 'in',
			msg_type         VARCHAR(20)  NOT NULL DEFAULT 'text',
			body             TEXT         NOT NULL,
			media_id         VARCHAR(100) DEFAULT NULL,
			status           VARCHAR(20)  NOT NULL DEFAULT 'received',
			error_text       TEXT,
			source           VARCHAR(20)  NOT NULL DEFAULT 'inbox',
			created_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY conv_created (conversation_id, created_at),
			UNIQUE KEY wa_message_id (wa_message_id)
		) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql_logs );
		dbDelta( $sql_funnels );
		dbDelta( $sql_steps );
		dbDelta( $sql_templates );
		dbDelta( $sql_broadcasts );
		dbDelta( $sql_bcontacts );
		dbDelta( $sql_bruns );
		dbDelta( $sql_conversations );
		dbDelta( $sql_messages );

		// Ensure a default verify token exists for the webhook.
		$settings = (array) get_option( 'capf_settings', array() );
		if ( empty( $settings['webhook_verify_token'] ) ) {
			$settings['webhook_verify_token'] = wp_generate_password( 32, false );
			update_option( 'capf_settings', $settings );
		}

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
			$wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $wpdb->prefix . 'capf_logs', 'integration_slug' )
		);
		if ( empty( $col ) ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange
			$wpdb->query(
				$wpdb->prepare(
					'ALTER TABLE %i ADD COLUMN `integration_slug` VARCHAR(50) NOT NULL DEFAULT %s AFTER `response`, ADD COLUMN `trigger_key` VARCHAR(100) NOT NULL DEFAULT %s AFTER `integration_slug`',
					$wpdb->prefix . 'capf_logs',
					'',
					''
				)
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange
		}

		// Add integration_slug to capf_funnels if missing.
		$col2 = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $wpdb->prefix . 'capf_funnels', 'integration_slug' )
		);
		if ( empty( $col2 ) ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange
			$wpdb->query(
				$wpdb->prepare(
					'ALTER TABLE %i ADD COLUMN `integration_slug` VARCHAR(50) NOT NULL DEFAULT %s AFTER `trigger_event`',
					$wpdb->prefix . 'capf_funnels',
					''
				)
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange
		}

		// Index used by the log retention cleanup and by date sorting.
		$logs_table = $wpdb->prefix . 'capf_logs';
		$has_index  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare( "SHOW INDEX FROM %i WHERE Key_name = 'created_at'", $logs_table )
		);
		if ( empty( $has_index ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange
			$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD INDEX created_at (created_at)', $logs_table ) );
		}

		self::maybe_upgrade_templates_table();
	}

	/**
	 * Named-templates migration: upgrade capf_templates from the old
	 * "one shared template per integration+trigger" schema to the new
	 * "multiple named templates per integration+trigger" schema.
	 *
	 * Adds template_label + per-row message settings columns, backfills
	 * every pre-existing row as its integration's "default" template using
	 * whatever message settings that integration had saved under the old
	 * capf_integration_settings option (so nobody's existing single template
	 * silently stops working after the update), then replaces the old unique
	 * key with (integration_slug, trigger_key, template_label).
	 *
	 * The migration is safe to repeat. It is needed when the old unique key
	 * `integration_trigger` still exists, which also covers sites where the
	 * new columns were already added without the backfill and key change.
	 */
	private static function maybe_upgrade_templates_table() {
		global $wpdb;
		$table = $wpdb->prefix . 'capf_templates';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		if ( empty( $exists ) ) {
			return; // Fresh install - the table is created with the final schema.
		}

		$has_label   = ! empty(
			$wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, 'template_label' )
			)
		);
		$has_old_key = ! empty(
			$wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->prepare( "SHOW INDEX FROM %i WHERE Key_name = 'integration_trigger'", $table )
			)
		);

		if ( $has_label && ! $has_old_key ) {
			return; // Already migrated.
		}

		if ( ! $has_label ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange
			$wpdb->query(
				$wpdb->prepare(
					'ALTER TABLE %i
						ADD COLUMN `template_label` VARCHAR(100) NOT NULL DEFAULT %s AFTER `trigger_key`,
						ADD COLUMN `message_type` VARCHAR(10) NOT NULL DEFAULT %s AFTER `template_body`,
						ADD COLUMN `template_name` VARCHAR(200) NOT NULL DEFAULT %s AFTER `message_type`,
						ADD COLUMN `template_language` VARCHAR(20) NOT NULL DEFAULT %s AFTER `template_name`,
						ADD COLUMN `template_no_variables` TINYINT(1) NOT NULL DEFAULT 0 AFTER `template_language`',
					$table,
					'default',
					'text',
					'',
					'en_US'
				)
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange
		}

		// Backfill each pre-existing row's message settings from the old
		// per-integration option, so it keeps working exactly as before.
		// When the columns were added just now, every row is a pre-existing
		// one. When they were already there (added without a backfill), only
		// rows still holding the column defaults are filled in, so message
		// settings saved from the Integrations screen are not overwritten.
		$old_settings = (array) get_option( 'capf_integration_settings', array() );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, integration_slug, message_type, template_name, template_no_variables FROM %i', $table ) );

		foreach ( (array) $rows as $row ) {
			if ( $has_label ) {
				$still_default = ( 'text' === $row->message_type && '' === (string) $row->template_name && empty( $row->template_no_variables ) );
				if ( ! $still_default ) {
					continue;
				}
			}

			$cfg = (array) ( $old_settings[ $row->integration_slug ] ?? array() );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update(
				$table,
				array(
					'message_type'          => ( 'template' === ( $cfg['message_type'] ?? 'text' ) ) ? 'template' : 'text',
					'template_name'         => sanitize_text_field( $cfg['template_name'] ?? '' ),
					'template_language'     => sanitize_text_field( $cfg['template_language'] ?? 'en_US' ),
					'template_no_variables' => empty( $cfg['template_no_variables'] ) ? 0 : 1,
				),
				array( 'id' => $row->id ),
				array( '%s', '%s', '%s', '%d' ),
				array( '%d' )
			);
		}

		// Add the wider unique key first, then drop the old one, so the table
		// is never left without a unique constraint.
		$has_new_key = ! empty(
			$wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->prepare( "SHOW INDEX FROM %i WHERE Key_name = 'integration_trigger_label'", $table )
			)
		);
		if ( ! $has_new_key ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange
			$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD UNIQUE KEY integration_trigger_label (integration_slug, trigger_key, template_label)', $table ) );
		}
		if ( $has_old_key ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange
			$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP INDEX integration_trigger', $table ) );
		}
	}

	/**
	 * Encrypt any legacy plaintext access tokens in settings and broadcasts.
	 */
	private static function maybe_encrypt_stored_tokens() {
		if ( ! class_exists( 'CAPF_WhatsApp_API' ) ) {
			require_once dirname( __FILE__ ) . '/class-capf-whatsapp-api.php';
		}

		// 1. Settings token.
		$settings = (array) get_option( 'capf_settings', array() );
		if ( ! empty( $settings['access_token'] ) && 0 !== strpos( (string) $settings['access_token'], 'capf_enc:' ) ) {
			$settings['access_token'] = CAPF_WhatsApp_API::encrypt_token( (string) $settings['access_token'] );
			update_option( 'capf_settings', $settings );
		}

		// 2. Broadcasts custom tokens.
		global $wpdb;
		$table_broadcasts = $wpdb->prefix . 'capf_broadcasts';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_broadcasts ) ) === $table_broadcasts ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results(
				"SELECT id, access_token FROM {$table_broadcasts} WHERE credentials_mode = 'custom' AND access_token != '' AND access_token NOT LIKE 'capf_enc:%'"
			);
			if ( ! empty( $rows ) ) {
				foreach ( $rows as $row ) {
					$encrypted = CAPF_WhatsApp_API::encrypt_token( (string) $row->access_token );
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
					$wpdb->update(
						$table_broadcasts,
						array( 'access_token' => $encrypted ),
						array( 'id' => $row->id ),
						array( '%s' ),
						array( '%d' )
					);
				}
			}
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
