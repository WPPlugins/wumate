<?php
/**
 * Product Image Hover Effects (CSS, plus a tiny card-hover script).
 *
 * Effects for product images in shop loops:
 *  - swap:    show the first gallery image on hover
 *  - zoom:    gently zoom the image
 *  - overlay: fade in a colored overlay with text
 *
 * The theme's own <img> is left untouched (classes, margins, lazy loading);
 * the effect is a layer stacked on top of it with CSS grid, sized with the
 * image's aspect ratio. Markup is only added where the stylesheet is loaded.
 *
 * Covers classic loops (woocommerce_product_get_image inside
 * woocommerce_product_loop_start/end) and the Product Image block.
 *
 * @package Wumate
 * @since   1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! class_exists( 'WUMATE_Hover_Effects' ) ) :

class WUMATE_Hover_Effects implements WUMATE_Settings_Provider {

	const HANDLE = 'wumate-hover';

	/** @var bool */
	private $in_loop = false;

	/** @var int Depth of Product Image blocks being rendered. */
	private $in_block = 0;

	/** @var bool|null Cached should_load() result for this request. */
	private $active = null;

	/** @var bool Guard against wrapping our own layer images. */
	private $building = false;

	public function __construct() {
		WUMATE_Settings_Registry::instance()->add_provider( $this );

		if ( is_admin() && ! wp_doing_ajax() ) {
			return;
		}
		if ( 'none' === $this->effect() ) {
			return;
		}

		add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_assets' ] );

		add_filter( 'woocommerce_product_loop_start', [ $this, 'loop_open' ], 999 );
		add_filter( 'woocommerce_product_loop_end', [ $this, 'loop_close' ], 999 );
		add_filter( 'pre_render_block', [ $this, 'block_open' ], 10, 2 );
		add_filter( 'render_block_woocommerce/product-image', [ $this, 'block_close' ], 1 );

		// get_image() (WooCommerce default, most themes, Product Image block)…
		add_filter( 'woocommerce_product_get_image', [ $this, 'wrap_image' ], 20, 3 );
		// …and themes that print the featured image themselves (e.g. OceanWP).
		add_filter( 'wp_get_attachment_image', [ $this, 'wrap_attachment' ], 20, 3 );
	}

	// -------------------------------------------------------------------------
	// Options
	// -------------------------------------------------------------------------

	private function effect(): string {
		$v = (string) wumate_get_option( 'hover_effect', 'none' );
		return in_array( $v, [ 'none', 'swap', 'zoom', 'overlay' ], true ) ? $v : 'none';
	}

	/**
	 * Pages where the stylesheet (and therefore the effect) loads: every
	 * front-end page, so product grids anywhere get it (shop, categories,
	 * vendor stores, related/upsell products, cart cross-sells, [products]
	 * shortcodes, product blocks and page-builder product widgets). Loading it
	 * up front, not when the first card renders, avoids a flash of both images.
	 */
	private function should_load(): bool {
		$load = function_exists( 'is_shop' ) && ! is_feed() && ! is_embed() && ! is_robots();

		/**
		 * Filter whether hover effects load on the current page
		 * (e.g. return true on pages with [products] shortcodes).
		 *
		 * @param bool $load
		 */
		return (bool) apply_filters( 'wumate_hover_effects_load', $load );
	}

	// -------------------------------------------------------------------------
	// Assets
	// -------------------------------------------------------------------------

	/**
	 * Whether effects apply on this request (cached). Uses conditional tags,
	 * not the enqueue state: block themes render the template before wp_head.
	 */
	private function active(): bool {
		if ( null === $this->active ) {
			if ( ! did_action( 'wp' ) ) {
				return false; // query not ready yet; don't cache
			}
			$this->active = $this->should_load();
		}
		return $this->active;
	}

	public function enqueue_assets(): void {
		if ( ! $this->active() || wp_style_is( self::HANDLE, 'enqueued' ) ) {
			return;
		}

		wp_enqueue_style( self::HANDLE, WUMATE_URL . 'assets/public/css/wumate-hover.css', [], WUMATE_VERSION );
		// Card hover for any card markup (themes with a link laid over the image).
		wp_enqueue_script( self::HANDLE, WUMATE_URL . 'assets/public/js/wumate-hover.js', [], WUMATE_VERSION, [ 'in_footer' => true, 'strategy' => 'defer' ] );

		$opacity = min( 100, absint( wumate_get_option( 'hover_overlay_opacity', 60 ) ) ) / 100;
		$brand   = wumate_brand_colors();
		wp_add_inline_style(
			self::HANDLE,
			sprintf(
				':root{--wumate-hover-overlay:%1$s;--wumate-hover-overlay-opacity:%2$s;--wumate-hover-overlay-text:%3$s}',
				wumate_get_color_option( 'hover_overlay_color', $brand['purple'] ),
				esc_attr( (string) $opacity ),
				wumate_get_color_option( 'hover_overlay_text_color', $brand['white'] )
			)
		);
	}

	// -------------------------------------------------------------------------
	// Scope tracking
	// -------------------------------------------------------------------------

	public function loop_open( $html ) {
		$this->in_loop = true;
		return $html;
	}

	public function loop_close( $html ) {
		$this->in_loop = false;
		return $html;
	}

	public function block_open( $pre, $parsed_block ) {
		if ( 'woocommerce/product-image' === ( $parsed_block['blockName'] ?? '' ) ) {
			$this->in_block++;
		}
		return $pre;
	}

	public function block_close( $content ) {
		$this->in_block = max( 0, $this->in_block - 1 );
		return $content;
	}

	// -------------------------------------------------------------------------
	// Markup
	// -------------------------------------------------------------------------

	/**
	 * Wrap a loop product image with the effect layer.
	 *
	 * @param string     $image   Image HTML.
	 * @param WC_Product $product Product.
	 * @param string|int[] $size  Image size.
	 */
	public function wrap_image( $image, $product = null, $size = 'woocommerce_thumbnail' ) {
		if ( $this->building || ( ! $this->in_loop && ! $this->in_block ) || '' === trim( (string) $image ) || ! $product instanceof WC_Product ) {
			return $image;
		}
		if ( false !== strpos( $image, 'wumate-hover' ) || ! $this->active() ) {
			return $image;
		}
		$this->enqueue_assets(); // block themes: template renders before wp_head

		$image_id = (int) $product->get_image_id();
		$src      = $image_id ? wp_get_attachment_image_src( $image_id, $size ) : false;
		if ( ! $src || empty( $src[1] ) || empty( $src[2] ) ) {
			return $image; // placeholder image or unknown size
		}

		// The layer copies the theme image's class/style/size, so the theme's
		// CSS sizes it exactly like the original (stretched, natural width,
		// cropped by a block, margins…) and both sit in the same grid cell.
		$orig = $this->img_attributes( $image );
		$w    = (int) ( $orig['width'] ?: $src[1] );
		$h    = (int) ( $orig['height'] ?: $src[2] );
		$attr = [
			'class'       => trim( $orig['class'] . ' wumate-hover__img' ),
			// Keep the theme/block's own aspect-ratio if it sets one (blocks crop with it).
			'style'       => false !== stripos( $orig['style'], 'aspect-ratio' )
				? $orig['style']
				: trim( rtrim( $orig['style'], '; ' ) . ( $orig['style'] ? ';' : '' ) . 'aspect-ratio:' . $w . ' / ' . $h ),
			'alt'         => '',
			'aria-hidden' => 'true',
			// The CSS targets this, not the class: some themes (e.g. Blocksy)
			// overwrite class/alt/title on every <img> in the returned HTML.
			'data-wumate-layer' => 'img',
			'loading'     => 'lazy',
			'decoding'    => 'async',
		];
		if ( '' !== $orig['sizes'] ) {
			// Same rendered width: a lazy layer would otherwise get sizes="auto",
			// pick a larger file and render wider than a capped theme image.
			$attr['sizes'] = $orig['sizes'];
		}

		$effect         = $this->effect();
		$layer          = '';
		$this->building = true;

		switch ( $effect ) {
			case 'swap':
				$gallery = $product->get_gallery_image_ids();
				$layer   = $gallery ? wp_get_attachment_image( (int) $gallery[0], $size, false, $attr ) : '';
				break;

			case 'zoom':
				$layer = wp_get_attachment_image( $image_id, $size, false, $attr );
				break;

			case 'overlay':
				// A transparent, same-sized image carries the overlay color. A file
				// URL, not a data: URI, which themes running wp_kses() would strip.
				$svg   = WUMATE_URL . 'assets/public/img/wumate-blank.svg';
				$text  = (string) wumate_get_option( 'hover_overlay_text', __( 'View product', 'wumate' ) );
				$layer = sprintf(
					'<img src="%1$s" width="%2$d" height="%3$d" class="%4$s" style="%5$s" alt="" aria-hidden="true" data-wumate-layer="shade" />',
					esc_url( $svg ),
					$w,
					$h,
					esc_attr( trim( $orig['class'] . ' wumate-hover__img wumate-hover__shade' ) ),
					esc_attr( $attr['style'] )
				);
				$layer .= '<span class="wumate-hover__text" aria-hidden="true">' . esc_html( $text ) . '</span>';
				break;
		}

		$this->building = false;

		if ( '' === $layer ) {
			return $image;
		}

		// Same width/height attributes as the original (swap images may differ).
		$layer = $this->set_size_attributes( $layer, $w, $h );
		if ( 'overlay' !== $effect ) {
			// Themes that rebuild attachment images (e.g. Blocksy rewrites the
			// class) would drop the layer class, leaving the layer always shown.
			$layer = $this->set_layer_attributes( $layer, $attr );
		}

		return sprintf(
			'<span class="wumate-hover wumate-hover--%1$s">%2$s%3$s</span>',
			esc_attr( $effect ),
			$image,
			$layer
		);
	}

	/**
	 * class / style / width / height of the first <img> in $html.
	 *
	 * @return array{class: string, style: string, width: string, height: string, sizes: string}
	 */
	private function img_attributes( string $html ): array {
		$out = [ 'class' => '', 'style' => '', 'width' => '', 'height' => '', 'sizes' => '' ];

		if ( class_exists( 'WP_HTML_Tag_Processor' ) ) {
			$tags = new WP_HTML_Tag_Processor( $html );
			if ( $tags->next_tag( 'img' ) ) {
				foreach ( array_keys( $out ) as $name ) {
					$out[ $name ] = (string) $tags->get_attribute( $name );
				}
			}
			return $out;
		}

		if ( preg_match( '/<img\b[^>]*>/i', $html, $m ) ) {
			foreach ( array_keys( $out ) as $name ) {
				if ( preg_match( '/\s' . $name . '=(["\'])(.*?)\1/i', $m[0], $a ) ) {
					$out[ $name ] = html_entity_decode( $a[2], ENT_QUOTES );
				}
			}
		}
		return $out;
	}

	/**
	 * Set width/height on every <img> in $html.
	 */
	private function set_size_attributes( string $html, int $w, int $h ): string {
		if ( class_exists( 'WP_HTML_Tag_Processor' ) ) {
			$tags = new WP_HTML_Tag_Processor( $html );
			while ( $tags->next_tag( 'img' ) ) {
				$tags->set_attribute( 'width', (string) $w );
				$tags->set_attribute( 'height', (string) $h );
			}
			return $tags->get_updated_html();
		}
		return (string) preg_replace(
			[ '/(<img\b[^>]*\s)width="\d+"/i', '/(<img\b[^>]*\s)height="\d+"/i' ],
			[ '${1}width="' . $w . '"', '${1}height="' . $h . '"' ],
			$html
		);
	}

	/**
	 * Re-apply the layer's own class / style / alt / aria-hidden to the
	 * <img> (after theme filters on wp_get_attachment_image ran) and drop a
	 * title tooltip copied from the original.
	 *
	 * @param array<string, string> $attr Layer attributes.
	 */
	private function set_layer_attributes( string $html, array $attr ): string {
		if ( ! class_exists( 'WP_HTML_Tag_Processor' ) ) {
			return $html;
		}
		$tags = new WP_HTML_Tag_Processor( $html );
		if ( $tags->next_tag( 'img' ) ) {
			foreach ( [ 'class', 'style', 'alt', 'aria-hidden', 'data-wumate-layer', 'sizes' ] as $name ) {
				if ( isset( $attr[ $name ] ) ) {
					$tags->set_attribute( $name, $attr[ $name ] );
				}
			}
			$tags->remove_attribute( 'title' );
		}
		return $tags->get_updated_html();
	}

	/**
	 * Wrap the loop product's featured image when a theme prints it with
	 * wp_get_attachment_image() instead of $product->get_image().
	 */
	public function wrap_attachment( $html, $attachment_id = 0, $size = 'woocommerce_thumbnail' ) {
		if ( $this->building || ! $this->in_loop ) {
			return $html;
		}
		global $product;
		if ( ! $product instanceof WC_Product || (int) $attachment_id !== (int) $product->get_image_id() ) {
			return $html;
		}
		return $this->wrap_image( $html, $product, $size );
	}

	// -------------------------------------------------------------------------
	// WUMATE_Settings_Provider
	// -------------------------------------------------------------------------

	public function settings_tab(): string {
		return 'hovereffects';
	}

	public function settings_tab_label(): string {
		return 'Image Hover Effects';
	}

	public function settings_parent_tab(): string {
		return 'shop';
	}

	private function fields(): array {
		$brand = wumate_brand_colors();

		return [
			[
				'id'          => 'hover_effect',
				'label'       => 'Hover Effect',
				'type'        => 'select',
				'default'     => 'none',
				'options'     => [
					'none'    => 'None',
					'swap'    => 'Second image swap',
					'zoom'    => 'Zoom',
					'overlay' => 'Fade overlay with text',
				],
				'description' => 'Second image swap uses the first product gallery image. Applies to product grids on every page (shop, categories, related products, shortcodes, blocks and page builders).',
			],
			[ 'id' => 'hover_overlay_text', 'label' => 'Overlay Text', 'type' => 'text', 'default' => '', 'placeholder' => 'View product', 'depends_on' => 'hover_effect', 'depends_val' => 'overlay' ],
			[ 'id' => 'hover_overlay_color', 'label' => 'Overlay Color', 'type' => 'color', 'default' => $brand['purple'], 'depends_on' => 'hover_effect', 'depends_val' => 'overlay' ],
			[ 'id' => 'hover_overlay_opacity', 'label' => 'Overlay Opacity (%)', 'type' => 'number', 'default' => 60, 'min' => 0, 'max' => 100, 'depends_on' => 'hover_effect', 'depends_val' => 'overlay' ],
			[ 'id' => 'hover_overlay_text_color', 'label' => 'Overlay Text Color', 'type' => 'color', 'default' => $brand['white'], 'depends_on' => 'hover_effect', 'depends_val' => 'overlay' ],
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
