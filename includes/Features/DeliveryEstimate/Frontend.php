<?php
/**
 * Estimated Delivery Date.
 *
 * "Estimated delivery: Wed 14 Oct – Fri 16 Oct 2026" on the single product
 * page. Date range = today + processing days + min/max shipping days,
 * counted in business days: weekends (optional, configurable days) and
 * listed holidays are skipped. Uses the site's timezone.
 *
 * Shown for shippable, in-stock products only (not virtual/downloadable).
 *
 * @package Wumate
 * @since   1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! class_exists( 'WUMATE_Delivery_Estimate' ) ) :

class WUMATE_Delivery_Estimate implements WUMATE_Settings_Provider {

	/** @var array<int, bool> Products already rendered. */
	private $printed = [];

	/** Weekend presets: option value => ISO-8601 day numbers (1 = Mon … 7 = Sun). */
	const WEEKENDS = [
		'sat-sun' => [ 6, 7 ],
		'fri-sat' => [ 5, 6 ],
		'fri'     => [ 5 ],
		'sun'     => [ 7 ],
	];

	/** Date format presets: option value => [ start format, end format ]. */
	const FORMATS = [
		'short' => [ 'D j M', 'D j M Y' ],
		'us'    => [ 'D, M j', 'D, M j, Y' ],
		'day'   => [ 'j M', 'j M Y' ],
		'dmy'   => [ 'd/m/Y', 'd/m/Y' ],
		'mdy'   => [ 'm/d/Y', 'm/d/Y' ],
	];

	public function __construct() {
		WUMATE_Settings_Registry::instance()->add_provider( $this );

		if ( is_admin() || '1' !== (string) wumate_get_option( 'delivery_enable', '0' ) ) {
			return;
		}

		if ( 'before' === wumate_get_option( 'delivery_position', 'after' ) ) {
			add_action( 'woocommerce_before_add_to_cart_form', [ $this, 'render' ], 20 );
		} else {
			add_action( 'woocommerce_after_add_to_cart_form', [ $this, 'render' ], 15 );
		}
		add_action( 'woocommerce_single_product_summary', [ $this, 'render_fallback' ], 31 );
	}

	// -------------------------------------------------------------------------
	// Calculation
	// -------------------------------------------------------------------------

	private function int_option( string $key, int $default, int $max = 365 ): int {
		return max( 0, min( $max, (int) wumate_get_option( $key, $default ) ) );
	}

	/**
	 * Non-working ISO day numbers.
	 *
	 * @return int[]
	 */
	private function weekend_days(): array {
		if ( '1' !== (string) wumate_get_option( 'delivery_exclude_weekends', '1' ) ) {
			return [];
		}
		$key = (string) wumate_get_option( 'delivery_weekend', 'sat-sun' );
		return self::WEEKENDS[ $key ] ?? self::WEEKENDS['sat-sun'];
	}

	/**
	 * Holiday dates (Y-m-d) from the comma/space separated setting.
	 *
	 * @return array<string, true>
	 */
	public static function holidays( ?string $raw = null ): array {
		$raw  = null === $raw ? (string) wumate_get_option( 'delivery_holidays', '' ) : $raw;
		$days = [];
		foreach ( preg_split( '/[\s,;]+/', $raw, -1, PREG_SPLIT_NO_EMPTY ) as $token ) {
			$d = DateTimeImmutable::createFromFormat( '!Y-m-d', $token );
			if ( $d && $d->format( 'Y-m-d' ) === $token ) {
				$days[ $token ] = true;
			}
		}
		return $days;
	}

	public static function sanitize_holidays( $value ): string {
		return implode( ', ', array_keys( self::holidays( sanitize_text_field( (string) $value ) ) ) );
	}

	private function is_business_day( DateTimeImmutable $d, array $weekend, array $holidays ): bool {
		return ! in_array( (int) $d->format( 'N' ), $weekend, true ) && ! isset( $holidays[ $d->format( 'Y-m-d' ) ] );
	}

	private function add_business_days( DateTimeImmutable $d, int $days, array $weekend, array $holidays ): DateTimeImmutable {
		$guard = 0;
		while ( $days > 0 && $guard++ < 1000 ) {
			$d = $d->modify( '+1 day' );
			if ( $this->is_business_day( $d, $weekend, $holidays ) ) {
				$days--;
			}
		}
		return $d;
	}

	/**
	 * Estimated delivery range for a product.
	 *
	 * @return array{0: DateTimeImmutable, 1: DateTimeImmutable}|null
	 */
	public function estimate( WC_Product $product, ?DateTimeImmutable $today = null ): ?array {
		$days = (array) apply_filters(
			'wumate_delivery_estimate_days',
			[
				'processing' => $this->int_option( 'delivery_processing_days', 1, 60 ),
				'min'        => $this->int_option( 'delivery_min_days', 3 ),
				'max'        => $this->int_option( 'delivery_max_days', 5 ),
			],
			$product
		);
		$min = max( 0, (int) ( $days['min'] ?? 0 ) );
		$max = max( $min, (int) ( $days['max'] ?? $min ) );

		$weekend  = $this->weekend_days();
		$holidays = self::holidays();
		$today    = $today ?: current_datetime()->setTime( 0, 0 );

		// Orders placed on a day off are processed from the next working day.
		$ship  = $today;
		$guard = 0;
		while ( ! $this->is_business_day( $ship, $weekend, $holidays ) && $guard++ < 60 ) {
			$ship = $ship->modify( '+1 day' );
		}
		$ship = $this->add_business_days( $ship, max( 0, (int) ( $days['processing'] ?? 0 ) ), $weekend, $holidays );

		return [
			$this->add_business_days( $ship, $min, $weekend, $holidays ),
			$this->add_business_days( $ship, $max, $weekend, $holidays ),
		];
	}

	/**
	 * Message HTML for a product ('' when not applicable).
	 */
	public function message_html( WC_Product $product ): string {
		// needs_shipping() is false for virtual products.
		if ( ! $product->is_in_stock() || ! $product->needs_shipping() ) {
			return '';
		}

		$range = $this->estimate( $product );
		if ( ! $range ) {
			return '';
		}

		$fmt   = self::FORMATS[ (string) wumate_get_option( 'delivery_date_format', 'short' ) ] ?? self::FORMATS['short'];
		$start = wp_date( $fmt[0], $range[0]->getTimestamp(), $range[0]->getTimezone() );
		$end   = wp_date( $fmt[1], $range[1]->getTimestamp(), $range[1]->getTimezone() );

		$template = (string) wumate_get_option( 'delivery_template', '' );
		if ( '' === trim( $template ) ) {
			/* translators: {start} and {end} are dates. */
			$template = __( 'Estimated delivery: {start} – {end}', 'wumate' );
		}
		$template = esc_html( $template );

		if ( $range[0]->format( 'Y-m-d' ) === $range[1]->format( 'Y-m-d' ) ) {
			// Same day: "{start} – {end}" becomes one date.
			$template = (string) preg_replace( '/\{start\}\s*(?:–|—|-|&#8211;|&#8212;|to)\s*\{end\}/u', '{end}', $template );
			$template = str_replace( '{start}', '{end}', $template );
		}

		$text = strtr(
			$template,
			[
				'{start}' => '<strong class="wumate-delivery__date">' . esc_html( $start ) . '</strong>',
				'{end}'   => '<strong class="wumate-delivery__date">' . esc_html( $end ) . '</strong>',
			]
		);

		return sprintf(
			'<div class="wumate-delivery" style="%1$s"><span class="wumate-delivery__icon" aria-hidden="true">%2$s</span><span class="wumate-delivery__text">%3$s</span></div>',
			esc_attr( '--wumate-delivery-icon:' . wumate_get_color_option( 'delivery_icon_color', wumate_brand_colors()['purple'] ) ),
			'<svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" focusable="false"><path d="M3 6h11v10H3z"/><path d="M14 9h4l3 3v4h-7z"/><circle cx="7" cy="17.5" r="1.8"/><circle cx="17.5" cy="17.5" r="1.8"/></svg>',
			$text
		);
	}

	// -------------------------------------------------------------------------
	// Frontend
	// -------------------------------------------------------------------------

	public function render(): void {
		global $product;
		if ( ! wumate_is_main_product( $product ) || isset( $this->printed[ $product->get_id() ] ) ) {
			return;
		}
		$html = $this->message_html( $product );
		if ( '' === $html ) {
			return;
		}
		$this->printed[ $product->get_id() ] = true;
		if ( ! wp_style_is( 'wumate-delivery', 'enqueued' ) ) {
			wp_enqueue_style( 'wumate-delivery', WUMATE_URL . 'assets/public/css/wumate-delivery.css', [], WUMATE_VERSION );
		}
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in message_html().
		echo $html;
	}

	/**
	 * When the add-to-cart form will not print (theme removed it…).
	 */
	public function render_fallback(): void {
		global $product;
		if ( ! wumate_single_form_will_print( $product ) ) {
			$this->render();
		}
	}

	// -------------------------------------------------------------------------
	// Settings
	// -------------------------------------------------------------------------

	public function settings_tab(): string {
		return 'delivery';
	}

	public function settings_tab_label(): string {
		return 'Delivery Estimate';
	}

	public function settings_parent_tab(): string {
		return 'single-product';
	}

	private function fields(): array {
		return [
			[ 'id' => 'delivery_enable', 'label' => 'Estimated Delivery Date', 'type' => 'toggle', 'default' => 0 ],
			[ 'id' => 'delivery_processing_days', 'label' => 'Processing Time (days)', 'type' => 'number', 'default' => 1, 'min' => 0, 'max' => 60, 'description' => 'Working days before the order ships.', 'depends_on' => 'delivery_enable' ],
			[ 'id' => 'delivery_min_days', 'label' => 'Shipping Time — Minimum (days)', 'type' => 'number', 'default' => 3, 'min' => 0, 'max' => 365, 'depends_on' => 'delivery_enable' ],
			[ 'id' => 'delivery_max_days', 'label' => 'Shipping Time — Maximum (days)', 'type' => 'number', 'default' => 5, 'min' => 0, 'max' => 365, 'depends_on' => 'delivery_enable' ],
			[ 'id' => 'delivery_exclude_weekends', 'label' => 'Exclude Weekends', 'type' => 'toggle', 'default' => 1, 'depends_on' => 'delivery_enable' ],
			[
				'id'         => 'delivery_weekend',
				'label'      => 'Weekend Days',
				'type'       => 'select',
				'default'    => 'sat-sun',
				'options'    => [ 'sat-sun' => 'Saturday + Sunday', 'fri-sat' => 'Friday + Saturday', 'fri' => 'Friday', 'sun' => 'Sunday' ],
				'depends_on' => 'delivery_exclude_weekends',
			],
			[
				'id'          => 'delivery_holidays',
				'label'       => 'Holidays',
				'type'        => 'text',
				'default'     => '',
				'placeholder' => '2026-12-25, 2027-01-01',
				'description' => 'Dates (YYYY-MM-DD), separated by commas. Not counted as working days.',
				'sanitize'    => [ __CLASS__, 'sanitize_holidays' ],
				'depends_on'  => 'delivery_enable',
			],
			[
				'id'          => 'delivery_template',
				'label'       => 'Message',
				'type'        => 'text',
				'default'     => '',
				'placeholder' => 'Estimated delivery: {start} – {end}',
				'description' => 'Placeholders: {start}, {end}.',
				'depends_on'  => 'delivery_enable',
			],
			[
				'id'         => 'delivery_date_format',
				'label'      => 'Date Format',
				'type'       => 'select',
				'default'    => 'short',
				'options'    => [
					'short' => 'Wed 14 Oct – Fri 16 Oct 2026',
					'us'    => 'Wed, Oct 14 – Fri, Oct 16, 2026',
					'day'   => '14 Oct – 16 Oct 2026',
					'dmy'   => '14/10/2026 – 16/10/2026',
					'mdy'   => '10/14/2026 – 10/16/2026',
				],
				'depends_on' => 'delivery_enable',
			],
			[
				'id'         => 'delivery_position',
				'label'      => 'Position',
				'type'       => 'select',
				'default'    => 'after',
				'options'    => [ 'after' => 'Below Add to Cart', 'before' => 'Above Add to Cart' ],
				'depends_on' => 'delivery_enable',
			],
			[ 'id' => 'delivery_icon_color', 'label' => 'Icon Color', 'type' => 'color', 'default' => wumate_brand_colors()['purple'], 'depends_on' => 'delivery_enable' ],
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
