<?php
/**
 * Shared rules engine.
 *
 * A rule is [ 'type' => …, 'op' => …, 'value' => … ]; a rule set matches
 * when all (match 'all') or any (match 'any') of its rules match a context.
 * The cart / customer rules are also evaluated in the browser by
 * wumate-rules.js (window.WumateRules.evaluate), so live UI and server
 * checks agree (checkout field editor).
 *
 * Rule types:
 *   shipping_country  op is|is_not   value: comma-separated country codes
 *   billing_country   op is|is_not   value: comma-separated country codes
 *   payment_method    op is|is_not   value: comma-separated gateway IDs
 *   cart_total        op gt|gte|lt|lte|eq  value: amount (cart subtotal as displayed)
 *   product_in_cart   op is|is_not   value: comma-separated product IDs
 *   user_role         op is|is_not   value: comma-separated roles ("guest" = logged out)
 *   product           op is|is_not   value: product IDs — the product being shown
 *                                    (product context) or any cart item (cart context)
 *   product_cat       op is|is_not   value: category IDs (child categories included),
 *                                    same product / cart meaning as "product"
 *   order_count       op gt|gte|lt|lte|eq  value: number of orders the customer placed
 *                                    (processing, completed, on-hold); guests: by billing email
 *   date_range        op is|is_not   value: "start|end" (Y-m-d\TH:i, site time; either side may be empty)
 *   time_range        op is|is_not   value: "HH:MM|HH:MM" every day, site time (may cross midnight)
 *   stock_level       op gt|gte|lt|lte|eq  value: stock quantity — the product (product context)
 *                                    or the lowest of the cart items (cart context); only
 *                                    products that track stock match
 *
 * Every evaluation made through check() / log() is recorded for the Rule
 * Debugger (admins only, when it is switched on).
 *
 * @package Wumate
 * @since   1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! class_exists( 'WUMATE_Rules_Engine' ) ) :

class WUMATE_Rules_Engine {

	const TYPES   = [ 'shipping_country', 'billing_country', 'payment_method', 'cart_total', 'product_in_cart', 'user_role', 'product', 'product_cat', 'order_count', 'date_range', 'time_range', 'stock_level' ];
	const NUMERIC = [ 'cart_total', 'order_count', 'stock_level' ];
	const NUM_OPS = [ 'gt', 'gte', 'lt', 'lte', 'eq' ];

	/** Statuses that count as a placed order (order_count). */
	const ORDER_STATUSES = [ 'wc-processing', 'wc-completed', 'wc-on-hold' ];

	/** @var array<string, int> order_count cache (per customer / email). */
	private static $order_counts = [];

	/** @var array<string, array> Evaluations recorded this request (Rule Debugger). */
	private static $log = [];

	/** @var bool|null */
	private static $debug = null;

	// -------------------------------------------------------------------------
	// Rules
	// -------------------------------------------------------------------------

	/**
	 * Normalize a rule list (unknown types/operators dropped).
	 *
	 * @param mixed $rules
	 * @return array<int, array{type: string, op: string, value: string}>
	 */
	public static function normalize( $rules ): array {
		if ( is_string( $rules ) ) {
			$rules = wumate_json_decode( $rules );
		}
		$out = [];
		foreach ( array_slice( (array) $rules, 0, 10 ) as $rule ) {
			if ( ! is_array( $rule ) ) {
				continue;
			}
			$type = (string) ( $rule['type'] ?? '' );
			if ( ! in_array( $type, self::TYPES, true ) ) {
				continue;
			}
			$op  = (string) ( $rule['op'] ?? '' );
			$raw = (string) ( $rule['value'] ?? '' );

			if ( in_array( $type, self::NUMERIC, true ) ) {
				$op    = in_array( $op, self::NUM_OPS, true ) ? $op : 'gt';
				$value = (string) wc_format_decimal( '' !== trim( $raw ) ? $raw : '0' );
			} else {
				$op = 'is_not' === $op ? 'is_not' : 'is';
				if ( 'date_range' === $type ) {
					$parts = array_pad( explode( '|', $raw, 2 ), 2, '' );
					$value = wumate_sanitize_datetime( $parts[0] ) . '|' . wumate_sanitize_datetime( $parts[1] );
				} elseif ( 'time_range' === $type ) {
					$parts = array_pad( explode( '|', $raw, 2 ), 2, '' );
					$value = wumate_sanitize_time( $parts[0] ) . '|' . wumate_sanitize_time( $parts[1] );
				} elseif ( in_array( $type, [ 'product', 'product_cat', 'product_in_cart' ], true ) ) {
					$value = implode( ',', wumate_parse_id_list( $raw ) );
				} else {
					$value = implode( ',', array_filter( array_map( 'sanitize_text_field', array_map( 'trim', explode( ',', $raw ) ) ) ) );
				}
			}
			$out[] = [ 'type' => $type, 'op' => $op, 'value' => $value ];
		}
		return $out;
	}

	/**
	 * Cart / customer context, merged with $overrides (e.g. values posted by
	 * the checkout form). "product", "product_cat" and "stock_level" describe
	 * the cart items here; see product_context() for a single product.
	 *
	 * @param array $overrides
	 * @return array
	 */
	public static function context( array $overrides = [] ): array {
		$ctx = [
			'shipping_country' => '',
			'billing_country'  => '',
			'billing_email'    => '',
			'payment_method'   => '',
			'cart_total'       => 0.0,
			'product_in_cart'  => [],
			'product'          => [],
			'product_cat'      => [],
			'stock_level'      => null,
			'user_role'        => [ 'guest' ],
			'scope'            => 'cart',
		];

		if ( function_exists( 'WC' ) && WC()->customer ) {
			$ctx['shipping_country'] = (string) WC()->customer->get_shipping_country();
			$ctx['billing_country']  = (string) WC()->customer->get_billing_country();
			$ctx['billing_email']    = (string) WC()->customer->get_billing_email();
		}
		if ( function_exists( 'WC' ) && WC()->session ) {
			$ctx['payment_method'] = (string) WC()->session->get( 'chosen_payment_method', '' );
		}
		if ( function_exists( 'WC' ) && WC()->cart ) {
			$ctx['cart_total'] = (float) WC()->cart->get_displayed_subtotal();
			$ids               = [];
			$cats              = [];
			$stock             = null;
			foreach ( WC()->cart->get_cart() as $line ) {
				$ids[] = (int) $line['product_id'];
				if ( ! empty( $line['variation_id'] ) ) {
					$ids[] = (int) $line['variation_id'];
				}
				$cats = array_merge( $cats, self::product_cats( (int) $line['product_id'] ) );
				$qty  = isset( $line['data'] ) ? self::stock_of( $line['data'] ) : null;
				if ( null !== $qty ) {
					$stock = null === $stock ? $qty : min( $stock, $qty );
				}
			}
			$ctx['product_in_cart'] = array_values( array_unique( $ids ) );
			$ctx['product']         = $ctx['product_in_cart'];
			$ctx['product_cat']     = array_values( array_unique( $cats ) );
			$ctx['stock_level']     = $stock;
		}
		$user = wp_get_current_user();
		if ( $user->exists() ) {
			$ctx['user_role'] = array_values( (array) $user->roles );
		}

		return array_merge( $ctx, $overrides );
	}

	/**
	 * Context for one product (badges, product page messages): the cart /
	 * customer context, with "product", "product_cat" and "stock_level"
	 * describing $product.
	 *
	 * @param WC_Product $product
	 */
	public static function product_context( $product, array $overrides = [] ): array {
		static $base = null;
		if ( null === $base ) {
			$base = self::context();
		}
		if ( ! $product instanceof WC_Product ) {
			return array_merge( $base, $overrides );
		}
		$parent = $product->get_parent_id();
		$ids    = array_values( array_filter( [ $product->get_id(), $parent ] ) );
		return array_merge(
			$base,
			[
				'product'     => $ids,
				'product_cat' => self::product_cats( $parent ? $parent : $product->get_id() ),
				'stock_level' => self::stock_of( $product ),
				'scope'       => 'product',
				'product_id'  => $product->get_id(),
			],
			$overrides
		);
	}

	/**
	 * Category IDs of a product, with their parent categories.
	 *
	 * @return int[]
	 */
	public static function product_cats( int $product_id ): array {
		static $cache = [];
		if ( isset( $cache[ $product_id ] ) ) {
			return $cache[ $product_id ];
		}
		$ids = function_exists( 'wc_get_product_term_ids' ) ? wc_get_product_term_ids( $product_id, 'product_cat' ) : [];
		$all = [];
		foreach ( $ids as $id ) {
			$all[] = (int) $id;
			foreach ( get_ancestors( (int) $id, 'product_cat', 'taxonomy' ) as $anc ) {
				$all[] = (int) $anc;
			}
		}
		return $cache[ $product_id ] = array_values( array_unique( $all ) );
	}

	/**
	 * Stock quantity of a product that tracks stock, else null.
	 *
	 * @param WC_Product $product
	 */
	public static function stock_of( $product ): ?int {
		return ( $product instanceof WC_Product && $product->managing_stock() ) ? (int) $product->get_stock_quantity() : null;
	}

	/**
	 * Orders placed by the current customer (or $email): processing, completed
	 * and on-hold. Guests without a known email count as 0.
	 */
	public static function order_count( string $email = '' ): int {
		$user_id = get_current_user_id();
		$email   = sanitize_email( $email );
		$key     = $user_id . '|' . strtolower( $email );
		if ( isset( self::$order_counts[ $key ] ) ) {
			return self::$order_counts[ $key ];
		}
		if ( ! function_exists( 'wc_get_orders' ) || ( ! $user_id && '' === $email ) ) {
			return self::$order_counts[ $key ] = 0;
		}
		/**
		 * Order statuses that count as a placed order (order_count rule, first order discount).
		 *
		 * @param string[] $statuses
		 */
		$statuses = (array) apply_filters( 'wumate_rules_order_statuses', self::ORDER_STATUSES );
		$ids      = [];
		if ( $user_id ) {
			$ids = wc_get_orders( [ 'customer_id' => $user_id, 'status' => $statuses, 'limit' => 20, 'return' => 'ids' ] );
		}
		if ( '' !== $email ) {
			$ids = array_merge( $ids, wc_get_orders( [ 'billing_email' => $email, 'status' => $statuses, 'limit' => 20, 'return' => 'ids' ] ) );
		}
		return self::$order_counts[ $key ] = count( array_unique( array_map( 'intval', (array) $ids ) ) );
	}

	/**
	 * Whether a rule set matches. An empty rule set always matches.
	 *
	 * @param array  $rules   Normalized rules.
	 * @param array  $context From context() / product_context().
	 * @param string $match   all | any.
	 */
	public static function matches( array $rules, array $context, string $match = 'all' ): bool {
		if ( ! $rules ) {
			return true;
		}
		foreach ( $rules as $rule ) {
			$ok = self::rule_matches( $rule, $context );
			if ( 'any' === $match && $ok ) {
				return true;
			}
			if ( 'any' !== $match && ! $ok ) {
				return false;
			}
		}
		return 'any' !== $match;
	}

	/**
	 * Evaluate a rule set and record the result for the Rule Debugger.
	 *
	 * @param string $source Unique key, e.g. 'free_gift' or 'smart_rule:rule-ab12'.
	 * @param string $label  Shown in the debugger, e.g. 'Free Gift'.
	 * @param array  $rules  Normalized rules.
	 * @param array  $context
	 * @param string $match  all | any.
	 * @param string $action What happens when it matches (debugger text).
	 */
	public static function check( string $source, string $label, array $rules, array $context, string $match = 'all', string $action = '' ): bool {
		$matched = self::matches( $rules, $context, $match );
		if ( self::debugging() ) {
			$checks = [];
			foreach ( $rules as $rule ) {
				$checks[] = [ 'label' => self::describe( $rule ), 'ok' => self::rule_matches( $rule, $context ) ];
			}
			if ( ! $rules ) {
				$checks[] = [ 'label' => __( 'No conditions (always matches)', 'wumate' ), 'ok' => true ];
			}
			self::log( $source, $label, $checks, $matched, $action, $context, $match );
		}
		return $matched;
	}

	/**
	 * Record an evaluation made outside check() (e.g. quantity deals).
	 *
	 * @param array[] $checks [ 'label' => string, 'ok' => bool ].
	 */
	public static function log( string $source, string $label, array $checks, bool $matched, string $action = '', array $context = [], string $match = 'all' ): void {
		if ( ! self::debugging() ) {
			return;
		}
		$key = $source;
		if ( 'product' === ( $context['scope'] ?? '' ) && ! empty( $context['product_id'] ) ) {
			$key .= '@' . (int) $context['product_id'];
		}
		self::$log[ $key ] = [
			'source'  => $source,
			'label'   => $label,
			'checks'  => $checks,
			'matched' => $matched,
			'action'  => $action,
			'match'   => $match,
			'product' => 'product' === ( $context['scope'] ?? '' ) ? (int) ( $context['product_id'] ?? 0 ) : 0,
			'time'    => time(),
			'where'   => self::where(),
		];
		WUMATE_Rule_Debugger::remember( $key, self::$log[ $key ] );
	}

	/**
	 * Evaluations recorded this request.
	 */
	public static function request_log(): array {
		return self::$log;
	}

	/**
	 * Whether evaluations are recorded (debugger on, store manager).
	 */
	public static function debugging(): bool {
		if ( null === self::$debug ) {
			if ( ! did_action( 'init' ) ) {
				return false; // the current user is not known yet
			}
			self::$debug = class_exists( 'WUMATE_Rule_Debugger' ) && WUMATE_Rule_Debugger::active();
		}
		return self::$debug;
	}

	private static function where(): string {
		if ( wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || isset( $_GET['wc-ajax'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return __( 'cart update', 'wumate' );
		}
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_parse_url( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH ) : '';
		return '' !== $uri ? $uri : '/';
	}

	// -------------------------------------------------------------------------
	// Single rule
	// -------------------------------------------------------------------------

	private static function rule_matches( array $rule, array $context ): bool {
		$type  = $rule['type'];
		$value = $rule['value'];
		$is    = 'is_not' !== $rule['op'];

		if ( in_array( $type, self::NUMERIC, true ) ) {
			if ( 'order_count' === $type ) {
				$have = (float) ( $context['order_count'] ?? self::order_count( (string) ( $context['billing_email'] ?? '' ) ) );
			} elseif ( 'stock_level' === $type ) {
				if ( null === ( $context['stock_level'] ?? null ) ) {
					return false; // stock is not tracked
				}
				$have = (float) $context['stock_level'];
			} else {
				$have = (float) ( $context[ $type ] ?? 0 );
			}
			return self::compare( $have, (string) $rule['op'], (float) $value );
		}

		if ( 'date_range' === $type || 'time_range' === $type ) {
			$now = isset( $context['now'] ) ? (int) $context['now'] : time();
			$hit = 'date_range' === $type ? self::in_date_range( $value, $now ) : self::in_time_range( $value, $now );
			return $is ? $hit : ! $hit;
		}

		$wanted = array_filter( array_map( 'strtolower', array_map( 'trim', explode( ',', $value ) ) ) );
		$have   = array_map( 'strtolower', array_map( 'strval', (array) ( $context[ $type ] ?? [] ) ) );
		$hit    = (bool) array_intersect( $wanted, $have );

		return $is ? $hit : ! $hit;
	}

	private static function compare( float $have, string $op, float $value ): bool {
		switch ( $op ) {
			case 'gte':
				return $have >= $value;
			case 'lt':
				return $have < $value;
			case 'lte':
				return $have <= $value;
			case 'eq':
				return abs( $have - $value ) < 0.00001;
			default:
				return $have > $value;
		}
	}

	private static function in_date_range( string $value, int $now ): bool {
		list( $start, $end ) = array_pad( explode( '|', $value, 2 ), 2, '' );
		$tz = wp_timezone();
		if ( '' !== $start ) {
			$s = date_create_immutable( $start, $tz );
			if ( $s && $now < $s->getTimestamp() ) {
				return false;
			}
		}
		if ( '' !== $end ) {
			$e = date_create_immutable( $end, $tz );
			if ( $e && $now > $e->getTimestamp() ) {
				return false;
			}
		}
		return true;
	}

	private static function in_time_range( string $value, int $now ): bool {
		list( $start, $end ) = array_pad( explode( '|', $value, 2 ), 2, '' );
		if ( '' === $start && '' === $end ) {
			return true;
		}
		$minute = (int) wp_date( 'G', $now ) * 60 + (int) wp_date( 'i', $now );
		$from   = '' !== $start ? self::minutes( $start ) : 0;
		$to     = '' !== $end ? self::minutes( $end ) : 1439;
		// "22:00 → 06:00" crosses midnight.
		return $from <= $to ? ( $minute >= $from && $minute <= $to ) : ( $minute >= $from || $minute <= $to );
	}

	private static function minutes( string $hhmm ): int {
		$p = explode( ':', $hhmm );
		return (int) $p[0] * 60 + (int) ( $p[1] ?? 0 );
	}

	// -------------------------------------------------------------------------
	// Labels (admin builder + debugger)
	// -------------------------------------------------------------------------

	/**
	 * Condition types offered by the rule builder: type => [ label, kind ].
	 * kind: number | products | cats | roles | daterange | timerange | text.
	 */
	public static function builder_types(): array {
		return [
			'cart_total'  => [ __( 'Cart subtotal', 'wumate' ), 'number' ],
			'product'     => [ __( 'Product', 'wumate' ), 'products' ],
			'product_cat' => [ __( 'Product category', 'wumate' ), 'cats' ],
			'user_role'   => [ __( 'User role', 'wumate' ), 'roles' ],
			'order_count' => [ __( 'Orders placed by the customer', 'wumate' ), 'number' ],
			'date_range'  => [ __( 'Date / time range', 'wumate' ), 'daterange' ],
			'time_range'  => [ __( 'Time of day', 'wumate' ), 'timerange' ],
			'stock_level' => [ __( 'Stock level', 'wumate' ), 'number' ],
		];
	}

	public static function op_labels(): array {
		return [
			'is'     => __( 'is', 'wumate' ),
			'is_not' => __( 'is not', 'wumate' ),
			'gt'     => __( 'more than', 'wumate' ),
			'gte'    => __( 'at least', 'wumate' ),
			'lt'     => __( 'less than', 'wumate' ),
			'lte'    => __( 'at most', 'wumate' ),
			'eq'     => __( 'exactly', 'wumate' ),
			'in'     => __( 'is within', 'wumate' ),
			'not_in' => __( 'is outside', 'wumate' ),
		];
	}

	/**
	 * Human-readable rule, e.g. "Cart subtotal at least 50".
	 */
	public static function describe( array $rule ): string {
		$types = self::builder_types();
		$ops   = self::op_labels();
		$type  = $rule['type'];
		$label = $types[ $type ][0] ?? ucwords( str_replace( '_', ' ', $type ) );
		$op    = $rule['op'];
		$value = (string) $rule['value'];

		switch ( $type ) {
			case 'product':
			case 'product_in_cart':
				$names = [];
				foreach ( wumate_parse_id_list( $value ) as $id ) {
					$p       = wc_get_product( $id );
					$names[] = $p ? $p->get_name() : '#' . $id;
				}
				$value = implode( ', ', $names );
				break;
			case 'product_cat':
				$names = [];
				foreach ( wumate_parse_id_list( $value ) as $id ) {
					$term    = get_term( $id, 'product_cat' );
					$names[] = ( $term && ! is_wp_error( $term ) ) ? $term->name : '#' . $id;
				}
				$value = implode( ', ', $names );
				break;
			case 'date_range':
			case 'time_range':
				list( $a, $b ) = array_pad( explode( '|', $value, 2 ), 2, '' );
				$value = str_replace( 'T', ' ', ( '' !== $a ? $a : '…' ) . ' → ' . ( '' !== $b ? $b : '…' ) );
				$op    = 'is_not' === $op ? 'not_in' : 'in';
				break;
		}
		return trim( $label . ' ' . ( $ops[ $op ] ?? $op ) . ' ' . $value );
	}
}

endif;
