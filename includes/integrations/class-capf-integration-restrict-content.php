<?php
/**
 * Restrict Content Pro integration.
 *
 * @package captain-funnel
 * @license     GPL-2.0-or-later https://www.gnu.org/licenses/gpl-2.0.html
 * @copyright   Copyright (C) 2024 devangvachheta
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class CAPF_Integration_RestrictContent
 */
class CAPF_Integration_RestrictContent extends CAPF_Integration_Base {

	/**
	 * {@inheritDoc}
	 */
	public function get_slug(): string {
		return 'restrict_content';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_label(): string {
		return 'Restrict Content Pro';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_category(): string {
		return 'Membership';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_plugin_file(): string {
		return 'restrict-content-pro/restrict-content-pro.php';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_triggers(): array {
		$vars = array(
			'{member_name}'     => __( 'Member display name', 'captain-funnel' ),
			'{member_email}'    => __( 'Member email', 'captain-funnel' ),
			'{member_phone}'    => __( 'Member phone (meta)', 'captain-funnel' ),
			'{membership_name}' => __( 'Membership level name', 'captain-funnel' ),
			'{expiry_date}'     => __( 'Expiration date', 'captain-funnel' ),
			'{site_name}'       => __( 'Website name', 'captain-funnel' ),
		);

		return array(
			'rcp_activated' => array(
				'label'       => __( 'Membership Activated', 'captain-funnel' ),
				'description' => __( 'Fires when RCP membership is activated.', 'captain-funnel' ),
				'variables'   => $vars,
			),
			'rcp_expired'   => array(
				'label'       => __( 'Membership Expired', 'captain-funnel' ),
				'description' => __( 'Fires when RCP membership expires.', 'captain-funnel' ),
				'variables'   => $vars,
			),
			'rcp_cancelled' => array(
				'label'       => __( 'Membership Cancelled', 'captain-funnel' ),
				'description' => __( 'Fires when RCP membership is cancelled.', 'captain-funnel' ),
				'variables'   => $vars,
			),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function register_hooks(): void {
		add_action( 'rcp_membership_activated', array( $this, 'on_activated' ) );
		add_action( 'rcp_membership_expired', array( $this, 'on_expired' ) );
		add_action( 'rcp_membership_cancelled', array( $this, 'on_cancelled' ) );
	}

	/**
	 * Handle the activated event.
	 *
	 * @param mixed $membership Membership.
	 */
	public function on_activated( $membership ): void {
		$this->handle( $membership, 'rcp_activated' );
	}

	/**
	 * Handle the expired event.
	 *
	 * @param mixed $membership Membership.
	 */
	public function on_expired( $membership ): void {
		$this->handle( $membership, 'rcp_expired' );
	}

	/**
	 * Handle the cancelled event.
	 *
	 * @param mixed $membership Membership.
	 */
	public function on_cancelled( $membership ): void {
		$this->handle( $membership, 'rcp_cancelled' );
	}

	/**
	 * Handle the trigger and send the matching message.
	 *
	 * @param mixed  $membership  Membership.
	 * @param string $trigger_key Trigger key.
	 */
	private function handle( $membership, string $trigger_key ): void {
		if ( ! method_exists( $membership, 'get_user_id' ) ) {
			return;
		}
		$user_id = $membership->get_user_id();
		$user    = get_user_by( 'id', $user_id );
		if ( ! $user ) {
			return;
		}

		$phone = preg_replace( '/[^0-9]/', '', get_user_meta( $user_id, 'rcp_phone', true ) );
		$level = rcp_get_membership_level( $membership->get_object_id() );

		$vars = array(
			'{member_name}'     => $user->display_name,
			'{member_email}'    => $user->user_email,
			'{member_phone}'    => $phone,
			'{membership_name}' => $level ? sanitize_text_field( $level->get_name() ) : '',
			'{expiry_date}'     => sanitize_text_field( $membership->get_expiration_date() ),
		);

		if ( ! empty( $phone ) ) {
			$this->fire_trigger( $trigger_key, $phone, $vars, $user_id );
		} else {
			$this->notify_admin( sprintf( /* translators: 1: membership name, 2: status */ __( 'RCP: %1\$s - %2\$s', 'captain-funnel' ), $trigger_key, $user->user_email ) );
		}
	}
}
