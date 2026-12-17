<?php
/**
 * Recently Viewed Products.
 *
 * Viewed product IDs are kept in the visitor's browser (localStorage): no
 * cookies, no database writes, and full-page caching keeps working. A
 * horizontal slider below the product description lists them. Cards are
 * built on the server (image, Wumate badges, name, price, the theme's
 * add-to-cart button) and fetched with a cacheable GET from a WooCommerce
 * AJAX endpoint (wc-ajax=wumate_rv_cards). The widget stays hidden when
 * storage is empty or unavailable.
 *
 * Also available anywhere as the [wumate_recently_viewed] shortcode.
 *
 * @package Wumate
 * @since   1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! class_exists( 'WUMATE_Recently_Viewed' ) ) :

class WUMATE_Recently_Viewed implements WUMATE_Settings_Provider {

	/** @var bool Widget printed on this request (single product page). */
	private $printed = false;

	public function __construct() {
		WUMATE_Settings_Registry::instance()->add_provider( $this );

		if ( '1' !== (string) wumate_get_option( 'rv_enable', '0' ) ) {
			return;
		}

		add_shortcode( 'wumate_recently_viewed', [ $this, 'shortcode' ] );
		add_action( 'wc_ajax_wumate_rv_cards', [ $this, 'ajax_cards' ] );

		if ( is_admin() ) {
			return;
		}

		add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_tracking' ] );
		// Classic themes: after the tabs (10), before up-sells (15) and related (20).
		add_action( 'woocommerce_after_single_product_summary', [ $this, 'render_widget' ], 12 );
		// Block themes: after the main product's Product Details block.
		add_filter( 'render_block_woocommerce/product-details', [ $this, 'after_details_block' ], 20, 3 );
	}

	private function max_items(): int {
		return max( 1, min( 20, (int) wumate_get_option( 'rv_max', 8 ) ) );
	}

	// -------------------------------------------------------------------------
	// Assets
	// -------------------------------------------------------------------------

	private function load_assets(): void {
		if ( wp_script_is( 'wumate-recently-viewed', 'enqueued' ) ) {
			return;
		}
		wp_enqueue_style( 'wumate-recently-viewed', WUMATE_URL . 'assets/public/css/wumate-recently-viewed.css', [], WUMATE_VERSION );
		wp_enqueue_script( 'wumate-recently-viewed', WUMATE_URL . 'assets/public/js/wumate-recently-viewed.js', [], WUMATE_VERSION, true );
		wumate_card_assets(); // AJAX add to cart + badge styles for the cards
		wp_localize_script(
			'wumate-recently-viewed',
			'WumateRecentlyViewed',
			[
				'api'     => esc_url_raw( WC_AJAX::get_endpoint( 'wumate_rv_cards' ) ),
				'current' => ( function_exists( 'is_product' ) && is_product() ) ? (int) get_queried_object_id() : 0,
				'keep'    => 20,
				'i18n'    => [
					'prev' => __( 'Previous products', 'wumate' ),
					'next' => __( 'Next products', 'wumate' ),
				],
			]
		);
	}

	/**
	 * Product pages always load the (small) script so the view is recorded,
	 * even where the widget is not shown.
	 */
	public function enqueue_tracking(): void {
		if ( function_exists( 'is_product' ) && is_product() ) {
			$this->load_assets();
		}
	}

	// -------------------------------------------------------------------------
	// Cards
	// -------------------------------------------------------------------------

	/**
	 * GET ?wc-ajax=wumate_rv_cards&ids=1,2,3 → { cards: [ { id, html } ] } in the
	 * order given. Public, read-only, published + visible products only.
	 */
	public function ajax_cards(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public read-only listing.
		$ids = wumate_parse_id_list( isset( $_GET['ids'] ) ? sanitize_text_field( wp_unslash( $_GET['ids'] ) ) : '' );
		$ids = array_slice( $ids, 0, 20 );

		wumate_card_assets();
		$cards = [];
		foreach ( $ids as $id ) {
			$html = $this->card_html( (int) $id );
			if ( '' !== $html ) {
				$cards[] = [ 'id' => (int) $id, 'html' => $html ];
			}
		}
		wp_send_json_success( [ 'cards' => $cards ] );
	}

	/**
	 * One product card (shared helper, also used by the cross-sell popup).
	 */
	public function card_html( int $id ): string {
		return wumate_product_card_html( $id, 'wumate-rv__' );
	}

	// -------------------------------------------------------------------------
	// Output
	// -------------------------------------------------------------------------

	/**
	 * Empty, hidden container filled by the script.
	 */
	private function widget_html( array $args = [] ): string {
		$this->load_assets();

		$title = array_key_exists( 'title', $args ) ? (string) $args['title'] : (string) wumate_get_option( 'rv_title', '' );
		if ( '' === $title && ! array_key_exists( 'title', $args ) ) {
			$title = __( 'Recently Viewed Products', 'wumate' );
		}
		$exclude = array_key_exists( 'exclude_current', $args ) ? (int) $args['exclude_current'] : (int) wumate_get_option( 'rv_exclude_current', 1 );
		$max     = isset( $args['max'] ) ? max( 1, min( 20, (int) $args['max'] ) ) : $this->max_items();
		$columns = max( 2, min( 6, (int) wumate_get_option( 'rv_columns', 4 ) ) );

		return sprintf(
			'<section class="wumate-rv" data-wumate-rv data-max="%1$d" data-exclude="%2$d" style="%3$s" hidden>%4$s<div class="wumate-rv__viewport"><ul class="wumate-rv__track"></ul></div></section>',
			$max,
			$exclude ? 1 : 0,
			esc_attr( '--wumate-rv-cols:' . $columns . ';--wumate-rv-accent:' . wumate_get_color_option( 'rv_accent_color', wumate_brand_colors()['purple'] ) ),
			'' !== $title ? '<h2 class="wumate-rv__title">' . esc_html( $title ) . '</h2>' : ''
		);
	}

	public function render_widget(): void {
		global $product;
		if ( $this->printed || ! wumate_is_main_product( $product ) ) {
			return;
		}
		$this->printed = true;
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in widget_html().
		echo $this->widget_html();
	}

	public function after_details_block( $content, $parsed_block = [], $block = null ) {
		if ( $this->printed || ! function_exists( 'is_product' ) || ! is_product() ) {
			return $content;
		}
		if ( $block instanceof WP_Block ) {
			$ctx = (array) $block->context;
			if ( array_key_exists( 'queryId', $ctx ) || ( isset( $ctx['postId'] ) && (int) $ctx['postId'] !== (int) get_queried_object_id() ) ) {
				return $content;
			}
		}
		$this->printed = true;
		return $content . $this->widget_html();
	}

	/**
	 * [wumate_recently_viewed title="" max="8" exclude_current="1"]
	 */
	public function shortcode( $atts ): string {
		$atts = (array) $atts;
		$args = [];
		if ( isset( $atts['title'] ) ) {
			$args['title'] = sanitize_text_field( $atts['title'] );
		}
		if ( isset( $atts['max'] ) ) {
			$args['max'] = (int) $atts['max'];
		}
		if ( isset( $atts['exclude_current'] ) ) {
			$args['exclude_current'] = (int) $atts['exclude_current'];
		}
		return $this->widget_html( $args );
	}

	// -------------------------------------------------------------------------
	// Settings
	// -------------------------------------------------------------------------

	public function settings_tab(): string {
		return 'recentlyviewed';
	}

	public function settings_tab_label(): string {
		return 'Recently Viewed';
	}

	public function settings_parent_tab(): string {
		return 'single-product';
	}

	private function fields(): array {
		return [
			[ 'id' => 'rv_enable', 'label' => 'Recently Viewed Products', 'type' => 'toggle', 'default' => 0, 'description' => 'Stored in the visitor\'s browser only. Shortcode: [wumate_recently_viewed]' ],
			[ 'id' => 'rv_title', 'label' => 'Widget Title', 'type' => 'text', 'default' => '', 'placeholder' => 'Recently Viewed Products', 'depends_on' => 'rv_enable' ],
			[ 'id' => 'rv_max', 'label' => 'Maximum Products', 'type' => 'number', 'default' => 8, 'min' => 1, 'max' => 20, 'depends_on' => 'rv_enable' ],
			[ 'id' => 'rv_columns', 'label' => 'Products Visible (desktop)', 'type' => 'number', 'default' => 4, 'min' => 2, 'max' => 6, 'description' => 'The rest scroll horizontally.', 'depends_on' => 'rv_enable' ],
			[ 'id' => 'rv_exclude_current', 'label' => 'Exclude Current Product', 'type' => 'toggle', 'default' => 1, 'depends_on' => 'rv_enable' ],
			[ 'id' => 'rv_accent_color', 'label' => 'Arrow Color', 'type' => 'color', 'default' => wumate_brand_colors()['purple'], 'depends_on' => 'rv_enable' ],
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
