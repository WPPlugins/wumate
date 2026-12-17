<?php
/**
 * Exit Intent Popup.
 *
 * Opens the shared popup (WUMATE_Popup_Engine) when a visitor looks like
 * they are leaving:
 *  - desktop: the mouse leaves through the top of the window (toward the
 *    tabs / address bar);
 *  - touch screens: a fast scroll back up after scrolling down the page.
 * Content: headline, message (HTML), optional image and an optional coupon
 * code with a copy button. Shown once, then hidden for N days (cookie).
 *
 * @package Wumate
 * @since   1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! class_exists( 'WUMATE_Exit_Intent' ) ) :

class WUMATE_Exit_Intent implements WUMATE_Settings_Provider {

	const POPUP_ID = 'wumate-exit';
	const COOKIE   = 'wumate_exit_seen';

	public function __construct() {
		WUMATE_Settings_Registry::instance()->add_provider( $this );

		add_action(
			'admin_enqueue_scripts',
			static function () {
				if ( wumate_is_settings_screen() ) {
					wumate_enqueue_admin_fields(); // image picker
					wumate_enqueue_admin_builders(); // image field styles
				}
			},
			20
		);

		if ( is_admin() || '1' !== (string) wumate_get_option( 'exit_enable', '0' ) ) {
			return;
		}

		add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_assets' ], 20 );
		add_action( 'wp_footer', [ $this, 'render_popup' ], 5 ); // before footer scripts run
	}

	private function active_here(): bool {
		if ( isset( $_COOKIE[ self::COOKIE ] ) || is_customize_preview() ) {
			return false;
		}
		if ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'order-received' ) ) {
			return false; // the order is placed
		}
		$pages = (string) wumate_get_option( 'exit_pages', 'no_checkout' );
		if ( 'shop' === $pages ) {
			return function_exists( 'is_woocommerce' ) && ( is_woocommerce() || is_cart() );
		}
		if ( 'no_checkout' === $pages ) {
			return ! ( function_exists( 'is_checkout' ) && is_checkout() );
		}
		return true;
	}

	private function coupon(): string {
		if ( '1' !== (string) wumate_get_option( 'exit_coupon_enable', '0' ) ) {
			return '';
		}
		return wc_format_coupon_code( (string) wumate_get_option( 'exit_coupon', '' ) );
	}

	public function enqueue_assets(): void {
		if ( ! $this->active_here() ) {
			return;
		}
		$engine = WUMATE_Popup_Engine::instance();
		if ( ! wp_style_is( 'wumate-popup', 'registered' ) ) {
			$engine->register();
		}
		$engine->load();
		wp_enqueue_style( 'wumate-exit', WUMATE_URL . 'assets/public/css/wumate-exit.css', [ 'wumate-popup' ], WUMATE_VERSION );
		wp_enqueue_script( 'wumate-exit', WUMATE_URL . 'assets/public/js/wumate-exit.js', [ 'wumate-popup' ], WUMATE_VERSION, true );
		wp_localize_script(
			'wumate-exit',
			'WumateExit',
			[
				'popup'  => self::POPUP_ID,
				'cookie' => self::COOKIE,
				'days'   => max( 0, min( 365, (int) wumate_get_option( 'exit_cookie_days', 7 ) ) ),
				'delay'  => max( 0, min( 120, (int) wumate_get_option( 'exit_delay', 5 ) ) ),
				'mobile' => '1' === (string) wumate_get_option( 'exit_mobile', '1' ) ? 1 : 0,
				'copied' => __( 'Copied!', 'wumate' ),
			]
		);
	}

	public function render_popup(): void {
		if ( ! wp_script_is( 'wumate-exit', 'enqueued' ) ) {
			return;
		}
		$headline = (string) wumate_get_option( 'exit_headline', '' );
		$headline = '' !== $headline ? $headline : __( 'Wait! Before you go…', 'wumate' );
		$message  = (string) get_option( 'wumate_exit_message', '' );
		$image_id = absint( wumate_get_option( 'exit_image', 0 ) );
		// Empty when the ID is not an image (deleted, or settings imported from another store).
		$image    = $image_id ? wp_get_attachment_image( $image_id, 'medium_large', false, [ 'class' => 'wumate-exit__image', 'alt' => '' ] ) : '';
		$coupon   = $this->coupon();
		$color    = wumate_get_color_option( 'exit_color', wumate_brand_colors()['purple'] );

		$html = '<div class="wumate-exit' . ( '' !== $image ? ' wumate-exit--has-image' : '' ) . '" style="' . esc_attr( '--wumate-exit-accent:' . $color ) . '">';
		if ( '' !== $image ) {
			$html .= '<div class="wumate-exit__media">' . $image . '</div>';
		}
		$html .= '<div class="wumate-exit__body">';
		$html .= '<h2 class="wumate-exit__title">' . esc_html( $headline ) . '</h2>';
		if ( '' !== trim( $message ) ) {
			$html .= '<div class="wumate-exit__message">' . wpautop( wp_kses_post( $message ) ) . '</div>';
		}
		if ( '' !== $coupon ) {
			$html .= sprintf(
				'<div class="wumate-exit__coupon"><span class="wumate-exit__coupon-label">%1$s</span><span class="wumate-exit__coupon-row"><code class="wumate-exit__code">%2$s</code><button type="button" class="wumate-exit__copy" data-code="%3$s">%4$s</button></span></div>',
				esc_html__( 'Use code at checkout:', 'wumate' ),
				esc_html( strtoupper( $coupon ) ),
				esc_attr( strtoupper( $coupon ) ),
				esc_html__( 'Copy', 'wumate' )
			);
		}
		$html .= sprintf(
			'<p class="wumate-exit__actions"><a class="wumate-exit__cta button" href="%1$s" data-wumate-popup-close>%2$s</a><button type="button" class="wumate-exit__dismiss" data-wumate-popup-close>%3$s</button></p>',
			esc_url( wc_get_page_permalink( 'shop' ) ),
			esc_html( (string) wumate_get_option( 'exit_button', '' ) ?: __( 'Continue shopping', 'wumate' ) ),
			esc_html__( 'No thanks', 'wumate' )
		);
		$html .= '</div></div>';

		WUMATE_Popup_Engine::instance()->render( self::POPUP_ID, $headline, $html );
	}

	// -------------------------------------------------------------------------
	// Settings
	// -------------------------------------------------------------------------

	public function settings_tab(): string {
		return 'exitintent';
	}

	public function settings_tab_label(): string {
		return 'Exit Intent Popup';
	}

	public function settings_parent_tab(): string {
		return 'general';
	}

	public static function sanitize_coupon( $value ): string {
		return function_exists( 'wc_format_coupon_code' ) ? wc_format_coupon_code( (string) $value ) : sanitize_text_field( (string) $value );
	}

	private function coupon_note(): string {
		$code = (string) get_option( 'wumate_exit_coupon', '' );
		if ( '' === $code || ! function_exists( 'wc_get_coupon_id_by_code' ) ) {
			return 'Create the coupon first in Marketing → Coupons, then enter its code here.';
		}
		return wc_get_coupon_id_by_code( $code )
			? 'Coupon found in WooCommerce. Its rules (amount, expiry, usage limits) apply as usual.'
			: 'Warning: no WooCommerce coupon with this code exists yet. Create it in Marketing → Coupons.';
	}

	private function fields(): array {
		return [
			[ 'id' => 'exit_enable', 'label' => 'Exit Intent Popup', 'type' => 'toggle', 'default' => 0, 'description' => 'Desktop: opens when the mouse leaves toward the browser tabs. Phones/tablets: opens on a fast scroll back up.' ],
			[ 'id' => 'exit_headline', 'label' => 'Headline', 'type' => 'text', 'default' => '', 'placeholder' => 'Wait! Before you go…', 'depends_on' => 'exit_enable' ],
			[ 'id' => 'exit_message', 'label' => 'Message', 'type' => 'textarea', 'default' => '', 'rows' => 4, 'placeholder' => 'Here is 10% off your first order.', 'description' => 'Line breaks, links and bold text are allowed.', 'depends_on' => 'exit_enable' ],
			[ 'id' => 'exit_image', 'label' => 'Image', 'type' => 'image', 'default' => '', 'description' => 'Optional. Shown beside the text (above it on phones).', 'depends_on' => 'exit_enable' ],
			[ 'id' => 'exit_coupon_enable', 'label' => 'Show a Coupon Code', 'type' => 'toggle', 'default' => 0, 'depends_on' => 'exit_enable' ],
			[ 'id' => 'exit_coupon', 'label' => 'Coupon Code', 'type' => 'text', 'default' => '', 'placeholder' => 'e.g. STAY10', 'sanitize' => [ __CLASS__, 'sanitize_coupon' ], 'description' => $this->coupon_note(), 'depends_on' => 'exit_coupon_enable' ],
			[ 'id' => 'exit_button', 'label' => 'Button Text', 'type' => 'text', 'default' => '', 'placeholder' => 'Continue shopping', 'description' => 'Closes the popup and goes to the shop page.', 'depends_on' => 'exit_enable' ],
			[ 'id' => 'exit_color', 'label' => 'Accent Color', 'type' => 'color', 'default' => wumate_brand_colors()['purple'], 'depends_on' => 'exit_enable' ],
			[
				'id'         => 'exit_pages',
				'label'      => 'Show On',
				'type'       => 'select',
				'default'    => 'no_checkout',
				'options'    => [ 'no_checkout' => 'All pages except checkout', 'all' => 'All pages (including checkout)', 'shop' => 'Shop, product and cart pages only' ],
				'description' => 'Never shown on the order received (thank you) page.',
				'depends_on' => 'exit_enable',
			],
			[ 'id' => 'exit_delay', 'label' => 'Wait Before Activating (seconds)', 'type' => 'number', 'default' => 5, 'min' => 0, 'max' => 120, 'description' => 'Time on the page before the popup can open.', 'depends_on' => 'exit_enable' ],
			[ 'id' => 'exit_mobile', 'label' => 'On Phones & Tablets', 'type' => 'toggle', 'default' => 1, 'depends_on' => 'exit_enable' ],
			[ 'id' => 'exit_cookie_days', 'label' => 'Show Again After (days)', 'type' => 'number', 'default' => 7, 'min' => 0, 'max' => 365, 'description' => 'The popup opens once, then stays hidden for this many days. 0 = once per browser session.', 'depends_on' => 'exit_enable' ],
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
