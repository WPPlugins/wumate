<?php
/**
 * Product FAQ.
 *
 * Question/answer accordion shown as a product tab or below the add-to-cart
 * button. Global FAQs apply to every product; each product can use them,
 * add its own, replace them, or hide the FAQ (product data → FAQ).
 * Optionally prints FAQPage JSON-LD structured data in the page head.
 *
 * The accordion uses <details>/<summary> (keyboard accessible); one question
 * is open at a time.
 *
 * @package Wumate
 * @since   1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! class_exists( 'WUMATE_Product_FAQ' ) ) :

class WUMATE_Product_FAQ implements WUMATE_Settings_Provider {

	const OPTION    = 'wumate_faq_items';
	const META      = '_wumate_faq_items';
	const META_MODE = '_wumate_faq_mode';
	const MAX_ITEMS = 50;

	/** @var int Accordions printed on this page (unique <details> names). */
	private static $accordions = 0;

	/** @var array<int, bool> Products whose accordion was printed. */
	private $printed = [];

	public function __construct() {
		WUMATE_Settings_Registry::instance()->add_provider( $this );

		add_filter( 'wumate_raw_setting_keys', [ $this, 'raw_keys' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'admin_assets' ], 20 );

		if ( ! $this->is_on() ) {
			return;
		}

		if ( is_admin() ) {
			add_filter( 'woocommerce_product_data_tabs', [ $this, 'product_data_tab' ] );
			add_action( 'woocommerce_product_data_panels', [ $this, 'product_data_panel' ] );
			add_action( 'woocommerce_admin_process_product_object', [ $this, 'save_product' ] );
			return;
		}

		if ( 'tab' === $this->display() ) {
			add_filter( 'woocommerce_product_tabs', [ $this, 'add_tab' ], 40 );
		} else {
			add_action( 'woocommerce_after_add_to_cart_form', [ $this, 'render_below_cart' ], 25 );
			add_action( 'woocommerce_single_product_summary', [ $this, 'render_fallback' ], 32 );
		}

		if ( '1' === (string) wumate_get_option( 'faq_schema', '1' ) ) {
			add_action( 'wp_head', [ $this, 'print_schema' ], 30 );
		}
	}

	private function is_on(): bool {
		return '1' === (string) wumate_get_option( 'faq_enable', '0' );
	}

	private function display(): string {
		return 'below' === wumate_get_option( 'faq_display', 'tab' ) ? 'below' : 'tab';
	}

	// -------------------------------------------------------------------------
	// Data
	// -------------------------------------------------------------------------

	/**
	 * Normalized FAQ list.
	 *
	 * @param mixed $raw JSON or array.
	 * @return array<int, array{id: string, q: string, a: string}>
	 */
	public static function normalize( $raw ): array {
		$items = [];
		foreach ( array_slice( wumate_decode_json_list( $raw ), 0, self::MAX_ITEMS ) as $item ) {
			$q = sanitize_text_field( (string) ( $item['q'] ?? '' ) );
			$a = wp_kses_post( (string) ( $item['a'] ?? '' ) );
			$items[] = [ 'id' => wumate_sanitize_item_id( $item['id'] ?? '', 'faq' ), 'q' => $q, 'a' => $a ];
		}
		return $items;
	}

	public function sanitize_option( $value ): string {
		return (string) wp_json_encode( self::normalize( is_string( $value ) ? $value : '' ) );
	}

	/**
	 * FAQs for a product (global and/or its own, per the product's mode).
	 *
	 * @return array<int, array{id: string, q: string, a: string}>
	 */
	public function product_faqs( int $product_id ): array {
		$mode   = (string) get_post_meta( $product_id, self::META_MODE, true );
		$global = self::normalize( get_option( self::OPTION, '' ) );
		$own    = self::normalize( get_post_meta( $product_id, self::META, true ) );

		switch ( $mode ) {
			case 'none':
				$items = [];
				break;
			case 'custom':
				$items = $own;
				break;
			case 'append':
				$items = array_merge( $global, $own );
				break;
			default: // 'global' / not set
				$items = $global;
		}

		$items = array_values(
			array_filter(
				$items,
				static function ( $i ) {
					return '' !== $i['q'] && '' !== trim( wp_strip_all_tags( $i['a'] ) );
				}
			)
		);

		/**
		 * Filter the FAQ items shown for a product.
		 *
		 * @param array[] $items      [ id, q, a ].
		 * @param int     $product_id Product ID.
		 */
		return (array) apply_filters( 'wumate_product_faqs', $items, $product_id );
	}

	// -------------------------------------------------------------------------
	// Frontend
	// -------------------------------------------------------------------------

	private function load_assets(): void {
		if ( ! wp_style_is( 'wumate-faq', 'enqueued' ) ) {
			wp_enqueue_style( 'wumate-faq', WUMATE_URL . 'assets/public/css/wumate-faq.css', [], WUMATE_VERSION );
		}
		if ( ! wp_script_is( 'wumate-faq', 'enqueued' ) ) {
			// One question open at a time. Browsers that support <details name>
			// do this natively; this covers older ones.
			wp_register_script( 'wumate-faq', false, [], WUMATE_VERSION, true );
			wp_enqueue_script( 'wumate-faq' );
			wp_add_inline_script(
				'wumate-faq',
				'document.addEventListener("toggle",function(e){var d=e.target;if(!d.open||!d.classList||!d.classList.contains("wumate-faq__item"))return;var w=d.closest(".wumate-faq");w&&w.querySelectorAll(".wumate-faq__item[open]").forEach(function(o){o!==d&&o.removeAttribute("open")})},true);'
			);
		}
	}

	/**
	 * Accordion markup.
	 */
	public function accordion_html( array $items, string $heading = '' ): string {
		if ( ! $items ) {
			return '';
		}
		$this->load_assets();

		$color = wumate_get_color_option( 'faq_accent_color', wumate_brand_colors()['purple'] );
		$html  = '<div class="wumate-faq" style="' . esc_attr( '--wumate-faq-accent:' . $color ) . '">';
		if ( '' !== $heading ) {
			$html .= '<h2 class="wumate-faq__heading">' . esc_html( $heading ) . '</h2>';
		}
		$open = '1' === (string) wumate_get_option( 'faq_open_first', '0' );
		$name = 'wumate-faq-' . ( ++self::$accordions ); // shared name = one item open at a time
		foreach ( $items as $i => $item ) {
			$html .= sprintf(
				'<details class="wumate-faq__item" name="' . esc_attr( $name ) . '"%1$s><summary class="wumate-faq__q"><span class="wumate-faq__q-text">%2$s</span><span class="wumate-faq__icon" aria-hidden="true"></span></summary><div class="wumate-faq__a">%3$s</div></details>',
				( $open && 0 === $i ) ? ' open' : '',
				esc_html( $item['q'] ),
				wumate_rich_text( $item['a'] ) // stored with wp_kses_post()
			);
		}
		return $html . '</div>';
	}

	private function tab_title(): string {
		$title = (string) wumate_get_option( 'faq_title', '' );
		return '' !== $title ? $title : __( 'FAQ', 'wumate' );
	}

	public function add_tab( $tabs ) {
		global $product;
		$tabs = is_array( $tabs ) ? $tabs : [];
		$id   = $product instanceof WC_Product ? $product->get_id() : (int) get_queried_object_id();

		if ( $id && $this->product_faqs( $id ) ) {
			$tabs['wumate_faq'] = [
				'title'    => $this->tab_title(),
				'priority' => max( 1, (int) wumate_get_option( 'faq_tab_priority', 25 ) ),
				'callback' => [ $this, 'render_tab' ],
			];
		}
		return $tabs;
	}

	public function render_tab(): void {
		global $product;
		$id = $product instanceof WC_Product ? $product->get_id() : (int) get_queried_object_id();
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in accordion_html().
		echo $this->accordion_html( $this->product_faqs( $id ) );
	}

	public function render_below_cart(): void {
		global $product;
		if ( ! wumate_is_main_product( $product ) || isset( $this->printed[ $product->get_id() ] ) ) {
			return;
		}
		$html = $this->accordion_html( $this->product_faqs( $product->get_id() ), $this->tab_title() );
		if ( '' !== $html ) {
			$this->printed[ $product->get_id() ] = true;
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in accordion_html().
			echo $html;
		}
	}

	/**
	 * Summary fallback when no add-to-cart form will print (out of stock…).
	 */
	public function render_fallback(): void {
		global $product;
		if ( ! wumate_single_form_will_print( $product ) ) {
			$this->render_below_cart();
		}
	}

	/**
	 * FAQPage structured data for the current product.
	 */
	public function print_schema(): void {
		if ( ! function_exists( 'is_product' ) || ! is_product() ) {
			return;
		}
		$items = $this->product_faqs( (int) get_queried_object_id() );
		if ( ! $items ) {
			return;
		}

		$allowed = [ 'a' => [ 'href' => true ], 'br' => [], 'p' => [], 'ul' => [], 'ol' => [], 'li' => [], 'b' => [], 'strong' => [], 'i' => [], 'em' => [], 'h3' => [], 'h4' => [] ];
		$entries = [];
		foreach ( $items as $item ) {
			$entries[] = [
				'@type'          => 'Question',
				'name'           => $item['q'],
				'acceptedAnswer' => [
					'@type' => 'Answer',
					'text'  => trim( wp_kses( wpautop( strip_shortcodes( $item['a'] ) ), $allowed ) ),
				],
			];
		}

		$json = wp_json_encode(
			[ '@context' => 'https://schema.org', '@type' => 'FAQPage', 'mainEntity' => $entries ],
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP
		);
		if ( $json ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON with <, >, & hex-escaped.
			echo '<script type="application/ld+json" class="wumate-faq-schema">' . $json . '</script>' . "\n";
		}
	}

	// -------------------------------------------------------------------------
	// Product edit screen
	// -------------------------------------------------------------------------

	public function product_data_tab( $tabs ) {
		$tabs['wumate_faq'] = [
			'label'    => __( 'FAQ', 'wumate' ),
			'target'   => 'wumate_faq_data',
			'class'    => [],
			'priority' => 85,
		];
		return $tabs;
	}

	public function product_data_panel(): void {
		global $post;
		$id   = $post ? (int) $post->ID : 0;
		$mode = (string) get_post_meta( $id, self::META_MODE, true );

		echo '<div id="wumate_faq_data" class="panel woocommerce_options_panel hidden"><div class="wumate-product-panel">';
		woocommerce_wp_select(
			[
				'id'      => self::META_MODE,
				'label'   => __( 'FAQ for this product', 'wumate' ),
				'value'   => '' !== $mode ? $mode : 'global',
				'options' => [
					'global' => __( 'Global FAQs (Wumate settings)', 'wumate' ),
					'append' => __( 'Global FAQs + this product\'s FAQs', 'wumate' ),
					'custom' => __( 'Only this product\'s FAQs', 'wumate' ),
					'none'   => __( 'No FAQ', 'wumate' ),
				],
			]
		);
		echo '<p class="form-field"><strong>' . esc_html__( 'This product\'s FAQs', 'wumate' ) . '</strong></p>';
		wumate_render_repeater( $this->repeater_args( self::META, self::normalize( get_post_meta( $id, self::META, true ) ) ) );
		wp_nonce_field( 'wumate_faq_product', 'wumate_faq_nonce' );
		echo '</div></div>';
	}

	/**
	 * @param WC_Product $product
	 */
	public function save_product( $product ): void {
		if ( ! isset( $_POST['wumate_faq_nonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['wumate_faq_nonce'] ) ), 'wumate_faq_product' ) ) {
			return;
		}
		$mode = sanitize_key( wp_unslash( $_POST[ self::META_MODE ] ?? 'global' ) );
		$mode = in_array( $mode, [ 'global', 'append', 'custom', 'none' ], true ) ? $mode : 'global';
		$product->update_meta_data( self::META_MODE, $mode );

		// JSON; every field is sanitized in normalize().
		$raw   = isset( $_POST[ self::META ] ) ? wp_unslash( $_POST[ self::META ] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$items = self::normalize( is_string( $raw ) ? $raw : '' );
		if ( $items ) {
			$product->update_meta_data( self::META, (string) wp_json_encode( $items ) ); // WooCommerce slashes meta itself
		} else {
			$product->delete_meta_data( self::META );
		}
	}

	// -------------------------------------------------------------------------
	// Settings
	// -------------------------------------------------------------------------

	private function repeater_args( string $name, array $items ): array {
		return [
			'name'   => $name,
			'prefix' => 'faq',
			'items'  => $items,
			'add'    => __( 'Add question', 'wumate' ),
			'fields' => [
				[ 'key' => 'q', 'label' => __( 'Question', 'wumate' ), 'type' => 'text', 'title' => true, 'default' => '' ],
				[ 'key' => 'a', 'label' => __( 'Answer', 'wumate' ), 'type' => 'rich', 'default' => '' ],
			],
		];
	}

	public function raw_keys( $keys ) {
		$keys[] = self::OPTION;
		return $keys;
	}

	public function admin_assets(): void {
		if ( wumate_is_settings_screen() || ( $this->is_on() && wumate_is_product_edit_screen() ) ) {
			wumate_enqueue_admin_builders();
		}
	}

	public function settings_tab(): string {
		return 'productfaq';
	}

	public function settings_tab_label(): string {
		return 'FAQ';
	}

	public function settings_parent_tab(): string {
		return 'single-product';
	}

	private function fields(): array {
		return [
			[ 'id' => 'faq_enable', 'label' => 'Product FAQ', 'type' => 'toggle', 'default' => 0, 'description' => 'Each product can use these FAQs, add its own or hide them (Product data → FAQ).' ],
			[
				'id'         => 'faq_display',
				'label'      => 'Show As',
				'type'       => 'select',
				'default'    => 'tab',
				'options'    => [ 'tab' => 'Product tab', 'below' => 'Below the Add to Cart button' ],
				'depends_on' => 'faq_enable',
			],
			[ 'id' => 'faq_title', 'label' => 'Tab / Heading Title', 'type' => 'text', 'default' => '', 'placeholder' => 'FAQ', 'depends_on' => 'faq_enable' ],
			[ 'id' => 'faq_tab_priority', 'label' => 'Tab Priority', 'type' => 'number', 'default' => 25, 'min' => 1, 'max' => 999, 'description' => 'Description 10, Additional information 20, Reviews 30.', 'depends_on' => 'faq_display', 'depends_val' => 'tab' ],
			[ 'id' => 'faq_open_first', 'label' => 'Open First Question', 'type' => 'toggle', 'default' => 0, 'depends_on' => 'faq_enable' ],
			[ 'id' => 'faq_accent_color', 'label' => 'Accent Color', 'type' => 'color', 'default' => wumate_brand_colors()['purple'], 'depends_on' => 'faq_enable' ],
			[ 'id' => 'faq_schema', 'label' => 'FAQ Schema (JSON-LD)', 'type' => 'toggle', 'default' => 1, 'description' => 'Adds FAQPage structured data for Google rich results.', 'depends_on' => 'faq_enable' ],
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

		echo '<table class="form-table"><tbody><tr><th scope="row">' . esc_html__( 'Global FAQs', 'wumate' ) . '</th><td>';
		echo '<div class="wooast_field" data-depends-on="wumate_faq_enable" data-depends-val="1" style="display:none"></div>';
		echo '<p class="description">' . esc_html__( 'Shown on every product unless a product chooses otherwise. Drag to reorder.', 'wumate' ) . '</p>';
		wumate_render_repeater( $this->repeater_args( self::OPTION, self::normalize( get_option( self::OPTION, '' ) ) ) );
		echo '</td></tr></tbody></table>';
	}
}

endif;
