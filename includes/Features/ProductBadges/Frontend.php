<?php
/**
 * Product Badge Manager.
 *
 * Badges shown on product cards in shop loops:
 *  - Custom: per-product text (Product data → General → "Wumate badge").
 *  - Sale:   replaces WooCommerce's sale flash; supports {percent}.
 *  - New:    products created within the last N days.
 *  - Low stock: stock-managed products at or below a threshold; supports {stock}.
 *
 * Rendering paths (so badges work across themes):
 *  1. Anchored to the loop image: the product's featured image is wrapped
 *     (woocommerce_product_get_image / wp_get_attachment_image inside a
 *     product loop), so badges sit on the image whatever the card layout.
 *  2. Product Image block (block themes / Product Collection).
 *  3. Fallback when the theme prints the image some other way: on the card
 *     itself (woocommerce_after_shop_loop_item, shopvane_product_card_media).
 *
 * @package Wumate
 * @since   1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! class_exists( 'WUMATE_Product_Badges' ) ) :

class WUMATE_Product_Badges implements WUMATE_Settings_Provider {

	const MODULE_ID = 'productbadges';
	const META_KEY  = '_wumate_badge_text';

	/**
	 * Whether a classic product loop is rendering.
	 *
	 * @var bool
	 */
	private $in_loop = false;

	/**
	 * Computed badges per product ID for this request.
	 *
	 * @var array<int, array[]>
	 */
	private $cache = [];

	/**
	 * Products whose badges were already injected by the Product Image block.
	 * WooCommerce's block-template compatibility layer fires
	 * woocommerce_before_shop_loop_item after that block renders; skip the
	 * classic render for those products to avoid duplicates.
	 *
	 * @var array<int, bool>
	 */
	private $block_rendered = [];

	/**
	 * Products whose badges were anchored to their loop image.
	 *
	 * @var array<int, bool>
	 */
	private $anchored = [];

	/**
	 * Loop products whose image came out empty (Shop Loop "Featured image" off).
	 *
	 * @var array<int, bool>
	 */
	private $imageless = [];

	public function __construct() {
		WUMATE_Settings_Registry::instance()->add_provider( $this );

		// Per-product custom badge field.
		add_action( 'woocommerce_product_options_general_product_data', [ $this, 'product_field' ] );
		add_action( 'woocommerce_admin_process_product_object', [ $this, 'save_product_field' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'admin_assets' ], 20 );

		if ( is_admin() && ! wp_doing_ajax() ) {
			return;
		}

		add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_assets' ] );

		// Loop scope (used to limit the sale-flash override to product cards).
		add_filter( 'woocommerce_product_loop_start', [ $this, 'loop_open' ], 999 );
		add_filter( 'woocommerce_product_loop_end', [ $this, 'loop_close' ], 999 );

		// Rendering.
		add_filter( 'woocommerce_product_get_image', [ $this, 'anchor_to_image' ], 30, 2 );
		add_filter( 'wp_get_attachment_image', [ $this, 'anchor_to_attachment' ], 30, 2 );
		// The image was hidden afterwards (Shop Loop "Featured image" off on a
		// theme that prints the image itself): show the badges in the card.
		add_filter( 'woocommerce_product_get_image', [ $this, 'unanchor_hidden_image' ], PHP_INT_MAX, 2 );
		add_filter( 'post_thumbnail_html', [ $this, 'unanchor_hidden_image' ], PHP_INT_MAX, 2 );
		add_action( 'woocommerce_before_shop_loop_item_title', [ $this, 'render_imageless_badges' ], 11 );
		add_action( 'woocommerce_after_shop_loop_item', [ $this, 'render_loop_badges' ], 99 );
		add_action( 'shopvane_product_card_media', [ $this, 'render_loop_badges' ], 99 );
		add_filter( 'render_block_woocommerce/product-image', [ $this, 'render_block_badges' ], 10, 3 );
		// Product Image block emptied later (Shop Loop "Featured image" off): keep the badges.
		add_filter( 'render_block_woocommerce/product-image', [ $this, 'block_badges_without_image' ], PHP_INT_MAX, 3 );
		add_filter( 'woocommerce_post_class', [ $this, 'product_class' ], 10, 2 );

		// Sale override: hide WooCommerce's own sale badge on product cards.
		if ( $this->enabled( 'sale' ) ) {
			add_filter( 'woocommerce_sale_flash', [ $this, 'hide_loop_sale_flash' ], 999 );
			// Astra's modern shop cards print their own sale bubble here.
			add_filter( 'astra_addon_shop_cards_buttons_html', [ $this, 'hide_astra_sale_bubble' ], 999 );
			add_filter( 'render_block_data', [ $this, 'disable_block_sale_badge' ], 10, 1 );
			add_filter( 'render_block_woocommerce/product-sale-badge', [ $this, 'hide_block_sale_badge' ], 10, 3 );
		}
	}

	// -------------------------------------------------------------------------
	// Options
	// -------------------------------------------------------------------------

	private function enabled( string $type ): bool {
		return '1' === (string) wumate_get_option( "badges_{$type}_enable", '0' );
	}

	private function position(): string {
		$pos = (string) wumate_get_option( 'badges_position', 'top-left' );
		return in_array( $pos, [ 'top-left', 'top-right' ], true ) ? $pos : 'top-left';
	}

	// -------------------------------------------------------------------------
	// Badge rules
	// -------------------------------------------------------------------------

	/**
	 * Badges for a product, in display order.
	 *
	 * @param WC_Product $product Product.
	 * @return array[] Each: [ 'type' => string, 'text' => string, 'bg' => string ].
	 */
	public function get_badges( $product ): array {
		if ( ! $product instanceof WC_Product || ! wumate_is_module_enabled( self::MODULE_ID ) ) {
			return [];
		}

		$id = $product->get_id();
		if ( isset( $this->cache[ $id ] ) ) {
			return $this->cache[ $id ];
		}

		$badges = [];

		// Custom (per product).
		// Read through the post meta cache (filled by the product query) instead of
		// $product->get_meta(), which loads all of the product's meta with one query per product.
		$custom = trim( (string) get_post_meta( $product->get_id(), self::META_KEY, true ) );
		if ( '' !== $custom ) {
			$badges[] = [
				'type' => 'custom',
				'text' => $custom,
				'bg'   => $this->color( 'badges_custom_color' ),
			];
		}

		// Sale override.
		if ( $this->enabled( 'sale' ) && $product->is_on_sale() ) {
			$text    = (string) wumate_get_option( 'badges_sale_text', __( 'Sale!', 'wumate' ) );
			$percent = $this->sale_percent( $product );
			if ( false !== strpos( $text, '{percent}' ) ) {
				$text = $percent > 0 ? str_replace( '{percent}', (string) $percent, $text ) : __( 'Sale!', 'wumate' );
			}
			$badges[] = [
				'type' => 'sale',
				'text' => $text,
				'bg'   => $this->color( 'badges_sale_color' ),
			];
		}

		// New (recently added and/or hand-picked products).
		if ( $this->enabled( 'new' ) && $this->is_new( $product ) ) {
			$badges[] = [
				'type' => 'new',
				'text' => (string) wumate_get_option( 'badges_new_text', __( 'New', 'wumate' ) ),
				'bg'   => $this->color( 'badges_new_color' ),
			];
		}

		// Low stock (threshold).
		/**
		 * Show the Low Stock badge even when it is off in the badge settings
		 * (Stock Urgency → "Low Stock badge at the same threshold").
		 *
		 * @param bool $force Default false.
		 */
		$lowstock_on = $this->enabled( 'lowstock' ) || (bool) apply_filters( 'wumate_low_stock_badge_force', false );
		if ( $lowstock_on && $product->managing_stock() && $product->is_in_stock() ) {
			$qty       = (int) $product->get_stock_quantity();
			/**
			 * Low Stock badge threshold.
			 *
			 * @param int $threshold Badge setting (default 5).
			 */
			$threshold = max( 1, absint( apply_filters( 'wumate_low_stock_threshold', absint( wumate_get_option( 'badges_lowstock_threshold', 5 ) ) ) ) );
			if ( $qty > 0 && $qty <= $threshold ) {
				$text     = (string) wumate_get_option( 'badges_lowstock_text', __( 'Only {stock} left', 'wumate' ) );
				$badges[] = [
					'type' => 'lowstock',
					'text' => str_replace( '{stock}', (string) $qty, $text ),
					'bg'   => $this->color( 'badges_lowstock_color' ),
				];
			}
		}

		/**
		 * Filter the badges shown for a product.
		 *
		 * @param array[]    $badges  [ 'type', 'text', 'bg' ] entries.
		 * @param WC_Product $product Product.
		 */
		$badges = (array) apply_filters( 'wumate_product_badges', $badges, $product );

		$this->cache[ $id ] = $badges;
		return $badges;
	}

	/**
	 * "New" rule: mode 'age' (created within N days), 'selected' (picked
	 * products only) or 'both' (picked products, plus recently added ones).
	 */
	private function is_new( WC_Product $product ): bool {
		$mode = (string) wumate_get_option( 'badges_new_mode', 'age' );
		$mode = in_array( $mode, [ 'age', 'selected', 'both' ], true ) ? $mode : 'age';

		if ( 'age' !== $mode ) {
			static $picked = null;
			if ( null === $picked ) {
				$picked = array_flip( wumate_get_id_list_option( 'badges_new_products' ) );
			}
			if ( isset( $picked[ $product->get_id() ] ) ) {
				return true;
			}
			if ( 'selected' === $mode ) {
				return false;
			}
		}

		$days    = max( 1, absint( wumate_get_option( 'badges_new_days', 14 ) ) );
		$created = $product->get_date_created();
		return $created && ( time() - $created->getTimestamp() ) <= $days * DAY_IN_SECONDS;
	}

	/**
	 * Color setting with brand default (see fields()).
	 */
	private function color( string $key ): string {
		static $colors = null;
		if ( null === $colors ) {
			$colors = [];
			foreach ( $this->fields() as $field ) {
				if ( 'color' === $field['type'] ) {
					$colors[ $field['id'] ] = wumate_get_color_option( $field['id'], $field['default'], $field['legacy'] ?? [] );
				}
			}
		}
		return $colors[ $key ] ?? wumate_brand_colors()['purple'];
	}

	/**
	 * Largest discount percentage (variable products: across variations).
	 */
	private function sale_percent( WC_Product $product ): int {
		$max = 0.0;

		if ( $product->is_type( 'variable' ) ) {
			$prices = $product->get_variation_prices();
			foreach ( $prices['regular_price'] as $vid => $regular ) {
				$sale = $prices['sale_price'][ $vid ] ?? $regular;
				if ( (float) $regular > 0 && (float) $sale < (float) $regular ) {
					$max = max( $max, ( (float) $regular - (float) $sale ) / (float) $regular * 100 );
				}
			}
		} else {
			$regular = (float) $product->get_regular_price();
			$sale    = (float) $product->get_sale_price();
			if ( $regular > 0 && $sale > 0 && $sale < $regular ) {
				$max = ( $regular - $sale ) / $regular * 100;
			}
		}

		return (int) round( $max );
	}

	// -------------------------------------------------------------------------
	// Rendering
	// -------------------------------------------------------------------------

	/**
	 * Badge HTML for a product ('' when it has none).
	 */
	public function badges_html( $product ): string {
		$badges = $this->get_badges( $product );
		if ( ! $badges ) {
			return '';
		}

		$this->load_assets();

		$text_color = $this->color( 'badges_text_color' );
		// Text color left at its default: switch to dark text on light badge
		// colors (e.g. the orange low stock badge) so it stays readable.
		$auto_text  = strtolower( $text_color ) === strtolower( wumate_brand_colors()['white'] );
		$html       = '<div class="wumate-badges wumate-badges--' . esc_attr( $this->position() ) . '">';

		foreach ( $badges as $badge ) {
			$bg    = sanitize_hex_color( (string) ( $badge['bg'] ?? '' ) );
			$color = ( $auto_text && $bg ) ? wumate_readable_text_color( $bg, $text_color ) : $text_color;
			$style = 'color:' . $color . ';' . ( $bg ? 'background-color:' . $bg . ';' : '' );
			$html .= sprintf(
				'<span class="wumate-badge wumate-badge--%1$s" style="%2$s">%3$s</span>',
				esc_attr( sanitize_html_class( (string) ( $badge['type'] ?? 'custom' ) ) ),
				esc_attr( $style ),
				esc_html( (string) ( $badge['text'] ?? '' ) )
			);
		}

		return $html . '</div>';
	}

	public function render_loop_badges( $product = null ): void {
		if ( ! $product instanceof WC_Product ) {
			global $product;
		}
		if ( ! $product instanceof WC_Product ) {
			return;
		}
		$id = $product->get_id();
		if ( isset( $this->block_rendered[ $id ] ) || isset( $this->anchored[ $id ] ) ) {
			unset( $this->block_rendered[ $id ], $this->anchored[ $id ] );
			return; // already shown on the image
		}
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in badges_html().
		echo $this->badges_html( $product );
	}

	/**
	 * Wrap a loop product image so badges are positioned on the image.
	 */
	public function anchor_to_image( $html, $product = null ) {
		$html = (string) $html;
		if ( ! $this->in_loop || ! $product instanceof WC_Product || '' === trim( $html ) || false !== strpos( $html, 'wumate-badges' ) ) {
			return $html; // already anchored
		}

		// Image wrapped by the Hover Effects module (product with a gallery
		// image, zoom or overlay): put the badges inside that wrapper, which is
		// already positioned on the image.
		$hover = 0 === strpos( ltrim( $html ), '<span class="wumate-hover ' );
		if ( ! $hover && ( false !== strpos( $html, 'wumate-hover__img' ) || false !== strpos( $html, 'data-wumate-layer' ) ) ) {
			return $html; // the hover layer copy itself, being built
		}

		$badges = $this->badges_html( $product );
		if ( '' === $badges ) {
			return $html;
		}

		$this->anchored[ $product->get_id() ] = true;

		if ( $hover ) {
			$end = strrpos( $html, '</span>' );
			if ( false !== $end ) {
				return substr_replace( $html, $badges, $end, 0 );
			}
		}
		return '<span class="wumate-badge-anchor">' . $html . $badges . '</span>';
	}

	/**
	 * Same, for themes that print the featured image with wp_get_attachment_image().
	 */
	public function anchor_to_attachment( $html, $attachment_id = 0 ) {
		if ( ! $this->in_loop ) {
			return $html;
		}
		global $product;
		if ( ! $product instanceof WC_Product || (int) $attachment_id !== (int) $product->get_image_id() ) {
			return $html;
		}
		return $this->anchor_to_image( $html, $product );
	}

	/**
	 * A loop image that ends up empty did not carry its badges.
	 *
	 * @param string             $html
	 * @param WC_Product|int|null $product Product (woocommerce_product_get_image) or post ID (post_thumbnail_html).
	 */
	public function unanchor_hidden_image( $html, $product = null ) {
		if ( $this->in_loop && '' === trim( (string) $html ) ) {
			$id = $product instanceof WC_Product ? $product->get_id() : (int) $product;
			unset( $this->anchored[ $id ] );
			$this->imageless[ $id ] = true;
		}
		return $html;
	}

	/**
	 * Card without its image: show the badges in a row where the image was
	 * (right after the image's hook), not floating over the card's content.
	 */
	public function render_imageless_badges(): void {
		global $product;
		if ( ! $product instanceof WC_Product ) {
			return;
		}
		$id = $product->get_id();
		// Flagged by an empty image filter, or Shop Loop removed the thumbnail
		// callback itself (themes on WooCommerce's default hooks).
		$hidden = isset( $this->imageless[ $id ] )
			|| ( $this->in_loop && wumate_get_module( 'shoploop' ) && ! wumate_get_option( 'loop_show_featured_image', 1 ) );
		if ( ! $hidden || isset( $this->anchored[ $id ] ) ) {
			return;
		}
		unset( $this->imageless[ $id ] );
		$html = $this->badges_html( $product );
		if ( '' !== $html ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in badges_html().
			echo '<div class="wumate-badges-noimage">' . $html . '</div>';
			$this->anchored[ $id ] = true; // render_loop_badges() skips it
		}
	}

	/**
	 * Inject badges into the Product Image block inside product queries.
	 */
	public function render_block_badges( $content, $parsed_block = [], $block = null ) {
		if ( '' === trim( (string) $content ) || ! $this->in_query_block( $block ) ) {
			return $content;
		}

		$product_id = (int) ( $block->context['postId'] ?? 0 );
		$html       = $this->badges_html( wc_get_product( $product_id ) );
		if ( '' === $html ) {
			return $content;
		}
		$this->block_rendered[ $product_id ] = true;

		// Insert right after the block's opening wrapper tag.
		$pos = strpos( (string) $content, '>' );
		return false === $pos ? $html . $content : substr( $content, 0, $pos + 1 ) . $html . substr( $content, $pos + 1 );
	}

	/**
	 * The Product Image block was emptied after the badges were added (e.g.
	 * Shop Loop "Featured image" off): show the badges in its place.
	 */
	public function block_badges_without_image( $content, $parsed_block = [], $block = null ) {
		if ( '' !== trim( (string) $content ) || ! $this->in_query_block( $block ) ) {
			return $content;
		}
		$html = $this->badges_html( wc_get_product( (int) ( $block->context['postId'] ?? 0 ) ) );
		return '' === $html ? $content : '<div class="wumate-badges-noimage">' . $html . '</div>';
	}

	/**
	 * Add a positioning class to product cards that carry badges.
	 */
	public function product_class( $classes, $product ) {
		if ( is_product() && $product instanceof WC_Product && get_queried_object_id() === $product->get_id() ) {
			return $classes; // the main single product is not a card
		}
		if ( $this->get_badges( $product ) ) {
			$classes[] = 'wumate-has-badges';
		}
		return $classes;
	}

	// -------------------------------------------------------------------------
	// Sale override
	// -------------------------------------------------------------------------

	public function loop_open( $html ) {
		$this->in_loop        = true;
		$this->block_rendered = [];
		return $html;
	}

	public function loop_close( $html ) {
		$this->in_loop = false;
		return $html;
	}

	public function hide_loop_sale_flash( $html ) {
		return $this->in_loop ? '' : $html;
	}

	public function hide_astra_sale_bubble( $html ) {
		if ( ! $this->in_loop || ! is_string( $html ) || false === strpos( $html, 'ast-onsale-card' ) ) {
			return $html;
		}
		return (string) preg_replace( '#<span\b[^>]*\bast-onsale-card\b[^>]*>.*?</span>#s', '', $html );
	}

	public function disable_block_sale_badge( $parsed_block ) {
		if ( 'woocommerce/product-image' === ( $parsed_block['blockName'] ?? '' ) ) {
			$parsed_block['attrs']['showSaleBadge'] = false;
		}
		return $parsed_block;
	}

	public function hide_block_sale_badge( $content, $parsed_block = [], $block = null ) {
		return $this->in_query_block( $block ) ? '' : $content;
	}

	/**
	 * Whether a block renders inside a product query (Product Collection / Query Loop).
	 */
	private function in_query_block( $block ): bool {
		if ( ! $block instanceof WP_Block ) {
			return false;
		}
		$ctx = (array) $block->context;
		return ( array_key_exists( 'queryId', $ctx ) || array_key_exists( 'query', $ctx ) ) && ! empty( $ctx['postId'] );
	}

	// -------------------------------------------------------------------------
	// Assets
	// -------------------------------------------------------------------------

	public function enqueue_assets(): void {
		wp_register_style( 'wumate-badges', WUMATE_URL . 'assets/public/css/wumate-badges.css', [], WUMATE_VERSION );
		if ( wumate_is_woo_page() ) {
			wp_enqueue_style( 'wumate-badges' );
		}
	}

	/**
	 * Enqueue on demand (product shortcodes/blocks on non-WooCommerce pages).
	 */
	private function load_assets(): void {
		if ( ! wp_style_is( 'wumate-badges', 'enqueued' ) ) {
			if ( ! wp_style_is( 'wumate-badges', 'registered' ) ) {
				wp_register_style( 'wumate-badges', WUMATE_URL . 'assets/public/css/wumate-badges.css', [], WUMATE_VERSION );
			}
			wp_enqueue_style( 'wumate-badges' );
		}
	}

	public function admin_assets(): void {
		if ( wumate_is_settings_screen() ) {
			wumate_enqueue_admin_fields();
		}
	}

	// -------------------------------------------------------------------------
	// Per-product field
	// -------------------------------------------------------------------------

	public function product_field(): void {
		if ( ! function_exists( 'woocommerce_wp_text_input' ) ) {
			return;
		}
		echo '<div class="options_group">';
		woocommerce_wp_text_input(
			[
				'id'          => self::META_KEY,
				'label'       => __( 'Wumate badge', 'wumate' ),
				'placeholder' => __( 'e.g. Best seller', 'wumate' ),
				'desc_tip'    => true,
				'description' => __( 'Custom badge text shown on this product in shop loops. Leave empty for none.', 'wumate' ),
			]
		);
		echo '</div>';
	}

	public function save_product_field( $product ): void {
		// Nonce and capability are checked by WooCommerce's product save.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( ! isset( $_POST[ self::META_KEY ] ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$text = sanitize_text_field( wp_unslash( $_POST[ self::META_KEY ] ) );
		if ( '' === $text ) {
			$product->delete_meta_data( self::META_KEY );
		} else {
			$product->update_meta_data( self::META_KEY, $text );
		}
	}

	// -------------------------------------------------------------------------
	// WUMATE_Settings_Provider
	// -------------------------------------------------------------------------

	public function settings_tab(): string {
		return 'productbadges';
	}

	public function settings_tab_label(): string {
		return 'Product Badges';
	}

	public function settings_parent_tab(): string {
		return 'shop';
	}

	private function fields(): array {
		$brand = wumate_brand_colors();

		return [
			[
				'id'      => 'badges_position',
				'label'   => 'Badge Position',
				'type'    => 'select',
				'default' => 'top-left',
				'options' => [ 'top-left' => 'Top left', 'top-right' => 'Top right' ],
			],
			[ 'id' => 'badges_text_color', 'label' => 'Badge Text Color', 'type' => 'color', 'default' => $brand['white'] ],
			[
				'id'          => 'badges_custom_color',
				'label'       => 'Custom Badge Color',
				'type'        => 'color',
				'default'     => $brand['purple'],
				'legacy'      => [ '#111827' ],
				'description' => 'Custom text is set per product: Product data → General → Wumate badge.',
			],

			[ 'id' => 'badges_sale_enable', 'label' => 'Sale Badge Override', 'type' => 'toggle', 'default' => 0 ],
			[
				'id'          => 'badges_sale_text',
				'label'       => 'Sale Badge Text',
				'type'        => 'text',
				'default'     => '',
				'placeholder' => 'Sale!',
				'description' => 'Use {percent} for the discount, e.g. -{percent}%.',
				'depends_on'  => 'badges_sale_enable',
			],
			[ 'id' => 'badges_sale_color', 'label' => 'Sale Badge Color', 'type' => 'color', 'default' => $brand['pink'], 'legacy' => [ '#dc2626', '#ed6387' ], 'depends_on' => 'badges_sale_enable' ],

			[ 'id' => 'badges_new_enable', 'label' => '"New" Badge', 'type' => 'toggle', 'default' => 0 ],
			[
				'id'         => 'badges_new_mode',
				'label'      => '"New" Badge Shows On',
				'type'       => 'select',
				'default'    => 'age',
				'options'    => [
					'age'      => 'Recently added products',
					'selected' => 'Selected products only',
					'both'     => 'Selected + recently added products',
				],
				'depends_on' => 'badges_new_enable',
			],
			[
				'id'          => 'badges_new_products',
				'label'       => 'Selected Products',
				'type'        => 'products',
				'default'     => '',
				'depends_on'  => 'badges_new_mode',
				'depends_val' => 'selected,both',
			],
			[ 'id' => 'badges_new_text', 'label' => '"New" Badge Text', 'type' => 'text', 'default' => '', 'placeholder' => 'New', 'depends_on' => 'badges_new_enable' ],
			[
				'id'          => 'badges_new_days',
				'label'       => 'Recently Added = Last (days)',
				'type'        => 'number',
				'default'     => 14,
				'min'         => 1,
				'max'         => 365,
				'depends_on'  => 'badges_new_mode',
				'depends_val' => 'age,both',
			],
			[ 'id' => 'badges_new_color', 'label' => '"New" Badge Color', 'type' => 'color', 'default' => $brand['purple'], 'legacy' => [ '#2563eb' ], 'depends_on' => 'badges_new_enable' ],

			[ 'id' => 'badges_lowstock_enable', 'label' => 'Low Stock Badge', 'type' => 'toggle', 'default' => 0 ],
			[
				'id'          => 'badges_lowstock_text',
				'label'       => 'Low Stock Badge Text',
				'type'        => 'text',
				'default'     => '',
				'placeholder' => 'Only {stock} left',
				'description' => 'Use {stock} for the remaining quantity. Only stock-managed products are checked.',
				'depends_on'  => 'badges_lowstock_enable',
			],
			[ 'id' => 'badges_lowstock_threshold', 'label' => 'Low Stock Threshold', 'type' => 'number', 'default' => 5, 'min' => 1, 'max' => 9999, 'depends_on' => 'badges_lowstock_enable' ],
			[ 'id' => 'badges_lowstock_color', 'label' => 'Low Stock Badge Color', 'type' => 'color', 'default' => $brand['orange'], 'legacy' => [ '#d97706' ], 'depends_on' => 'badges_lowstock_enable' ],
		];
	}

	public function register_settings( string $option_group, string $prefix ): void {
		wumate_register_settings_fields( $option_group, $this->fields() );
	}

	public function render_settings(): void {
		wumate_render_settings_fields( $this->fields() );
	}
}

endif;
