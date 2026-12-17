<?php
if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! class_exists( 'WUMATE_Popup_Engine' ) ) :

/**
 * Shared popup overlay engine.
 *
 * Registers the shared wumate-popup script/style pair and exposes a render()
 * helper for outputting a generic centered-dialog wrapper.  Features that need
 * a popup call load() inside their own wp_enqueue_scripts callback; the engine
 * never enqueues unconditionally.
 */
class WUMATE_Popup_Engine {

	private static $instance = null;

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {}

	/**
	 * wp_register_* the shared assets so they can be used as dependencies or
	 * enqueued on-demand via load().  Hook this to wp_enqueue_scripts at
	 * priority 5 (before feature scripts at default 10).
	 */
	public function register(): void {
		wp_register_style(
			'wumate-popup',
			WUMATE_URL . 'assets/public/css/wumate-popup.css',
			[],
			WUMATE_VERSION
		);

		wp_register_script(
			'wumate-popup',
			WUMATE_URL . 'assets/public/js/wumate-popup.js',
			[],
			WUMATE_VERSION,
			true
		);
	}

	/**
	 * Enqueue both assets.  Features call this when they know they need a popup
	 * on the current page rather than declaring it as a dependency.
	 */
	public function load(): void {
		wp_enqueue_style( 'wumate-popup' );
		wp_enqueue_script( 'wumate-popup' );
	}

	/**
	 * Output a generic .wumate-popup overlay wrapper.
	 *
	 * @param string $id      Value for the id attribute (required, unique per page).
	 * @param string $label   aria-label text for the dialog region.
	 * @param string $content Raw HTML to place inside .wumate-popup-inner.
	 */
	public function render( string $id, string $label = '', string $content = '' ): void {
		?>
		<div id="<?php echo esc_attr( $id ); ?>"
		     class="wumate-popup"
		     aria-hidden="true"
		     role="dialog"
		     aria-modal="true"
		     <?php if ( $label ) : ?>aria-label="<?php echo esc_attr( $label ); ?>"<?php endif; ?>>

			<div class="wumate-popup__overlay" tabindex="-1" data-wumate-popup-close></div>

			<div class="wumate-popup-inner">
				<button type="button"
				        class="wumate-popup__close"
				        aria-label="<?php esc_attr_e( 'Close', 'wumate' ); ?>"
				        data-wumate-popup-close>
					<span aria-hidden="true">&times;</span>
				</button>
				<?php
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- markup built and escaped by the calling module.
				if ( $content ) echo $content;
				?>
			</div>

		</div>
		<?php
	}
}

endif;
