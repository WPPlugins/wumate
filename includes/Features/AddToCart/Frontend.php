<?php
if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! class_exists( 'WUMATE_Add_To_Cart' ) ) :

class WUMATE_Add_To_Cart extends WUMATE_Ajax_Handler implements WUMATE_Settings_Provider {

	private $opt_prefix = 'wumate_';

	public function __construct() {
		WUMATE_Settings_Registry::instance()->add_provider( $this );

		// Per-context/per-type labels
		add_filter( 'woocommerce_product_add_to_cart_text',        [ $this, 'archive_add_to_cart_label' ], 10, 2 );
		add_filter( 'woocommerce_product_single_add_to_cart_text', [ $this, 'single_add_to_cart_label' ],  10, 2 );

		// Shortcode
		add_shortcode( 'wumate_add_to_cart', [ $this, 'shortcode_add_to_cart' ] );

		// Register all AJAX endpoints declared in ajax_actions() — replaces 6 manual add_action() calls
		$this->register_ajax();

		// Fragments to refresh panel contents
		add_filter( 'woocommerce_add_to_cart_fragments', [ $this, 'cart_fragments' ] );

		// Assets (moved here from WUMATE_Public so a disabled module loads nothing).
		add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_assets' ] );

		// Panel markup in footer
		add_action( 'wp_footer', [ $this, 'render_cart_panel_markup' ] );
	}

	// -------------------------------------------------------------------------
	// Assets
	// -------------------------------------------------------------------------

	/**
	 * Enqueue on WooCommerce pages. Other pages get the assets on demand when
	 * the [wumate_add_to_cart] shortcode renders (see shortcode_add_to_cart()).
	 */
	public function enqueue_assets(): void {
		if ( function_exists( 'wumate_is_woo_page' ) && wumate_is_woo_page() ) {
			$this->load_assets();
		}
	}

	/**
	 * Enqueue the ATC style/script (idempotent). Depends on the shared popup
	 * engine handles registered at wp_enqueue_scripts priority 5.
	 */
	public function load_assets(): void {
		if ( wp_script_is( 'wumate-atc', 'enqueued' ) ) {
			return;
		}

		wp_enqueue_style( 'wumate-atc', WUMATE_URL . 'assets/public/css/wumate-atc.css', array( 'wumate-popup' ), WUMATE_VERSION, 'all' );
		wp_enqueue_script( 'wumate-atc', WUMATE_URL . 'assets/public/js/wumate-atc.js', array( 'jquery', 'wumate-popup' ), WUMATE_VERSION, true );
		wp_localize_script(
			'wumate-atc',
			'WumateCartPanel',
			array(
				'ajax_url' => admin_url( 'admin-ajax.php' ),
				'nonce'    => wp_create_nonce( 'wumate_cart_panel' ),
				'enabled'  => wumate_cart_panel_active() ? 1 : 0,
				// WooCommerce's own fragments endpoint (adds made by the Product
				// Button block go through the Store API and return no fragments).
				'fragments_url' => class_exists( 'WC_AJAX' ) ? WC_AJAX::get_endpoint( 'get_refreshed_fragments' ) : '',
				// Added to the cart in this request without AJAX (product form
				// posted and the page reloaded on the same URL): open the panel.
				'addedNow'      => ( did_action( 'woocommerce_add_to_cart' ) && ! wp_doing_ajax() ) ? 1 : 0,
			)
		);
	}

	// -------------------------------------------------------------------------
	// WUMATE_Ajax_Handler — declare all AJAX actions here instead of add_action()
	// -------------------------------------------------------------------------

	protected function ajax_actions(): array {
		return [
			'wumate_add_to_cart'      => [ 'callback' => 'ajax_add_to_cart',      'public' => true ],
			'wumate_update_cart_qty'  => [ 'callback' => 'ajax_update_cart_qty',  'public' => true ],
			'wumate_remove_cart_item' => [ 'callback' => 'ajax_remove_cart_item', 'public' => true ],
		];
	}

	// Default nonce used by verify_nonce() — for panel actions (update qty, remove)
	protected function nonce_action(): string {
		return 'wumate_cart_panel';
	}

