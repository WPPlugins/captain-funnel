<?php
/**
 * MemberPress integration.
 *
 * @package captain-funnel
 * @license     GPL-2.0-or-later https://www.gnu.org/licenses/gpl-2.0.html
 * @copyright   Copyright (C) 2024 devangvachheta
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class CAPF_Integration_MemberPress
 */
class CAPF_Integration_MemberPress extends CAPF_Integration_Base {

	/**
	 * {@inheritDoc}
	 */
	public function get_slug(): string {
		return 'memberpress';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_label(): string {
		return 'MemberPress';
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
		return 'memberpress/memberpress.php';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_triggers(): array {
		$vars = $this->get_member_vars();
		return array(
			'mepr_signup'    => array(
				'label'       => __( 'Member Signup', 'captain-funnel' ),
				'description' => __( 'Fires when a MemberPress member signs up.', 'captain-funnel' ),
				'variables'   => $vars,
			),
			'mepr_expired'   => array(
				'label'       => __( 'Membership Expired', 'captain-funnel' ),
				'description' => __( 'Fires when a MemberPress membership expires.', 'captain-funnel' ),
				'variables'   => $vars,
			),
			'mepr_cancelled' => array(
				'label'       => __( 'Membership Cancelled', 'captain-funnel' ),
				'description' => __( 'Fires when a membership is cancelled.', 'captain-funnel' ),
				'variables'   => $vars,
			),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function register_hooks(): void {
		add_action( 'mepr-event-member-signup-record', array( $this, 'on_signup' ) );
		add_action( 'mepr-event-member-expired-record', array( $this, 'on_expired' ) );
		add_action( 'mepr-event-subscription-cancelled', array( $this, 'on_cancelled' ) );
	}

	/**
	 * Handle the signup event.
	 *
	 * @param mixed $event Event.
	 */
	public function on_signup( $event ): void {
		$this->handle( $event, 'mepr_signup' );
	}

	/**
	 * Handle the expired event.
	 *
	 * @param mixed $event Event.
	 */
	public function on_expired( $event ): void {
		$this->handle( $event, 'mepr_expired' );
	}

	/**
	 * Handle the cancelled event.
	 *
	 * @param mixed $event Event.
	 */
	public function on_cancelled( $event ): void {
		$this->handle( $event, 'mepr_cancelled' );
	}

	/**
	 * Handle the trigger and send the matching message.
	 *
	 * @param mixed  $event       Event.
	 * @param string $trigger_key Trigger key.
	 */
	private function handle( $event, string $trigger_key ): void {
		if ( ! isset( $event->args['member'] ) ) {
			return;
		}
		$member = $event->args['member'];
		$user   = get_user_by( 'id', $member->ID );
		if ( ! $user ) {
			return;
		}

		$phone           = preg_replace( '/[^0-9]/', '', get_user_meta( $user->ID, 'billing_phone', true ) );
		$membership_name = '';
		if ( isset( $event->args['membership'] ) ) {
			$membership_name = $event->args['membership']->post_title ?? '';
		}

		$vars = array(
			'{member_name}'     => $user->display_name,
			'{member_email}'    => $user->user_email,
			'{member_phone}'    => $phone,
			'{membership_name}' => sanitize_text_field( $membership_name ),
			'{expiry_date}'     => sanitize_text_field( $event->args['expiry_date'] ?? '' ),
		);

		if ( empty( $phone ) ) {
			$this->notify_admin( sprintf( /* translators: 1: membership name, 2: transaction status */ __( 'MemberPress: %1\$s - %2\$s', 'captain-funnel' ), $trigger_key, $user->user_email ) );
			return;
		}
		$this->fire_trigger( $trigger_key, $phone, $vars, $user->ID );
	}

	/**
	 * Get member vars.
	 *
	 * @return array
	 */
	private function get_member_vars(): array {
		return array(
			'{member_name}'     => __( 'Member display name', 'captain-funnel' ),
			'{member_email}'    => __( 'Member email', 'captain-funnel' ),
			'{member_phone}'    => __( 'Member phone (billing meta)', 'captain-funnel' ),
			'{membership_name}' => __( 'Membership level name', 'captain-funnel' ),
			'{expiry_date}'     => __( 'Membership expiry date', 'captain-funnel' ),
			'{site_name}'       => __( 'Website name', 'captain-funnel' ),
		);
	}
}
