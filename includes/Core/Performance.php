<?php
/**
 * Performance Mode.
 *
 * When on (General → Performance), Wumate's own frontend assets stop
 * blocking the first paint:
 *  - every Wumate script is printed in the footer with the `defer`
 *    strategy (WordPress keeps dependency order and delays inline
 *    "after" scripts until the deferred script ran);
 *  - stylesheets for things that are not visible when the page first
 *    loads (popups, size chart, cross-sells, exit intent, sticky bar,
 *    recently viewed, FAQ, rule debugger) load without blocking rendering
 *    (media="print" swapped to "all" on load, with a <noscript> fallback).
 *  - the other (small) Wumate stylesheets get a file path, so WordPress
 *    prints them inline (wp_maybe_inline_styles(), within its size limit).
 * Styles for content in the first screen (badges, buttons, notices…) are
 * left as they are, so nothing jumps.
 *
 * Only Wumate's assets are touched (matched by URL), never WordPress,
 * WooCommerce or theme files.
 *
 * @package Wumate
 * @since   1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! class_exists( 'WUMATE_Performance' ) ) :

class WUMATE_Performance implements WUMATE_Settings_Provider {

	/** Stylesheets that are not needed for the first paint. */
	const DEFERRED_STYLES = [
		'wumate-popup',
		'wumate-size-chart',
		'wumate-xsell',
		'wumate-exit',
		'wumate-sticky-atc',
		'wumate-recently-viewed',
		'wumate-faq',
		'wumate-rules-debug',
	];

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

		if ( ! self::enabled() || is_admin() ) {
			return;
		}
		// Before the head scripts are printed (wp_head:9), and again before the
		// footer for scripts enqueued while the page body rendered.
		add_action( 'wp_print_scripts', [ $this, 'defer_scripts' ], 1 );
		add_action( 'wp_print_footer_scripts', [ $this, 'defer_scripts' ], 1 );
		add_filter( 'style_loader_tag', [ $this, 'non_blocking_style' ], 20, 4 );
		// Before wp_maybe_inline_styles() (wp_head / wp_footer, priority 1).
		add_action( 'wp_enqueue_scripts', [ $this, 'inline_small_styles' ], PHP_INT_MAX );
		add_action( 'wp_footer', [ $this, 'inline_small_styles' ], 0 );
	}

	/**
	 * The other Wumate stylesheets are small (1–2 KB each): give WordPress
	 * their file path, so wp_maybe_inline_styles() prints them inline (within
	 * its total size limit) instead of as separate render-blocking requests.
	 */
	public function inline_small_styles(): void {
		$styles   = wp_styles();
		$deferred = (array) apply_filters( 'wumate_performance_deferred_styles', self::DEFERRED_STYLES );
		foreach ( $styles->queue as $handle ) {
			$dep = $styles->registered[ $handle ] ?? null;
			if ( ! $dep || in_array( $handle, $deferred, true ) || ! $this->is_ours( $dep->src ) || $styles->get_data( $handle, 'path' ) ) {
				continue;
			}
			$relative = (string) strtok( substr( $dep->src, strlen( WUMATE_URL ) ), '?' );
			$path     = wp_normalize_path( WUMATE_PATH . $relative );
			if ( '.css' === substr( $path, -4 ) && is_readable( $path ) ) {
				$styles->add_data( $handle, 'path', $path );
			}
		}
	}

	public static function enabled(): bool {
		return '1' === (string) wumate_get_option( 'performance_mode', '0' );
	}

	private function is_ours( $src ): bool {
		return is_string( $src ) && '' !== $src && 0 === strpos( $src, WUMATE_URL );
	}

	/**
	 * Wumate scripts → footer + defer.
	 */
	public function defer_scripts(): void {
		$scripts = wp_scripts();
		foreach ( $scripts->registered as $handle => $dep ) {
			if ( ! $this->is_ours( $dep->src ) ) {
				continue;
			}
			/**
			 * Keep a Wumate script as it is in Performance Mode.
			 *
			 * @param bool   $skip
			 * @param string $handle
			 */
			if ( apply_filters( 'wumate_performance_skip_script', false, $handle ) ) {
				continue;
			}
			$scripts->add_data( $handle, 'group', 1 );
			$scripts->add_data( $handle, 'strategy', 'defer' );
		}
	}

	/**
	 * Non-critical Wumate stylesheets → non-blocking.
	 */
	public function non_blocking_style( $tag, $handle, $href = '', $media = 'all' ) {
		/**
		 * Wumate stylesheets loaded without blocking rendering in Performance Mode.
		 *
		 * @param string[] $handles
		 */
		$handles = (array) apply_filters( 'wumate_performance_deferred_styles', self::DEFERRED_STYLES );
		if ( ! in_array( $handle, $handles, true ) || ! $this->is_ours( $href ) || false !== strpos( $tag, 'data-wumate-deferred' ) ) {
			return $tag;
		}
		$media = ( '' === (string) $media || 'all' === $media ) ? 'all' : (string) $media;
		$lazy  = preg_replace(
			'/\smedia=([\'"])[^\'"]*\1/',
			' media="print" data-wumate-deferred onload="this.media=\'' . esc_js( $media ) . '\';this.onload=null"',
			$tag,
			1
		);
		if ( null === $lazy || $lazy === $tag ) {
			return $tag; // unexpected markup: leave it alone
		}
		return $lazy . '<noscript>' . trim( $tag ) . '</noscript>' . "\n";
	}

	// -------------------------------------------------------------------------
	// Settings
	// -------------------------------------------------------------------------

	public function settings_tab(): string {
		return 'performance';
	}

	public function settings_tab_label(): string {
		return 'Performance';
	}

	public function settings_parent_tab(): string {
		return 'general';
	}

	private function fields(): array {
		return [
			[ 'id' => 'performance_mode', 'label' => 'Performance Mode', 'type' => 'toggle', 'default' => 0, 'description' => 'Loads Wumate\'s scripts at the end of the page (deferred) and its popup / size chart / cross-sell / exit intent / sticky bar / recently viewed / FAQ styles without blocking the page from showing; its other small stylesheets are printed inline (no extra requests). Only Wumate\'s own files are changed. Turn it off if a caching or optimization plugin already does this.' ],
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
