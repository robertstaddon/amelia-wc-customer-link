<?php
/**
 * Plugin Name:       Amelia WooCommerce Customer Link
 * Plugin URI:        https://github.com/robertstaddon/amelia-wc-customer-link
 * Description:       Complements Amelia Booking by linking Amelia customers to existing WordPress / WooCommerce user accounts when Amelia leaves them unlinked.
 * Version:           1.7.0
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            Abundant Designs
 * Author URI:        https://www.abundantdesigns.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       amelia-wc-customer-link
 * Update URI:        https://manage.abundantdesigns.com/wp-json/update-server/amelia-wc-customer-link/
 * GitHub Plugin URI: https://github.com/robertstaddon/amelia-wc-customer-link
 * Primary Branch:    main
 *
 * @package Amelia_WC_Customer_Link
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'AWCL_VERSION', '1.7.0' );
define( 'AWCL_PLUGIN_FILE', __FILE__ );
define( 'AWCL_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );

require_once AWCL_PLUGIN_DIR . 'includes/class-awcl-database.php';
require_once AWCL_PLUGIN_DIR . 'includes/class-awcl-linker.php';
require_once AWCL_PLUGIN_DIR . 'includes/class-awcl-mailchimp.php';
require_once AWCL_PLUGIN_DIR . 'includes/class-awcl-birthday.php';
require_once AWCL_PLUGIN_DIR . 'includes/class-awcl-checkout-birthday.php';
require_once AWCL_PLUGIN_DIR . 'includes/class-awcl-checkout-prefill.php';
require_once AWCL_PLUGIN_DIR . 'includes/class-awcl-hooks.php';
require_once AWCL_PLUGIN_DIR . 'includes/class-awcl-first-visit.php';
require_once AWCL_PLUGIN_DIR . 'includes/class-awcl-user-switching.php';
require_once AWCL_PLUGIN_DIR . 'includes/class-awcl-admin.php';
require_once AWCL_PLUGIN_DIR . 'includes/class-awcl-plugin.php';

/**
 * Returns the singleton plugin instance.
 */
function awcl(): AWCL_Plugin {
	return AWCL_Plugin::instance();
}

awcl()->boot();
