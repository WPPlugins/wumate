<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class WUMATE_Shop_Loop implements WUMATE_Settings_Provider {

	private $opt = 'wumate_';

	public function __construct() {
		WUMATE_Settings_Registry::instance()->add_provider( $this );
		// `wp` fires after the plugin boots (init:20) and after themes' own `wp:10` callbacks.
		add_action( 'wp', [ $this, 'apply_loop_toggles' ], 20 );
		// Excerpt + meta go after the title/price. Most themes fire
		// woocommerce_after_shop_loop_item_title there; some build their own
		// card and fire it elsewhere (see loop_details_hook()).
		$details = $this->loop_details_hook();
		add_action( $details['hook'], [ $this, 'maybe_output_excerpt' ], $details['priority'] );
		add_action( $details['hook'], [ $this, 'maybe_output_meta' ], $details['priority'] + 1 );

		// Track when a product loop is rendering (fires for every classic theme,
		// since they all go through woocommerce_product_loop_start/end()).
		add_filter( 'woocommerce_product_loop_start', [ $this, 'loop_open' ], 999 );
		add_filter( 'woocommerce_product_loop_end', [ $this, 'loop_close' ], 999 );
		add_action( 'woocommerce_after_shop_loop', [ $this, 'loop_close' ], 0 );
	}

	/**
	 * Where loop excerpt/meta are printed, per theme.
	 *
	 * OceanWP renders its whole card on woocommerce_after_shop_loop_item and
	 * fires woocommerce_after_shop_loop_item_title before it (above the
	 * image), so use its own "after price" hook instead.
	 *
	 * @return array{hook: string, priority: int}
	 */
	private function loop_details_hook(): array {
		$map = [
			'oceanwp' => [ 'hook' => 'ocean_after_archive_product_inner', 'priority' => 10 ],
		];

		/**
		 * Filter theme → hook mapping for loop excerpt/meta output.
		 *
		 * @param array $map [ template slug => [ 'hook' => string, 'priority' => int ] ]
		 */
		$map      = (array) apply_filters( 'wumate_loop_details_hooks', $map );
		$template = get_template();

		if ( isset( $map[ $template ]['hook'] ) ) {
			return [ 'hook' => (string) $map[ $template ]['hook'], 'priority' => (int) ( $map[ $template ]['priority'] ?? 10 ) ];
		}
		return [ 'hook' => 'woocommerce_after_shop_loop_item_title', 'priority' => 15 ];
	}

	/**
	 * Read a setting. Options saved at their registered default have no DB row,
	 * and the registered default only applies in admin, so fall back here.
	 */
	private function get( $key, $default = '' ) {
		$v = get_option( $this->opt . $key, null );
		return ( $v === false || $v === null || $v === '' ) ? $default : $v;
	}

	public function apply_loop_toggles() {
		if ( is_admin() ) return;

		// Featured image
		if ( ! $this->get( 'loop_show_featured_image', 1 ) ) {
			remove_action( 'woocommerce_before_shop_loop_item_title', 'woocommerce_template_loop_product_thumbnail', 10 );
		}

		// Title
		if ( ! $this->get( 'loop_show_title', 1 ) ) {
			remove_action( 'woocommerce_shop_loop_item_title', 'woocommerce_template_loop_product_title', 10 );
		}

		// Price
		if ( ! $this->get( 'loop_show_price', 1 ) ) {
			remove_action( 'woocommerce_after_shop_loop_item_title', 'woocommerce_template_loop_price', 10 );
		}

		// Add to cart button in loop (WooCommerce will output the correct label e.g. "Add to cart" or "Select options")
		if ( ! $this->get( 'loop_show_add_to_cart_simple', 1 ) ) {
			remove_action( 'woocommerce_after_shop_loop_item', 'woocommerce_template_loop_add_to_cart', 10 );
		} elseif ( 'Divi' === get_template() && ! has_action( 'woocommerce_after_shop_loop_item', 'woocommerce_template_loop_add_to_cart' ) ) {
			// Divi compatibility: Divi unhooks the button, so restore it. Only for Divi —
			// themes that print the button themselves (e.g. Shopvane) would get a duplicate.
			add_action( 'woocommerce_after_shop_loop_item', 'woocommerce_template_loop_add_to_cart', 10 );
		}

		/*
		 * The remove_action() calls above only help themes that keep WooCommerce's
		 * default loop callbacks. Many themes (OceanWP, Customify, Shopvane…) unhook
		 * those and print the card themselves, and block themes don't use the hooks
		 * at all. So also blank the element's output at the data/render level:
		 *   - classic themes: WooCommerce filters, scoped to product loops
		 *   - block themes:   render_block_* filters, scoped to query loops
		 *   - CSS fallback:   standard WooCommerce loop classes
		 */
		$map = [
			'loop_show_featured_image' => [
				// post_thumbnail_html: themes whose card prints the_post_thumbnail().
				'filters' => [ 'woocommerce_product_get_image', 'post_thumbnail_html' ],
				'blocks'  => [ 'woocommerce/product-image' ],
				'css'     => 'ul.products li.product img.attachment-woocommerce_thumbnail, ul.products li.product img.wp-post-image, ul.products li.product img.woocommerce-placeholder',
			],
			'loop_show_title' => [
				'filters' => [ 'the_title' ],
				'blocks'  => [ 'core/post-title' ],
				'css'     => 'ul.products li.product .woocommerce-loop-product__title',
			],
			'loop_show_price' => [
				'filters' => [ 'woocommerce_get_price_html' ],
				'blocks'  => [ 'woocommerce/product-price' ],
				'css'     => 'ul.products li.product .price',
			],
			'loop_show_add_to_cart_simple' => [
				'filters' => [ 'woocommerce_loop_add_to_cart_link' ],
				'blocks'  => [ 'woocommerce/product-button' ],
				'css'     => 'ul.products li.product .add_to_cart_button, ul.products li.product .product_type_variable, ul.products li.product .product_type_grouped, ul.products li.product .product_type_external',
			],
		];

		foreach ( $map as $key => $cfg ) {
			if ( $this->get( $key, 1 ) ) {
				continue;
			}
			foreach ( $cfg['filters'] as $filter ) {
				add_filter( $filter, [ $this, 'blank_in_loop' ], 999, 2 );
			}
			foreach ( $cfg['blocks'] as $block ) {
				add_filter( 'render_block_' . $block, [ $this, 'blank_in_query_block' ], 999, 3 );
			}
			$this->hidden_css[] = $cfg['css'];
		}

		if ( $this->hidden_css ) {
			add_action( 'wp_head', [ $this, 'print_hidden_css' ], 99 );
		}
	}

	/** Selectors to hide, collected by apply_loop_toggles(). */
	private $hidden_css = [];

	/** True while WooCommerce renders a product loop (shop, archives, shortcodes, related…). */
	private $in_loop = false;

	public function loop_open( $html ) {
		$this->in_loop = true;
		return $html;
	}

	public function loop_close( $html = '' ) {
		$this->in_loop = false;
		return $html;
	}

	/**
	 * Blank a filtered value inside product loops only, so single product
	 * pages, cart, emails etc. are untouched.
	 *
	 * For `the_title` the 2nd arg is the post ID; only product titles are blanked.
	 */
	public function blank_in_loop( $value, $arg = null ) {
		if ( ! $this->in_loop ) {
			return $value;
		}
		if ( in_array( current_filter(), [ 'the_title', 'post_thumbnail_html' ], true ) && 'product' !== get_post_type( $arg ) ) {
			return $value;
		}
		return '';
	}

	/**
	 * Blank a block's output when it renders inside a query loop of products
	 * (Product Collection, Products (Beta), Related Products). The main product
	 * on a single product page has no query context, so it is untouched.
	 */
	public function blank_in_query_block( $content, $parsed_block, $instance = null ) {
		// A block only receives the context keys it declares (core/post-title gets
		// queryId, WooCommerce blocks get query), and queryId may be 0 — so test presence.
		$ctx = ( $instance instanceof WP_Block ) ? $instance->context : [];
		if ( ! array_key_exists( 'queryId', $ctx ) && ! array_key_exists( 'query', $ctx ) ) {
			return $content;
		}
		if ( 'core/post-title' === $parsed_block['blockName'] ) {
			if ( 'product' !== ( $ctx['postType'] ?? '' ) ) {
				return $content;
			}
			// WooCommerce's block compatibility layer (render_block, which runs
			// before this filter) wraps the title with the classic loop hooks'
			// output (excerpt, meta, countdown…): remove only the heading.
			$stripped = preg_replace( '#<(h[1-6]|p|div)\b[^>]*\bwp-block-post-title\b[^>]*>.*?</\1>#s', '', (string) $content, 1, $count );
			return ( $count && null !== $stripped ) ? $stripped : '';
		}
		return '';
	}

	public function print_hidden_css() {
		echo '<style id="wumate-loop-toggles">' . esc_html( implode( ',', $this->hidden_css ) ) . '{display:none!important}</style>' . "\n";
	}

	public function maybe_output_excerpt() {
		if ( ! $this->get( 'loop_show_excerpt', 1 ) ) return;
		global $product;
		$post = get_post( $product ? $product->get_id() : 0 );
		if ( ! $post ) return;
		$excerpt = has_excerpt( $post ) ? $post->post_excerpt : wp_trim_words( $post->post_content, 15 );
		if ( $excerpt ) {
			echo '<div class="wumate-loop-excerpt">'. esc_html( $excerpt ) .'</div>';
		}
	}

	public function maybe_output_meta() {
		$show_sku   = (bool) $this->get( 'loop_show_sku', 1 );
		$show_cat   = (bool) $this->get( 'loop_show_category', 1 );
		$show_tag   = (bool) $this->get( 'loop_show_tag', 1 );
		$show_stock = (bool) $this->get( 'loop_show_stock_status', 1 ) || (bool) $this->get( 'loop_show_stock_number', 1 );

		if ( ! ( $show_sku || $show_cat || $show_tag || $show_stock ) ) return;

		global $product;
		if ( ! $product ) return;

		echo '<div class="wumate-loop-meta">';

		if ( $show_sku ) {
			$sku = $product->get_sku();
			if ( $sku ) echo '<span class="wumate-meta-sku">'.esc_html__('SKU: ','wumate').esc_html($sku).'</span>';
		}

		if ( $show_cat ) {
			$cats = wc_get_product_category_list( $product->get_id(), ', ' );
			if ( $cats ) echo '<span class="wumate-meta-cat">'.wp_kses_post($cats).'</span>';
		}

		if ( $show_tag ) {
			$tags = wc_get_product_tag_list( $product->get_id(), ', ' );
			if ( $tags ) echo '<span class="wumate-meta-tag">'.wp_kses_post($tags).'</span>';
		}

		if ( $show_stock ) {
			$stock_html = '';
			if ( $this->get( 'loop_show_stock_status', 1 ) ) {
				$stock_html .= $product->is_in_stock() ? esc_html__('In stock','wumate') : esc_html__('Out of stock','wumate');
			}
			if ( $this->get( 'loop_show_stock_number', 1 ) ) {
				$qty = $product->get_stock_quantity();
				if ( $qty !== null ) {
					// Custom label; "0" turns the label off.
					$qty_label = trim( (string) $this->get( 'loop_stock_qty_label', 'Qty:' ) );
					if ( '0' === $qty_label ) {
						$qty_label = '';
					}
					$stock_html .= ( $stock_html ? ' - ' : '' ) . esc_html( $qty_label ) . ' ' . (int) $qty;
				}
			}
			if ( $stock_html ) echo '<span class="wumate-meta-stock">' . wp_kses_post( $stock_html ) . '</span>';
		}

		echo '</div>';
	}

	// -------------------------------------------------------------------------
	// WUMATE_Settings_Provider
	// -------------------------------------------------------------------------

	public function settings_tab(): string {
		return 'shoploop';
	}

	public function settings_tab_label(): string {
		return 'Shop Loop';
	}

	public function settings_parent_tab(): string {
		return 'shop';
	}

	public function register_settings( string $option_group, string $prefix ): void {
		$toggles = [
			'loop_show_featured_image',
			'loop_show_title',
			'loop_show_price',
			'loop_show_add_to_cart_simple',
			'loop_show_sku',
			'loop_show_category',
			'loop_show_tag',
			'loop_show_excerpt',
			'loop_show_stock_status',
			'loop_show_stock_number',
		];
		foreach ( $toggles as $key ) {
			register_setting( $option_group, $prefix . $key, [
				'type'              => 'integer',
				'sanitize_callback' => 'absint',
				'default'           => 1,
			] );
		}
		register_setting( $option_group, $prefix . 'loop_stock_qty_label', [
			'type'              => 'string',
			'sanitize_callback' => 'sanitize_text_field',
			'default'           => 'Qty:',
		] );
	}

	public function render_settings(): void {
		$prefix = 'wumate_';
		$flags  = [
			'loop_show_featured_image'     => 'Loop Featured Image',
			'loop_show_title'              => 'Loop Title',
			'loop_show_price'              => 'Loop Price',
			'loop_show_add_to_cart_simple' => 'Loop Add To Cart Button',
			'loop_show_sku'                => 'Loop SKU',
			'loop_show_category'           => 'Loop Category',
			'loop_show_tag'                => 'Loop Tag',
			'loop_show_excerpt'            => 'Loop Excerpt',
			'loop_show_stock_status'       => 'Loop Stock Status',
			'loop_show_stock_number'       => 'Loop Stock Number',
		];

		echo '<table class="form-table"><tbody>';

		foreach ( $flags as $key => $label ) {
			$option_id = $prefix . $key;
			$value     = get_option( $option_id, 1 );
			echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>';
			echo '<div class="wooast_field">';
			printf(
				'<input type="hidden" name="%1$s" value="0" />' .
				'<input type="checkbox" name="%1$s" id="%1$s" value="1" %2$s aria-label="%3$s" />' .
				'<label for="%1$s">Toggle</label>',
				esc_attr( $option_id ),
				checked( 1, $value, false ),
				esc_attr( $label )
			);
			echo '</div></td></tr>';
		}

		// Stock qty label — only visible when loop_show_stock_number is on.
		$qty_id  = $prefix . 'loop_stock_qty_label';
		$qty_val = get_option( $qty_id, 'Qty:' );
		printf(
			'<tr><th scope="row">Loop Stock Qty Label</th><td>' .
			'<div class="wooast_field" data-depends-on="%1$s" data-depends-val="1">' .
			'<input type="text" name="%2$s" id="%2$s" value="%3$s" placeholder="Qty:" class="regular-text" aria-label="Loop Stock Qty Label" />' .
			'</div></td></tr>',
			esc_attr( $prefix . 'loop_show_stock_number' ),
			esc_attr( $qty_id ),
			esc_attr( (string) $qty_val )
		);

		echo '</tbody></table>';
	}
}
