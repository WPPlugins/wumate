<?php
/**
 * Core plugin bootstrap class.
 *
 *  - Feature modules are auto-discovered from includes/Features/ (no manual list).
 *  - Feature.php files are lazy-loaded by WUMATE_Module_Registry.
 *  - Frontend.php files are loaded on-demand by WUMATE_Feature_Base::register().
 *  - Adding a new module = drop a folder into includes/Features/. Done.
 *
 * @package Wumate
 * @since   1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Wumate {

	protected $loader;
	protected $plugin_name = 'wumate';
	protected $version;

	public function __construct() {
		$this->version = defined( 'WUMATE_VERSION' ) ? WUMATE_VERSION : '1.0.0';

		$this->load_core();
		wumate_prime_options(); // one query for all wumate_* options
		wumate_hook_products_on_page(); // shop assets on pages that list products late
		$this->discover_modules();
		WUMATE_Rule_Debugger::instance(); // after the modules, so its tab comes last under Offers & Rules
		WUMATE_Performance::instance();
		$this->define_admin_hooks();
		$this->define_public_hooks();
	}

	// -------------------------------------------------------------------------
	// Bootstrap
	// -------------------------------------------------------------------------

	/**
	 * Load core framework files only.
	 *
	 * Order matters: interfaces before the classes that implement/use them,
	 * the registries before functions.php (which wraps them), and everything
	 * before Admin/Public, which consume the registries.
	 *
	 * Feature files are loaded on-demand by the module registry.
	 */
	private function load_core(): void {
		$inc = WUMATE_PATH . 'includes/';

		// Contracts.
		require_once $inc . 'Core/FeatureInterface.php';
		require_once $inc . 'Core/SettingsRegistry.php';     // WUMATE_Settings_Provider + registry.

		// Infrastructure.
		require_once $inc . 'Core/Loader.php';
		require_once $inc . 'Core/FeatureBase.php';          // Abstract base for features.
		require_once $inc . 'Core/ModuleRegistry.php';       // Module discovery + boot.
		require_once $inc . 'Core/AjaxHandler.php';          // Shared AJAX base.
		require_once $inc . 'Core/PopupEngine.php';          // Shared popup overlay engine.
		require_once $inc . 'Core/RulesEngine.php';          // Shared IF/THEN rules (conditional fields…).
		require_once $inc . 'Core/Options.php';              // Legacy static option accessor (still used by Shop).
		require_once $inc . 'Core/functions.php';            // Public helpers: wumate_is_module_enabled() etc.
		require_once $inc . 'Core/RuleDebugger.php';         // Rule Debugger (store managers, opt-in).
		require_once $inc . 'Core/Performance.php';          // Performance Mode (defer Wumate assets).

		// Admin & public wrappers (always needed: admin bar shortcuts and
		// admin-ajax handlers run outside wp-admin screens too).
		require_once $inc . 'Admin/SettingsTools.php';       // Import / Export tab.
		require_once $inc . 'Admin/Recommended.php';         // Recommended Settings tab.
		require_once $inc . 'Admin/UninstallSettings.php';   // Tools → Uninstall (delete data on uninstall).
		require_once $inc . 'Admin/Admin.php';
		require_once $inc . 'Frontend/Public.php';

		$this->loader = new WUMATE_Loader();
	}

	/**
	 * Auto-discover all feature modules and boot the enabled ones.
	 *
	 * Any folder dropped into includes/Features/ that contains a Feature.php
	 * following the WUMATE_Feature_{Name} naming convention is picked up
	 * automatically — no manual registration required.
	 */
	private function discover_modules(): void {
		$registry = WUMATE_Module_Registry::instance();

		$registry->auto_discover( WUMATE_PATH . 'includes/Features' );

		/**
		 * Allow third-party code (or tests) to register extra modules
		 * before boot_all() runs.
		 *
		 * @param WUMATE_Module_Registry $registry
		 */
		do_action( 'wumate_register_modules', $registry );

		$registry->boot_all();

		// Another side cart plugin must not slide in on top of Wumate's side
		// cart / cross-sell after add to cart (see wumate_quiet_external_side_cart()).
		add_action( 'wp_enqueue_scripts', 'wumate_quiet_external_side_cart', 100 );

		if ( ! WUMATE_Module_Registry::woocommerce_active() ) {
			add_action( 'admin_notices', [ $this, 'woocommerce_missing_notice' ] );
		}
	}

	/**
	 * Explain why WooCommerce-dependent modules are not running.
	 */
	public function woocommerce_missing_notice(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		echo '<div class="notice notice-warning"><p>'
			. esc_html__( 'Wumate requires WooCommerce. Its WooCommerce features stay inactive until WooCommerce is installed and active.', 'wumate' )
			. '</p></div>';
	}

	// -------------------------------------------------------------------------
	// Hooks
	// -------------------------------------------------------------------------

	private function define_admin_hooks(): void {
		$admin = new WUMATE_Admin( $this->plugin_name, $this->version );

		$this->loader->add_action( 'admin_enqueue_scripts', $admin, 'enqueue_styles' );
		$this->loader->add_action( 'admin_enqueue_scripts', $admin, 'enqueue_scripts' );
	}

	private function define_public_hooks(): void {
		$public = new WUMATE_Public( $this->plugin_name, $this->version );

		// Register shared popup engine assets at priority 5 so they are available
		// as dependencies when feature scripts are enqueued at the default priority.
		$this->loader->add_action( 'wp_enqueue_scripts', WUMATE_Popup_Engine::instance(), 'register', 5 );

		$this->loader->add_action( 'wp_enqueue_scripts', $public, 'enqueue_styles' );
		// No public script: the former empty public.js pulled jQuery into every page.
	}

	// -------------------------------------------------------------------------
	// Run
	// -------------------------------------------------------------------------

	public function run(): void {
		$this->loader->run();
	}

	// -------------------------------------------------------------------------
	// Accessors
	// -------------------------------------------------------------------------

	public function get_plugin_name(): string { return $this->plugin_name; }
	public function get_version(): string     { return $this->version; }
	public function get_loader(): WUMATE_Loader { return $this->loader; }
}