	// -------------------------------------------------------------------------
	// Utils
	// -------------------------------------------------------------------------

	private function get_opt( $key, $default = '' ) {
		// false (option never written), null and '' all mean "not set".
		return wumate_get_option( $this->opt_prefix . $key, $default );
	}

	/**
	 * Custom label for this context/type, or WooCommerce's own text when no
	 * custom label is set (keeps "Select options", "Read more", external
	 * product button text, etc.).
	 */
	private function ctx_label( $context, $product, $text = '' ) {
		$type = ( $product && method_exists( $product, 'is_type' ) && $product->is_type( 'variable' ) ) ? 'variable' : 'simple';
		$key  = sprintf( 'atc_label_%s_%s', $context, $type );
		$val  = $this->get_opt( $key );
		if ( $val ) {
			return $val;
		}
		return '' !== (string) $text ? $text : __( 'Add to cart', 'wumate' );
	}

	// -------------------------------------------------------------------------
	// Labels
	// -------------------------------------------------------------------------

	public function archive_add_to_cart_label( $text, $product = null ) { return $this->ctx_label( 'archive', $product, $text ); }
	public function single_add_to_cart_label( $text, $product = null )  { return $this->ctx_label( 'single',  $product, $text ); }

	// -------------------------------------------------------------------------
	// Shortcode
	// -------------------------------------------------------------------------

	public function shortcode_add_to_cart( $atts ) {
		$atts = shortcode_atts( [
			'label'      => '',
			'product_id' => '',
			'id'         => '', // alias, as in WooCommerce's [add_to_cart id="…"]
			'ajax'       => 'yes',
			'class'      => '',
		], $atts, 'wumate_add_to_cart' );

		$product_id = absint( $atts['product_id'] ? $atts['product_id'] : $atts['id'] );
		if ( ! $product_id || ! function_exists( 'wc_get_cart_url' ) ) return '';

		// The button needs the ATC script/style on whatever page it renders on.
		$this->load_assets();

		$label    = $atts['label'] ? $atts['label'] : __( 'Add to cart', 'wumate' );
		$use_ajax = strtolower( $atts['ajax'] ) === 'yes';

		if ( $use_ajax ) {
			$nonce = wp_create_nonce( 'wumate_add_to_cart' );
			// data-fallback: plain add-to-cart link used when the AJAX request
			// fails (e.g. an expired nonce on a page served from a page cache).
			return sprintf(
				'<button type="button" class="wumate-atc-btn %1$s" data-product-id="%2$d" data-nonce="%3$s" data-fallback="%5$s">%4$s</button>',
				esc_attr( $atts['class'] ),
				$product_id,
				esc_attr( $nonce ),
				esc_html( $label ),
				esc_url( add_query_arg( 'add-to-cart', $product_id, wc_get_cart_url() ) )
			);
		}

		$add_url = add_query_arg( 'add-to-cart', $product_id, wc_get_cart_url() );
		return sprintf(
			'<a class="button wumate-atc-btn %1$s" href="%2$s">%3$s</a>',
			esc_attr( $atts['class'] ),
			esc_url( $add_url ),
			esc_html( $label )
		);
	}

	// -------------------------------------------------------------------------
	// AJAX handlers
	// Uses inherited helpers:
	//   $this->post_int()      instead of absint(wp_unslash($_POST[...]))
	//   $this->post_string()   instead of sanitize_text_field(wp_unslash($_POST[...]))
	//   $this->verify_nonce()  instead of check_ajax_referer()
	//   $this->send_success()  instead of wp_send_json_success()
	//   $this->send_error()    instead of wp_send_json_error()
	// -------------------------------------------------------------------------

