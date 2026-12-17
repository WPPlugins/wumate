<?php
/**
 * Checkout Field Editor + Conditional Checkout Fields.
 *
 * For every default billing and shipping field: enable/disable, relabel,
 * placeholder, required/optional, drag-to-reorder, and IF/THEN conditions
 * (show/hide the field when shipping country, payment method, cart total,
 * product in cart… match), evaluated by the shared WUMATE_Rules_Engine.
 *
 * Classic checkout ([woocommerce_checkout] / theme templates):
 *  - woocommerce_checkout_fields (priority 1000) applies everything;
 *  - wumate-checkout-fields.js re-applies it after WooCommerce's address
 *    script resets fields on country change, and shows/hides conditional
 *    fields live;
 *  - on order submit, fields hidden by their conditions are not required
 *    and their values are discarded.
 *
 * Checkout block: address fields are configured through WooCommerce's
 * country locale data (woocommerce_get_country_locale), which the block and
 * the Store API both use. Limits (WooCommerce Blocks): billing and shipping
 * share one configuration (Wumate uses the Billing settings), no
 * placeholders, the email field cannot be changed, conditions are not
 * applied. See ARCHITECTURE.md → Checkout block limitations.
 *
 * Stored as JSON in wumate_checkout_fields: { billing: [...], shipping: [...] }.
 *
 * @package Wumate
 * @since   1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! class_exists( 'WUMATE_Checkout_Field_Editor' ) ) :

class WUMATE_Checkout_Field_Editor implements WUMATE_Settings_Provider {

	const OPTION   = 'wumate_checkout_fields';
	const SECTIONS = [ 'billing', 'shipping' ];
	/** Fields WooCommerce needs on every order (cannot be disabled). */
	const LOCKED   = [ 'billing_country', 'shipping_country', 'billing_email' ];

	/** @var array<string, array>|null Request cache of the merged config. */
	private $config = null;

	/** @var string[] Fields hidden by their conditions in the order being placed. */
	private $hidden_on_submit = [];

	public function __construct() {
		WUMATE_Settings_Registry::instance()->add_provider( $this );

		add_filter( 'wumate_raw_setting_keys', [ $this, 'raw_keys' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'admin_assets' ], 20 );

		if ( '1' !== (string) wumate_get_option( 'checkout_fields_enable', '0' ) ) {
			return;
		}

		// 10000: after other field editors (Flexible Checkout Fields rebuilds the
		// fields and strips every locale label at 9999), so a field set here keeps
		// Wumate's label / required / hidden; fields they add are left alone.
		add_filter( 'woocommerce_checkout_fields', [ $this, 'filter_checkout_fields' ], 10000 );
		add_filter( 'woocommerce_checkout_posted_data', [ $this, 'discard_hidden_values' ], 1000 );
		add_filter( 'woocommerce_get_country_locale', [ $this, 'filter_country_locale' ], 10000 );
		add_filter( 'woocommerce_get_country_locale_base', [ $this, 'filter_country_locale_base' ], 10000 );
		add_filter( 'woocommerce_update_order_review_fragments', [ $this, 'context_fragment' ] );
		add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_assets' ], 20 );
		add_action( 'woocommerce_after_checkout_form', [ $this, 'print_context' ] );
	}

	/**
	 * Placeholder the order review fragment replaces with the current cart context.
	 */
	public function print_context(): void {
		echo '<script type="application/json" id="wumate-checkout-context">{}</script>';
	}

	// -------------------------------------------------------------------------
	// Configuration
	// -------------------------------------------------------------------------

	/**
	 * WooCommerce's default fields for a section (key => field), in order.
	 * Built from the locale-free default address fields (WooCommerce caches
	 * the country locale per request, and Wumate changes that locale).
	 *
	 * @return array<string, array>
	 */
	public static function default_fields( string $section ): array {
		if ( ! function_exists( 'WC' ) || ! WC()->countries ) {
			return [];
		}
		static $cache = [];
		if ( isset( $cache[ $section ] ) ) {
			return $cache[ $section ];
		}

		$fields = [];
		foreach ( WC()->countries->get_default_address_fields() as $key => $field ) {
			$fields[ $section . '_' . $key ] = $field;
		}
		if ( 'billing' === $section ) {
			$phone = class_exists( \Automattic\WooCommerce\Blocks\Utils\CartCheckoutUtils::class )
				? \Automattic\WooCommerce\Blocks\Utils\CartCheckoutUtils::get_phone_field_visibility()
				: get_option( 'woocommerce_checkout_phone_field', 'required' );
			if ( 'hidden' !== $phone ) {
				$fields['billing_phone'] = [ 'label' => __( 'Phone', 'wumate' ), 'required' => 'required' === $phone, 'priority' => 100 ];
			}
			$fields['billing_email'] = [ 'label' => __( 'Email address', 'wumate' ), 'required' => true, 'priority' => 110 ];
		}
		uasort(
			$fields,
			static function ( $a, $b ) {
				return ( $a['priority'] ?? 0 ) <=> ( $b['priority'] ?? 0 );
			}
		);
		return $cache[ $section ] = $fields;
	}

	/**
	 * Normalize a stored config against the current default fields: unknown
	 * keys dropped, new WooCommerce fields appended, values sanitized.
	 *
	 * @param mixed $raw
	 * @return array<string, array<int, array>>
	 */
	public static function normalize( $raw ): array {
		$data = is_array( $raw ) ? $raw : wumate_json_decode( (string) $raw );
		$data = is_array( $data ) ? $data : [];
		$out  = [];

		foreach ( self::SECTIONS as $section ) {
			$defaults = self::default_fields( $section );
			$rows     = [];
			$seen     = [];

			foreach ( (array) ( $data[ $section ] ?? [] ) as $row ) {
				$key = is_array( $row ) ? (string) ( $row['key'] ?? '' ) : '';
				if ( ! isset( $defaults[ $key ] ) || isset( $seen[ $key ] ) ) {
					continue;
				}
				$seen[ $key ] = true;
				$rows[]       = self::normalize_row( $key, $row );
			}
			foreach ( array_keys( $defaults ) as $key ) {
				if ( ! isset( $seen[ $key ] ) ) {
					$rows[] = self::normalize_row( $key, [] );
				}
			}
			$out[ $section ] = $rows;
		}
		return $out;
	}

	private static function normalize_row( string $key, array $row ): array {
		$required = (string) ( $row['required'] ?? 'default' );
		return [
			'key'         => $key,
			'on'          => in_array( $key, self::LOCKED, true ) ? 1 : ( isset( $row['on'] ) && ! $row['on'] ? 0 : 1 ),
			'label'       => sanitize_text_field( (string) ( $row['label'] ?? '' ) ),
			'placeholder' => sanitize_text_field( (string) ( $row['placeholder'] ?? '' ) ),
			'required'    => 'billing_email' === $key ? 'default' : ( in_array( $required, [ 'yes', 'no' ], true ) ? $required : 'default' ),
			'action'      => 'hide' === ( $row['action'] ?? '' ) ? 'hide' : 'show',
			'match'       => 'any' === ( $row['match'] ?? '' ) ? 'any' : 'all',
			'rules'       => in_array( $key, self::LOCKED, true ) ? [] : WUMATE_Rules_Engine::normalize( $row['rules'] ?? [] ),
		];
	}

	public function sanitize_option( $value ): string {
		return (string) wp_json_encode( self::normalize( is_string( $value ) ? $value : '' ) );
	}

	private function config(): array {
		if ( null === $this->config ) {
			$this->config = self::normalize( get_option( self::OPTION, '' ) );
		}
		return $this->config;
	}

	/**
	 * Whether the saved order differs from WooCommerce's default order.
	 */
	private function reordered( string $section ): bool {
		$saved = array_column( $this->config()[ $section ], 'key' );
		return array_keys( self::default_fields( $section ) ) !== $saved;
	}

	// -------------------------------------------------------------------------
	// Classic checkout
	// -------------------------------------------------------------------------

	public function filter_checkout_fields( $fields ) {
		if ( ! is_array( $fields ) ) {
			return $fields;
		}
		$submitting = $this->is_checkout_submit();
		$context    = $submitting ? $this->posted_context() : null;

		foreach ( self::SECTIONS as $section ) {
			if ( empty( $fields[ $section ] ) ) {
				continue;
			}
			$reordered = $this->reordered( $section );
			foreach ( $this->config()[ $section ] as $i => $row ) {
				$key = $row['key'];
				if ( ! isset( $fields[ $section ][ $key ] ) ) {
					continue;
				}
				if ( ! $row['on'] ) {
					unset( $fields[ $section ][ $key ] );
					continue;
				}
				$f = &$fields[ $section ][ $key ];
				if ( '' !== $row['label'] ) {
					$f['label'] = $row['label'];
				}
				if ( '' !== $row['placeholder'] ) {
					$f['placeholder'] = $row['placeholder'];
				}
				if ( 'default' !== $row['required'] ) {
					$f['required'] = 'yes' === $row['required'];
				}
				if ( $reordered ) {
					$f['priority'] = ( $i + 1 ) * 10;
				}
				if ( $row['rules'] ) {
					$f['class']   = array_merge( (array) ( $f['class'] ?? [] ), [ 'wumate-conditional' ] );
					if ( $submitting && ! $this->visible( $row, $context ) ) {
						$f['required']             = false;
						$this->hidden_on_submit[] = $key;
					}
				}
				unset( $f );
			}
		}
		return $fields;
	}

	private function visible( array $row, array $context ): bool {
		$match = WUMATE_Rules_Engine::matches( $row['rules'], $context, $row['match'] );
		return 'hide' === $row['action'] ? ! $match : $match;
	}

	private function is_checkout_submit(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification -- WooCommerce verifies the checkout nonce.
		return wp_doing_ajax() && isset( $_GET['wc-ajax'] ) && 'checkout' === $_GET['wc-ajax'];
	}

	/**
	 * Rule context from the submitted checkout form.
	 */
	private function posted_context(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the checkout nonce.
		$billing  = isset( $_POST['billing_country'] ) ? sanitize_text_field( wp_unslash( $_POST['billing_country'] ) ) : '';
		$shipping = ! empty( $_POST['ship_to_different_address'] ) && isset( $_POST['shipping_country'] ) ? sanitize_text_field( wp_unslash( $_POST['shipping_country'] ) ) : $billing;
		$payment  = isset( $_POST['payment_method'] ) ? sanitize_text_field( wp_unslash( $_POST['payment_method'] ) ) : '';
		// phpcs:enable
		return WUMATE_Rules_Engine::context(
			[
				'billing_country'  => (string) $billing,
				'shipping_country' => (string) $shipping,
				'payment_method'   => (string) $payment,
			]
		);
	}

	/**
	 * Values of fields hidden by their conditions are not saved.
	 */
	public function discard_hidden_values( $data ) {
		foreach ( $this->hidden_on_submit as $key ) {
			if ( isset( $data[ $key ] ) ) {
				$data[ $key ] = '';
			}
		}
		return $data;
	}

	/**
	 * Cart part of the rule context for the browser, refreshed with the
	 * checkout's order review.
	 */
	public function context_fragment( $fragments ) {
		$ctx = WUMATE_Rules_Engine::context();
		$fragments['#wumate-checkout-context'] = sprintf(
			'<script type="application/json" id="wumate-checkout-context">%s</script>',
			wp_json_encode(
				[
					'cart_total'      => $ctx['cart_total'],
					'product_in_cart' => $ctx['product_in_cart'],
					'user_role'       => $ctx['user_role'],
				],
				JSON_HEX_TAG | JSON_HEX_AMP
			)
		);
		return $fragments;
	}

	public function enqueue_assets(): void {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || is_wc_endpoint_url() ) {
			return;
		}
		$fields = [];
		foreach ( $this->config() as $section => $rows ) {
			foreach ( $rows as $i => $row ) {
				if ( ! $row['on'] ) {
					continue;
				}
				$default            = self::default_fields( $section )[ $row['key'] ] ?? [];
				$fields[ $row['key'] ] = [
					'section'     => $section,
					'label'       => $row['label'],
					'placeholder' => $row['placeholder'],
					'required'    => $row['required'],
					'defaultReq'  => ! empty( $default['required'] ),
					'priority'    => $this->reordered( $section ) ? ( $i + 1 ) * 10 : 0,
					'action'      => $row['action'],
					'match'       => $row['match'],
					'rules'       => $row['rules'],
				];
			}
		}
		$ctx = WUMATE_Rules_Engine::context();

		wp_enqueue_script( 'wumate-rules', WUMATE_URL . 'assets/public/js/wumate-rules.js', [], WUMATE_VERSION, true );
		$deps = [ 'jquery', 'wumate-rules' ];
		if ( wp_script_is( 'wc-address-i18n', 'registered' ) ) {
			$deps[] = 'wc-address-i18n'; // run after WooCommerce resets fields on country change
		}
		wp_enqueue_script( 'wumate-checkout-fields', WUMATE_URL . 'assets/public/js/wumate-checkout-fields.js', $deps, WUMATE_VERSION, true );
		wp_localize_script(
			'wumate-checkout-fields',
			'WumateCheckoutFields',
			[
				'fields'   => $fields,
				'context'  => [
					'cart_total'      => $ctx['cart_total'],
					'product_in_cart' => $ctx['product_in_cart'],
					'user_role'       => $ctx['user_role'],
				],
				'optional' => __( 'optional', 'wumate' ),
			]
		);
	}

	// -------------------------------------------------------------------------
	// Checkout block (country locale)
	// -------------------------------------------------------------------------

	private function applies_to_locale(): bool {
		if ( is_admin() && ! wp_doing_ajax() ) {
			return false;
		}
		if ( function_exists( 'WC' ) && method_exists( WC(), 'is_store_api_request' ) && WC()->is_store_api_request() ) {
			return true;
		}
		// Only the page that renders the Checkout block. The locale has no
		// billing / shipping distinction, so on a classic checkout (shortcode,
		// CartFlows, FunnelKit) it would copy the Billing settings onto the
		// shipping fields; there woocommerce_checkout_fields and the classic
		// script apply each section's own settings instead.
		if ( ! function_exists( 'is_checkout' ) || ! did_action( 'wp' ) || ! is_checkout() ) {
			return false;
		}
		$post = get_post(); // the global post, so funnel plugins that swap the checkout page are honoured
		return $post instanceof WP_Post && has_block( 'woocommerce/checkout', $post );
	}

	/**
	 * Address field settings for the Checkout block (and the Store API's
	 * validation), from the Billing configuration, for every country.
	 */
	public function filter_country_locale( $locale ) {
		if ( ! is_array( $locale ) || ! $this->applies_to_locale() ) {
			return $locale;
		}

		$overrides = $this->locale_overrides();
		if ( ! $overrides ) {
			return $locale;
		}

		$countries = array_keys( array_merge( WC()->countries->get_allowed_countries(), WC()->countries->get_shipping_countries() ) );
		foreach ( $countries as $code ) {
			foreach ( $overrides as $field => $o ) {
				$locale[ $code ][ $field ] = array_merge( (array) ( $locale[ $code ][ $field ] ?? [] ), $o );
			}
		}
		return $locale;
	}

	/**
	 * The store's base country (and the default) go through
	 * woocommerce_get_country_locale_base after the per-country filter;
	 * plugins that strip labels there (Flexible Checkout Fields) would undo
	 * the settings for the base country, so they are applied again here.
	 *
	 * @param array $fields Address field settings of one country.
	 * @return array
	 */
	public function filter_country_locale_base( $fields ) {
		if ( ! is_array( $fields ) || ! $this->applies_to_locale() ) {
			return $fields;
		}
		foreach ( $this->locale_overrides() as $field => $o ) {
			$fields[ $field ] = array_merge( (array) ( $fields[ $field ] ?? [] ), $o );
		}
		return $fields;
	}

	/**
	 * Locale overrides from the Billing settings, keyed by address field.
	 *
	 * @return array<string, array>
	 */
	private function locale_overrides(): array {
		$overrides = [];
		$reordered = $this->reordered( 'billing' );
		foreach ( $this->config()['billing'] as $i => $row ) {
			$field = substr( $row['key'], strlen( 'billing_' ) );
			if ( 'email' === $field || 'country' === $field ) {
				continue; // not address-locale fields in the block
			}
			$o = [];
			if ( ! $row['on'] ) {
				$o['hidden']   = true;
				$o['required'] = false;
			} else {
				if ( '' !== $row['label'] ) {
					$o['label'] = $row['label'];
				}
				if ( 'default' !== $row['required'] ) {
					$o['required'] = 'yes' === $row['required'];
				}
			}
			if ( $reordered ) {
				$o['priority'] = ( $i + 1 ) * 10;
			}
			if ( $o ) {
				$overrides[ $field ] = $o;
			}
		}
		return $overrides;
	}

	// -------------------------------------------------------------------------
	// Admin
	// -------------------------------------------------------------------------

	public function raw_keys( $keys ) {
		$keys[] = self::OPTION;
		return $keys;
	}

	public function admin_assets(): void {
		if ( ! wumate_is_settings_screen() ) {
			return;
		}
		wp_enqueue_script( 'wumate-checkout-fields-admin', WUMATE_URL . 'assets/admin/js/wumate-checkout-fields-admin.js', [ 'jquery', 'jquery-ui-sortable' ], WUMATE_VERSION, true );
		wp_enqueue_style( 'wumate-admin-builders', WUMATE_URL . 'assets/admin/css/wumate-admin-builders.css', [ 'dashicons' ], WUMATE_VERSION );

		$gateways = [];
		if ( function_exists( 'WC' ) && WC()->payment_gateways() ) {
			foreach ( WC()->payment_gateways()->payment_gateways() as $id => $gw ) {
				$gateways[ $id ] = wp_strip_all_tags( $gw->get_method_title() ?: $gw->get_title() );
			}
		}
		$roles = [ 'guest' => __( 'Guest (not logged in)', 'wumate' ) ];
		foreach ( wp_roles()->get_names() as $slug => $name ) {
			$roles[ $slug ] = translate_user_role( $name );
		}

		wp_localize_script(
			'wumate-checkout-fields-admin',
			'WumateCFE',
			[
				'countries' => function_exists( 'WC' ) ? WC()->countries->get_countries() : [],
				'gateways'  => $gateways,
				'roles'     => $roles,
				'i18n'      => [
					'when'       => __( 'this field when', 'wumate' ),
					'show'       => __( 'Show', 'wumate' ),
					'hide'       => __( 'Hide', 'wumate' ),
					'all'        => __( 'all rules match', 'wumate' ),
					'any'        => __( 'any rule matches', 'wumate' ),
					'addRule'    => __( 'Add rule', 'wumate' ),
					'add'        => __( 'Add', 'wumate' ),
					'oneRule'    => __( '1 rule', 'wumate' ),
					'rules'      => __( 'rules', 'wumate' ),
					'remove'     => __( 'Remove rule', 'wumate' ),
					'is'         => __( 'is', 'wumate' ),
					'isNot'      => __( 'is not', 'wumate' ),
					'gt'         => __( 'greater than', 'wumate' ),
					'lt'         => __( 'less than', 'wumate' ),
					'ruleType'   => __( 'Condition', 'wumate' ),
					'ruleOp'     => __( 'Comparison', 'wumate' ),
					'ruleValue'  => __( 'Value', 'wumate' ),
					'action'     => __( 'Show or hide', 'wumate' ),
					'match'      => __( 'Which rules must match', 'wumate' ),
					'ids'        => __( 'Product IDs, e.g. 18,20', 'wumate' ),
					'types'      => [
						'shipping_country' => __( 'Shipping country', 'wumate' ),
						'billing_country'  => __( 'Billing country', 'wumate' ),
						'payment_method'   => __( 'Payment method', 'wumate' ),
						'cart_total'       => __( 'Cart subtotal', 'wumate' ),
						'product_in_cart'  => __( 'Product in cart', 'wumate' ),
						'user_role'        => __( 'User role', 'wumate' ),
					],
				],
			]
		);
	}

	public function settings_tab(): string {
		return 'checkoutfields';
	}

	public function settings_tab_label(): string {
		return 'Checkout Fields';
	}

	public function settings_parent_tab(): string {
		return 'general';
	}

	private function fields(): array {
		return [
			[ 'id' => 'checkout_fields_enable', 'label' => 'Checkout Field Editor', 'type' => 'toggle', 'default' => 0 ],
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

		$config = self::normalize( get_option( self::OPTION, '' ) );

		echo '<table class="form-table"><tbody><tr><td colspan="2" style="padding-left:0">';
		echo '<div class="wooast_field" data-depends-on="wumate_checkout_fields_enable" data-depends-val="1" style="display:none"></div>';

		if ( wumate_checkout_is_block() ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html__( 'Your checkout page uses the Checkout block. There, billing and shipping share one set of address field settings (the Billing settings are used), placeholders are not shown, the email field cannot be changed, and conditions are not applied. Everything works in full on the classic checkout.', 'wumate' ) . '</p></div>';
		}

		if ( class_exists( 'Flexible_Checkout_Fields_Plugin' ) || defined( 'FLEXIBLE_CHECKOUT_FIELDS_VERSION' ) ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html__( 'Flexible Checkout Fields is also active. Wumate applies these settings after it: for the same field, the label, required setting and hiding set here win, and fields added in Flexible Checkout Fields are kept. To avoid confusion, edit each field in one plugin only.', 'wumate' ) . '</p></div>';
		}

		printf( '<div class="wumate-cfe" data-target="%1$s"><input type="hidden" name="%1$s" id="%1$s" value="%2$s" />', esc_attr( self::OPTION ), esc_attr( (string) wp_json_encode( $config ) ) );

		foreach ( self::SECTIONS as $section ) {
			$defaults = self::default_fields( $section );
			printf( '<h3 class="wumate-cfe__title">%s</h3>', 'billing' === $section ? esc_html__( 'Billing fields', 'wumate' ) : esc_html__( 'Shipping fields', 'wumate' ) );
			printf(
				'<table class="widefat striped wumate-cfe__table" data-section="%s"><thead><tr><th class="wumate-cfe__handle-col"></th><th>%s</th><th>%s</th><th>%s</th><th>%s</th><th>%s</th><th>%s</th></tr></thead><tbody>',
				esc_attr( $section ),
				esc_html__( 'Field', 'wumate' ),
				esc_html__( 'Enabled', 'wumate' ),
				esc_html__( 'Label', 'wumate' ),
				esc_html__( 'Placeholder', 'wumate' ),
				esc_html__( 'Required', 'wumate' ),
				esc_html__( 'Conditions', 'wumate' )
			);
			foreach ( $config[ $section ] as $row ) {
				$d      = $defaults[ $row['key'] ] ?? [];
				$locked = in_array( $row['key'], self::LOCKED, true );
				$field_name = wp_strip_all_tags( (string) ( $d['label'] ?? $row['key'] ) ) . ' (' . $section . ')';
				printf(
					'<tr class="wumate-cfe__row" data-key="%1$s" data-rules="%2$s" data-action="%3$s" data-match="%4$s">' .
					'<td class="wumate-cfe__handle"><span class="dashicons dashicons-menu" aria-hidden="true"></span></td>' .
					'<td><strong>%5$s</strong><br /><code>%1$s</code></td>' .
					'<td><input type="checkbox" class="wumate-cfe__on" %6$s %7$s aria-label="%8$s" /></td>' .
					'<td><input type="text" class="wumate-cfe__label" value="%9$s" placeholder="%10$s" aria-label="%21$s" /></td>' .
					'<td><input type="text" class="wumate-cfe__placeholder" value="%11$s" placeholder="%12$s" aria-label="%22$s" /></td>' .
					'<td><select class="wumate-cfe__required" %13$s aria-label="%23$s"><option value="default"%14$s>%15$s</option><option value="yes"%16$s>%17$s</option><option value="no"%18$s>%19$s</option></select></td>' .
					'<td>%20$s</td></tr>',
					esc_attr( $row['key'] ),
					esc_attr( (string) wp_json_encode( $row['rules'] ) ),
					esc_attr( $row['action'] ),
					esc_attr( $row['match'] ),
					esc_html( wp_strip_all_tags( (string) ( $d['label'] ?? $row['key'] ) ) ),
					checked( 1, $row['on'], false ),
					disabled( $locked, true, false ),
					/* translators: %s: checkout field name */
					esc_attr( sprintf( __( 'Enabled: %s', 'wumate' ), $field_name ) ),
					esc_attr( $row['label'] ),
					esc_attr( wp_strip_all_tags( (string) ( $d['label'] ?? '' ) ) ),
					esc_attr( $row['placeholder'] ),
					esc_attr( (string) ( $d['placeholder'] ?? '' ) ),
					disabled( 'billing_email' === $row['key'], true, false ),
					selected( 'default', $row['required'], false ),
					esc_html( ! empty( $d['required'] ) ? __( 'Default (required)', 'wumate' ) : __( 'Default (optional)', 'wumate' ) ),
					selected( 'yes', $row['required'], false ),
					esc_html__( 'Required', 'wumate' ),
					selected( 'no', $row['required'], false ),
					esc_html__( 'Optional', 'wumate' ),
					$locked ? '<span class="description">' . esc_html__( 'Always shown', 'wumate' ) . '</span>' : '<button type="button" class="button-link wumate-cfe__cond-toggle"></button>',
					/* translators: %s: checkout field name */
					esc_attr( sprintf( __( 'Label: %s', 'wumate' ), $field_name ) ),
					/* translators: %s: checkout field name */
					esc_attr( sprintf( __( 'Placeholder: %s', 'wumate' ), $field_name ) ),
					/* translators: %s: checkout field name */
					esc_attr( sprintf( __( 'Required: %s', 'wumate' ), $field_name ) )
				);
			}
			echo '</tbody></table>';
		}
		echo '<p class="description">' . esc_html__( 'Drag rows to reorder. Leave label/placeholder empty to keep WooCommerce\'s text. Country, and the billing email, are always required by WooCommerce.', 'wumate' ) . '</p>';
		echo '</div></td></tr></tbody></table>';
	}
}

endif;
