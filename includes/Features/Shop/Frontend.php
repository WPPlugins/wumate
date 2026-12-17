<?php

/**
 * The file that defines the shop page's functions
 *
 * @link       http://zeireed.com
 * 
 * Shop related functions class
 *
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WUMATE_Shop {

	public $option_name_prefix = 'wumate_';

	public function __construct() {
		add_filter('loop_shop_per_page', [ $this, 'change_shop_per_page_number' ], 20, 1 );
		add_filter('loop_shop_columns', [ $this, 'change_shop_per_row_product_number' ], 99 );
		add_action( 'init', [ $this, 'disable_shop_product_count' ], 40 );
		add_action( 'init', [ $this, 'disable_shop_product_sorting' ], 40 );
	}

	// Change shop per page product number
	public function change_shop_per_page_number($products) {
		$product_number = WUMATE_Theme_Options::wumate_option($this->option_name_prefix.'product_number');
		return $product_number ? $product_number : 12;
	}	

	// Change shop per row product number
	public function change_shop_per_row_product_number($default_column) {
		$column_number = WUMATE_Theme_Options::wumate_option($this->option_name_prefix.'column_number');
		if($column_number) {
			return $column_number;
		}
		return $default_column;
	}	

	// -------------------------------------------------------------------------
	// Product count text / sorting dropdown
	//
	// Themes print these in different ways, so each is removed four ways:
	//  1. WooCommerce's default callbacks, plus any theme callback named
	//     *result_count* / *catalog_ordering* (OceanWP, Neve…), removed at the
	//     latest point before the toolbar prints;
	//  2. the WooCommerce templates (themes that call the functions directly);
	//  3. the WooCommerce blocks (block themes);
	//  4. a CSS fallback for anything left.
	// -------------------------------------------------------------------------

	private function count_disabled(): bool {
		return (bool) WUMATE_Theme_Options::wumate_option( $this->option_name_prefix . 'disable_product_count' );
	}

	private function sorting_disabled(): bool {
		return (bool) WUMATE_Theme_Options::wumate_option( $this->option_name_prefix . 'disable_sorting' );
	}

	/**
	 * Kept for backward compatibility (hooked on init:40).
	 */
	public function disable_shop_product_count() {
		if ( ! $this->count_disabled() ) {
			return;
		}
		remove_action( 'woocommerce_before_shop_loop', 'woocommerce_result_count', 20 );
		$this->setup_toolbar_filters();
	}

	/**
	 * Kept for backward compatibility (hooked on init:40).
	 */
	public function disable_shop_product_sorting() {
		if ( ! $this->sorting_disabled() ) {
			return;
		}
		remove_action( 'woocommerce_before_shop_loop', 'woocommerce_catalog_ordering', 30 );
		$this->setup_toolbar_filters();
	}

	private function setup_toolbar_filters(): void {
		static $done = false;
		if ( $done || is_admin() ) {
			return;
		}
		$done = true;

		foreach ( [ 'wp', 'woocommerce_before_main_content', 'woocommerce_before_shop_loop', 'woocommerce_after_shop_loop' ] as $hook ) {
			add_action( $hook, [ $this, 'remove_toolbar_callbacks' ], -999 );
		}
		add_filter( 'wc_get_template', [ $this, 'blank_toolbar_template' ], 999, 2 );
		if ( $this->count_disabled() ) {
			add_filter( 'render_block_woocommerce/product-results-count', '__return_empty_string', 999 );
		}
		if ( $this->sorting_disabled() ) {
			add_filter( 'render_block_woocommerce/catalog-sorting', '__return_empty_string', 999 );
		}
		add_action( 'wp_head', [ $this, 'print_toolbar_css' ], 99 );
	}

	/**
	 * Remove result-count / ordering callbacks from every hook themes use for
	 * the shop toolbar.
	 */
	public function remove_toolbar_callbacks(): void {
		global $wp_filter;

		$needles = [];
		if ( $this->count_disabled() ) {
			$needles[] = 'result_count';
		}
		if ( $this->sorting_disabled() ) {
			$needles[] = 'catalog_ordering';
		}

		$hooks = (array) apply_filters(
			'wumate_shop_toolbar_hooks',
			[ 'woocommerce_before_shop_loop', 'woocommerce_after_shop_loop', 'woocommerce_before_main_content', 'neve_bc_count', 'nv_woo_header_bits', 'ocean_before_archive_product', 'storefront_sorting' ]
		);

		foreach ( $hooks as $hook ) {
			if ( empty( $wp_filter[ $hook ] ) || ! $wp_filter[ $hook ] instanceof WP_Hook ) {
				continue;
			}
			foreach ( $wp_filter[ $hook ]->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $cb ) {
					$name = $this->callback_name( $cb['function'] );
					foreach ( $needles as $needle ) {
						if ( '' !== $name && false !== stripos( $name, $needle ) ) {
							remove_action( $hook, $cb['function'], $priority );
						}
					}
				}
			}
		}
	}

	private function callback_name( $fn ): string {
		if ( is_string( $fn ) ) {
			return $fn;
		}
		if ( is_array( $fn ) && isset( $fn[1] ) && is_string( $fn[1] ) ) {
			return $fn[1];
		}
		return '';
	}

	/**
	 * Swap the result-count / orderby templates for an empty one.
	 */
	public function blank_toolbar_template( $template, $template_name ) {
		if ( ( 'loop/result-count.php' === $template_name && $this->count_disabled() ) || ( 'loop/orderby.php' === $template_name && $this->sorting_disabled() ) ) {
			return WUMATE_PATH . 'includes/Features/Shop/blank-template.php';
		}
		return $template;
	}

	/**
	 * CSS fallback on product archives only.
	 */
	public function print_toolbar_css(): void {
		if ( ! function_exists( 'is_shop' ) || ! ( is_shop() || is_product_taxonomy() ) ) {
			return;
		}
		$sel = [];
		if ( $this->count_disabled() ) {
			$sel[] = '.woocommerce-result-count,.wc-block-product-results-count,.oceanwp-toolbar .result-count';
		}
		if ( $this->sorting_disabled() ) {
			$sel[] = 'form.woocommerce-ordering,.wc-block-catalog-sorting';
		}
		if ( $sel ) {
			// Static selectors (no user input).
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '<style id="wumate-shop-toolbar">' . implode( ',', $sel ) . '{display:none!important}</style>' . "\n";
		}
	}

}