	public function ajax_add_to_cart(): void {
		// This action uses its own nonce (set at shortcode render time), not the panel nonce
		$this->verify_nonce( 'wumate_add_to_cart' );

		$product_id = $this->post_int( 'product_id' );
		$product    = $product_id ? wc_get_product( $product_id ) : null;
		if ( ! $product || ! $product->is_purchasable() ) {
			$this->send_error( __( 'Invalid product.', 'wumate' ) );
		}

		if ( ! WC()->cart ) {
			$this->send_error( __( 'Cart not available.', 'wumate' ) );
		}

		$added = WC()->cart->add_to_cart( $product_id, 1 );
		if ( ! $added ) {
			$this->send_error( __( 'Unable to add to cart.', 'wumate' ) );
		}

		$fragments = apply_filters( 'woocommerce_add_to_cart_fragments', [] );

		$this->send_success( [
			'message'   => __( 'Added to cart', 'wumate' ),
			'fragments' => $fragments,
			'showPanel' => wumate_cart_panel_active(),
		] );
	}

	/**
	 * Which controls a cart line gets, from WooCommerce's own cart filters,
	 * so plugins that lock a line keep it locked here too (e.g. the products
	 * inside a YITH / WooCommerce product bundle: fixed quantity, no remove).
	 *
	 * @param array  $cart_item
	 * @param string $cart_item_key
	 * @return array{qty:bool,remove:bool,part:bool}
	 */
	private function item_controls( array $cart_item, string $cart_item_key ): array {
		$product = $cart_item['data'] ?? null;

		$remove = apply_filters( 'woocommerce_cart_item_remove_link', '<a href="#" class="remove">&times;</a>', $cart_item_key );
		$remove = is_string( $remove ) && '' !== trim( $remove );

		$qty_html = apply_filters( 'woocommerce_cart_item_quantity', '<input type="number" class="qty" />', $cart_item_key, $cart_item );
		$qty      = is_string( $qty_html ) && false !== stripos( $qty_html, '<input' )
			&& ! ( $product instanceof WC_Product && $product->is_sold_individually() );

		return [
			'qty'    => $qty,
			'remove' => $remove,
			'part'   => ! $qty && ! $remove, // part of another line (bundle item)
		];
	}

	public function ajax_update_cart_qty(): void {
		// Uses the default nonce_action() = 'wumate_cart_panel'
		$this->verify_nonce();

		$key = $this->post_string( 'cart_item_key' );
		$qty = $this->post_int( 'qty', 1 );

		if ( ! $key || $qty < 1 ) {
			$this->send_error( __( 'Invalid request.', 'wumate' ) );
		}

		if ( ! WC()->cart ) {
			$this->send_error( __( 'Cart not available.', 'wumate' ) );
		}

		$cart = WC()->cart->get_cart();
		if ( ! isset( $cart[ $key ] ) ) {
			$this->send_error( __( 'Item not found.', 'wumate' ) );
		}

		// Same checks as the cart page's "Update cart" (stock limits, sold
		// individually, bundle items whose quantity follows the bundle…).
		$controls = $this->item_controls( $cart[ $key ], $key );
		$valid    = $controls['qty'] && apply_filters( 'woocommerce_update_cart_validation', true, $key, $cart[ $key ], $qty );
		if ( ! $valid ) {
			$notices = function_exists( 'wc_get_notices' ) ? wc_get_notices( 'error' ) : [];
			wc_clear_notices();
			$message = $notices ? wp_strip_all_tags( is_array( $notices[0] ) ? (string) ( $notices[0]['notice'] ?? '' ) : (string) $notices[0] ) : '';
			$this->send_error( '' !== $message ? $message : __( 'This quantity can\'t be changed.', 'wumate' ) );
		}

		WC()->cart->set_quantity( $key, $qty, true );

		$this->send_success( [
			'fragments' => $this->refreshed_fragments(),
			'cart_hash' => WC()->cart->get_cart_hash(),
			'showPanel' => true,
			'refresh'   => true,
		] );
	}

	public function ajax_remove_cart_item(): void {
		// Uses the default nonce_action() = 'wumate_cart_panel'
		$this->verify_nonce();

		$key = $this->post_string( 'cart_item_key' );
		if ( ! $key ) {
			$this->send_error( __( 'Invalid request.', 'wumate' ) );
		}

		if ( ! WC()->cart ) {
			$this->send_error( __( 'Cart not available.', 'wumate' ) );
		}

		$cart = WC()->cart->get_cart();
		if ( isset( $cart[ $key ] ) && ! $this->item_controls( $cart[ $key ], $key )['remove'] ) {
			$this->send_error( __( 'This item can\'t be removed on its own.', 'wumate' ) );
		}

		WC()->cart->remove_cart_item( $key );

		$this->send_success( [
			'fragments' => $this->refreshed_fragments(),
			'cart_hash' => WC()->cart->get_cart_hash(),
			'showPanel' => true,
			'refresh'   => true,
		] );
	}

