<?php
/**
 * Free Shipping Progress Bar.
 *
 * "Spend 12.00 more to get free shipping!" with a progress bar, in the cart
 * page, the mini-cart and Wumate's side cart panel. The threshold is read
 * from the WooCommerce Free Shipping method of the shipping zone that
 * matches the customer (no separate setting). Without such a method the
 * bar is not shown.
 *
 * The amount compared is calculated the same way WooCommerce's Free Shipping
 * method does (displayed subtotal, minus discounts unless the method ignores
 * them). The bar updates without a page load (shared live cart blocks) and
 * its width animates with a CSS transition.
 *
 * @package Wumate
 * @since   1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! class_exists( 'WUMATE_Shipping_Progress_Bar' ) ) :

class WUMATE_Shipping_Progress_Bar implements WUMATE_Settings_Provider {

	const KEY = 'fsb';

	/** @var array<string, bool> Contexts already printed this request. */
	private $printed = [];

	public function __construct() {
		WUMATE_Settings_Registry::instance()->add_provider( $this );

		if ( '1' !== (string) wumate_get_option( 'fsb_enable', '0' ) ) {
			return;
		}

		wumate_cart_live_register( self::KEY, [ $this, 'bar_html' ] );

		if ( is_admin() && ! wp_doing_ajax() ) {
			return;
		}

		if ( $this->shows_in( 'cart' ) ) {
			add_action( 'woocommerce_before_cart', [ $this, 'render_cart' ], 15 );
			add_filter( 'render_block_woocommerce/cart', [ $this, 'before_cart_block' ], 20, 2 );
		}
		if ( $this->shows_in( 'minicart' ) ) {
			// Inside the mini-cart widget content, which WooCommerce refreshes itself.
			add_action( 'woocommerce_before_mini_cart', [ $this, 'render_minicart' ], 20 );
		}
		if ( $this->shows_in( 'panel' ) ) {
			add_action( 'wumate_cart_panel_before_items', [ $this, 'render_panel' ] );
		}
		if ( $this->shows_in( 'minicart' ) ) {
			// Themes that rebuild the mini-cart in their own cart fragment
			// (without woocommerce_before_mini_cart) drop the bar on every AJAX
			// cart change; the live cart script puts it back.
			add_filter( 'wumate_cart_live_minicart', [ $this, 'minicart_key' ] );
		}
		if ( $this->shows_in( 'minicart' ) || $this->shows_in( 'panel' ) ) {
			// The mini-cart / side panel can open on any page.
			add_action( 'wp_enqueue_scripts', [ $this, 'load_assets' ] );
		}
	}

	private function shows_in( string $place ): bool {
		$show = (string) wumate_get_option( 'fsb_show', 'all' );
		return 'all' === $show || $place === $show;
	}

	// -------------------------------------------------------------------------
	// Threshold
	// -------------------------------------------------------------------------

	/**
	 * Free shipping rule for the customer's zone.
	 *
	 * @return array{min: float, ignore_discounts: bool}|null
	 */
	public function free_shipping_rule(): ?array {
		if ( ! function_exists( 'WC' ) || ! WC()->cart || ! class_exists( 'WC_Shipping_Zones' ) || ! wc_shipping_enabled() ) {
			return null;
		}

		$packages = WC()->cart->get_shipping_packages();
		$package  = $packages ? reset( $packages ) : null;
		if ( ! $package ) {
			$customer = WC()->customer;
			$package  = [
				'contents'    => [],
				'destination' => [
					'country'  => $customer ? $customer->get_shipping_country() : WC()->countries->get_base_country(),
					'state'    => $customer ? $customer->get_shipping_state() : WC()->countries->get_base_state(),
					'postcode' => $customer ? $customer->get_shipping_postcode() : WC()->countries->get_base_postcode(),
					'city'     => $customer ? $customer->get_shipping_city() : '',
				],
			];
		}

		$rule = null;
		$zone = WC_Shipping_Zones::get_zone_matching_package( $package );
		foreach ( $zone->get_shipping_methods( true ) as $method ) {
			if ( ! $method instanceof WC_Shipping_Free_Shipping || ! in_array( $method->requires, [ 'min_amount', 'either', 'both' ], true ) ) {
				continue;
			}
			$min = (float) wc_format_decimal( $method->min_amount );
			if ( $min > 0 && ( null === $rule || $min < $rule['min'] ) ) {
				$rule = [ 'min' => $min, 'ignore_discounts' => 'yes' === $method->ignore_discounts ];
			}
		}

		/**
		 * Filter the free shipping threshold used by the progress bar.
		 *
		 * @param array|null $rule { min: float, ignore_discounts: bool } or null (no bar).
		 */
		return apply_filters( 'wumate_free_shipping_rule', $rule );
	}

	/**
	 * Cart amount as WooCommerce's Free Shipping method counts it.
	 */
	private function cart_amount( bool $ignore_discounts ): float {
		$cart  = WC()->cart;
		$total = (float) $cart->get_displayed_subtotal();
		if ( ! $ignore_discounts ) {
			$total -= (float) $cart->get_discount_total();
			if ( $cart->display_prices_including_tax() ) {
				$total -= (float) $cart->get_discount_tax();
			}
		}
		return round( $total, wc_get_price_decimals() );
	}

	// -------------------------------------------------------------------------
	// Output
	// -------------------------------------------------------------------------

	/**
	 * Bar markup ('' when there is nothing to show).
	 *
	 * @param string $context cart | minicart | panel.
	 */
	public function bar_html( string $context = '' ): string {
		if ( ! function_exists( 'WC' ) || ! WC()->cart || WC()->cart->is_empty() ) {
			return '';
		}
		$rule = $this->free_shipping_rule();
		if ( ! $rule ) {
			return '';
		}

		$amount  = $this->cart_amount( $rule['ignore_discounts'] );
		$left    = max( 0, $rule['min'] - $amount );
		$percent = $rule['min'] > 0 ? min( 100, max( 0, round( $amount / $rule['min'] * 100, 1 ) ) ) : 100;
		$done    = $left <= 0;

		if ( $done ) {
			$text    = (string) wumate_get_option( 'fsb_success', '' );
			$message = esc_html( '' !== trim( $text ) ? $text : __( 'You\'ve got free shipping!', 'wumate' ) );
		} else {
			$text    = (string) wumate_get_option( 'fsb_message', '' );
			$text    = '' !== trim( $text ) ? $text : __( 'Spend {amount} more to get free shipping!', 'wumate' );
			$message = str_replace(
				[ '{amount}', '{threshold}' ],
				[ '<strong class="wumate-fsb__amount">' . wc_price( $left ) . '</strong>', wc_price( $rule['min'] ) ],
				esc_html( $text )
			);
		}

		$brand = wumate_brand_colors();

		return sprintf(
			'<div class="wumate-fsb wumate-fsb--%1$s%2$s" style="%3$s"><p class="wumate-fsb__message">%4$s</p><div class="wumate-fsb__track" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="%5$s" aria-label="%6$s"><span class="wumate-fsb__fill" style="width:%5$s%%"></span></div></div>',
			esc_attr( sanitize_key( $context ) ),
			$done ? ' is-done' : '',
			esc_attr(
				'--wumate-fsb-fill:' . wumate_get_color_option( 'fsb_color', $brand['purple'] )
				. ';--wumate-fsb-done:' . wumate_get_color_option( 'fsb_done_color', '#16a34a' )
			),
			$message,
			esc_attr( (string) $percent ),
			esc_attr__( 'Progress towards free shipping', 'wumate' )
		);
	}

	/**
	 * Mini-cart / side panel pages: style plus the live cart script (so the
	 * bar can appear and update after AJAX cart changes, even when the page
	 * loaded with an empty cart).
	 */
	public function load_assets(): void {
		// Not needed where no cart can show it: pages without products and
		// an empty cart (WooCommerce's own mini-cart renders no bar then).
		$cart_has_items = function_exists( 'WC' ) && WC()->cart && ! WC()->cart->is_empty();
		if ( 'wumate_products_on_page' !== current_action() && ! $cart_has_items && ! wumate_load_shop_assets() ) {
			add_action( 'wumate_products_on_page', [ $this, 'load_assets' ] );
			return;
		}
		$this->load_style();
		if ( $this->shows_in( 'minicart' ) && function_exists( 'wumate_enqueue_cart_live' ) ) {
			wumate_enqueue_cart_live();
		}
	}

	public function minicart_key( $keys ) {
		$keys   = (array) $keys;
		$keys[] = self::KEY;
		return array_values( array_unique( $keys ) );
	}

	public function load_style(): void {
		if ( ! wp_style_is( 'wumate-fsb', 'enqueued' ) ) {
			wp_enqueue_style( 'wumate-fsb', WUMATE_URL . 'assets/public/css/wumate-fsb.css', [], WUMATE_VERSION );
		}
	}

	private function render( string $context ): string {
		$this->load_style();
		return wumate_cart_live_block( self::KEY, $context );
	}

	public function render_cart(): void {
		if ( isset( $this->printed['cart'] ) ) {
			return;
		}
		$this->printed['cart'] = true;
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in bar_html().
		echo $this->render( 'cart' );
	}

	public function before_cart_block( $content, $parsed_block = [] ) {
		if ( isset( $this->printed['cart'] ) || ! wumate_is_cart_block( $parsed_block ) ) {
			return $content;
		}
		$this->printed['cart'] = true;
		return $this->render( 'cart' ) . $content;
	}

	public function render_minicart(): void {
		// Live block (also rendered inside AJAX fragment requests): an empty
		// cart keeps a hidden wrapper so the bar can appear later.
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in bar_html().
		echo $this->render( 'minicart' );
	}

	public function render_panel(): void {
		$html = $this->bar_html( 'panel' );
		if ( '' !== $html ) {
			$this->load_style();
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in bar_html().
			echo $html;
		}
	}

	// -------------------------------------------------------------------------
	// Settings
	// -------------------------------------------------------------------------

	public function settings_tab(): string {
		return 'shippingbar';
	}

	public function settings_tab_label(): string {
		return 'Free Shipping Bar';
	}

	public function settings_parent_tab(): string {
		return 'general';
	}

	/**
	 * Free shipping minimums found in the shipping zones (for the admin note).
	 *
	 * @return string[]
	 */
	private function detected_thresholds(): array {
		if ( ! class_exists( 'WC_Shipping_Zones' ) ) {
			return [];
		}
		$zones   = WC_Shipping_Zones::get_zones();
		$zones[] = [ 'zone_id' => 0 ];
		$found   = [];
		foreach ( $zones as $z ) {
			$zone = WC_Shipping_Zones::get_zone( (int) $z['zone_id'] );
			if ( ! $zone ) {
				continue;
			}
			foreach ( $zone->get_shipping_methods( true ) as $m ) {
				if ( $m instanceof WC_Shipping_Free_Shipping && in_array( $m->requires, [ 'min_amount', 'either', 'both' ], true ) && (float) $m->min_amount > 0 ) {
					$found[] = $zone->get_zone_name() . ': ' . html_entity_decode( wp_strip_all_tags( wc_price( (float) $m->min_amount ) ), ENT_QUOTES, 'UTF-8' );
				}
			}
		}
		return $found;
	}

	private function fields(): array {
		$brand    = wumate_brand_colors();
		$detected = $this->detected_thresholds();

		return [
			[
				'id'          => 'fsb_enable',
				'label'       => 'Free Shipping Progress Bar',
				'type'        => 'toggle',
				'default'     => 0,
				'description' => $detected
					? 'Threshold from WooCommerce → Shipping (Free shipping, minimum order amount): ' . implode( ' · ', $detected )
					: 'No Free shipping method with a minimum order amount found in WooCommerce → Settings → Shipping. Add one there; the bar uses its amount.',
			],
			[ 'id' => 'fsb_message', 'label' => 'Message', 'type' => 'text', 'default' => '', 'placeholder' => 'Spend {amount} more to get free shipping!', 'description' => 'Placeholders: {amount} (still to spend), {threshold}.', 'depends_on' => 'fsb_enable' ],
			[ 'id' => 'fsb_success', 'label' => 'Message When Reached', 'type' => 'text', 'default' => '', 'placeholder' => 'You\'ve got free shipping!', 'depends_on' => 'fsb_enable' ],
			[
				'id'         => 'fsb_show',
				'label'      => 'Show In',
				'type'       => 'select',
				'default'    => 'all',
				'options'    => [ 'all' => 'All (cart, mini-cart, side panel)', 'cart' => 'Cart page', 'minicart' => 'Mini-cart', 'panel' => 'Side cart panel' ],
				'depends_on' => 'fsb_enable',
			],
			[ 'id' => 'fsb_color', 'label' => 'Bar Color', 'type' => 'color', 'default' => $brand['purple'], 'depends_on' => 'fsb_enable' ],
			[ 'id' => 'fsb_done_color', 'label' => 'Bar Color When Reached', 'type' => 'color', 'default' => '#16a34a', 'depends_on' => 'fsb_enable' ],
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
