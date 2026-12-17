<?php
/**
 * Buy Now Button.
 *
 * Adds a "Buy Now" button next to the single product add-to-cart button.
 * With JavaScript, a click adds the product to the cart over AJAX and
 * redirects to checkout. Without JavaScript (or if the AJAX request cannot
 * be completed) the button submits the product form normally and
 * WooCommerce's own add-to-cart handler runs, then redirects to checkout.
 *
 * Variable products: a variation must be selected first (checked in the
 * browser and again on the server).
 *
 * @package Wumate
 * @since   1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! class_exists( 'WUMATE_Buy_Now' ) ) :

class WUMATE_Buy_Now extends WUMATE_Ajax_Handler implements WUMATE_Settings_Provider {

	const QUERY_FLAG = 'wumate_buy_now';

	/**
	 * Product IDs whose button has been printed this request.
	 *
	 * @var array<int, bool>
	 */
	private $printed = [];

	public function __construct() {
		WUMATE_Settings_Registry::instance()->add_provider( $this );

		$this->register_ajax();

		// WooCommerce's form handler adds $_REQUEST['add-to-cart'] to the cart on
		// every request, admin-ajax included. Keep it out of the Buy Now request
		// so the product is added once (old cached scripts still send it).
		add_action( 'wp_loaded', [ $this, 'guard_ajax_request' ], 19 );

		if ( ! $this->is_on() ) {
			return;
		}

		// Non-JS fallback: redirect WooCommerce's normal add-to-cart to checkout.
		add_filter( 'woocommerce_add_to_cart_redirect', [ $this, 'fallback_redirect' ], 99 );

		if ( is_admin() ) {
			return;
		}

		add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_assets' ] );

		if ( 'before' === $this->position() ) {
			add_action( 'woocommerce_after_add_to_cart_quantity', [ $this, 'render_button' ], 99 );
		} else {
			add_action( 'woocommerce_after_add_to_cart_button', [ $this, 'render_button' ], 5 );
		}
	}

	// -------------------------------------------------------------------------
	// Options
	// -------------------------------------------------------------------------

	private function is_on(): bool {
		return '1' === (string) wumate_get_option( 'buy_now_enable', '0' );
	}

	private function position(): string {
		$v = (string) wumate_get_option( 'buy_now_position', 'after' );
		return in_array( $v, [ 'after', 'before', 'below' ], true ) ? $v : 'after';
	}

	private function style(): string {
		$v = (string) wumate_get_option( 'buy_now_style', 'primary' );
		return in_array( $v, [ 'primary', 'secondary', 'outline' ], true ) ? $v : 'primary';
	}

	private function label(): string {
		return (string) wumate_get_option( 'buy_now_label', __( 'Buy Now', 'wumate' ) );
	}

	/**
	 * Whether a product supports Buy Now.
	 *
	 * @param WC_Product|null $product
	 */
	private function supports( $product ): bool {
		if ( ! $product instanceof WC_Product ) {
			return false;
		}
		$types = (array) apply_filters( 'wumate_buy_now_product_types', [ 'simple', 'variable' ] );
		return $product->is_type( $types ) && $product->is_purchasable() && $product->is_in_stock();
	}

	// -------------------------------------------------------------------------
	// Frontend
	// -------------------------------------------------------------------------

	public function enqueue_assets(): void {
		if ( function_exists( 'is_product' ) && is_product() ) {
			$this->load_assets();
		}
	}

	/**
	 * Enqueue style + script (idempotent).
	 */
	public function load_assets(): void {
		if ( wp_script_is( 'wumate-buy-now', 'enqueued' ) ) {
			return;
		}

		wp_enqueue_style( 'wumate-buy-now', WUMATE_URL . 'assets/public/css/wumate-buy-now.css', [], WUMATE_VERSION );
		wp_enqueue_script( 'wumate-buy-now', WUMATE_URL . 'assets/public/js/wumate-buy-now.js', [], WUMATE_VERSION, true );
		wp_localize_script(
			'wumate-buy-now',
			'WumateBuyNow',
			[
				'ajax_url' => admin_url( 'admin-ajax.php' ),
				'nonce'    => wp_create_nonce( 'wumate_buy_now' ),
				'i18n'     => [
					'choose' => __( 'Please select some product options before buying.', 'wumate' ),
					'error'  => __( 'Sorry, this product could not be added to your cart.', 'wumate' ),
				],
			]
		);
	}

	public function render_button(): void {
		global $product;

		if ( ! $this->supports( $product ) || isset( $this->printed[ $product->get_id() ] ) ) {
			return;
		}
		$this->printed[ $product->get_id() ] = true;

		// Forms outside a product page (e.g. [product_page] shortcode) load the
		// assets on demand; without the script the button still works via the
		// normal form submit.
		if ( ! did_action( 'wp_footer' ) ) {
			$this->load_assets();
		}

		$vars = sprintf(
			'--wumate-buy-now-color:%s;--wumate-buy-now-text:%s;',
			wumate_get_color_option( 'buy_now_color', wumate_brand_colors()['purple'] ),
			wumate_get_color_option( 'buy_now_text_color', wumate_brand_colors()['white'] )
		);

		// Block themes style buttons through .wp-element-button (theme.json);
		// classic themes through .button.
		$classes = 'wumate-buy-now button wumate-buy-now--' . $this->style() . ' wumate-buy-now--pos-' . $this->position();
		if ( function_exists( 'wp_is_block_theme' ) && wp_is_block_theme() ) {
			$classes .= ' wp-element-button';
		}

		printf(
			'<button type="submit" name="add-to-cart" value="%1$d" formaction="%2$s" class="%3$s" style="%5$s" data-product-id="%1$d">%6$s</button>' .
			'<div class="wumate-buy-now-notice" role="alert" hidden></div>',
			(int) $product->get_id(),
			esc_url( add_query_arg( self::QUERY_FLAG, '1', $product->get_permalink() ) ),
			esc_attr( $classes ),
			'',
			esc_attr( $vars ),
			esc_html( $this->label() )
		);
	}

	/**
	 * Non-JS fallback: after WooCommerce's own add-to-cart succeeds, go to checkout.
	 */
	public function fallback_redirect( $url ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only flag; WooCommerce handled the add-to-cart request.
		if ( empty( $_GET[ self::QUERY_FLAG ] ) ) {
			return $url;
		}
		$this->drop_success_notices();
		return wc_get_checkout_url();
	}

	// -------------------------------------------------------------------------
	// AJAX
	// -------------------------------------------------------------------------

	protected function ajax_actions(): array {
		return [
			'wumate_buy_now' => [ 'callback' => 'ajax_buy_now', 'public' => true ],
		];
	}

	/**
	 * Move add-to-cart to product_id for the Buy Now AJAX request, before
	 * WC_Form_Handler::add_to_cart_action() (wp_loaded:20) sees it.
	 */
	public function guard_ajax_request(): void {
		// phpcs:disable WordPress.Security.NonceVerification -- only renames a key; the handler verifies the nonce.
		if ( ! wp_doing_ajax() || ! isset( $_REQUEST['action'], $_REQUEST['add-to-cart'] ) || 'wumate_buy_now' !== $_REQUEST['action'] ) {
			return;
		}
		if ( empty( $_POST['product_id'] ) && isset( $_POST['add-to-cart'] ) ) {
			$_POST['product_id'] = $_POST['add-to-cart']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- sanitized with absint() when read.
		}
		unset( $_REQUEST['add-to-cart'], $_POST['add-to-cart'], $_GET['add-to-cart'] );
		// phpcs:enable
	}

	public function ajax_buy_now(): void {
		// A stale nonce (cached page) tells the browser to use the normal form
		// submit instead, which needs no nonce, like WooCommerce's own form.
		if ( ! check_ajax_referer( 'wumate_buy_now', 'nonce', false ) ) {
			wp_send_json_error( [ 'fallback' => true ], 403 );
		}

		if ( ! $this->is_on() || ! function_exists( 'WC' ) || null === WC()->cart ) {
			wp_send_json_error( [ 'fallback' => true ], 400 );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified above.
		$product_id   = absint( wp_unslash( $_POST['product_id'] ?? 0 ) );
		$variation_id = absint( wp_unslash( $_POST['variation_id'] ?? 0 ) );
		$quantity     = isset( $_POST['quantity'] ) && ! is_array( $_POST['quantity'] ) ? wc_stock_amount( absint( wp_unslash( $_POST['quantity'] ) ) ) : 1;
		$quantity     = $quantity > 0 ? $quantity : 1;

		$variation = [];
		foreach ( $_POST as $key => $value ) {
			if ( 0 === strpos( (string) $key, 'attribute_' ) && ! is_array( $value ) ) {
				$variation[ sanitize_title( wp_unslash( $key ) ) ] = sanitize_text_field( wp_unslash( $value ) );
			}
		}
		// phpcs:enable

		$product = wc_get_product( $product_id );
		if ( ! $this->supports( $product ) ) {
			$this->send_error( __( 'Sorry, this product cannot be purchased.', 'wumate' ) );
		}

		if ( $product->is_type( 'variable' ) ) {
			if ( ! $variation_id ) {
				$variation_id = (int) ( new WC_Product_Data_Store_CPT() )->find_matching_product_variation( $product, $variation );
			}
			$var = $variation_id ? wc_get_product( $variation_id ) : null;
			if ( ! $var || $var->get_parent_id() !== $product->get_id() ) {
				$this->send_error( __( 'Please select some product options before buying.', 'wumate' ) );
			}
		} else {
			$variation_id = 0;
			$variation    = [];
		}

		/** This filter is documented in woocommerce/includes/class-wc-form-handler.php */
		$passed = apply_filters( 'woocommerce_add_to_cart_validation', true, $product_id, $quantity, $variation_id, $variation );

		if ( $passed && false !== WC()->cart->add_to_cart( $product_id, $quantity, $variation_id, $variation ) ) {
			$this->drop_success_notices();
			wp_send_json_success( [ 'redirect' => wc_get_checkout_url() ] );
		}

		// Plain text for the browser (shown with textContent): strip tags,
		// decode entities, drop duplicates (WooCommerce can add one twice).
		$messages = [];
		foreach ( wc_get_notices( 'error' ) as $notice ) {
			$text = is_array( $notice ) ? ( $notice['notice'] ?? '' ) : (string) $notice;
			$text = trim( html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES, get_bloginfo( 'charset' ) ) );
			if ( '' !== $text ) {
				$messages[ $text ] = $text;
			}
		}
		wc_clear_notices();

		$this->send_error( $messages ? implode( ' ', $messages ) : __( 'Sorry, this product could not be added to your cart.', 'wumate' ) );
	}

	/**
	 * Remove the "added to your cart" notice so checkout opens clean.
	 */
	private function drop_success_notices(): void {
		if ( function_exists( 'WC' ) && WC()->session ) {
			$notices = (array) WC()->session->get( 'wc_notices', [] );
			unset( $notices['success'] );
			WC()->session->set( 'wc_notices', $notices );
		}
	}

	// -------------------------------------------------------------------------
	// WUMATE_Settings_Provider
	// -------------------------------------------------------------------------

	public function settings_tab(): string {
		return 'buynow';
	}

	public function settings_tab_label(): string {
		return 'Buy Now';
	}

	public function settings_parent_tab(): string {
		return 'single-product';
	}

	private function fields(): array {
		$brand = wumate_brand_colors();

		return [
			[ 'id' => 'buy_now_enable', 'label' => 'Buy Now Button', 'type' => 'toggle', 'default' => 0 ],
			[ 'id' => 'buy_now_label', 'label' => 'Button Label', 'type' => 'text', 'default' => '', 'placeholder' => 'Buy Now', 'depends_on' => 'buy_now_enable' ],
			[
				'id'         => 'buy_now_style',
				'label'      => 'Button Style',
				'type'       => 'select',
				'default'    => 'primary',
				'options'    => [ 'primary' => 'Primary (filled)', 'secondary' => 'Secondary (soft)', 'outline' => 'Outline' ],
				'depends_on' => 'buy_now_enable',
			],
			[
				'id'         => 'buy_now_position',
				'label'      => 'Position',
				'type'       => 'select',
				'default'    => 'after',
				'options'    => [ 'after' => 'After Add to Cart', 'before' => 'Before Add to Cart', 'below' => 'Below Add to Cart (full width)' ],
				'depends_on' => 'buy_now_enable',
			],
			[ 'id' => 'buy_now_color', 'label' => 'Button Color', 'type' => 'color', 'default' => $brand['purple'], 'depends_on' => 'buy_now_enable' ],
			[ 'id' => 'buy_now_text_color', 'label' => 'Button Text Color', 'type' => 'color', 'default' => $brand['white'], 'description' => 'Used by the Primary style.', 'depends_on' => 'buy_now_enable' ],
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
