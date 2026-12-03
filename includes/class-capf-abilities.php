<?php
/**
 * Captain Funnel - AI Abilities (MCP Integration).
 *
 * Registers this plugin's WhatsApp automation, funnels, broadcasts, and stats
 * as WordPress Abilities (https://developer.wordpress.org/apis/abilities-api/),
 * available in WordPress 6.9+. Any MCP client (Claude, Cursor, ChatGPT, etc.)
 * connected through an MCP adapter/bridge plugin can discover and call these
 * abilities via natural language.
 *
 * On WordPress versions older than 6.9 (no Abilities API), this file is a
 * complete no-op.
 *
 * @package captain-funnel
 * @since 1.2.6
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'CAPF_Abilities' ) ) {

	/**
	 * Class CAPF_Abilities
	 */
	class CAPF_Abilities {

		/**
		 * Singleton instance.
		 *
		 * @var CAPF_Abilities|null
		 */
		private static $instance = null;

		/**
		 * Get singleton instance.
		 *
		 * @return CAPF_Abilities
		 */
		public static function get_instance() {
			if ( null === self::$instance ) {
				self::$instance = new self();
			}
			return self::$instance;
		}

		/**
		 * Read-only abilities enabled by default once master switch is ON.
		 *
		 * @var array<string>
		 */
		private $read_only_abilities = array(
			'list_funnels',
			'get_funnel',
			'get_stats',
			'list_logs',
			'list_broadcasts',
			'diagnose',
		);

		/**
		 * Constructor.
		 */
		private function __construct() {
			// Abilities API is WP 6.9+ core.
			if ( ! class_exists( 'WP_Ability' ) && ! function_exists( 'wp_register_ability' ) ) {
				return;
			}

			add_action( 'wp_abilities_api_categories_init', array( $this, 'register_category' ) );
			add_action( 'wp_abilities_api_init', array( $this, 'register_abilities' ) );
		}

		/**
		 * Register Captain Funnel category for abilities.
		 *
		 * @return void
		 */
		public function register_category() {
			if ( function_exists( 'wp_register_ability_category' ) ) {
				wp_register_ability_category(
					'captain-funnel',
					array(
						'label'       => esc_html__( 'Captain Funnel', 'captain-funnel' ),
						'description' => esc_html__( 'WhatsApp automation sequences, funnels, broadcasts, and message delivery stats.', 'captain-funnel' ),
					)
				);
			}
		}

		/**
		 * Check whether a specific ability is enabled by the admin.
		 *
		 * @param string $ability_key Key like 'list_funnels', 'create_funnel'.
		 * @return bool
		 */
		public function is_enabled( string $ability_key ): bool {
			$settings = (array) get_option( 'capf_mcp_settings', array() );

			// Master switch ("Enable AI Abilities") defaults to OFF.
			if ( ! isset( $settings['mcp_enabled'] ) || 'true' !== $settings['mcp_enabled'] ) {
				return false;
			}

			$flag = 'mcp_ability_' . $ability_key;

			if ( in_array( $ability_key, $this->read_only_abilities, true ) ) {
				// Read-only: ON by default once master switch is on.
				return ! isset( $settings[ $flag ] ) || 'false' !== $settings[ $flag ];
			}

			// Write / destructive: OFF by default.
			return isset( $settings[ $flag ] ) && 'true' === $settings[ $flag ];
		}

		/**
		 * Shared permission check for an ability.
		 *
		 * @param string $ability_key
		 * @return callable
		 */
		private function permission( string $ability_key ): callable {
			return function () use ( $ability_key ) {
				if ( ! current_user_can( 'manage_options' ) ) {
					return false;
				}
				return $this->is_enabled( $ability_key );
			};
		}

		/**
		 * Register all Captain Funnel abilities.
		 *
		 * @return void
		 */
		public function register_abilities() {
			if ( ! function_exists( 'wp_register_ability' ) ) {
				return;
			}

			/* ── 1. List Funnels (read) ─────────────────────────────────── */
			wp_register_ability(
				'captain-funnel/list-funnels',
				array(
					'label'         => esc_html__( 'List WhatsApp Funnels', 'captain-funnel' ),
					'description'   => esc_html__( 'Lists all automated WhatsApp funnels with their IDs, names, trigger events, and active statuses.', 'captain-funnel' ),
					'category'      => 'captain-funnel',
					'meta'          => array(
						'public'       => true,
						'show_in_rest' => false,
						'annotations'  => array( 'idempotent' => true, 'readonly' => true ),
					),
					'input_schema'  => array(
						'type'       => 'object',
						'properties' => array(),
					),
					'output_schema' => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'id'            => array( 'type' => 'integer' ),
								'funnel_name'   => array( 'type' => 'string' ),
								'trigger_event' => array( 'type' => 'string' ),
								'status'        => array( 'type' => 'string' ),
								'created_at'    => array( 'type' => 'string' ),
								'steps_count'   => array( 'type' => 'integer' ),
							),
						),
					),
					'permission_callback' => $this->permission( 'list_funnels' ),
					'execute_callback'    => function () {
						global $wpdb;
						$table_funnels = $wpdb->prefix . 'capf_funnels';
						$table_steps   = $wpdb->prefix . 'capf_funnel_steps';

						// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
						$rows = $wpdb->get_results(
							$wpdb->prepare(
								"SELECT f.*, COUNT(s.id) as steps_count FROM %i f LEFT JOIN %i s ON f.id = s.funnel_id GROUP BY f.id ORDER BY f.id DESC",
								$table_funnels,
								$table_steps
							),
							ARRAY_A
						);

						$output = array();
						if ( is_array( $rows ) ) {
							foreach ( $rows as $r ) {
								$output[] = array(
									'id'            => (int) $r['id'],
									'funnel_name'   => (string) $r['funnel_name'],
									'trigger_event' => (string) $r['trigger_event'],
									'status'        => (string) $r['status'],
									'created_at'    => (string) ( $r['created_at'] ?? '' ),
									'steps_count'   => (int) ( $r['steps_count'] ?? 0 ),
								);
							}
						}
						return $output;
					},
				)
			);

			/* ── 2. Get Funnel Details (read) ───────────────────────────── */
			wp_register_ability(
				'captain-funnel/get-funnel',
				array(
					'label'         => esc_html__( 'Get WhatsApp Funnel', 'captain-funnel' ),
					'description'   => esc_html__( 'Fetch full details of a specific WhatsApp funnel including all message steps and delay values.', 'captain-funnel' ),
					'category'      => 'captain-funnel',
					'meta'          => array(
						'public'       => true,
						'show_in_rest' => false,
						'annotations'  => array( 'idempotent' => true, 'readonly' => true ),
					),
					'input_schema'  => array(
						'type'       => 'object',
						'required'   => array( 'funnel_id' ),
						'properties' => array(
							'funnel_id' => array(
								'type'        => 'integer',
								'description' => esc_html__( 'ID of the funnel to fetch.', 'captain-funnel' ),
							),
						),
					),
					'output_schema' => array(
						'type'       => 'object',
						'properties' => array(
							'found'  => array( 'type' => 'boolean' ),
							'funnel' => array( 'type' => 'object' ),
							'steps'  => array( 'type' => 'array' ),
						),
					),
					'permission_callback' => $this->permission( 'get_funnel' ),
					'execute_callback'    => function ( $args = array() ) {
						global $wpdb;
						$funnel_id = isset( $args['funnel_id'] ) ? absint( $args['funnel_id'] ) : 0;
						if ( ! $funnel_id ) {
							return array( 'found' => false, 'error' => esc_html__( 'Invalid funnel ID.', 'captain-funnel' ) );
						}

						$table_funnels = $wpdb->prefix . 'capf_funnels';
						$table_steps   = $wpdb->prefix . 'capf_funnel_steps';

						// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
						$funnel = $wpdb->get_row(
							$wpdb->prepare( "SELECT * FROM %i WHERE id = %d LIMIT 1", $table_funnels, $funnel_id ),
							ARRAY_A
						);

						if ( ! $funnel ) {
							return array( 'found' => false, 'error' => esc_html__( 'Funnel not found.', 'captain-funnel' ) );
						}

						// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
						$steps = $wpdb->get_results(
							$wpdb->prepare( "SELECT * FROM %i WHERE funnel_id = %d ORDER BY sort_order ASC, id ASC", $table_steps, $funnel_id ),
							ARRAY_A
						);

						return array(
							'found'  => true,
							'funnel' => $funnel,
							'steps'  => $steps ? $steps : array(),
						);
					},
				)
			);

			/* ── 3. Create Funnel (write) ────────────────────────────────── */
			wp_register_ability(
				'captain-funnel/create-funnel',
				array(
					'label'         => esc_html__( 'Create WhatsApp Funnel', 'captain-funnel' ),
					'description'   => esc_html__( 'Create a new automated WhatsApp message sequence with triggers and delay steps.', 'captain-funnel' ),
					'category'      => 'captain-funnel',
					'meta'          => array(
						'public'       => true,
						'show_in_rest' => false,
						'annotations'  => array( 'idempotent' => false ),
					),
					'input_schema'  => array(
						'type'       => 'object',
						'required'   => array( 'funnel_name', 'trigger_event' ),
						'properties' => array(
							'funnel_name'   => array( 'type' => 'string', 'description' => esc_html__( 'Name of the funnel.', 'captain-funnel' ) ),
							'trigger_event' => array( 'type' => 'string', 'description' => esc_html__( 'Trigger key (e.g. order_completed, cf7_submit).', 'captain-funnel' ) ),
							'status'        => array( 'type' => 'string', 'enum' => array( 'active', 'inactive' ) ),
							'steps'         => array(
								'type'        => 'array',
								'description' => esc_html__( 'List of message steps with delay_value, delay_unit (minutes/hours/days/weeks), and message_template.', 'captain-funnel' ),
								'items'       => array(
									'type'       => 'object',
									'properties' => array(
										'delay_value'      => array( 'type' => 'integer' ),
										'delay_unit'       => array( 'type' => 'string' ),
										'message_template' => array( 'type' => 'string' ),
									),
								),
							),
						),
					),
					'output_schema' => array(
						'type'       => 'object',
						'properties' => array(
							'success'   => array( 'type' => 'boolean' ),
							'funnel_id' => array( 'type' => 'integer' ),
							'message'   => array( 'type' => 'string' ),
						),
					),
					'permission_callback' => $this->permission( 'create_funnel' ),
					'execute_callback'    => function ( $args = array() ) {
						global $wpdb;
						$name    = isset( $args['funnel_name'] ) ? sanitize_text_field( $args['funnel_name'] ) : '';
						$trigger = isset( $args['trigger_event'] ) ? sanitize_key( $args['trigger_event'] ) : '';
						$status  = isset( $args['status'] ) && 'inactive' === $args['status'] ? 'inactive' : 'active';

						if ( empty( $name ) || empty( $trigger ) ) {
							return array( 'success' => false, 'message' => esc_html__( 'Funnel name and trigger are required.', 'captain-funnel' ) );
						}

						$table_funnels = $wpdb->prefix . 'capf_funnels';
						// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
						$inserted = $wpdb->insert(
							$table_funnels,
							array(
								'funnel_name'   => $name,
								'trigger_event' => $trigger,
								'status'        => $status,
							),
							array( '%s', '%s', '%s' )
						);

						if ( ! $inserted ) {
							return array( 'success' => false, 'message' => esc_html__( 'Database insert failed.', 'captain-funnel' ) );
						}

						$funnel_id   = (int) $wpdb->insert_id;
						$steps       = isset( $args['steps'] ) && is_array( $args['steps'] ) ? $args['steps'] : array();
						$table_steps = $wpdb->prefix . 'capf_funnel_steps';

						$pos = 0;
						foreach ( $steps as $step ) {
							// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
							$wpdb->insert(
								$table_steps,
								array(
									'funnel_id'        => $funnel_id,
									'delay_value'      => max( 0, (int) ( $step['delay_value'] ?? 0 ) ),
									'delay_unit'       => in_array( $step['delay_unit'] ?? '', array( 'minutes', 'hours', 'days', 'weeks' ), true ) ? $step['delay_unit'] : 'minutes',
									'message_template' => sanitize_textarea_field( $step['message_template'] ?? '' ),
									'status'           => 'active',
									'sort_order'       => $pos++,
								),
								array( '%d', '%d', '%s', '%s', '%s', '%d' )
							);
						}

						return array(
							'success'   => true,
							'funnel_id' => $funnel_id,
							'message'   => esc_html__( 'Funnel created successfully.', 'captain-funnel' ),
						);
					},
				)
			);

			/* ── 4. Update Funnel (write) ────────────────────────────────── */
			wp_register_ability(
				'captain-funnel/update-funnel',
				array(
					'label'         => esc_html__( 'Update WhatsApp Funnel', 'captain-funnel' ),
					'description'   => esc_html__( 'Update an existing automated WhatsApp sequence name, status, trigger event, or message steps.', 'captain-funnel' ),
					'category'      => 'captain-funnel',
					'meta'          => array(
						'public'       => true,
						'show_in_rest' => false,
						'annotations'  => array( 'idempotent' => true ),
					),
					'input_schema'  => array(
						'type'       => 'object',
						'required'   => array( 'funnel_id' ),
						'properties' => array(
							'funnel_id'     => array( 'type' => 'integer' ),
							'funnel_name'   => array( 'type' => 'string' ),
							'trigger_event' => array( 'type' => 'string' ),
							'status'        => array( 'type' => 'string', 'enum' => array( 'active', 'inactive' ) ),
							'steps'         => array( 'type' => 'array' ),
						),
					),
					'output_schema' => array(
						'type'       => 'object',
						'properties' => array(
							'success' => array( 'type' => 'boolean' ),
							'message' => array( 'type' => 'string' ),
						),
					),
					'permission_callback' => $this->permission( 'update_funnel' ),
					'execute_callback'    => function ( $args = array() ) {
						global $wpdb;
						$funnel_id = isset( $args['funnel_id'] ) ? absint( $args['funnel_id'] ) : 0;
						if ( ! $funnel_id ) {
							return array( 'success' => false, 'message' => esc_html__( 'Invalid funnel ID.', 'captain-funnel' ) );
						}

						$table_funnels = $wpdb->prefix . 'capf_funnels';
						$data          = array();
						$format        = array();

						if ( isset( $args['funnel_name'] ) ) {
							$data['funnel_name'] = sanitize_text_field( $args['funnel_name'] );
							$format[]            = '%s';
						}
						if ( isset( $args['trigger_event'] ) ) {
							$data['trigger_event'] = sanitize_key( $args['trigger_event'] );
							$format[]              = '%s';
						}
						if ( isset( $args['status'] ) ) {
							$data['status'] = in_array( $args['status'], array( 'active', 'inactive' ), true ) ? $args['status'] : 'active';
							$format[]       = '%s';
						}

						if ( ! empty( $data ) ) {
							// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
							$wpdb->update( $table_funnels, $data, array( 'id' => $funnel_id ), $format, array( '%d' ) );
						}

						if ( isset( $args['steps'] ) && is_array( $args['steps'] ) ) {
							$table_steps = $wpdb->prefix . 'capf_funnel_steps';
							// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
							$wpdb->delete( $table_steps, array( 'funnel_id' => $funnel_id ), array( '%d' ) );
							$pos = 0;
							foreach ( $args['steps'] as $step ) {
								// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
								$wpdb->insert(
									$table_steps,
									array(
										'funnel_id'        => $funnel_id,
										'delay_value'      => max( 0, (int) ( $step['delay_value'] ?? 0 ) ),
										'delay_unit'       => in_array( $step['delay_unit'] ?? '', array( 'minutes', 'hours', 'days', 'weeks' ), true ) ? $step['delay_unit'] : 'minutes',
										'message_template' => sanitize_textarea_field( $step['message_template'] ?? '' ),
										'status'           => 'active',
										'sort_order'       => $pos++,
									),
									array( '%d', '%d', '%s', '%s', '%s', '%d' )
								);
							}
						}

						return array( 'success' => true, 'message' => esc_html__( 'Funnel updated successfully.', 'captain-funnel' ) );
					},
				)
			);

			/* ── 5. Delete Funnel (destructive) ─────────────────────────── */
			wp_register_ability(
				'captain-funnel/delete-funnel',
				array(
					'label'         => esc_html__( 'Delete WhatsApp Funnel', 'captain-funnel' ),
					'description'   => esc_html__( 'Permanently delete a WhatsApp automation funnel and its steps. Cannot be undone.', 'captain-funnel' ),
					'category'      => 'captain-funnel',
					'meta'          => array(
						'public'       => true,
						'show_in_rest' => false,
						'annotations'  => array( 'idempotent' => true, 'destructive' => true ),
					),
					'input_schema'  => array(
						'type'       => 'object',
						'required'   => array( 'funnel_id' ),
						'properties' => array(
							'funnel_id' => array( 'type' => 'integer', 'description' => esc_html__( 'ID of the funnel to delete.', 'captain-funnel' ) ),
						),
					),
					'output_schema' => array(
						'type'       => 'object',
						'properties' => array(
							'success' => array( 'type' => 'boolean' ),
							'message' => array( 'type' => 'string' ),
						),
					),
					'permission_callback' => $this->permission( 'delete_funnel' ),
					'execute_callback'    => function ( $args = array() ) {
						global $wpdb;
						$funnel_id = isset( $args['funnel_id'] ) ? absint( $args['funnel_id'] ) : 0;
						if ( ! $funnel_id ) {
							return array( 'success' => false, 'message' => esc_html__( 'Invalid funnel ID.', 'captain-funnel' ) );
						}

						$table_funnels = $wpdb->prefix . 'capf_funnels';
						$table_steps   = $wpdb->prefix . 'capf_funnel_steps';

						// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
						$wpdb->delete( $table_steps, array( 'funnel_id' => $funnel_id ), array( '%d' ) );
						// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
						$wpdb->delete( $table_funnels, array( 'id' => $funnel_id ), array( '%d' ) );

						return array( 'success' => true, 'message' => esc_html__( 'Funnel deleted.', 'captain-funnel' ) );
					},
				)
			);

			/* ── 6. Get Message Stats (read) ────────────────────────────── */
			wp_register_ability(
				'captain-funnel/get-stats',
				array(
					'label'         => esc_html__( 'Get WhatsApp Delivery Stats', 'captain-funnel' ),
					'description'   => esc_html__( 'Get message delivery counts (sent, failed, pending) from Captain Funnel.', 'captain-funnel' ),
					'category'      => 'captain-funnel',
					'meta'          => array(
						'public'       => true,
						'show_in_rest' => false,
						'annotations'  => array( 'idempotent' => true, 'readonly' => true ),
					),
					'input_schema'  => array( 'type' => 'object', 'properties' => array() ),
					'output_schema' => array(
						'type'       => 'object',
						'properties' => array(
							'sent'    => array( 'type' => 'integer' ),
							'failed'  => array( 'type' => 'integer' ),
							'pending' => array( 'type' => 'integer' ),
						),
					),
					'permission_callback' => $this->permission( 'get_stats' ),
					'execute_callback'    => function () {
						if ( class_exists( 'CAPF_Logger' ) ) {
							return CAPF_Logger::get_stats();
						}
						return array( 'sent' => 0, 'failed' => 0, 'pending' => 0 );
					},
				)
			);

			/* ── 7. List Message Logs (read) ────────────────────────────── */
			wp_register_ability(
				'captain-funnel/list-logs',
				array(
					'label'         => esc_html__( 'List WhatsApp Message Logs', 'captain-funnel' ),
					'description'   => esc_html__( 'View recent WhatsApp notification message delivery logs, phone numbers, and status history.', 'captain-funnel' ),
					'category'      => 'captain-funnel',
					'meta'          => array(
						'public'       => true,
						'show_in_rest' => false,
						'annotations'  => array( 'idempotent' => true, 'readonly' => true ),
					),
					'input_schema'  => array(
						'type'       => 'object',
						'properties' => array(
							'limit'  => array( 'type' => 'integer', 'default' => 20 ),
							'status' => array( 'type' => 'string' ),
						),
					),
					'output_schema' => array(
						'type'  => 'array',
						'items' => array( 'type' => 'object' ),
					),
					'permission_callback' => $this->permission( 'list_logs' ),
					'execute_callback'    => function ( $args = array() ) {
						global $wpdb;
						$limit  = isset( $args['limit'] ) ? min( 100, max( 1, absint( $args['limit'] ) ) ) : 20;
						$status = isset( $args['status'] ) ? sanitize_key( $args['status'] ) : '';

						$table_logs = $wpdb->prefix . 'capf_logs';
						if ( ! empty( $status ) ) {
							// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
							$logs = $wpdb->get_results(
								$wpdb->prepare( "SELECT id, order_id, customer_phone, status, integration_slug, trigger_key, created_at FROM %i WHERE status = %s ORDER BY id DESC LIMIT %d", $table_logs, $status, $limit ),
								ARRAY_A
							);
						} else {
							// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
							$logs = $wpdb->get_results(
								$wpdb->prepare( "SELECT id, order_id, customer_phone, status, integration_slug, trigger_key, created_at FROM %i ORDER BY id DESC LIMIT %d", $table_logs, $limit ),
								ARRAY_A
							);
						}
						return $logs ? $logs : array();
					},
				)
			);

			/* ── 8. List Broadcasts (read) ──────────────────────────────── */
			wp_register_ability(
				'captain-funnel/list-broadcasts',
				array(
					'label'         => esc_html__( 'List WhatsApp Broadcasts', 'captain-funnel' ),
					'description'   => esc_html__( 'List bulk WhatsApp campaigns, recipient counts, and delivery progress.', 'captain-funnel' ),
					'category'      => 'captain-funnel',
					'meta'          => array(
						'public'       => true,
						'show_in_rest' => false,
						'annotations'  => array( 'idempotent' => true, 'readonly' => true ),
					),
					'input_schema'  => array( 'type' => 'object', 'properties' => array() ),
					'output_schema' => array( 'type' => 'array', 'items' => array( 'type' => 'object' ) ),
					'permission_callback' => $this->permission( 'list_broadcasts' ),
					'execute_callback'    => function () {
						global $wpdb;
						$table = $wpdb->prefix . 'capf_broadcasts';
						// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
						$rows = $wpdb->get_results(
							$wpdb->prepare( "SELECT * FROM %i ORDER BY id DESC LIMIT 50", $table ),
							ARRAY_A
						);
						return $rows ? $rows : array();
					},
				)
			);

			/* ── 9. Diagnose API Connection (read) ──────────────────────── */
			wp_register_ability(
				'captain-funnel/diagnose',
				array(
					'label'         => esc_html__( 'Diagnose WhatsApp Connection', 'captain-funnel' ),
					'description'   => esc_html__( 'Check WhatsApp Cloud API credentials, phone number ID, access token, and webhook configuration.', 'captain-funnel' ),
					'category'      => 'captain-funnel',
					'meta'          => array(
						'public'       => true,
						'show_in_rest' => false,
						'annotations'  => array( 'idempotent' => true, 'readonly' => true ),
					),
					'input_schema'  => array( 'type' => 'object', 'properties' => array() ),
					'output_schema' => array(
						'type'       => 'object',
						'properties' => array(
							'ok'          => array( 'type' => 'boolean' ),
							'has_token'   => array( 'type' => 'boolean' ),
							'has_phone_id'=> array( 'type' => 'boolean' ),
							'issues'      => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
						),
					),
					'permission_callback' => $this->permission( 'diagnose' ),
					'execute_callback'    => function () {
						$settings = (array) get_option( 'capf_settings', array() );
						$issues   = array();

						$has_token    = ! empty( $settings['access_token'] );
						$has_phone_id = ! empty( $settings['phone_number_id'] );
						$has_waba     = ! empty( $settings['business_account_id'] );

						if ( ! $has_token ) {
							$issues[] = esc_html__( 'WhatsApp Permanent Access Token is missing. Add it in Settings.', 'captain-funnel' );
						}
						if ( ! $has_phone_id ) {
							$issues[] = esc_html__( 'Phone Number ID is missing. Add it in Settings.', 'captain-funnel' );
						}
						if ( ! $has_waba ) {
							$issues[] = esc_html__( 'WhatsApp Business Account ID (WABA ID) is missing.', 'captain-funnel' );
						}

						return array(
							'ok'           => empty( $issues ),
							'has_token'    => $has_token,
							'has_phone_id' => $has_phone_id,
							'issues'       => $issues,
						);
					},
				)
			);
		}
	}

	CAPF_Abilities::get_instance();
}
