<?php
/**
 * Trust Badges on the single product page.
 *
 * Built-in badges (Secure Checkout, Free Returns, Money-Back Guarantee,
 * Fast Shipping) plus custom badges (uploaded icon + label). The admin
 * chooses which to show and drags them into order; the list is stored as
 * JSON in wumate_trust_badges_items.
 *
 * Shown below the add-to-cart form (woocommerce_after_add_to_cart_form), or
 * right after the add-to-cart position in the summary when the form is not
 * printed (e.g. out-of-stock products).
 *
 * @package Wumate
 * @since   1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! class_exists( 'WUMATE_Trust_Badges' ) ) :

class WUMATE_Trust_Badges implements WUMATE_Settings_Provider {

	const OPTION    = 'wumate_trust_badges_items';
	const MAX_ITEMS = 20;

	/**
	 * Product IDs already rendered this request.
	 *
	 * @var array<int, bool>
	 */
	private $printed = [];

	public function __construct() {
		WUMATE_Settings_Registry::instance()->add_provider( $this );

		add_action( 'admin_enqueue_scripts', [ $this, 'admin_assets' ], 20 );

		if ( is_admin() || '1' !== (string) wumate_get_option( 'trust_badges_enable', '0' ) ) {
			return;
		}

		add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_assets' ] );
		add_action( 'woocommerce_after_add_to_cart_form', [ $this, 'render' ], 20 );
		add_action( 'woocommerce_single_product_summary', [ $this, 'render_fallback' ], 31 );
	}

	/**
	 * Summary fallback for when no add-to-cart form will be printed (out of
	 * stock, not purchasable, or the form was removed from the summary).
	 * Otherwise wait for woocommerce_after_add_to_cart_form, which also fires
	 * inside block themes' Add to Cart block (where the summary hook can run
	 * earlier, beside the title or excerpt).
	 */
	public function render_fallback(): void {
		global $product;
		if ( ! $product instanceof WC_Product ) {
			return;
		}

		$form_coming = $product->is_purchasable() && $product->is_in_stock()
			&& ( false !== has_action( 'woocommerce_single_product_summary', 'woocommerce_template_single_add_to_cart' )
				|| ( function_exists( 'wp_is_block_theme' ) && wp_is_block_theme() ) );

		if ( ! $form_coming ) {
			$this->render();
		}
	}

	// -------------------------------------------------------------------------
	// Badge data
	// -------------------------------------------------------------------------

	/**
	 * Built-in badge library.
	 *
	 * @return array<string, array{label: string, svg: string}>
	 */
	public static function library(): array {
		$svg = static function ( string $paths ): string {
			return '<svg viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . $paths . '</svg>';
		};

		return [
			'secure'    => [
				'label' => __( 'Secure Checkout', 'wumate' ),
				'svg'   => $svg( '<rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/>' ),
			],
			'returns'   => [
				'label' => __( 'Free Returns', 'wumate' ),
				'svg'   => $svg( '<path d="M3 12a9 9 0 1 0 3-6.7"/><path d="M3 4v5h5"/>' ),
			],
			'moneyback' => [
				'label' => __( 'Money-Back Guarantee', 'wumate' ),
				'svg'   => $svg( '<path d="M12 3l8 3v6c0 4.5-3.4 8.3-8 9-4.6-.7-8-4.5-8-9V6l8-3z"/><path d="M8.5 12l2.5 2.5 4.5-5"/>' ),
			],
			'shipping'  => [
				'label' => __( 'Fast Shipping', 'wumate' ),
				'svg'   => $svg( '<path d="M3 6h11v10H3z"/><path d="M14 9h4l3 3v4h-7"/><circle cx="7" cy="17.5" r="1.8"/><circle cx="17" cy="17.5" r="1.8"/>' ),
			],
		];
	}

	private static function fallback_svg(): string {
		return '<svg viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="9"/><path d="M8 12.5l2.7 2.7L16 10"/></svg>';
	}

	/**
	 * Default list: all built-ins, enabled, in library order.
	 */
	private static function default_items(): array {
		$items = [];
		foreach ( self::library() as $id => $badge ) {
			$items[] = [ 'id' => $id, 'on' => 1, 'label' => '' ];
		}
		return $items;
	}

	/**
	 * Saved list (normalized). Built-ins missing from the saved list are
	 * appended (disabled) so new library badges stay selectable.
	 */
	public static function items(): array {
		$raw   = get_option( self::OPTION, '' );
		$items = self::normalize( $raw );
		if ( ! $items ) {
			return self::default_items();
		}

		$ids = wp_list_pluck( $items, 'id' );
		foreach ( array_keys( self::library() ) as $id ) {
			if ( ! in_array( $id, $ids, true ) ) {
				$items[] = [ 'id' => $id, 'on' => 0, 'label' => '' ];
			}
		}
		return $items;
	}

	/**
	 * Validate a JSON string / array of items.
	 *
	 * @param mixed $raw
	 * @return array[]
	 */
	public static function normalize( $raw ): array {
		$data = is_array( $raw ) ? $raw : json_decode( (string) $raw, true );
		if ( ! is_array( $data ) ) {
			return [];
		}

		$library = self::library();
		$out     = [];
		$seen    = [];

		foreach ( $data as $item ) {
			if ( ! is_array( $item ) || count( $out ) >= self::MAX_ITEMS ) {
				continue;
			}
			$id = substr( sanitize_key( (string) ( $item['id'] ?? '' ) ), 0, 40 );
			if ( '' === $id || isset( $seen[ $id ] ) ) {
				continue;
			}
			$builtin = isset( $library[ $id ] );
			if ( ! $builtin && 0 !== strpos( $id, 'custom-' ) ) {
				continue;
			}
			$seen[ $id ] = true;

			$clean = [
				'id'    => $id,
				'on'    => empty( $item['on'] ) ? 0 : 1,
				'label' => substr( sanitize_text_field( (string) ( $item['label'] ?? '' ) ), 0, 80 ),
			];
			if ( ! $builtin ) {
				$clean['icon'] = absint( $item['icon'] ?? 0 );
			}
			$out[] = $clean;
		}

		return $out;
	}

	/**
	 * register_setting() sanitize callback.
	 */
	public function sanitize_option( $raw ): string {
		// Both the AJAX save and options.php pass unslashed values.
		$items = self::normalize( $raw );
		return $items ? (string) wp_json_encode( $items ) : '';
	}

	// -------------------------------------------------------------------------
	// Frontend
	// -------------------------------------------------------------------------

	public function enqueue_assets(): void {
		if ( function_exists( 'is_product' ) && is_product() ) {
			wp_enqueue_style( 'wumate-trust', WUMATE_URL . 'assets/public/css/wumate-trust.css', [], WUMATE_VERSION );
		}
	}

	public function render(): void {
		global $product;

		if ( ! $product instanceof WC_Product || isset( $this->printed[ $product->get_id() ] ) ) {
			return;
		}
		// Only the main product of a single product page.
		if ( ! is_product() || get_queried_object_id() !== $product->get_id() ) {
			return;
		}

		$library = self::library();
		$html    = '';

		foreach ( self::items() as $item ) {
			if ( empty( $item['on'] ) ) {
				continue;
			}
			$builtin = $library[ $item['id'] ] ?? null;
			$label   = '' !== $item['label'] ? $item['label'] : ( $builtin['label'] ?? '' );
			if ( '' === $label ) {
				continue;
			}

			if ( $builtin ) {
				$icon = $builtin['svg'];
			} elseif ( ! empty( $item['icon'] ) && wp_attachment_is_image( $item['icon'] ) ) {
				$icon = wp_get_attachment_image( $item['icon'], 'thumbnail', false, [ 'alt' => '', 'loading' => 'lazy', 'class' => 'wumate-trust__img' ] );
			} else {
				$icon = self::fallback_svg();
			}

			$html .= sprintf(
				'<li class="wumate-trust__item wumate-trust__item--%1$s"><span class="wumate-trust__icon">%2$s</span><span class="wumate-trust__label">%3$s</span></li>',
				esc_attr( $item['id'] ),
				$icon, // built-in SVG constants or wp_get_attachment_image() output
				esc_html( $label )
			);
		}

		/**
		 * Filter the trust badge list HTML (the <li> items).
		 *
		 * @param string     $html
		 * @param WC_Product $product
		 */
		$html = (string) apply_filters( 'wumate_trust_badges_html', $html, $product );

		if ( '' === $html ) {
			return;
		}

		$this->printed[ $product->get_id() ] = true;

		if ( ! wp_style_is( 'wumate-trust', 'enqueued' ) ) {
			wp_enqueue_style( 'wumate-trust', WUMATE_URL . 'assets/public/css/wumate-trust.css', [], WUMATE_VERSION );
		}

		$title = (string) wumate_get_option( 'trust_badges_title', '' );
		$color = wumate_get_color_option( 'trust_badges_icon_color', wumate_brand_colors()['purple'] );

		echo '<div class="wumate-trust" style="' . esc_attr( '--wumate-trust-icon:' . $color ) . '">';
		if ( '' !== $title ) {
			echo '<p class="wumate-trust__title">' . esc_html( $title ) . '</p>';
		}
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built above from escaped parts.
		echo '<ul class="wumate-trust__list">' . $html . '</ul></div>';
	}

	// -------------------------------------------------------------------------
	// Admin
	// -------------------------------------------------------------------------

	public function admin_assets(): void {
		if ( wumate_is_settings_screen() ) {
			wumate_enqueue_admin_fields();
		}
	}

	public function settings_tab(): string {
		return 'trustbadges';
	}

	public function settings_tab_label(): string {
		return 'Trust Badges';
	}

	public function settings_parent_tab(): string {
		return 'single-product';
	}

	private function fields(): array {
		return [
			[ 'id' => 'trust_badges_enable', 'label' => 'Trust Badges', 'type' => 'toggle', 'default' => 0 ],
			[ 'id' => 'trust_badges_title', 'label' => 'Heading (optional)', 'type' => 'text', 'default' => '', 'placeholder' => 'e.g. Shop with confidence', 'depends_on' => 'trust_badges_enable' ],
			[ 'id' => 'trust_badges_icon_color', 'label' => 'Icon Color', 'type' => 'color', 'default' => wumate_brand_colors()['purple'], 'depends_on' => 'trust_badges_enable' ],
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

		$library = self::library();
		$items   = self::items();

		echo '<table class="form-table"><tbody><tr><th scope="row">' . esc_html__( 'Badges', 'wumate' ) . '</th><td>';
		// Marker so the shared dependency script hides this row with the toggle.
		echo '<div class="wooast_field" data-depends-on="wumate_trust_badges_enable" data-depends-val="1" style="display:none"></div>';

		printf(
			'<div class="wumate-trust-list" data-target="%1$s"><input type="hidden" name="%1$s" id="%1$s" value="%2$s" />',
			esc_attr( self::OPTION ),
			esc_attr( (string) wp_json_encode( $items ) )
		);
		echo '<p class="description">' . esc_html__( 'Tick the badges to show and drag to reorder. Labels can be edited.', 'wumate' ) . '</p>';
		echo '<ul class="wumate-trust-list__items">';
		foreach ( $items as $item ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in admin_item().
			echo $this->admin_item( $item, $library );
		}
		echo '</ul>';
		echo '<button type="button" class="button wumate-trust-add"><span class="dashicons dashicons-plus-alt2"></span> ' . esc_html__( 'Add custom badge', 'wumate' ) . '</button>';
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in admin_item().
		echo '<script type="text/html" class="wumate-trust-template">' . $this->admin_item( [ 'id' => '__ID__', 'on' => 1, 'label' => '', 'icon' => 0 ], $library ) . '</script>';
		echo '</div></td></tr></tbody></table>';
	}

	/**
	 * One row of the admin badge list.
	 */
	private function admin_item( array $item, array $library ): string {
		$builtin = $library[ $item['id'] ] ?? null;

		if ( $builtin ) {
			$icon = $builtin['svg'];
		} elseif ( ! empty( $item['icon'] ) && wp_attachment_is_image( (int) $item['icon'] ) ) {
			$icon = wp_get_attachment_image( (int) $item['icon'], 'thumbnail', false, [ 'alt' => '' ] );
		} else {
			$icon = self::fallback_svg();
		}

		$html  = sprintf(
			'<li class="wumate-trust-item" data-id="%1$s" data-builtin="%2$d" data-icon="%3$d">',
			esc_attr( $item['id'] ),
			$builtin ? 1 : 0,
			(int) ( $item['icon'] ?? 0 )
		);
		$html .= '<span class="wumate-trust-item__handle dashicons dashicons-menu" title="' . esc_attr__( 'Drag to reorder', 'wumate' ) . '"></span>';
		$html .= '<input type="checkbox" class="wumate-trust-item__on" aria-label="' . esc_attr__( 'Show this badge', 'wumate' ) . '"' . checked( ! empty( $item['on'] ), true, false ) . ' />';
		$html .= '<span class="wumate-trust-item__icon">' . $icon . '</span>';
		$html .= sprintf(
			'<input type="text" class="wumate-trust-item__label" value="%1$s" placeholder="%2$s" aria-label="%3$s" />',
			esc_attr( (string) $item['label'] ),
			esc_attr( $builtin['label'] ?? __( 'Badge label', 'wumate' ) ),
			esc_attr__( 'Badge label', 'wumate' )
		);
		if ( ! $builtin ) {
			$html .= '<button type="button" class="button wumate-trust-item__pick">' . esc_html__( 'Icon', 'wumate' ) . '</button>';
			$html .= '<button type="button" class="button-link wumate-trust-item__remove" aria-label="' . esc_attr__( 'Remove badge', 'wumate' ) . '"><span class="dashicons dashicons-trash"></span></button>';
		}
		return $html . '</li>';
	}
}

endif;
