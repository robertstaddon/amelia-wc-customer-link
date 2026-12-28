<?php
/**
 * Main plugin orchestrator.
 *
 * @package Amelia_WC_Customer_Link
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class AWCL_Plugin {

	/** @var self|null */
	private static ?self $instance = null;

	/** @var bool */
	private bool $booted = false;

	private function __construct() {}

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Initialize the plugin — safe to call multiple times.
	 */
	public function boot(): void {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;

		add_action( 'plugins_loaded', array( $this, 'on_plugins_loaded' ), 20 );
		add_action( 'admin_notices', array( $this, 'maybe_dependency_notice' ) );

		// Confirm ajax must be registered even if Amelia detection on plugins_loaded is late.
		add_action( 'wp_ajax_wpamelia_api', array( AWCL_Hooks::class, 'stamp_birthday_on_amelia_ajax' ), 1 );
		add_action( 'wp_ajax_nopriv_wpamelia_api', array( AWCL_Hooks::class, 'stamp_birthday_on_amelia_ajax' ), 1 );
	}

	/**
	 * Wire hooks after plugins are loaded so Amelia/WC presence can be checked.
	 */
	public function on_plugins_loaded(): void {
		if ( ! self::amelia_active() ) {
			return;
		}

		AWCL_Hooks::register();
		AWCL_Birthday::register_assets();
		AWCL_First_Visit::register();
		AWCL_User_Switching::register();

		if ( self::woocommerce_active() ) {
			AWCL_Checkout_Prefill::register();
			AWCL_Checkout_Birthday::register();
		}

		if ( is_admin() ) {
			AWCL_Admin::register();
		}
	}

	/**
	 * Whether Amelia Booking is active.
	 */
	public static function amelia_active(): bool {
		return defined( 'AMELIA_VERSION' )
			|| class_exists( 'AmeliaBooking\\Plugin', false )
			|| self::is_plugin_active( 'ameliabooking/ameliabooking.php' );
	}

	/**
	 * Whether WooCommerce is active.
	 */
	public static function woocommerce_active(): bool {
		return class_exists( 'WooCommerce', false )
			|| self::is_plugin_active( 'woocommerce/woocommerce.php' );
	}

	/**
	 * @param string $plugin Plugin basename.
	 */
	private static function is_plugin_active( string $plugin ): bool {
		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		return is_plugin_active( $plugin );
	}

	/**
	 * Admin notice when Amelia is missing.
	 */
	public function maybe_dependency_notice(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		if ( self::amelia_active() ) {
			return;
		}

		printf(
			'<div class="notice notice-error"><p>%s</p></div>',
			esc_html__(
				'Amelia WooCommerce Customer Link requires the Amelia Booking plugin to be active.',
				'amelia-wc-customer-link'
			)
		);
	}
}
