<?php
/**
 * Single product element toggles (title, price, short description, stock,
 * add to cart, meta parts, sharing).
 *
 * Each hidden element is handled three ways so it works with any theme:
 *  1. remove_action() on WooCommerce's default summary callbacks;
 *  2. filters/blocks: WooCommerce output filters and render_block_* for
 *     block themes (only for the page's main product, never related items);
 *  3. a small CSS fallback for themes that print the element themselves.
 *
 * Meta parts are filtered inside WooCommerce's own meta template
 * (between woocommerce_product_meta_start/end), so themes that print the
 * meta themselves (e.g. OceanWP) keep a single, native meta block.
 *
 * @package Wumate
 * @since   1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class WUMATE_Single_Product {

	private $applied = false;

	private $opt = 'wumate_';

	/** @var bool Inside WooCommerce's meta template for the main product. */
	private $in_meta = false;

	/** @var array<string, bool> Hidden elements for this request. */
	private $hidden = [];

	public function __construct() {
		add_action( 'wp', [ $this, 'setup' ], 20 );
		add_action( 'woocommerce_before_single_product', [ $this, 'apply_single_toggles' ] );
		add_filter( 'woocommerce_product_tabs', [ $this, 'filter_product_tabs' ], 99 );
	}

	private function get( $key, $default = 1 ) {
		$v = get_option( $this->opt . $key, null );
		return ( false === $v || null === $v || '' === $v ) ? $default : $v;
	}

	private function enabled( $key, $default = 1 ) {
		return (bool) absint( $this->get( $key, $default ) );
	}

	// -------------------------------------------------------------------------
	// Setup
	// -------------------------------------------------------------------------

	/**
	 * Work out what is hidden and register filters / block filters / CSS.
	 */
	public function setup(): void {
		if ( is_admin() || ! function_exists( 'is_product' ) || ! is_product() ) {
			return;
		}

		$meta_parts = [
			'sku'  => $this->enabled( 'single_show_meta_sku', 1 ),
			'cats' => $this->enabled( 'single_show_meta_categories', 1 ),
			'tags' => $this->enabled( 'single_show_meta_tags', 1 ),
		];

		$this->hidden = array_filter(
			[
				'title'   => ! $this->enabled( 'single_show_title', 1 ),
				'price'   => ! $this->enabled( 'single_show_price', 1 ),
				'excerpt' => ! $this->enabled( 'single_show_excerpt', 1 ),
				'stock'   => ! $this->enabled( 'single_show_stock', 1 ),
				'cart'    => ! $this->enabled( 'single_show_add_to_cart', 1 ),
				'sharing' => ! $this->enabled( 'single_show_sharing', 0 ),
				'meta'    => ! $this->enabled( 'single_show_meta', 1 ) || ! in_array( true, $meta_parts, true ),
				'sku'     => ! $meta_parts['sku'],
				'cats'    => ! $meta_parts['cats'],
				'tags'    => ! $meta_parts['tags'],
			]
		);

		if ( ! $this->hidden ) {
			return;
		}

		// 2. Output filters (any theme that uses WooCommerce's functions).
		if ( $this->is_hidden( 'price' ) ) {
			add_filter( 'woocommerce_get_price_html', [ $this, 'blank_main_price' ], 999, 2 );
		}
		if ( $this->is_hidden( 'excerpt' ) ) {
			add_filter( 'woocommerce_short_description', [ $this, 'blank_main_excerpt' ], 999 );
		}
		if ( $this->is_hidden( 'stock' ) ) {
			add_filter( 'woocommerce_get_stock_html', [ $this, 'blank_main_stock' ], 999, 2 );
		}
		if ( $this->is_hidden( 'sku' ) || $this->is_hidden( 'cats' ) || $this->is_hidden( 'tags' ) ) {
			add_action( 'woocommerce_product_meta_start', [ $this, 'meta_open' ], 0 );
			add_action( 'woocommerce_product_meta_end', [ $this, 'meta_close' ], 999 );
			add_filter( 'wc_product_sku_enabled', [ $this, 'meta_sku_enabled' ], 999 );
			add_filter( 'get_the_terms', [ $this, 'meta_terms' ], 999, 3 );
		}

		// 2b. Block themes (single product template blocks).
		$blocks = [
			'title'   => [ 'core/post-title' ],
			'excerpt' => [ 'core/post-excerpt', 'woocommerce/product-summary' ],
			'stock'   => [ 'woocommerce/product-stock-indicator' ],
			'cart'    => [ 'woocommerce/add-to-cart-form', 'woocommerce/add-to-cart-with-options' ],
			'meta'    => [ 'woocommerce/product-meta' ],
			'sku'     => [ 'woocommerce/product-sku' ],
		];
		foreach ( $blocks as $key => $names ) {
			if ( $this->is_hidden( $key ) ) {
				foreach ( $names as $name ) {
					add_filter( 'render_block_' . $name, [ $this, 'blank_main_block' ], 999, 3 );
				}
			}
		}
		if ( $this->is_hidden( 'cats' ) || $this->is_hidden( 'tags' ) ) {
			add_filter( 'render_block_core/post-terms', [ $this, 'blank_main_terms_block' ], 999, 3 );
		}

		// 3. CSS fallback.
		add_action( 'wp_head', [ $this, 'print_hidden_css' ], 99 );
	}

	private function is_hidden( string $key ): bool {
		return ! empty( $this->hidden[ $key ] );
	}

	/**
	 * 1. Remove WooCommerce's default summary callbacks (runs at the latest
	 * point before the summary renders, after themes have set up theirs).
	 */
	public function apply_single_toggles() {
		if ( $this->applied ) {
			return;
		}
		$this->applied = true;
		if ( is_admin() || ! function_exists( 'is_product' ) || ! is_product() ) {
			return;
		}

		$summary = [
			'title'   => [ 'woocommerce_template_single_title', 5 ],
			'price'   => [ 'woocommerce_template_single_price', 10 ],
			'excerpt' => [ 'woocommerce_template_single_excerpt', 20 ],
			'cart'    => [ 'woocommerce_template_single_add_to_cart', 30 ],
			'meta'    => [ 'woocommerce_template_single_meta', 40 ],
			'sharing' => [ 'woocommerce_template_single_sharing', 50 ],
		];

		foreach ( $summary as $key => $cb ) {
			if ( $this->is_hidden( $key ) ) {
				remove_action( 'woocommerce_single_product_summary', $cb[0], $cb[1] );
			}
		}
	}

	// -------------------------------------------------------------------------
	// Main product detection
	// -------------------------------------------------------------------------

	/**
	 * Whether $product (or the current post) is the page's main product.
	 *
	 * @param WC_Product|int|null $product
	 */
	private function is_main( $product = null ): bool {
		if ( $product instanceof WC_Product ) {
			$id = $product->is_type( 'variation' ) ? $product->get_parent_id() : $product->get_id();
		} elseif ( is_numeric( $product ) ) {
			$id = (int) $product;
		} else {
			$id = get_the_ID();
		}
		return (int) $id === (int) get_queried_object_id();
	}

	// -------------------------------------------------------------------------
	// Filters
	// -------------------------------------------------------------------------

	public function blank_main_price( $html, $product = null ) {
		// Only the main product's own price; variation prices are shown by
		// the add-to-cart form when a variation is picked.
		return ( $product instanceof WC_Product && ! $product->is_type( 'variation' ) && $this->is_main( $product ) ) ? '' : $html;
	}

	public function blank_main_excerpt( $excerpt ) {
		return $this->is_main() ? '' : $excerpt;
	}

	public function blank_main_stock( $html, $product = null ) {
		return $this->is_main( $product ) ? '' : $html;
	}

	public function meta_open(): void {
		$this->in_meta = $this->is_main();
	}

	public function meta_close(): void {
		$this->in_meta = false;
	}

	public function meta_sku_enabled( $enabled ) {
		return ( $this->in_meta && $this->is_hidden( 'sku' ) ) ? false : $enabled;
	}

	public function meta_terms( $terms, $post_id = 0, $taxonomy = '' ) {
		if ( ! $this->in_meta ) {
			return $terms;
		}
		if ( ( 'product_cat' === $taxonomy && $this->is_hidden( 'cats' ) ) || ( 'product_tag' === $taxonomy && $this->is_hidden( 'tags' ) ) ) {
			return [];
		}
		return $terms;
	}

	/**
	 * Block context for the main product: not inside a product query
	 * (related products / collections), and about the queried product.
	 */
	private function is_main_block( $block ): bool {
		if ( ! $block instanceof WP_Block ) {
			return false;
		}
		$ctx = (array) $block->context;
		if ( array_key_exists( 'queryId', $ctx ) || array_key_exists( 'query', $ctx ) ) {
			return false;
		}
		return $this->is_main( isset( $ctx['postId'] ) ? (int) $ctx['postId'] : null );
	}

	public function blank_main_block( $content, $parsed_block = [], $block = null ) {
		return $this->is_main_block( $block ) ? '' : $content;
	}

	public function blank_main_terms_block( $content, $parsed_block = [], $block = null ) {
		if ( ! $this->is_main_block( $block ) ) {
			return $content;
		}
		$tax = $parsed_block['attrs']['term'] ?? '';
		if ( ( 'product_cat' === $tax && $this->is_hidden( 'cats' ) ) || ( 'product_tag' === $tax && $this->is_hidden( 'tags' ) ) ) {
			return '';
		}
		return $content;
	}

	/**
	 * CSS fallback for themes that print summary elements themselves.
	 * Scoped to summary-only classes so related products are unaffected.
	 */
	public function print_hidden_css(): void {
		$rules = [
			'title'   => '.single-product .summary .product_title,.single-product .entry-summary .product_title',
			'price'   => '.single-product .summary > p.price,.single-product .entry-summary > p.price',
			'excerpt' => '.single-product .woocommerce-product-details__short-description',
			'cart'    => '.single-product .summary form.cart,.single-product .entry-summary form.cart',
			'meta'    => '.single-product .summary .product_meta,.single-product .entry-summary .product_meta',
		];

		$css = [];
		foreach ( $rules as $key => $selector ) {
			if ( $this->is_hidden( $key ) ) {
				$css[] = $selector;
			}
		}
		if ( $css ) {
			// Static selectors defined above (no user input).
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '<style id="wumate-single-toggles">' . implode( ',', $css ) . '{display:none!important}</style>' . "\n";
		}
	}

	// -------------------------------------------------------------------------
	// Backward compatibility (public methods kept)
	// -------------------------------------------------------------------------

	public function render_stock() {
		$this->wumate_render_stock();
	}

	public function wumate_render_stock() {
		global $product;
		if ( ! $product ) return;

		$html = wc_get_stock_html( $product );
		if ( ! $html ) return;

		echo '<div class="wumate-single-stock">' . wp_kses_post( $html ) . '</div>';
	}

	/**
	 * Kept for backward compatibility; meta is now WooCommerce's own template
	 * with hidden parts filtered out.
	 */
	public function render_meta() {
		if ( function_exists( 'woocommerce_template_single_meta' ) ) {
			woocommerce_template_single_meta();
		}
	}

	public function wumate_render_meta() {
		$this->render_meta();
	}

	public function filter_product_tabs( $tabs ) {
		// Initial release: keep default WooCommerce product tabs.
		return $tabs;
	}
}
