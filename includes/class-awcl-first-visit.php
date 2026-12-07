<?php
/**
 * Mark each customer's first Amelia appointment on admin Calendar and Bookings.
 *
 * @package Amelia_WC_Customer_Link
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class AWCL_First_Visit {

	public const COLOR = '#EA580C';

	public const DEFAULT_LABEL = 'First-Time!';

	/**
	 * Wire filters / ajax buffer when the setting is enabled.
	 */
	public static function register(): void {
		if ( ! AWCL_Admin::is_first_visit_marking_enabled() ) {
			return;
		}

		add_filter( 'amelia_get_appointments_filter', array( __CLASS__, 'filter_bookings_list' ), 20, 1 );
		add_action( 'wp_ajax_wpamelia_api', array( __CLASS__, 'maybe_buffer_calendar_events' ), 1 );
	}

	/**
	 * Rewrite Amelia Bookings list rows for first-visit appointments.
	 *
	 * @param mixed $appointments Amelia appointment list payload.
	 * @return mixed
	 */
	public static function filter_bookings_list( $appointments ) {
		try {
			if ( ! self::should_mark_admin_call( '/bookings/appointments' ) ) {
				return $appointments;
			}

			if ( ! is_array( $appointments ) || array() === $appointments ) {
				return $appointments;
			}

			// Grouped /appointments payloads are keyed by date with nested appointments.
			if ( self::looks_like_grouped_appointments( $appointments ) ) {
				return $appointments;
			}

			$customer_ids = array();
			foreach ( $appointments as $row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}
				if ( ( $row['type'] ?? '' ) === 'groupBooking' ) {
					continue;
				}
				$customer_id = self::customer_id_from_list_row( $row );
				if ( $customer_id > 0 ) {
					$customer_ids[] = $customer_id;
				}
			}

			$first_visits = AWCL_Database::first_visit_appointment_ids( $customer_ids );
			if ( array() === $first_visits ) {
				return $appointments;
			}

			foreach ( $appointments as &$row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}
				if ( ( $row['type'] ?? '' ) === 'groupBooking' ) {
					continue;
				}

				$appointment_id = isset( $row['id'] ) ? (int) $row['id'] : 0;
				$customer_id    = self::customer_id_from_list_row( $row );
				if ( $appointment_id <= 0 || $customer_id <= 0 ) {
					continue;
				}
				if ( ( $first_visits[ $customer_id ] ?? 0 ) !== $appointment_id ) {
					continue;
				}

				self::mark_list_row( $row );
			}
			unset( $row );

			return $appointments;
		} catch ( Throwable $e ) {
			AWCL_Hooks::log_throwable( $e, 'filter_bookings_list' );
			return $appointments;
		}
	}

	/**
	 * Start an output buffer for Amelia calendar/events JSON rewriting.
	 */
	public static function maybe_buffer_calendar_events(): void {
		try {
			if ( ! self::should_mark_admin_call( '/calendar/events' ) ) {
				return;
			}

			ob_start( array( __CLASS__, 'rewrite_calendar_events_buffer' ) );
		} catch ( Throwable $e ) {
			AWCL_Hooks::log_throwable( $e, 'maybe_buffer_calendar_events' );
		}
	}

	/**
	 * Output-buffer callback: mark first-visit single appointments in calendar JSON.
	 *
	 * @param string $output Buffered response body.
	 */
	public static function rewrite_calendar_events_buffer( string $output ): string {
		try {
			if ( '' === $output ) {
				return $output;
			}

			$decoded = json_decode( $output, true );
			if ( ! is_array( $decoded ) ) {
				return $output;
			}

			$events_by_date = null;
			if ( isset( $decoded['data']['events'] ) && is_array( $decoded['data']['events'] ) ) {
				$events_by_date =& $decoded['data']['events'];
			} elseif ( isset( $decoded['events'] ) && is_array( $decoded['events'] ) ) {
				$events_by_date =& $decoded['events'];
			}

			if ( ! is_array( $events_by_date ) ) {
				return $output;
			}

			$customer_ids = array();
			foreach ( $events_by_date as $day ) {
				if ( ! is_array( $day ) || empty( $day['events'] ) || ! is_array( $day['events'] ) ) {
					continue;
				}
				foreach ( $day['events'] as $event ) {
					if ( ! is_array( $event ) || ( $event['type'] ?? '' ) !== 'singleAppointment' ) {
						continue;
					}
					$customer_id = self::customer_id_from_calendar_event( $event );
					if ( $customer_id > 0 ) {
						$customer_ids[] = $customer_id;
					}
				}
			}

			$first_visits = AWCL_Database::first_visit_appointment_ids( $customer_ids );
			if ( array() === $first_visits ) {
				return $output;
			}

			foreach ( $events_by_date as &$day ) {
				if ( ! is_array( $day ) || empty( $day['events'] ) || ! is_array( $day['events'] ) ) {
					continue;
				}
				foreach ( $day['events'] as &$event ) {
					if ( ! is_array( $event ) || ( $event['type'] ?? '' ) !== 'singleAppointment' ) {
						continue;
					}
					$appointment_id = isset( $event['id'] ) ? (int) $event['id'] : 0;
					$customer_id    = self::customer_id_from_calendar_event( $event );
					if ( $appointment_id <= 0 || $customer_id <= 0 ) {
						continue;
					}
					if ( ( $first_visits[ $customer_id ] ?? 0 ) !== $appointment_id ) {
						continue;
					}
					self::mark_calendar_event( $event );
				}
				unset( $event );
			}
			unset( $day );

			$encoded = wp_json_encode( $decoded );
			return is_string( $encoded ) ? $encoded : $output;
		} catch ( Throwable $e ) {
			AWCL_Hooks::log_throwable( $e, 'rewrite_calendar_events_buffer' );
			return $output;
		}
	}

	/**
	 * @param string $call_fragment Path fragment to require in Amelia's call param.
	 */
	private static function should_mark_admin_call( string $call_fragment ): bool {
		if ( ! AWCL_Admin::is_first_visit_marking_enabled() ) {
			return false;
		}

		if ( ! is_user_logged_in() || ! current_user_can( 'amelia_read_appointments' ) ) {
			return false;
		}

		if ( ! self::referer_is_wp_admin() ) {
			return false;
		}

		$call = AWCL_Hooks::amelia_call_param();
		return '' !== $call_fragment && false !== strpos( $call, $call_fragment );
	}

	/**
	 * Whether the request referer points at wp-admin.
	 */
	private static function referer_is_wp_admin(): bool {
		$referer = wp_get_referer();
		if ( ! is_string( $referer ) || '' === $referer ) {
			$referer = isset( $_SERVER['HTTP_REFERER'] ) ? (string) wp_unslash( $_SERVER['HTTP_REFERER'] ) : '';
		}
		if ( '' === $referer ) {
			return false;
		}

		$path = (string) wp_parse_url( $referer, PHP_URL_PATH );
		return false !== strpos( $path, '/wp-admin' );
	}

	/**
	 * Grouped appointments payload uses date keys with nested appointments arrays.
	 *
	 * @param array<mixed> $appointments
	 */
	private static function looks_like_grouped_appointments( array $appointments ): bool {
		foreach ( $appointments as $key => $value ) {
			if ( ! is_array( $value ) ) {
				continue;
			}
			if ( isset( $value['appointments'] ) && is_array( $value['appointments'] ) ) {
				return true;
			}
			if ( is_string( $key ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $key ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param array<string,mixed> $row
	 */
	private static function customer_id_from_list_row( array $row ): int {
		if ( empty( $row['bookings'] ) || ! is_array( $row['bookings'] ) ) {
			return 0;
		}
		$booking = $row['bookings'][0] ?? null;
		if ( ! is_array( $booking ) ) {
			return 0;
		}
		if ( ! empty( $booking['customer']['id'] ) ) {
			return (int) $booking['customer']['id'];
		}
		if ( ! empty( $booking['customerId'] ) ) {
			return (int) $booking['customerId'];
		}
		return 0;
	}

	/**
	 * @param array<string,mixed> $event
	 */
	private static function customer_id_from_calendar_event( array $event ): int {
		if ( empty( $event['bookings'] ) || ! is_array( $event['bookings'] ) ) {
			return 0;
		}
		$booking = $event['bookings'][0] ?? null;
		if ( ! is_array( $booking ) ) {
			return 0;
		}
		if ( ! empty( $booking['customerId'] ) ) {
			return (int) $booking['customerId'];
		}
		if ( ! empty( $booking['customer']['id'] ) ) {
			return (int) $booking['customer']['id'];
		}
		return 0;
	}

	/**
	 * @param array<string,mixed> $row
	 */
	private static function mark_list_row( array &$row ): void {
		if ( ! isset( $row['service'] ) || ! is_array( $row['service'] ) ) {
			$row['service'] = array();
		}
		$row['service']['color'] = self::COLOR;
		$name                    = isset( $row['service']['name'] ) ? (string) $row['service']['name'] : '';
		$row['service']['name']  = self::prefixed_name( $name );
	}

	/**
	 * @param array<string,mixed> $event
	 */
	private static function mark_calendar_event( array &$event ): void {
		$event['mainColor']  = self::COLOR;
		$service_name        = isset( $event['serviceName'] ) ? (string) $event['serviceName'] : '';
		$event['serviceName'] = self::prefixed_name( $service_name );
	}

	/**
	 * Service-name prefix built from the configured label (e.g. "First-Time! · ").
	 */
	public static function name_prefix(): string {
		$label = AWCL_Admin::get_first_visit_label();
		return $label . ' · ';
	}

	private static function prefixed_name( string $name ): string {
		$prefix = self::name_prefix();
		if ( 0 === strpos( $name, $prefix ) ) {
			return $name;
		}
		return $prefix . $name;
	}
}
