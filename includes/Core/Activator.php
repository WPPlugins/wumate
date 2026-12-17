<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Fired during plugin activation
 *
 * @link       https://zeireed.com
 * @since      1.0.0
 *
 * This class defines all code necessary to run during the plugin's activation.
 *
 */

class WUMATE_Activator {

	/**
	 * Method to run during plugin activation.
	 *
	 * @since    1.0.0
	 */
	public static function activate() {
		// Set sensible defaults so the frontend matches WooCommerce by default.
		// Only add options if they do not exist yet.
		$defaults = [
			'wumate_loop_show_featured_image'     => 1,
			'wumate_loop_show_title'              => 1,
			'wumate_loop_show_price'              => 1,
			'wumate_loop_show_add_to_cart_simple' => 1,
		];

		foreach ( $defaults as $key => $value ) {
			if ( get_option( $key, null ) === null ) {
				add_option( $key, $value );
			}
		}

		// Single product defaults (previously a second activation hook in wumate.php).
		if ( function_exists( 'wumate_set_default_options' ) ) {
			wumate_set_default_options();
		}
	}

}
