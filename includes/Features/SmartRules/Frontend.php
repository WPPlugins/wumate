<?php
/**
 * Smart Rules (IF conditions THEN action), on the shared rules engine.
 *
 * Conditions: cart subtotal, product, product category, user role, orders
 * placed, date/time range, time of day, stock level — all or any must match.
 * Actions:
 *  - badge     a Product Badges badge on matching product cards;
 *  - urgency   a message on the product page of matching products;
 *  - notice    a message on the cart and/or checkout page (live on the cart);
 *  - discount  a percentage or fixed discount line in the cart totals;
 *  - popup     a popup (shared popup engine), once per browser session.
 *
 * Product actions (badge, urgency) evaluate "product", "category" and
 * "stock level" against the product shown; cart actions (notice, discount)
 * against the cart items (any item / lowest stock). Popups use the product
 * on product pages and the cart elsewhere.
 *
 * Every evaluation is recorded for the Rule Debugger.
 * Stored as JSON in wumate_smart_rules.
 *
 * @package Wumate
 * @since   1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! class_exists( 'WUMATE_Smart_Rules' ) ) :

class WUMATE_Smart_Rules implements WUMATE_Settings_Provider {

	const OPTION       = 'wumate_smart_rules';
	const LIVE_KEY     = 'smartrules';
	const MAX_ITEMS    = 30;
	const ACTIONS      = [ 'badge', 'urgency', 'notice', 'discount', 'popup' ];
	const POPUP_ID     = 'wumate-rule-popup';
	const POPUP_COOKIE = 'wumate_rule_popup_';

	/** @var array<string, bool> Live blocks printed. */
	private $printed = [];

	/** @var array<int, bool> Urgency printed per product. */
	private $urgency_printed = [];

	public function __construct() {
		WUMATE_Settings_Registry::instance()->add_provider( $this );
		add_filter( 'wumate_raw_setting_keys', [ $this, 'raw_keys' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'admin_assets' ], 20 );

		if ( '1' !== (string) wumate_get_option( 'smart_rules_enable', '0' ) ) {
			return;
		}
		$rules = $this->rules();
		if ( ! $rules ) {
			return;
		}
		$actions = array_unique( array_column( $rules, 'action' ) );

		if ( in_array( 'discount', $actions, true ) ) {
			add_action( 'woocommerce_cart_calculate_fees', [ $this, 'apply_discounts' ], 25 );
		}
		if ( in_array( 'notice', $actions, true ) ) {
			wumate_cart_live_register( self::LIVE_KEY, [ $this, 'notices_html' ] );
		}
		if ( is_admin() ) {
			return;
		}
		if ( in_array( 'badge', $actions, true ) ) {
			add_filter( 'wumate_product_badges', [ $this, 'badges' ], 20, 2 );
		}
		if ( in_array( 'urgency', $actions, true ) ) {
			add_action( 'woocommerce_before_add_to_cart_form', [ $this, 'render_urgency' ], 15 );
			add_action( 'woocommerce_single_product_summary', [ $this, 'render_urgency_fallback' ], 31 );
		}
		if ( in_array( 'notice', $actions, true ) ) {
			add_action( 'woocommerce_before_cart_table', [ $this, 'render_cart_notices' ], 9 );
			add_filter( 'render_block_woocommerce/cart', [ $this, 'around_cart_block' ], 14, 2 );
			add_action( 'woocommerce_before_checkout_form', [ $this, 'render_checkout_notices' ], 11 );
			add_filter( 'render_block_woocommerce/checkout', [ $this, 'around_checkout_block' ], 14, 2 );
		}
		if ( in_array( 'popup', $actions, true ) ) {
			add_action( 'wp_footer', [ $this, 'render_popup' ], 6 );
		}
		add_action( 'wp_enqueue_scripts', [ $this, 'enqueue' ] );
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
			$action  = (string) ( $item['action'] ?? 'notice' );
			$ntype   = (string) ( $item['notice_type'] ?? 'info' );
			$where   = (string) ( $item['notice_where'] ?? 'cart' );
			$items[] = [
				'id'              => wumate_sanitize_item_id( $item['id'] ?? '', 'rule' ),
				'name'            => sanitize_text_field( (string) ( $item['name'] ?? '' ) ),
				'on'              => empty( $item['on'] ) ? 0 : 1,
				'match'           => 'any' === ( $item['match'] ?? 'all' ) ? 'any' : 'all',
				'conditions'      => WUMATE_Rules_Engine::normalize( $item['conditions'] ?? [] ),
				'action'          => in_array( $action, self::ACTIONS, true ) ? $action : 'notice',
				'badge_text'      => sanitize_text_field( (string) ( $item['badge_text'] ?? '' ) ),
				'badge_color'     => sanitize_hex_color( (string) ( $item['badge_color'] ?? '' ) ) ?: '#e2401c',
				'text'            => wp_kses_post( (string) ( $item['text'] ?? '' ) ),
				'notice_type'     => in_array( $ntype, [ 'info', 'warning', 'success' ], true ) ? $ntype : 'info',
				'notice_where'    => in_array( $where, [ 'cart', 'checkout', 'both' ], true ) ? $where : 'cart',
				'discount_type'   => 'fixed' === ( $item['discount_type'] ?? 'percent' ) ? 'fixed' : 'percent',
				'discount_amount' => wumate_sanitize_price( $item['discount_amount'] ?? '' ),
				'popup_title'     => sanitize_text_field( (string) ( $item['popup_title'] ?? '' ) ),
				'urgency_color'   => sanitize_hex_color( (string) ( $item['urgency_color'] ?? '' ) ) ?: '#d63638',
			];
		}
		return $items;
	}

	/** Enabled rules. */
	private function rules( string $action = '' ): array {
		static $all = null;
		if ( null === $all ) {
			$all = array_values( array_filter( self::items(), static function ( $r ) {
				return $r['on'];
			} ) );
		}
		if ( '' === $action ) {
			return $all;
		}
		return array_values( array_filter( $all, static function ( $r ) use ( $action ) {
			return $action === $r['action'];
		} ) );
	}

	public function sanitize_option( $value ): string {
		return (string) wp_json_encode( self::items( is_string( $value ) ? $value : '' ) );
	}

	private function label( array $rule ): string {
		/* translators: %s: rule name */
		return sprintf( __( 'Smart Rule: %s', 'wumate' ), '' !== $rule['name'] ? $rule['name'] : $rule['id'] );
	}

	private function action_text( array $rule ): string {
		switch ( $rule['action'] ) {
			case 'badge':
				/* translators: %s: badge text */
				return sprintf( __( 'Shows the badge "%s"', 'wumate' ), $rule['badge_text'] );
			case 'urgency':
				return __( 'Shows an urgency message on the product page', 'wumate' );
			case 'discount':
				/* translators: %s: discount */
				return sprintf( __( 'Takes %s off the cart', 'wumate' ), 'percent' === $rule['discount_type'] ? $rule['discount_amount'] . '%' : wp_strip_all_tags( wc_price( (float) $rule['discount_amount'] ) ) );
			case 'popup':
				return __( 'Opens a popup', 'wumate' );
			default:
				return __( 'Shows a notice', 'wumate' );
		}
	}

	private function check( array $rule, array $context ): bool {
		return WUMATE_Rules_Engine::check( 'smart_rule:' . $rule['id'], $this->label( $rule ), $rule['conditions'], $context, $rule['match'], $this->action_text( $rule ) );
	}

	// -------------------------------------------------------------------------
	// Product actions
	// -------------------------------------------------------------------------

	/**
	 * Product Badges: add rule badges (wumate_product_badges).
	 */
	public function badges( $badges, $product ) {
		foreach ( $this->rules( 'badge' ) as $rule ) {
			if ( '' !== $rule['badge_text'] && $this->check( $rule, WUMATE_Rules_Engine::product_context( $product ) ) ) {
				$badges[] = [ 'type' => 'rule', 'text' => $rule['badge_text'], 'bg' => $rule['badge_color'] ];
			}
		}
		return $badges;
	}

	public function render_urgency(): void {
		global $product;
		if ( ! wumate_is_main_product( $product ) || isset( $this->urgency_printed[ $product->get_id() ] ) ) {
			return;
		}
		$this->urgency_printed[ $product->get_id() ] = true;
		$ctx = WUMATE_Rules_Engine::product_context( $product );
		foreach ( $this->rules( 'urgency' ) as $rule ) {
			if ( '' === trim( wp_strip_all_tags( $rule['text'] ) ) || ! $this->check( $rule, $ctx ) ) {
				continue;
			}
			$text = str_replace( '{stock}', null === $ctx['stock_level'] ? '' : (string) $ctx['stock_level'], $rule['text'] );
			printf(
				'<div class="wumate-rule-urgency" style="%1$s"><span class="wumate-rule-urgency__dot" aria-hidden="true"></span><span>%2$s</span></div>',
				esc_attr( '--wumate-urgency-color:' . $rule['urgency_color'] ),
				wp_kses_post( $text )
			);
		}
	}

	public function render_urgency_fallback(): void {
		global $product;
		if ( ! wumate_single_form_will_print( $product ) ) {
			$this->render_urgency();
		}
	}

	// -------------------------------------------------------------------------
	// Cart actions
	// -------------------------------------------------------------------------

	/**
	 * @param WC_Cart $cart
	 */
	public function apply_discounts( $cart ): void {
		if ( ! $cart instanceof WC_Cart || $cart->is_empty() ) {
			return;
		}
		$ctx      = WUMATE_Rules_Engine::context( [ 'cart_total' => (float) $cart->get_displayed_subtotal() ] );
		$subtotal = (float) $cart->get_subtotal() + ( wc_prices_include_tax() ? (float) $cart->get_subtotal_tax() : 0 );
		foreach ( $this->rules( 'discount' ) as $rule ) {
			$value = (float) $rule['discount_amount'];
			if ( $value <= 0 || ! $this->check( $rule, $ctx ) ) {
				continue;
			}
			$amount = 'percent' === $rule['discount_type'] ? $subtotal * min( 100, $value ) / 100 : min( $value, $subtotal );
			wumate_add_cart_discount( $cart, 'wumate-rule-' . $rule['id'], '' !== $rule['name'] ? $rule['name'] : __( 'Discount', 'wumate' ), $amount );
		}
	}

	/**
	 * Notices for 'cart' or 'checkout'.
	 */
	public function notices_html( string $context = 'cart' ): string {
		if ( ! WC()->cart || WC()->cart->is_empty() ) {
			return '';
		}
		$ctx  = WUMATE_Rules_Engine::context();
		$html = '';
		foreach ( $this->rules( 'notice' ) as $rule ) {
			if ( 'both' !== $rule['notice_where'] && $context !== $rule['notice_where'] ) {
				continue;
			}
			if ( '' !== trim( wp_strip_all_tags( $rule['text'] ) ) && $this->check( $rule, $ctx ) ) {
				$html .= wumate_notice_html( $rule['text'], $rule['notice_type'] );
			}
		}
		return $html;
	}

	private function live( string $context ): string {
		if ( isset( $this->printed[ $context ] ) ) {
			return '';
		}
		$this->printed[ $context ] = true;
		return wumate_cart_live_block( self::LIVE_KEY, $context );
	}

	public function render_cart_notices(): void {
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in notices_html().
		echo $this->live( 'cart' );
	}

	public function around_cart_block( $content, $parsed_block = [] ) {
		return wumate_is_cart_block( $parsed_block ) ? $this->live( 'cart' ) . $content : $content;
	}

	public function render_checkout_notices(): void {
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in notices_html().
		echo $this->live( 'checkout' );
	}

	public function around_checkout_block( $content, $parsed_block = [] ) {
		return ( is_array( $parsed_block ) && 'woocommerce/checkout' === ( $parsed_block['blockName'] ?? '' ) ) ? $this->live( 'checkout' ) . $content : $content;
	}

	// -------------------------------------------------------------------------
	// Popup
	// -------------------------------------------------------------------------

	public function render_popup(): void {
		if ( is_customize_preview() || ( function_exists( 'is_checkout' ) && is_checkout() ) ) {
			return;
		}
		$product = null;
		if ( function_exists( 'is_product' ) && is_product() ) {
			$product = wc_get_product( get_queried_object_id() );
		}
		$ctx = $product ? WUMATE_Rules_Engine::product_context( $product ) : WUMATE_Rules_Engine::context();

		foreach ( $this->rules( 'popup' ) as $rule ) {
			if ( isset( $_COOKIE[ self::POPUP_COOKIE . $rule['id'] ] ) || '' === trim( wp_strip_all_tags( $rule['text'] . $rule['popup_title'] ) ) ) {
				continue;
			}
			if ( ! $this->check( $rule, $ctx ) ) {
				continue;
			}
			$engine = WUMATE_Popup_Engine::instance();
			if ( ! wp_style_is( 'wumate-popup', 'registered' ) ) {
				$engine->register();
			}
			$engine->load();

			$html  = '<div class="wumate-rule-popup">';
			$html .= '' !== $rule['popup_title'] ? '<h2 class="wumate-rule-popup__title">' . esc_html( $rule['popup_title'] ) . '</h2>' : '';
			$html .= '<div class="wumate-rule-popup__text">' . wumate_rich_text( $rule['text'] ) . '</div>';
			$html .= '<p class="wumate-rule-popup__actions"><button type="button" class="button wumate-rule-popup__ok" data-wumate-popup-close>' . esc_html__( 'Got it', 'wumate' ) . '</button></p>';
			$html .= '</div>';
			WUMATE_Popup_Engine::instance()->render( self::POPUP_ID, '' !== $rule['popup_title'] ? $rule['popup_title'] : __( 'Message', 'wumate' ), $html );

			$cookie = self::POPUP_COOKIE . $rule['id'];
			wp_print_inline_script_tag(
				'( function () {
	function show() {
		var el = document.getElementById( ' . wp_json_encode( self::POPUP_ID ) . ' );
		if ( ! el || ! window.WumatePopup || document.querySelector( ".wumate-popup.is-open" ) ) { return; }
		window.WumatePopup.open( el );
		document.cookie = ' . wp_json_encode( $cookie . '=1; path=/; SameSite=Lax' ) . ';
	}
	if ( "loading" === document.readyState ) {
		document.addEventListener( "DOMContentLoaded", function () { setTimeout( show, 1200 ); } );
	} else {
		setTimeout( show, 1200 );
	}
}() );'
			);
			return; // one popup per page
		}
	}

	// -------------------------------------------------------------------------
	// Assets
	// -------------------------------------------------------------------------

	public function enqueue(): void {
		wp_enqueue_style( 'wumate-offers', WUMATE_URL . 'assets/public/css/wumate-offers.css', [], WUMATE_VERSION );
		if ( $this->rules( 'notice' ) && function_exists( 'is_cart' ) && ( is_cart() || is_checkout() ) ) {
			wp_enqueue_style( 'wumate-cart-notices', WUMATE_URL . 'assets/public/css/wumate-cart-notices.css', [], WUMATE_VERSION );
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
		return 'smartrules';
	}

	public function settings_tab_label(): string {
		return 'Smart Rules';
	}

	public function settings_parent_tab(): string {
		return 'offers';
	}

	private function fields(): array {
		return [
			[ 'id' => 'smart_rules_enable', 'label' => 'Smart Rules', 'type' => 'toggle', 'default' => 0, 'description' => 'IF the conditions match, THEN show a badge, an urgency message, a notice, a popup, or apply a discount. Use the Rule Debugger tab to see which rules match while you browse your store.' ],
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

		echo '<table class="form-table"><tbody><tr><th scope="row">' . esc_html__( 'Rules', 'wumate' ) . '</th><td>';
		echo '<div class="wooast_field" data-depends-on="wumate_smart_rules_enable" data-depends-val="1" style="display:none"></div>';
		echo '<p class="description">' . esc_html__( 'Product, category and stock conditions mean the product shown for badges and urgency messages, and any item in the cart (lowest stock) for notices and discounts.', 'wumate' ) . '</p>';

		$items = self::items();
		foreach ( $items as &$item ) {
			$item['conditions'] = (string) wp_json_encode( $item['conditions'] );
		}
		unset( $item );

		wumate_render_repeater(
			[
				'name'   => self::OPTION,
				'prefix' => 'rule',
				'items'  => $items,
				'add'    => __( 'Add rule', 'wumate' ),
				'fields' => [
					[ 'key' => 'name', 'label' => __( 'Rule name', 'wumate' ), 'type' => 'text', 'title' => true, 'default' => '', 'description' => __( 'For you; discounts also use it as the line name in the cart totals.', 'wumate' ) ],
					[ 'key' => 'match', 'label' => __( 'IF', 'wumate' ), 'type' => 'select', 'default' => 'all', 'options' => [ 'all' => __( 'All conditions match', 'wumate' ), 'any' => __( 'Any condition matches', 'wumate' ) ] ],
					[ 'key' => 'conditions', 'label' => __( 'Conditions', 'wumate' ), 'type' => 'conditions', 'default' => '[]', 'description' => __( 'No conditions = always.', 'wumate' ) ],
					[ 'key' => 'action', 'label' => __( 'THEN', 'wumate' ), 'type' => 'select', 'default' => 'notice', 'options' => [ 'badge' => __( 'Show a badge on product cards', 'wumate' ), 'urgency' => __( 'Show an urgency message on the product page', 'wumate' ), 'notice' => __( 'Show a notice on the cart / checkout', 'wumate' ), 'discount' => __( 'Apply a discount to the cart', 'wumate' ), 'popup' => __( 'Open a popup', 'wumate' ) ] ],
					[ 'key' => 'badge_text', 'label' => __( 'Badge text', 'wumate' ), 'type' => 'text', 'default' => '', 'show_for' => 'action=badge', 'description' => __( 'Needs the Product Badges module. Shown with the other badges on product cards (shop, categories, related products).', 'wumate' ) ],
					[ 'key' => 'badge_color', 'label' => __( 'Badge color (hex)', 'wumate' ), 'type' => 'text', 'default' => '#e2401c', 'show_for' => 'action=badge' ],
					[ 'key' => 'popup_title', 'label' => __( 'Popup headline', 'wumate' ), 'type' => 'text', 'default' => '', 'show_for' => 'action=popup' ],
					[ 'key' => 'text', 'label' => __( 'Message (HTML allowed)', 'wumate' ), 'type' => 'textarea', 'default' => '', 'show_for' => 'action=urgency,notice,popup', 'description' => __( 'Urgency messages: {stock} = items left.', 'wumate' ) ],
					[ 'key' => 'notice_type', 'label' => __( 'Notice style', 'wumate' ), 'type' => 'select', 'default' => 'info', 'show_for' => 'action=notice', 'options' => [ 'info' => __( 'Info (blue)', 'wumate' ), 'warning' => __( 'Warning (amber)', 'wumate' ), 'success' => __( 'Success (green)', 'wumate' ) ] ],
					[ 'key' => 'notice_where', 'label' => __( 'Show on', 'wumate' ), 'type' => 'select', 'default' => 'cart', 'show_for' => 'action=notice', 'options' => [ 'cart' => __( 'Cart page', 'wumate' ), 'checkout' => __( 'Checkout page', 'wumate' ), 'both' => __( 'Cart and checkout', 'wumate' ) ] ],
					[ 'key' => 'urgency_color', 'label' => __( 'Message color (hex)', 'wumate' ), 'type' => 'text', 'default' => '#d63638', 'show_for' => 'action=urgency' ],
					[ 'key' => 'discount_type', 'label' => __( 'Discount type', 'wumate' ), 'type' => 'select', 'default' => 'percent', 'show_for' => 'action=discount', 'options' => [ 'percent' => __( 'Percentage of the cart subtotal', 'wumate' ), 'fixed' => __( 'Fixed amount', 'wumate' ) ] ],
					[ 'key' => 'discount_amount', 'label' => __( 'Discount value', 'wumate' ), 'type' => 'text', 'default' => '', 'show_for' => 'action=discount', 'description' => __( 'e.g. 10 = 10% or 10 off.', 'wumate' ) ],
					[ 'key' => 'on', 'label' => __( 'Enabled', 'wumate' ), 'type' => 'checkbox', 'default' => 1 ],
				],
			]
		);
		echo '</td></tr></tbody></table>';
	}
}

endif;
