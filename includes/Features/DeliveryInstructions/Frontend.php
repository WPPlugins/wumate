<?php
/**
 * Delivery Instructions field.
 *
 * Optional (or required) delivery notes at checkout, saved to the order
 * (meta _wumate_delivery_instructions, through WC_Order CRUD, so it works
 * with HPOS) and shown on the order edit screen and in order emails.
 *
 * Classic checkout: a textarea in the chosen section (order notes area,
 * billing or shipping). Checkout block: WooCommerce's additional checkout
 * field API — a single-line text field in the order section (the block
 * supports text, select, checkbox and date fields only, and no placeholder).
 *
 * Multi-vendor sub-orders (Dokan, YITH Multi Vendor, MultiVendorX split an
 * order per vendor) show the parent order's instructions; Dokan sub-orders
 * also get a copy. Vendor dashboards: Dokan, WCFM and WC Vendors order
 * pages show them.
 *
 * @package Wumate
 * @since   1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! class_exists( 'WUMATE_Delivery_Instructions' ) ) :

class WUMATE_Delivery_Instructions implements WUMATE_Settings_Provider {

	const META     = '_wumate_delivery_instructions';
	const KEY      = 'wumate_delivery_instructions';
	const BLOCK_ID = 'wumate/delivery-instructions';
	const MAX_LEN  = 1000;

	/** @var WC_Order|null Order whose WC Vendors order details are rendering. */
	private $wcv_order = null;

	public function __construct() {
		WUMATE_Settings_Registry::instance()->add_provider( $this );

		if ( '1' !== (string) wumate_get_option( 'di_enable', '0' ) ) {
			return;
		}

		// Classic checkout.
		add_filter( 'woocommerce_checkout_fields', [ $this, 'add_classic_field' ], 20 );
		add_action( 'woocommerce_checkout_create_order', [ $this, 'save_classic' ], 20, 2 );

		// Checkout block.
		if ( did_action( 'woocommerce_init' ) ) {
			$this->register_block_field();
		} else {
			add_action( 'woocommerce_init', [ $this, 'register_block_field' ] );
		}
		add_action( 'woocommerce_set_additional_field_value', [ $this, 'save_block' ], 10, 4 );

		// Display.
		add_action( 'woocommerce_admin_order_data_after_shipping_address', [ $this, 'admin_display' ] );
		add_filter( 'woocommerce_email_order_meta_fields', [ $this, 'email_field' ], 20, 3 );
		// Thank-you page and My Account → order view.
		add_action( 'woocommerce_order_details_after_order_table', [ $this, 'customer_display' ], 20 );

		// Multi-vendor sub-orders (Dokan).
		add_action( 'dokan_checkout_update_order_meta', [ $this, 'copy_to_sub_order' ], 20, 1 );
		add_action( 'dokan_order_detail_after_order_general_details', [ $this, 'dokan_vendor_display' ] );
		// WCFM Marketplace store manager → order details (one shared order, no sub-orders).
		add_action( 'wcfm_order_details_after_shipping_address', [ $this, 'wcfm_vendor_display' ] );
		// WC Vendors dashboard → order details (its hooks pass no order, so it is
		// taken from the template arguments).
		add_action( 'woocommerce_before_template_part', [ $this, 'wcv_capture_order' ], 10, 4 );
		add_action( 'wcvendors_order_after_items_detail', [ $this, 'wcv_vendor_display' ] );
	}

	/**
	 * The order's instructions; a multi-vendor sub-order without its own
	 * falls back to its parent order's.
	 */
	private function value( WC_Order $order ): string {
		$value = (string) $order->get_meta( self::META );
		if ( '' === $value && $order->get_parent_id() ) {
			$parent = wc_get_order( $order->get_parent_id() );
			if ( $parent instanceof WC_Order ) {
				$value = (string) $parent->get_meta( self::META );
			}
		}
		return $value;
	}

	/**
	 * Dokan sub-order created: copy the parent's instructions to it.
	 *
	 * @param int $order_id Sub-order ID (Dokan also fires this for the parent).
	 */
	public function copy_to_sub_order( $order_id ): void {
		$order = wc_get_order( absint( $order_id ) );
		if ( ! $order instanceof WC_Order || ! $order->get_parent_id() || '' !== (string) $order->get_meta( self::META ) ) {
			return;
		}
		$value = $this->value( $order );
		if ( '' !== $value ) {
			$order->update_meta_data( self::META, $value );
			$order->save_meta_data();
		}
	}

	/**
	 * Dokan vendor dashboard → order details (same panel markup as Dokan's own).
	 *
	 * @param WC_Order $order
	 */
	public function dokan_vendor_display( $order ): void {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$value = $this->value( $order );
		if ( '' === $value ) {
			return;
		}
		printf(
			'<div class="wumate-order-delivery-instructions" style="width:100%%"><div class="dokan-panel dokan-panel-default"><div class="dokan-panel-heading"><strong>%1$s</strong></div><div class="dokan-panel-body">%2$s</div></div></div>',
			esc_html( $this->label() ),
			nl2br( esc_html( $value ) )
		);
	}

	private function label(): string {
		$label = (string) wumate_get_option( 'di_label', '' );
		return '' !== $label ? $label : __( 'Delivery instructions', 'wumate' );
	}

	private function required(): bool {
		return '1' === (string) wumate_get_option( 'di_required', '0' );
	}

	// -------------------------------------------------------------------------
	// Classic checkout
	// -------------------------------------------------------------------------

	public function add_classic_field( $fields ) {
		$position = (string) wumate_get_option( 'di_position', 'order' );
		$position = in_array( $position, [ 'order', 'billing', 'shipping' ], true ) ? $position : 'order';

		// The order notes area is not printed when order notes are turned off.
		if ( 'order' === $position && ! apply_filters( 'woocommerce_enable_order_notes_field', 'yes' === get_option( 'woocommerce_enable_order_comments', 'yes' ) ) ) {
			$position = 'billing';
		}

		$placeholder = (string) wumate_get_option( 'di_placeholder', '' );

		$fields[ $position ][ self::KEY ] = [
			'type'              => 'textarea',
			'label'             => $this->label(),
			'placeholder'       => '' !== $placeholder ? $placeholder : __( 'e.g. Leave the parcel at the back door', 'wumate' ),
			'required'          => $this->required(),
			'class'             => [ 'form-row-wide', 'wumate-delivery-instructions' ],
			'priority'          => 'order' === $position ? 20 : 999,
			'custom_attributes' => [ 'maxlength' => (string) self::MAX_LEN ],
		];
		return $fields;
	}

	/**
	 * @param WC_Order $order
	 * @param array    $data  Posted checkout data.
	 */
	public function save_classic( $order, $data ): void {
		$value = isset( $data[ self::KEY ] ) ? $this->clean( (string) $data[ self::KEY ] ) : '';
		if ( '' !== $value ) {
			$order->update_meta_data( self::META, $value );
		}
	}

	private function clean( string $value ): string {
		return mb_substr( sanitize_textarea_field( $value ), 0, self::MAX_LEN );
	}

	// -------------------------------------------------------------------------
	// Checkout block
	// -------------------------------------------------------------------------

	public function register_block_field(): void {
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			return;
		}
		try {
			woocommerce_register_additional_checkout_field(
				[
					'id'                => self::BLOCK_ID,
					'label'             => $this->label(),
					'optionalLabel'     => $this->label() . ' ' . __( '(optional)', 'wumate' ),
					'location'          => 'order',
					'type'              => 'text',
					'required'          => $this->required(),
					'attributes'        => [ 'maxLength' => self::MAX_LEN ],
					'sanitize_callback' => function ( $value ) {
						return $this->clean( (string) $value );
					},
				]
			);
		} catch ( \Throwable $e ) {
			// Field API unavailable or ID already registered: the classic field still works.
			return;
		}
	}

	/**
	 * Mirror the block field into Wumate's own meta key, so every order
	 * (classic or block) has the value in one place.
	 */
	public function save_block( $key, $value, $group, $wc_object ): void {
		if ( self::BLOCK_ID !== $key || ! $wc_object instanceof WC_Order ) {
			return;
		}
		$value = $this->clean( (string) $value );
		if ( '' !== $value ) {
			$wc_object->update_meta_data( self::META, $value );
		} else {
			$wc_object->delete_meta_data( self::META );
		}
	}

	/**
	 * WCFM store manager → order details, below the shipping address (same
	 * markup as WCFM's "Customer Provided Note").
	 *
	 * @param WC_Order $order
	 */
	public function wcfm_vendor_display( $order ): void {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$value = $this->value( $order );
		if ( '' === $value ) {
			return;
		}
		printf(
			'<p class="wumate-order-delivery-instructions"><strong>%1$s:</strong> %2$s</p>',
			esc_html( $this->label() ),
			nl2br( esc_html( $value ) )
		);
	}

	/**
	 * Remember the order of WC Vendors' order_details.php template.
	 */
	public function wcv_capture_order( $template_name, $template_path = '', $located = '', $args = [] ): void {
		if ( 'order_details.php' === $template_name && false !== strpos( (string) $template_path, 'wc-vendors' ) ) {
			$order           = is_array( $args ) ? ( $args['order'] ?? null ) : null;
			$this->wcv_order = $order instanceof WC_Order ? $order : null;
		}
	}

	/**
	 * WC Vendors dashboard → order details, after the items (same markup as
	 * its "Customer note").
	 */
	public function wcv_vendor_display(): void {
		$order           = $this->wcv_order;
		$this->wcv_order = null;
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$value = $this->value( $order );
		if ( '' === $value ) {
			return;
		}
		printf(
			'<div class="wcv-cols-group wcv-horizontal-gutters wumate-order-delivery-instructions"><div class="all-100"><h4>%1$s</h4><div class="customer-note">%2$s</div></div></div>',
			esc_html( $this->label() ),
			nl2br( esc_html( $value ) )
		);
	}

	// -------------------------------------------------------------------------
	// Display
	// -------------------------------------------------------------------------

	/**
	 * @param WC_Order $order
	 */
	public function admin_display( $order ): void {
		// Block checkout orders: WooCommerce already shows (and lets you edit)
		// its additional field on this screen.
		if ( ! $order instanceof WC_Order || $this->is_block_order( $order ) ) {
			return;
		}
		$value = $this->value( $order );
		if ( '' === $value ) {
			return;
		}
		printf(
			'<div class="wumate-order-delivery-instructions" style="clear:both;padding-top:8px"><h3>%1$s</h3><p>%2$s</p></div>',
			esc_html( $this->label() ),
			nl2br( esc_html( $value ) )
		);
	}

	/**
	 * Placed through the Checkout block (WooCommerce displays its own field).
	 * Sub-orders don't carry the block field, so Wumate shows the value there.
	 */
	private function is_block_order( WC_Order $order ): bool {
		return '' !== (string) $order->get_meta( '_wc_other/' . self::BLOCK_ID );
	}

	/**
	 * Customer-facing order details (classic orders; the block's own field is
	 * shown by WooCommerce).
	 *
	 * @param WC_Order $order
	 */
	public function customer_display( $order ): void {
		if ( ! $order instanceof WC_Order || $this->is_block_order( $order ) ) {
			return;
		}
		$value = $this->value( $order );
		if ( '' === $value ) {
			return;
		}
		printf(
			'<section class="woocommerce-order-delivery-instructions wumate-order-delivery-instructions"><h2 class="woocommerce-column__title">%1$s</h2><p>%2$s</p></section>',
			esc_html( $this->label() ),
			nl2br( esc_html( $value ) )
		);
	}

	/**
	 * Order emails (classic orders; the block's own field is added by WooCommerce).
	 */
	public function email_field( $fields, $sent_to_admin = false, $order = null ) {
		if ( ! $order instanceof WC_Order || $this->is_block_order( $order ) ) {
			return $fields;
		}
		$value = $this->value( $order );
		if ( '' !== $value ) {
			$fields[ self::KEY ] = [ 'label' => $this->label(), 'value' => $value ];
		}
		return $fields;
	}

	// -------------------------------------------------------------------------
	// Settings
	// -------------------------------------------------------------------------

	public function settings_tab(): string {
		return 'deliveryinstructions';
	}

	public function settings_tab_label(): string {
		return 'Delivery Instructions';
	}

	public function settings_parent_tab(): string {
		return 'general';
	}

	private function fields(): array {
		return [
			[ 'id' => 'di_enable', 'label' => 'Delivery Instructions Field', 'type' => 'toggle', 'default' => 0, 'description' => 'Saved with the order and shown on the order screen and in order emails.' ],
			[ 'id' => 'di_label', 'label' => 'Field Label', 'type' => 'text', 'default' => '', 'placeholder' => 'Delivery instructions', 'depends_on' => 'di_enable' ],
			[ 'id' => 'di_placeholder', 'label' => 'Placeholder', 'type' => 'text', 'default' => '', 'placeholder' => 'e.g. Leave the parcel at the back door', 'description' => 'Classic checkout only (the Checkout block shows no placeholders).', 'depends_on' => 'di_enable' ],
			[ 'id' => 'di_required', 'label' => 'Required', 'type' => 'toggle', 'default' => 0, 'depends_on' => 'di_enable' ],
			[
				'id'          => 'di_position',
				'label'       => 'Position',
				'type'        => 'select',
				'default'     => 'order',
				'options'     => [ 'order' => 'Additional information (with order notes)', 'billing' => 'End of billing details', 'shipping' => 'End of shipping address' ],
				'description' => 'Classic checkout. The Checkout block always places it in the order section. "Shipping address" is only shown when the customer ships to a different address.',
				'depends_on'  => 'di_enable',
			],
		];
	}

	public function register_settings( string $option_group, string $prefix ): void {
		wumate_register_settings_fields( $option_group, $this->fields() );
	}

	public function render_settings(): void {
		wumate_render_settings_fields( $this->fields() );

		if ( wumate_checkout_is_block() ) {
			echo '<table class="form-table"><tbody><tr><td colspan="2" style="padding-left:0">';
			echo '<div class="wooast_field" data-depends-on="wumate_di_enable" data-depends-val="1" style="display:none"></div>';
			echo '<div class="notice notice-info inline"><p>' . esc_html__( 'Your checkout page uses the Checkout block. There, the field is a single-line text box in the order section: the Placeholder and Position settings apply only to the classic checkout. It is saved with the order in the same way.', 'wumate' ) . '</p></div>';
			echo '</td></tr></tbody></table>';
		}
	}
}

endif;
