<?php
/**
 * Sticky Add To Cart Bar.
 *
 * On single product pages, shows a bar (thumbnail, name, price, button) once
 * the native add-to-cart button has scrolled out of view. The bar's button
 * forwards to the native button, so quantity, variations, AJAX add-to-cart
 * and other plugins keep working unchanged.
 *
 * Vanilla JS + IntersectionObserver, no jQuery.
 *
 * @package Wumate
 * @since   1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! class_exists( 'WUMATE_Sticky_Add_To_Cart' ) ) :

class WUMATE_Sticky_Add_To_Cart implements WUMATE_Settings_Provider {

	public function __construct() {
		WUMATE_Settings_Registry::instance()->add_provider( $this );

		if ( is_admin() ) {
			return;
		}

		add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_assets' ] );
		add_action( 'wp_footer', [ $this, 'render_bar' ] );

		// One sticky bar only: while Wumate's bar is on, switch the theme's own
		// off for this request. Nothing is saved, so turning Wumate's bar off
		// or deactivating Wumate brings the theme's bar back unchanged. Not in
		// the Customizer, where the theme's setting must show its real value.
		if ( $this->is_on() && ! is_customize_preview() ) {
			$this->disable_theme_sticky_bar();
		}
	}

	// -------------------------------------------------------------------------
	// Theme sticky bars
	// -------------------------------------------------------------------------

	/**
	 * Known theme sticky add-to-cart bars: how each theme switches it, plus
	 * the bar's selector for the CSS fallback.
	 *
	 * @return array<string, array{theme_mods?: array, filters?: array, hooks?: array, selector: string}>
	 */
	private function theme_bars(): array {
		$bars = [
			'oceanwp'  => [
				'theme_mods' => [ 'ocean_woo_display_floating_bar' => 'off' ],
				// OceanWP adds the bar while the theme loads (before Wumate), so unhook it too.
				'hooks'      => [ 'ocean_before_main' => 'floating_bar' ],
				'selector'   => '.owp-floating-bar',
			],
			'astra'    => [
				'filters'  => [ 'astra_get_option_single-product-sticky-add-to-cart' => false ],
				'hooks'    => [ 'wp_footer' => 'single_product_sticky_add_to_cart' ],
				'selector' => '.ast-sticky-add-to-cart',
			],
			'shopvane' => [
				'theme_mods' => [ 'single_sticky_cart' => 0 ],
				'hooks'      => [ 'wp_footer' => 'shopvane_sticky_add_to_cart' ],
				'selector'   => '.sv-stickycart',
			],
		];

		/**
		 * Filter the theme sticky add-to-cart bars Wumate switches off.
		 * Keys are theme (template) slugs.
		 *
		 * @param array $bars
		 */
		return (array) apply_filters( 'wumate_theme_sticky_atc_bars', $bars );
	}

	private function disable_theme_sticky_bar(): void {
		$bars = $this->theme_bars();
		$bar  = $bars[ get_template() ] ?? ( $bars[ get_stylesheet() ] ?? null );
		if ( ! $bar ) {
			return; // theme has no sticky bar of its own
		}

		foreach ( (array) ( $bar['theme_mods'] ?? [] ) as $mod => $value ) {
			add_filter(
				'theme_mod_' . $mod,
				static function () use ( $value ) {
					return $value;
				},
				999
			);
		}
		foreach ( (array) ( $bar['filters'] ?? [] ) as $hook => $value ) {
			add_filter(
				$hook,
				static function () use ( $value ) {
					return $value;
				},
				999
			);
		}
		if ( ! empty( $bar['hooks'] ) ) {
			add_action(
				'wp',
				function () use ( $bar ) {
					$this->remove_callbacks( (array) $bar['hooks'] );
				},
				999
			);
		}
		if ( ! empty( $bar['selector'] ) ) {
			$selector = (string) $bar['selector'];
			add_action(
				'wp_head',
				static function () use ( $selector ) {
					if ( function_exists( 'is_product' ) && is_product() ) {
						echo '<style id="wumate-theme-sticky-off">' . esc_html( $selector ) . '{display:none!important}</style>' . "\n";
					}
				},
				99
			);
		}
	}

	/**
	 * Remove callbacks by function/method name from the given hooks.
	 *
	 * @param array<string, string> $hooks hook => callback name.
	 */
	private function remove_callbacks( array $hooks ): void {
		global $wp_filter;
		foreach ( $hooks as $hook => $name ) {
			if ( empty( $wp_filter[ $hook ] ) || ! $wp_filter[ $hook ] instanceof WP_Hook ) {
				continue;
			}
			foreach ( $wp_filter[ $hook ]->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $cb ) {
					$fn = $cb['function'];
					$fn_name = is_string( $fn ) ? $fn : ( is_array( $fn ) && is_string( $fn[1] ?? null ) ? $fn[1] : '' );
					if ( $fn_name === $name ) {
						remove_action( $hook, $fn, $priority );
					}
				}
			}
		}
	}

	// -------------------------------------------------------------------------
	// Conditions
	// -------------------------------------------------------------------------

	private function is_on(): bool {
		return '1' === (string) wumate_get_option( 'sticky_atc_enable', '0' );
	}

	private function position(): string {
		$pos = (string) wumate_get_option( 'sticky_atc_position', 'bottom' );
		return in_array( $pos, [ 'top', 'bottom' ], true ) ? $pos : 'bottom';
	}

	/**
	 * The current single product, if the bar should show for it.
	 *
	 * @return WC_Product|null
	 */
	private function current_product() {
		if ( ! $this->is_on() || ! function_exists( 'is_product' ) || ! is_product() ) {
			return null;
		}

		$product = wc_get_product( get_queried_object_id() );
		if ( ! $product instanceof WC_Product ) {
			return null;
		}

		// Only products that have a native add-to-cart control to forward to.
		$ok = $product->is_type( 'external' ) || ( $product->is_purchasable() && $product->is_in_stock() );

		/**
		 * Filter whether the sticky add-to-cart bar shows for a product.
		 *
		 * @param bool       $ok
		 * @param WC_Product $product
		 */
		return apply_filters( 'wumate_sticky_atc_show', $ok, $product ) ? $product : null;
	}

	// -------------------------------------------------------------------------
	// Assets
	// -------------------------------------------------------------------------

	public function enqueue_assets(): void {
		if ( ! $this->current_product() ) {
			return;
		}

		wp_enqueue_style( 'wumate-sticky-atc', WUMATE_URL . 'assets/public/css/wumate-sticky-atc.css', [], WUMATE_VERSION );
		wp_enqueue_script( 'wumate-sticky-atc', WUMATE_URL . 'assets/public/js/wumate-sticky-atc.js', [], WUMATE_VERSION, true );
	}

	// -------------------------------------------------------------------------
	// Markup
	// -------------------------------------------------------------------------

	public function render_bar(): void {
		$product = $this->current_product();
		if ( ! $product || ! wp_script_is( 'wumate-sticky-atc', 'enqueued' ) ) {
			return;
		}

		$vars = '';
		foreach ( $this->fields() as $field ) {
			if ( 'color' === $field['type'] ) {
				$vars .= '--wumate-' . str_replace( '_', '-', $field['id'] ) . ':'
					. wumate_get_color_option( $field['id'], $field['default'], $field['legacy'] ?? [] ) . ';';
			}
		}
		$pos = $this->position();

		if ( $product->is_type( 'variable' ) ) {
			$label = __( 'Select options', 'wumate' );
		} else {
			$label = $product->single_add_to_cart_text();
		}
		?>
		<div class="wumate-sticky-atc wumate-sticky-atc--<?php echo esc_attr( $pos ); ?>"
			style="<?php echo esc_attr( $vars ); ?>"
			data-product-id="<?php echo esc_attr( (string) $product->get_id() ); ?>"
			data-product-type="<?php echo esc_attr( $product->get_type() ); ?>"
			role="region"
			aria-label="<?php esc_attr_e( 'Quick add to cart', 'wumate' ); ?>"
			aria-hidden="true"
			inert>
			<div class="wumate-sticky-atc__inner">
				<div class="wumate-sticky-atc__thumb">
					<?php echo wp_kses_post( $product->get_image( 'woocommerce_gallery_thumbnail', [ 'loading' => 'lazy' ] ) ); ?>
				</div>
				<div class="wumate-sticky-atc__info">
					<span class="wumate-sticky-atc__name"><?php echo esc_html( $product->get_name() ); ?></span>
					<span class="wumate-sticky-atc__price"><?php echo wp_kses_post( $product->get_price_html() ); ?></span>
				</div>
				<button type="button" class="wumate-sticky-atc__button button alt">
					<?php echo esc_html( $label ); ?>
				</button>
			</div>
		</div>
		<?php
	}

	// -------------------------------------------------------------------------
	// WUMATE_Settings_Provider
	// -------------------------------------------------------------------------

	public function settings_tab(): string {
		return 'stickyaddtocart';
	}

	public function settings_tab_label(): string {
		return 'Sticky Add To Cart';
	}

	public function settings_parent_tab(): string {
		return 'single-product';
	}

	private function fields(): array {
		$brand = wumate_brand_colors();

		return [
			[ 'id' => 'sticky_atc_enable', 'label' => 'Sticky Add To Cart Bar', 'type' => 'toggle', 'default' => 0 ],
			[
				'id'         => 'sticky_atc_position',
				'label'      => 'Bar Position',
				'type'       => 'select',
				'default'    => 'bottom',
				'options'    => [ 'bottom' => 'Bottom', 'top' => 'Top' ],
				'depends_on' => 'sticky_atc_enable',
			],
			[ 'id' => 'sticky_atc_bg', 'label' => 'Background Color', 'type' => 'color', 'default' => $brand['purple'], 'legacy' => [ '#ffffff' ], 'depends_on' => 'sticky_atc_enable' ],
			[ 'id' => 'sticky_atc_text_color', 'label' => 'Text Color', 'type' => 'color', 'default' => $brand['white'], 'legacy' => [ '#111111' ], 'depends_on' => 'sticky_atc_enable' ],
			[ 'id' => 'sticky_atc_button_bg', 'label' => 'Button Color', 'type' => 'color', 'default' => $brand['pink'], 'legacy' => [ '#ed6387' ], 'depends_on' => 'sticky_atc_enable' ],
			[ 'id' => 'sticky_atc_button_color', 'label' => 'Button Text Color', 'type' => 'color', 'default' => $brand['white'], 'depends_on' => 'sticky_atc_enable' ],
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
