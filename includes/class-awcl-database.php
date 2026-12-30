<?php
/**
 * Database helpers for Amelia users and custom fields tables.
 *
 * @package Amelia_WC_Customer_Link
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class AWCL_Database {

	/** @var bool|null Cached table existence for the current request. */
	private static ?bool $table_exists = null;

	/** @var bool|null Cached custom fields table existence for the current request. */
	private static ?bool $custom_fields_table_exists = null;

	/**
	 * Fully qualified Amelia users table name.
	 */
	public static function users_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'amelia_users';
	}

	/**
	 * Fully qualified Amelia custom fields table name.
	 */
	public static function custom_fields_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'amelia_custom_fields';
	}

	/**
	 * Fully qualified Amelia customer bookings table name.
	 */
	public static function customer_bookings_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'amelia_customer_bookings';
	}

	/**
	 * Fully qualified Amelia appointments table name.
	 */
	public static function appointments_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'amelia_appointments';
	}

	/**
	 * Whether Amelia booking tables needed for first-visit detection exist.
	 */
	public static function booking_tables_exist(): bool {
		return self::table_name_exists( self::customer_bookings_table() )
			&& self::table_name_exists( self::appointments_table() );
	}

	/**
	 * Map of Amelia customer ID => earliest qualifying appointment ID (first visit).
	 *
	 * Qualifying = customer booking status approved or pending. Ties on bookingStart
	 * break toward the lower appointment ID.
	 *
	 * @param int[] $customer_ids Amelia customer IDs.
	 * @return array<int,int>
	 */
	public static function first_visit_appointment_ids( array $customer_ids ): array {
		global $wpdb;

		$ids = array();
		foreach ( $customer_ids as $id ) {
			$id = (int) $id;
			if ( $id > 0 ) {
				$ids[ $id ] = $id;
			}
		}
		$ids = array_values( $ids );

		if ( array() === $ids || ! self::booking_tables_exist() ) {
			return array();
		}

		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$bookings     = self::customer_bookings_table();
		$appointments = self::appointments_table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table names and IN() placeholders are built safely.
		$sql = $wpdb->prepare(
			"SELECT cb.customerId AS customerId, a.id AS appointmentId
			FROM {$bookings} cb
			INNER JOIN {$appointments} a ON a.id = cb.appointmentId
			WHERE cb.customerId IN ({$placeholders})
				AND cb.appointmentId IS NOT NULL
				AND cb.status IN ('approved', 'pending')
				AND NOT EXISTS (
					SELECT 1
					FROM {$bookings} cb2
					INNER JOIN {$appointments} a2 ON a2.id = cb2.appointmentId
					WHERE cb2.customerId = cb.customerId
						AND cb2.appointmentId IS NOT NULL
						AND cb2.status IN ('approved', 'pending')
						AND (
							a2.bookingStart < a.bookingStart
							OR ( a2.bookingStart = a.bookingStart AND a2.id < a.id )
						)
				)",
			...$ids
		);

		if ( ! is_string( $sql ) || '' === $sql ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above.
		$rows = $wpdb->get_results( $sql );

		$map = array();
		if ( ! is_array( $rows ) ) {
			return $map;
		}

		foreach ( $rows as $row ) {
			if ( ! is_object( $row ) ) {
				continue;
			}
			$customer_id    = isset( $row->customerId ) ? (int) $row->customerId : 0;
			$appointment_id = isset( $row->appointmentId ) ? (int) $row->appointmentId : 0;
			if ( $customer_id > 0 && $appointment_id > 0 ) {
				$map[ $customer_id ] = $appointment_id;
			}
		}

		return $map;
	}

	/**
	 * Whether the Amelia users table exists.
	 */
	public static function table_exists(): bool {
		if ( null !== self::$table_exists ) {
			return self::$table_exists;
		}

		self::$table_exists = self::table_name_exists( self::users_table() );

		return self::$table_exists;
	}

	/**
	 * Whether the Amelia custom fields table exists.
	 */
	public static function custom_fields_table_exists(): bool {
		if ( null !== self::$custom_fields_table_exists ) {
			return self::$custom_fields_table_exists;
		}

		self::$custom_fields_table_exists = self::table_name_exists( self::custom_fields_table() );

		return self::$custom_fields_table_exists;
	}

	/**
	 * @return object{id:int,email:string,firstName:string,lastName:string,phone:string,externalId:?int,birthday:?string}|null
	 */
	public static function get_customer_by_id( int $id ) {
		global $wpdb;
		if ( $id <= 0 || ! self::table_exists() ) {
			return null;
		}

		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id, email, firstName, lastName, phone, externalId, birthday
				FROM ' . self::users_table() . '
				WHERE id = %d AND type = %s
				LIMIT 1',
				$id,
				'customer'
			)
		);

		return self::normalize_customer_row( $row );
	}

	/**
	 * @return object{id:int,email:string,firstName:string,lastName:string,phone:string,externalId:?int,birthday:?string}|null
	 */
	public static function get_customer_by_email( string $email ) {
		global $wpdb;
		$email = strtolower( trim( $email ) );
		if ( '' === $email || ! self::table_exists() ) {
			return null;
		}

		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id, email, firstName, lastName, phone, externalId, birthday
				FROM ' . self::users_table() . '
				WHERE LOWER(TRIM(email)) = %s AND type = %s
				LIMIT 1',
				$email,
				'customer'
			)
		);

		return self::normalize_customer_row( $row );
	}

	/**
	 * @return object{id:int,email:string,firstName:string,lastName:string,phone:string,externalId:?int,birthday:?string}|null
	 */
	public static function get_customer_by_phone( string $phone ) {
		global $wpdb;
		$phone = trim( $phone );
		if ( '' === $phone || ! self::table_exists() ) {
			return null;
		}

		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id, email, firstName, lastName, phone, externalId, birthday
				FROM ' . self::users_table() . '
				WHERE phone = %s AND type = %s
				LIMIT 1',
				$phone,
				'customer'
			)
		);

		return self::normalize_customer_row( $row );
	}

	/**
	 * @return object{id:int,email:string,firstName:string,lastName:string,phone:string,externalId:?int,birthday:?string}|null
	 */
	public static function get_customer_by_external_id( int $wp_user_id ) {
		global $wpdb;
		if ( $wp_user_id <= 0 || ! self::table_exists() ) {
			return null;
		}

		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id, email, firstName, lastName, phone, externalId, birthday
				FROM ' . self::users_table() . '
				WHERE externalId = %d AND type = %s
				LIMIT 1',
				$wp_user_id,
				'customer'
			)
		);

		return self::normalize_customer_row( $row );
	}

	/**
	 * Set native birthday only when the customer currently has none
	 * (or optionally upgrade a 1904 sentinel-year date to a real year).
	 */
	public static function set_birthday_if_empty( int $amelia_id, string $ymd, bool $allow_upgrade_sentinel = false ): bool {
		global $wpdb;
		$ymd = self::normalize_ymd( $ymd );
		if ( $amelia_id <= 0 || '' === $ymd || ! self::table_exists() ) {
			return false;
		}

		if ( $allow_upgrade_sentinel && 0 !== strpos( $ymd, '1904-' ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is internal.
			$sql = $wpdb->prepare(
				'UPDATE ' . self::users_table() . '
				SET birthday = %s
				WHERE id = %d
					AND type = %s
					AND (birthday IS NULL OR CAST(birthday AS CHAR) IN (%s, %s) OR CAST(birthday AS CHAR) LIKE %s)',
				$ymd,
				$amelia_id,
				'customer',
				'0000-00-00',
				'0000-00-00 00:00:00',
				'1904-%'
			);
		} else {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is internal.
			$sql = $wpdb->prepare(
				'UPDATE ' . self::users_table() . '
				SET birthday = %s
				WHERE id = %d
					AND type = %s
					AND (birthday IS NULL OR CAST(birthday AS CHAR) IN (%s, %s))',
				$ymd,
				$amelia_id,
				'customer',
				'0000-00-00',
				'0000-00-00 00:00:00'
			);
		}

		$result = $wpdb->query( $sql );

		return is_int( $result ) && $result > 0;
	}

	/**
	 * Last $wpdb error after a birthday update (empty string if none).
	 */
	public static function last_error(): string {
		global $wpdb;
		return is_string( $wpdb->last_error ) ? $wpdb->last_error : '';
	}

	/**
	 * Whether a custom field is a customer-saved datepicker.
	 */
	public static function custom_field_is_customer_datepicker( int $id ): bool {
		global $wpdb;
		if ( $id <= 0 || ! self::custom_fields_table_exists() ) {
			return false;
		}

		$found = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM ' . self::custom_fields_table() . '
				WHERE id = %d AND type = %s AND saveType = %s
				LIMIT 1',
				$id,
				'datepicker',
				'customer'
			)
		);

		return (int) $found === $id;
	}

	/**
	 * Find an existing customer datepicker, preferring an exact label match.
	 *
	 * @param list<string> $preferred_labels Labels to prefer when several fields exist.
	 */
	public static function find_customer_datepicker_id( array $preferred_labels = array() ): int {
		global $wpdb;
		if ( ! self::custom_fields_table_exists() ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is internal.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, label FROM ' . self::custom_fields_table() . '
				WHERE type = %s AND saveType = %s
				ORDER BY position ASC, id ASC',
				'datepicker',
				'customer'
			)
		);

		if ( ! is_array( $rows ) || array() === $rows ) {
			return 0;
		}

		$normalized_labels = array();
		foreach ( $preferred_labels as $label ) {
			$label = strtolower( trim( (string) $label ) );
			if ( '' !== $label ) {
				$normalized_labels[ $label ] = true;
			}
		}

		if ( array() !== $normalized_labels ) {
			foreach ( $rows as $row ) {
				$key = strtolower( trim( (string) ( $row->label ?? '' ) ) );
				if ( isset( $normalized_labels[ $key ] ) ) {
					return (int) $row->id;
				}
			}
		}

		if ( 1 === count( $rows ) ) {
			return (int) $rows[0]->id;
		}

		return 0;
	}

	/**
	 * Insert a customer datepicker custom field. Returns the new ID or 0.
	 */
	public static function insert_customer_datepicker( string $label ): int {
		global $wpdb;
		$label = trim( $label );
		if ( '' === $label || ! self::custom_fields_table_exists() ) {
			return 0;
		}

		$table = self::custom_fields_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is internal.
		$max_position = $wpdb->get_var( 'SELECT MAX(position) FROM ' . $table );
		$position     = (int) $max_position + 1;

		$inserted = $wpdb->insert(
			$table,
			array(
				'label'            => $label,
				'type'             => 'datepicker',
				'saveType'         => 'customer',
				'required'         => 0,
				'position'         => $position,
				'translations'     => null,
				'width'            => 50,
				'saveFirstChoice'  => 0,
				'includeInInvoice' => 0,
				'allServices'      => 0,
				'allEvents'        => 0,
				'useAsLocation'    => 0,
			),
			array( '%s', '%s', '%s', '%d', '%d', '%s', '%d', '%d', '%d', '%d', '%d', '%d' )
		);

		if ( false === $inserted ) {
			return 0;
		}

		return (int) $wpdb->insert_id;
	}

	/**
	 * Whether a WP user ID is already linked to an Amelia customer (optionally excluding one Amelia ID).
	 */
	public static function is_external_id_taken( int $wp_user_id, int $exclude_amelia_id = 0 ): bool {
		global $wpdb;
		if ( $wp_user_id <= 0 || ! self::table_exists() ) {
			return false;
		}

		$sql = 'SELECT COUNT(*) FROM ' . self::users_table() . ' WHERE externalId = %d';
		$args = array( $wp_user_id );

		if ( $exclude_amelia_id > 0 ) {
			$sql   .= ' AND id != %d';
			$args[] = $exclude_amelia_id;
		}

		return (int) $wpdb->get_var( $wpdb->prepare( $sql, $args ) ) > 0;
	}

	/**
	 * Set externalId for an Amelia customer only when currently NULL.
	 */
	public static function set_external_id( int $amelia_id, int $wp_user_id ): bool {
		global $wpdb;
		if ( $amelia_id <= 0 || $wp_user_id <= 0 || ! self::table_exists() ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is internal.
		$sql = $wpdb->prepare(
			'UPDATE ' . self::users_table() . '
			SET externalId = %d
			WHERE id = %d AND externalId IS NULL',
			$wp_user_id,
			$amelia_id
		);

		$result = $wpdb->query( $sql );

		// 0 rows means nothing was updated; only treat a positive affected-row count as success.
		return is_int( $result ) && $result > 0;
	}

	/**
	 * Force-set externalId (used when healing a stale/broken link to a missing WP user).
	 */
	public static function update_external_id( int $amelia_id, int $wp_user_id ): bool {
		global $wpdb;
		if ( $amelia_id <= 0 || $wp_user_id <= 0 || ! self::table_exists() ) {
			return false;
		}

		$updated = $wpdb->update(
			self::users_table(),
			array( 'externalId' => $wp_user_id ),
			array( 'id' => $amelia_id ),
			array( '%d' ),
			array( '%d' )
		);

		return false !== $updated;
	}

	/**
	 * Amelia customers with NULL externalId that match a WP user by email.
	 *
	 * @return list<object{amelia_id:int,amelia_email:string,firstName:string,lastName:string,wp_user_id:int,wp_email:string}>
	 */
	public static function get_linkable_by_email(): array {
		global $wpdb;
		if ( ! self::table_exists() ) {
			return array();
		}

		$amelia = self::users_table();
		$rows   = $wpdb->get_results(
			"
			SELECT
				au.id AS amelia_id,
				au.email AS amelia_email,
				au.firstName,
				au.lastName,
				wu.ID AS wp_user_id,
				wu.user_email AS wp_email
			FROM {$amelia} au
			INNER JOIN {$wpdb->users} wu
				ON LOWER(TRIM(au.email)) = LOWER(TRIM(wu.user_email))
			WHERE au.type = 'customer'
				AND au.externalId IS NULL
				AND au.email IS NOT NULL
				AND TRIM(au.email) <> ''
			ORDER BY au.id
			"
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Amelia customers with NULL externalId and no WP user matching email.
	 *
	 * @return list<object{amelia_id:int,amelia_email:string,firstName:string,lastName:string}>
	 */
	public static function get_missing_wp_users(): array {
		global $wpdb;
		if ( ! self::table_exists() ) {
			return array();
		}

		$amelia = self::users_table();
		$rows   = $wpdb->get_results(
			"
			SELECT
				au.id AS amelia_id,
				au.email AS amelia_email,
				au.firstName,
				au.lastName
			FROM {$amelia} au
			LEFT JOIN {$wpdb->users} wu
				ON LOWER(TRIM(au.email)) = LOWER(TRIM(wu.user_email))
			WHERE au.type = 'customer'
				AND au.externalId IS NULL
				AND au.email IS NOT NULL
				AND TRIM(au.email) <> ''
				AND wu.ID IS NULL
			ORDER BY au.id
			"
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Whether any Amelia user row (customer, provider, manager, admin) already uses this email.
	 * Prevents duplicate-key errors on wp_amelia_users.email UNIQUE index.
	 */
	public static function email_exists_in_amelia( string $email ): bool {
		global $wpdb;
		$email = strtolower( trim( $email ) );
		if ( '' === $email || ! self::table_exists() ) {
			return false;
		}

		$found = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM ' . self::users_table() . '
				WHERE LOWER(TRIM(email)) = %s
				LIMIT 1',
				$email
			)
		);

		return ! empty( $found );
	}

	/**
	 * Insert a new visible Amelia customer linked to a WordPress user ID.
	 * Returns the inserted Amelia customer ID, or 0 on failure.
	 */
	public static function insert_customer(
		int $wp_user_id,
		string $email,
		string $first_name,
		string $last_name = '',
		string $phone = ''
	): int {
		global $wpdb;
		$email = strtolower( trim( $email ) );
		if ( $wp_user_id <= 0 || '' === $email || ! is_email( $email ) || ! self::table_exists() ) {
			return 0;
		}

		$first_name = trim( $first_name );
		if ( '' === $first_name ) {
			$parts      = explode( '@', $email );
			$first_name = '' !== $parts[0] ? $parts[0] : 'Customer';
		}
		$last_name = trim( $last_name );
		$phone     = trim( $phone );

		$locale       = function_exists( 'get_locale' ) ? (string) get_locale() : 'en_US';
		$translations = wp_json_encode( array( 'defaultLanguage' => '' !== $locale ? $locale : 'en_US' ) );

		$data = array(
			'status'       => 'visible',
			'type'         => 'customer',
			'externalId'   => $wp_user_id,
			'firstName'    => substr( $first_name, 0, 255 ),
			'lastName'     => substr( $last_name, 0, 255 ),
			'email'        => substr( $email, 0, 191 ),
			'translations' => is_string( $translations ) ? $translations : null,
			'show'         => 1,
		);
		$formats = array( '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%d' );

		if ( '' !== $phone ) {
			$data['phone'] = substr( $phone, 0, 63 );
			$formats[]     = '%s';
		}

		$inserted = $wpdb->insert( self::users_table(), $data, $formats );
		if ( false === $inserted ) {
			return 0;
		}

		return (int) $wpdb->insert_id;
	}

	/**
	 * WordPress user IDs that have no linked or email-matching Amelia user row.
	 * Role filtering (customer-only, non-privileged) is enforced in AWCL_Linker.
	 *
	 * @return list<int>
	 */
	public static function get_wp_user_ids_missing_amelia(): array {
		global $wpdb;
		if ( ! self::table_exists() ) {
			return array();
		}

		$amelia = self::users_table();
		$cap    = $wpdb->prefix . 'capabilities';

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table/prefix names.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT wu.ID
				FROM {$wpdb->users} wu
				INNER JOIN {$wpdb->usermeta} um
					ON um.user_id = wu.ID AND um.meta_key = %s
				LEFT JOIN {$amelia} au_id
					ON au_id.externalId = wu.ID
				LEFT JOIN {$amelia} au_em
					ON LOWER(TRIM(au_em.email)) = LOWER(TRIM(wu.user_email))
				WHERE wu.ID != 1
					AND wu.user_email IS NOT NULL
					AND TRIM(wu.user_email) <> ''
					AND au_id.id IS NULL
					AND au_em.id IS NULL
					AND (
						um.meta_value LIKE %s
						OR um.meta_value LIKE %s
						OR um.meta_value LIKE %s
					)
				ORDER BY wu.ID ASC",
				$cap,
				'%"customer"%',
				'%"wpamelia-customer"%',
				'%"subscriber"%'
			)
		);

		if ( ! is_array( $ids ) ) {
			return array();
		}

		return array_map( 'intval', $ids );
	}

	/**
	 * Unlinked Amelia customer IDs for a WP user email (for user_register healing).
	 *
	 * @return list<int>
	 */
	public static function get_unlinked_customer_ids_by_email( string $email ): array {
		global $wpdb;
		$email = strtolower( trim( $email ) );
		if ( '' === $email || ! self::table_exists() ) {
			return array();
		}

		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT id FROM ' . self::users_table() . '
				WHERE type = %s
					AND externalId IS NULL
					AND LOWER(TRIM(email)) = %s',
				'customer',
				$email
			)
		);

		if ( ! is_array( $ids ) ) {
			return array();
		}

		return array_map( 'intval', $ids );
	}

	/**
	 * @param mixed $row
	 * @return object{id:int,email:string,firstName:string,lastName:string,phone:string,externalId:?int,birthday:?string}|null
	 */
	private static function normalize_customer_row( $row ) {
		if ( ! is_object( $row ) || empty( $row->id ) ) {
			return null;
		}

		$birthday = self::normalize_ymd( (string) ( $row->birthday ?? '' ) );

		return (object) array(
			'id'         => (int) $row->id,
			'email'      => (string) ( $row->email ?? '' ),
			'firstName'  => (string) ( $row->firstName ?? '' ),
			'lastName'   => (string) ( $row->lastName ?? '' ),
			'phone'      => (string) ( $row->phone ?? '' ),
			'externalId' => null !== $row->externalId && '' !== $row->externalId
				? (int) $row->externalId
				: null,
			'birthday'   => '' !== $birthday ? $birthday : null,
		);
	}

	/**
	 * @param string $table Fully qualified table name.
	 */
	private static function table_name_exists( string $table ): bool {
		global $wpdb;
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );

		return is_string( $found ) && $found === $table;
	}

	/**
	 * Extract a valid Y-m-d date from a stored or submitted value.
	 */
	public static function normalize_ymd( string $value ): string {
		$value = trim( $value );
		if ( '' === $value || '0000-00-00' === $value ) {
			return '';
		}

		if ( ! preg_match( '/(\d{4}-\d{2}-\d{2})/', $value, $matches ) ) {
			return '';
		}

		$ymd = $matches[1];
		$dt  = DateTime::createFromFormat( '!Y-m-d', $ymd, new DateTimeZone( 'UTC' ) );
		if ( ! $dt instanceof DateTime || $dt->format( 'Y-m-d' ) !== $ymd ) {
			return '';
		}

		return $ymd;
	}
}
