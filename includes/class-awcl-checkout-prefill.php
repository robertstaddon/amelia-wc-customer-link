<?php
/**
 * Prefill WooCommerce customer billing from Amelia cart meta (Checkout Blocks / Store API).
 *
 * Amelia classic checkout uses woocommerce_checkout_get_value. Blocks hydrate from
 * WC()->customer via the Store API, so empty billing fields are copied here instead.
 *
 * @package Amelia_WC_Customer_Link
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class AWCL_Checkout_Prefill {

	/**
	 * Cart item key Amelia uses for booking payload (WooCommerceService::AMELIA).
	 */
	private const CART_META_KEY = 'ameliabooking';

	/**
	 * Wire cart-session and add-to-cart hooks.
	 */
	public static function register(): void {
		add_action( 'woocommerce_cart_loaded_from_session', array( __CLASS__, 'maybe_prefill' ), 20, 0 );
		add_action( 'woocommerce_add_to_cart', array( __CLASS__, 'maybe_prefill' ), 20, 0 );
	}

	/**
	 * Copy Amelia widget customer onto empty WC billing fields.
	 */
	public static function maybe_prefill(): void {
		try {
			/**
			 * Whether to copy Amelia cart customer onto empty WooCommerce billing fields.
			 *
			 * @param bool $enabled Default true.
			 */
			if ( ! apply_filters( 'awcl_prefill_block_checkout', true ) ) {
				return;
			}

			if ( ! function_exists( 'WC' ) || ! WC()->cart || ! WC()->customer ) {
				return;
			}

			$customer = WC()->customer;
			if ( ! $customer instanceof WC_Customer ) {
				return;
			}

			$amelia = self::first_amelia_customer_from_cart();
			if ( null === $amelia ) {
				return;
			}

			$changed = false;

			$first_name = sanitize_text_field( (string) ( $amelia['firstName'] ?? '' ) );
			if ( '' !== $first_name && self::is_empty_field( $customer->get_billing_first_name() ) ) {
				$customer->set_billing_first_name( $first_name );
				$changed = true;
			}

			$last_name = sanitize_text_field( (string) ( $amelia['lastName'] ?? '' ) );
			if ( '' !== $last_name && self::is_empty_field( $customer->get_billing_last_name() ) ) {
				$customer->set_billing_last_name( $last_name );
				$changed = true;
			}

			$email = sanitize_email( (string) ( $amelia['email'] ?? '' ) );
			if ( '' !== $email && is_email( $email ) && self::is_empty_field( $customer->get_billing_email() ) ) {
				$customer->set_billing_email( $email );
				$changed = true;
			}

			$phone = sanitize_text_field( (string) ( $amelia['phone'] ?? '' ) );
			if ( function_exists( 'wc_sanitize_phone_number' ) ) {
				$phone = wc_sanitize_phone_number( $phone );
			}
			if ( '' !== $phone && self::is_empty_field( $customer->get_billing_phone() ) ) {
				$customer->set_billing_phone( $phone );
				$changed = true;
			}

			if ( $changed ) {
				$customer->save();
			}
		} catch ( Throwable $e ) {
			self::log_throwable( $e, 'checkout_prefill' );
		}
	}

	/**
	 * First Amelia cart-item customer payload, if any.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function first_amelia_customer_from_cart(): ?array {
		foreach ( WC()->cart->get_cart() as $item ) {
			if ( empty( $item[ self::CART_META_KEY ] ) || ! is_array( $item[ self::CART_META_KEY ] ) ) {
				continue;
			}

			$customer = $item[ self::CART_META_KEY ]['bookings'][0]['customer'] ?? null;
			if ( is_array( $customer ) ) {
				return $customer;
			}
		}

		return null;
	}

	/**
	 * @param mixed $value Billing field value from WC_Customer.
	 */
	private static function is_empty_field( $value ): bool {
		return '' === trim( (string) $value );
	}

	/**
	 * Log unexpected failures without breaking checkout.
	 */
	private static function log_throwable( Throwable $e, string $context ): void {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( sprintf( 'AWCL %s: %s in %s:%d', $context, $e->getMessage(), $e->getFile(), $e->getLine() ) );
		}
	}
}
