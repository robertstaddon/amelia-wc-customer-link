<?php
/**
 * Optional WooCommerce Block Checkout birthday collection (single native date field).
 *
 * - Registers a single native Date of birth field (`type => date` on WC 11.2+, graceful text fallback on older WC)
 * - Injects customizable promo text above the field
 * - Optionally hides the field for logged-in customers who already have a birthday on file
 * - Stores YYYY-MM-DD and MM/DD in WC order meta and WP user meta
 * - Writes real YYYY-MM-DD to Amelia's native birthday column when empty (and upgrades legacy 1904 sentinel dates)
 * - Syncs MM/DD (and real YYYY-MM-DD for date-type DOB fields) to Mailchimp for subscribed contacts
 *
 * @package Amelia_WC_Customer_Link
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class AWCL_Checkout_Birthday {

	public const BIRTHDAY_FIELD    = 'awcl/birthday';
	public const META_BIRTHDAY_MD  = '_awcl_birthday_md';
	public const META_BIRTHDAY_YMD = '_awcl_birthday_ymd';
	public const LEGACY_META_MD    = '_awbf_birthday_md';
	public const CRON_SYNC_HOOK    = 'awcl_sync_checkout_birthday_mc';
	public const DEFAULT_PROMO     = 'Receive a special discount on your birthday';

	/**
	 * Wire WooCommerce Block Checkout and Mailchimp sync hooks.
	 */
	public static function register(): void {
		add_action( 'woocommerce_init', array( __CLASS__, 'maybe_register_fields' ), 20 );
		add_action( 'woocommerce_validate_additional_field', array( __CLASS__, 'validate_field' ), 10, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'save_from_order' ), 20, 1 );
		add_action( 'woocommerce_checkout_order_created', array( __CLASS__, 'save_from_order' ), 20, 1 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'maybe_enqueue_assets' ), 25 );

		// Attach birthday merge tags whenever Mailchimp for WooCommerce syncs a WP user.
		add_filter( 'mailchimp_sync_user_mergetags', array( __CLASS__, 'filter_mf_wc_user_mergetags' ), 20, 2 );

		// Delayed retry hook for first-time checkout newsletter opt-ins processed via Action Scheduler.
		add_action( self::CRON_SYNC_HOOK, array( __CLASS__, 'handle_scheduled_mailchimp_sync' ), 10, 2 );
	}

	/**
	 * Whether WooCommerce Blocks supports native `date` additional checkout fields (WC 11.2+).
	 */
	public static function supports_native_date_field(): bool {
		return class_exists( 'Automattic\\WooCommerce\\Blocks\\Domain\\Services\\CheckoutFieldTypes\\DateFieldType' );
	}

	/**
	 * Register a single optional Date of birth field natively on WooCommerce Block Checkout.
	 */
	public static function maybe_register_fields(): void {
		if ( ! AWCL_Admin::is_checkout_birthday_enabled() ) {
			return;
		}
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			return;
		}
		if ( self::should_hide_for_current_user() ) {
			return;
		}

		$field = array(
			'id'                         => self::BIRTHDAY_FIELD,
			'label'                      => __( 'Date of birth', 'amelia-wc-customer-link' ),
			'optionalLabel'              => __( 'Date of birth (optional)', 'amelia-wc-customer-link' ),
			'location'                   => 'order',
			'required'                   => false,
			'show_in_order_confirmation' => false,
		);

		if ( self::supports_native_date_field() ) {
			$field['type'] = 'date';
			$field['min']  = '-P120Y';
			$field['max']  = 'P0D';
		} else {
			$field['type']       = 'text';
			$field['attributes'] = array(
				'autocomplete' => 'bday',
				'placeholder'  => 'YYYY-MM-DD',
			);
		}

		woocommerce_register_additional_checkout_field( $field );
	}

	/**
	 * Validate submitted date on older WooCommerce (< 11.2) fallback text fields.
	 *
	 * @param \WP_Error $errors      Error bag.
	 * @param string    $field_key   Field ID.
	 * @param mixed     $field_value Submitted value.
	 */
	public static function validate_field( $errors, string $field_key, $field_value ): void {
		if ( ! $errors instanceof \WP_Error || self::BIRTHDAY_FIELD !== $field_key ) {
			return;
		}

		$raw = trim( (string) $field_value );
		if ( '' === $raw ) {
			return;
		}

		// WC 11.2+ native DateFieldType already validates YYYY-MM-DD and min/max.
		if ( self::supports_native_date_field() ) {
			return;
		}

		if ( '' === AWCL_Database::normalize_ymd( $raw ) ) {
			$errors->add(
				'awcl_invalid_birthday',
				__( 'Please enter a valid date of birth (YYYY-MM-DD).', 'amelia-wc-customer-link' )
			);
		}
	}

	/**
	 * Enqueue tiny script and CSS on Checkout to show customizable promo text above the date field.
	 */
	public static function maybe_enqueue_assets(): void {
		if ( is_admin() || ! function_exists( 'is_checkout' ) || ! is_checkout() ) {
			return;
		}
		if ( ! AWCL_Admin::is_checkout_birthday_enabled() || self::should_hide_for_current_user() ) {
			return;
		}

		$promo = AWCL_Admin::get_checkout_birthday_promo_text();
		if ( '' === $promo ) {
			return;
		}

		$handle = 'awcl-checkout-birthday';

		wp_enqueue_style(
			$handle,
			plugins_url( 'assets/css/awcl-checkout-birthday.css', AWCL_PLUGIN_FILE ),
			array(),
			AWCL_VERSION
		);

		wp_enqueue_script(
			$handle,
			plugins_url( 'assets/js/awcl-checkout-birthday.js', AWCL_PLUGIN_FILE ),
			array(),
			AWCL_VERSION,
			true
		);

		$config = wp_json_encode(
			array(
				'promoText' => $promo,
				'fieldId'   => self::BIRTHDAY_FIELD,
			)
		);

		if ( false !== $config ) {
			wp_add_inline_script( $handle, 'window.awclCheckoutBirthday = ' . $config . ';', 'before' );
		}
	}

	/**
	 * Persist Date of birth to Order meta, WP user meta, Amelia native birthday, and Mailchimp.
	 *
	 * @param mixed $order Processed WooCommerce order.
	 */
	public static function save_from_order( $order ): void {
		try {
			if ( ! $order instanceof \WC_Order || ! AWCL_Admin::is_checkout_birthday_enabled() ) {
				return;
			}

			$raw = trim( (string) $order->get_meta( '_wc_other/' . self::BIRTHDAY_FIELD ) );
			if ( '' === $raw ) {
				return;
			}

			$ymd = AWCL_Database::normalize_ymd( $raw );
			if ( '' === $ymd ) {
				return;
			}

			$md = substr( $ymd, 5, 2 ) . '/' . substr( $ymd, 8, 2 );

			// Guard against double-processing when both Store API and classic hooks fire.
			if ( $ymd === (string) $order->get_meta( self::META_BIRTHDAY_YMD ) ) {
				return;
			}

			$order->update_meta_data( self::META_BIRTHDAY_YMD, $ymd );
			$order->update_meta_data( self::META_BIRTHDAY_MD, $md );
			$order->save_meta_data();

			$user_id = (int) $order->get_customer_id();
			$email   = strtolower( sanitize_email( (string) $order->get_billing_email() ) );

			if ( $user_id > 0 ) {
				update_user_meta( $user_id, self::META_BIRTHDAY_YMD, $ymd );
				update_user_meta( $user_id, self::META_BIRTHDAY_MD, $md );
			}

			// Write real YYYY-MM-DD into Amelia customer table if currently empty (or upgrade legacy 1904 sentinel).
			self::stamp_amelia_customer_birthday( $email, $user_id, $ymd );

			// Sync birthday to Mailchimp audience birthday merge field(s) if already subscribed.
			if ( '' !== $email && is_email( $email ) ) {
				$synced = AWCL_Mailchimp::sync_checkout_birthday_md( $email, $md, $ymd );
				if ( ! $synced ) {
					$opted_in = '1' === (string) $order->get_meta( 'mailchimp_woocommerce_is_subscribed' )
						|| ( $user_id > 0 && '1' === (string) get_user_meta( $user_id, 'mailchimp_woocommerce_is_subscribed', true ) );
					if ( $opted_in && ! wp_next_scheduled( self::CRON_SYNC_HOOK, array( $email, $ymd ) ) ) {
						wp_schedule_single_event( time() + 90, self::CRON_SYNC_HOOK, array( $email, $ymd ) );
					}
				}
			}
		} catch ( Throwable $e ) {
			AWCL_Hooks::log_throwable( $e, 'checkout_birthday_save_from_order' );
		}
	}

	/**
	 * Delayed single-event Mailchimp sync after Mailchimp for WooCommerce processes a new checkout opt-in.
	 */
	public static function handle_scheduled_mailchimp_sync( string $email, string $value ): void {
		try {
			$ymd = AWCL_Database::normalize_ymd( $value );
			if ( '' !== $ymd ) {
				$md = substr( $ymd, 5, 2 ) . '/' . substr( $ymd, 8, 2 );
				AWCL_Mailchimp::sync_checkout_birthday_md( $email, $md, $ymd );
			} else {
				AWCL_Mailchimp::sync_checkout_birthday_md( $email, $value );
			}
		} catch ( Throwable $e ) {
			AWCL_Hooks::log_throwable( $e, 'checkout_birthday_cron_sync' );
		}
	}

	/**
	 * Attach saved birthday merge tags whenever Mailchimp for WooCommerce syncs a WP user.
	 *
	 * @param mixed $merge_fields Existing merge fields array.
	 * @param mixed $user         WP_User object.
	 * @return mixed
	 */
	public static function filter_mf_wc_user_mergetags( $merge_fields, $user ) {
		try {
			if ( ! is_array( $merge_fields ) || ! $user instanceof \WP_User ) {
				return $merge_fields;
			}
			if ( ! AWCL_Admin::is_checkout_birthday_enabled() && ! AWCL_Admin::is_birthday_collection_enabled() ) {
				return $merge_fields;
			}

			$user_id  = (int) $user->ID;
			$email    = strtolower( (string) $user->user_email );
			$md       = self::get_user_birthday_md( $user_id );
			$full_ymd = trim( (string) get_user_meta( $user_id, self::META_BIRTHDAY_YMD, true ) );
			$full_ymd = '' !== $full_ymd ? $full_ymd : null;

			$amelia_customer = AWCL_Database::get_customer_by_external_id( $user_id );
			if ( ! $amelia_customer && '' !== $email ) {
				$amelia_customer = AWCL_Database::get_customer_by_email( $email );
			}
			if ( $amelia_customer && ! empty( $amelia_customer->birthday ) ) {
				if ( null === $full_ymd || 0 === strpos( $full_ymd, '1904-' ) ) {
					$full_ymd = (string) $amelia_customer->birthday;
				}
				if ( '' === $md && preg_match( '/^\d{4}-(\d{2})-(\d{2})$/', (string) $amelia_customer->birthday, $m ) ) {
					$md = $m[1] . '/' . $m[2];
				}
			}

			if ( '' === $md ) {
				return $merge_fields;
			}

			$bday_tags = AWCL_Mailchimp::build_birthday_merge_fields( $md, $full_ymd );
			foreach ( $bday_tags as $tag => $value ) {
				if ( empty( $merge_fields[ $tag ] ) ) {
					$merge_fields[ $tag ] = $value;
				}
			}

			return $merge_fields;
		} catch ( Throwable $e ) {
			AWCL_Hooks::log_throwable( $e, 'filter_mf_wc_user_mergetags' );
			return $merge_fields;
		}
	}

	/**
	 * Whether the currently logged-in customer already has a birthday saved in WP meta or Amelia.
	 */
	public static function should_hide_for_current_user(): bool {
		if ( ! AWCL_Admin::should_hide_checkout_birthday_when_saved() || ! is_user_logged_in() ) {
			return false;
		}

		$user_id = get_current_user_id();
		if ( $user_id <= 0 ) {
			return false;
		}

		if ( '' !== self::get_user_birthday_md( $user_id ) ) {
			return true;
		}

		$amelia_customer = AWCL_Database::get_customer_by_external_id( $user_id );
		if ( ! $amelia_customer ) {
			$user = wp_get_current_user();
			if ( $user instanceof \WP_User && '' !== $user->user_email ) {
				$amelia_customer = AWCL_Database::get_customer_by_email( (string) $user->user_email );
			}
		}

		return $amelia_customer && ! empty( $amelia_customer->birthday );
	}

	/**
	 * Read saved MM/DD birthday from WP user meta (supporting legacy AWBF key too).
	 */
	private static function get_user_birthday_md( int $user_id ): string {
		if ( $user_id <= 0 ) {
			return '';
		}

		$ymd = AWCL_Database::normalize_ymd( (string) get_user_meta( $user_id, self::META_BIRTHDAY_YMD, true ) );
		if ( '' !== $ymd ) {
			return substr( $ymd, 5, 2 ) . '/' . substr( $ymd, 8, 2 );
		}

		$md = trim( (string) get_user_meta( $user_id, self::META_BIRTHDAY_MD, true ) );
		if ( '' !== $md ) {
			return $md;
		}

		return trim( (string) get_user_meta( $user_id, self::LEGACY_META_MD, true ) );
	}

	/**
	 * Stamp YYYY-MM-DD onto Amelia customer's native birthday column when empty
	 * (or upgrade a legacy 1904 sentinel date to a real year).
	 */
	private static function stamp_amelia_customer_birthday( string $email, int $wp_user_id, string $ymd ): void {
		$customer = $wp_user_id > 0 ? AWCL_Database::get_customer_by_external_id( $wp_user_id ) : null;
		if ( ! $customer && '' !== $email ) {
			$customer = AWCL_Database::get_customer_by_email( $email );
		}
		if ( ! $customer ) {
			return;
		}

		AWCL_Database::set_birthday_if_empty( (int) $customer->id, $ymd, true );
	}
}
