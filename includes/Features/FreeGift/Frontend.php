<?php
/**
 * Free Gift.
 *
 * When the cart subtotal (gift excluded) reaches the minimum, the chosen
 * gift product is added to the cart at price 0, with a "Free Gift" label
 * and a fixed quantity of 1. If the subtotal drops below the minimum the
 * gift is removed again. A customer who removes the gift keeps it removed
 * until the cart drops below the minimum.
 *
 * Eligibility goes through the shared rules engine (rule: cart subtotal at
 * least the minimum), so it appears in the Rule Debugger.
 *
 * Cart page notice (live): "Spend {remaining} more to get {product} free!"
 * and, once added, a success message.
 *
 * @package Wumate
 * @since   1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! class_exists( 'WUMATE_Free_Gift' ) ) :

class WUMATE_Free_Gift implements WUMATE_Settings_Provider {

	const ITEM_KEY = 'wumate_free_gift';
	const DECLINED = 'wumate_gift_declined';
	const LIVE_KEY = 'freegift';

	/** @var bool Inside sync() (our own add/remove). */
	private $syncing = false;

	/** @var bool Cart notice printed. */
	private $printed = false;

	public function __construct() {
		WUMATE_Settings_Registry::instance()->add_provider( $this );
		add_action( 'admin_enqueue_scripts', [ $this, 'admin_assets' ], 20 );

		if ( '1' !== (string) wumate_get_option( 'free_gift_enable', '0' ) || ! $this->gift_id() ) {
			return;
		}

		add_action( 'woocommerce_before_calculate_totals', [ $this, 'sync' ], 20 );
		add_filter( 'woocommerce_get_cart_item_from_session', [ $this, 'restore_price' ], 20 );
		add_action( 'woocommerce_remove_cart_item', [ $this, 'customer_removed' ], 10, 2 );

		// Display.
		add_filter( 'woocommerce_get_item_data', [ $this, 'item_data' ], 20, 2 );
		add_filter( 'woocommerce_cart_item_price', [ $this, 'price_html' ], 20, 2 );
		add_filter( 'woocommerce_cart_item_subtotal', [ $this, 'price_html' ], 20, 2 );
		add_filter( 'woocommerce_cart_item_quantity', [ $this, 'quantity_html' ], 20, 2 );
		add_filter( 'woocommerce_store_api_product_quantity_editable', [ $this, 'quantity_editable' ], 20, 3 );
		add_action( 'woocommerce_checkout_create_order_line_item', [ $this, 'order_item_meta' ], 20, 3 );

		wumate_cart_live_register( self::LIVE_KEY, [ $this, 'notice_html' ] );
		if ( ! is_admin() ) {
			add_action( 'woocommerce_before_cart_table', [ $this, 'render_notice' ], 6 );
			add_filter( 'render_block_woocommerce/cart', [ $this, 'around_cart_block' ], 11, 2 );
			add_action( 'wp_enqueue_scripts', [ $this, 'enqueue' ] );
		}
	}

	// -------------------------------------------------------------------------
	// Settings values
	// -------------------------------------------------------------------------

	private function gift_id(): int {
		$ids = wumate_get_id_list_option( 'free_gift_product' );
		return $ids ? (int) $ids[0] : 0;
	}

	private function minimum(): float {
		return (float) wumate_get_option( 'free_gift_min', 50 );
	}

	/**
	 * The gift product when it can be given (published, purchasable, in stock,
	 * not a variable parent).
	 */
	private function gift(): ?WC_Product {
		$p = wc_get_product( $this->gift_id() );
		if ( ! $p || $p->is_type( 'variable' ) || 'publish' !== get_post_status( $p->get_parent_id() ? $p->get_parent_id() : $p->get_id() ) ) {
			return null;
		}
		return ( $p->is_purchasable() && $p->is_in_stock() && $p->has_enough_stock( 1 ) ) ? $p : null;
	}

	public static function is_gift( $line ): bool {
		return is_array( $line ) && ! empty( $line[ self::ITEM_KEY ] );
	}

	// -------------------------------------------------------------------------
	// Cart
	// -------------------------------------------------------------------------

	/**
	 * Subtotal of the paid items (as displayed, gift excluded).
	 */
	private function paid_subtotal( WC_Cart $cart ): float {
		$total = 0.0;
		foreach ( $cart->get_cart() as $line ) {
			if ( self::is_gift( $line ) || empty( $line['data'] ) ) {
				continue;
			}
			$total += (float) wc_get_price_to_display( $line['data'], [ 'qty' => (int) $line['quantity'] ] );
		}
		return $total;
	}

	private function gift_key( WC_Cart $cart ): string {
		foreach ( $cart->get_cart() as $key => $line ) {
			if ( self::is_gift( $line ) ) {
				return (string) $key;
			}
		}
		return '';
	}

	private function eligible( WC_Cart $cart ): bool {
		$min   = $this->minimum();
		$gift  = wc_get_product( $this->gift_id() );
		$rules = [ [ 'type' => 'cart_total', 'op' => 'gte', 'value' => (string) $min ] ];
		return WUMATE_Rules_Engine::check(
			'free_gift',
			__( 'Free Gift', 'wumate' ),
			$rules,
			WUMATE_Rules_Engine::context( [ 'cart_total' => $this->paid_subtotal( $cart ) ] ),
			'all',
			/* translators: %s: product name */
			sprintf( __( 'Adds %s to the cart for free', 'wumate' ), $gift ? $gift->get_name() : '#' . $this->gift_id() )
		) && ! $cart->is_empty();
	}

	/**
	 * Add / remove the gift and keep it free (woocommerce_before_calculate_totals).
	 *
	 * @param WC_Cart $cart
	 */
	public function sync( $cart ): void {
		if ( $this->syncing || ! $cart instanceof WC_Cart || ( is_admin() && ! wp_doing_ajax() ) ) {
			return;
		}
		$this->syncing = true;

		$key = $this->gift_key( $cart );

		// Only the gift left in the cart → not eligible.
		$paid_lines = 0;
		foreach ( $cart->get_cart() as $line ) {
			if ( ! self::is_gift( $line ) ) {
				++$paid_lines;
			}
		}
		$eligible = $paid_lines > 0 && $this->eligible( $cart );

		if ( $eligible && '' === $key && ! $this->declined() ) {
			$gift = $this->gift();
			if ( $gift ) {
				$parent = $gift->get_parent_id();
				$added  = $cart->add_to_cart(
					$parent ? $parent : $gift->get_id(),
					1,
					$parent ? $gift->get_id() : 0,
					$parent ? $gift->get_variation_attributes() : [],
					[ self::ITEM_KEY => 1 ]
				);
				$key = $added ? (string) $added : '';
			}
		} elseif ( ! $eligible && '' !== $key ) {
			$cart->remove_cart_item( $key );
			$key = '';
		}
		if ( ! $eligible ) {
			$this->set_declined( false );
		}

		// Free, one item.
		if ( '' !== $key && isset( $cart->cart_contents[ $key ] ) ) {
			$cart->cart_contents[ $key ]['quantity'] = 1;
			$cart->cart_contents[ $key ]['data']->set_price( 0 );
		}

		$this->syncing = false;
	}

	public function restore_price( $line ) {
		if ( self::is_gift( $line ) && isset( $line['data'] ) && $line['data'] instanceof WC_Product ) {
			$line['data']->set_price( 0 );
			$line['quantity'] = 1;
		}
		return $line;
	}

	/**
	 * The customer removed the gift: do not add it again (until the cart
	 * drops below the minimum).
	 */
	public function customer_removed( $key, $cart ): void {
		if ( ! $this->syncing && $cart instanceof WC_Cart && self::is_gift( $cart->cart_contents[ $key ] ?? null ) ) {
			$this->set_declined( true );
		}
	}

	private function declined(): bool {
		return WC()->session && WC()->session->get( self::DECLINED );
	}

	private function set_declined( bool $on ): void {
		if ( WC()->session && (bool) WC()->session->get( self::DECLINED ) !== $on ) {
			WC()->session->set( self::DECLINED, $on ? 1 : null );
		}
	}

	// -------------------------------------------------------------------------
	// Display
	// -------------------------------------------------------------------------

	public function item_data( $data, $line ) {
		if ( self::is_gift( $line ) ) {
			$data[] = [ 'key' => __( 'Offer', 'wumate' ), 'value' => __( 'Free Gift', 'wumate' ) ];
		}
		return $data;
	}

	public function price_html( $html, $line ) {
		return self::is_gift( $line ) ? '<span class="wumate-gift-free">' . esc_html__( 'Free', 'wumate' ) . '</span>' : $html;
	}

	public function quantity_html( $html, $key ) {
		$line = WC()->cart ? WC()->cart->get_cart_item( $key ) : null;
		if ( ! self::is_gift( $line ) ) {
			return $html;
		}
		return sprintf( '1 <input type="hidden" name="cart[%s][qty]" value="1" />', esc_attr( $key ) );
	}

	public function quantity_editable( $editable, $product = null, $line = null ) {
		return self::is_gift( $line ) ? false : $editable;
	}

	public function order_item_meta( $item, $key, $values ): void {
		if ( self::is_gift( $values ) && $item instanceof WC_Order_Item_Product ) {
			$item->add_meta_data( '_wumate_free_gift', '1', true );
			$item->add_meta_data( __( 'Offer', 'wumate' ), __( 'Free Gift', 'wumate' ), true );
		}
	}

	// -------------------------------------------------------------------------
	// Cart notice
	// -------------------------------------------------------------------------

	public function notice_html( string $context = '' ): string {
		if ( ! WC()->cart || WC()->cart->is_empty() ) {
			return '';
		}
		$gift = wc_get_product( $this->gift_id() );
		if ( ! $gift ) {
			return '';
		}
		$cart  = WC()->cart;
		$sub   = $this->paid_subtotal( $cart );
		$min   = $this->minimum();
		$name  = '<strong>' . esc_html( $gift->get_name() ) . '</strong>';

		if ( '' !== $this->gift_key( $cart ) ) {
			$tpl = (string) wumate_get_option( 'free_gift_success', '' );
			$tpl = '' !== $tpl ? $tpl : __( '{product} has been added to your cart as a free gift!', 'wumate' );
			return wumate_notice_html( $this->fill( $tpl, $name, 0, $min ), 'success' );
		}
		if ( $sub >= $min || '1' !== (string) wumate_get_option( 'free_gift_show_progress', '1' ) || ! $this->gift() ) {
			return ''; // declined, or nothing to say
		}
		$tpl = (string) wumate_get_option( 'free_gift_progress', '' );
		$tpl = '' !== $tpl ? $tpl : __( 'Spend {remaining} more to get {product} free!', 'wumate' );
		return wumate_notice_html( $this->fill( $tpl, $name, $min - $sub, $min ), 'info' );
	}

	private function fill( string $tpl, string $name, float $remaining, float $min ): string {
		return strtr(
			esc_html( $tpl ),
			[
				'{product}'   => $name,
				'{remaining}' => '<strong>' . wp_strip_all_tags( wc_price( max( 0, $remaining ) ) ) . '</strong>',
				'{threshold}' => wp_strip_all_tags( wc_price( $min ) ),
			]
		);
	}

	public function enqueue(): void {
		if ( function_exists( 'is_cart' ) && is_cart() ) {
			wp_enqueue_style( 'wumate-cart-notices', WUMATE_URL . 'assets/public/css/wumate-cart-notices.css', [], WUMATE_VERSION );
			wp_enqueue_style( 'wumate-offers', WUMATE_URL . 'assets/public/css/wumate-offers.css', [], WUMATE_VERSION );
		}
	}

	private function block(): string {
		if ( $this->printed ) {
			return '';
		}
		$this->printed = true;
		return wumate_cart_live_block( self::LIVE_KEY, 'cart' );
	}

	public function render_notice(): void {
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in notice_html().
		echo $this->block();
	}

	public function around_cart_block( $content, $parsed_block = [] ) {
		return wumate_is_cart_block( $parsed_block ) ? $this->block() . $content : $content;
	}

	// -------------------------------------------------------------------------
	// Settings
	// -------------------------------------------------------------------------

	public function admin_assets(): void {
		if ( wumate_is_settings_screen() ) {
			wumate_enqueue_admin_fields();
		}
	}

	public function settings_tab(): string {
		return 'freegift';
	}

	public function settings_tab_label(): string {
		return 'Free Gift';
	}

	public function settings_parent_tab(): string {
		return 'offers';
	}

	private function fields(): array {
		return [
			[ 'id' => 'free_gift_enable', 'label' => 'Free Gift', 'type' => 'toggle', 'default' => 0, 'description' => 'Adds a free product to the cart when the cart subtotal reaches the minimum, and removes it again if the subtotal drops below it.' ],
			[ 'id' => 'free_gift_product', 'label' => 'Gift Product', 'type' => 'products', 'single' => true, 'variations' => true, 'default' => '', 'description' => 'A simple product, or one specific variation of a variable product. It must be in stock.', 'depends_on' => 'free_gift_enable' ],
			[ 'id' => 'free_gift_min', 'label' => 'Minimum Cart Subtotal', 'type' => 'price', 'default' => '50', 'description' => 'Subtotal of the other items in the cart (the gift itself does not count).', 'depends_on' => 'free_gift_enable' ],
			[ 'id' => 'free_gift_show_progress', 'label' => 'Show "Spend More" Message', 'type' => 'toggle', 'default' => 1, 'description' => 'On the cart page, while the cart is below the minimum.', 'depends_on' => 'free_gift_enable' ],
			[ 'id' => 'free_gift_progress', 'label' => '"Spend More" Message', 'type' => 'text', 'default' => '', 'placeholder' => 'Spend {remaining} more to get {product} free!', 'description' => '{remaining} = amount still needed, {product} = gift name, {threshold} = minimum.', 'depends_on' => 'free_gift_show_progress' ],
			[ 'id' => 'free_gift_success', 'label' => 'Gift Added Message', 'type' => 'text', 'default' => '', 'placeholder' => '{product} has been added to your cart as a free gift!', 'description' => 'Shown on the cart page while the gift is in the cart. {product} = gift name.', 'depends_on' => 'free_gift_enable' ],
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
