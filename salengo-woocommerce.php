<?php
/**
 * Plugin Name:       SalenGo for WooCommerce
 * Plugin URI:        https://www.salengo.com
 * Description:       Two-way sync of products, customers and orders between WooCommerce and SalenGo.
 * Version:           0.1.0
 * Author:            SalenGo
 * Author URI:        https://www.salengo.com
 * Text Domain:       salengo-woocommerce
 * Domain Path:       /languages
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * WC requires at least: 8.0
 * License:           GPL-2.0-or-later
 */

defined( 'ABSPATH' ) || exit;

define( 'SALENGO_WC_VERSION', '0.1.0' );
define( 'SALENGO_WC_FILE', __FILE__ );
define( 'SALENGO_WC_DIR', plugin_dir_path( __FILE__ ) );

require_once SALENGO_WC_DIR . 'includes/class-salengo-logger.php';
require_once SALENGO_WC_DIR . 'includes/class-salengo-api.php';
require_once SALENGO_WC_DIR . 'includes/class-salengo-map.php';
require_once SALENGO_WC_DIR . 'includes/class-salengo-settings.php';
require_once SALENGO_WC_DIR . 'includes/class-salengo-pull.php';
require_once SALENGO_WC_DIR . 'includes/sync/class-salengo-sync-products.php';
require_once SALENGO_WC_DIR . 'includes/sync/class-salengo-sync-customers.php';
require_once SALENGO_WC_DIR . 'includes/sync/class-salengo-sync-orders.php';
require_once SALENGO_WC_DIR . 'includes/class-salengo-scheduler.php';
require_once SALENGO_WC_DIR . 'includes/class-salengo-plugin.php';

register_activation_hook( __FILE__, array( 'SalenGo_WC_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'SalenGo_WC_Plugin', 'deactivate' ) );

// Declare compatibility with WooCommerce High-Performance Order Storage.
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		}
	}
);

add_action( 'plugins_loaded', array( 'SalenGo_WC_Plugin', 'instance' ), 20 );
