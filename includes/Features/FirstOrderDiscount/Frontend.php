<?php
/**
 * First Order Discount.
 *
 * A coupon (percentage or fixed amount) applied automatically for customers
 * who have not placed an order yet. The coupon is virtual — WooCommerce
 * treats the configured code as a coupon without it existing in
 * Marketing → Coupons — so it shows as a normal coupon line in the cart,
 * checkout, order and emails.
 *
 * "New customer" = no processing, completed or on-hold orders (filter
 * wumate_rules_order_statuses), checked by account and billing email
 * through the shared rules engine (order_count). Guests are checked by
 * their billing email: the discount is applied in the cart and confirmed
 * when the order is placed — if the email already has orders, the coupon is
 * removed and the customer is asked to review the new total (classic and
 * block checkout).
 *
 * A customer who removes the coupon is not given it again automatically
 * (they can type the code).
 *
 * @package Wumate
 * @since   1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! class_exists( 'WUMATE_First_Order_Discount' ) ) :

class WUMATE_First_Order_Discount implements WUMATE_Settings_Provider {

	const REMOVED  = 'wumate_first_order_removed';
	const LIVE_KEY = 'firstorder';

	/** @var bool */
	private $syncing = false;

	/** @var bool */
	private $printed = false;

	public function __construct() {
		WUMATE_Settings_Registry::instance()->add_provider( $this );

		if ( '1' !== (string) wumate_get_option( 'first_order_enable', '0' ) || '' === $this->code() || $this->amount() <= 0 ) {
			return;
		}

		add_filter( 'woocommerce_get_shop_coupon_data', [ $this, 'coupon_data' ], 10, 2 );
		add_filter( 'woocommerce_coupon_is_valid', [ $this, 'coupon_is_valid' ], 10, 2 );
		add_filter( 'woocommerce_cart_totals_coupon_label', [ $this, 'coupon_label' ], 10, 2 );
		add_filter( 'woocommerce_coupon_error', [ $this, 'coupon_error' ], 10, 3 );

		add_action( 'woocommerce_before_calculate_totals', [ $this, 'sync' ], 30 );
		add_action( 'woocommerce_removed_coupon', [ $this, 'customer_removed' ] );
		add_action( 'woocommerce_applied_coupon', [ $this, 'customer_applied' ] );

		// Final check when the order is placed.
		add_action( 'woocommerce_after_checkout_validation', [ $this, 'validate_classic' ], 20, 2 );
		add_action( 'woocommerce_checkout_validate_order_before_payment', [ $this, 'validate_block' ], 20, 2 );

		wumate_cart_live_register( self::LIVE_KEY, [ $this, 'notice_html' ] );
		if ( ! is_admin() ) {
			add_action( 'woocommerce_before_cart_table', [ $this, 'render_notice' ], 8 );
			add_filter( 'render_block_woocommerce/cart', [ $this, 'around_cart_block' ], 13, 2 );
			add_action( 'wp_enqueue_scripts', [ $this, 'enqueue' ] );
		}
	}

	// -------------------------------------------------------------------------
	// Settings values
	// -------------------------------------------------------------------------

	private function code(): string {
		return function_exists( 'wc_format_coupon_code' ) ? wc_format_coupon_code( (string) wumate_get_option( 'first_order_code', 'FIRSTORDER' ) ) : '';
	}

	private function is_ours( $code ): bool {
		return '' !== $this->code() && wc_format_coupon_code( (string) $code ) === $this->code();
	}

	private function type(): string {
		return 'fixed' === wumate_get_option( 'first_order_type', 'percent' ) ? 'fixed_cart' : 'percent';
	}

	private function amount(): float {
		$amount = (float) wumate_get_option( 'first_order_amount', 10 );
		return 'percent' === $this->type() ? min( 100, $amount ) : $amount;
	}

	private function label(): string {
		$label = (string) wumate_get_option( 'first_order_label', '' );
		return '' !== $label ? $label : __( 'First order discount', 'wumate' );
	}

	private function discount_text(): string {
		return 'percent' === $this->type()
			? wc_format_localized_decimal( (string) $this->amount() ) . '%'
			: wp_strip_all_tags( wc_price( $this->amount() ) );
	}

	// -------------------------------------------------------------------------
	// Eligibility
	// -------------------------------------------------------------------------

	/**
	 * New customer? $email: billing email to check (defaults to the
	 * customer's known email).
	 */
	public function eligible( string $email = '' ): bool {
		$rules = [ [ 'type' => 'order_count', 'op' => 'eq', 'value' => '0' ] ];
		if ( '1' !== (string) wumate_get_option( 'first_order_guests', '1' ) ) {
			$rules[] = [ 'type' => 'user_role', 'op' => 'is_not', 'value' => 'guest' ];
		}
		$overrides = '' !== $email ? [ 'billing_email' => $email ] : [];
		return WUMATE_Rules_Engine::check(
			'first_order',
			__( 'First Order Discount', 'wumate' ),
			$rules,
			WUMATE_Rules_Engine::context( $overrides ),
			'all',
			/* translators: 1: discount, 2: coupon code */
			sprintf( __( 'Applies %1$s off (coupon %2$s)', 'wumate' ), $this->discount_text(), strtoupper( $this->code() ) )
		);
	}

	// -------------------------------------------------------------------------
	// Virtual coupon
	// -------------------------------------------------------------------------

	public function coupon_data( $data, $code ) {
		if ( ! $this->is_ours( $code ) ) {
			return $data;
		}
		$min = (string) wumate_get_option( 'first_order_min', '' );
		return [
			'discount_type'  => $this->type(),
			'amount'         => $this->amount(),
			'minimum_amount' => '' !== $min && (float) $min > 0 ? $min : '',
			'individual_use' => false,
			'usage_limit'    => 0,
			'free_shipping'  => false,
			'virtual'        => true,
		];
	}

	/**
	 * @param bool      $valid
	 * @param WC_Coupon $coupon
	 * @throws Exception Shown to the customer when they type the code but are not a new customer.
	 */
	public function coupon_is_valid( $valid, $coupon ) {
		if ( ! $valid || ! $coupon instanceof WC_Coupon || ! $this->is_ours( $coupon->get_code() ) ) {
			return $valid;
		}
		if ( ! $this->eligible() && ! $this->guest_store_api_request() ) {
			throw new Exception( esc_html__( 'This discount is only for your first order.', 'wumate' ), 100 );
		}
		return true;
	}

	/**
	 * WooCommerce's generic "coupon is invalid - removed" text → say why.
	 */
	public function coupon_error( $message, $code = 0, $coupon = null ) {
		if ( $coupon instanceof WC_Coupon && $this->is_ours( $coupon->get_code() ) && WC_Coupon::E_WC_COUPON_INVALID_REMOVED === (int) $code ) {
			return esc_html( $this->reject_message() );
		}
		return $message;
	}

	public function coupon_label( $label, $coupon ) {
		return ( $coupon instanceof WC_Coupon && $this->is_ours( $coupon->get_code() ) ) ? esc_html( $this->label() ) : $label;
	}

	// -------------------------------------------------------------------------
	// Auto-apply
	// -------------------------------------------------------------------------

	/**
	 * @param WC_Cart $cart
	 */
	public function sync( $cart ): void {
		if ( $this->syncing || ! $cart instanceof WC_Cart || ( is_admin() && ! wp_doing_ajax() ) || ! wc_coupons_enabled() ) {
			return;
		}
		// While the order is being placed the checkout validation below decides
		// (with a message), so the total never changes silently.
		if ( did_action( 'woocommerce_checkout_process' ) || did_action( 'woocommerce_store_api_checkout_update_customer_from_request' ) ) {
			return;
		}
		$this->syncing = true;

		$code    = $this->code();
		$applied = in_array( $code, $cart->get_applied_coupons(), true );
		$wanted  = ! $cart->is_empty() && $this->eligible();

		if ( $wanted && ! $applied && ! $this->removed() ) {
			$cart->applied_coupons[] = $code; // silently (no "coupon applied" notice)
		} elseif ( ! $wanted && $applied && ! $this->guest_store_api_request() ) {
			$cart->applied_coupons = array_values( array_diff( $cart->applied_coupons, [ $code ] ) );
		}
		// A guest typing an email that has ordered before in the Checkout
		// block: keep the discount until Place order, where validate_block()
		// removes it with a message (as the classic checkout does), instead
		// of the total changing silently while the email is typed.

		$this->syncing = false;
	}

	/**
	 * Store API (Cart / Checkout block) request from a logged-out shopper.
	 * There the guest's email decides only when the order is placed:
	 * validate_block() then removes the discount with a message. (A coupon
	 * reported invalid earlier is dropped by the Store API without one.)
	 */
	private function guest_store_api_request(): bool {
		if ( is_user_logged_in() ) {
			return false;
		}
		if ( function_exists( 'WC' ) && method_exists( WC(), 'is_store_api_request' ) ) {
			return (bool) WC()->is_store_api_request();
		}
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		return false !== strpos( $uri, '/wc/store/' );
	}

	public function customer_removed( $code ): void {
		if ( ! $this->syncing && $this->is_ours( $code ) && WC()->session ) {
			WC()->session->set( self::REMOVED, 1 );
		}
	}

	public function customer_applied( $code ): void {
		if ( $this->is_ours( $code ) && WC()->session ) {
			WC()->session->set( self::REMOVED, null );
		}
	}

	private function removed(): bool {
		return WC()->session && WC()->session->get( self::REMOVED );
	}

	// -------------------------------------------------------------------------
	// Checkout
	// -------------------------------------------------------------------------

	private function reject_message(): string {
		return __( 'The first order discount is only for new customers, and this email address has ordered before. It has been removed — please check your order total and place the order again.', 'wumate' );
	}

	private function drop_from_cart(): void {
		if ( WC()->cart && in_array( $this->code(), WC()->cart->get_applied_coupons(), true ) ) {
			$this->syncing = true;
			WC()->cart->remove_coupon( $this->code() );
			$this->syncing = false;
			if ( WC()->session ) {
				WC()->session->set( self::REMOVED, 1 );
			}
			WC()->cart->calculate_totals();
		}
	}

	/**
	 * Classic checkout.
	 *
	 * @param array    $data
	 * @param WP_Error $errors
	 */
	public function validate_classic( $data, $errors ): void {
		if ( ! WC()->cart || ! in_array( $this->code(), WC()->cart->get_applied_coupons(), true ) ) {
			return;
		}
		if ( ! $this->eligible( (string) ( $data['billing_email'] ?? '' ) ) ) {
			$this->drop_from_cart();
			$errors->add( 'wumate_first_order', $this->reject_message() );
		}
	}

	/**
	 * Checkout block.
	 *
	 * @param WC_Order $order
	 * @param WP_Error $errors
	 */
	public function validate_block( $order, $errors ): void {
		if ( ! $order instanceof WC_Order || ! in_array( $this->code(), array_map( 'wc_format_coupon_code', $order->get_coupon_codes() ), true ) ) {
			return;
		}
		if ( ! $this->eligible( (string) $order->get_billing_email() ) ) {
			$this->drop_from_cart();
			// HTTP 409: the Store API sends the updated cart with the error, so
			// the Checkout block shows the new total next to the message.
			$exception = '\Automattic\WooCommerce\StoreApi\Exceptions\RouteException';
			if ( class_exists( $exception ) ) {
				throw new $exception( 'wumate_first_order_removed', esc_html( $this->reject_message() ), 409 );
			}
			$errors->add( 'wumate_first_order', $this->reject_message() );
		}
	}

	// -------------------------------------------------------------------------
	// Cart notice
	// -------------------------------------------------------------------------

	public function notice_html( string $context = '' ): string {
		if ( ! WC()->cart || ! in_array( $this->code(), WC()->cart->get_applied_coupons(), true ) ) {
			return '';
		}
		$tpl = (string) wumate_get_option( 'first_order_message', '' );
		$tpl = '' !== $tpl ? $tpl : __( 'Welcome! {discount} off your first order has been applied.', 'wumate' );
		return wumate_notice_html( str_replace( '{discount}', '<strong>' . esc_html( $this->discount_text() ) . '</strong>', esc_html( $tpl ) ), 'success' );
	}

	public function enqueue(): void {
		if ( function_exists( 'is_cart' ) && is_cart() ) {
			wp_enqueue_style( 'wumate-cart-notices', WUMATE_URL . 'assets/public/css/wumate-cart-notices.css', [], WUMATE_VERSION );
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

	public function settings_tab(): string {
		return 'firstorder';
	}

	public function settings_tab_label(): string {
		return 'First Order Discount';
	}

	public function settings_parent_tab(): string {
		return 'offers';
	}

	public static function sanitize_code( $value ): string {
		$code = function_exists( 'wc_format_coupon_code' ) ? wc_format_coupon_code( (string) $value ) : sanitize_text_field( (string) $value );
		return '' !== $code ? $code : 'firstorder';
	}

	private function code_note(): string {
		$note = 'The code customers see in the cart. It does not need to exist in Marketing → Coupons.';
		if ( function_exists( 'wc_get_coupon_id_by_code' ) && '' !== $this->code() && wc_get_coupon_id_by_code( $this->code() ) ) {
			$note .= ' Warning: a coupon with this code exists in Marketing → Coupons — this setting replaces it. Choose another code.';
		}
		if ( function_exists( 'wc_coupons_enabled' ) && ! wc_coupons_enabled() ) {
			$note .= ' Coupons are turned off in WooCommerce → Settings → General, so the discount is not applied.';
		}
		return $note;
	}

	private function fields(): array {
		return [
			[ 'id' => 'first_order_enable', 'label' => 'First Order Discount', 'type' => 'toggle', 'default' => 0, 'description' => 'Applies a discount automatically for customers who have not ordered before (no processing, completed or on-hold orders).' ],
			[ 'id' => 'first_order_type', 'label' => 'Discount Type', 'type' => 'select', 'default' => 'percent', 'options' => [ 'percent' => 'Percentage of the cart', 'fixed' => 'Fixed amount off the cart' ], 'depends_on' => 'first_order_enable' ],
			[ 'id' => 'first_order_amount', 'label' => 'Discount Value', 'type' => 'price', 'default' => '10', 'description' => 'e.g. 10 = 10% (percentage) or 10 off (fixed amount).', 'depends_on' => 'first_order_enable' ],
			[ 'id' => 'first_order_min', 'label' => 'Minimum Cart Subtotal', 'type' => 'price', 'default' => '', 'description' => 'Optional.', 'depends_on' => 'first_order_enable' ],
			[ 'id' => 'first_order_code', 'label' => 'Coupon Code', 'type' => 'text', 'default' => 'FIRSTORDER', 'placeholder' => 'FIRSTORDER', 'sanitize' => [ __CLASS__, 'sanitize_code' ], 'description' => $this->code_note(), 'depends_on' => 'first_order_enable' ],
			[ 'id' => 'first_order_label', 'label' => 'Label in Cart Totals', 'type' => 'text', 'default' => '', 'placeholder' => 'First order discount', 'description' => 'Classic cart and checkout. The cart and checkout blocks show the coupon code.', 'depends_on' => 'first_order_enable' ],
			[ 'id' => 'first_order_guests', 'label' => 'Guests Too', 'type' => 'toggle', 'default' => 1, 'description' => 'On: guests get it too, checked by their billing email when the order is placed. Off: only logged-in customers.', 'depends_on' => 'first_order_enable' ],
			[ 'id' => 'first_order_message', 'label' => 'Cart Message', 'type' => 'text', 'default' => '', 'placeholder' => 'Welcome! {discount} off your first order has been applied.', 'description' => 'Shown on the cart page while the discount is applied. {discount} = the discount.', 'depends_on' => 'first_order_enable' ],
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
