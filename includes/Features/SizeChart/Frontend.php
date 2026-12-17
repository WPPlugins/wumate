<?php
/**
 * Size Chart.
 *
 * A "Size Guide" link near the add-to-cart button opens the size table in a
 * popup (shared WUMATE_Popup_Engine, no extra popup script). The global chart
 * applies to all products or to chosen categories; a product can use its own
 * chart or hide it (Product data → Size Chart). An optional "How to measure"
 * guide (image + measurement points, global) is shown above or below the table.
 *
 * @package Wumate
 * @since   1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! class_exists( 'WUMATE_Size_Chart' ) ) :

class WUMATE_Size_Chart implements WUMATE_Settings_Provider {

	const OPTION    = 'wumate_size_chart_table';
	const META      = '_wumate_size_chart';
	const META_MODE = '_wumate_size_chart_mode';

	/** Global "How to measure" points: JSON list of { id, name, desc }. */
	const GUIDE_OPTION = 'wumate_size_chart_measurements';
	/** Per product: 'none' hides the guide. */
	const META_GUIDE   = '_wumate_size_chart_guide';
	const MAX_POINTS   = 12;

	/** @var array<int, array> Charts to print in the footer, by product ID. */
	private $popups = [];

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

		if ( 'after' === wumate_get_option( 'size_chart_position', 'before' ) ) {
			add_action( 'woocommerce_after_add_to_cart_form', [ $this, 'render_link' ], 5 );
		} else {
			add_action( 'woocommerce_before_add_to_cart_form', [ $this, 'render_link' ], 15 );
		}
		add_action( 'woocommerce_single_product_summary', [ $this, 'render_fallback' ], 31 );
		add_action( 'wp_footer', [ $this, 'render_popups' ], 20 );
	}

	private function is_on(): bool {
		return '1' === (string) wumate_get_option( 'size_chart_enable', '0' );
	}

	// -------------------------------------------------------------------------
	// Data
	// -------------------------------------------------------------------------

	public function sanitize_option( $value ): string {
		return (string) wp_json_encode( wumate_normalize_table( is_string( $value ) ? $value : '' ) );
	}

	/**
	 * Normalized measurement points.
	 *
	 * @param mixed $raw JSON or array.
	 * @return array<int, array{id: string, name: string, desc: string}>
	 */
	public static function normalize_points( $raw ): array {
		$items = [];
		foreach ( array_slice( wumate_decode_json_list( $raw ), 0, self::MAX_POINTS ) as $item ) {
			$name    = $item['name'] ?? '';
			$desc    = $item['desc'] ?? '';
			$items[] = [
				'id'   => wumate_sanitize_item_id( is_scalar( $item['id'] ?? '' ) ? $item['id'] ?? '' : '', 'measure' ),
				'name' => sanitize_text_field( is_scalar( $name ) ? (string) $name : '' ),
				'desc' => sanitize_textarea_field( is_scalar( $desc ) ? (string) $desc : '' ),
			];
		}
		return $items;
	}

	public function sanitize_points( $value ): string {
		return (string) wp_json_encode( self::normalize_points( is_string( $value ) ? $value : '' ) );
	}

	public static function sanitize_terms( $value ): string {
		return implode( ',', wumate_parse_id_list( (string) $value ) );
	}

	/**
	 * Chart for a product, or null when it has none.
	 *
	 * @return array{head: string[], rows: string[][]}|null
	 */
	public function product_chart( WC_Product $product ): ?array {
		$id   = $product->get_id();
		$mode = (string) get_post_meta( $id, self::META_MODE, true );

		if ( 'none' === $mode ) {
			$chart = null;
		} elseif ( 'custom' === $mode ) {
			$chart = wumate_normalize_table( get_post_meta( $id, self::META, true ) );
		} else {
			$chart = $this->applies_globally( $product ) ? wumate_normalize_table( get_option( self::OPTION, '' ) ) : null;
		}

		if ( $chart && ! wumate_table_has_content( $chart ) ) {
			$chart = null;
		}

		/**
		 * Filter the size chart shown for a product (null hides it).
		 *
		 * @param array|null $chart   { head: string[], rows: string[][] }.
		 * @param WC_Product $product Product.
		 */
		return apply_filters( 'wumate_size_chart', $chart, $product );
	}

	/**
	 * The global chart applies to every product, or to the chosen categories
	 * (including their sub-categories).
	 */
	private function applies_globally( WC_Product $product ): bool {
		$cats = wumate_get_id_list_option( 'size_chart_categories' );
		if ( ! $cats ) {
			return true;
		}
		$product_cats = wc_get_product_cat_ids( $product->get_id() );
		foreach ( $product_cats as $cat ) {
			if ( in_array( (int) $cat, $cats, true ) ) {
				return true;
			}
			foreach ( get_ancestors( (int) $cat, 'product_cat', 'taxonomy' ) as $parent ) {
				if ( in_array( (int) $parent, $cats, true ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * "How to measure" guide HTML for a product ('' when empty or hidden).
	 */
	private function guide_html( int $product_id ): string {
		if ( 'none' === (string) get_post_meta( $product_id, self::META_GUIDE, true ) ) {
			return '';
		}
		$points = array_filter(
			self::normalize_points( get_option( self::GUIDE_OPTION, '' ) ),
			static function ( $p ) {
				return '' !== $p['name'] || '' !== $p['desc'];
			}
		);
		$image_id = absint( wumate_get_option( 'size_chart_guide_image', 0 ) );
		$image    = $image_id ? wp_get_attachment_image( $image_id, 'medium_large', false, [ 'class' => 'wumate-size-chart__guide-img', 'loading' => 'lazy' ] ) : '';

		$html = '';
		if ( $points || '' !== $image ) {
			$title = (string) wumate_get_option( 'size_chart_guide_title', '' );
			$title = '' !== $title ? $title : __( 'How to Measure', 'wumate' );

			$html  = '<div class="wumate-size-chart__guide">';
			$html .= '<h3 class="wumate-size-chart__guide-title">' . esc_html( $title ) . '</h3>';
			$html .= '<div class="wumate-size-chart__guide-body' . ( '' !== $image && $points ? ' has-image' : '' ) . '">';
			if ( '' !== $image ) {
				$html .= '<figure class="wumate-size-chart__guide-figure">' . $image . '</figure>';
			}
			if ( $points ) {
				$html .= '<dl class="wumate-size-chart__points">';
				foreach ( $points as $point ) {
					$html .= '<div class="wumate-size-chart__point">';
					if ( '' !== $point['name'] ) {
						$html .= '<dt>' . esc_html( $point['name'] ) . '</dt>';
					}
					if ( '' !== $point['desc'] ) {
						$html .= '<dd>' . nl2br( esc_html( $point['desc'] ) ) . '</dd>';
					}
					$html .= '</div>';
				}
				$html .= '</dl>';
			}
			$html .= '</div></div>';
		}

		/**
		 * Filter the "How to measure" guide HTML in the size chart popup ('' hides it).
		 *
		 * @param string $html       Guide HTML.
		 * @param int    $product_id Product ID.
		 */
		return (string) apply_filters( 'wumate_size_chart_guide_html', $html, $product_id );
	}

	private function link_text(): string {
		$text = (string) wumate_get_option( 'size_chart_link_text', '' );
		return '' !== $text ? $text : __( 'Size Guide', 'wumate' );
	}

	private function popup_id( int $product_id ): string {
		return 'wumate-size-chart-' . $product_id;
	}

	// -------------------------------------------------------------------------
	// Frontend
	// -------------------------------------------------------------------------

	private function load_assets(): void {
		$engine = WUMATE_Popup_Engine::instance();
		if ( ! wp_style_is( 'wumate-popup', 'registered' ) ) {
			$engine->register(); // block themes render the template before wp_enqueue_scripts
		}
		$engine->load();
		if ( ! wp_style_is( 'wumate-size-chart', 'enqueued' ) ) {
			wp_enqueue_style( 'wumate-size-chart', WUMATE_URL . 'assets/public/css/wumate-size-chart.css', [ 'wumate-popup' ], WUMATE_VERSION );
		}
	}

	public function render_link(): void {
		global $product;
		if ( ! wumate_is_main_product( $product ) || isset( $this->popups[ $product->get_id() ] ) ) {
			return;
		}
		$chart = $this->product_chart( $product );
		if ( ! $chart ) {
			return;
		}

		$this->popups[ $product->get_id() ] = $chart;
		$this->load_assets();

		printf(
			'<div class="wumate-size-chart-link-wrap"><button type="button" class="wumate-size-chart-link" data-wumate-popup-open="%1$s" aria-haspopup="dialog" aria-controls="%1$s" style="%2$s"><span class="wumate-size-chart-link__icon" aria-hidden="true">%3$s</span><span class="wumate-size-chart-link__text">%4$s</span></button></div>',
			esc_attr( $this->popup_id( $product->get_id() ) ),
			esc_attr( '--wumate-size-chart-accent:' . wumate_get_color_option( 'size_chart_color', wumate_brand_colors()['purple'] ) ),
			'<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" focusable="false"><path d="M3 15.5 15.5 3 21 8.5 8.5 21z"/><path d="M7 12l2 2M10 9l2 2M13 6l2 2"/></svg>',
			esc_html( $this->link_text() )
		);
	}

	public function render_fallback(): void {
		global $product;
		if ( ! wumate_single_form_will_print( $product ) ) {
			$this->render_link();
		}
	}

	public function render_popups(): void {
		foreach ( $this->popups as $product_id => $chart ) {
			$title = (string) wumate_get_option( 'size_chart_title', '' );
			$title = '' !== $title ? $title : $this->link_text();
			$note  = (string) wumate_get_option( 'size_chart_note', '' );

			$guide = $this->guide_html( (int) $product_id );
			$below = 'below' === wumate_get_option( 'size_chart_guide_position', 'above' );

			$content  = '<div class="wumate-size-chart' . ( '' !== $guide ? ' has-guide' : '' ) . '" style="' . esc_attr( '--wumate-size-chart-accent:' . wumate_get_color_option( 'size_chart_color', wumate_brand_colors()['purple'] ) ) . '">';
			$content .= '<h2 class="wumate-size-chart__title">' . esc_html( $title ) . '</h2>';
			if ( ! $below ) {
				$content .= $guide;
			}
			$content .= '<div class="wumate-size-chart__scroll" tabindex="0">' . wumate_table_html( $chart, 'wumate-size-chart__table' ) . '</div>';
			if ( '' !== $note ) {
				$content .= '<p class="wumate-size-chart__note">' . esc_html( $note ) . '</p>';
			}
			if ( $below ) {
				$content .= $guide;
			}
			$content .= '</div>';

			WUMATE_Popup_Engine::instance()->render( $this->popup_id( (int) $product_id ), $title, $content );
		}
	}

	// -------------------------------------------------------------------------
	// Product edit screen
	// -------------------------------------------------------------------------

	public function product_data_tab( $tabs ) {
		$tabs['wumate_size_chart'] = [
			'label'    => __( 'Size Chart', 'wumate' ),
			'target'   => 'wumate_size_chart_data',
			'class'    => [],
			'priority' => 86,
		];
		return $tabs;
	}

	public function product_data_panel(): void {
		global $post;
		$id      = $post ? (int) $post->ID : 0;
		$mode    = (string) get_post_meta( $id, self::META_MODE, true );
		$mode    = in_array( $mode, [ 'global', 'custom', 'none' ], true ) ? $mode : 'global';
		$global  = wumate_normalize_table( get_option( self::OPTION, '' ) );
		$has_gl  = wumate_table_has_content( $global );
		$product = $id ? wc_get_product( $id ) : null;
		$applies = $has_gl && ( ! $product || $this->applies_globally( $product ) );
		$cats    = wumate_get_id_list_option( 'size_chart_categories' );
		$link    = admin_url( 'admin.php?page=wumate' );

		echo '<div id="wumate_size_chart_data" class="panel woocommerce_options_panel hidden"><div class="wumate-product-panel wumate-size-chart-panel">';

		woocommerce_wp_select(
			[
				'id'          => self::META_MODE,
				'label'       => __( 'Size chart', 'wumate' ),
				'value'       => $mode,
				'options'     => [
					'global' => __( 'Global chart (Wumate settings)', 'wumate' ),
					'custom' => __( 'This product\'s own chart', 'wumate' ),
					'none'   => __( 'No size chart', 'wumate' ),
				],
				'desc_tip'    => true,
				'description' => __( 'Shown as a "Size Guide" link near the add to cart button that opens the table in a popup.', 'wumate' ),
			]
		);

		// Global.
		echo '<div class="wumate-size-chart-panel__section" data-wumate-show-when="' . esc_attr( self::META_MODE ) . '=global">';
		echo '<div class="wumate-size-chart-panel__info' . ( $applies ? '' : ' is-off' ) . '">';
		if ( ! $has_gl ) {
			echo '<p>' . esc_html__( 'No global size chart has been set up yet, so nothing is shown for this product.', 'wumate' ) . '</p>';
		} elseif ( $applies ) {
			echo '<p><strong>' . esc_html__( 'This product shows the global size chart:', 'wumate' ) . '</strong></p>';
			echo '<div class="wumate-size-chart-panel__preview">' . wumate_table_html( $global, 'wumate-size-chart-panel__table' ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped cell by cell.
		} else {
			$names = [];
			foreach ( $cats as $cat_id ) {
				$term = get_term( $cat_id, 'product_cat' );
				if ( $term && ! is_wp_error( $term ) ) {
					$names[] = $term->name;
				}
			}
			echo '<p>' . esc_html(
				sprintf(
					/* translators: %s: category names */
					__( 'The global chart only applies to these categories: %s. This product is not in them, so no size chart is shown.', 'wumate' ),
					implode( ', ', $names )
				)
			) . '</p>';
		}
		printf(
			'<p><a href="%1$s">%2$s</a></p>',
			esc_url( $link ),
			esc_html__( 'Edit the global chart (Wumate → Single Product → Size Chart)', 'wumate' )
		);
		echo '</div></div>';

		// Custom.
		echo '<div class="wumate-size-chart-panel__section" data-wumate-show-when="' . esc_attr( self::META_MODE ) . '=custom">';
		echo '<h4>' . esc_html__( 'This product\'s chart', 'wumate' ) . '</h4>';
		echo '<p>' . esc_html__( 'The first column is the row label (e.g. size). Empty rows are dropped when saving.', 'wumate' ) . '</p>';
		if ( $has_gl ) {
			printf(
				'<button type="button" class="button wumate-tb-load wumate-size-chart-panel__load" data-builder="%1$s" data-table="%2$s">%3$s</button>',
				esc_attr( self::META ),
				esc_attr( (string) wp_json_encode( $global ) ),
				esc_html__( 'Start from the global chart', 'wumate' )
			);
		}
		wumate_render_table_builder( self::META, wumate_normalize_table( get_post_meta( $id, self::META, true ) ) );
		echo '</div>';

		// None.
		echo '<div class="wumate-size-chart-panel__section" data-wumate-show-when="' . esc_attr( self::META_MODE ) . '=none">';
		echo '<div class="wumate-size-chart-panel__info is-off"><p>' . esc_html__( 'No size chart is shown for this product.', 'wumate' ) . '</p></div>';
		echo '</div>';

		// "How to measure" guide.
		$guide = 'none' === (string) get_post_meta( $id, self::META_GUIDE, true ) ? 'none' : 'global';
		echo '<div class="wumate-size-chart-panel__section" data-wumate-show-when="' . esc_attr( self::META_MODE ) . '=global,custom">';
		woocommerce_wp_select(
			[
				'id'          => self::META_GUIDE,
				'label'       => __( 'How to measure', 'wumate' ),
				'value'       => $guide,
				'options'     => [
					'global' => __( 'Show the guide (Wumate settings)', 'wumate' ),
					'none'   => __( 'Hide it for this product', 'wumate' ),
				],
				'desc_tip'    => true,
				'description' => __( 'The "How to measure" image and measurement points shown with the size table.', 'wumate' ),
			]
		);
		echo '</div>';

		wp_nonce_field( 'wumate_size_chart_product', 'wumate_size_chart_nonce' );
		echo '</div></div>';
	}

	/**
	 * @param WC_Product $product
	 */
	public function save_product( $product ): void {
		if ( ! isset( $_POST['wumate_size_chart_nonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['wumate_size_chart_nonce'] ) ), 'wumate_size_chart_product' ) ) {
			return;
		}
		$mode = sanitize_key( wp_unslash( $_POST[ self::META_MODE ] ?? 'global' ) );
		$mode = in_array( $mode, [ 'global', 'custom', 'none' ], true ) ? $mode : 'global';
		$product->update_meta_data( self::META_MODE, $mode );

		$guide = sanitize_key( wp_unslash( $_POST[ self::META_GUIDE ] ?? 'global' ) );
		if ( 'none' === $guide ) {
			$product->update_meta_data( self::META_GUIDE, 'none' );
		} else {
			$product->delete_meta_data( self::META_GUIDE );
		}

		// JSON; every cell is sanitized in wumate_normalize_table().
		$raw   = isset( $_POST[ self::META ] ) ? wp_unslash( $_POST[ self::META ] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$table = wumate_normalize_table( is_string( $raw ) ? $raw : '' );
		if ( wumate_table_has_content( $table ) ) {
			$product->update_meta_data( self::META, (string) wp_json_encode( $table ) ); // WooCommerce slashes meta itself
		} else {
			$product->delete_meta_data( self::META );
		}
	}

	// -------------------------------------------------------------------------
	// Settings
	// -------------------------------------------------------------------------

	public function raw_keys( $keys ) {
		$keys[] = self::OPTION;
		$keys[] = self::GUIDE_OPTION;
		return $keys;
	}

	public function admin_assets(): void {
		if ( wumate_is_settings_screen() ) {
			wumate_enqueue_admin_fields(); // category select
			wumate_enqueue_admin_builders();
		} elseif ( $this->is_on() && wumate_is_product_edit_screen() ) {
			wumate_enqueue_admin_builders();
		}
	}

	public function settings_tab(): string {
		return 'sizechart';
	}

	public function settings_tab_label(): string {
		return 'Size Chart';
	}

	public function settings_parent_tab(): string {
		return 'single-product';
	}

	private function fields(): array {
		return [
			[ 'id' => 'size_chart_enable', 'label' => 'Size Chart', 'type' => 'toggle', 'default' => 0, 'description' => 'A product can use its own chart or hide it (Product data → Size Chart).' ],
			[ 'id' => 'size_chart_link_text', 'label' => 'Link Text', 'type' => 'text', 'default' => '', 'placeholder' => 'Size Guide', 'depends_on' => 'size_chart_enable' ],
			[ 'id' => 'size_chart_title', 'label' => 'Popup Title', 'type' => 'text', 'default' => '', 'placeholder' => 'Size Guide', 'depends_on' => 'size_chart_enable' ],
			[ 'id' => 'size_chart_note', 'label' => 'Note Below Table', 'type' => 'text', 'default' => '', 'placeholder' => 'e.g. All measurements are in cm.', 'depends_on' => 'size_chart_enable' ],
			[
				'id'         => 'size_chart_position',
				'label'      => 'Link Position',
				'type'       => 'select',
				'default'    => 'before',
				'options'    => [ 'before' => 'Above Add to Cart', 'after' => 'Below Add to Cart' ],
				'depends_on' => 'size_chart_enable',
			],
			[ 'id' => 'size_chart_color', 'label' => 'Accent Color', 'type' => 'color', 'default' => wumate_brand_colors()['purple'], 'depends_on' => 'size_chart_enable' ],
		];
	}

	/** "How to measure" guide fields (rendered below the size table). */
	private function guide_fields(): array {
		return [
			[ 'id' => 'size_chart_guide_title', 'label' => 'How to Measure: Title', 'type' => 'text', 'default' => '', 'placeholder' => 'How to Measure', 'depends_on' => 'size_chart_enable' ],
			[ 'id' => 'size_chart_guide_image', 'label' => 'How to Measure: Image', 'type' => 'image', 'default' => 0, 'depends_on' => 'size_chart_enable', 'description' => 'e.g. a body or garment with the measuring points marked. Shown beside the measurements.' ],
			[
				'id'         => 'size_chart_guide_position',
				'label'      => 'How to Measure: Position',
				'type'       => 'select',
				'default'    => 'above',
				'options'    => [ 'above' => 'Above the size table', 'below' => 'Below the size table' ],
				'depends_on' => 'size_chart_enable',
			],
		];
	}

	public function register_settings( string $option_group, string $prefix ): void {
		wumate_register_settings_fields( $option_group, $this->fields() );
		wumate_register_settings_fields( $option_group, $this->guide_fields() );
		register_setting(
			$option_group,
			self::GUIDE_OPTION,
			[
				'type'              => 'string',
				'sanitize_callback' => [ $this, 'sanitize_points' ],
				'default'           => '',
			]
		);
		register_setting(
			$option_group,
			self::OPTION,
			[
				'type'              => 'string',
				'sanitize_callback' => [ $this, 'sanitize_option' ],
				'default'           => '',
			]
		);
		register_setting(
			$option_group,
			'wumate_size_chart_categories',
			[
				'type'              => 'string',
				'sanitize_callback' => [ __CLASS__, 'sanitize_terms' ],
				'default'           => '',
			]
		);
	}

	public function render_settings(): void {
		wumate_render_settings_fields( $this->fields() );

		$selected = wumate_get_id_list_option( 'size_chart_categories' );
		$terms    = get_terms( [ 'taxonomy' => 'product_cat', 'hide_empty' => false ] );

		echo '<table class="form-table"><tbody>';

		echo '<tr><th scope="row">' . esc_html__( 'Global Chart Applies To', 'wumate' ) . '</th><td>';
		echo '<div class="wooast_field" data-depends-on="wumate_size_chart_enable" data-depends-val="1">';
		printf( '<input type="hidden" name="wumate_size_chart_categories" id="wumate_size_chart_categories" value="%s" />', esc_attr( implode( ',', $selected ) ) );
		printf(
			'<select class="wc-enhanced-select wumate-product-search" multiple="multiple" style="width:100%%;min-width:260px" data-wumate-target="wumate_size_chart_categories" data-placeholder="%1$s" aria-label="%2$s">',
			esc_attr__( 'All products', 'wumate' ),
			esc_attr__( 'Global Chart Applies To', 'wumate' )
		);
		if ( ! is_wp_error( $terms ) ) {
			foreach ( $terms as $term ) {
				printf( '<option value="%1$d"%2$s>%3$s</option>', (int) $term->term_id, selected( in_array( (int) $term->term_id, $selected, true ), true, false ), esc_html( $term->name ) );
			}
		}
		echo '</select></div><p class="description">' . esc_html__( 'Leave empty for all products. Sub-categories are included.', 'wumate' ) . '</p></td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Global Size Table', 'wumate' ) . '</th><td>';
		echo '<div class="wooast_field" data-depends-on="wumate_size_chart_enable" data-depends-val="1">';
		wumate_render_table_builder( self::OPTION, wumate_normalize_table( get_option( self::OPTION, '' ) ) );
		echo '</div><p class="description">' . esc_html__( 'The first column is the row label (e.g. size). Empty rows are dropped when saving.', 'wumate' ) . '</p></td></tr>';

		echo '</tbody></table>';

		// "How to measure" guide.
		wumate_render_settings_fields( $this->guide_fields() );

		echo '<table class="form-table"><tbody><tr><th scope="row">' . esc_html__( 'How to Measure: Measurements', 'wumate' ) . '</th><td>';
		echo '<div class="wooast_field" data-depends-on="wumate_size_chart_enable" data-depends-val="1" style="display:none"></div>';
		echo '<p class="description">' . esc_html__( 'Optional. Shown with the size table of every product (a product can hide it). Leave the image and measurements empty to show only the table. Drag to reorder.', 'wumate' ) . '</p>';
		wumate_render_repeater(
			[
				'name'   => self::GUIDE_OPTION,
				'prefix' => 'measure',
				'items'  => self::normalize_points( get_option( self::GUIDE_OPTION, '' ) ),
				'add'    => __( 'Add measurement', 'wumate' ),
				'fields' => [
					[ 'key' => 'name', 'label' => __( 'Name', 'wumate' ), 'type' => 'text', 'title' => true, 'default' => '', 'description' => __( 'e.g. Chest width', 'wumate' ) ],
					[ 'key' => 'desc', 'label' => __( 'How to measure it', 'wumate' ), 'type' => 'textarea', 'default' => '', 'description' => __( 'e.g. Measure around the fullest part of your chest, keeping the tape level.', 'wumate' ) ],
				],
			]
		);
		echo '</td></tr></tbody></table>';
	}
}

endif;
