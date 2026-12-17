<?php
/**
 * WUMATE Global Helper Functions
 *
 * Thin public API over the module registry and shared systems.
 * Include this file early so any plugin/theme code can call these.
 *
 * @package Wumate
 * @since   1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Guard: only define once (in case this file is included multiple times).
if ( function_exists( 'wumate_is_module_enabled' ) ) {
	return;
}

/**
 * Check whether a Wumate module is currently enabled.
 *
 * Usage:
 *   if ( wumate_is_module_enabled( 'addtocart' ) ) { ... }
 *
 * @param  string $module_id  Module slug (case-insensitive).
 * @return bool
 */
function wumate_is_module_enabled( string $module_id ): bool {
	return WUMATE_Module_Registry::instance()->is_enabled( $module_id );
}

/**
 * Get a booted module instance, or null if not booted.
 *
 * Useful for inter-module communication without tight coupling.
 *
 * @param  string $module_id
 * @return object|null
 */
function wumate_get_module( string $module_id ) {
	return WUMATE_Module_Registry::instance()->get_instance( $module_id );
}

/**
 * Return all registered module info as an associative array.
 *
 * Keyed by module slug. Each value has:
 *   'id', 'class', 'enabled', 'booted'
 *
 * @return array[]
 */
function wumate_all_modules(): array {
	return WUMATE_Module_Registry::instance()->all();
}

/**
 * Retrieve a Wumate option with a fallback default.
 *
 * Accepts the key with or without the 'wumate_' prefix. Values that were
 * never written to the database (false), null and '' return $default.
 *
 * WordPress already caches options for the request (autoloaded options and
 * the object cache), so no extra static cache is kept here — that would go
 * stale after a save in the same request.
 *
 * @param  string $key      Option key, with or without the wumate_ prefix.
 * @param  mixed  $default  Fallback value.
 * @return mixed
 */
function wumate_get_option( string $key, $default = null ) {
	$full_key = ( 0 === strpos( $key, 'wumate_' ) ) ? $key : 'wumate_' . $key;

	$val = get_option( $full_key, null );

	return ( false === $val || null === $val || '' === $val ) ? $default : $val;
}

/**
 * Flush the wumate_get_option() cache.
 *
 * Kept for backward compatibility. wumate_get_option() no longer keeps its
 * own cache, so there is nothing to flush.
 */
function wumate_flush_option_cache(): void {}

/**
 * Check whether the current request is a WooCommerce frontend page.
 *
 * Centralises the is_woocommerce() || is_cart() || is_checkout() pattern
 * used in multiple feature files.
 *
 * @return bool
 */
function wumate_is_woo_page(): bool {
	if ( ! function_exists( 'is_woocommerce' ) ) {
		return false;
	}
	return is_woocommerce() || is_cart() || is_checkout() || is_account_page();
}

/**
 * Whether the current page's own content lists products (WooCommerce
 * product shortcodes / blocks, Wumate's shortcodes).
 */
function wumate_page_has_products(): bool {
	static $has = null;
	if ( null !== $has ) {
		return $has;
	}
	$has  = false;
	$post = is_singular() ? get_post() : null;
	if ( $post instanceof WP_Post && '' !== $post->post_content ) {
		$content = $post->post_content;
		$has     = (bool) preg_match( '#<!-- wp:woocommerce/(product|all-products|handpicked-products|featured-product|single-product|products-by-attribute)#', $content )
			|| (bool) preg_match( '#\[(products|product|product_page|product_category|recent_products|featured_products|sale_products|best_selling_products|top_rated_products|product_attribute|add_to_cart|wumate_add_to_cart|wumate_recently_viewed)[\s\]]#', $content );
	}
	return $has;
}

/**
 * Whether shop assets (product cards, cross-sell popup, grid styles) are
 * needed on this page: WooCommerce pages and pages listing products. Other
 * pages (home, blog, contact…) load none; if products appear there anyway
 * (a widget, page builder or template), wumate_products_on_page() loads
 * them when the first product is rendered.
 */
function wumate_load_shop_assets(): bool {
	/**
	 * Load Wumate's shop assets on this page.
	 *
	 * @param bool $load
	 */
	return (bool) apply_filters( 'wumate_load_shop_assets', wumate_is_woo_page() || wumate_page_has_products() || ! empty( $GLOBALS['wumate_products_rendered'] ) );
}

/**
 * First product rendered on a page that did not load the shop assets up
 * front: modules hooked to 'wumate_products_on_page' enqueue them now
 * (printed in the footer).
 */
function wumate_products_on_page(): void {
	static $done = false;
	if ( $done || is_admin() ) {
		return;
	}
	if ( ! did_action( 'wp_enqueue_scripts' ) ) {
		// Block themes render the template before wp_head: the assets are
		// then loaded up front (wumate_load_shop_assets()).
		$GLOBALS['wumate_products_rendered'] = true;
		return;
	}
	$done = true;
	do_action( 'wumate_products_on_page' );
}

/**
 * Hooks that call wumate_products_on_page() (run once, from WUMATE::__construct;
 * this file returns before top-level code, see the guard at its top).
 */
function wumate_hook_products_on_page(): void {
	add_action( 'woocommerce_before_shop_loop_item', 'wumate_products_on_page' );
	add_action( 'woocommerce_widget_product_item_start', 'wumate_products_on_page' );
	add_filter(
		'render_block',
		static function ( $content, $block ) {
			if ( preg_match( '#^woocommerce/(product|all-products|handpicked-products|featured-product|single-product|products-by-attribute)#', (string) ( $block['blockName'] ?? '' ) ) ) {
				wumate_products_on_page();
			}
			return $content;
		},
		10,
		2
	);
}

/**
 * Safely enqueue a style only when a module is enabled AND we're on a
 * relevant frontend page.
 *
 * @param string $handle     Script/style handle.
 * @param string $src        URL to the asset.
 * @param array  $deps       Dependencies.
 * @param string $module_id  Module gate (empty = always enqueue if on page).
 * @param bool   $woo_only   If true, only enqueue on WooCommerce pages.
 */
function wumate_enqueue_style(
	string $handle,
	string $src,
	array $deps = [],
	string $module_id = '',
	bool $woo_only = true
): void {
	if ( $module_id && ! wumate_is_module_enabled( $module_id ) ) {
		return;
	}

	if ( $woo_only && ! wumate_is_woo_page() ) {
		return;
	}

	wp_enqueue_style( $handle, $src, $deps, WUMATE_VERSION );
}

/**
 * Safely enqueue a script only when a module is enabled AND we're on a
 * relevant frontend page.
 *
 * @param string $handle
 * @param string $src
 * @param array  $deps
 * @param string $module_id
 * @param bool   $woo_only
 * @param array  $localize   ['object_name' => 'MyObj', 'data' => [...]]
 */
function wumate_enqueue_script(
	string $handle,
	string $src,
	array $deps = [ 'jquery' ],
	string $module_id = '',
	bool $woo_only = true,
	array $localize = []
): void {
	if ( $module_id && ! wumate_is_module_enabled( $module_id ) ) {
		return;
	}

	if ( $woo_only && ! wumate_is_woo_page() ) {
		return;
	}

	wp_enqueue_script( $handle, $src, $deps, WUMATE_VERSION, true );

	if ( ! empty( $localize['object_name'] ) && ! empty( $localize['data'] ) ) {
		wp_localize_script( $handle, $localize['object_name'], $localize['data'] );
	}
}

/**
 * Wumate brand palette, used as the default for every color setting.
 */
