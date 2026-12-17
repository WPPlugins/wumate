<?php

/**
 * The plugin bootstrap file
 *
 * @link              https://zeireed.com/
 * @since             1.0.0
 * @package           Wumate
 *
 * Plugin Name:       Wumate
 * Description:       Adds modular WooCommerce controls for shop, product, and admin pages without editing templates.
 * Version:           1.0.0
 * Author:            Zeireed
 * Author URI:        https://zeireed.com/
 * License:           GPL-2.0+
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.txt
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * Text Domain:       wumate
 * Domain Path:       /languages
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Latest version.
 */
if ( ! defined( 'WUMATE_VERSION' ) ) {
	define( 'WUMATE_VERSION', '1.0.0' );
}

// Plugin path + URL helpers.
if ( ! defined( 'WUMATE_FILE' ) ) {
	define( 'WUMATE_FILE', __FILE__ );
}

if ( ! defined( 'WUMATE_PATH' ) ) {
	define( 'WUMATE_PATH', plugin_dir_path( __FILE__ ) );
}

if ( ! defined( 'WUMATE_URL' ) ) {
	define( 'WUMATE_URL', plugin_dir_url( __FILE__ ) );
}

/**
 * The code that runs during plugin activation.
 * This action is documented in includes/Core/Activator.php
 */
function wumate_activate() {
	require_once WUMATE_PATH . 'includes/Core/Activator.php';
	WUMATE_Activator::activate();
}

/**
 * The code that runs during plugin deactivation.
 * This action is documented in includes/Core/Deactivator.php
 */
function wumate_deactivate() {
	require_once WUMATE_PATH . 'includes/Core/Deactivator.php';
	WUMATE_Deactivator::deactivate();
}

register_activation_hook( __FILE__, 'wumate_activate' );
register_deactivation_hook( __FILE__, 'wumate_deactivate' );

/**
 * Load plugin translations on init or later to avoid early just-in-time loading notices.
 */
function wumate_load_textdomain() {
	load_plugin_textdomain(
		'wumate',
		false,
		dirname( plugin_basename( __FILE__ ) ) . '/languages'
	);
}
add_action( 'init', 'wumate_load_textdomain' );


/**
 * The core plugin class that is used to define internationalization,
 * admin-specific hooks, and public-facing site hooks.
 */
require_once WUMATE_PATH . 'includes/class-wumate.php';

/**
 * Begins execution of the plugin.
 *
 * Runs on `after_setup_theme` (priority 20):
 *  - after every plugin is loaded, so WooCommerce availability is known;
 *  - after the active theme's functions.php, so themes can still hook
 *    `wumate_register_modules`;
 *  - before `init` and `widgets_init`, so modules can register init,
 *    widgets_init and WooCommerce hooks before those actions fire.
 *
 * Guarded so the plugin can only initialize once per request.
 *
 * @since    1.0.0
 */
function wumate_run() {
	static $plugin = null;

	if ( null !== $plugin ) {
		return $plugin;
	}

	$plugin = new Wumate();
	$plugin->run();

	return $plugin;
}

/**
 * Set default option values.
 *
 * Kept as a public function for backward compatibility; activation now runs it
 * through WUMATE_Activator::activate().
 */
function wumate_set_default_options() {

	$defaults = [
		'wumate_single_show_title'           => '1',
		'wumate_single_show_price'           => '1',
		'wumate_single_show_excerpt'         => '1',
		'wumate_single_show_add_to_cart'     => '1',
		'wumate_single_show_stock'           => '1',
		'wumate_single_show_meta'            => '1',
		'wumate_single_show_meta_sku'        => '1',
		'wumate_single_show_meta_categories' => '1',
		'wumate_single_show_meta_tags'       => '1',
		'wumate_single_show_sharing'         => '0',
	];

	foreach ( $defaults as $key => $value ) {
		if ( get_option( $key ) === false ) {
			update_option( $key, $value );
		}
	}
}


add_action( 'after_setup_theme', 'wumate_run', 20 );

/**
 * WooCommerce feature compatibility: High-Performance Order Storage (Wumate
 * reads/writes order data only through WC_Order CRUD) and the Cart/Checkout
 * blocks (modules integrate with both; limitations are documented in
 * ARCHITECTURE.md).
 */
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);
