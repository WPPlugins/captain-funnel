<?php
/**
 * Paid Memberships Pro integration.
 *
 * @package captain-funnel
 * @license     GPL-2.0-or-later https://www.gnu.org/licenses/gpl-2.0.html
 * @copyright   Copyright (C) 2024 devangvachheta
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class CAPF_Integration_PMPro
 */
class CAPF_Integration_PMPro extends CAPF_Integration_Base {

	/**
	 * {@inheritDoc}
	 */
	public function get_slug(): string {
		return 'pmpro';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_label(): string {
		return 'Paid Memberships Pro';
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
		return 'paid-memberships-pro/paid-memberships-pro.php';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_triggers(): array {
		$vars = array(
			'{member_name}'     => __( 'Member display name', 'captain-funnel' ),
			'{member_email}'    => __( 'Member email', 'captain-funnel' ),
			'{member_phone}'    => __( 'Member phone (billing meta)', 'captain-funnel' ),
			'{membership_name}' => __( 'Membership level name', 'captain-funnel' ),
			'{site_name}'       => __( 'Website name', 'captain-funnel' ),
		);

		return array(
			'pmpro_activated' => array(
				'label'       => __( 'Membership Activated', 'captain-funnel' ),
				'description' => __( 'Fires when PMPro membership is activated.', 'captain-funnel' ),
				'variables'   => $vars,
			),
			'pmpro_expired'   => array(
				'label'       => __( 'Membership Expired', 'captain-funnel' ),
				'description' => __( 'Fires when PMPro membership expires.', 'captain-funnel' ),
				'variables'   => $vars,
			),
			'pmpro_cancelled' => array(
				'label'       => __( 'Membership Cancelled', 'captain-funnel' ),
				'description' => __( 'Fires when PMPro membership is cancelled.', 'captain-funnel' ),
				'variables'   => $vars,
			),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function register_hooks(): void {
		add_action( 'pmpro_after_change_membership_level', array( $this, 'on_level_change' ), 10, 2 );
	}

	/**
	 * Handle the level change event.
	 *
	 * @param int $level_id Level ID.
	 * @param int $user_id  User ID.
	 */
	public function on_level_change( int $level_id, int $user_id ): void {
		$user = get_user_by( 'id', $user_id );
		if ( ! $user ) {
			return;
		}

		$phone = preg_replace( '/[^0-9]/', '', get_user_meta( $user_id, 'pmpro_bphone', true ) );
		$level = pmpro_getLevel( $level_id );

		$vars = array(
			'{member_name}'     => $user->display_name,
			'{member_email}'    => $user->user_email,
			'{member_phone}'    => $phone,
			'{membership_name}' => $level ? sanitize_text_field( $level->name ) : '',
		);

		$trigger_key = $level_id > 0 ? 'pmpro_activated' : 'pmpro_cancelled';

		if ( ! empty( $phone ) ) {
			$this->fire_trigger( $trigger_key, $phone, $vars, $user_id );
		} else {
			$this->notify_admin( sprintf( /* translators: 1: membership level, 2: status */ __( 'PMPro: %1\$s - %2\$s', 'captain-funnel' ), $trigger_key, $user->user_email ) );
		}
	}
}