function wumate_brand_colors(): array {
	return [
		'purple' => '#8932a4',
		'pink'   => '#d6336c', // was #ed6387 (contrast 3.1:1 with white text; now 4.6:1)
		'orange' => '#fbac3e',
		'white'  => '#ffffff',
	];
}

/**
 * WCAG contrast ratio of two hex colors (1 to 21).
 */
function wumate_contrast_ratio( string $a, string $b ): float {
	$lum = static function ( string $hex ): float {
		$hex = ltrim( (string) sanitize_hex_color( $hex ), '#' );
		if ( 3 === strlen( $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}
		if ( 6 !== strlen( $hex ) ) {
			return 0.0;
		}
		$c = [];
		foreach ( [ 0, 2, 4 ] as $i ) {
			$v   = hexdec( substr( $hex, $i, 2 ) ) / 255;
			$c[] = $v <= 0.03928 ? $v / 12.92 : ( ( $v + 0.055 ) / 1.055 ) ** 2.4;
		}
		return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
	};
	$la = $lum( $a );
	$lb = $lum( $b );
	return ( max( $la, $lb ) + 0.05 ) / ( min( $la, $lb ) + 0.05 );
}

/**
 * Text color readable on $bg: $text when it reaches WCAG AA (4.5:1),
 * otherwise white or near-black, whichever contrasts more.
 */
function wumate_readable_text_color( string $bg, string $text ): string {
	if ( ! sanitize_hex_color( $bg ) || wumate_contrast_ratio( $bg, $text ) >= 4.5 ) {
		return $text;
	}
	return wumate_contrast_ratio( $bg, '#ffffff' ) >= wumate_contrast_ratio( $bg, '#1d2327' ) ? '#ffffff' : '#1d2327';
}

/**
 * Read a hex color option, falling back to $default when unset or invalid.
 *
 * $legacy lists earlier built-in defaults. The settings form saves every
 * field, so an untouched color may be stored with an old default; such a
 * value is treated as "not customized" and replaced by the current default.
 *
 * @param string   $key     Option key without the 'wumate_' prefix.
 * @param string   $default Fallback hex color.
 * @param string[] $legacy  Earlier defaults to treat as unset.
 */
function wumate_get_color_option( string $key, string $default, array $legacy = [] ): string {
	$color = sanitize_hex_color( (string) wumate_get_option( $key, $default ) );
	if ( ! $color || in_array( strtolower( $color ), array_map( 'strtolower', $legacy ), true ) ) {
		return $default;
	}
	return $color;
}

/**
 * Parse a comma-separated ID list option into unique positive integers.
 *
 * @param string $key Option key without the 'wumate_' prefix.
 * @return int[]
 */
function wumate_get_id_list_option( string $key ): array {
	return wumate_parse_id_list( (string) wumate_get_option( $key, '' ) );
}

/**
 * Parse "12, 34,abc,-5" into [12, 34]: only plain positive integers, unique.
 *
 * @param string $raw
 * @return int[]
 */
function wumate_parse_id_list( string $raw ): array {
	$ids = [];
	foreach ( explode( ',', $raw ) as $token ) {
		$token = trim( $token );
		if ( '' !== $token && ctype_digit( $token ) && (int) $token > 0 ) {
			$ids[ (int) $token ] = (int) $token;
		}
	}
	return array_values( $ids );
}

/**
 * Enqueue the shared admin field helpers (product search, sortable lists,
 * media picker). Hook at admin_enqueue_scripts priority 20 or later so
 * WooCommerce's admin scripts are registered. Idempotent.
 */
function wumate_enqueue_admin_fields(): void {
	if ( wp_script_is( 'wumate-admin-fields', 'enqueued' ) ) {
		return;
	}

	$deps = [ 'jquery', 'jquery-ui-sortable' ];

	if ( wp_script_is( 'wc-enhanced-select', 'registered' ) ) {
		wp_enqueue_style( 'woocommerce_admin_styles' );
		$deps[] = 'wc-enhanced-select';
	}

	wp_enqueue_media();
	wp_enqueue_script( 'wumate-admin-fields', WUMATE_URL . 'assets/admin/js/wumate-admin-fields.js', $deps, WUMATE_VERSION, true );
	wp_localize_script(
		'wumate-admin-fields',
		'WumateFields',
		[
			'chooseIcon' => __( 'Choose badge icon', 'wumate' ),
			'useIcon'    => __( 'Use this icon', 'wumate' ),
			'newLabel'   => __( 'Custom badge', 'wumate' ),
			'chooseImage' => __( 'Choose image', 'wumate' ),
			'useImage'    => __( 'Use this image', 'wumate' ),
		]
	);
}

/**
 * Whether the current admin screen is the Wumate settings page.
 */
function wumate_is_settings_screen(): bool {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended
	return is_admin() && isset( $_GET['page'] ) && 'wumate' === sanitize_key( wp_unslash( $_GET['page'] ) );
}

/**
 * Render a settings table for a module (shared by settings providers).
 *
 * Uses the same markup and classes as the existing module settings so the
 * admin JS (dependencies, AJAX save) and CSS apply unchanged.
 *
 * Supported field keys:
 *   id, label, type (toggle|text|number|select|color|products|datetime|time|textarea|image), default,
 *   single / variations (products), sanitize (callable),
 *   placeholder, options (select), min/max (number), legacy (color),
 *   description, depends_on / depends_val.
 *
 * @param array[] $fields Field definitions.
 */
function wumate_render_settings_fields( array $fields ): void {
	echo '<table class="form-table"><tbody>';

	foreach ( $fields as $field ) {
		$option_id = 'wumate_' . $field['id'];
		$default   = $field['default'] ?? '';
		$value     = get_option( $option_id, null );
		$value     = ( null === $value || false === $value ) ? $default : $value;
		$dep_attr  = '';

		if ( ! empty( $field['depends_on'] ) ) {
			$dep_attr = sprintf(
				' data-depends-on="%s" data-depends-val="%s"',
				esc_attr( 'wumate_' . $field['depends_on'] ),
				esc_attr( $field['depends_val'] ?? '1' )
			);
		}

		// Controls with a single input get a real <label> in the row heading
		// (click the name to focus the field). Switches have their own label.
		$labelled = in_array( $field['type'], [ 'text', 'number', 'select', 'textarea', 'color', 'datetime', 'time', 'price' ], true );
		if ( $labelled ) {
			echo '<tr><th scope="row"><label for="' . esc_attr( $option_id ) . '">' . esc_html( $field['label'] ) . '</label></th><td>';
		} else {
			echo '<tr><th scope="row">' . esc_html( $field['label'] ) . '</th><td>';
		}
		// The row heading is not a <label>, so each control gets the field label as its accessible name.
		$aria = ' aria-label="' . esc_attr( wp_strip_all_tags( (string) $field['label'] ) ) . '"';
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- attributes escaped above.
		echo '<div class="wooast_field"' . $dep_attr . '>';

		switch ( $field['type'] ) {
			case 'toggle':
				printf(
					'<input type="hidden" name="%1$s" value="0" />' .
					'<input type="checkbox" name="%1$s" id="%1$s" value="1" %2$s%3$s />' .
					'<label for="%1$s">%4$s</label>',
					esc_attr( $option_id ),
					checked( 1, (int) $value, false ),
					$aria, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
					esc_html( wp_strip_all_tags( (string) $field['label'] ) )
				);
				break;

			case 'select':
				printf( '<select name="%1$s" id="%1$s" class="wumate-select"%2$s>', esc_attr( $option_id ), $aria ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				foreach ( (array) ( $field['options'] ?? [] ) as $opt_value => $opt_label ) {
					printf(
						'<option value="%1$s" %2$s>%3$s</option>',
						esc_attr( $opt_value ),
						selected( (string) $value, (string) $opt_value, false ),
						esc_html( $opt_label )
					);
				}
				echo '</select>';
				break;

			case 'number':
				printf(
					'<input type="number" name="%1$s" id="%1$s" value="%2$s" min="%3$s" max="%4$s" step="1" class="small-text wumate-number"%5$s />',
					esc_attr( $option_id ),
					esc_attr( (string) $value ),
					esc_attr( (string) ( $field['min'] ?? 0 ) ),
					esc_attr( (string) ( $field['max'] ?? 9999 ) ),
					$aria // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
				);
				break;

			case 'color':
				$color = sanitize_hex_color( (string) $value );
				if ( $color && in_array( strtolower( $color ), array_map( 'strtolower', (array) ( $field['legacy'] ?? [] ) ), true ) ) {
					$color = ''; // untouched old default → show the current default
				}
				printf(
					'<input type="color" name="%1$s" id="%1$s" value="%2$s" class="wumate-color"%3$s />',
					esc_attr( $option_id ),
					esc_attr( $color ? $color : (string) $default ),
					$aria // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
				);
				break;

			case 'products':
				// Hidden CSV input is what gets saved; the select (no name) is
				// WooCommerce's product search, synced by wumate-admin-fields.js.
				$ids = wumate_parse_id_list( (string) $value );
				printf( '<input type="hidden" name="%1$s" id="%1$s" value="%2$s" />', esc_attr( $option_id ), esc_attr( implode( ',', $ids ) ) );
				// 'single' => true: one product; 'variations' => true: specific variations can be picked.
				$single = ! empty( $field['single'] );
				if ( $single ) {
					$ids = array_slice( $ids, 0, 1 );
				}
				printf(
					'<select class="wc-product-search wumate-product-search"%3$s style="width:100%%;min-width:260px"%6$s data-wumate-target="%1$s" data-placeholder="%2$s" data-allow_clear="true" data-action="%4$s"%5$s>',
					esc_attr( $option_id ),
					esc_attr__( 'Search for a product…', 'wumate' ),
					$single ? '' : ' multiple="multiple"',
					! empty( $field['variations'] ) ? 'woocommerce_json_search_products_and_variations' : 'woocommerce_json_search_products',
					! empty( $field['variations'] ) ? '' : ' data-exclude_type="variation"',
					$aria // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
				);
				if ( $single ) {
					echo '<option value=""></option>';
				}
				foreach ( $ids as $pid ) {
					$p = function_exists( 'wc_get_product' ) ? wc_get_product( $pid ) : null;
					if ( $p ) {
						printf( '<option value="%1$d" selected="selected">%2$s</option>', (int) $pid, esc_html( wp_strip_all_tags( $p->get_formatted_name() ) ) );
					}
				}
				echo '</select>';
				break;

			case 'price':
				printf(
					'<input type="number" name="%1$s" id="%1$s" value="%2$s" min="0" step="0.01" class="small-text wumate-number wumate-price" placeholder="%3$s"%5$s /> <span class="wumate-currency">%4$s</span>',
					esc_attr( $option_id ),
					esc_attr( (string) $value ),
					esc_attr( $field['placeholder'] ?? '' ),
					esc_html( function_exists( 'get_woocommerce_currency_symbol' ) ? html_entity_decode( get_woocommerce_currency_symbol() ) : '' ),
					$aria // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
				);
				break;

			case 'datetime':
				printf(
					'<input type="datetime-local" name="%1$s" id="%1$s" value="%2$s" class="wumate-datetime"%3$s />',
					esc_attr( $option_id ),
					esc_attr( wumate_sanitize_datetime( (string) $value ) ),
					$aria // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
				);
				break;

			case 'time':
				printf(
					'<input type="time" name="%1$s" id="%1$s" value="%2$s" class="wumate-time"%3$s />',
					esc_attr( $option_id ),
					esc_attr( wumate_sanitize_time( (string) $value ) ),
					$aria // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
				);
				break;

			case 'textarea':
				printf(
					'<textarea name="%1$s" id="%1$s" rows="%3$d" class="large-text" placeholder="%4$s"%5$s>%2$s</textarea>',
					esc_attr( $option_id ),
					esc_textarea( (string) $value ),
					(int) ( $field['rows'] ?? 4 ),
					esc_attr( $field['placeholder'] ?? '' ),
					$aria // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
				);
				break;

			case 'image':
				$att = absint( $value );
				$src = $att ? wp_get_attachment_image_url( $att, 'thumbnail' ) : '';
				printf(
					'<div class="wumate-image-field" data-target="%1$s"><input type="hidden" name="%1$s" id="%1$s" value="%2$s" />' .
					'<span class="wumate-image-field__preview">%3$s</span>' .
					'<button type="button" class="button wumate-image-field__pick">%4$s</button> ' .
					'<button type="button" class="button-link wumate-image-field__remove"%5$s>%6$s</button></div>',
					esc_attr( $option_id ),
					esc_attr( $att ? (string) $att : '' ),
					$src ? '<img src="' . esc_url( $src ) . '" alt="" />' : '',
					esc_html__( 'Choose image', 'wumate' ),
					$att ? '' : ' hidden',
					esc_html__( 'Remove', 'wumate' )
				);
				break;

			default:
				printf(
					'<input type="text" name="%1$s" id="%1$s" value="%2$s" placeholder="%3$s" class="regular-text"%4$s />',
					esc_attr( $option_id ),
					esc_attr( (string) $value ),
					esc_attr( $field['placeholder'] ?? '' ),
					$aria // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
				);
		}

		echo '</div>';

		if ( ! empty( $field['description'] ) ) {
			echo '<p class="description">' . esc_html( $field['description'] ) . '</p>';
		}

		echo '</td></tr>';
	}

	echo '</tbody></table>';
}

/**
 * "Y-m-d\TH:i" (datetime-local) or ''.
 */
function wumate_sanitize_datetime( $value ): string {
	$value = str_replace( ' ', 'T', trim( (string) $value ) );
	return preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}/', $value ) ? substr( $value, 0, 16 ) : '';
}

/**
 * Non-negative decimal amount as a string ('' when empty).
 */
function wumate_sanitize_price( $value ): string {
	$value = trim( (string) $value );
	if ( '' === $value ) {
		return '';
	}
	$value = function_exists( 'wc_format_decimal' ) ? (string) wc_format_decimal( $value ) : (string) (float) $value;
	return (float) $value > 0 ? $value : '0';
}

/**
 * "H:i" or ''.
 */
function wumate_sanitize_time( $value ): string {
	return preg_match( '/^([01]\d|2[0-3]):[0-5]\d/', trim( (string) $value ) ) ? substr( trim( (string) $value ), 0, 5 ) : '';
}

/**
 * Let an option skip sanitize_text_field() in the AJAX save (its registered
 * sanitize_callback still runs). See wumate_raw_setting_keys.
 */
function wumate_add_raw_setting_key( string $option ): void {
	static $keys = null;
	if ( null === $keys ) {
		$keys = [];
		add_filter(
			'wumate_raw_setting_keys',
			static function ( $list ) use ( &$keys ) {
				return array_merge( (array) $list, $keys );
			}
		);
	}
	$keys[] = $option;
}

/**
 * Register Settings API entries for fields rendered by
 * wumate_render_settings_fields() (used by the options.php fallback).
 *
 * @param string  $option_group Option group.
 * @param array[] $fields       Field definitions.
 */
function wumate_register_settings_fields( string $option_group, array $fields ): void {
	foreach ( $fields as $field ) {
		switch ( $field['type'] ) {
			case 'toggle':
			case 'number':
				$args = [ 'type' => 'integer', 'sanitize_callback' => 'absint' ];
				break;
			case 'color':
				$args = [ 'type' => 'string', 'sanitize_callback' => 'sanitize_hex_color' ];
				break;
			case 'products':
				$args = [
					'type'              => 'string',
					'sanitize_callback' => static function ( $v ) {
						return implode( ',', wumate_parse_id_list( (string) $v ) );
					},
				];
				break;
			case 'image':
				$args = [ 'type' => 'integer', 'sanitize_callback' => 'absint' ];
				break;
			case 'price':
				$args = [ 'type' => 'string', 'sanitize_callback' => 'wumate_sanitize_price' ];
				break;
			case 'datetime':
				$args = [ 'type' => 'string', 'sanitize_callback' => 'wumate_sanitize_datetime' ];
				break;
			case 'time':
				$args = [ 'type' => 'string', 'sanitize_callback' => 'wumate_sanitize_time' ];
				break;
			case 'textarea':
				// Line breaks and basic HTML (links, bold) are kept: the AJAX save
				// skips sanitize_text_field() for raw keys and runs wp_kses_post().
				$args = [ 'type' => 'string', 'sanitize_callback' => 'wp_kses_post' ];
				wumate_add_raw_setting_key( 'wumate_' . $field['id'] );
				break;
			default:
				$args = [ 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ];
		}
		if ( isset( $field['sanitize'] ) && is_callable( $field['sanitize'] ) ) {
			$args['sanitize_callback'] = $field['sanitize'];
		}
		$args['default'] = $field['default'] ?? '';
		register_setting( $option_group, 'wumate_' . $field['id'], $args );
	}
}

// -----------------------------------------------------------------------------
// Single product helpers (shared by the single product modules)
// -----------------------------------------------------------------------------

/**
 * Whether the current page is a multi-vendor store page (a vendor's own
 * product listing): Dokan, WCFM Marketplace, WC Vendors, MultiVendorX.
 * YITH Multi Vendor store pages are vendor taxonomy archives, already
 * covered by is_product_taxonomy().
 */
function wumate_is_vendor_store_page(): bool {
	$is = ( function_exists( 'dokan_is_store_page' ) && dokan_is_store_page() )
		|| ( function_exists( 'wcfm_is_store_page' ) && wcfm_is_store_page() )
		|| ( class_exists( 'WCV_Vendors' ) && method_exists( 'WCV_Vendors', 'is_vendor_page' ) && WCV_Vendors::is_vendor_page() )
		|| ( function_exists( 'mvx_is_store_page' ) && mvx_is_store_page() );

	/**
	 * Filter whether the current page is a vendor store page.
	 *
	 * @param bool $is
	 */
	return (bool) apply_filters( 'wumate_is_vendor_store_page', $is );
}

// -----------------------------------------------------------------------------
// Side cart helpers (Add To Cart module, Cross-Sell)
// -----------------------------------------------------------------------------

/**
 * Name of another active side cart plugin, or '' when there is none.
 */
function wumate_external_side_cart(): string {
	$name = '';
	if ( defined( 'XOO_WSC_VERSION' ) ) {
		$name = 'Side Cart Woocommerce'; // XootiX "Side Cart Woocommerce | Woocommerce Cart".
	}

	/**
	 * Filter the name of another active side cart plugin ('' = none).
	 *
	 * @param string $name
	 */
	return (string) apply_filters( 'wumate_external_side_cart', $name );
}

/**
 * Whether Wumate's side cart panel is in use: Add To Cart module and Side
 * Cart Panel on.
 */
function wumate_cart_panel_active(): bool {
	return '1' === (string) wumate_get_option( 'cart_panel_enable', '0' )
		&& wumate_is_module_enabled( 'addtocart' );
}

/**
 * Whether Wumate opens something after add to cart (its side cart panel or
 * the cross-sell popup). Another side cart plugin then must not slide in by
 * itself as well, or two things open at once.
 */
function wumate_handles_added_to_cart(): bool {
	$on = wumate_cart_panel_active()
		|| ( '1' === (string) wumate_get_option( 'xsell_enable', '0' ) && wumate_is_module_enabled( 'crosssellpopup' ) );

	/**
	 * Filter whether another side cart plugin is kept from opening by itself
	 * after add to cart (its own cart icon still opens it).
	 *
	 * @param bool $on
	 */
	return (bool) apply_filters( 'wumate_quiet_external_side_cart', $on );
}

/**
 * Keep "Side Cart Woocommerce" from opening by itself after add to cart
 * while Wumate's side cart / cross-sell handle it. Only its script setting
 * for this page is changed; its saved settings are not touched.
 */
function wumate_quiet_external_side_cart(): void {
	if ( ! wp_script_is( 'xoo-wsc-main-js', 'enqueued' ) || ! wumate_handles_added_to_cart() ) {
		return;
	}
	wp_add_inline_script( 'xoo-wsc-main-js', 'if(window.xoo_wsc_params){window.xoo_wsc_params.autoOpenCart="no";}', 'before' );
}

/**
 * Whether $product is the main product of the current single product page
 * (not a related/upsell product or a product inside a block query).
 *
 * @param WC_Product|null $product
 */
function wumate_is_main_product( $product ): bool {
	return $product instanceof WC_Product
		&& function_exists( 'is_product' ) && is_product()
		&& (int) get_queried_object_id() === (int) $product->get_id();
}

/**
 * Whether the add-to-cart form will still be printed for $product on this
 * page (so content meant to sit next to it should wait for the form hooks).
 * False for out-of-stock / non-purchasable products, or when the theme removed
 * the form from the summary. Block themes print it from the Add to Cart block.
 *
 * @param WC_Product|null $product
 */
function wumate_single_form_will_print( $product ): bool {
	if ( ! $product instanceof WC_Product || ! $product->is_purchasable() || ! $product->is_in_stock() ) {
		return false;
	}
	return false !== has_action( 'woocommerce_single_product_summary', 'woocommerce_template_single_add_to_cart' )
		|| ( function_exists( 'wp_is_block_theme' ) && wp_is_block_theme() );
}

/**
 * Product of a block rendered inside a product query (Product Collection /
 * Query Loop / All Products), or null.
 *
 * @param WP_Block|null $block
 */
function wumate_query_block_product( $block ): ?WC_Product {
	if ( ! $block instanceof WP_Block ) {
		return null;
	}
	$ctx = (array) $block->context;
	if ( ( ! array_key_exists( 'queryId', $ctx ) && ! array_key_exists( 'query', $ctx ) ) || empty( $ctx['postId'] ) ) {
		return null;
	}
	$product = wc_get_product( (int) $ctx['postId'] );
	return $product instanceof WC_Product ? $product : null;
}

// -----------------------------------------------------------------------------
// Structured setting values (JSON lists / tables)
// -----------------------------------------------------------------------------

/**
 * Decode a JSON list stored in an option or product meta.
 *
 * @param mixed $raw
 * @return array[]
 */
function wumate_decode_json_list( $raw ): array {
	if ( is_array( $raw ) ) {
		return $raw;
	}
	$data = wumate_json_decode( $raw );
	return is_array( $data ) ? array_values( array_filter( $data, 'is_array' ) ) : [];
}

/**
 * json_decode() that also reads values stored with an extra layer of
 * slashes (product meta saved by Wumate 1.0.0 development builds).
 *
 * @param mixed $raw
 * @return mixed Decoded value or null.
 */
function wumate_json_decode( $raw ) {
	if ( ! is_string( $raw ) || '' === $raw ) {
		return null;
	}
	$data = json_decode( $raw, true );
	if ( null === $data && false !== strpos( $raw, '\\"' ) ) {
		$data = json_decode( wp_unslash( $raw ), true );
	}
	return $data;
}

/**
 * Normalize a size table: { head: string[], rows: string[][] }.
 * Every row gets the same number of cells as the header.
 *
 * @param mixed $raw JSON string or array.
 * @return array{head: string[], rows: string[][]}
 */
function wumate_normalize_table( $raw ): array {
	$data = is_array( $raw ) ? $raw : wumate_json_decode( (string) $raw );
	$head = [];
	$rows = [];

	if ( is_array( $data ) ) {
		foreach ( array_slice( (array) ( $data['head'] ?? [] ), 0, 20 ) as $cell ) {
			$head[] = sanitize_text_field( is_scalar( $cell ) ? (string) $cell : '' );
		}
		$cols = count( $head );
		foreach ( array_slice( (array) ( $data['rows'] ?? [] ), 0, 100 ) as $row ) {
			if ( ! is_array( $row ) || ! $cols ) {
				continue;
			}
			$cells = [];
			for ( $i = 0; $i < $cols; $i++ ) {
				$cells[] = sanitize_text_field( isset( $row[ $i ] ) && is_scalar( $row[ $i ] ) ? (string) $row[ $i ] : '' );
			}
			if ( '' !== implode( '', $cells ) ) {
				$rows[] = $cells;
			}
		}
	}

	return [ 'head' => $head, 'rows' => $rows ];
}

/**
 * Whether a normalized table has any content.
 */
function wumate_table_has_content( array $table ): bool {
	return ! empty( $table['head'] ) && '' !== implode( '', $table['head'] ) || ! empty( $table['rows'] );
}

/**
 * Render a normalized table as HTML.
 */
function wumate_table_html( array $table, string $class = 'wumate-table' ): string {
	$html = '<table class="' . esc_attr( $class ) . '">';
	if ( $table['head'] ) {
		$html .= '<thead><tr>';
		foreach ( $table['head'] as $cell ) {
			$html .= '<th scope="col">' . esc_html( $cell ) . '</th>';
		}
		$html .= '</tr></thead>';
	}
	$html .= '<tbody>';
	foreach ( $table['rows'] as $row ) {
		$html .= '<tr>';
		foreach ( $row as $i => $cell ) {
			$html .= 0 === $i ? '<th scope="row">' . esc_html( $cell ) . '</th>' : '<td>' . esc_html( $cell ) . '</td>';
		}
		$html .= '</tr>';
	}
	return $html . '</tbody></table>';
}

/**
 * Rich text output (tab content, FAQ answers): stored already filtered with
 * wp_kses_post(); format like post content and run shortcodes.
 */
function wumate_rich_text( string $html ): string {
	if ( '' === trim( $html ) ) {
		return '';
	}
	return do_shortcode( shortcode_unautop( wpautop( wptexturize( $html ) ) ) );
}

// -----------------------------------------------------------------------------
// Admin builders (repeater lists, table builder)
// -----------------------------------------------------------------------------

/**
 * Enqueue the repeater / table builder script (settings page and product
 * edit screen). Loads the WordPress editor for rich text fields.
 */
function wumate_enqueue_admin_builders(): void {
	if ( wp_script_is( 'wumate-admin-builders', 'enqueued' ) ) {
		return;
	}
	if ( function_exists( 'wp_enqueue_editor' ) ) {
		wp_enqueue_editor();
	}
	wp_enqueue_style( 'wumate-admin-builders', WUMATE_URL . 'assets/admin/css/wumate-admin-builders.css', [ 'dashicons' ], WUMATE_VERSION );
	wp_enqueue_script( 'wumate-admin-builders', WUMATE_URL . 'assets/admin/js/wumate-admin-builders.js', [ 'jquery', 'jquery-ui-sortable' ], WUMATE_VERSION, true );
	wp_localize_script(
		'wumate-admin-builders',
		'WumateBuilders',
		[
			'edit'      => __( 'Edit', 'wumate' ),
			'close'     => __( 'Close', 'wumate' ),
			'untitled'  => __( '(untitled)', 'wumate' ),
			'confirm'   => __( 'Remove this item?', 'wumate' ),
			'addRow'    => __( 'Add row', 'wumate' ),
			'addCol'    => __( 'Add column', 'wumate' ),
			'removeRow' => __( 'Remove row', 'wumate' ),
			'removeCol' => __( 'Remove column', 'wumate' ),
			'header'    => __( 'Header', 'wumate' ),
			'row'       => __( 'row', 'wumate' ),
			'labelHead' => __( 'Size', 'wumate' ),
			'colHead'   => __( 'Column name', 'wumate' ),
			'labelCell' => __( 'e.g. M', 'wumate' ),
			'rowOne'    => __( 'row', 'wumate' ),
			'rowMany'   => __( 'rows', 'wumate' ),
			'colOne'    => __( 'column', 'wumate' ),
			'colMany'   => __( 'columns', 'wumate' ),
			'replaceTable' => __( 'Replace this product\'s table with the global chart?', 'wumate' ),
			// Rule builder (Smart Rules).
			'rules'        => [
				'types'     => WUMATE_Rules_Engine::builder_types(),
				'ops'       => WUMATE_Rules_Engine::op_labels(),
				'roles'     => wumate_role_options(),
				'cats'      => (object) wumate_product_cat_options(),
				'add'       => __( 'Add condition', 'wumate' ),
				'remove'    => __( 'Remove condition', 'wumate' ),
				'none'      => __( 'No conditions yet — the action always runs.', 'wumate' ),
				'product'   => __( 'Search for a product…', 'wumate' ),
				'choose'    => __( 'Choose…', 'wumate' ),
				'from'      => __( 'from', 'wumate' ),
				'to'        => __( 'to', 'wumate' ),
			],
		]
	);
}

/**
 * Whether the current admin screen edits a product.
 */
function wumate_is_product_edit_screen(): bool {
	$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
	return $screen && 'product' === $screen->id;
}

/**
 * Repeater list (sortable items, each with its own fields), saved as JSON in
 * a hidden input. Item inputs have no name attribute, so only the JSON posts.
 *
 * @param array $args {
 *   @type string  $name     Hidden input name/id.
 *   @type array[] $items    Current items (each has an 'id').
 *   @type array[] $fields   [ key, label, type (text|textarea|rich|number|checkbox), title (bool), default, min, max, description ].
 *   @type string  $add      Add button label.
 *   @type string  $prefix   Item id prefix for new items.
 * }
 */
function wumate_render_repeater( array $args ): void {
	$name   = (string) $args['name'];
	$fields = (array) $args['fields'];

	printf(
		'<div class="wumate-repeater" data-target="%1$s" data-prefix="%2$s"><input type="hidden" name="%1$s" id="%1$s" value="%3$s" />',
		esc_attr( $name ),
		esc_attr( $args['prefix'] ?? 'item' ),
		esc_attr( (string) wp_json_encode( array_values( (array) $args['items'] ) ) )
	);
	echo '<div class="wumate-repeater__items">';
	foreach ( (array) $args['items'] as $item ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in wumate_repeater_item().
		echo wumate_repeater_item( $item, $fields );
	}
	echo '</div>';
	printf( '<button type="button" class="button wumate-repeater__add"><span class="dashicons dashicons-plus-alt2"></span> %s</button>', esc_html( $args['add'] ?? __( 'Add item', 'wumate' ) ) );
	$blank = [ 'id' => '__ID__' ];
	foreach ( $fields as $f ) {
		$blank[ $f['key'] ] = $f['default'] ?? '';
	}
	// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in wumate_repeater_item().
	echo '<script type="text/html" class="wumate-repeater__template">' . wumate_repeater_item( $blank, $fields, true ) . '</script>';
	echo '</div>';
}

/**
 * One repeater item.
 */
function wumate_repeater_item( array $item, array $fields, bool $open = false ): string {
	$id    = (string) ( $item['id'] ?? '' );
	$title = '';
	foreach ( $fields as $f ) {
		if ( ! empty( $f['title'] ) ) {
			$title = (string) ( $item[ $f['key'] ] ?? '' );
		}
	}

	$html  = '<div class="wumate-repeater__item' . ( $open ? ' is-open' : '' ) . '" data-id="' . esc_attr( $id ) . '">';
	$html .= '<div class="wumate-repeater__head">';
	$html .= '<span class="wumate-repeater__handle dashicons dashicons-menu" aria-hidden="true"></span>';
	$html .= '<span class="wumate-repeater__title">' . esc_html( '' !== $title ? $title : __( '(untitled)', 'wumate' ) ) . '</span>';
	$html .= '<button type="button" class="button-link wumate-repeater__toggle" aria-expanded="' . ( $open ? 'true' : 'false' ) . '">' . esc_html( $open ? __( 'Close', 'wumate' ) : __( 'Edit', 'wumate' ) ) . '</button>';
	$html .= '<button type="button" class="button-link wumate-repeater__remove" aria-label="' . esc_attr__( 'Remove', 'wumate' ) . '"><span class="dashicons dashicons-trash"></span></button>';
	$html .= '</div><div class="wumate-repeater__body"' . ( $open ? '' : ' hidden' ) . '>';

	foreach ( $fields as $f ) {
		$key   = (string) $f['key'];
		$value = $item[ $key ] ?? ( $f['default'] ?? '' );
		$fid   = 'wumate-rep-' . $id . '-' . $key;
		$attrs = ' data-key="' . esc_attr( $key ) . '"' . ( ! empty( $f['title'] ) ? ' data-title="1"' : '' );

		// 'show_for' => 'action=badge,popup': only shown while that select of the item has one of those values.
		$show_for = ! empty( $f['show_for'] ) ? ' data-show-for="' . esc_attr( (string) $f['show_for'] ) . '"' : '';
		$html    .= '<div class="wumate-repeater__field wumate-repeater__field--' . esc_attr( $f['type'] ) . '"' . $show_for . '>';

		switch ( $f['type'] ) {
			case 'checkbox':
				$html .= '<label><input type="checkbox" value="1"' . $attrs . checked( 1, (int) $value, false ) . ' /> ' . esc_html( $f['label'] ) . '</label>';
				break;
			case 'select':
				$html .= '<label for="' . esc_attr( $fid ) . '">' . esc_html( $f['label'] ) . '</label>';
				$html .= '<select id="' . esc_attr( $fid ) . '"' . $attrs . '>';
				foreach ( (array) ( $f['options'] ?? [] ) as $ov => $ol ) {
					$html .= '<option value="' . esc_attr( (string) $ov ) . '"' . selected( (string) $value, (string) $ov, false ) . '>' . esc_html( $ol ) . '</option>';
				}
				$html .= '</select>';
				break;
			case 'products':
				// WooCommerce product search (selectWoo); saved as a CSV of IDs.
				$html .= '<label for="' . esc_attr( $fid ) . '">' . esc_html( $f['label'] ) . '</label>';
				$html .= '<select id="' . esc_attr( $fid ) . '" class="wc-product-search" multiple="multiple" style="width:100%" data-action="woocommerce_json_search_products_and_variations" data-placeholder="' . esc_attr__( 'Search for a product…', 'wumate' ) . '"' . $attrs . '>';
				if ( '__ID__' !== $id ) {
					foreach ( wumate_parse_id_list( (string) $value ) as $pid ) {
						$p = function_exists( 'wc_get_product' ) ? wc_get_product( $pid ) : null;
						if ( $p ) {
							$html .= '<option value="' . (int) $pid . '" selected="selected">' . esc_html( wp_strip_all_tags( $p->get_formatted_name() ) ) . '</option>';
						}
					}
				}
				$html .= '</select>';
				break;
			case 'multiselect':
				// Enhanced multi-select over fixed options; saved as a CSV.
				$chosen = array_filter( array_map( 'trim', explode( ',', (string) $value ) ) );
				$html  .= '<label for="' . esc_attr( $fid ) . '">' . esc_html( $f['label'] ) . '</label>';
				$html  .= '<select id="' . esc_attr( $fid ) . '" class="wc-enhanced-select" multiple="multiple" style="width:100%" data-placeholder="' . esc_attr( $f['placeholder'] ?? '' ) . '"' . $attrs . '>';
				foreach ( (array) ( $f['options'] ?? [] ) as $ov => $ol ) {
					$html .= '<option value="' . esc_attr( (string) $ov ) . '"' . ( in_array( (string) $ov, $chosen, true ) ? ' selected="selected"' : '' ) . '>' . esc_html( $ol ) . '</option>';
				}
				$html .= '</select>';
				break;
			case 'conditions':
				// Rule builder (wumate-admin-builders.js) over a JSON list of
				// { type, op, value } rules (WUMATE_Rules_Engine).
				$rules  = WUMATE_Rules_Engine::normalize( is_string( $value ) ? $value : (array) $value );
				$labels = [];
				foreach ( $rules as $rule ) {
					if ( 'product' === $rule['type'] ) {
						foreach ( wumate_parse_id_list( $rule['value'] ) as $pid ) {
							$p = function_exists( 'wc_get_product' ) ? wc_get_product( $pid ) : null;
							$labels[ $pid ] = $p ? wp_strip_all_tags( $p->get_formatted_name() ) : '#' . $pid;
						}
					}
				}
				$html .= '<span class="wumate-repeater__label">' . esc_html( $f['label'] ) . '</span>';
				$html .= '<input type="hidden" value="' . esc_attr( (string) wp_json_encode( $rules ) ) . '"' . $attrs . ' />';
				$html .= '<div class="wumate-conds" data-labels="' . esc_attr( (string) wp_json_encode( (object) $labels ) ) . '"></div>';
				break;
			case 'number':
				$html .= '<label for="' . esc_attr( $fid ) . '">' . esc_html( $f['label'] ) . '</label>';
				$html .= sprintf( '<input type="number" id="%1$s" class="small-text" value="%2$s" min="%3$s" max="%4$s" step="1"%5$s />', esc_attr( $fid ), esc_attr( (string) $value ), esc_attr( (string) ( $f['min'] ?? 0 ) ), esc_attr( (string) ( $f['max'] ?? 999 ) ), $attrs );
				break;
			case 'textarea':
			case 'rich':
				$html .= '<label for="' . esc_attr( $fid ) . '">' . esc_html( $f['label'] ) . '</label>';
				$html .= sprintf(
					'<textarea id="%1$s" rows="6" class="large-text%2$s"%3$s>%4$s</textarea>',
					esc_attr( $fid ),
					'rich' === $f['type'] ? ' wumate-repeater__rich' : '',
					$attrs,
					esc_textarea( (string) $value )
				);
				break;
			default:
				$html .= '<label for="' . esc_attr( $fid ) . '">' . esc_html( $f['label'] ) . '</label>';
				$html .= sprintf( '<input type="text" id="%1$s" class="regular-text" value="%2$s"%3$s />', esc_attr( $fid ), esc_attr( (string) $value ), $attrs );
		}
		if ( ! empty( $f['description'] ) ) {
			$html .= '<p class="description">' . esc_html( $f['description'] ) . '</p>';
		}
		$html .= '</div>';
	}

	return $html . '</div></div>';
}

/**
 * Table builder (header row + data rows), saved as JSON in a hidden input.
 * The grid is drawn by wumate-admin-builders.js from that JSON.
 */
function wumate_render_table_builder( string $name, array $table ): void {
	printf(
		'<div class="wumate-table-builder" data-target="%1$s"><input type="hidden" name="%1$s" id="%1$s" value="%2$s" /><div class="wumate-table-builder__grid"></div></div>',
		esc_attr( $name ),
		esc_attr( (string) wp_json_encode( $table ) )
	);
}

/**
 * Sanitize a repeater item id (letters, digits, dashes).
 */
function wumate_sanitize_item_id( $id, string $prefix = 'item' ): string {
	$id = strtolower( (string) $id );
	return preg_match( '/^[a-z0-9-]{1,40}$/', $id ) ? $id : $prefix . '-' . substr( md5( uniqid( '', true ) ), 0, 8 );
}

// -----------------------------------------------------------------------------
// Live cart blocks (free shipping bar, cart notices…)
// -----------------------------------------------------------------------------

/**
 * Register a live cart block: HTML that depends on the cart and is
 * re-fetched (wc-ajax=wumate_cart_live) when the cart changes without a
 * page load (classic AJAX cart, mini-cart, side panel, Cart block).
 *
 * @param string   $key      Block key, e.g. 'fsb'.
 * @param callable $callback fn( string $context ): string — inner HTML.
 */
function wumate_cart_live_register( string $key, callable $callback ): void {
	$GLOBALS['wumate_cart_live'][ sanitize_key( $key ) ] = $callback;

	static $hooked = false;
	if ( ! $hooked ) {
		$hooked = true;
		add_action( 'wc_ajax_wumate_cart_live', 'wumate_cart_live_ajax' );
	}
}

/**
 * Wrapped live block markup for a context ('' inner HTML keeps an empty,
 * hidden wrapper so the block can appear later).
 */
function wumate_cart_live_block( string $key, string $context = '' ): string {
	$callback = $GLOBALS['wumate_cart_live'][ $key ] ?? null;
	if ( ! $callback ) {
		return '';
	}
	wumate_enqueue_cart_live();
	$inner = (string) call_user_func( $callback, $context );
	return sprintf(
		// Polite live region: screen readers announce the new text when the
		// cart changes without a page load (not on page load itself).
		'<div class="wumate-live wumate-live--%1$s" data-wumate-live="%1$s" data-wumate-context="%2$s" aria-live="polite"%3$s>%4$s</div>',
		esc_attr( $key ),
		esc_attr( $context ),
		'' === $inner ? ' hidden' : '',
		$inner
	);
}

/**
 * POST ?wc-ajax=wumate_cart_live  blocks[]=key|context → { "key|context": inner HTML }.
 * Read-only, current visitor's own cart.
 */
function wumate_cart_live_ajax(): void {
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- read-only view of the visitor's own cart.
	$requested = isset( $_POST['blocks'] ) && is_array( $_POST['blocks'] ) ? array_filter( map_deep( wp_unslash( $_POST['blocks'] ), 'sanitize_text_field' ), 'is_string' ) : [];
	$out       = [];
	foreach ( array_slice( $requested, 0, 20 ) as $block ) {
		$parts    = explode( '|', sanitize_text_field( (string) $block ), 2 );
		$key      = sanitize_key( $parts[0] );
		$context  = sanitize_key( $parts[1] ?? '' );
		$callback = $GLOBALS['wumate_cart_live'][ $key ] ?? null;
		if ( $callback ) {
			$out[ $key . '|' . $context ] = (string) call_user_func( $callback, $context );
		}
	}
	nocache_headers();
	wp_send_json_success( $out );
}

function wumate_enqueue_cart_live(): void {
	if ( wp_script_is( 'wumate-cart-live', 'enqueued' ) || ! class_exists( 'WC_AJAX' ) ) {
		return;
	}
	wp_enqueue_script( 'wumate-cart-live', WUMATE_URL . 'assets/public/js/wumate-cart-live.js', [], WUMATE_VERSION, true );
	wp_localize_script(
		'wumate-cart-live',
		'WumateCartLive',
		[
			'url'      => WC_AJAX::get_endpoint( 'wumate_cart_live' ),
			/**
			 * Live block keys printed in the mini-cart (context "minicart") that
			 * the script restores when a theme replaces the mini-cart without them.
			 *
			 * @param string[] $keys
			 */
			'minicart' => array_values( array_map( 'sanitize_key', (array) apply_filters( 'wumate_cart_live_minicart', [] ) ) ),
		]
	);
}

/**
 * Whether a parsed block is the page's WooCommerce Cart block.
 */
function wumate_is_cart_block( $parsed_block ): bool {
	return is_array( $parsed_block ) && 'woocommerce/cart' === ( $parsed_block['blockName'] ?? '' );
}

// -----------------------------------------------------------------------------
// Product cards (Recently Viewed, Cross-sell popup)
// -----------------------------------------------------------------------------

/**
 * Product Badges module frontend when that module is on.
 *
 * @return object|null
 */
function wumate_badges_frontend() {
	$module = function_exists( 'wumate_get_module' ) ? wumate_get_module( 'productbadges' ) : null;
	$front  = $module ? $module->frontend() : null;
	return ( $front && method_exists( $front, 'badges_html' ) ) ? $front : null;
}

/**
 * Scripts/styles product cards rely on: WooCommerce AJAX add to cart and the
 * badge styles. Call while the page is rendering (before wp_footer).
 */
function wumate_card_assets(): void {
	if ( wp_script_is( 'wc-add-to-cart', 'registered' ) ) {
		wp_enqueue_script( 'wc-add-to-cart' );
	}
	if ( wumate_badges_frontend() ) {
		wp_enqueue_style( 'wumate-badges', WUMATE_URL . 'assets/public/css/wumate-badges.css', [], WUMATE_VERSION );
	}
}

/**
 * Product card: image + Wumate badges, name, price, the theme's loop
 * add-to-cart button. '' for products that are not published/visible.
 *
 * @param int    $id     Product ID.
 * @param string $prefix BEM class prefix, e.g. 'wumate-rv__'.
 */
function wumate_product_card_html( int $id, string $prefix ): string {
	$p = function_exists( 'wc_get_product' ) ? wc_get_product( $id ) : null;
	if ( ! $p instanceof WC_Product || 'publish' !== $p->get_status() || ! $p->is_visible() || $p->is_type( 'variation' ) ) {
		return '';
	}

	global $product, $post;
	$prev_product = $product;
	$prev_post    = $post;
	$product      = $p;
	$post         = get_post( $id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restored below.
	setup_postdata( $post );

	$badges = wumate_badges_frontend();

	ob_start();
	if ( function_exists( 'woocommerce_template_loop_add_to_cart' ) ) {
		woocommerce_template_loop_add_to_cart();
	}
	$button = (string) ob_get_clean();

	$html = sprintf(
		'<li class="%1$sitem"><a class="%1$slink" href="%2$s"><span class="%1$smedia">%3$s%4$s</span><span class="%1$sname">%5$s</span></a><span class="%1$sprice price">%6$s</span>%7$s</li>',
		esc_attr( $prefix ),
		esc_url( $p->get_permalink() ),
		$p->get_image( 'woocommerce_thumbnail', [ 'loading' => 'lazy', 'alt' => '' ] ), // the name is in the same link
		$badges ? $badges->badges_html( $p ) : '',
		esc_html( $p->get_name() ),
		wp_kses_post( $p->get_price_html() ),
		'' !== trim( $button ) ? '<div class="' . esc_attr( $prefix ) . 'actions">' . $button . '</div>' : ''
	);

	$product = $prev_product;
	$post    = $prev_post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	if ( $post ) {
		setup_postdata( $post );
	} else {
		wp_reset_postdata();
	}
	return $html;
}

/**
 * Whether the checkout page uses the Checkout block.
 */
function wumate_checkout_is_block(): bool {
	$id = function_exists( 'wc_get_page_id' ) ? wc_get_page_id( 'checkout' ) : 0;
	return $id > 0 && has_block( 'woocommerce/checkout', $id );
}

/**
 * Info / warning / success notice box (cart and checkout notices). $html is
 * stored with wp_kses_post(); styles: wumate-cart-notices.css.
 */
function wumate_notice_html( string $html, string $type = 'info' ): string {
	$icons = [
		'info'    => '<path d="M12 8h.01M11 12h1v5h1"/><circle cx="12" cy="12" r="9"/>',
		'warning' => '<path d="M12 4 2.5 20h19z"/><path d="M12 10v4M12 17h.01"/>',
		'success' => '<circle cx="12" cy="12" r="9"/><path d="m8 12.5 2.5 2.5L16 9.5"/>',
	];
	$type = isset( $icons[ $type ] ) ? $type : 'info';
	return sprintf(
		'<div class="wumate-cart-notice wumate-cart-notice--%1$s" role="%2$s"><span class="wumate-cart-notice__icon" aria-hidden="true"><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" focusable="false">%3$s</svg></span><div class="wumate-cart-notice__text">%4$s</div></div>',
		esc_attr( $type ),
		'warning' === $type ? 'alert' : 'status',
		$icons[ $type ],
		wumate_rich_text( wp_kses_post( $html ) )
	);
}

// -----------------------------------------------------------------------------
// Cart discounts (BOGO deals, Smart Rules)
// -----------------------------------------------------------------------------

/**
 * Add a discount line to the cart totals (a negative fee). Call from
 * woocommerce_cart_calculate_fees.
 *
 * $amount is in the store's price terms (including tax when prices are
 * entered including tax). With taxes on, the fee is taxable so the tax is
 * reduced too.
 *
 * @param WC_Cart $cart
 * @param string  $id        Unique fee ID.
 * @param string  $label     Shown in the cart totals and on the order.
 * @param float   $amount    Discount (positive number).
 * @param string  $tax_class Tax class of the discounted items.
 */
function wumate_add_cart_discount( $cart, string $id, string $label, float $amount, string $tax_class = '' ): void {
	if ( ! $cart instanceof WC_Cart || $amount <= 0 ) {
		return;
	}
	$taxable = wc_tax_enabled();
	if ( $taxable && wc_prices_include_tax() ) {
		$rates   = WC_Tax::get_rates( $tax_class, WC()->customer );
		$amount -= array_sum( WC_Tax::calc_tax( $amount, $rates, true ) );
	}
	$cart->fees_api()->add_fee(
		[
			'id'        => sanitize_title( $id ),
			'name'      => '' !== trim( $label ) ? $label : __( 'Discount', 'wumate' ),
			'amount'    => -1 * round( $amount, wc_get_price_decimals() ),
			'taxable'   => $taxable,
			'tax_class' => $tax_class,
		]
	);
}

/**
 * product_cat options for admin selects: term_id => name (child names indented).
 *
 * @return array<int, string>
 */
function wumate_product_cat_options(): array {
	$terms = get_terms( [ 'taxonomy' => 'product_cat', 'hide_empty' => false, 'orderby' => 'name' ] );
	if ( is_wp_error( $terms ) ) {
		return [];
	}
	$out = [];
	foreach ( $terms as $term ) {
		$depth                    = count( get_ancestors( $term->term_id, 'product_cat', 'taxonomy' ) );
		$out[ (int) $term->term_id ] = str_repeat( '— ', $depth ) . $term->name;
	}
	return $out;
}

/**
 * Roles for admin selects, "guest" (not logged in) first.
 *
 * @return array<string, string>
 */
function wumate_role_options(): array {
	$roles = [ 'guest' => __( 'Guest (not logged in)', 'wumate' ) ];
	foreach ( wp_roles()->get_names() as $slug => $name ) {
		$roles[ $slug ] = translate_user_role( $name );
	}
	return $roles;
}

// -----------------------------------------------------------------------------
// Option loading
// -----------------------------------------------------------------------------

/**
 * Load every wumate_* option with one query, so reading an option that was
 * never saved (module switches, untouched feature settings) does not cost a
 * database query each. Saved options are put in the options cache; names
 * without a row are added to WordPress' "notoptions" cache the first time
 * they are read, so get_option() returns its default without a query.
 * Options added, updated or deleted later in the request stay correct.
 * Skipped with a persistent object cache, which already caches options.
 */
function wumate_prime_options(): void {
	static $done = false;
	if ( $done || wp_using_ext_object_cache() ) {
		return;
	}
	$done = true;

	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$rows = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'wumate_' ) . '%' ) );
	if ( ! is_array( $rows ) ) {
		return;
	}

	$alloptions = wp_load_alloptions();
	$known      = [];
	foreach ( $rows as $row ) {
		$known[ $row->option_name ] = true;
		if ( ! isset( $alloptions[ $row->option_name ] ) ) {
			wp_cache_add( $row->option_name, $row->option_value, 'options' );
		}
	}
	$GLOBALS['wumate_known_options'] = $known;

	add_filter(
		'pre_option',
		static function ( $pre, $option ) {
			if ( false === $pre && 0 === strpos( (string) $option, 'wumate_' ) && ! isset( $GLOBALS['wumate_known_options'][ $option ] ) ) {
				$notoptions = wp_cache_get( 'notoptions', 'options' );
				$notoptions = is_array( $notoptions ) ? $notoptions : [];
				if ( ! isset( $notoptions[ $option ] ) ) {
					$notoptions[ $option ] = true;
					wp_cache_set( 'notoptions', $notoptions, 'options' );
				}
			}
			return $pre;
		},
		10,
		2
	);
	$remember = static function ( $option ) {
		if ( 0 === strpos( (string) $option, 'wumate_' ) ) {
			$GLOBALS['wumate_known_options'][ $option ] = true;
		}
	};
	add_action( 'added_option', $remember );
	add_action( 'updated_option', $remember );
	add_action(
		'deleted_option',
		static function ( $option ) {
			unset( $GLOBALS['wumate_known_options'][ $option ] );
		}
	);
}
