<?php
/**
 * Rule Debugger.
 *
 * When switched on (Offers & Rules → Rule Debugger), store managers see a
 * "Wumate Rules" panel on the storefront (admin bar item) listing every rule
 * the shared rules engine evaluated — Smart Rules, Free Gift, BOGO deals,
 * First Order Discount, Cart Notices, Stock Urgency — with each condition's
 * result and whether the rule matched. Results are kept in the manager's
 * own WooCommerce session (latest 80), so evaluations made during AJAX cart
 * updates show up too. Customers never see it and nothing is recorded for
 * them.
 *
 * @package Wumate
 * @since   1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! class_exists( 'WUMATE_Rule_Debugger' ) ) :

class WUMATE_Rule_Debugger implements WUMATE_Settings_Provider {

	const SESSION_KEY = 'wumate_rules_log';
	const MAX_ENTRIES = 80;

	/** @var self|null */
	private static $instance = null;

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		WUMATE_Settings_Registry::instance()->add_provider( $this );
		add_action(
			'admin_enqueue_scripts',
			static function () {
				if ( wumate_is_settings_screen() ) {
					wp_enqueue_style( 'wumate-rules-debug', WUMATE_URL . 'assets/public/css/wumate-rules-debug.css', [], WUMATE_VERSION );
				}
			}
		);

		if ( '1' !== (string) wumate_get_option( 'rules_debug', '0' ) ) {
			return;
		}
		add_action( 'wp_enqueue_scripts', [ $this, 'enqueue' ] );
		add_action( 'admin_bar_menu', [ $this, 'admin_bar' ], 999 );
		add_action( 'wp_footer', [ $this, 'render_panel' ], 999 );
		add_action( 'wc_ajax_wumate_rules_debug_clear', [ $this, 'clear' ] );
	}

	/**
	 * Recording is on: setting on, store manager, storefront request.
	 */
	public static function active(): bool {
		return '1' === (string) wumate_get_option( 'rules_debug', '0' )
			&& ( ! is_admin() || wp_doing_ajax() )
			&& current_user_can( 'manage_woocommerce' );
	}

	/**
	 * Keep an evaluation in the manager's session.
	 */
	public static function remember( string $key, array $entry ): void {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return;
		}
		$log         = (array) WC()->session->get( self::SESSION_KEY, [] );
		$log[ $key ] = $entry;
		if ( count( $log ) > self::MAX_ENTRIES ) {
			uasort( $log, static function ( $a, $b ) {
				return (int) $b['time'] <=> (int) $a['time'];
			} );
			$log = array_slice( $log, 0, self::MAX_ENTRIES, true );
		}
		WC()->session->set( self::SESSION_KEY, $log );
	}

	private function session_log(): array {
		return ( function_exists( 'WC' ) && WC()->session ) ? (array) WC()->session->get( self::SESSION_KEY, [] ) : [];
	}

	// -------------------------------------------------------------------------
	// Storefront panel
	// -------------------------------------------------------------------------

	public function enqueue(): void {
		if ( self::active() ) {
			wp_enqueue_style( 'wumate-rules-debug', WUMATE_URL . 'assets/public/css/wumate-rules-debug.css', [], WUMATE_VERSION );
		}
	}

	public function admin_bar( $bar ): void {
		if ( ! self::active() || is_admin() ) {
			return;
		}
		$bar->add_node(
			[
				'id'    => 'wumate-rules',
				'title' => esc_html__( 'Wumate Rules', 'wumate' ), // count filled in by the panel script
				'href'  => '#wumate-rules-debug',
				'meta'  => [ 'class' => 'wumate-rules-debug-toggle' ],
			]
		);
	}

	public function render_panel(): void {
		if ( ! self::active() ) {
			return;
		}
		$request = WUMATE_Rules_Engine::request_log();
		$earlier = array_diff_key( $this->session_log(), $request );
		uasort( $earlier, static function ( $a, $b ) {
			return (int) $b['time'] <=> (int) $a['time'];
		} );
		$earlier = array_slice( $earlier, 0, 30, true );

		$matched = count( array_filter( $request, static function ( $e ) { return ! empty( $e['matched'] ); } ) );
		/* translators: 1: matched rules, 2: evaluated rules */
		$bar_text = sprintf( __( 'Wumate Rules: %1$d / %2$d matched', 'wumate' ), $matched, count( $request ) );

		echo '<div id="wumate-rules-debug" class="wumate-rdbg" hidden role="dialog" aria-label="' . esc_attr__( 'Wumate rule debugger', 'wumate' ) . '" data-bar="' . esc_attr( $bar_text ) . '">';
		echo '<div class="wumate-rdbg__head"><strong>' . esc_html__( 'Wumate Rule Debugger', 'wumate' ) . '</strong>';
		echo '<span class="wumate-rdbg__note">' . esc_html__( 'Only store managers see this.', 'wumate' ) . '</span>';
		echo '<button type="button" class="wumate-rdbg__clear">' . esc_html__( 'Clear log', 'wumate' ) . '</button>';
		echo '<button type="button" class="wumate-rdbg__close" aria-label="' . esc_attr__( 'Close', 'wumate' ) . '">&times;</button></div>';
		echo '<div class="wumate-rdbg__body">';
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in context_html().
		echo $this->context_html();
		echo '<h4>' . esc_html__( 'Evaluated on this page', 'wumate' ) . '</h4>';
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in entries_html().
		echo $this->entries_html( $request, __( 'No rules were evaluated on this page.', 'wumate' ) );
		echo '<h4>' . esc_html__( 'Earlier in this session', 'wumate' ) . '</h4>';
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in entries_html().
		echo $this->entries_html( $earlier, __( 'Nothing yet.', 'wumate' ) );
		echo '</div></div>';

		if ( ! is_admin_bar_showing() ) {
			echo '<a href="#wumate-rules-debug" class="wumate-rdbg__fab wumate-rules-debug-toggle">' . esc_html__( 'Rules', 'wumate' ) . '</a>';
		}

		$url   = WC_AJAX::get_endpoint( 'wumate_rules_debug_clear' );
		$nonce = wp_create_nonce( 'wumate_rules_debug_clear' );
		wp_print_inline_script_tag(
			'( function () {
	var panel = document.getElementById( "wumate-rules-debug" );
	if ( ! panel ) { return; }
	// The admin bar is printed before the page content, so its count is filled in here.
	var bar = document.querySelector( "#wp-admin-bar-wumate-rules > .ab-item" );
	if ( bar ) { bar.textContent = panel.getAttribute( "data-bar" ); }
	document.addEventListener( "click", function ( e ) {
		var t = e.target.closest( ".wumate-rules-debug-toggle, .wumate-rules-debug-toggle a" );
		if ( t ) { e.preventDefault(); panel.hidden = ! panel.hidden; return; }
		if ( e.target.closest( ".wumate-rdbg__close" ) ) { panel.hidden = true; return; }
		if ( e.target.closest( ".wumate-rdbg__clear" ) ) {
			var body = new FormData(); body.append( "nonce", ' . wp_json_encode( $nonce ) . ' );
			fetch( ' . wp_json_encode( $url ) . ', { method: "POST", body: body, credentials: "same-origin" } ).then( function () { window.location.reload(); } );
		}
	} );
}() );'
		);
	}

	private function context_html(): string {
		$ctx   = WUMATE_Rules_Engine::context();
		$names = [];
		foreach ( array_slice( (array) $ctx['product_in_cart'], 0, 8 ) as $id ) {
			$p = wc_get_product( $id );
			if ( $p && ! $p->is_type( 'variation' ) ) {
				$names[] = $p->get_name();
			}
		}
		$rows = [
			__( 'Cart subtotal', 'wumate' )     => wp_strip_all_tags( wc_price( (float) $ctx['cart_total'] ) ),
			__( 'Products in cart', 'wumate' )  => $names ? implode( ', ', $names ) : '—',
			__( 'Lowest stock in cart', 'wumate' ) => null === $ctx['stock_level'] ? '—' : (string) $ctx['stock_level'],
			__( 'User role', 'wumate' )         => implode( ', ', (array) $ctx['user_role'] ),
			__( 'Orders placed', 'wumate' )     => (string) WUMATE_Rules_Engine::order_count( (string) $ctx['billing_email'] ),
			__( 'Site time', 'wumate' )         => wp_date( 'Y-m-d H:i' ),
		];
		$html = '<dl class="wumate-rdbg__ctx">';
		foreach ( $rows as $k => $v ) {
			$html .= '<dt>' . esc_html( $k ) . '</dt><dd>' . esc_html( $v ) . '</dd>';
		}
		return $html . '</dl>';
	}

	/**
	 * Entry list (shared by the storefront panel and the admin tab).
	 */
	public function entries_html( array $entries, string $empty ): string {
		if ( ! $entries ) {
			return '<p class="wumate-rdbg__empty">' . esc_html( $empty ) . '</p>';
		}
		$html = '<ul class="wumate-rdbg__list">';
		foreach ( $entries as $e ) {
			$product = '';
			if ( ! empty( $e['product'] ) ) {
				$p       = wc_get_product( (int) $e['product'] );
				$product = $p ? $p->get_name() : '#' . (int) $e['product'];
			}
			$html .= '<li class="wumate-rdbg__item ' . ( ! empty( $e['matched'] ) ? 'is-match' : 'is-miss' ) . '">';
			$html .= '<div class="wumate-rdbg__row"><span class="wumate-rdbg__pill">' . esc_html( ! empty( $e['matched'] ) ? __( 'Matched', 'wumate' ) : __( 'Not matched', 'wumate' ) ) . '</span>';
			$html .= '<strong>' . esc_html( (string) $e['label'] ) . '</strong>';
			if ( '' !== $product ) {
				$html .= ' <span class="wumate-rdbg__product">' . esc_html( $product ) . '</span>';
			}
			$html .= '</div>';
			if ( ! empty( $e['action'] ) ) {
				$html .= '<div class="wumate-rdbg__action">' . esc_html( (string) $e['action'] ) . '</div>';
			}
			$html .= '<ul class="wumate-rdbg__checks">';
			foreach ( (array) $e['checks'] as $c ) {
				$html .= '<li class="' . ( ! empty( $c['ok'] ) ? 'ok' : 'no' ) . '"><span aria-hidden="true">' . ( ! empty( $c['ok'] ) ? '✓' : '✗' ) . '</span> ' . esc_html( (string) $c['label'] ) . '</li>';
			}
			$html .= '</ul>';
			$html .= '<div class="wumate-rdbg__meta">' . esc_html(
				sprintf(
					/* translators: 1: "all"/"any", 2: page path, 3: time ago */
					__( 'Needs %1$s · %2$s · %3$s ago', 'wumate' ),
					'any' === ( $e['match'] ?? 'all' ) ? __( 'any condition', 'wumate' ) : __( 'all conditions', 'wumate' ),
					(string) ( $e['where'] ?? '' ),
					human_time_diff( (int) $e['time'] )
				)
			) . '</div>';
			$html .= '</li>';
		}
		return $html . '</ul>';
	}

	public function clear(): void {
		check_ajax_referer( 'wumate_rules_debug_clear', 'nonce' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( null, 403 );
		}
		if ( WC()->session ) {
			WC()->session->set( self::SESSION_KEY, [] );
		}
		wp_send_json_success();
	}

	// -------------------------------------------------------------------------
	// Settings
	// -------------------------------------------------------------------------

	public function settings_tab(): string {
		return 'rulesdebug';
	}

	public function settings_tab_label(): string {
		return 'Rule Debugger';
	}

	public function settings_parent_tab(): string {
		return 'offers';
	}

	private function fields(): array {
		return [
			[ 'id' => 'rules_debug', 'label' => 'Rule Debugger', 'type' => 'toggle', 'default' => 0, 'description' => 'Shows a "Wumate Rules" item in the admin bar on your store, listing every rule checked on the page and in your session (Smart Rules, Free Gift, BOGO, First Order Discount, Cart Notices, Stock Urgency) and which conditions matched. Only store managers see it.' ],
		];
	}

	public function register_settings( string $option_group, string $prefix ): void {
		wumate_register_settings_fields( $option_group, $this->fields() );
	}

	public function render_settings(): void {
		wumate_render_settings_fields( $this->fields() );

		echo '<table class="form-table wumate-rdbg-table"><tbody><tr><th scope="row">' . esc_html__( 'Your latest store session', 'wumate' ) . '</th><td>';
		$log = $this->stored_log_for_current_user();
		if ( null === $log ) {
			echo '<p class="description">' . esc_html__( 'Turn the debugger on, save, then browse your store (product pages, cart, checkout). The rules checked while you browse are listed here and in the admin bar on the store.', 'wumate' ) . '</p>';
		} else {
			uasort( $log, static function ( $a, $b ) {
				return (int) $b['time'] <=> (int) $a['time'];
			} );
			echo '<div class="wumate-rdbg wumate-rdbg--admin">';
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in entries_html().
			echo $this->entries_html( array_slice( $log, 0, 40, true ), __( 'Nothing recorded yet.', 'wumate' ) );
			echo '</div>';
		}
		echo '</td></tr></tbody></table>';
	}

	/**
	 * The debugger log stored in the current user's WooCommerce session
	 * (admin screens do not load the session, so read it directly).
	 */
	private function stored_log_for_current_user(): ?array {
		if ( ! class_exists( 'WC_Session_Handler' ) || ! get_current_user_id() ) {
			return null;
		}
		$handler = new WC_Session_Handler();
		$data    = $handler->get_session( (string) get_current_user_id(), [] );
		if ( empty( $data[ self::SESSION_KEY ] ) ) {
			return null;
		}
		$log = maybe_unserialize( $data[ self::SESSION_KEY ] );
		return is_array( $log ) && $log ? $log : null;
	}
}

endif;