	// -------------------------------------------------------------------------
	// Fragments
	// -------------------------------------------------------------------------

	/**
	 * All cart fragments, like WooCommerce's own get_refreshed_fragments: the
	 * mini-cart widget plus everything themes and plugins add (header cart
	 * count, theme mini-carts, this panel), so they stay in sync when the
	 * cart changes from the side panel.
	 */
	private function refreshed_fragments(): array {
		ob_start();
		woocommerce_mini_cart();
		$mini = ob_get_clean();

		$fragments = apply_filters(
			'woocommerce_add_to_cart_fragments',
			[ 'div.widget_shopping_cart_content' => '<div class="widget_shopping_cart_content">' . $mini . '</div>' ]
		);
		return is_array( $fragments ) ? $fragments : [];
	}

	public function cart_fragments( $fragments ) {
		if ( ! is_array( $fragments ) ) {
			$fragments = [];
		}
		ob_start();
		$this->render_cart_panel_inner_wrapper();
		$fragments['div.wumate-cart-panel-inner'] = ob_get_clean();
		return $fragments;
	}

	// -------------------------------------------------------------------------
	// Panel markup
	// -------------------------------------------------------------------------

	public function render_cart_panel_markup() {
		$this->wumate_render_cart_panel_markup();
	}

	public function wumate_render_cart_panel_markup() {
		if ( ! wumate_cart_panel_active() ) {
			return;
		}

		// Only print the panel where its CSS/JS are loaded; otherwise it would
		// show as an unstyled block on non-WooCommerce pages.
		if ( ! wp_script_is( 'wumate-atc', 'enqueued' ) || ! function_exists( 'WC' ) ) {
			return;
		}
		?>
		<div id="wumate-cart-panel" class="wumate-cart-panel" aria-hidden="true" data-wumate-popup>
			<div class="wumate-cart-panel__overlay" tabindex="-1" data-wumate-popup-close></div>
			<div class="wumate-cart-panel__sidebar" role="dialog" aria-modal="true"
				aria-label="<?php echo esc_attr__( 'Cart Summary', 'wumate' ); ?>">

				<div class="wumate-cart-panel__header">
					<strong><?php echo esc_html( $this->get_opt( 'cart_panel_title', 'Cart Summary' ) ); ?></strong>
					<button type="button" class="wumate-cart-panel__close"
						aria-label="<?php echo esc_attr__( 'Close', 'wumate' ); ?>"
						data-wumate-popup-close>&times;</button>
				</div>

				<?php $this->render_cart_panel_inner_wrapper(); ?>

				<div class="wumate-cart-panel__footer">
					<a class="button wc-forward" href="<?php echo esc_url( wc_get_cart_url() ); ?>">
						<?php esc_html_e( 'View Cart', 'wumate' ); ?>
					</a>
					<a class="button checkout wc-forward" href="<?php echo esc_url( wc_get_checkout_url() ); ?>">
						<?php esc_html_e( 'Checkout', 'wumate' ); ?>
					</a>
				</div>

			</div>
		</div>
		<?php
	}

	// -------------------------------------------------------------------------
	// Panel inner — unchanged from your original
	// -------------------------------------------------------------------------

	private function render_cart_panel_inner_wrapper() {
		echo '<div class="wumate-cart-panel-inner">';
		$this->render_cart_panel_inner();
		echo '</div>';
	}

