<?php
/**
 * Optional booking-widget birthday collection: Amelia customer datepicker → native birthday.
 *
 * @package Amelia_WC_Customer_Link
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class AWCL_Birthday {

	public const DEFAULT_FIELD_LABEL = 'Date of birth';

	/**
	 * Enqueue the native date overlay on the public booking widget.
	 */
	public static function register_assets(): void {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ), 20 );
	}

	/**
	 * Load overlay CSS/JS when birthday collection is enabled.
	 */
	public static function enqueue_assets(): void {
		if ( is_admin() || ! AWCL_Admin::is_birthday_collection_enabled() ) {
			return;
		}

		$cf_id = self::stored_field_id();
		if ( $cf_id <= 0 ) {
			return;
		}

		$handle = 'awcl-birthday';

		wp_enqueue_style(
			$handle,
			plugins_url( 'assets/css/awcl-birthday.css', AWCL_PLUGIN_FILE ),
			array(),
			AWCL_VERSION
		);

		wp_enqueue_script(
			$handle,
			plugins_url( 'assets/js/awcl-birthday.js', AWCL_PLUGIN_FILE ),
			array(),
			AWCL_VERSION,
			true
		);

		$today  = new DateTimeImmutable( 'today', wp_timezone() );
		$config = wp_json_encode(
			array(
				'cfId' => $cf_id,
				'min'  => $today->modify( '-120 years' )->format( 'Y-m-d' ),
				'max'  => $today->format( 'Y-m-d' ),
			)
		);

		if ( false !== $config ) {
			wp_add_inline_script( $handle, 'window.awclBirthday = ' . $config . ';', 'before' );
		}
	}

	/**
	 * Ensure a customer datepicker exists and store its ID. Does not delete fields.
	 *
	 * @return int Custom field ID, or 0 if the table is missing / insert failed.
	 */
	public static function ensure_field(): int {
		if ( ! AWCL_Database::custom_fields_table_exists() ) {
			return 0;
		}

		$stored = self::stored_field_id();
		if ( $stored > 0 && AWCL_Database::custom_field_is_customer_datepicker( $stored ) ) {
			return $stored;
		}

		$found = AWCL_Database::find_customer_datepicker_id( self::preferred_labels() );
		if ( $found > 0 ) {
			update_option( AWCL_Admin::OPTION_BIRTHDAY_CF_ID, $found );
			return $found;
		}

		$created = AWCL_Database::insert_customer_datepicker( self::field_label() );
		if ( $created > 0 ) {
			update_option( AWCL_Admin::OPTION_BIRTHDAY_CF_ID, $created );
		}

		return $created;
	}

	/**
	 * Copy widget datepicker onto native birthday before Amelia creates/loads the customer.
	 *
	 * @param mixed $data Amelia booking payload.
	 * @return mixed
	 */
	public static function inject_birthday_before_booking( $data ) {
		try {
			if ( ! AWCL_Admin::is_birthday_collection_enabled() || ! is_array( $data ) ) {
				return $data;
			}

			if ( empty( $data['bookings'][0]['customer'] ) || ! is_array( $data['bookings'][0]['customer'] ) ) {
				return $data;
			}

			$cf_id = self::stored_field_id();
			if ( $cf_id <= 0 || ! AWCL_Database::custom_field_is_customer_datepicker( $cf_id ) ) {
				$cf_id = AWCL_Database::find_customer_datepicker_id( self::preferred_labels() );
				if ( $cf_id > 0 ) {
					update_option( AWCL_Admin::OPTION_BIRTHDAY_CF_ID, $cf_id );
				}
			}

			$customer     = $data['bookings'][0]['customer'];
			$from_payload = self::parse_ymd( $customer['birthday'] ?? null );
			$from_field   = $cf_id > 0 ? self::parse_ymd( self::custom_field_value( $customer, $cf_id ) ) : '';
			$ymd          = '' !== $from_payload ? $from_payload : $from_field;

			if ( '' === $ymd ) {
				return $data;
			}

			if ( '' === $from_payload ) {
				$data['bookings'][0]['customer']['birthday'] = $ymd;
			}

			$existing = self::existing_customer( $customer );
			if ( $existing && empty( $existing->birthday ) ) {
				AWCL_Database::set_birthday_if_empty( (int) $existing->id, $ymd );
			}

			return $data;
		} catch ( Throwable $e ) {
			self::log_throwable( $e, 'inject_birthday_before_booking' );
			return $data;
		}
	}

	/**
	 * Admin Status cell for the birthday custom field.
	 */
	public static function admin_status_text(): string {
		if ( ! AWCL_Admin::is_birthday_collection_enabled() ) {
			return __( 'Disabled', 'amelia-wc-customer-link' );
		}

		if ( ! AWCL_Database::custom_fields_table_exists() ) {
			return __( 'Custom fields table missing', 'amelia-wc-customer-link' );
		}

		$id = self::stored_field_id();
		if ( $id <= 0 || ! AWCL_Database::custom_field_is_customer_datepicker( $id ) ) {
			return __( 'Not created yet', 'amelia-wc-customer-link' );
		}

		return sprintf(
			/* translators: %d: Amelia custom field ID */
			__( 'Date of birth (ID %d)', 'amelia-wc-customer-link' ),
			$id
		);
	}

	/**
	 * Label written to Amelia when creating the field.
	 */
	public static function field_label(): string {
		$label = trim( (string) apply_filters( 'awcl_birthday_cf_label', __( 'Date of birth', 'amelia-wc-customer-link' ) ) );
		return '' !== $label ? $label : self::DEFAULT_FIELD_LABEL;
	}

	private static function stored_field_id(): int {
		return (int) get_option( AWCL_Admin::OPTION_BIRTHDAY_CF_ID, 0 );
	}

	/**
	 * @return list<string>
	 */
	private static function preferred_labels(): array {
		return array_values(
			array_unique(
				array_filter(
					array(
						self::field_label(),
						self::DEFAULT_FIELD_LABEL,
					)
				)
			)
		);
	}

	/**
	 * @param mixed $value Raw birthday or datepicker value.
	 */
	private static function parse_ymd( $value ): string {
		if ( $value instanceof DateTimeInterface ) {
			return $value->format( 'Y-m-d' );
		}

		if ( is_array( $value ) ) {
			if ( isset( $value['date'] ) ) {
				$value = $value['date'];
			} elseif ( array_key_exists( 0, $value ) ) {
				$value = $value[0];
			} else {
				return '';
			}
		}

		if ( ! is_string( $value ) && ! is_numeric( $value ) ) {
			return '';
		}

		return AWCL_Database::normalize_ymd( (string) $value );
	}

	/**
	 * @param array<string,mixed> $customer Booking customer payload.
	 * @return mixed
	 */
	private static function custom_field_value( array $customer, int $cf_id ) {
		$fields = $customer['customFields'] ?? null;
		if ( is_string( $fields ) ) {
			$decoded = json_decode( $fields, true );
			$fields  = is_array( $decoded ) ? $decoded : null;
		}

		if ( ! is_array( $fields ) ) {
			return null;
		}

		$entry = $fields[ $cf_id ] ?? $fields[ (string) $cf_id ] ?? null;
		if ( is_array( $entry ) && array_key_exists( 'value', $entry ) ) {
			return $entry['value'];
		}

		return $entry;
	}

	/**
	 * @param array<string,mixed> $customer Booking customer payload.
	 * @return object{id:int,email:string,firstName:string,lastName:string,externalId:?int,birthday:?string}|null
	 */
	private static function existing_customer( array $customer ) {
		$id = isset( $customer['id'] ) ? (int) $customer['id'] : 0;
		if ( $id > 0 ) {
			$by_id = AWCL_Database::get_customer_by_id( $id );
			if ( $by_id ) {
				return $by_id;
			}
		}

		$email = isset( $customer['email'] ) ? (string) $customer['email'] : '';
		if ( '' !== trim( $email ) ) {
			$by_email = AWCL_Database::get_customer_by_email( $email );
			if ( $by_email ) {
				return $by_email;
			}
		}

		$phone = isset( $customer['phone'] ) ? (string) $customer['phone'] : '';
		if ( '' !== trim( $phone ) ) {
			return AWCL_Database::get_customer_by_phone( $phone );
		}

		return null;
	}

	private static function log_throwable( Throwable $e, string $context ): void {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( sprintf( 'AWCL %s: %s in %s:%d', $context, $e->getMessage(), $e->getFile(), $e->getLine() ) );
		}
	}
}
