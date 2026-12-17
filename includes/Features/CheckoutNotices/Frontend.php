<?php
/**
 * Checkout Notices.
 *
 * Custom HTML notices (info / warning / success) above or below the
 * checkout form. Classic checkout: woocommerce_before/after_checkout_form.
 * Checkout block: before/after the block (its inside renders in the browser).
 *
 * Stored as JSON in wumate_checkout_notices_items.
 *
 * @package Wumate
 * @since   1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! class_exists( 'WUMATE_Checkout_Notices' ) ) :

class WUMATE_Checkout_Notices implements WUMATE_Settings_Provider {

	const OPTION    = 'wumate_checkout_notices_items';
	const MAX_ITEMS = 20;

	/** @var array<string, bool> Positions printed. */
	private $printed = [];

	public function __construct() {
		WUMATE_Settings_Registry::instance()->add_provider( $this );

		add_filter( 'wumate_raw_setting_keys', [ $this, 'raw_keys' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'admin_assets' ], 20 );

		if ( is_admin() || '1' !== (string) wumate_get_option( 'checkout_notices_enable', '0' ) ) {
			return;
		}

		add_action( 'woocommerce_before_checkout_form', [ $this, 'render_above' ], 5 );
		add_action( 'woocommerce_after_checkout_form', [ $this, 'render_below' ], 5 );
		add_filter( 'render_block_woocommerce/checkout', [ $this, 'around_block' ], 10, 2 );
	}

	public static function items( $raw = null ): array {
		$raw   = null === $raw ? get_option( self::OPTION, '' ) : $raw;
		$items = [];
		foreach ( array_slice( wumate_decode_json_list( $raw ), 0, self::MAX_ITEMS ) as $item ) {
			$type     = (string) ( $item['type'] ?? 'info' );
			$items[] = [
				'id'       => wumate_sanitize_item_id( $item['id'] ?? '', 'notice' ),
				'text'     => wp_kses_post( (string) ( $item['text'] ?? '' ) ),
				'type'     => in_array( $type, [ 'info', 'warning', 'success' ], true ) ? $type : 'info',
				'position' => 'below' === ( $item['position'] ?? '' ) ? 'below' : 'above',
				'on'       => empty( $item['on'] ) ? 0 : 1,
			];
		}
		return $items;
	}

	public function sanitize_option( $value ): string {
		return (string) wp_json_encode( self::items( is_string( $value ) ? $value : '' ) );
	}

	private function html( string $position ): string {
		if ( isset( $this->printed[ $position ] ) ) {
			return '';
		}
		$this->printed[ $position ] = true;

		$html = '';
		foreach ( self::items() as $n ) {
			if ( $n['on'] && $position === $n['position'] && '' !== trim( wp_strip_all_tags( $n['text'] ) ) ) {
				$html .= wumate_notice_html( $n['text'], $n['type'] );
			}
		}
		if ( '' === $html ) {
			return '';
		}
		wp_enqueue_style( 'wumate-cart-notices', WUMATE_URL . 'assets/public/css/wumate-cart-notices.css', [], WUMATE_VERSION );
		return '<div class="wumate-checkout-notices wumate-checkout-notices--' . esc_attr( $position ) . '">' . $html . '</div>';
	}

	public function render_above(): void {
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from kses-filtered notices.
		echo $this->html( 'above' );
	}

	public function render_below(): void {
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from kses-filtered notices.
		echo $this->html( 'below' );
	}

	public function around_block( $content, $parsed_block = [] ) {
		if ( 'woocommerce/checkout' !== ( $parsed_block['blockName'] ?? '' ) ) {
			return $content;
		}
		return $this->html( 'above' ) . $content . $this->html( 'below' );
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
			wumate_enqueue_admin_builders();
		}
	}

	public function settings_tab(): string {
		return 'checkoutnotices';
	}

	public function settings_tab_label(): string {
		return 'Checkout Notices';
	}

	public function settings_parent_tab(): string {
		return 'general';
	}

	private function fields(): array {
		return [
			[ 'id' => 'checkout_notices_enable', 'label' => 'Checkout Notices', 'type' => 'toggle', 'default' => 0 ],
		];
	}

	public function register_settings( string $option_group, string $prefix ): void {
		wumate_register_settings_fields( $option_group, $this->fields() );
		register_setting( $option_group, self::OPTION, [ 'type' => 'string', 'sanitize_callback' => [ $this, 'sanitize_option' ], 'default' => '' ] );
	}

	public function render_settings(): void {
		wumate_render_settings_fields( $this->fields() );
		echo '<table class="form-table"><tbody><tr><th scope="row">' . esc_html__( 'Notices', 'wumate' ) . '</th><td>';
		echo '<div class="wooast_field" data-depends-on="wumate_checkout_notices_enable" data-depends-val="1" style="display:none"></div>';
		wumate_render_repeater(
			[
				'name'   => self::OPTION,
				'prefix' => 'notice',
				'items'  => self::items(),
				'add'    => __( 'Add notice', 'wumate' ),
				'fields' => [
					[ 'key' => 'text', 'label' => __( 'Notice (HTML allowed)', 'wumate' ), 'type' => 'textarea', 'title' => true, 'default' => '' ],
					[ 'key' => 'type', 'label' => __( 'Type', 'wumate' ), 'type' => 'select', 'default' => 'info', 'options' => [ 'info' => __( 'Info (blue)', 'wumate' ), 'warning' => __( 'Warning (amber)', 'wumate' ), 'success' => __( 'Success (green)', 'wumate' ) ] ],
					[ 'key' => 'position', 'label' => __( 'Position', 'wumate' ), 'type' => 'select', 'default' => 'above', 'options' => [ 'above' => __( 'Above the checkout form', 'wumate' ), 'below' => __( 'Below the checkout form', 'wumate' ) ] ],
					[ 'key' => 'on', 'label' => __( 'Enabled', 'wumate' ), 'type' => 'checkbox', 'default' => 1 ],
				],
			]
		);
		echo '</td></tr></tbody></table>';
	}
}

endif;
