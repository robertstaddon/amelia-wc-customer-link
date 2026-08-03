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
			$container = self::get_amelia_container();
			if ( null === $container ) {
				return;
			}

			$settings_service = $container->get( 'domain.settings.service' );
			if ( ! is_object( $settings_service ) || ! method_exists( $settings_service, 'isFeatureEnabled' ) ) {
				return;
			}

			if ( ! $settings_service->isFeatureEnabled( 'mailchimp' ) ) {
				return;
			}

			$mailchimp_service = $container->get( 'infrastructure.mailchimp.service' );
			if ( ! is_object( $mailchimp_service ) || ! method_exists( $mailchimp_service, 'addOrUpdateSubscriber' ) ) {
				return;
			}

			$payload = self::build_subscriber_payload( $customer, $email );
			$mailchimp_service->addOrUpdateSubscriber( $email, $payload, true );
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
	 * Cheap check that Amelia has stored MailChimp connection + list before booting the container.
	 */
	private static function amelia_mailchimp_credentials_present(): bool {
		$raw = get_option( 'amelia_settings' );
		if ( ! is_string( $raw ) || '' === $raw ) {
			return false;
		}

		$settings = json_decode( $raw, true );
		if ( ! is_array( $settings ) ) {
			return false;
		}

		$mailchimp = $settings['mailchimp'] ?? null;
		if ( ! is_array( $mailchimp ) ) {
			return false;
		}

		return ! empty( $mailchimp['accessToken'] )
			&& ! empty( $mailchimp['list'] )
			&& ! empty( $mailchimp['server'] );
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

		$resolved = require $path;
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