	private function render_cart_panel_inner() {
		if ( ! function_exists( 'WC' ) || ! WC()->cart || WC()->cart->is_empty() ) {
			echo '<p class="wumate-cart-empty">' . esc_html__( 'Your cart is empty.', 'wumate' ) . '</p>';
			return;
		}

		$cart = WC()->cart->get_cart();

		/**
		 * Inside the side cart panel, above the items (part of the panel
		 * fragment, so it refreshes with the panel).
		 */
		do_action( 'wumate_cart_panel_before_items' );

		echo '<div class="wumate-cp-items">';
		foreach ( $cart as $cart_item_key => $cart_item ) {
			$product = isset( $cart_item['data'] ) ? $cart_item['data'] : false;
			$qty     = isset( $cart_item['quantity'] ) ? (int) $cart_item['quantity'] : 0;

			if ( ! $product || ! $product->exists() || $qty <= 0
				|| ! apply_filters( 'woocommerce_widget_cart_item_visible', true, $cart_item, $cart_item_key ) ) {
				continue;
			}

			$name       = $product->get_name();
			$link       = $product->is_visible() ? $product->get_permalink( $cart_item ) : '';
			$thumb      = $product->get_image( 'thumbnail' );
			$line_total = apply_filters( 'woocommerce_cart_item_subtotal', WC()->cart->get_product_subtotal( $product, $qty ), $cart_item, $cart_item_key );
			$controls   = $this->item_controls( $cart_item, $cart_item_key );

			echo '<div class="wumate-cp-item' . ( $controls['part'] ? ' wumate-cp-item--part' : '' ) . '" data-key="' . esc_attr( $cart_item_key ) . '">';
			echo '<div class="wumate-cp-thumb">' . wp_kses_post( $thumb ) . '</div>';

			echo '<div class="wumate-cp-meta">';
			echo '<div class="wumate-cp-name">';
			if ( $link ) {
				echo '<a href="' . esc_url( $link ) . '">' . esc_html( $name ) . '</a>';
			} else {
				echo esc_html( $name );
			}
			echo '</div>';

			echo '<div class="wumate-cp-variation">' . wp_kses_post( wc_get_formatted_cart_item_data( $cart_item ) ) . '</div>';

			if ( $controls['qty'] ) {
				echo '<div class="wumate-cp-qty">';
				echo '<button type="button" class="wumate-cp-qty-minus" aria-label="' . esc_attr__( 'Decrease quantity', 'wumate' ) . '">-</button>';
				/* translators: %s: product name */
				echo '<input class="wumate-cp-qty-input" type="number" min="1" value="' . esc_attr( $qty ) . '" aria-label="' . esc_attr( sprintf( __( 'Quantity of %s', 'wumate' ), wp_strip_all_tags( $name ) ) ) . '" />';
				echo '<button type="button" class="wumate-cp-qty-plus" aria-label="' . esc_attr__( 'Increase quantity', 'wumate' ) . '">+</button>';
				echo '</div>';
			} else {
				/* translators: %s: quantity */
				echo '<div class="wumate-cp-qty-fixed">' . esc_html( sprintf( __( 'Qty: %s', 'wumate' ), number_format_i18n( $qty ) ) ) . '</div>';
			}

			echo '</div>'; // .wumate-cp-meta

			if ( '' !== trim( (string) $line_total ) ) {
				echo '<div class="wumate-cp-line-total">' . wp_kses_post( $line_total ) . '</div>';
			}
			if ( $controls['remove'] ) {
				echo '<button class="wumate-cp-remove" aria-label="' . esc_attr__( 'Remove item', 'wumate' ) . '">&times;</button>';
			}

			echo '</div>'; // .wumate-cp-item
		}
		echo '</div>'; // .wumate-cp-items

		echo '<div class="wumate-cp-summary">';
		echo '<div class="wumate-cp-subtotal"><span>' . esc_html__( 'Subtotal', 'wumate' ) . '</span><span>' . wp_kses_post( WC()->cart->get_cart_subtotal() ) . '</span></div>';
		echo '<div class="wumate-cp-note">' . esc_html__( 'Shipping and taxes calculated at checkout.', 'wumate' ) . '</div>';
		echo '</div>';

		/**
		 * Inside the side cart panel, below the subtotal (part of the panel
		 * fragment, so it refreshes with the panel). Used by the cross-sell
		 * suggestions.
		 */
		do_action( 'wumate_cart_panel_after_summary' );
	}

	// -------------------------------------------------------------------------
	// WUMATE_Settings_Provider
	// -------------------------------------------------------------------------

