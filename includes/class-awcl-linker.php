<?php
/**
 * Core link / create logic for Amelia customers ↔ WordPress users.
 *
 * @package Amelia_WC_Customer_Link
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class AWCL_Linker {

	public const ROLE_AMELIA_CUSTOMER = 'wpamelia-customer';
	public const ROLE_WC_CUSTOMER     = 'customer';

	/**
	 * Roles that must not be linked as Amelia customers.
	 *
	 * @return list<string>
	 */
	public static function blocked_roles(): array {
		return array( 'administrator', 'wpamelia-manager', 'wpamelia-provider' );
	}

	/**
	 * Ensure an Amelia customer is linked to a suitable WordPress user.
	 *
	 * Does not create WP users. Returns a result array for logging / Tools UI.
	 *
	 * @return array{ok:bool,action:string,message:string,amelia_id:int,wp_user_id:int}
	 */
	public static function ensure_linked(
		?int $amelia_customer_id = null,
		?string $email = null,
		?int $preferred_wp_user_id = null
	): array {
		$empty = array(
			'ok'         => false,
			'action'     => 'none',
			'message'    => 'not_found',
			'amelia_id'  => 0,
			'wp_user_id' => 0,
		);

		$customer = null;
		if ( null !== $amelia_customer_id && $amelia_customer_id > 0 ) {
			$customer = AWCL_Database::get_customer_by_id( $amelia_customer_id );
		}
		if ( ! $customer && null !== $email && '' !== trim( $email ) ) {
			$customer = AWCL_Database::get_customer_by_email( $email );
		}

		if ( ! $customer ) {
			return $empty;
		}

		$amelia_id = (int) $customer->id;
		$email     = strtolower( trim( (string) $customer->email ) );

		if ( '' === $email || ! is_email( $email ) ) {
			return array(
				'ok'         => false,
				'action'     => 'skip',
				'message'    => 'invalid_email',
				'amelia_id'  => $amelia_id,
				'wp_user_id' => 0,
			);
		}

		// Already linked to a living WP user — ensure Amelia Customer role.
		if ( null !== $customer->externalId && $customer->externalId > 0 ) {
			$existing = get_user_by( 'id', (int) $customer->externalId );
			if ( $existing ) {
				self::ensure_amelia_customer_role( $existing );
				return array(
					'ok'         => true,
					'action'     => 'already_linked',
					'message'    => 'already_linked',
					'amelia_id'  => $amelia_id,
					'wp_user_id' => (int) $existing->ID,
				);
			}
			// Stale externalId — fall through and try to re-link.
		}

		$wp_user = self::resolve_wp_user( $email, $preferred_wp_user_id );
		if ( ! $wp_user ) {
			return array(
				'ok'         => false,
				'action'     => 'skip',
				'message'    => 'no_wp_user',
				'amelia_id'  => $amelia_id,
				'wp_user_id' => 0,
			);
		}

		if ( self::is_wp_user_blocked( $wp_user ) ) {
			return array(
				'ok'         => false,
				'action'     => 'skip',
				'message'    => 'blocked_wp_user',
				'amelia_id'  => $amelia_id,
				'wp_user_id' => (int) $wp_user->ID,
			);
		}

		if ( AWCL_Database::is_external_id_taken( (int) $wp_user->ID, $amelia_id ) ) {
			return array(
				'ok'         => false,
				'action'     => 'skip',
				'message'    => 'external_id_taken',
				'amelia_id'  => $amelia_id,
				'wp_user_id' => (int) $wp_user->ID,
			);
		}

		$saved = null !== $customer->externalId && $customer->externalId > 0
			? AWCL_Database::update_external_id( $amelia_id, (int) $wp_user->ID )
			: AWCL_Database::set_external_id( $amelia_id, (int) $wp_user->ID );

		if ( ! $saved ) {
			// Concurrent link may have won; re-read.
			$fresh = AWCL_Database::get_customer_by_id( $amelia_id );
			if ( $fresh && null !== $fresh->externalId && (int) $fresh->externalId === (int) $wp_user->ID ) {
				self::ensure_amelia_customer_role( $wp_user );
				return array(
					'ok'         => true,
					'action'     => 'already_linked',
					'message'    => 'already_linked',
					'amelia_id'  => $amelia_id,
					'wp_user_id' => (int) $wp_user->ID,
				);
			}

			return array(
				'ok'         => false,
				'action'     => 'error',
				'message'    => 'db_update_failed',
				'amelia_id'  => $amelia_id,
				'wp_user_id' => (int) $wp_user->ID,
			);
		}

		self::ensure_amelia_customer_role( $wp_user );

		return array(
			'ok'         => true,
			'action'     => 'linked',
			'message'    => 'linked',
			'amelia_id'  => $amelia_id,
			'wp_user_id' => (int) $wp_user->ID,
		);
	}

	/**
	 * Create a WP user for an Amelia customer and link externalId.
	 *
	 * @return array{ok:bool,action:string,message:string,amelia_id:int,wp_user_id:int}
	 */
	public static function create_and_link( int $amelia_id, bool $send_notification = false ): array {
		$customer = AWCL_Database::get_customer_by_id( $amelia_id );
		if ( ! $customer ) {
			return array(
				'ok'         => false,
				'action'     => 'skip',
				'message'    => 'not_found',
				'amelia_id'  => $amelia_id,
				'wp_user_id' => 0,
			);
		}

		$email = strtolower( trim( $customer->email ) );
		if ( '' === $email || ! is_email( $email ) ) {
			return array(
				'ok'         => false,
				'action'     => 'skip',
				'message'    => 'invalid_email',
				'amelia_id'  => $amelia_id,
				'wp_user_id' => 0,
			);
		}

		if ( null !== $customer->externalId && $customer->externalId > 0 && get_user_by( 'id', (int) $customer->externalId ) ) {
			return array(
				'ok'         => true,
				'action'     => 'already_linked',
				'message'    => 'already_linked',
				'amelia_id'  => $amelia_id,
				'wp_user_id' => (int) $customer->externalId,
			);
		}

		$admin = get_user_by( 'id', 1 );
		if ( $admin && strtolower( (string) $admin->user_email ) === $email ) {
			return array(
				'ok'         => false,
				'action'     => 'skip',
				'message'    => 'admin_email',
				'amelia_id'  => $amelia_id,
				'wp_user_id' => 1,
			);
		}

		if ( email_exists( $email ) || username_exists( $email ) ) {
			// Prefer linking over creating a duplicate.
			return self::ensure_linked( $amelia_id, $email, null );
		}

		$first   = trim( $customer->firstName );
		$last    = trim( $customer->lastName );
		$display = trim( $first . ' ' . $last );
		if ( '' === $display ) {
			$display = $email;
		}

		$role = get_role( self::ROLE_AMELIA_CUSTOMER ) ? self::ROLE_AMELIA_CUSTOMER : 'subscriber';

		// When Amelia MailChimp subscribe is enabled, tell Mailchimp for WooCommerce
		// this registration is an opt-in so it does not mark the user transactional.
		AWCL_Mailchimp::prime_mf_wc_newsletter_post();

		$user_id = wp_insert_user(
			array(
				'user_login'   => $email,
				'user_email'   => $email,
				'user_pass'    => wp_generate_password( 24, true, true ),
				'first_name'   => $first,
				'last_name'    => $last,
				'display_name' => $display,
				'role'         => $role,
			)
		);

		if ( is_wp_error( $user_id ) ) {
			return array(
				'ok'         => false,
				'action'     => 'error',
				'message'    => $user_id->get_error_message(),
				'amelia_id'  => $amelia_id,
				'wp_user_id' => 0,
			);
		}

		$user = new WP_User( (int) $user_id );
		self::ensure_amelia_customer_role( $user );
		if ( get_role( self::ROLE_WC_CUSTOMER ) && ! in_array( self::ROLE_WC_CUSTOMER, (array) $user->roles, true ) ) {
			$user->add_role( self::ROLE_WC_CUSTOMER );
		}

		if ( AWCL_Database::is_external_id_taken( (int) $user_id, $amelia_id ) ) {
			return array(
				'ok'         => false,
				'action'     => 'skip',
				'message'    => 'external_id_taken',
				'amelia_id'  => $amelia_id,
				'wp_user_id' => (int) $user_id,
			);
		}

		$linked = AWCL_Database::set_external_id( $amelia_id, (int) $user_id );
		if ( ! $linked ) {
			$fresh = AWCL_Database::get_customer_by_id( $amelia_id );
			if ( ! $fresh || (int) $fresh->externalId !== (int) $user_id ) {
				return array(
					'ok'         => false,
					'action'     => 'error',
					'message'    => 'db_update_failed',
					'amelia_id'  => $amelia_id,
					'wp_user_id' => (int) $user_id,
				);
			}
		}

		if ( $send_notification ) {
			try {
				wp_new_user_notification( (int) $user_id, null, 'user' );
			} catch ( Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
				// Account exists; mail failure must not undo the link.
			}
		}

		return array(
			'ok'         => true,
			'action'     => 'created',
			'message'    => 'created',
			'amelia_id'  => $amelia_id,
			'wp_user_id' => (int) $user_id,
		);
	}

	/**
	 * Dry-run / apply batch: link Amelia customers that match WP users by email.
	 *
	 * @return array{linked:int,skipped:int,lines:list<string>}
	 */
	public static function batch_link_by_email( bool $dry_run ): array {
		$linked  = 0;
		$skipped = 0;
		$lines   = array();

		foreach ( AWCL_Database::get_linkable_by_email() as $row ) {
			$amelia_id  = (int) $row->amelia_id;
			$wp_user_id = (int) $row->wp_user_id;
			$email      = (string) $row->amelia_email;

			if ( 1 === $wp_user_id ) {
				++$skipped;
				$lines[] = sprintf( 'SKIP Amelia #%d (%s): refusing WP #1 (admin)', $amelia_id, $email );
				continue;
			}

			$user = get_user_by( 'id', $wp_user_id );
			if ( ! $user || self::is_wp_user_blocked( $user ) ) {
				++$skipped;
				$lines[] = sprintf( 'SKIP Amelia #%d (%s): blocked or missing WP user #%d', $amelia_id, $email, $wp_user_id );
				continue;
			}

			if ( AWCL_Database::is_external_id_taken( $wp_user_id, $amelia_id ) ) {
				++$skipped;
				$lines[] = sprintf( 'SKIP Amelia #%d (%s) → WP #%d already linked elsewhere', $amelia_id, $email, $wp_user_id );
				continue;
			}

			$needs_role = ! in_array( self::ROLE_AMELIA_CUSTOMER, (array) $user->roles, true );
			$prefix     = $dry_run ? '[DRY] ' : '';
			$lines[]    = $prefix . sprintf(
				'LINK Amelia #%d (%s) → WP #%d%s',
				$amelia_id,
				$email,
				$wp_user_id,
				$needs_role ? ' + add role ' . self::ROLE_AMELIA_CUSTOMER : ''
			);

			if ( $dry_run ) {
				++$linked;
				continue;
			}

			$result = self::ensure_linked( $amelia_id, $email, $wp_user_id );
			if ( $result['ok'] && in_array( $result['action'], array( 'linked', 'already_linked' ), true ) ) {
				++$linked;
			} else {
				++$skipped;
				$lines[] = '  → ' . $result['message'];
			}
		}

		return compact( 'linked', 'skipped', 'lines' );
	}

	/**
	 * Dry-run / apply batch: create WP users for Amelia customers with no email match.
	 *
	 * @return array{created:int,skipped:int,lines:list<string>}
	 */
	public static function batch_create_missing( bool $dry_run, bool $send_notification = false ): array {
		$created = 0;
		$skipped = 0;
		$lines   = array();

		foreach ( AWCL_Database::get_missing_wp_users() as $row ) {
			$amelia_id = (int) $row->amelia_id;
			$email     = strtolower( trim( (string) $row->amelia_email ) );
			$display   = trim( (string) $row->firstName . ' ' . (string) $row->lastName );

			if ( ! is_email( $email ) ) {
				++$skipped;
				$lines[] = sprintf( 'SKIP Amelia #%d: invalid email (%s)', $amelia_id, (string) $row->amelia_email );
				continue;
			}

			$admin = get_user_by( 'id', 1 );
			if ( $admin && strtolower( (string) $admin->user_email ) === $email ) {
				++$skipped;
				$lines[] = sprintf( 'SKIP Amelia #%d (%s): matches WP #1 admin email', $amelia_id, $email );
				continue;
			}

			$prefix  = $dry_run ? '[DRY] ' : '';
			$lines[] = $prefix . sprintf(
				'CREATE WP user for Amelia #%d (%s)%s',
				$amelia_id,
				$email,
				$display ? ' — ' . $display : ''
			);

			if ( $dry_run ) {
				++$created;
				continue;
			}

			$result = self::create_and_link( $amelia_id, $send_notification );
			if ( $result['ok'] && in_array( $result['action'], array( 'created', 'linked', 'already_linked' ), true ) ) {
				$lines[] = sprintf( '  → WP #%d (%s)', $result['wp_user_id'], $result['action'] );
				++$created;
			} else {
				++$skipped;
				$lines[] = '  → ' . $result['message'];
			}
		}

		return compact( 'created', 'skipped', 'lines' );
	}

	/**
	 * Prefer the WC order user only when their email matches the Amelia customer.
	 *
	 * @return WP_User|null
	 */
	private static function resolve_wp_user( string $email, ?int $preferred_wp_user_id ) {
		$email = strtolower( trim( $email ) );

		if ( null !== $preferred_wp_user_id && $preferred_wp_user_id > 0 ) {
			$user = get_user_by( 'id', $preferred_wp_user_id );
			if ( $user instanceof WP_User && strtolower( (string) $user->user_email ) === $email ) {
				return $user;
			}
		}

		$user = get_user_by( 'email', $email );
		return $user instanceof WP_User ? $user : null;
	}

	/**
	 * @param WP_User $user User object.
	 */
	public static function is_wp_user_blocked( WP_User $user ): bool {
		if ( 1 === (int) $user->ID ) {
			return true;
		}

		$roles = (array) $user->roles;
		foreach ( self::blocked_roles() as $blocked ) {
			if ( in_array( $blocked, $roles, true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param WP_User $user User object.
	 */
	public static function ensure_amelia_customer_role( WP_User $user ): void {
		if ( ! get_role( self::ROLE_AMELIA_CUSTOMER ) ) {
			return;
		}
		if ( ! in_array( self::ROLE_AMELIA_CUSTOMER, (array) $user->roles, true ) ) {
			$user->add_role( self::ROLE_AMELIA_CUSTOMER );
		}
	}
}
