<?php
/**
 * BOGO deals (Buy X Get Y).
 *
 * Each deal: "buy" products and/or categories (empty = any product), how
 * many to buy (X), what is free — more of the same products, or a
 * different product — how many (Y), and the discount on those items (100 %
 * = free). Quantity-aware:
 *  - same products: every X + Y qualifying items, the Y cheapest are free
 *    (buy 2 get 1 → 3 items = 1 free, 6 items = 2 free);
 *  - different product: every X qualifying items make Y of the free product
 *    free (it must be in the cart; the cheapest units are discounted).
 * "Repeat" off = the deal applies once per cart.
 *
 * The discount is a cart totals line (named after the deal), so it shows
 * in the classic and block cart/checkout, on the order and in emails.
 * Cart page: live "add N more to get one free" notices. Product page: the
 * deal name next to qualifying products (optional).
 *
 * Every deal evaluation is recorded for the Rule Debugger.
 *
 * Stored as JSON in wumate_bogo_rules.
 *
 * @package Wumate
 * @since   1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! class_exists( 'WUMATE_BOGO' ) ) :

class WUMATE_BOGO implements WUMATE_Settings_Provider {

	const OPTION    = 'wumate_bogo_rules';
	const LIVE_KEY  = 'bogo';
	const MAX_ITEMS = 20;

	/** @var array|null Deals computed for the current cart contents. */
	private $deals = null;

	/** @var string Cart hash the deals were computed for. */
	private $deals_hash = '';

	/** @var bool */
	private $printed = false;

	public function __construct() {
		WUMATE_Settings_Registry::instance()->add_provider( $this );
		add_filter( 'wumate_raw_setting_keys', [ $this, 'raw_keys' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'admin_assets' ], 20 );

		if ( '1' !== (string) wumate_get_option( 'bogo_enable', '0' ) || ! self::active_rules() ) {
			return;
		}

		add_action( 'woocommerce_cart_calculate_fees', [ $this, 'apply' ], 20 );
		wumate_cart_live_register( self::LIVE_KEY, [ $this, 'notice_html' ] );

		if ( ! is_admin() ) {
			add_action( 'woocommerce_before_cart_table', [ $this, 'render_notice' ], 7 );
			add_filter( 'render_block_woocommerce/cart', [ $this, 'around_cart_block' ], 12, 2 );
			add_action( 'woocommerce_before_add_to_cart_form', [ $this, 'render_promo' ], 12 );
			add_action( 'wp_enqueue_scripts', [ $this, 'enqueue' ] );
		}
	}

	// -------------------------------------------------------------------------
	// Data
	// -------------------------------------------------------------------------

	/**
	 * @param mixed $raw JSON or array (defaults to the saved option).
	 * @return array[]
	 */
	public static function items( $raw = null ): array {
		$raw   = null === $raw ? get_option( self::OPTION, '' ) : $raw;
		$items = [];
		foreach ( array_slice( wumate_decode_json_list( $raw ), 0, self::MAX_ITEMS ) as $item ) {
			$mode     = (string) ( $item['get_mode'] ?? 'same' );
			$discount = (int) ( $item['discount'] ?? 100 );
			$items[]  = [
				'id'           => wumate_sanitize_item_id( $item['id'] ?? '', 'bogo' ),
				'name'         => sanitize_text_field( (string) ( $item['name'] ?? '' ) ),
				'on'           => empty( $item['on'] ) ? 0 : 1,
				'buy_products' => implode( ',', wumate_parse_id_list( (string) ( $item['buy_products'] ?? '' ) ) ),
				'buy_cats'     => implode( ',', wumate_parse_id_list( (string) ( $item['buy_cats'] ?? '' ) ) ),
				'buy_qty'      => max( 1, min( 99, (int) ( $item['buy_qty'] ?? 2 ) ) ),
				'get_mode'     => 'different' === $mode ? 'different' : 'same',
				'get_products' => implode( ',', wumate_parse_id_list( (string) ( $item['get_products'] ?? '' ) ) ),
				'get_qty'      => max( 1, min( 99, (int) ( $item['get_qty'] ?? 1 ) ) ),
				'discount'     => $discount < 1 || $discount > 100 ? 100 : $discount,
				'repeat'       => empty( $item['repeat'] ) ? 0 : 1,
				'promo'        => empty( $item['promo'] ) ? 0 : 1,
				'notice'       => sanitize_text_field( (string) ( $item['notice'] ?? '' ) ),
			];
		}
		return $items;
	}

	private static function active_rules(): array {
		return array_values(
			array_filter(
				self::items(),
				static function ( $r ) {
					return $r['on'] && ( 'same' === $r['get_mode'] || '' !== $r['get_products'] );
				}
			)
		);
	}

	public function sanitize_option( $value ): string {
		return (string) wp_json_encode( self::items( is_string( $value ) ? $value : '' ) );
	}

	private function name( array $rule ): string {
		if ( '' !== $rule['name'] ) {
			return $rule['name'];
		}
		return 100 === $rule['discount']
			/* translators: 1: buy quantity, 2: free quantity */
			? sprintf( __( 'Buy %1$d Get %2$d Free', 'wumate' ), $rule['buy_qty'], $rule['get_qty'] )
			/* translators: 1: buy quantity, 2: quantity, 3: percent */
			: sprintf( __( 'Buy %1$d Get %2$d at %3$d%% off', 'wumate' ), $rule['buy_qty'], $rule['get_qty'], $rule['discount'] );
	}

	// -------------------------------------------------------------------------
	// Deal maths
	// -------------------------------------------------------------------------

	/**
	 * Whether a product (or its parent) is one the deal's "buy" side covers.
	 *
	 * @param WC_Product $product
	 */
	private function qualifies( array $rule, $product ): bool {
		if ( ! $product instanceof WC_Product ) {
			return false;
		}
		$ids  = wumate_parse_id_list( $rule['buy_products'] );
		$cats = wumate_parse_id_list( $rule['buy_cats'] );
		if ( ! $ids && ! $cats ) {
			return true; // any product
		}
		$parent = $product->get_parent_id();
		if ( array_intersect( $ids, array_filter( [ $product->get_id(), $parent ] ) ) ) {
			return true;
		}
		return (bool) array_intersect( $cats, WUMATE_Rules_Engine::product_cats( $parent ? $parent : $product->get_id() ) );
	}

	private function is_get_product( array $rule, $product ): bool {
		$ids = wumate_parse_id_list( $rule['get_products'] );
		return $product instanceof WC_Product && (bool) array_intersect( $ids, array_filter( [ $product->get_id(), $product->get_parent_id() ] ) );
	}

	/**
	 * Unit list [ price, tax_class ] for cart lines matching $test.
	 */
	private function units( WC_Cart $cart, callable $test ): array {
		$units = [];
		foreach ( $cart->get_cart() as $line ) {
			$p = $line['data'] ?? null;
			if ( ! $p instanceof WC_Product || class_exists( 'WUMATE_Free_Gift' ) && WUMATE_Free_Gift::is_gift( $line ) ) {
				continue;
			}
			$price = (float) $p->get_price();
			if ( $price <= 0 || ! $test( $p ) ) {
				continue;
			}
			for ( $i = 0; $i < (int) $line['quantity']; $i++ ) {
				$units[] = [ $price, (string) $p->get_tax_class() ];
			}
		}
		usort( $units, static function ( $a, $b ) {
			return $a[0] <=> $b[0];
		} );
		return $units;
	}

	/**
	 * Every active deal against the cart: discount, free units, progress.
	 *
	 * @return array[] [ rule, name, discount, free, remaining, missing_get, tax_class ]
	 */
	public function deals( WC_Cart $cart ): array {
		$hash = md5( (string) wp_json_encode( array_map( static function ( $l ) {
			return [ $l['product_id'], $l['variation_id'] ?? 0, $l['quantity'] ];
		}, $cart->get_cart() ) ) );
		if ( null !== $this->deals && $hash === $this->deals_hash ) {
			return $this->deals;
		}

		$out = [];
		foreach ( self::active_rules() as $rule ) {
			$x = $rule['buy_qty'];
			$y = $rule['get_qty'];

			if ( 'same' === $rule['get_mode'] ) {
				$units  = $this->units( $cart, function ( $p ) use ( $rule ) {
					return $this->qualifies( $rule, $p );
				} );
				$n      = count( $units );
				$groups = intdiv( $n, $x + $y );
				$groups = $rule['repeat'] ? $groups : min( 1, $groups );
				$free   = array_slice( $units, 0, $groups * $y );
				$remain = ( 0 === $groups && $n > 0 ) ? ( $x + $y - $n ) : 0;
				$checks = [
					[
						/* translators: 1: items in cart, 2: needed */
						'label' => sprintf( __( 'Qualifying items in cart: %1$d (needs %2$d)', 'wumate' ), $n, $x + $y ),
						'ok'    => $n >= $x + $y,
					],
				];
				$missing = false;
			} else {
				$buy    = $this->units( $cart, function ( $p ) use ( $rule ) {
					return $this->qualifies( $rule, $p ) && ! $this->is_get_product( $rule, $p );
				} );
				$get    = $this->units( $cart, function ( $p ) use ( $rule ) {
					return $this->is_get_product( $rule, $p );
				} );
				$n      = count( $buy );
				$sets   = intdiv( $n, $x );
				$sets   = $rule['repeat'] ? $sets : min( 1, $sets );
				$free   = array_slice( $get, 0, $sets * $y );
				$remain = ( 0 === $sets && $n > 0 ) ? ( $x - $n ) : 0;
				$missing = $sets > 0 && ! $get;
				$checks = [
					[
						/* translators: 1: items in cart, 2: needed */
						'label' => sprintf( __( 'Qualifying items in cart: %1$d (needs %2$d)', 'wumate' ), $n, $x ),
						'ok'    => $n >= $x,
					],
					[ 'label' => __( 'Free product is in the cart', 'wumate' ), 'ok' => (bool) $get ],
				];
			}

			$discount = 0.0;
			foreach ( $free as $u ) {
				$discount += $u[0] * $rule['discount'] / 100;
			}

			$name = $this->name( $rule );
			WUMATE_Rules_Engine::log(
				'bogo:' . $rule['id'],
				/* translators: %s: deal name */
				sprintf( __( 'BOGO: %s', 'wumate' ), $name ),
				$checks,
				$discount > 0,
				/* translators: %d: number of items */
				$discount > 0 ? sprintf( _n( '%d item discounted', '%d items discounted', count( $free ), 'wumate' ), count( $free ) ) : ''
			);

			$out[] = [
				'rule'        => $rule,
				'name'        => $name,
				'discount'    => round( $discount, wc_get_price_decimals() ),
				'free'        => count( $free ),
				'remaining'   => max( 0, $remain ),
				'missing_get' => $missing,
				'tax_class'   => $free ? $free[0][1] : '',
			];
		}

		$this->deals      = $out;
		$this->deals_hash = $hash;
		return $out;
	}

	/**
	 * Discount lines (woocommerce_cart_calculate_fees).
	 *
	 * @param WC_Cart $cart
	 */
	public function apply( $cart ): void {
		if ( ! $cart instanceof WC_Cart ) {
			return;
		}
		foreach ( $this->deals( $cart ) as $deal ) {
			if ( $deal['discount'] > 0 ) {
				wumate_add_cart_discount( $cart, 'wumate-bogo-' . $deal['rule']['id'], $deal['name'], $deal['discount'], $deal['tax_class'] );
			}
		}
	}

	// -------------------------------------------------------------------------
	// Notices
	// -------------------------------------------------------------------------

	private function product_names( string $csv ): string {
		$names = [];
		foreach ( wumate_parse_id_list( $csv ) as $id ) {
			$p = wc_get_product( $id );
			if ( $p ) {
				$names[] = $p->get_name();
			}
		}
		return implode( ' / ', $names );
	}

	public function notice_html( string $context = '' ): string {
		if ( ! WC()->cart || WC()->cart->is_empty() ) {
			return '';
		}
		$html = '';
		foreach ( $this->deals( WC()->cart ) as $deal ) {
			$rule = $deal['rule'];
			$free = 'different' === $rule['get_mode'] ? $this->product_names( $rule['get_products'] ) : __( 'one', 'wumate' );
			$vars = [
				'{remaining}'    => (string) $deal['remaining'],
				'{free_product}' => $free,
				'{buy}'          => (string) $rule['buy_qty'],
				'{get}'          => (string) $rule['get_qty'],
				'{name}'         => $deal['name'],
			];
			if ( $deal['discount'] > 0 ) {
				/* translators: 1: deal name, 2: amount saved */
				$msg  = sprintf( __( '%1$s applied — you save %2$s.', 'wumate' ), '<strong>' . esc_html( $deal['name'] ) . '</strong>', wp_strip_all_tags( wc_price( $deal['discount'] ) ) );
				$html .= wumate_notice_html( $msg, 'success' );
			} elseif ( $deal['missing_get'] ) {
				/* translators: 1: product name, 2: quantity */
				$msg  = sprintf( __( 'Add %1$s to your cart — you get %2$d free with this deal.', 'wumate' ), '<strong>' . esc_html( $free ) . '</strong>', $rule['get_qty'] );
				$html .= wumate_notice_html( $msg, 'info' );
			} elseif ( $deal['remaining'] > 0 ) {
				$tpl   = '' !== $rule['notice'] ? $rule['notice'] : __( '{name}: add {remaining} more to get {get} free!', 'wumate' );
				$html .= wumate_notice_html( strtr( esc_html( $tpl ), array_map( 'esc_html', $vars ) ), 'info' );
			}
		}
		return $html;
	}

	public function enqueue(): void {
		if ( ( function_exists( 'is_cart' ) && is_cart() ) || ( function_exists( 'is_product' ) && is_product() ) ) {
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

	/**
	 * Product page: the deal name for products the deal covers.
	 */
	public function render_promo(): void {
		global $product;
		if ( ! wumate_is_main_product( $product ) ) {
			return;
		}
		foreach ( self::active_rules() as $rule ) {
			if ( ! $rule['promo'] ) {
				continue;
			}
			$covered = $this->qualifies( $rule, $product ) || ( 'different' === $rule['get_mode'] && $this->is_get_product( $rule, $product ) );
			if ( $covered && ( '' !== $rule['buy_products'] || '' !== $rule['buy_cats'] ) ) {
				printf(
					'<p class="wumate-offer-tag"><span class="wumate-offer-tag__icon" aria-hidden="true">%%</span>%s</p>',
					esc_html( $this->name( $rule ) )
				);
			}
		}
	}

	// -------------------------------------------------------------------------
	// Settings
	// -------------------------------------------------------------------------

	public function raw_keys( $keys ) {
		$keys[] = self::OPTION;
		return $keys;
	}

	public function admin_assets(): void {
		if ( wumate_is_settings_screen() ) {
			wumate_enqueue_admin_fields();
			wumate_enqueue_admin_builders();
		}
	}

	public function settings_tab(): string {
		return 'bogo';
	}

	public function settings_tab_label(): string {
		return 'BOGO Deals';
	}

	public function settings_parent_tab(): string {
		return 'offers';
	}

	private function fields(): array {
		return [
			[ 'id' => 'bogo_enable', 'label' => 'BOGO Deals', 'type' => 'toggle', 'default' => 0, 'description' => 'Buy X, get Y free (or discounted). The discount is shown as its own line in the cart totals.' ],
		];
	}

	public function register_settings( string $option_group, string $prefix ): void {
		wumate_register_settings_fields( $option_group, $this->fields() );
		register_setting(
			$option_group,
			self::OPTION,
			[
				'type'              => 'string',
				'sanitize_callback' => [ $this, 'sanitize_option' ],
				'default'           => '',
			]
		);
	}

	public function render_settings(): void {
		wumate_render_settings_fields( $this->fields() );

		echo '<table class="form-table"><tbody><tr><th scope="row">' . esc_html__( 'Deals', 'wumate' ) . '</th><td>';
		echo '<div class="wooast_field" data-depends-on="wumate_bogo_enable" data-depends-val="1" style="display:none"></div>';
		echo '<p class="description">' . esc_html__( 'Same products: with "Buy 2 Get 1", every 3 qualifying items make the cheapest one free. Different product: every 2 qualifying items make 1 of the free product free (the customer adds it to the cart).', 'wumate' ) . '</p>';

		wumate_render_repeater(
			[
				'name'   => self::OPTION,
				'prefix' => 'bogo',
				'items'  => self::items(),
				'add'    => __( 'Add deal', 'wumate' ),
				'fields' => [
					[ 'key' => 'name', 'label' => __( 'Deal name (shown in the cart totals)', 'wumate' ), 'type' => 'text', 'title' => true, 'default' => '', 'description' => __( 'e.g. Buy 2 Get 1 Free', 'wumate' ) ],
					[ 'key' => 'buy_products', 'label' => __( 'Buy: these products', 'wumate' ), 'type' => 'products', 'default' => '' ],
					[ 'key' => 'buy_cats', 'label' => __( 'Buy: or products in these categories', 'wumate' ), 'type' => 'multiselect', 'default' => '', 'options' => wumate_product_cat_options(), 'placeholder' => __( 'Any category', 'wumate' ), 'description' => __( 'Leave both empty for any product.', 'wumate' ) ],
					[ 'key' => 'buy_qty', 'label' => __( 'Buy quantity (X)', 'wumate' ), 'type' => 'number', 'default' => 2, 'min' => 1, 'max' => 99 ],
					[ 'key' => 'get_mode', 'label' => __( 'Get', 'wumate' ), 'type' => 'select', 'default' => 'same', 'options' => [ 'same' => __( 'More of the same products', 'wumate' ), 'different' => __( 'A different product', 'wumate' ) ] ],
					[ 'key' => 'get_products', 'label' => __( 'Free product (for "A different product")', 'wumate' ), 'type' => 'products', 'default' => '', 'show_for' => 'get_mode=different' ],
					[ 'key' => 'get_qty', 'label' => __( 'Get quantity (Y)', 'wumate' ), 'type' => 'number', 'default' => 1, 'min' => 1, 'max' => 99 ],
					[ 'key' => 'discount', 'label' => __( 'Discount on those items (%)', 'wumate' ), 'type' => 'number', 'default' => 100, 'min' => 1, 'max' => 100, 'description' => __( '100 = free. 50 = half price.', 'wumate' ) ],
					[ 'key' => 'repeat', 'label' => __( 'Repeat (buy 4 get 2, buy 6 get 3…)', 'wumate' ), 'type' => 'checkbox', 'default' => 1 ],
					[ 'key' => 'notice', 'label' => __( 'Cart message while the deal is not reached yet', 'wumate' ), 'type' => 'text', 'default' => '', 'description' => __( 'Default: "{name}: add {remaining} more to get {get} free!" — {remaining} = items still needed, {buy}, {get}, {free_product}, {name}.', 'wumate' ) ],
					[ 'key' => 'promo', 'label' => __( 'Show the deal name on product pages it applies to', 'wumate' ), 'type' => 'checkbox', 'default' => 1 ],
					[ 'key' => 'on', 'label' => __( 'Enabled', 'wumate' ), 'type' => 'checkbox', 'default' => 1 ],
				],
			]
		);
		echo '</td></tr></tbody></table>';
	}
}

endif;