	public function settings_tab(): string {
		return 'addtocart';
	}

	public function settings_tab_label(): string {
		return 'Add To Cart';
	}

	public function settings_parent_tab(): string {
		return 'general';
	}

	public function register_settings( string $option_group, string $prefix ): void {
		register_setting( $option_group, $prefix . 'cart_panel_enable', [
			'type'              => 'integer',
			'sanitize_callback' => 'absint',
			'default'           => 0,
		] );
		foreach ( [ 'cart_panel_title', 'atc_label_archive_simple', 'atc_label_archive_variable', 'atc_label_single_simple', 'atc_label_single_variable' ] as $key ) {
			register_setting( $option_group, $prefix . $key, [
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
				'default'           => '',
			] );
		}
	}

	public function render_settings(): void {
		$prefix = 'wumate_';
		$fields = [
			[
				'id'    => 'cart_panel_enable',
				'label' => 'Cart Summary Panel',
				'type'  => 'toggle',
			],
			[
				'id'          => 'cart_panel_title',
				'label'       => 'Cart Panel Title',
				'type'        => 'text',
				'placeholder' => 'Cart Summary',
				'depends_on'  => 'cart_panel_enable',
				'depends_val' => '1',
			],
			[
				'id'          => 'atc_label_archive_simple',
				'label'       => 'Add To Cart Label (Simple)',
				'type'        => 'text',
				'placeholder' => 'Add to Cart',
			],
			[
				'id'          => 'atc_label_archive_variable',
				'label'       => 'Add To Cart Label (Variable)',
				'type'        => 'text',
				'placeholder' => 'Select Option',
			],
			[
				'id'          => 'atc_label_single_simple',
				'label'       => 'Single Product Button Label (Simple)',
				'type'        => 'text',
				'placeholder' => 'Add to Cart',
			],
			[
				'id'          => 'atc_label_single_variable',
				'label'       => 'Single Product Button Label (Variable)',
				'type'        => 'text',
				'placeholder' => 'Add to cart',
			],
		];

		$other = wumate_external_side_cart();
		if ( '' !== $other ) {
			/* translators: %s: name of another side cart plugin */
			echo '<div class="notice notice-info inline"><p>' . esc_html( sprintf( __( '%s is also active. While the Cart Summary Panel or the Cross-Sell Popup is on, its side cart no longer opens by itself after add to cart (so only Wumate\'s opens); its cart icon still opens it. Its settings are not changed.', 'wumate' ), $other ) ) . '</p></div>';
		}

		echo '<table class="form-table"><tbody>';

		foreach ( $fields as $field ) {
			$option_id = $prefix . $field['id'];
			$value     = get_option( $option_id, '' );
			$dep_attr  = '';
			if ( ! empty( $field['depends_on'] ) ) {
				$dep_attr = sprintf(
					' data-depends-on="%s" data-depends-val="%s"',
					esc_attr( $prefix . $field['depends_on'] ),
					esc_attr( $field['depends_val'] )
				);
			}

			echo '<tr><th scope="row">' . esc_html( $field['label'] ) . '</th><td>';
			echo '<div class="wooast_field"' . $dep_attr . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $dep_attr is built from esc_attr() values above.

			if ( $field['type'] === 'toggle' ) {
				printf(
					'<input type="hidden" name="%1$s" value="0" />' .
					'<input type="checkbox" name="%1$s" id="%1$s" value="1" %2$s aria-label="%3$s" />' .
					'<label for="%1$s">Toggle</label>',
					esc_attr( $option_id ),
					checked( 1, $value, false ),
					esc_attr( wp_strip_all_tags( (string) $field['label'] ) )
				);
			} else {
				printf(
					'<input type="text" name="%1$s" id="%1$s" value="%2$s" placeholder="%3$s" class="regular-text" aria-label="%4$s" />',
					esc_attr( $option_id ),
					esc_attr( (string) $value ),
					esc_attr( $field['placeholder'] ?? '' ),
					esc_attr( wp_strip_all_tags( (string) $field['label'] ) )
				);
			}

			echo '</div></td></tr>';
		}

		echo '</tbody></table>';
	}
}

endif;
