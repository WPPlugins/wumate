<?php
/**
 * Terms & Conditions label editor.
 *
 * Replaces WooCommerce's terms text at checkout with custom HTML (links
 * allowed; [terms] and [privacy_policy] become links to those pages).
 *
 * Classic checkout: woocommerce_get_terms_and_conditions_checkbox_text —
 * WooCommerce shows the checkbox only when a Terms page is set
 * (WooCommerce → Settings → Advanced → Page setup).
 * Checkout block: the Terms block's text attribute (data-text), optionally
 * with a checkbox the customer must tick.
 *
 * @package Wumate
 * @since   1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! class_exists( 'WUMATE_Terms_Label' ) ) :

class WUMATE_Terms_Label implements WUMATE_Settings_Provider {

	const OPTION = 'wumate_terms_label_html';

	public function __construct() {
		WUMATE_Settings_Registry::instance()->add_provider( $this );

		add_filter( 'wumate_raw_setting_keys', [ $this, 'raw_keys' ] );

		if ( is_admin() || '1' !== (string) wumate_get_option( 'terms_label_enable', '0' ) || '' === $this->label() ) {
			return;
		}

		add_filter( 'woocommerce_get_terms_and_conditions_checkbox_text', [ $this, 'classic_text' ], 20 );
		add_filter( 'render_block_woocommerce/checkout-terms-block', [ $this, 'block_text' ], 20 );
	}

	private function label(): string {
		return trim( (string) get_option( self::OPTION, '' ) );
	}

	/**
	 * Label HTML with [terms] / [privacy_policy] replaced by page links.
	 */
	public function label_html(): string {
		$html = wp_kses_post( $this->label() );
		return function_exists( 'wc_replace_policy_page_link_placeholders' ) ? wc_replace_policy_page_link_placeholders( $html ) : $html;
	}

	public function classic_text( $text ) {
		// WooCommerce prints this through wp_kses_post() and replaces the placeholders itself.
		return wp_kses_post( $this->label() );
	}

	public function block_text( $content ) {
		if ( ! class_exists( 'WP_HTML_Tag_Processor' ) ) {
			return $content;
		}
		$tags = new WP_HTML_Tag_Processor( (string) $content );
		if ( $tags->next_tag( [ 'class_name' => 'wp-block-woocommerce-checkout-terms-block' ] ) ) {
			$tags->set_attribute( 'data-text', $this->label_html() );
			if ( '1' === (string) wumate_get_option( 'terms_label_checkbox', '0' ) ) {
				$tags->set_attribute( 'data-checkbox', 'true' );
			}
			return $tags->get_updated_html();
		}
		return $content;
	}

	// -------------------------------------------------------------------------
	// Settings
	// -------------------------------------------------------------------------

	public function raw_keys( $keys ) {
		$keys[] = self::OPTION;
		return $keys;
	}

	public static function sanitize_label( $value ): string {
		return wp_kses_post( (string) $value );
	}

	public function settings_tab(): string {
		return 'termslabel';
	}

	public function settings_tab_label(): string {
		return 'Terms Label';
	}

	public function settings_parent_tab(): string {
		return 'general';
	}

	private function fields(): array {
		$no_terms = function_exists( 'wc_terms_and_conditions_page_id' ) && ! wc_terms_and_conditions_page_id();
		return [
			[
				'id'          => 'terms_label_enable',
				'label'       => 'Custom Terms Label',
				'type'        => 'toggle',
				'default'     => 0,
				'description' => $no_terms ? 'Note: no Terms and conditions page is set (WooCommerce → Settings → Advanced). The classic checkout shows the terms checkbox only when one is set.' : '',
			],
			[ 'id' => 'terms_label_checkbox', 'label' => 'Checkbox in Checkout Block', 'type' => 'toggle', 'default' => 0, 'description' => 'Customers must tick it to place the order (Checkout block). The classic checkout always shows a checkbox.', 'depends_on' => 'terms_label_enable' ],
		];
	}

	public function register_settings( string $option_group, string $prefix ): void {
		wumate_register_settings_fields( $option_group, $this->fields() );
		register_setting( $option_group, self::OPTION, [ 'type' => 'string', 'sanitize_callback' => [ __CLASS__, 'sanitize_label' ], 'default' => '' ] );
	}

	public function render_settings(): void {
		wumate_render_settings_fields( $this->fields() );
		echo '<table class="form-table"><tbody><tr><th scope="row"><label for="' . esc_attr( self::OPTION ) . '">' . esc_html__( 'Label (HTML)', 'wumate' ) . '</label></th><td>';
		echo '<div class="wooast_field" data-depends-on="wumate_terms_label_enable" data-depends-val="1">';
		printf(
			'<textarea name="%1$s" id="%1$s" rows="3" class="large-text" placeholder="%2$s">%3$s</textarea>',
			esc_attr( self::OPTION ),
			esc_attr( 'I agree to the [terms] and the <a href="/returns/">returns policy</a>.' ),
			esc_textarea( (string) get_option( self::OPTION, '' ) )
		);
		echo '</div><p class="description">' . esc_html__( 'Links are allowed. [terms] and [privacy_policy] become links to those pages.', 'wumate' ) . '</p></td></tr></tbody></table>';
	}
}

endif;
