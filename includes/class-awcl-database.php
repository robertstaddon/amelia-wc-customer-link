<?php
/**
 * Database helpers for Amelia users table.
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

	/**
	 * Fully qualified Amelia users table name.
	 */
	public static function users_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'amelia_users';
	}

	/**
	 * Whether the Amelia users table exists.
	 */
	public static function table_exists(): bool {
		if ( null !== self::$table_exists ) {
			return self::$table_exists;
		}

		global $wpdb;
		$table = self::users_table();
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
		self::$table_exists = is_string( $found ) && $found === $table;

		return self::$table_exists;
	}

	/**
	 * @return object{id:int,email:string,firstName:string,lastName:string,externalId:?int}|null
	 */
	public static function get_customer_by_id( int $id ) {
		global $wpdb;
		if ( $id <= 0 || ! self::table_exists() ) {
			return null;
		}

		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id, email, firstName, lastName, externalId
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
	 * @return object{id:int,email:string,firstName:string,lastName:string,externalId:?int}|null
	 */
	public static function get_customer_by_email( string $email ) {
		global $wpdb;
		$email = strtolower( trim( $email ) );
		if ( '' === $email || ! self::table_exists() ) {
			return null;
		}

		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id, email, firstName, lastName, externalId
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
	 * @return object{id:int,email:string,firstName:string,lastName:string,externalId:?int}|null
	 */
	private static function normalize_customer_row( $row ) {
		if ( ! is_object( $row ) || empty( $row->id ) ) {
			return null;
		}

		return (object) array(
			'id'         => (int) $row->id,
			'email'      => (string) ( $row->email ?? '' ),
			'firstName'  => (string) ( $row->firstName ?? '' ),
			'lastName'   => (string) ( $row->lastName ?? '' ),
			'externalId' => null !== $row->externalId && '' !== $row->externalId
				? (int) $row->externalId
				: null,
		);
	}
}
