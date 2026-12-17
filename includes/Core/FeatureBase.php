<?php
/**
 * Abstract base Feature class.
 *
 * Every Wumate feature module should extend this instead of implementing
 * WUMATE_Feature_Interface directly.
 *
 * Benefits over the old copy-paste Feature.php files:
 *  - No hardcoded switch block.
 *  - Module ID and title are derived automatically from the class name.
 *  - register() auto-loads and instantiates the sibling Frontend.php class.
 *  - Subclasses only need to override what's different.
 *
 * @package Wumate
 * @since   1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

abstract class WUMATE_Feature_Base implements WUMATE_Feature_Interface {

	/**
	 * Cached module ID derived from the class name.
	 *
	 * @var string
	 */
	private $cached_id = '';

	/**
	 * The instantiated frontend object (null until register() runs).
	 *
	 * @var object|null
	 */
	protected $frontend = null;

	// -------------------------------------------------------------------------
	// WUMATE_Feature_Interface implementation
	// -------------------------------------------------------------------------

	/**
	 * Derive a slug from the class name.
	 *
	 * WUMATE_Feature_AddToCart  →  'addtocart'
	 * WUMATE_Feature_ShopLoop   →  'shoploop'
	 */
	public function id(): string {
		if ( $this->cached_id ) {
			return $this->cached_id;
		}

		$class = get_class( $this );                     // e.g. WUMATE_Feature_AddToCart
		$slug  = str_replace( 'WUMATE_Feature_', '', $class );
		$this->cached_id = strtolower( sanitize_key( $slug ) );
		return $this->cached_id;
	}

	/**
	 * Human-readable title derived from the class name.
	 *
	 * WUMATE_Feature_AddToCart  →  'AddToCart'
	 */
	public function title(): string {
		return str_replace( 'WUMATE_Feature_', '', get_class( $this ) );
	}

	/**
	 * Enabled by default.
	 *
	 * Override in subclass if the feature should start disabled.
	 */
	public function is_enabled(): bool {
		return true;
	}

	/**
	 * Auto-instantiate the sibling Frontend.php class.
	 *
	 * Convention: the frontend class is named WUMATE_{ModuleName}.
	 *
	 * Examples:
	 *   WUMATE_Feature_AddToCart   → WUMATE_Add_To_Cart  (registered as snake_case)
	 *   WUMATE_Feature_ShopLoop    → WUMATE_Shop_Loop
	 *   WUMATE_Feature_SingleProduct → WUMATE_Single_Product
	 *
	 * The mapping table handles the snake_case conversion.
	 * Subclasses can override register() entirely if the convention doesn't fit.
	 */
	public function register(): void {
		$frontend_class = $this->frontend_class();
		$frontend_file  = $this->frontend_file();

		if ( ! $frontend_class || ! $frontend_file ) {
			return;
		}

		if ( ! class_exists( $frontend_class ) ) {
			if ( ! file_exists( $frontend_file ) ) {
				return;
			}
			require_once $frontend_file;
		}

		if ( class_exists( $frontend_class ) && null === $this->frontend ) {
			$this->frontend = new $frontend_class();
		}
	}

	/**
	 * The module's frontend object, or null if it was not instantiated.
	 *
	 * @return object|null
	 */
	public function frontend() {
		return $this->frontend;
	}

	/**
	 * Whether this module needs WooCommerce. The registry skips the module
	 * when WooCommerce is not active. Override to return false for modules
	 * that work without it.
	 */
	public function requires_woocommerce(): bool {
		return true;
	}

	/**
	 * IDs of modules that must be enabled and booted before this one.
	 * The registry boots them first and skips this module if any is
	 * disabled or missing.
	 *
	 * @return string[]
	 */
	public function dependencies(): array {
		return [];
	}

	/**
	 * Read a wumate_* option with a real default.
	 *
	 * get_option() returns false for options that were never written (e.g.
	 * a setting saved at its registered default), so treat false/null/''
	 * as "not set" and return $default instead.
	 *
	 * @param string $key     Option key without the 'wumate_' prefix.
	 * @param mixed  $default Fallback value.
	 * @return mixed
	 */
	public function option( string $key, $default = '' ) {
		return wumate_get_option( $key, $default );
	}

	// -------------------------------------------------------------------------
	// Helpers subclasses may override
	// -------------------------------------------------------------------------

	/**
	 * Return the FQCN of the frontend class.
	 *
	 * Override if your module uses a different naming convention.
	 */
	protected function frontend_class(): string {
		$module = str_replace( 'WUMATE_Feature_', '', get_class( $this ) );

		// Convert PascalCase → WUMATE_Pascal_Case
		// e.g. AddToCart → Add_To_Cart,  ShopLoop → Shop_Loop
		$snake  = preg_replace( '/(?<!^)([A-Z])/', '_$1', $module );
		return 'WUMATE_' . $snake;
	}

	/**
	 * Return the absolute path to the frontend file.
	 *
	 * Assumes the file lives at:
	 *   includes/Features/{ModuleName}/Frontend.php
	 *
	 * Override if your layout is different.
	 */
	protected function frontend_file(): string {
		$module = str_replace( 'WUMATE_Feature_', '', get_class( $this ) );
		return WUMATE_PATH . 'includes/Features/' . $module . '/Frontend.php';
	}
}
