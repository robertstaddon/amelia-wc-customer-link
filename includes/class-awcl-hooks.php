<?php
/**
 * Amelia / WooCommerce / WordPress hooks that heal customer linking.
 *
 * @package Amelia_WC_Customer_Link
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class AWCL_Hooks {

	/**
	 * Wire runtime hooks.
	 */
	public static function register(): void {
		add_filter( 'amelia_before_booking_added_filter', array( AWCL_Birthday::class, 'inject_birthday_before_booking' ), 15, 1 );
		add_action( 'amelia_add_booking_to_wc_cart', array( AWCL_Mailchimp::class, 'put_subscribe_after_cart' ), 20, 1 );
		add_filter( 'amelia_before_booking_added_filter', array( __CLASS__, 'inject_external_id_before_booking' ), 20, 1 );

		add_action( 'amelia_after_booking_added', array( __CLASS__, 'on_booking_added' ), 20, 1 );
		add_action( 'amelia_after_appointment_booking_saved', array( __CLASS__, 'on_appointment_booking_saved' ), 20, 3 );
		add_action( 'amelia_after_event_booking_saved', array( __CLASS__, 'on_event_booking_saved' ), 20, 2 );
		add_action( 'amelia_after_package_booked_frontend', array( __CLASS__, 'on_package_booked' ), 20, 1 );
		add_action( 'amelia_after_customer_added', array( __CLASS__, 'on_customer_added' ), 20, 1 );

		add_action( 'user_register', array( __CLASS__, 'on_user_register' ), 20, 1 );
		add_action( 'woocommerce_created_customer', array( __CLASS__, 'on_user_register' ), 20, 1 );

		add_filter( 'amelia_get_wp_users_filter', array( __CLASS__, 'expand_wp_users_picker' ), 20, 1 );
	}

	/**
	 * Log unexpected failures without breaking checkout / booking.
	 */
	public static function log_throwable( Throwable $e, string $context ): void {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( sprintf( 'AWCL %s: %s in %s:%d', $context, $e->getMessage(), $e->getFile(), $e->getLine() ) );
		}
	}

	/**
	 * Stamp native birthday from Amelia Confirm JSON before Amelia’s WooCommerce handler.
	 *
	 * Stock Amelia does not run amelia_before_booking_added_filter on POST /payment/wc.
	 * The original body has customer.customFields[id].value as Y-m-d.
	 */
	public static function stamp_birthday_on_amelia_ajax(): void {
		try {
			if ( ! self::is_amelia_wc_payment_call() ) {
				return;
			}

			$call = self::amelia_call_param();
			AWCL_Birthday::debug_log( sprintf( 'ajax hit v=%s call=%s', AWCL_VERSION, $call ) );

			$raw = file_get_contents( 'php://input' );
			if ( ! is_string( $raw ) || '' === $raw ) {
				$raw = isset( $GLOBALS['HTTP_RAW_POST_DATA'] ) ? (string) $GLOBALS['HTTP_RAW_POST_DATA'] : '';
			}

			if ( '' === $raw ) {
				AWCL_Birthday::debug_log( 'ajax skip empty_body' );
				return;
			}

			$data = json_decode( $raw, true );
			if ( ! is_array( $data ) ) {
				AWCL_Birthday::debug_log( 'ajax skip json_fail ' . json_last_error_msg() );
				return;
			}

			$injected = AWCL_Birthday::inject_birthday_before_booking( $data );
			if ( is_array( $injected ) ) {
				$data = $injected;
			}
			AWCL_Mailchimp::remember_confirm_from_payload( $data );
		} catch ( Throwable $e ) {
			AWCL_Birthday::fail_log( 'ajax exception ' . $e->getMessage() );
			self::log_throwable( $e, 'stamp_birthday_on_amelia_ajax' );
		}
	}

	/**
	 * Amelia `call` query (e.g. /payment/wc, /calendar/events).
	 */
	public static function amelia_call_param(): string {
		$call = '';
		if ( isset( $_GET['call'] ) && is_string( $_GET['call'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Amelia query flag, not a form we own.
			$call = wp_unslash( $_GET['call'] );
		} elseif ( isset( $_REQUEST['call'] ) && is_string( $_REQUEST['call'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$call = wp_unslash( $_REQUEST['call'] );
		}

		$call = rawurldecode( $call );
		return is_string( $call ) ? $call : '';
	}

	/**
	 * Whether this admin-ajax request is Amelia’s WooCommerce Confirm.
	 */
	private static function is_amelia_wc_payment_call(): bool {
		return false !== strpos( self::amelia_call_param(), 'payment/wc' );
	}

	/**
	 * Before Amelia processes a WC booking request, stamp order user ID as customer externalId
	 * so new Amelia customer inserts can store the link.
	 *
	 * @param mixed $data Amelia booking payload.
	 * @return mixed
	 */
	public static function inject_external_id_before_booking( $data ) {
		try {
			if ( ! is_array( $data ) ) {
				return $data;
			}

			$order_id = 0;
			if ( ! empty( $data['payment']['wcOrderId'] ) ) {
				$order_id = (int) $data['payment']['wcOrderId'];
			}

			$preferred = self::preferred_wp_user_id_from_order( $order_id );
			if ( $preferred <= 0 ) {
				return $data;
			}

			$user = get_user_by( 'id', $preferred );
			if ( ! $user || AWCL_Linker::is_wp_user_blocked( $user ) ) {
				return $data;
			}

			$customer_email = '';
			if ( ! empty( $data['bookings'][0]['customer']['email'] ) ) {
				$customer_email = strtolower( trim( (string) $data['bookings'][0]['customer']['email'] ) );
			}
			if ( '' === $customer_email || strtolower( (string) $user->user_email ) !== $customer_email ) {
				return $data;
			}

			if ( AWCL_Database::is_external_id_taken( $preferred ) ) {
				return $data;
			}

			if ( empty( $data['bookings'][0]['customer'] ) || ! is_array( $data['bookings'][0]['customer'] ) ) {
				return $data;
			}

			$existing = $data['bookings'][0]['customer']['externalId'] ?? null;
			if ( ! empty( $existing ) ) {
				return $data;
			}

			$data['bookings'][0]['customer']['externalId'] = $preferred;

			return $data;
		} catch ( Throwable $e ) {
			self::log_throwable( $e, 'inject_external_id_before_booking' );
			return $data;
		}
	}

	/**
	 * @param mixed $data Command result data from Amelia.
	 */
	public static function on_booking_added( $data ): void {
		try {
			if ( ! is_array( $data ) ) {
				return;
			}

			$customer_id = self::extract_customer_id( $data );
			$email       = self::extract_customer_email( $data );
			$order_id    = self::extract_wc_order_id( $data );
			$preferred   = self::preferred_wp_user_id_from_order( $order_id );

			AWCL_Linker::ensure_linked(
				$customer_id > 0 ? $customer_id : null,
				$email !== '' ? $email : null,
				$preferred > 0 ? $preferred : null
			);
		} catch ( Throwable $e ) {
			self::log_throwable( $e, 'on_booking_added' );
		}
	}

	/**
	 * @param mixed $booking     Customer booking array.
	 * @param mixed $service     Service array.
	 * @param mixed $appointment Appointment array.
	 */
	public static function on_appointment_booking_saved( $booking, $service = null, $appointment = null ): void {
		try {
			unset( $service, $appointment );
			self::heal_from_booking_array( is_array( $booking ) ? $booking : null );
		} catch ( Throwable $e ) {
			self::log_throwable( $e, 'on_appointment_booking_saved' );
		}
	}

	/**
	 * @param mixed $booking Customer booking array.
	 * @param mixed $event   Event array.
	 */
	public static function on_event_booking_saved( $booking, $event = null ): void {
		try {
			unset( $event );
			self::heal_from_booking_array( is_array( $booking ) ? $booking : null );
		} catch ( Throwable $e ) {
			self::log_throwable( $e, 'on_event_booking_saved' );
		}
	}

	/**
	 * @param mixed $package_customer Package customer array.
	 */
	public static function on_package_booked( $package_customer ): void {
		try {
			if ( ! is_array( $package_customer ) ) {
				return;
			}

			$customer_id = isset( $package_customer['customerId'] ) ? (int) $package_customer['customerId'] : 0;
			$email       = '';
			if ( ! empty( $package_customer['customer']['email'] ) ) {
				$email = (string) $package_customer['customer']['email'];
			}

			AWCL_Linker::ensure_linked(
				$customer_id > 0 ? $customer_id : null,
				$email !== '' ? $email : null,
				null
			);
		} catch ( Throwable $e ) {
			self::log_throwable( $e, 'on_package_booked' );
		}
	}

	/**
	 * @param mixed $data Result data from AddCustomer.
	 */
	public static function on_customer_added( $data ): void {
		try {
			if ( ! is_array( $data ) ) {
				return;
			}

			$user = $data['user'] ?? $data['customer'] ?? null;
			if ( ! is_array( $user ) ) {
				return;
			}

			$id    = isset( $user['id'] ) ? (int) $user['id'] : 0;
			$email = isset( $user['email'] ) ? (string) $user['email'] : '';

			$result = AWCL_Linker::ensure_linked(
				$id > 0 ? $id : null,
				$email !== '' ? $email : null,
				null
			);

			if (
				$id > 0
				&& ( $result['message'] ?? '' ) === 'no_wp_user'
				&& AWCL_Admin::is_auto_create_enabled()
			) {
				AWCL_Linker::create_and_link( $id, AWCL_Admin::should_send_new_user_email() );
			}

			AWCL_Mailchimp::maybe_subscribe_customer( $user );
		} catch ( Throwable $e ) {
			self::log_throwable( $e, 'on_customer_added' );
		}
	}

	/**
	 * When a WP/WC account is created, link any matching unlinked Amelia customers
	 * and optionally create a linked Amelia customer row if none exists yet.
	 *
	 * @param int $user_id New WP user ID.
	 */
	public static function on_user_register( $user_id ): void {
		try {
			$user_id = (int) $user_id;
			if ( $user_id <= 0 ) {
				return;
			}

			$user = get_user_by( 'id', $user_id );
			if ( ! $user || AWCL_Linker::is_wp_user_blocked( $user ) ) {
				return;
			}

			$email = strtolower( (string) $user->user_email );
			if ( '' === $email ) {
				return;
			}

			$unlinked_ids = AWCL_Database::get_unlinked_customer_ids_by_email( $email );
			foreach ( $unlinked_ids as $amelia_id ) {
				AWCL_Linker::ensure_linked( $amelia_id, $email, $user_id );
			}

			if ( array() === $unlinked_ids && AWCL_Admin::is_auto_create_amelia_enabled() ) {
				AWCL_Linker::ensure_amelia_customer_for_wp_user( $user_id );
			}
		} catch ( Throwable $e ) {
			self::log_throwable( $e, 'on_user_register' );
		}
	}

	/**
	 * Expand Amelia's WP user picker so WooCommerce "customer" users appear.
	 *
	 * @param mixed $wp_users List of {value,label} from Amelia.
	 * @return mixed
	 */
	public static function expand_wp_users_picker( $wp_users ) {
		try {
			if ( ! is_array( $wp_users ) ) {
				$wp_users = array();
			}

			$existing_ids = array();
			foreach ( $wp_users as $item ) {
				if ( is_array( $item ) && isset( $item['value'] ) ) {
					$existing_ids[ (int) $item['value'] ] = true;
				}
			}

			$linked_ids = self::get_linked_external_ids();

			$extra = get_users(
				array(
					'role'   => AWCL_Linker::ROLE_WC_CUSTOMER,
					'fields' => array( 'ID', 'display_name', 'user_email' ),
					'number' => 500,
				)
			);

			foreach ( $extra as $user ) {
				$id = (int) $user->ID;
				if ( isset( $existing_ids[ $id ] ) || isset( $linked_ids[ $id ] ) ) {
					continue;
				}
				if ( 1 === $id ) {
					continue;
				}

				$wp_user = get_user_by( 'id', $id );
				if ( $wp_user && AWCL_Linker::is_wp_user_blocked( $wp_user ) ) {
					continue;
				}

				$label = $user->display_name ? (string) $user->display_name : (string) $user->user_email;
				if ( $user->user_email && false === strpos( $label, (string) $user->user_email ) ) {
					$label .= ' (' . $user->user_email . ')';
				}

				$wp_users[] = array(
					'value' => $id,
					'label' => $label,
				);
				$existing_ids[ $id ] = true;
			}

			return $wp_users;
		} catch ( Throwable $e ) {
			self::log_throwable( $e, 'expand_wp_users_picker' );
			return $wp_users;
		}
	}

	/**
	 * @param array<string,mixed>|null $booking Booking array.
	 */
	private static function heal_from_booking_array( ?array $booking ): void {
		if ( ! $booking ) {
			return;
		}

		$customer_id = isset( $booking['customerId'] ) ? (int) $booking['customerId'] : 0;
		$email       = '';
		if ( ! empty( $booking['customer']['email'] ) ) {
			$email = (string) $booking['customer']['email'];
		} elseif ( ! empty( $booking['email'] ) ) {
			$email = (string) $booking['email'];
		}

		AWCL_Linker::ensure_linked(
			$customer_id > 0 ? $customer_id : null,
			$email !== '' ? $email : null,
			null
		);
	}

	/**
	 * @param array<string,mixed> $data Result data.
	 */
	private static function extract_customer_id( array $data ): int {
		if ( ! empty( $data['customer']['id'] ) ) {
			return (int) $data['customer']['id'];
		}
		if ( ! empty( $data['booking']['customerId'] ) ) {
			return (int) $data['booking']['customerId'];
		}
		if ( ! empty( $data['bookings'][0]['customerId'] ) ) {
			return (int) $data['bookings'][0]['customerId'];
		}
		if ( ! empty( $data['bookings'][0]['customer']['id'] ) ) {
			return (int) $data['bookings'][0]['customer']['id'];
		}
		return 0;
	}

	/**
	 * @param array<string,mixed> $data Result data.
	 */
	private static function extract_customer_email( array $data ): string {
		if ( ! empty( $data['customer']['email'] ) ) {
			return (string) $data['customer']['email'];
		}
		if ( ! empty( $data['bookings'][0]['customer']['email'] ) ) {
			return (string) $data['bookings'][0]['customer']['email'];
		}
		return '';
	}

	/**
	 * @param array<string,mixed> $data Result data.
	 */
	private static function extract_wc_order_id( array $data ): int {
		if ( ! empty( $data['payment']['wcOrderId'] ) ) {
			return (int) $data['payment']['wcOrderId'];
		}
		if ( ! empty( $data['booking']['payments'][0]['wcOrderId'] ) ) {
			return (int) $data['booking']['payments'][0]['wcOrderId'];
		}
		return 0;
	}

	private static function preferred_wp_user_id_from_order( int $order_id ): int {
		if ( $order_id <= 0 || ! function_exists( 'wc_get_order' ) ) {
			return 0;
		}

		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return 0;
		}

		return (int) $order->get_user_id();
	}

	/**
	 * @return array<int,true>
	 */
	private static function get_linked_external_ids(): array {
		global $wpdb;
		if ( ! AWCL_Database::table_exists() ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is internal.
		$ids = $wpdb->get_col(
			'SELECT externalId FROM ' . AWCL_Database::users_table() . ' WHERE externalId IS NOT NULL'
		);

		$map = array();
		if ( is_array( $ids ) ) {
			foreach ( $ids as $id ) {
				$map[ (int) $id ] = true;
			}
		}
		return $map;
	}
}
