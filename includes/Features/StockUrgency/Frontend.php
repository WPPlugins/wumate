<?php
/**
 * Stock Urgency Messages.
 *
 * - "Only X left in stock!" when a product's stock (managed stock) is at or
 *   below the threshold. Single product: replaces WooCommerce's stock text
 *   (wc_get_stock_html, so variations update when chosen). Product cards:
 *   a line under the price.
 * - Optional: shows Product Badges' Low Stock badge at the same threshold.
 * - Optional "X people are viewing this right now" line.
 *   IMPORTANT: this number is NOT real visitor data. It is a random number
 *   between the configured minimum and maximum, generated in the browser
 *   (stable for a few minutes per product, then drifting slightly). The
 *   admin setting says so.
 *
 * @package Wumate
 * @since   1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! class_exists( 'WUMATE_Stock_Urgency' ) ) :

class WUMATE_Stock_Urgency implements WUMATE_Settings_Provider {

	/** @var array<int, bool> Viewer lines printed (single product). */
	private $viewers_printed = [];

	/** @var array<int, int> Card lines printed by the classic loop hook, not yet matched by a block. */
	private $loop_hook = [];

	public function __construct() {
		WUMATE_Settings_Registry::instance()->add_provider( $this );

		if ( '1' !== (string) wumate_get_option( 'stock_urgency_enable', '0' ) ) {
			return;
		}

		// Product Badges: Low Stock badge at the same threshold.
		if ( '1' === (string) wumate_get_option( 'stock_urgency_badge', '0' ) ) {
			add_filter( 'wumate_low_stock_badge_force', '__return_true' );
			add_filter( 'wumate_low_stock_threshold', [ $this, 'threshold' ] );
		}

		if ( is_admin() && ! wp_doing_ajax() ) {
			return;
		}

		$display = $this->display();
		if ( 'loop' !== $display ) {
			add_filter( 'woocommerce_get_stock_html', [ $this, 'stock_html' ], 20, 2 );
		}
		if ( 'single' !== $display ) {
			add_action( 'woocommerce_after_shop_loop_item_title', [ $this, 'render_loop' ], 16 );
			add_filter( 'render_block_woocommerce/product-price', [ $this, 'render_block_loop' ], 21, 3 );
		}

		if ( '1' === (string) wumate_get_option( 'stock_urgency_viewers', '0' ) && ! is_admin() ) {
			add_action( 'woocommerce_after_add_to_cart_form', [ $this, 'render_viewers' ], 20 );
			add_action( 'woocommerce_single_product_summary', [ $this, 'render_viewers_fallback' ], 32 );
		}
	}

	private function display(): string {
		$v = (string) wumate_get_option( 'stock_urgency_display', 'single' );
		return in_array( $v, [ 'single', 'loop', 'both' ], true ) ? $v : 'single';
	}

	public function threshold(): int {
		return max( 1, absint( wumate_get_option( 'stock_urgency_threshold', 5 ) ) );
	}

	private function color(): string {
		return wumate_get_color_option( 'stock_urgency_color', '#d63638' );
	}

	/**
	 * Stock left when it is low, else 0. The threshold rule (stock level at
	 * most N) goes through the shared rules engine (Rule Debugger).
	 */
	private function low_qty( $product ): int {
		if ( ! $product instanceof WC_Product || ! $product->managing_stock() || ! $product->is_in_stock() ) {
			return 0;
		}
		$qty = (int) $product->get_stock_quantity();
		if ( $qty <= 0 ) {
			return 0;
		}
		$low = WUMATE_Rules_Engine::check(
			'stock_urgency',
			__( 'Stock Urgency', 'wumate' ),
			[ [ 'type' => 'stock_level', 'op' => 'lte', 'value' => (string) $this->threshold() ] ],
			WUMATE_Rules_Engine::product_context( $product ),
			'all',
			__( 'Shows the "only X left" message', 'wumate' )
		);
		return $low ? $qty : 0;
	}

	private function message( int $qty ): string {
		$tpl = (string) wumate_get_option( 'stock_urgency_message', '' );
		$tpl = '' !== $tpl ? $tpl : __( 'Only {stock} left in stock!', 'wumate' );
		return str_replace( '{stock}', (string) $qty, $tpl );
	}

	private function load_assets(): void {
		if ( ! wp_style_is( 'wumate-stock-urgency', 'enqueued' ) ) {
			wp_enqueue_style( 'wumate-stock-urgency', WUMATE_URL . 'assets/public/css/wumate-stock-urgency.css', [], WUMATE_VERSION );
		}
	}

	private function urgency_html( int $qty, string $context, string $tag = 'p' ): string {
		$this->load_assets();
		return sprintf(
			'<%1$s class="wumate-stock-urgency wumate-stock-urgency--%2$s" style="%3$s"><span class="wumate-stock-urgency__dot" aria-hidden="true"></span>%4$s</%1$s>',
			tag_escape( $tag ),
			esc_attr( $context ),
			esc_attr( '--wumate-urgency-color:' . $this->color() ),
			esc_html( $this->message( $qty ) )
		);
	}

	// -------------------------------------------------------------------------
	// Output
	// -------------------------------------------------------------------------

	/**
	 * Single product (and selected variation): replace "3 in stock".
	 */
	public function stock_html( $html, $product = null ) {
		$qty = $this->low_qty( $product );
		if ( ! $qty ) {
			return $html;
		}
		// Keep WooCommerce's "stock in-stock" classes so themes and scripts still recognise it.
		return str_replace( 'wumate-stock-urgency ', 'stock in-stock wumate-stock-urgency ', $this->urgency_html( $qty, 'single' ) );
	}

	public function render_loop(): void {
		global $product;
		$qty = $this->low_qty( $product );
		if ( $qty && ! wumate_is_main_product( $product ) ) {
			$id                     = $product->get_id();
			$this->loop_hook[ $id ] = ( $this->loop_hook[ $id ] ?? 0 ) + 1;
			echo $this->urgency_html( $qty, 'loop' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in urgency_html().
		}
	}

	/**
	 * Block product grids (skipped when the classic card hook already ran for this card).
	 */
	public function render_block_loop( $content, $parsed_block = [], $block = null ) {
		$product = wumate_query_block_product( $block );
		$qty     = $this->low_qty( $product );
		if ( ! $qty ) {
			return $content;
		}
		if ( ! empty( $this->loop_hook[ $product->get_id() ] ) ) {
			--$this->loop_hook[ $product->get_id() ];
			return $content;
		}
		return $content . $this->urgency_html( $qty, 'loop' );
	}

	/**
	 * "X people are viewing this right now" — random number (see file header).
	 */
	public function render_viewers(): void {
		global $product;
		if ( ! wumate_is_main_product( $product ) || isset( $this->viewers_printed[ $product->get_id() ] ) ) {
			return;
		}
		$this->viewers_printed[ $product->get_id() ] = true;

		$min = max( 1, absint( wumate_get_option( 'stock_urgency_viewers_min', 3 ) ) );
		$max = max( $min, absint( wumate_get_option( 'stock_urgency_viewers_max', 20 ) ) );
		$tpl = (string) wumate_get_option( 'stock_urgency_viewers_message', '' );
		$tpl = '' !== $tpl ? $tpl : __( '{count} people are viewing this right now', 'wumate' );

		$this->load_assets();
		wp_enqueue_script( 'wumate-stock-urgency', WUMATE_URL . 'assets/public/js/wumate-stock-urgency.js', [], WUMATE_VERSION, true );

		// Filled in by the script; hidden without JavaScript.
		printf(
			'<p class="wumate-viewers" data-product="%1$d" data-min="%2$d" data-max="%3$d" data-template="%4$s" hidden><span class="wumate-viewers__icon" aria-hidden="true"><svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" focusable="false"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg></span><span class="wumate-viewers__text"></span></p>',
			(int) $product->get_id(),
			(int) $min,
			(int) $max,
			esc_attr( $tpl )
		);
	}

	public function render_viewers_fallback(): void {
		global $product;
		if ( ! wumate_single_form_will_print( $product ) ) {
			$this->render_viewers();
		}
	}

	// -------------------------------------------------------------------------
	// Settings
	// -------------------------------------------------------------------------

	public function settings_tab(): string {
		return 'stockurgency';
	}

	public function settings_tab_label(): string {
		return 'Stock Urgency';
	}

	public function settings_parent_tab(): string {
		return 'single-product';
	}

	private function fields(): array {
		return [
			[ 'id' => 'stock_urgency_enable', 'label' => 'Stock Urgency Messages', 'type' => 'toggle', 'default' => 0, 'description' => 'Shown for products that track stock (Product data → Inventory → Manage stock).' ],
			[ 'id' => 'stock_urgency_threshold', 'label' => 'Stock Threshold', 'type' => 'number', 'default' => 5, 'min' => 1, 'max' => 9999, 'description' => 'The message shows when stock is at or below this number.', 'depends_on' => 'stock_urgency_enable' ],
			[ 'id' => 'stock_urgency_message', 'label' => 'Urgency Message', 'type' => 'text', 'default' => '', 'placeholder' => 'Only {stock} left in stock!', 'description' => '{stock} = items left. On the product page it replaces WooCommerce\'s "X in stock" text.', 'depends_on' => 'stock_urgency_enable' ],
			[
				'id'         => 'stock_urgency_display',
				'label'      => 'Show On',
				'type'       => 'select',
				'default'    => 'single',
				'options'    => [ 'single' => 'Single product page', 'loop' => 'Shop / category product cards', 'both' => 'Both' ],
				'depends_on' => 'stock_urgency_enable',
			],
			[ 'id' => 'stock_urgency_color', 'label' => 'Message Color', 'type' => 'color', 'default' => '#d63638', 'depends_on' => 'stock_urgency_enable' ],
			[ 'id' => 'stock_urgency_badge', 'label' => 'Low Stock Badge', 'type' => 'toggle', 'default' => 0, 'description' => 'Also show the Product Badges "Low Stock" badge at this threshold (needs the Product Badges module; badge text and color come from the badge settings).', 'depends_on' => 'stock_urgency_enable' ],
			[ 'id' => 'stock_urgency_viewers', 'label' => '"People Viewing" Message', 'type' => 'toggle', 'default' => 0, 'description' => 'Single product page. Important: this is NOT real visitor data — it shows a random number between the minimum and maximum below.', 'depends_on' => 'stock_urgency_enable' ],
			[ 'id' => 'stock_urgency_viewers_message', 'label' => 'Viewing Message', 'type' => 'text', 'default' => '', 'placeholder' => '{count} people are viewing this right now', 'description' => '{count} = the random number.', 'depends_on' => 'stock_urgency_viewers' ],
			[ 'id' => 'stock_urgency_viewers_min', 'label' => 'Random Number: Minimum', 'type' => 'number', 'default' => 3, 'min' => 1, 'max' => 9999, 'depends_on' => 'stock_urgency_viewers' ],
			[ 'id' => 'stock_urgency_viewers_max', 'label' => 'Random Number: Maximum', 'type' => 'number', 'default' => 20, 'min' => 1, 'max' => 9999, 'depends_on' => 'stock_urgency_viewers' ],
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
