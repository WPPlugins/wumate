<?php
/**
 * Cart Notices.
 *
 * Custom notices on the cart page: info (blue), warning (amber) or success
 * (green), shown at the top of the cart, above the items or below them.
 * Each notice can have rules, all of which must match:
 *  - cart subtotal greater than an amount;
 *  - one of the chosen products is in the cart;
 *  - the visitor has one of the chosen roles ("Guest" = not logged in).
 *
 * Notices update without a page load when the cart changes (shared live
 * cart blocks). Stored as JSON in wumate_cart_notices_items.
 *
 * @package Wumate
 * @since   1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! class_exists( 'WUMATE_Cart_Notices' ) ) :

class WUMATE_Cart_Notices implements WUMATE_Settings_Provider {

	const OPTION    = 'wumate_cart_notices_items';
	const KEY       = 'notices';
	const MAX_ITEMS = 30;
	const TYPES     = [ 'info', 'warning', 'success' ];
	const POSITIONS = [ 'top', 'above', 'below' ];

	/** @var array<string, bool> Positions printed this request. */
	private $printed = [];

	public function __construct() {
		WUMATE_Settings_Registry::instance()->add_provider( $this );

		add_filter( 'wumate_raw_setting_keys', [ $this, 'raw_keys' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'admin_assets' ], 20 );

		if ( '1' !== (string) wumate_get_option( 'cart_notices_enable', '0' ) ) {
			return;
		}

		wumate_cart_live_register( self::KEY, [ $this, 'notices_html' ] );

		if ( is_admin() ) {
			return;
		}

		// Classic cart.
		add_action( 'woocommerce_before_cart', [ $this, 'render_top' ], 5 );
		add_action( 'woocommerce_before_cart_table', [ $this, 'render_above' ], 5 );
		add_action( 'woocommerce_after_cart_table', [ $this, 'render_below' ], 5 );
		// Cart block: outside the block (its inside is rendered in the browser).
		add_filter( 'render_block_woocommerce/cart', [ $this, 'around_cart_block' ], 10, 2 );
	}

	// -------------------------------------------------------------------------
	// Data
	// -------------------------------------------------------------------------

	/**
	 * Normalized notice list.
	 *
	 * @param mixed $raw JSON or array (defaults to the saved option).
	 * @return array[]
	 */
	public static function items( $raw = null ): array {
		$raw   = null === $raw ? get_option( self::OPTION, '' ) : $raw;
		$roles = array_merge( [ 'guest' ], array_keys( wp_roles()->get_names() ) );
		$items = [];

		foreach ( array_slice( wumate_decode_json_list( $raw ), 0, self::MAX_ITEMS ) as $item ) {
			$type     = (string) ( $item['type'] ?? 'info' );
			$position = (string) ( $item['position'] ?? 'top' );
			$min      = wc_format_decimal( (string) ( $item['min_total'] ?? '' ) );
			$item_roles = array_values( array_intersect( array_map( 'sanitize_key', explode( ',', (string) ( $item['roles'] ?? '' ) ) ), $roles ) );

			$items[] = [
				'id'        => wumate_sanitize_item_id( $item['id'] ?? '', 'notice' ),
				'text'      => wp_kses_post( (string) ( $item['text'] ?? '' ) ),
				'type'      => in_array( $type, self::TYPES, true ) ? $type : 'info',
				'position'  => in_array( $position, self::POSITIONS, true ) ? $position : 'top',
				'min_total' => ( '' !== $min && (float) $min > 0 ) ? $min : '',
				'products'  => implode( ',', wumate_parse_id_list( (string) ( $item['products'] ?? '' ) ) ),
				'roles'     => implode( ',', $item_roles ),
				'on'        => empty( $item['on'] ) ? 0 : 1,
			];
		}
		return $items;
	}

	public function sanitize_option( $value ): string {
		return (string) wp_json_encode( self::items( is_string( $value ) ? $value : '' ) );
	}

	// -------------------------------------------------------------------------
	// Rules
	// -------------------------------------------------------------------------

	/**
	 * The notice's rules in the shared rules engine format.
	 */
	public static function rules_of( array $notice ): array {
		$rules = [];
		if ( '' !== $notice['min_total'] ) {
			$rules[] = [ 'type' => 'cart_total', 'op' => 'gt', 'value' => (string) $notice['min_total'] ];
		}
		if ( '' !== $notice['products'] ) {
			$rules[] = [ 'type' => 'product', 'op' => 'is', 'value' => $notice['products'] ];
		}
		if ( '' !== $notice['roles'] ) {
			$rules[] = [ 'type' => 'user_role', 'op' => 'is', 'value' => $notice['roles'] ];
		}
		return WUMATE_Rules_Engine::normalize( $rules );
	}

	/**
	 * Whether every rule of a notice matches the current cart / visitor
	 * (evaluated by the shared rules engine; shown in the Rule Debugger).
	 */
	public function matches( array $notice ): bool {
		$text = wp_trim_words( wp_strip_all_tags( $notice['text'] ), 6, '…' );
		if ( ! WUMATE_Rules_Engine::check(
			'cart_notice:' . $notice['id'],
			/* translators: %s: start of the notice text */
			sprintf( __( 'Cart Notice: %s', 'wumate' ), $text ),
			self::rules_of( $notice ),
			WUMATE_Rules_Engine::context(),
			'all',
			__( 'Shows the notice on the cart page', 'wumate' )
		) ) {
			return false;
		}

		/**
		 * Filter whether a cart notice is shown.
		 *
		 * @param bool  $show
		 * @param array $notice
		 */
		return (bool) apply_filters( 'wumate_cart_notice_matches', true, $notice );
	}

	// -------------------------------------------------------------------------
	// Output
	// -------------------------------------------------------------------------

	/**
	 * Notices for one position ('' when none match).
	 */
	public function notices_html( string $position = 'top' ): string {
		if ( ! function_exists( 'WC' ) || ! WC()->cart || WC()->cart->is_empty() ) {
			return '';
		}
		$icons = [
			'info'    => '<path d="M12 8h.01M11 12h1v5h1"/><circle cx="12" cy="12" r="9"/>',
			'warning' => '<path d="M12 4 2.5 20h19z"/><path d="M12 10v4M12 17h.01"/>',
			'success' => '<circle cx="12" cy="12" r="9"/><path d="m8 12.5 2.5 2.5L16 9.5"/>',
		];

		$html = '';
		foreach ( self::items() as $notice ) {
			if ( ! $notice['on'] || $position !== $notice['position'] || '' === trim( wp_strip_all_tags( $notice['text'] ) ) || ! $this->matches( $notice ) ) {
				continue;
			}
			$html .= sprintf(
				'<div class="wumate-cart-notice wumate-cart-notice--%1$s" role="%2$s"><span class="wumate-cart-notice__icon" aria-hidden="true"><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" focusable="false">%3$s</svg></span><div class="wumate-cart-notice__text">%4$s</div></div>',
				esc_attr( $notice['type'] ),
				'warning' === $notice['type'] ? 'alert' : 'status',
				$icons[ $notice['type'] ],
				wumate_rich_text( $notice['text'] ) // stored with wp_kses_post()
			);
		}
		return $html;
	}

	private function render( string $position ): string {
		if ( isset( $this->printed[ $position ] ) ) {
			return '';
		}
		$this->printed[ $position ] = true;
		if ( ! wp_style_is( 'wumate-cart-notices', 'enqueued' ) ) {
			wp_enqueue_style( 'wumate-cart-notices', WUMATE_URL . 'assets/public/css/wumate-cart-notices.css', [], WUMATE_VERSION );
		}
		return wumate_cart_live_block( self::KEY, $position );
	}

	public function render_top(): void {
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in notices_html().
		echo $this->render( 'top' );
	}

	public function render_above(): void {
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in notices_html().
		echo $this->render( 'above' );
	}

	public function render_below(): void {
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in notices_html().
		echo $this->render( 'below' );
	}

	public function around_cart_block( $content, $parsed_block = [] ) {
		if ( ! wumate_is_cart_block( $parsed_block ) ) {
			return $content;
		}
		return $this->render( 'top' ) . $this->render( 'above' ) . $content . $this->render( 'below' );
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
			wumate_enqueue_admin_fields(); // WooCommerce enhanced selects
			wumate_enqueue_admin_builders();
		}
	}

	public function settings_tab(): string {
		return 'cartnotices';
	}

	public function settings_tab_label(): string {
		return 'Cart Notices';
	}

	public function settings_parent_tab(): string {
		return 'general';
	}

	private function fields(): array {
		return [
			[ 'id' => 'cart_notices_enable', 'label' => 'Cart Notices', 'type' => 'toggle', 'default' => 0, 'description' => 'Custom messages on the cart page, shown when their rules match.' ],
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

		$roles = [ 'guest' => __( 'Guest (not logged in)', 'wumate' ) ];
		foreach ( wp_roles()->get_names() as $slug => $name ) {
			$roles[ $slug ] = translate_user_role( $name );
		}

		echo '<table class="form-table"><tbody><tr><th scope="row">' . esc_html__( 'Notices', 'wumate' ) . '</th><td>';
		echo '<div class="wooast_field" data-depends-on="wumate_cart_notices_enable" data-depends-val="1" style="display:none"></div>';
		echo '<p class="description">' . esc_html__( 'Rules are optional; when several are set, all must match.', 'wumate' ) . '</p>';

		wumate_render_repeater(
			[
				'name'   => self::OPTION,
				'prefix' => 'notice',
				'items'  => self::items(),
				'add'    => __( 'Add notice', 'wumate' ),
				'fields' => [
					[ 'key' => 'text', 'label' => __( 'Notice text (HTML allowed)', 'wumate' ), 'type' => 'textarea', 'title' => true, 'default' => '' ],
					[ 'key' => 'type', 'label' => __( 'Type', 'wumate' ), 'type' => 'select', 'default' => 'info', 'options' => [ 'info' => __( 'Info (blue)', 'wumate' ), 'warning' => __( 'Warning (amber)', 'wumate' ), 'success' => __( 'Success (green)', 'wumate' ) ] ],
					[ 'key' => 'position', 'label' => __( 'Position', 'wumate' ), 'type' => 'select', 'default' => 'top', 'options' => [ 'top' => __( 'Top of the cart page', 'wumate' ), 'above' => __( 'Above the cart items', 'wumate' ), 'below' => __( 'Below the cart items', 'wumate' ) ] ],
					[ 'key' => 'min_total', 'label' => __( 'Rule: cart subtotal greater than', 'wumate' ), 'type' => 'text', 'default' => '', 'description' => __( 'Leave empty for any amount.', 'wumate' ) ],
					[ 'key' => 'products', 'label' => __( 'Rule: one of these products is in the cart', 'wumate' ), 'type' => 'products', 'default' => '' ],
					[ 'key' => 'roles', 'label' => __( 'Rule: visitor has one of these roles', 'wumate' ), 'type' => 'multiselect', 'default' => '', 'options' => $roles, 'placeholder' => __( 'Any visitor', 'wumate' ) ],
					[ 'key' => 'on', 'label' => __( 'Enabled', 'wumate' ), 'type' => 'checkbox', 'default' => 1 ],
				],
			]
		);
		echo '</td></tr></tbody></table>';
	}
}

endif;
