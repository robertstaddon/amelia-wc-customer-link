<?php
/**
 * Optional WooCommerce Block Checkout birthday collection (Month + Day, no year).
 *
 * - Registers native Additional Checkout Fields (Birthday month + Birthday day)
 * - Injects customizable promo text above the dropdowns
 * - Optionally hides fields for logged-in customers who already have a birthday on file
 * - Stores MM/DD in WC order meta and WP user meta
 * - Writes 1904-MM-DD (sentinel leap year) to Amelia's native birthday column when empty
 * - Syncs MM/DD to Mailchimp's audience birthday merge field(s) (e.g. MMERGE10) for subscribed contacts
 *
 * @package Amelia_WC_Customer_Link
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class AWCL_Checkout_Birthday {

	public const MONTH_FIELD       = 'awcl/birthday-month';
	public const DAY_FIELD         = 'awcl/birthday-day';
	public const SENTINEL_YEAR     = '1904'; // Leap year so Feb 29 is valid in MySQL DATE.
	public const META_BIRTHDAY_MD  = '_awcl_birthday_md';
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
	 * Register optional Month + Day birthday dropdowns natively on WooCommerce Block Checkout.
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

		$months = array(
			array( 'value' => '01', 'label' => __( 'January', 'amelia-wc-customer-link' ) ),
			array( 'value' => '02', 'label' => __( 'February', 'amelia-wc-customer-link' ) ),
			array( 'value' => '03', 'label' => __( 'March', 'amelia-wc-customer-link' ) ),
			array( 'value' => '04', 'label' => __( 'April', 'amelia-wc-customer-link' ) ),
			array( 'value' => '05', 'label' => __( 'May', 'amelia-wc-customer-link' ) ),
			array( 'value' => '06', 'label' => __( 'June', 'amelia-wc-customer-link' ) ),
			array( 'value' => '07', 'label' => __( 'July', 'amelia-wc-customer-link' ) ),
			array( 'value' => '08', 'label' => __( 'August', 'amelia-wc-customer-link' ) ),
			array( 'value' => '09', 'label' => __( 'September', 'amelia-wc-customer-link' ) ),
			array( 'value' => '10', 'label' => __( 'October', 'amelia-wc-customer-link' ) ),
			array( 'value' => '11', 'label' => __( 'November', 'amelia-wc-customer-link' ) ),
			array( 'value' => '12', 'label' => __( 'December', 'amelia-wc-customer-link' ) ),
		);

		$days = array();
		for ( $d = 1; $d <= 31; $d++ ) {
			$val    = str_pad( (string) $d, 2, '0', STR_PAD_LEFT );
			$days[] = array(
				'value' => $val,
				'label' => (string) $d,
			);
		}

		woocommerce_register_additional_checkout_field(
			array(
				'id'                         => self::MONTH_FIELD,
				'label'                      => __( 'Birthday month', 'amelia-wc-customer-link' ),
				'optionalLabel'              => __( 'Birthday month (optional)', 'amelia-wc-customer-link' ),
				'location'                   => 'order',
				'type'                       => 'select',
				'required'                   => false,
				'options'                    => $months,
				'show_in_order_confirmation' => false,
			)
		);

		woocommerce_register_additional_checkout_field(
			array(
				'id'                         => self::DAY_FIELD,
				'label'                      => __( 'Birthday day', 'amelia-wc-customer-link' ),
				'optionalLabel'              => __( 'Birthday day (optional)', 'amelia-wc-customer-link' ),
				'location'                   => 'order',
				'type'                       => 'select',
				'required'                   => false,
				'options'                    => $days,
				'show_in_order_confirmation' => false,
			)
		);
	}

	/**
	 * Validate submitted birthday day field.
	 *
	 * @param \WP_Error $errors      Error bag.
	 * @param string    $field_key   Field ID.
	 * @param mixed     $field_value Submitted value.
	 */
	public static function validate_field( $errors, string $field_key, $field_value ): void {
		if ( ! $errors instanceof \WP_Error ) {
			return;
		}
		if ( self::DAY_FIELD !== $field_key ) {
			return;
		}

		$day = trim( (string) $field_value );
		if ( '' === $day ) {
			return;
		}

		$day_int = (int) $day;
		if ( $day_int < 1 || $day_int > 31 ) {
			$errors->add( 'awcl_invalid_bday_day', __( 'Please select a valid birthday day.', 'amelia-wc-customer-link' ) );
		}
	}

	/**
	 * Enqueue tiny script and CSS on Checkout to show customizable promo text above the dropdowns.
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
				'monthId'   => self::MONTH_FIELD,
				'dayId'     => self::DAY_FIELD,
			)
		);

		if ( false !== $config ) {
			wp_add_inline_script( $handle, 'window.awclCheckoutBirthday = ' . $config . ';', 'before' );
		}
	}

	/**
	 * Persist Month + Day birthday to Order meta, WP user meta, Amelia (1904-MM-DD), and Mailchimp.
	 *
	 * @param mixed $order Processed WooCommerce order.
	 */
	public static function save_from_order( $order ): void {
		try {
			if ( ! $order instanceof \WC_Order || ! AWCL_Admin::is_checkout_birthday_enabled() ) {
				return;
			}

			$month = trim( (string) $order->get_meta( '_wc_other/' . self::MONTH_FIELD ) );
			$day   = trim( (string) $order->get_meta( '_wc_other/' . self::DAY_FIELD ) );

			if ( '' === $month || '' === $day ) {
				return;
			}

			$m_int = (int) $month;
			$d_int = (int) $day;
			if ( ! checkdate( $m_int, $d_int, (int) self::SENTINEL_YEAR ) ) {
				return;
			}

			$mm  = str_pad( (string) $m_int, 2, '0', STR_PAD_LEFT );
			$dd  = str_pad( (string) $d_int, 2, '0', STR_PAD_LEFT );
			$md  = "{$mm}/{$dd}";
			$ymd = self::SENTINEL_YEAR . "-{$mm}-{$dd}";

			// Guard against double-processing when both Store API and classic hooks fire.
			if ( $md === (string) $order->get_meta( self::META_BIRTHDAY_MD ) ) {
				return;
			}

			$order->update_meta_data( self::META_BIRTHDAY_MD, $md );
			$order->save_meta_data();

			$user_id = (int) $order->get_customer_id();
			$email   = strtolower( sanitize_email( (string) $order->get_billing_email() ) );

			if ( $user_id > 0 ) {
				update_user_meta( $user_id, self::META_BIRTHDAY_MD, $md );
			}

			// Write sentinel-year DATE (1904-MM-DD) into Amelia customer table if currently empty.
			self::stamp_amelia_customer_birthday( $email, $user_id, $ymd );

			// Sync MM/DD to Mailchimp audience birthday merge field(s) if already subscribed.
			if ( '' !== $email && is_email( $email ) ) {
				$synced = AWCL_Mailchimp::sync_checkout_birthday_md( $email, $md );
				if ( ! $synced ) {
					// Brand-new checkout opt-ins are queued asynchronously by Mailchimp for WooCommerce;
					// schedule one lightweight follow-up sync after the subscriber job runs.
					$opted_in = '1' === (string) $order->get_meta( 'mailchimp_woocommerce_is_subscribed' )
						|| ( $user_id > 0 && '1' === (string) get_user_meta( $user_id, 'mailchimp_woocommerce_is_subscribed', true ) );
					if ( $opted_in && ! wp_next_scheduled( self::CRON_SYNC_HOOK, array( $email, $md ) ) ) {
						wp_schedule_single_event( time() + 90, self::CRON_SYNC_HOOK, array( $email, $md ) );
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
	public static function handle_scheduled_mailchimp_sync( string $email, string $md ): void {
		try {
			AWCL_Mailchimp::sync_checkout_birthday_md( $email, $md );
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
			$full_ymd = null;

			$amelia_customer = AWCL_Database::get_customer_by_external_id( $user_id );
			if ( ! $amelia_customer && '' !== $email ) {
				$amelia_customer = AWCL_Database::get_customer_by_email( $email );
			}
			if ( $amelia_customer && ! empty( $amelia_customer->birthday ) ) {
				$full_ymd = (string) $amelia_customer->birthday;
				if ( '' === $md && preg_match( '/^\d{4}-(\d{2})-(\d{2})$/', $full_ymd, $m ) ) {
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

		$md = trim( (string) get_user_meta( $user_id, self::META_BIRTHDAY_MD, true ) );
		if ( '' !== $md ) {
			return $md;
		}

		return trim( (string) get_user_meta( $user_id, self::LEGACY_META_MD, true ) );
	}

	/**
	 * Stamp 1904-MM-DD onto Amelia customer's native birthday column when currently empty.
	 */
	private static function stamp_amelia_customer_birthday( string $email, int $wp_user_id, string $ymd ): void {
		$customer = $wp_user_id > 0 ? AWCL_Database::get_customer_by_external_id( $wp_user_id ) : null;
		if ( ! $customer && '' !== $email ) {
			$customer = AWCL_Database::get_customer_by_email( $email );
		}
		if ( ! $customer ) {
			return;
		}

		AWCL_Database::set_birthday_if_empty( (int) $customer->id, $ymd, false );
	}
}
