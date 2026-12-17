<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The public-facing functionality of the plugin.
 *
 * @link       https://zeireed.com
 * @since      1.0.0
 */

/**
 * The public-facing functionality of the plugin.
 *
 * Defines the plugin name, version, and two examples hooks for how to
 * enqueue the public-facing stylesheet and JavaScript.
 */
class WUMATE_Public {

	/**
	 * The ID of this plugin.
	 *
	 * @since    1.0.0
	 * @access   private
	 * @var      string    $plugin_name    The ID of this plugin.
	 */
	private $plugin_name;

	/**
	 * The version of this plugin.
	 *
	 * @since    1.0.0
	 * @access   private
	 * @var      string    $version    The current version of this plugin.
	 */
	private $version;

	/**
	 * Initialize the class and set its properties.
	 *
	 * @since    1.0.0
	 * @param      string    $plugin_name       The name of the plugin.
	 * @param      string    $version    The version of this plugin.
	 */
	public function __construct( $plugin_name, $version ) {

		$this->plugin_name = $plugin_name;
		$this->version = $version;

	}

	/**
	 * Register the stylesheets for the public-facing side of the site.
	 *
	 * @since    1.0.0
	 */
	public function enqueue_styles() {
		// Used by the Shop / Shop Loop modules only (grid columns, loop meta):
		// with both off the theme's own product grid is left untouched.
		if ( ! wumate_is_module_enabled( 'shop' ) && ! wumate_is_module_enabled( 'shoploop' ) ) {
			return;
		}
		// Shared product grid / loop meta styles: only where products are
		// listed (wumate_load_shop_assets()), or late when a product renders
		// on another page (a widget, page builder or template).
		if ( wumate_load_shop_assets() ) {
			$this->load_public_css();
		} else {
			add_action( 'wumate_products_on_page', [ $this, 'load_public_css' ] );
		}

		// ATC assets are enqueued by WUMATE_Add_To_Cart (only when that module is enabled).

		// Shop filter assets are enqueued by WUMATE_Shop_Filters so they can be localized consistently.
	}

	public function load_public_css() {
		wp_enqueue_style( $this->plugin_name, WUMATE_URL . 'assets/public/css/public.css', array(), $this->version, 'all' );
	}


}
