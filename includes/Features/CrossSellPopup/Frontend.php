<?php
/**
 * Cross-Sell Popup.
 *
 * A few seconds after a product is added to the cart, a popup suggests
 * other products: the added product's WooCommerce cross-sells, a manual
 * product list, or cross-sells with the manual list as fallback. Products
 * already in the cart are skipped. Uses the shared WUMATE_Popup_Engine.
 *
 * Triggers: WooCommerce AJAX add to cart (shop/archive buttons), the
 * Product Button block, Wumate's add-to-cart shortcode and normal
 * (page-reload) add to cart on the single product page.
 *
 * The popup opens after every add to cart. "Don't show again" sets a cookie
 * that keeps it away for the chosen number of days (0 = for the rest of the
 * browser session).
 *
 * With the Side Cart Panel on, "Show suggestions in" decides:
 *  - Side cart (default): inside the panel (below the subtotal), no popup.
 *  - Popup: only the popup opens after add to cart (the panel doesn't slide
 *    in; it opens instead when there is nothing to suggest, and from the
 *    popup's "View cart").
 * Either way one surface opens, rather than the panel being replaced by the popup.
 *
 * @package Wumate
 * @since   1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! class_exists( 'WUMATE_Cross_Sell_Popup' ) ) :

class WUMATE_Cross_Sell_Popup implements WUMATE_Settings_Provider {

	const POPUP_ID = 'wumate-xsell';
	const COOKIE   = 'wumate_xsell_hide'; // renamed from wumate_xsell_dismissed (old "shown once" cookie is ignored)
	const SESSION  = 'wumate_xsell_pending';

	public function __construct() {
		WUMATE_Settings_Registry::instance()->add_provider( $this );

		add_action(
			'admin_enqueue_scripts',
			static function () {
				if ( wumate_is_settings_screen() ) {
					wumate_enqueue_admin_fields(); // product search
				}
			},
			20
		);

		if ( '1' !== (string) wumate_get_option( 'xsell_enable', '0' ) ) {
			return;
		}

		add_action( 'wc_ajax_wumate_xsell', [ $this, 'ajax_products' ] );
		// Side cart panel suggestions: the panel is also rebuilt in admin-ajax
		// requests (quantity / remove), so this is hooked before the is_admin() return.
		add_action( 'wumate_cart_panel_after_summary', [ $this, 'render_in_panel' ] );
		// Normal (non-AJAX) add to cart: remember the product for the next page.
		add_action( 'woocommerce_add_to_cart', [ $this, 'remember_added' ], 20, 2 );

		if ( is_admin() ) {
			return;
		}

		add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_assets' ], 20 );
		add_action( 'wp_footer', [ $this, 'render_popup' ], 5 ); // before footer scripts (20) run
	}

	/**
	 * Suggestions go inside the side cart panel (Add To Cart module, Side
	 * Cart Panel on) instead of a popup.
	 */
	private function in_panel(): bool {
		$on = wumate_cart_panel_active()
			&& 'popup' !== wumate_get_option( 'xsell_display', 'panel' );

		/**
		 * Filter whether cross-sell suggestions show inside the side cart
		 * panel (true) or as a popup after add to cart (false).
		 *
		 * @param bool $on
		 */
		return (bool) apply_filters( 'wumate_cross_sell_in_cart_panel', $on );
	}

	/**
	 * "You may also like" strip in the side cart panel, for the product
	 * added last (products already in the cart are skipped).
	 */
	public function render_in_panel(): void {
		if ( ! $this->in_panel() || ! WC()->cart || WC()->cart->is_empty() ) {
			return;
		}
		$lines = WC()->cart->get_cart();
		$last  = end( $lines );
		$ids   = $this->suggestions( (int) ( $last['product_id'] ?? 0 ) );

		$cards = '';
		foreach ( $ids as $id ) {
			$cards .= wumate_product_card_html( $id, 'wumate-cp-xsell__' );
		}
		if ( '' === $cards ) {
			return;
		}
		$title = (string) wumate_get_option( 'xsell_title', '' );
		$title = '' !== $title ? $title : __( 'You may also like', 'wumate' );

		printf(
			'<section class="wumate-cp-xsell" aria-label="%1$s"><h3 class="wumate-cp-xsell__title">%2$s</h3><ul class="wumate-cp-xsell__list">%3$s</ul></section>',
			esc_attr( $title ),
			esc_html( $title ),
			$cards // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built and escaped by wumate_product_card_html().
		);
	}

	private function active_here(): bool {
		if ( function_exists( 'is_checkout' ) && ( is_checkout() || is_wc_endpoint_url( 'order-received' ) ) ) {
			return false; // never interrupt checkout
		}
		return ! isset( $_COOKIE[ self::COOKIE ] );
	}

	// -------------------------------------------------------------------------
	// Products
	// -------------------------------------------------------------------------

	/**
	 * Suggested product IDs for an added product.
	 *
	 * @return int[]
	 */
	public function suggestions( int $product_id ): array {
		$source = (string) wumate_get_option( 'xsell_source', 'cross_sells' );
		$max    = max( 1, min( 12, (int) wumate_get_option( 'xsell_max', 4 ) ) );
		$manual = wumate_get_id_list_option( 'xsell_products' );

		$cross = [];
		$p     = $product_id ? wc_get_product( $product_id ) : null;
		if ( $p instanceof WC_Product ) {
			$parent = $p->is_type( 'variation' ) ? wc_get_product( $p->get_parent_id() ) : $p;
			$cross  = $parent ? array_map( 'intval', $parent->get_cross_sell_ids() ) : [];
		}

		switch ( $source ) {
			case 'manual':
				$ids = $manual;
				break;
			case 'both':
				$ids = $cross ? $cross : $manual; // cross-sells, else the manual list
				break;
			default:
				$ids = $cross;
		}

		$in_cart = [];
		if ( WC()->cart ) {
			foreach ( WC()->cart->get_cart() as $line ) {
				$in_cart[] = (int) $line['product_id'];
			}
		}

		$out = [];
		foreach ( array_unique( array_map( 'intval', $ids ) ) as $id ) {
			if ( $id === $product_id || in_array( $id, $in_cart, true ) ) {
				continue;
			}
			$sp = wc_get_product( $id );
			if ( ! $sp || 'publish' !== $sp->get_status() || ! $sp->is_visible() || ! $sp->is_purchasable() || ! $sp->is_in_stock() ) {
				continue;
			}
			$out[] = $id;
			if ( count( $out ) >= $max ) {
				break;
			}
		}

		/**
		 * Filter the cross-sell popup product IDs.
		 *
		 * @param int[] $out        Product IDs.
		 * @param int   $product_id Product just added.
		 */
		return array_map( 'intval', (array) apply_filters( 'wumate_cross_sell_popup_products', $out, $product_id ) );
	}

	/**
	 * POST ?wc-ajax=wumate_xsell  product_id → { html, count }.
	 * Read-only, depends on the visitor's own cart.
	 */
	public function ajax_products(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- read-only.
		$product_id = isset( $_POST['product_id'] ) ? absint( wp_unslash( $_POST['product_id'] ) ) : 0;
		$html       = '';
		foreach ( $this->suggestions( $product_id ) as $id ) {
			$html .= wumate_product_card_html( $id, 'wumate-xsell__' );
		}
		nocache_headers();
		wp_send_json_success( [ 'html' => $html, 'count' => substr_count( $html, 'class="wumate-xsell__item"' ) ] );
	}

	/**
	 * Remember a normal (page reload) add to cart for the next page view.
	 */
	public function remember_added( $cart_item_key, $product_id ): void {
		if ( wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ! WC()->session ) {
			return; // AJAX adds are handled in the browser
		}
		WC()->session->set( self::SESSION, (int) $product_id );
	}

	// -------------------------------------------------------------------------
	// Output
	// -------------------------------------------------------------------------

	public function enqueue_assets(): void {
		if ( ! $this->active_here() ) {
			return;
		}
		// Only where products can be added to the cart (see wumate_load_shop_assets()).
		if ( 'wumate_products_on_page' !== current_action() && ! wumate_load_shop_assets() ) {
			add_action( 'wumate_products_on_page', [ $this, 'enqueue_assets' ] );
			return;
		}
		$engine = WUMATE_Popup_Engine::instance();
		if ( ! wp_style_is( 'wumate-popup', 'registered' ) ) {
			$engine->register();
		}
		$engine->load();
		wumate_card_assets();
		wp_enqueue_style( 'wumate-xsell', WUMATE_URL . 'assets/public/css/wumate-xsell.css', [ 'wumate-popup' ], WUMATE_VERSION );
		wp_enqueue_script( 'wumate-xsell', WUMATE_URL . 'assets/public/js/wumate-xsell.js', [ 'wumate-popup' ], WUMATE_VERSION, true );

		$pending = 0;
		if ( WC()->session ) {
			$pending = (int) WC()->session->get( self::SESSION, 0 );
			if ( $pending ) {
				WC()->session->set( self::SESSION, null ); // show once
			}
		}

		wp_localize_script(
			'wumate-xsell',
			'WumateXsell',
			[
				'url'         => WC_AJAX::get_endpoint( 'wumate_xsell' ),
				'popup'       => self::POPUP_ID,
				'delay'       => max( 0, min( 60, (int) wumate_get_option( 'xsell_delay', 2 ) ) ),
				'dismissDays' => max( 0, min( 365, (int) wumate_get_option( 'xsell_dismiss_days', 7 ) ) ),
				'cookie'      => self::COOKIE,
				'pending'     => $pending,
				'inPanel'     => $this->in_panel() ? 1 : 0,
			]
		);
	}

	public function render_popup(): void {
		if ( ! wp_script_is( 'wumate-xsell', 'enqueued' ) ) {
			return;
		}
		$title = (string) wumate_get_option( 'xsell_title', '' );
		$title = '' !== $title ? $title : __( 'You may also like', 'wumate' );

		$content = sprintf(
			'<div class="wumate-xsell"><h2 class="wumate-xsell__title">%1$s</h2><ul class="wumate-xsell__grid"></ul><div class="wumate-xsell__footer"><button type="button" class="wumate-xsell__continue" data-wumate-popup-close>%2$s</button><a class="wumate-xsell__cart button" href="%3$s">%4$s</a></div><p class="wumate-xsell__hide-wrap"><button type="button" class="wumate-xsell__hide" data-wumate-xsell-hide data-wumate-popup-close>%5$s</button></p></div>',
			esc_html( $title ),
			esc_html__( 'Continue shopping', 'wumate' ),
			esc_url( wc_get_cart_url() ),
			esc_html__( 'View cart', 'wumate' ),
			esc_html__( 'Don\'t show again', 'wumate' )
		);
		WUMATE_Popup_Engine::instance()->render( self::POPUP_ID, $title, $content );
	}

	// -------------------------------------------------------------------------
	// Settings
	// -------------------------------------------------------------------------

	public function settings_tab(): string {
		return 'crosssell';
	}

	public function settings_tab_label(): string {
		return 'Cross-Sell Popup';
	}

	public function settings_parent_tab(): string {
		return 'general';
	}

	private function fields(): array {
		return [
			[ 'id' => 'xsell_enable', 'label' => 'Cross-Sell Popup', 'type' => 'toggle', 'default' => 0, 'description' => 'Suggests products after something is added to the cart. Never shown on the checkout.' ],
			[
				'id'          => 'xsell_display',
				'label'       => 'Show Suggestions In',
				'type'        => 'select',
				'default'     => 'panel',
				'options'     => [
					'panel' => 'Side cart (recommended)',
					'popup' => 'Popup',
				],
				'description' => 'Used when the Side Cart Panel is on. Side cart: a "You may also like" row inside the side cart. Popup: only the popup opens after add to cart, and its "View cart" opens the side cart. With the side cart off, it is always a popup.',
				'depends_on'  => 'xsell_enable',
			],
			[ 'id' => 'xsell_title', 'label' => 'Popup Title', 'type' => 'text', 'default' => '', 'placeholder' => 'You may also like', 'depends_on' => 'xsell_enable' ],
			[
				'id'         => 'xsell_source',
				'label'      => 'Products',
				'type'       => 'select',
				'default'    => 'cross_sells',
				'options'    => [
					'cross_sells' => 'Cross-sells of the added product (Product data → Linked Products)',
					'manual'      => 'Products chosen below',
					'both'        => 'Cross-sells, or the products below when there are none',
				],
				'depends_on' => 'xsell_enable',
			],
			[ 'id' => 'xsell_products', 'label' => 'Chosen Products', 'type' => 'products', 'default' => '', 'depends_on' => 'xsell_source', 'depends_val' => 'manual,both' ],
			[ 'id' => 'xsell_max', 'label' => 'Maximum Products', 'type' => 'number', 'default' => 4, 'min' => 1, 'max' => 12, 'depends_on' => 'xsell_enable' ],
			[ 'id' => 'xsell_delay', 'label' => 'Delay (seconds)', 'type' => 'number', 'default' => 2, 'min' => 0, 'max' => 60, 'description' => 'Time after the add to cart before the popup opens (popup only).', 'depends_on' => 'xsell_enable' ],
			[ 'id' => 'xsell_dismiss_days', 'label' => '"Don\'t Show Again" Duration (days)', 'type' => 'number', 'default' => 7, 'min' => 0, 'max' => 365, 'description' => 'The popup opens after every add to cart. When the customer clicks "Don\'t show again" it stays hidden for this many days (0 = until the browser is closed). Popup only.', 'depends_on' => 'xsell_enable' ],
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
