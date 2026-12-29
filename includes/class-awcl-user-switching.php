<?php
/**
 * Optional customer-only User Switching capability for Amelia staff (e.g. wpamelia-manager).
 *
 * Strictly restricts switching to customer/subscriber-only accounts — never admins or staff.
 *
 * @package Amelia_WC_Customer_Link
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class AWCL_User_Switching {

	/**
	 * Register capability filter when enabled.
	 */
	public static function register(): void {
		if ( ! AWCL_Admin::is_staff_customer_switching_enabled() ) {
			return;
		}

		// Priority 20 runs after User Switching's own priority-10 filter_user_has_cap().
		add_filter( 'user_has_cap', array( __CLASS__, 'filter_switch_to_customer_cap' ), 20, 4 );
	}

	/**
	 * Grant `switch_to_user` to Amelia staff strictly when targeting a customer-only account.
	 *
	 * @param array<string,bool> $allcaps All capabilities of the acting user.
	 * @param array<int,string>  $caps    Required primitive caps.
	 * @param array<int,mixed>   $args    [0] requested cap, [1] acting user ID, [2] target user ID.
	 * @param \WP_User           $user    Acting user object.
	 * @return array<string,bool>
	 */
	public static function filter_switch_to_customer_cap( array $allcaps, array $caps, array $args, \WP_User $user ): array {
		unset( $caps );

		if ( 'switch_to_user' !== ( $args[0] ?? '' ) ) {
			return $allcaps;
		}

		// Full site administrators keep unrestricted switching.
		if ( ! empty( $allcaps['manage_options'] ) ) {
			return $allcaps;
		}

		// Acting user must be non-admin Amelia staff/manager (never wpamelia-customer, which holds amelia_read_appointments).
		if ( empty( $allcaps['amelia_read_others_appointments'] ) && empty( $allcaps['amelia_read_customers'] ) ) {
			return $allcaps;
		}

		$target_id = isset( $args[2] ) ? (int) $args[2] : 0;
		if ( $target_id <= 0 || $target_id === (int) $user->ID ) {
			$allcaps['switch_to_user'] = false;
			return $allcaps;
		}

		$target = get_userdata( $target_id );
		if ( ! $target instanceof \WP_User || ! self::is_switchable_customer( $target ) ) {
			$allcaps['switch_to_user'] = false;
			return $allcaps;
		}

		$allcaps['switch_to_user'] = true;
		return $allcaps;
	}

	/**
	 * Whether a target user is strictly a customer/subscriber account with no elevated privileges.
	 */
	public static function is_switchable_customer( \WP_User $target ): bool {
		$roles = (array) $target->roles;
		if ( array() === $roles ) {
			return false;
		}

		$allowed_roles = (array) apply_filters( 'awcl_switchable_customer_roles', array( 'customer', 'subscriber', 'wpamelia-customer' ) );
		foreach ( $roles as $role ) {
			if ( ! in_array( $role, $allowed_roles, true ) ) {
				return false;
			}
		}

		$disallowed_caps = array(
			'amelia_read_others_appointments',
			'amelia_read_others_customers',
			'amelia_read_customers',
			'amelia_write_appointments',
			'amelia_read_settings',
			'edit_posts',
			'manage_woocommerce',
			'edit_shop_orders',
			'manage_options',
			'edit_users',
		);

		foreach ( $disallowed_caps as $cap ) {
			if ( user_can( $target, $cap ) ) {
				return false;
			}
		}

		return true;
	}
}
