<?php
/**
 * Countdown Timer.
 *
 * A "Hurry! Offer ends in …" timer on the single product page and/or product
 * cards. Modes:
 *  - fixed: counts down to a date and time (site timezone), then disappears;
 *  - daily: counts down to a time of day and restarts every day;
 *  - sale:  counts down to the product's scheduled sale end date (Product
 *           data → General → Schedule), then disappears.
 * Styles: digital clock or progress bar. Vanilla JS, no library.
 *
 * @package Wumate
 * @since   1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! class_exists( 'WUMATE_Countdown_Timer' ) ) :

class WUMATE_Countdown_Timer implements WUMATE_Settings_Provider {

	const DAY = 86400;

	/** @var array<int, bool> Single product timers printed. */
	private $printed = [];

	/** @var array<int, int> Card timers printed by the classic loop hook, not yet matched by a block. */
	private $loop_hook = [];

	public function __construct() {
		WUMATE_Settings_Registry::instance()->add_provider( $this );

		add_action(
			'admin_enqueue_scripts',
			static function () {
				if ( wumate_is_settings_screen() ) {
					wumate_enqueue_admin_fields(); // product search
				}
			},
			20
		);

		if ( is_admin() || '1' !== (string) wumate_get_option( 'countdown_enable', '0' ) ) {
			return;
		}

		$display = $this->display();
		if ( 'loop' !== $display ) {
			add_action( 'woocommerce_before_add_to_cart_form', [ $this, 'render_single' ], 10 );
			add_action( 'woocommerce_single_product_summary', [ $this, 'render_single_fallback' ], 31 );
		}
		if ( 'single' !== $display ) {
			add_action( 'woocommerce_after_shop_loop_item_title', [ $this, 'render_loop' ], 15 );
			add_filter( 'render_block_woocommerce/product-price', [ $this, 'render_block_loop' ], 20, 3 );
		}
	}

	// -------------------------------------------------------------------------
	// Settings values
	// -------------------------------------------------------------------------

	private function display(): string {
		$v = (string) wumate_get_option( 'countdown_display', 'single' );
		return in_array( $v, [ 'single', 'loop', 'both' ], true ) ? $v : 'single';
	}

	private function mode(): string {
		$v = (string) wumate_get_option( 'countdown_mode', 'fixed' );
		return in_array( $v, [ 'fixed', 'daily', 'sale' ], true ) ? $v : 'fixed';
	}

	private function style(): string {
		return 'bar' === wumate_get_option( 'countdown_style', 'clock' ) ? 'bar' : 'clock';
	}

	private function site_ts( string $local ): int {
		$local = wumate_sanitize_datetime( $local );
		if ( '' === $local ) {
			return 0;
		}
		try {
			return ( new DateTimeImmutable( $local, wp_timezone() ) )->getTimestamp();
		} catch ( \Exception $e ) {
			return 0;
		}
	}

	// -------------------------------------------------------------------------
	// Timer for a product
	// -------------------------------------------------------------------------

	private function targets( WC_Product $product ): bool {
		$target = (string) wumate_get_option( 'countdown_target', 'all' );
		if ( 'sale' === $target ) {
			return $product->is_on_sale();
		}
		if ( 'selected' === $target ) {
			$id = $product->is_type( 'variation' ) ? $product->get_parent_id() : $product->get_id();
			return in_array( $id, wumate_get_id_list_option( 'countdown_products' ), true );
		}
		return true;
	}

	/**
	 * Earliest scheduled sale end of the product (or of its variations on sale).
	 *
	 * @return array{0:int,1:int}|null [ start, end ] Unix timestamps.
	 */
	private function sale_window( WC_Product $product ): ?array {
		$items = [ $product ];
		if ( $product->is_type( 'variable' ) ) {
			$items = array_filter( array_map( 'wc_get_product', $product->get_visible_children() ) );
		}
		$best = null;
		foreach ( $items as $p ) {
			if ( ! $p instanceof WC_Product || ! $p->is_on_sale() || ! $p->get_date_on_sale_to() ) {
				continue;
			}
			$end   = $p->get_date_on_sale_to()->getTimestamp();
			$start = $p->get_date_on_sale_from() ? $p->get_date_on_sale_from()->getTimestamp() : $end - 7 * self::DAY;
			if ( null === $best || $end < $best[1] ) {
				$best = [ $start, $end ];
			}
		}
		return $best;
	}

	/**
	 * Timer data, or null when there is nothing to count down to.
	 *
	 * @return array{start:int,end:int,daily:string}|null
	 */
	public function timer( WC_Product $product ): ?array {
		if ( ! $this->targets( $product ) ) {
			return null;
		}
		$now = time();

		switch ( $this->mode() ) {
			case 'daily':
				$time = wumate_sanitize_time( (string) wumate_get_option( 'countdown_daily_time', '23:59' ) );
				$time = '' !== $time ? $time : '23:59';
				$end  = ( new DateTimeImmutable( 'today ' . $time, wp_timezone() ) )->getTimestamp();
				if ( $end <= $now ) {
					$end += self::DAY;
				}
				$timer = [ 'start' => $end - self::DAY, 'end' => $end, 'daily' => $time ];
				break;

			case 'sale':
				$w     = $this->sale_window( $product );
				$timer = $w ? [ 'start' => $w[0], 'end' => $w[1], 'daily' => '' ] : null;
				break;

			default:
				$end   = $this->site_ts( (string) wumate_get_option( 'countdown_end', '' ) );
				$start = $this->site_ts( (string) wumate_get_option( 'countdown_start', '' ) );
				if ( $start && $start > $now ) {
					return null; // not started yet
				}
				$timer = $end ? [ 'start' => ( $start && $start < $end ) ? $start : $end - 7 * self::DAY, 'end' => $end, 'daily' => '' ] : null;
		}

		if ( $timer && $timer['end'] <= $now ) {
			$timer = null; // ended
		}
		if ( $timer ) {
			$timer['start'] = min( $timer['start'], $now ); // progress bar starts full at the latest
		}

		/**
		 * Filter a product's countdown (null hides it).
		 *
		 * @param array|null $timer   { start, end, daily } — Unix timestamps; daily = "H:i" for the daily mode.
		 * @param WC_Product $product Product.
		 */
		return apply_filters( 'wumate_countdown_timer', $timer, $product );
	}

	// -------------------------------------------------------------------------
	// Output
	// -------------------------------------------------------------------------

	private function load_assets(): void {
		if ( wp_script_is( 'wumate-countdown', 'enqueued' ) ) {
			return;
		}
		wp_enqueue_style( 'wumate-countdown', WUMATE_URL . 'assets/public/css/wumate-countdown.css', [], WUMATE_VERSION );
		wp_enqueue_script( 'wumate-countdown', WUMATE_URL . 'assets/public/js/wumate-countdown.js', [], WUMATE_VERSION, true );
		wp_localize_script(
			'wumate-countdown',
			'WumateCountdown',
			[
				// Site time minus UTC, in seconds (daily mode resets at the site's local time).
				'offset' => (int) wp_timezone()->getOffset( new DateTimeImmutable( 'now' ) ),
				'd'      => __( 'Days', 'wumate' ),
				'h'      => __( 'Hrs', 'wumate' ),
				'm'      => __( 'Mins', 'wumate' ),
				's'      => __( 'Secs', 'wumate' ),
				'dShort' => _x( 'd', 'days, short', 'wumate' ),
			]
		);
	}

	public function html( WC_Product $product, string $context ): string {
		$timer = $this->timer( $product );
		if ( ! $timer ) {
			return '';
		}
		$this->load_assets();

		$label = (string) wumate_get_option( 'countdown_label', '' );
		$label = '' !== $label ? $label : __( 'Hurry! Offer ends in', 'wumate' );
		$style = $this->style();
		$left  = max( 0, $timer['end'] - time() );
		$parts = [ intdiv( $left, self::DAY ), intdiv( $left % self::DAY, 3600 ), intdiv( $left % 3600, 60 ), $left % 60 ];

		$attrs = sprintf(
			' data-end="%1$d" data-start="%2$d"%3$s style="%4$s"',
			$timer['end'],
			$timer['start'],
			'' !== $timer['daily'] ? ' data-daily="' . esc_attr( $timer['daily'] ) . '"' : '',
			esc_attr( '--wumate-countdown-accent:' . wumate_get_color_option( 'countdown_color', wumate_brand_colors()['pink'], [ '#ed6387' ] ) )
		);

		$html  = '<div class="wumate-countdown wumate-countdown--' . esc_attr( $style ) . ' wumate-countdown--' . esc_attr( $context ) . '"' . $attrs . '>';
		$html .= '<span class="wumate-countdown__label">' . esc_html( $label ) . '</span>';

		if ( 'bar' === $style ) {
			$pct   = $timer['end'] > $timer['start'] ? max( 0, min( 100, 100 * $left / ( $timer['end'] - $timer['start'] ) ) ) : 0;
			$html .= sprintf(
				'<span class="wumate-countdown__text" role="timer">%1$s</span><span class="wumate-countdown__bar" aria-hidden="true"><span class="wumate-countdown__fill" style="width:%2$s%%"></span></span>',
				esc_html( ( $parts[0] ? $parts[0] . _x( 'd', 'days, short', 'wumate' ) . ' ' : '' ) . sprintf( '%02d:%02d:%02d', $parts[1], $parts[2], $parts[3] ) ),
				esc_attr( number_format( $pct, 2, '.', '' ) )
			);
		} else {
			$labels = [ __( 'Days', 'wumate' ), __( 'Hrs', 'wumate' ), __( 'Mins', 'wumate' ), __( 'Secs', 'wumate' ) ];
			$html  .= '<span class="wumate-countdown__clock" role="timer">';
			foreach ( [ 'd', 'h', 'm', 's' ] as $i => $unit ) {
				$html .= sprintf(
					'<span class="wumate-countdown__unit" data-unit="%1$s"><span class="wumate-countdown__num">%2$s</span><span class="wumate-countdown__unit-label">%3$s</span></span>',
					esc_attr( $unit ),
					esc_html( sprintf( '%02d', $parts[ $i ] ) ),
					esc_html( $labels[ $i ] )
				);
			}
			$html .= '</span>';
		}

		return $html . '</div>';
	}

	public function render_single(): void {
		global $product;
		if ( ! wumate_is_main_product( $product ) || isset( $this->printed[ $product->get_id() ] ) ) {
			return;
		}
		$this->printed[ $product->get_id() ] = true;
		echo $this->html( $product, 'single' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in html().
	}

	public function render_single_fallback(): void {
		global $product;
		if ( ! wumate_single_form_will_print( $product ) ) {
			$this->render_single();
		}
	}

	public function render_loop(): void {
		global $product;
		if ( $product instanceof WC_Product && ! wumate_is_main_product( $product ) ) {
			$id                     = $product->get_id();
			$this->loop_hook[ $id ] = ( $this->loop_hook[ $id ] ?? 0 ) + 1;
			echo $this->html( $product, 'loop' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in html().
		}
	}

	/**
	 * Block product grids. Skipped when the classic card hook already ran for
	 * this card (Shop Loop fires it inside block grids too).
	 */
	public function render_block_loop( $content, $parsed_block = [], $block = null ) {
		$product = wumate_query_block_product( $block );
		if ( ! $product ) {
			return $content;
		}
		if ( ! empty( $this->loop_hook[ $product->get_id() ] ) ) {
			--$this->loop_hook[ $product->get_id() ];
			return $content;
		}
		return $content . $this->html( $product, 'loop' );
	}

	// -------------------------------------------------------------------------
	// Settings
	// -------------------------------------------------------------------------

	public function settings_tab(): string {
		return 'countdown';
	}

	public function settings_tab_label(): string {
		return 'Countdown Timer';
	}

	public function settings_parent_tab(): string {
		return 'general';
	}

	private function fields(): array {
		$tz = wp_timezone_string();
		return [
			[ 'id' => 'countdown_enable', 'label' => 'Countdown Timer', 'type' => 'toggle', 'default' => 0, 'description' => 'A "Hurry! Offer ends in…" timer. It disappears by itself when the time runs out.' ],
			[ 'id' => 'countdown_label', 'label' => 'Timer Label', 'type' => 'text', 'default' => '', 'placeholder' => 'Hurry! Offer ends in', 'depends_on' => 'countdown_enable' ],
			[
				'id'         => 'countdown_mode',
				'label'      => 'Timer Mode',
				'type'       => 'select',
				'default'    => 'fixed',
				'options'    => [
					'fixed' => 'Fixed end date',
					'daily' => 'Daily (restarts every day)',
					'sale'  => 'Until the product\'s sale ends',
				],
				'description' => '"Until the product\'s sale ends" uses the sale schedule set on each product (Product data → General → Schedule); products without one show no timer.',
				'depends_on' => 'countdown_enable',
			],
			[ 'id' => 'countdown_end', 'label' => 'End Date & Time', 'type' => 'datetime', 'default' => '', 'description' => 'Site timezone: ' . $tz . '.', 'depends_on' => 'countdown_mode', 'depends_val' => 'fixed' ],
			[ 'id' => 'countdown_start', 'label' => 'Start Date & Time (optional)', 'type' => 'datetime', 'default' => '', 'description' => 'The timer shows from this time. Also the start of the progress bar (default: 7 days before the end).', 'depends_on' => 'countdown_mode', 'depends_val' => 'fixed' ],
			[ 'id' => 'countdown_daily_time', 'label' => 'Daily Reset Time', 'type' => 'time', 'default' => '23:59', 'description' => 'Counts down to this time every day, then starts again (site timezone: ' . $tz . ').', 'depends_on' => 'countdown_mode', 'depends_val' => 'daily' ],
			[
				'id'         => 'countdown_style',
				'label'      => 'Display Style',
				'type'       => 'select',
				'default'    => 'clock',
				'options'    => [ 'clock' => 'Digital clock', 'bar' => 'Progress bar' ],
				'depends_on' => 'countdown_enable',
			],
			[
				'id'         => 'countdown_display',
				'label'      => 'Show On',
				'type'       => 'select',
				'default'    => 'single',
				'options'    => [ 'single' => 'Single product page', 'loop' => 'Shop / category product cards', 'both' => 'Both' ],
				'depends_on' => 'countdown_enable',
			],
			[
				'id'         => 'countdown_target',
				'label'      => 'Products',
				'type'       => 'select',
				'default'    => 'all',
				'options'    => [ 'all' => 'All products', 'sale' => 'Products on sale', 'selected' => 'Products chosen below' ],
				'depends_on' => 'countdown_enable',
			],
			[ 'id' => 'countdown_products', 'label' => 'Chosen Products', 'type' => 'products', 'default' => '', 'depends_on' => 'countdown_target', 'depends_val' => 'selected' ],
			[ 'id' => 'countdown_color', 'label' => 'Accent Color', 'type' => 'color', 'default' => wumate_brand_colors()['pink'], 'legacy' => [ '#ed6387' ], 'depends_on' => 'countdown_enable' ],
		];
	}

	public function register_settings( string $option_group, string $prefix ): void {
		wumate_register_settings_fields( $option_group, $this->fields() );
	}

	public function render_settings(): void {
		wumate_render_settings_fields( $this->fields() );
	}
}

endif;
