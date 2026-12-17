<?php
/**
 * Custom Product Tabs.
 *
 * Adds any number of custom tabs next to WooCommerce's own tabs
 * (Description, Additional information, Reviews). Each tab has a label,
 * rich text content (shortcodes allowed), a priority (order) and an on/off
 * switch. Stored as JSON in wumate_product_tabs_items. Each product can use
 * these global tabs, add its own, use only its own, or show none
 * (Product data → Custom Tabs; meta _wumate_tabs_mode / _wumate_tabs_items).
 *
 * Uses the woocommerce_product_tabs filter, which classic themes and the
 * block themes' Product Details block both read.
 *
 * @package Wumate
 * @since   1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! class_exists( 'WUMATE_Product_Tabs' ) ) :

class WUMATE_Product_Tabs implements WUMATE_Settings_Provider {

	const OPTION    = 'wumate_product_tabs_items';
	const META      = '_wumate_tabs_items';
	const META_MODE = '_wumate_tabs_mode';
	const MAX_ITEMS = 20;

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

		add_filter( 'woocommerce_product_tabs', [ $this, 'add_tabs' ], 30 );
	}

	private function is_on(): bool {
		return '1' === (string) wumate_get_option( 'product_tabs_enable', '0' );
	}

	// -------------------------------------------------------------------------
	// Data
	// -------------------------------------------------------------------------

	/**
	 * Normalized tab list.
	 *
	 * @param mixed $raw JSON or array (defaults to the saved option).
	 * @return array<int, array{id: string, title: string, content: string, priority: int, on: int}>
	 */
	public static function items( $raw = null ): array {
		$raw   = null === $raw ? get_option( self::OPTION, '' ) : $raw;
		$items = [];

		foreach ( array_slice( wumate_decode_json_list( $raw ), 0, self::MAX_ITEMS ) as $item ) {
			$priority = isset( $item['priority'] ) ? (int) $item['priority'] : 50;
			$items[]  = [
				'id'       => wumate_sanitize_item_id( $item['id'] ?? '', 'tab' ),
				'title'    => sanitize_text_field( (string) ( $item['title'] ?? '' ) ),
				'content'  => wp_kses_post( (string) ( $item['content'] ?? '' ) ),
				'priority' => max( 1, min( 999, $priority ) ),
				'on'       => empty( $item['on'] ) ? 0 : 1,
			];
		}
		return $items;
	}

	/**
	 * Tabs for a product (global and/or its own, per the product's mode),
	 * each with a 'key' unique on the page.
	 *
	 * @return array[]
	 */
	public function product_items( int $product_id ): array {
		$mode   = $product_id ? (string) get_post_meta( $product_id, self::META_MODE, true ) : '';
		$global = array_map(
			static function ( $i ) {
				$i['key'] = 'wumate_' . str_replace( '-', '_', $i['id'] );
				return $i;
			},
			self::items()
		);
		$own = $product_id ? array_map(
			static function ( $i ) {
				$i['key'] = 'wumate_p_' . str_replace( '-', '_', $i['id'] );
				return $i;
			},
			self::items( get_post_meta( $product_id, self::META, true ) )
		) : [];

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

		/**
		 * Filter the custom tabs shown for a product.
		 *
		 * @param array[] $items      [ id, key, title, content, priority, on ].
		 * @param int     $product_id Product ID.
		 */
		return (array) apply_filters( 'wumate_product_tabs', $items, $product_id );
	}

	private function current_product_id(): int {
		global $product;
		return $product instanceof WC_Product ? $product->get_id() : (int) get_queried_object_id();
	}

	public function sanitize_option( $value ): string {
		return (string) wp_json_encode( self::items( is_string( $value ) ? $value : '' ) );
	}

	// -------------------------------------------------------------------------
	// Frontend
	// -------------------------------------------------------------------------

	public function add_tabs( $tabs ) {
		$tabs = is_array( $tabs ) ? $tabs : [];

		foreach ( $this->product_items( $this->current_product_id() ) as $item ) {
			$empty = '' === trim( wp_strip_all_tags( $item['content'], true ) )
				&& false === strpos( $item['content'], '[' )     // shortcode
				&& false === stripos( $item['content'], '<img' ); // image only
			if ( ! $item['on'] || '' === $item['title'] || $empty ) {
				continue;
			}
			$tabs[ $item['key'] ] = [
				'title'      => $item['title'],
				'priority'   => $item['priority'],
				'callback'   => [ $this, 'render_tab' ],
				// The Product Details block re-indexes tabs, so the tab carries its id.
				'wumate_tab' => $item['key'],
			];
		}
		return $tabs;
	}

	/**
	 * Tab panel content.
	 *
	 * @param string|int $key Tab key (numeric inside the Product Details block).
	 * @param array      $tab Tab data.
	 */
	public function render_tab( $key = '', $tab = [] ): void {
		$id = is_array( $tab ) ? (string) ( $tab['wumate_tab'] ?? '' ) : '';
		foreach ( $this->product_items( $this->current_product_id() ) as $item ) {
			if ( $item['key'] === $id ) {
				echo '<div class="wumate-product-tab wumate-product-tab--' . esc_attr( $item['id'] ) . '">';
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- stored with wp_kses_post(); formatted + shortcodes.
				echo wumate_rich_text( $item['content'] );
				echo '</div>';
				return;
			}
		}
	}

	// -------------------------------------------------------------------------
	// Admin
	// -------------------------------------------------------------------------

	public function raw_keys( $keys ) {
		$keys[] = self::OPTION;
		return $keys;
	}

	public function admin_assets(): void {
		if ( wumate_is_settings_screen() || ( $this->is_on() && wumate_is_product_edit_screen() ) ) {
			wumate_enqueue_admin_builders();
		}
	}

	private function repeater_args( string $name, array $items ): array {
		return [
			'name'   => $name,
			'prefix' => 'tab',
			'items'  => $items,
			'add'    => __( 'Add tab', 'wumate' ),
			'fields' => [
				[ 'key' => 'title', 'label' => __( 'Tab label', 'wumate' ), 'type' => 'text', 'title' => true, 'default' => '' ],
				[ 'key' => 'content', 'label' => __( 'Content', 'wumate' ), 'type' => 'rich', 'default' => '' ],
				[ 'key' => 'priority', 'label' => __( 'Priority (order)', 'wumate' ), 'type' => 'number', 'min' => 1, 'max' => 999, 'default' => 50 ],
				[ 'key' => 'on', 'label' => __( 'Enabled', 'wumate' ), 'type' => 'checkbox', 'default' => 1 ],
			],
		];
	}

	// Product edit screen ----------------------------------------------------

	public function product_data_tab( $tabs ) {
		$tabs['wumate_tabs'] = [
			'label'    => __( 'Custom Tabs', 'wumate' ),
			'target'   => 'wumate_tabs_data',
			'class'    => [],
			'priority' => 84,
		];
		return $tabs;
	}

	public function product_data_panel(): void {
		global $post;
		$id   = $post ? (int) $post->ID : 0;
		$mode = (string) get_post_meta( $id, self::META_MODE, true );

		echo '<div id="wumate_tabs_data" class="panel woocommerce_options_panel hidden"><div class="wumate-product-panel">';
		woocommerce_wp_select(
			[
				'id'      => self::META_MODE,
				'label'   => __( 'Custom tabs for this product', 'wumate' ),
				'value'   => '' !== $mode ? $mode : 'global',
				'options' => [
					'global' => __( 'Global tabs (Wumate settings)', 'wumate' ),
					'append' => __( 'Global tabs + this product\'s tabs', 'wumate' ),
					'custom' => __( 'Only this product\'s tabs', 'wumate' ),
					'none'   => __( 'No custom tabs', 'wumate' ),
				],
			]
		);
		echo '<p class="form-field"><strong>' . esc_html__( 'This product\'s tabs', 'wumate' ) . '</strong></p>';
		wumate_render_repeater( $this->repeater_args( self::META, self::items( get_post_meta( $id, self::META, true ) ) ) );
		wp_nonce_field( 'wumate_tabs_product', 'wumate_tabs_nonce' );
		echo '</div></div>';
	}

	/**
	 * @param WC_Product $product
	 */
	public function save_product( $product ): void {
		if ( ! isset( $_POST['wumate_tabs_nonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['wumate_tabs_nonce'] ) ), 'wumate_tabs_product' ) ) {
			return;
		}
		$mode = sanitize_key( wp_unslash( $_POST[ self::META_MODE ] ?? 'global' ) );
		$mode = in_array( $mode, [ 'global', 'append', 'custom', 'none' ], true ) ? $mode : 'global';
		$product->update_meta_data( self::META_MODE, $mode );

		// JSON; every field is sanitized in items().
		$raw   = isset( $_POST[ self::META ] ) ? wp_unslash( $_POST[ self::META ] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$items = self::items( is_string( $raw ) ? $raw : '[]' );
		if ( $items ) {
			$product->update_meta_data( self::META, (string) wp_json_encode( $items ) ); // WooCommerce slashes meta itself
		} else {
			$product->delete_meta_data( self::META );
		}
	}

	public function settings_tab(): string {
		return 'producttabs';
	}

	public function settings_tab_label(): string {
		return 'Custom Tabs';
	}

	public function settings_parent_tab(): string {
		return 'single-product';
	}

	private function fields(): array {
		return [
			[ 'id' => 'product_tabs_enable', 'label' => 'Custom Product Tabs', 'type' => 'toggle', 'default' => 0, 'description' => 'Adds your tabs next to Description, Additional information and Reviews. Each product can add its own or hide them (Product data → Custom Tabs).' ],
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

		echo '<table class="form-table"><tbody><tr><th scope="row">' . esc_html__( 'Tabs', 'wumate' ) . '</th><td>';
		echo '<div class="wooast_field" data-depends-on="wumate_product_tabs_enable" data-depends-val="1" style="display:none"></div>';
		echo '<p class="description">' . esc_html__( 'Drag to reorder in this list; on the product page tabs are ordered by Priority (WooCommerce: Description 10, Additional information 20, Reviews 30). Content supports shortcodes.', 'wumate' ) . '</p>';

		wumate_render_repeater( $this->repeater_args( self::OPTION, self::items() ) );
		echo '</td></tr></tbody></table>';
	}
}

endif;
