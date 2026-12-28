<?php
/**
 * Subscribe Amelia customers via Amelia's MailChimp integration.
 *
 * @package Amelia_WC_Customer_Link
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class AWCL_Mailchimp {

	/** @var bool Whether Confirm JSON was read this request. */
	private static bool $confirm_seen = false;

	/** @var bool Widget Subscribe checkbox from the original /payment/wc body. */
	private static bool $confirm_subscribe = false;

	/** @var string */
	private static string $confirm_email = '';

	/** @var string Y-m-d from widget CF / native stamp; empty if none. */
	private static string $confirm_ymd = '';

	/** @var bool */
	private static bool $confirm_put_done = false;

	/**
	 * Remember Subscribe + email + birthday from Amelia Confirm JSON.
	 *
	 * Cart payloads may drop subscribeToMailchimp; call this from the ajax stamp hook.
	 *
	 * @param array<string,mixed> $data Original /payment/wc body (after birthday inject).
	 */
	public static function remember_confirm_from_payload( array $data ): void {
		self::$confirm_seen      = true;
		self::$confirm_subscribe = self::payload_subscribe_checked( $data );

		$customer = isset( $data['bookings'][0]['customer'] ) && is_array( $data['bookings'][0]['customer'] )
			? $data['bookings'][0]['customer']
			: array();

		$email = isset( $customer['email'] ) ? strtolower( trim( (string) $customer['email'] ) ) : '';
		if ( is_email( $email ) ) {
			self::$confirm_email = $email;
		}

		$ymd = AWCL_Database::normalize_ymd( isset( $customer['birthday'] ) ? (string) $customer['birthday'] : '' );
		if ( '' !== $ymd ) {
			self::$confirm_ymd = $ymd;
		}

		AWCL_Birthday::debug_log(
			sprintf(
				'ajax subscribe=%s email=%s ymd=%s',
				self::$confirm_subscribe ? '1' : '0',
				self::$confirm_email,
				self::$confirm_ymd
			)
		);
	}

	/**
	 * After native birthday is stamped, PATCH Mailchimp subscribed, then BIRTHDAY.
	 *
	 * Only when the widget Subscribe box was checked. Combined status+BIRTHDAY
	 * PATCHes drop the merge field; two calls are required. Birthday is not
	 * written if they stay Non-subscribed.
	 *
	 * @param mixed $data WooCommerce cart appointment payload.
	 */
	public static function put_subscribe_after_cart( $data ): void {
		try {
			self::put_subscribe_once( is_array( $data ) ? $data : array() );
		} catch ( Throwable $e ) {
			AWCL_Birthday::fail_log( 'mailchimp_put_failed exception ' . $e->getMessage() );
		}
	}

	/**
	 * @param array<string,mixed> $data
	 */
	private static function put_subscribe_once( array $data ): void {
		if ( self::$confirm_put_done ) {
			return;
		}
		self::$confirm_put_done = true;

		$subscribe = self::$confirm_seen ? self::$confirm_subscribe : self::payload_subscribe_checked( $data );
		if ( ! $subscribe ) {
			AWCL_Birthday::debug_log( 'mailchimp skip no_subscribe' );
			return;
		}

		$email = self::$confirm_email;
		if ( '' === $email && isset( $data['bookings'][0]['customer']['email'] ) ) {
			$email = strtolower( trim( (string) $data['bookings'][0]['customer']['email'] ) );
		}
		if ( '' === $email || ! is_email( $email ) ) {
			AWCL_Birthday::debug_log( 'mailchimp skip no_email' );
			return;
		}

		$ymd = self::$confirm_ymd;
		$row = AWCL_Database::get_customer_by_email( $email );
		if ( $row && is_string( $row->birthday ) && '' !== $row->birthday ) {
			$ymd = $row->birthday;
		}
		$ymd = AWCL_Database::normalize_ymd( $ymd );
		if ( '' === $ymd ) {
			AWCL_Birthday::debug_log( 'mailchimp skip no_date ' . $email );
			return;
		}

		if ( null === self::mailchimp_api_creds() ) {
			AWCL_Birthday::fail_log( 'mailchimp skip no_credentials' );
			return;
		}

		$body = array(
			'email_address' => $email,
			'status'        => 'subscribed',
		);

		AWCL_Birthday::debug_log( 'mailchimp_patch ' . $email . ' ' . $ymd );
		$result = self::mailchimp_member_request( 'PATCH', $email, $body );

		if ( ! $result['ok'] && 404 === $result['code'] ) {
			AWCL_Birthday::debug_log( 'mailchimp_patch retry put ' . $email );
			$result = self::mailchimp_member_request( 'PUT', $email, $body );
		}

		if ( ! $result['ok'] && self::response_wants_pending( $result['snippet'] ) ) {
			AWCL_Birthday::debug_log( 'mailchimp_patch retry pending ' . $email );
			$body['status'] = 'pending';
			$result         = self::mailchimp_member_request( 'PATCH', $email, $body );
		}

		if ( ! $result['ok'] ) {
			AWCL_Birthday::fail_log(
				'mailchimp_patch_failed ' . $email
				. ' http=' . (string) $result['code']
				. ' body=' . $result['snippet']
			);
		}

		$status = $result['status'];
		if ( $result['ok'] && ! in_array( $status, array( 'subscribed', 'pending' ), true ) ) {
			$status = 'subscribed';
		}

		if ( ! in_array( $status, array( 'subscribed', 'pending' ), true ) ) {
			AWCL_Birthday::fail_log( 'mailchimp_put_failed ' . $email . ' status=' . $status );
			return;
		}

		self::patch_birthday_merge_fields( $email, $ymd );
		AWCL_Birthday::debug_log( 'mailchimp_put_ok ' . $email . ' status=' . $status );

		if ( ! $row ) {
			return;
		}

		$wp_user_id = self::resolve_wp_user_id(
			array(
				'email'      => $email,
				'externalId' => $row->externalId,
				'id'         => $row->id,
			),
			$email
		);
		if ( $wp_user_id > 0 ) {
			self::sync_mf_wc_subscribed_meta( $wp_user_id );
		}
	}

	/**
	 * @param array<string,mixed> $data Amelia booking payload.
	 */
	private static function payload_subscribe_checked( array $data ): bool {
		$flag = $data['bookings'][0]['customer']['subscribeToMailchimp'] ?? null;
		if ( true === $flag || 1 === $flag || '1' === $flag ) {
			return true;
		}

		return is_string( $flag ) && 'true' === strtolower( $flag );
	}

	/**
	 * Amelia Mailchimp service when the feature is enabled, or null.
	 *
	 * @return object|null
	 */
	private static function get_mailchimp_service() {
		$container = self::get_amelia_container();
		if ( null === $container ) {
			return null;
		}

		$settings_service = $container->get( 'domain.settings.service' );
		if ( ! is_object( $settings_service ) || ! method_exists( $settings_service, 'isFeatureEnabled' ) ) {
			return null;
		}

		if ( ! $settings_service->isFeatureEnabled( 'mailchimp' ) ) {
			return null;
		}

		$mailchimp_service = $container->get( 'infrastructure.mailchimp.service' );
		if ( ! is_object( $mailchimp_service ) || ! method_exists( $mailchimp_service, 'addOrUpdateSubscriber' ) ) {
			return null;
		}

		return $mailchimp_service;
	}

	/**
	 * @return array{token:string,server:string,list:string}|null
	 */
	private static function mailchimp_api_creds(): ?array {
		$raw = get_option( 'amelia_settings' );
		if ( ! is_string( $raw ) || '' === $raw ) {
			return null;
		}

		$settings = json_decode( $raw, true );
		if ( ! is_array( $settings ) ) {
			return null;
		}

		$mailchimp = $settings['mailchimp'] ?? null;
		if ( ! is_array( $mailchimp ) ) {
			return null;
		}

		$token  = isset( $mailchimp['accessToken'] ) ? (string) $mailchimp['accessToken'] : '';
		$server = isset( $mailchimp['server'] ) ? (string) $mailchimp['server'] : '';
		$list   = isset( $mailchimp['list'] ) ? (string) $mailchimp['list'] : '';
		if ( '' === $token || '' === $server || '' === $list ) {
			return null;
		}

		return array(
			'token'  => $token,
			'server' => $server,
			'list'   => $list,
		);
	}

	/**
	 * @param array<string,mixed> $body JSON body. Ignored for GET.
	 * @return array{ok:bool,code:int,status:string,snippet:string,merge:array<string,mixed>}
	 */
	private static function mailchimp_member_request( string $method, string $email, array $body = array() ): array {
		$empty = array(
			'ok'      => false,
			'code'    => 0,
			'status'  => '',
			'snippet' => '',
			'merge'   => array(),
		);

		$creds = self::mailchimp_api_creds();
		if ( null === $creds ) {
			$empty['snippet'] = 'no_credentials';
			return $empty;
		}

		$hash = md5( strtolower( $email ) );
		$url  = 'https://' . $creds['server'] . '.api.mailchimp.com/3.0/lists/' . rawurlencode( $creds['list'] ) . '/members/' . $hash;

		$args = array(
			'method'  => $method,
			'headers' => array(
				'Authorization' => 'Bearer ' . $creds['token'],
				'Content-Type'  => 'application/json',
			),
			'timeout' => 30,
		);

		if ( 'GET' !== strtoupper( $method ) ) {
			$json = wp_json_encode( $body );
			if ( false === $json ) {
				$empty['snippet'] = 'json_encode_failed';
				return $empty;
			}
			$args['body'] = $json;
		}

		$response = wp_remote_request( $url, $args );

		if ( is_wp_error( $response ) ) {
			$empty['snippet'] = $response->get_error_message();
			return $empty;
		}

		$code    = (int) wp_remote_retrieve_response_code( $response );
		$raw     = (string) wp_remote_retrieve_body( $response );
		$decoded = json_decode( $raw, true );
		$status  = ( is_array( $decoded ) && isset( $decoded['status'] ) && is_string( $decoded['status'] ) )
			? $decoded['status']
			: '';
		$merge   = ( is_array( $decoded ) && isset( $decoded['merge_fields'] ) && is_array( $decoded['merge_fields'] ) )
			? $decoded['merge_fields']
			: array();

		return array(
			'ok'      => $code >= 200 && $code < 300,
			'code'    => $code,
			'status'  => $status,
			'snippet' => self::mailchimp_error_snippet( $decoded, $raw ),
			'merge'   => $merge,
		);
	}

	/**
	 * @param mixed $decoded
	 */
	private static function mailchimp_error_snippet( $decoded, string $raw ): string {
		if ( is_array( $decoded ) ) {
			$bits = array();
			if ( ! empty( $decoded['title'] ) && is_scalar( $decoded['title'] ) ) {
				$bits[] = (string) $decoded['title'];
			}
			if ( ! empty( $decoded['detail'] ) && is_scalar( $decoded['detail'] ) ) {
				$bits[] = (string) $decoded['detail'];
			}
			if ( ! empty( $decoded['errors'] ) && is_array( $decoded['errors'] ) ) {
				$encoded = wp_json_encode( $decoded['errors'] );
				if ( is_string( $encoded ) ) {
					$bits[] = $encoded;
				}
			}
			if ( array() !== $bits ) {
				return self::truncate_log( implode( ' | ', $bits ) );
			}
		}

		$flat = preg_replace( '/\s+/', ' ', $raw );
		return self::truncate_log( is_string( $flat ) ? $flat : $raw );
	}

	private static function response_wants_pending( string $snippet ): bool {
		$hay = strtolower( $snippet );
		return false !== strpos( $hay, 'pending' )
			|| false !== strpos( $hay, 'double opt' )
			|| false !== strpos( $hay, 'double-opt' )
			|| false !== strpos( $hay, 'compliance state' )
			|| false !== strpos( $hay, 'cannot be subscribed' );
	}

	private static function ymd_to_mailchimp_birthday( string $ymd ): string {
		$parsed = DateTime::createFromFormat( '!Y-m-d', $ymd );
		if ( ! $parsed instanceof DateTime ) {
			return '';
		}

		return $parsed->format( 'm/d' );
	}

	/**
	 * Second PATCH: birthday merge fields only. Status+merge on one request drops the date.
	 *
	 * Uses the audience's `birthday` (MM/DD) and birth-named `date` (Y-m-d) tags.
	 * Catalog is cached so Confirm is not a merge-fields GET every time.
	 */
	private static function patch_birthday_merge_fields( string $email, string $ymd ): void {
		$md = self::ymd_to_mailchimp_birthday( $ymd );
		if ( '' === $md ) {
			return;
		}

		$is_sentinel = 0 === strpos( $ymd, '1904-' );
		$targets     = self::list_birthday_merge_targets();
		$merge       = array();
		$sent        = array();
		foreach ( $targets as $target ) {
			$tag  = $target['tag'];
			$type = $target['type'];
			if ( 'date' === $type && $is_sentinel ) {
				continue;
			}
			$value         = ( 'date' === $type ) ? $ymd : $md;
			$merge[ $tag ] = $value;
			$sent[]        = $tag . ':' . $type . '=' . $value;
		}

		if ( array() === $merge ) {
			return;
		}

		AWCL_Birthday::debug_log( 'mailchimp_birthday_patch ' . $email . ' ' . implode( ',', $sent ) );
		$result = self::mailchimp_member_request(
			'PATCH',
			$email,
			array(
				'merge_fields' => $merge,
			)
		);

		$returned = array();
		foreach ( array_keys( $merge ) as $tag ) {
			$got = $result['merge'][ $tag ] ?? '';
			if ( is_array( $got ) ) {
				$encoded = wp_json_encode( $got );
				$got     = is_string( $encoded ) ? $encoded : '';
			}
			$returned[] = $tag . '=' . (string) $got;
		}

		if ( ! $result['ok'] ) {
			AWCL_Birthday::fail_log(
				'mailchimp_birthday_patch_failed ' . $email
				. ' http=' . (string) $result['code']
				. ' body=' . $result['snippet']
			);
			return;
		}

		$stored = false;
		foreach ( array_keys( $merge ) as $tag ) {
			$got = $result['merge'][ $tag ] ?? '';
			if ( is_string( $got ) && '' !== $got ) {
				$stored = true;
				break;
			}
			if ( is_array( $got ) && array() !== $got ) {
				$stored = true;
				break;
			}
		}

		if ( ! $stored ) {
			AWCL_Birthday::fail_log(
				'mailchimp_birthday_empty ' . $email . ' sent=' . implode( ',', $sent )
				. ' returned=' . implode( ',', $returned )
			);
			return;
		}

		AWCL_Birthday::debug_log( 'mailchimp_birthday_returned ' . $email . ' ' . implode( ',', $returned ) );
	}

	/**
	 * Build birthday merge-field key/value map for the audience (e.g. MMERGE10 => 05/14).
	 *
	 * Skips `date`-type fields when only Month+Day or a 1904 sentinel year is available.
	 *
	 * @param string      $md       Month/Day formatted as MM/DD.
	 * @param string|null $full_ymd Optional real YYYY-MM-DD birthday.
	 * @return array<string,string>
	 */
	public static function build_birthday_merge_fields( string $md, ?string $full_ymd = null ): array {
		if ( ! preg_match( '/^(0[1-9]|1[0-2])\/(0[1-9]|[12]\d|3[01])$/', $md ) ) {
			return array();
		}

		$real_ymd = '';
		if ( is_string( $full_ymd ) && '' !== $full_ymd ) {
			$normalized = AWCL_Database::normalize_ymd( $full_ymd );
			if ( '' !== $normalized && 0 !== strpos( $normalized, '1904-' ) ) {
				$real_ymd = $normalized;
			}
		}

		$targets = self::list_birthday_merge_targets();
		$merge   = array();
		foreach ( $targets as $target ) {
			$tag  = $target['tag'];
			$type = $target['type'];
			if ( 'birthday' === $type ) {
				$merge[ $tag ] = $md;
			} elseif ( 'date' === $type && '' !== $real_ymd ) {
				$merge[ $tag ] = $real_ymd;
			}
		}

		return $merge;
	}

	/**
	 * Sync a checkout birthday (MM/DD plus optional full YYYY-MM-DD) to Mailchimp for subscribed/pending contacts.
	 *
	 * Never upgrades a non-subscribed / transactional contact to subscribed.
	 * Returns true if synced or not needed (e.g. no credentials), false if member is not yet subscribed.
	 */
	public static function sync_checkout_birthday_md( string $email, string $md, ?string $full_ymd = null ): bool {
		$email = strtolower( trim( $email ) );
		if ( '' === $email || ! is_email( $email ) ) {
			return true;
		}

		$merge = self::build_birthday_merge_fields( $md, $full_ymd );
		if ( array() === $merge ) {
			return true;
		}

		// Path 1: Amelia's direct Mailchimp OAuth credentials (supports separate PATCH without status).
		if ( null !== self::mailchimp_api_creds() ) {
			$member = self::mailchimp_member_request( 'GET', $email );
			if ( ! $member['ok'] || ! in_array( $member['status'], array( 'subscribed', 'pending' ), true ) ) {
				AWCL_Birthday::debug_log( 'checkout_mc skip status=' . $member['status'] . ' ' . $email );
				return false;
			}

			$res = self::mailchimp_member_request(
				'PATCH',
				$email,
				array(
					'merge_fields' => $merge,
				)
			);
			if ( ! $res['ok'] ) {
				AWCL_Birthday::fail_log(
					'checkout_mc_patch_failed ' . $email
					. ' http=' . (string) $res['code']
					. ' body=' . $res['snippet']
				);
				return false;
			}

			AWCL_Birthday::debug_log( 'checkout_mc_patch_ok ' . $email . ' tags=' . implode( ',', array_keys( $merge ) ) );
			return true;
		}

		// Path 2: Fallback via Mailchimp for WooCommerce API if Amelia's Mailchimp isn't connected.
		if (
			function_exists( 'mailchimp_is_configured' ) && mailchimp_is_configured()
			&& function_exists( 'mailchimp_get_api' ) && function_exists( 'mailchimp_get_list_id' )
		) {
			try {
				$api     = mailchimp_get_api();
				$list_id = mailchimp_get_list_id();
				if ( ! $api || ! $list_id ) {
					return true;
				}

				$status = function_exists( 'mailchimp_get_subscriber_status' ) ? mailchimp_get_subscriber_status( $email ) : '';
				if ( is_array( $status ) && isset( $status['value'] ) ) {
					$status = $status['value'];
				}
				if ( ! in_array( $status, array( 'subscribed', 'pending' ), true ) ) {
					return false;
				}

				$api->update( $list_id, $email, (string) $status, $merge, null, null );
				return true;
			} catch ( Throwable $e ) {
				AWCL_Birthday::fail_log( 'checkout_mc_wc_failed ' . $email . ' ' . $e->getMessage() );
				return false;
			}
		}

		return true;
	}

	/**
	 * Audience merge fields that hold a birthday (type birthday, or date named like birthday).
	 *
	 * @return list<array{tag:string,type:string}>
	 */
	private static function list_birthday_merge_targets(): array {
		$cached = get_transient( 'awcl_mc_birthday_tags' );
		if ( is_array( $cached ) && array() !== $cached ) {
			$ok = true;
			foreach ( $cached as $row ) {
				if ( ! is_array( $row ) || empty( $row['tag'] ) || empty( $row['type'] ) ) {
					$ok = false;
					break;
				}
			}
			if ( $ok ) {
				return $cached;
			}
		}

		$fallback = array(
			array(
				'tag'  => 'BIRTHDAY',
				'type' => 'birthday',
			),
		);

		$creds = self::mailchimp_api_creds();
		if ( null === $creds ) {
			return $fallback;
		}

		$url      = 'https://' . $creds['server'] . '.api.mailchimp.com/3.0/lists/'
			. rawurlencode( $creds['list'] ) . '/merge-fields?count=100';
		$response = wp_remote_get(
			$url,
			array(
				'headers' => array(
					'Authorization' => 'Bearer ' . $creds['token'],
				),
				'timeout' => 30,
			)
		);

		$fields = array();
		if ( ! is_wp_error( $response ) && 200 === (int) wp_remote_retrieve_response_code( $response ) ) {
			$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
			if ( is_array( $body ) && isset( $body['merge_fields'] ) && is_array( $body['merge_fields'] ) ) {
				$fields = $body['merge_fields'];
			}
		}

		$found = array();
		foreach ( $fields as $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}
			$tag  = isset( $field['tag'] ) ? strtoupper( (string) $field['tag'] ) : '';
			$type = isset( $field['type'] ) ? strtolower( (string) $field['type'] ) : '';
			$name = isset( $field['name'] ) ? strtolower( (string) $field['name'] ) : '';
			if ( '' === $tag ) {
				continue;
			}
			$is_birth_name = false !== strpos( $name, 'birth' )
				|| 'dob' === $name
				|| false !== strpos( $name, 'date of birth' );
			if ( 'birthday' === $type || ( 'date' === $type && $is_birth_name ) ) {
				$found[] = array(
					'tag'  => $tag,
					'type' => 'birthday' === $type ? 'birthday' : 'date',
				);
			}
		}

		if ( array() === $found ) {
			$found = $fallback;
		}

		set_transient( 'awcl_mc_birthday_tags', $found, 12 * HOUR_IN_SECONDS );

		return $found;
	}

	private static function truncate_log( string $text ): string {
		$text = trim( $text );
		if ( strlen( $text ) <= 500 ) {
			return $text;
		}

		return substr( $text, 0, 497 ) . '...';
	}

	/**
	 * Prime Mailchimp for WooCommerce's user_register handler so new WP users are
	 * treated as subscribed (prevents a later transactional / Non-subscribed sync).
	 *
	 * Harmless when Mailchimp for WooCommerce is not installed.
	 */
	public static function prime_mf_wc_newsletter_post(): void {
		if ( ! AWCL_Admin::is_mailchimp_subscribe_on_customer_add_enabled() ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- not a form submit; signals MF WC opt-in on programmatic user create.
		$_POST['mailchimp_woocommerce_newsletter'] = '1';
	}

	/**
	 * Align Mailchimp for WooCommerce user meta when that plugin is present.
	 */
	public static function sync_mf_wc_subscribed_meta( int $wp_user_id ): void {
		if ( $wp_user_id <= 0 || ! self::mailchimp_for_woocommerce_present() ) {
			return;
		}

		update_user_meta( $wp_user_id, 'mailchimp_woocommerce_is_subscribed', '1' );
	}

	/**
	 * Subscribe a customer using Amelia's MailChimp service when settings allow.
	 *
	 * Mirrors frontend booking behavior when subscribeToMailchimp is checked
	 * (PUT member with status subscribed against Amelia's configured list).
	 *
	 * @param array<string,mixed> $customer Amelia customer payload (user/customer array).
	 */
	public static function maybe_subscribe_customer( array $customer ): void {
		if ( ! AWCL_Admin::is_mailchimp_subscribe_on_customer_add_enabled() ) {
			return;
		}

		$email = isset( $customer['email'] ) ? strtolower( trim( (string) $customer['email'] ) ) : '';
		if ( '' === $email || ! is_email( $email ) ) {
			return;
		}

		if ( ! defined( 'AMELIA_PATH' ) || ! is_string( AMELIA_PATH ) || '' === AMELIA_PATH ) {
			return;
		}

		if ( ! self::amelia_mailchimp_credentials_present() ) {
			return;
		}

		try {
			$mailchimp_service = self::get_mailchimp_service();
			if ( null === $mailchimp_service ) {
				return;
			}

			$payload = self::build_subscriber_payload( $customer, $email );
			$mailchimp_service->addOrUpdateSubscriber( $email, $payload, true );

			$wp_user_id = self::resolve_wp_user_id( $customer, $email );
			if ( $wp_user_id > 0 ) {
				self::sync_mf_wc_subscribed_meta( $wp_user_id );
			}
		} catch ( Throwable $e ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				error_log(
					sprintf(
						'AWCL Mailchimp: %s in %s:%d',
						$e->getMessage(),
						$e->getFile(),
						$e->getLine()
					)
				);
			}
		}
	}

	/**
	 * Whether Mailchimp for WooCommerce appears to be available.
	 */
	private static function mailchimp_for_woocommerce_present(): bool {
		return function_exists( 'mailchimp_is_configured' )
			|| class_exists( 'MailChimp_WooCommerce_MailChimpApi', false );
	}

	/**
	 * @param array<string,mixed> $customer Amelia customer payload.
	 */
	private static function resolve_wp_user_id( array $customer, string $email ): int {
		if ( ! empty( $customer['externalId'] ) ) {
			$id = (int) $customer['externalId'];
			if ( $id > 0 && get_user_by( 'id', $id ) ) {
				return $id;
			}
		}

		$amelia_id = isset( $customer['id'] ) ? (int) $customer['id'] : 0;
		if ( $amelia_id > 0 ) {
			$row = AWCL_Database::get_customer_by_id( $amelia_id );
			if ( $row && null !== $row->externalId && (int) $row->externalId > 0 ) {
				return (int) $row->externalId;
			}
		}

		$user = get_user_by( 'email', $email );
		return $user ? (int) $user->ID : 0;
	}

	/**
	 * Cheap check that Amelia has stored MailChimp connection + list before booting the container.
	 */
	private static function amelia_mailchimp_credentials_present(): bool {
		return null !== self::mailchimp_api_creds();
	}

	/**
	 * @return object|null Amelia DI container.
	 */
	private static function get_amelia_container() {
		static $container = null;
		static $loaded    = false;

		if ( $loaded ) {
			return $container;
		}
		$loaded = true;

		$path = AMELIA_PATH . '/src/Infrastructure/ContainerConfig/container.php';
		if ( ! is_readable( $path ) ) {
			return null;
		}

		$resolved  = require $path;
		$container = is_object( $resolved ) ? $resolved : null;

		return $container;
	}

	/**
	 * @param array<string,mixed> $customer Customer array from Amelia hook.
	 * @param string              $email    Normalized email.
	 * @return array{email:string,firstName:string,lastName:string,phone:string,birthday:mixed}
	 */
	private static function build_subscriber_payload( array $customer, string $email ): array {
		return array(
			'email'     => $email,
			'firstName' => isset( $customer['firstName'] ) ? (string) $customer['firstName'] : '',
			'lastName'  => isset( $customer['lastName'] ) ? (string) $customer['lastName'] : '',
			'phone'     => isset( $customer['phone'] ) ? (string) $customer['phone'] : '',
			'birthday'  => $customer['birthday'] ?? '',
		);
	}
}
