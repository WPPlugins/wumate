<?php
/**
 * WUMATE_Settings_Provider interface.
 *
 * A feature that wants to expose admin settings implements this interface
 * and calls WUMATE_Settings_Registry::instance()->add_provider( $this ).
 *
 * The central Admin.php then iterates registered providers to build tabs,
 * so adding a new module's settings never requires editing Admin.php.
 *
 * @package Wumate
 * @since   1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

interface WUMATE_Settings_Provider {

	/**
	 * Unique tab/section slug for this provider's settings.
	 * Used as the admin page slug suffix, e.g. 'addtocart', 'shoploop'.
	 *
	 * @return string
	 */
	public function settings_tab(): string;

	/**
	 * Human-readable tab label shown in the admin UI.
	 *
	 * @return string
	 */
	public function settings_tab_label(): string;

	/**
	 * Parent tab this section belongs to.
	 *
	 * Return one of: 'general' | 'shop' | 'single-product'
	 * or any custom top-level tab slug you add later.
	 *
	 * @return string
	 */
	public function settings_parent_tab(): string;

	/**
	 * Register WordPress Settings API fields for this module.
	 *
	 * Called during admin_init. Use register_setting(), add_settings_section(),
	 * and add_settings_field() here.
	 *
	 * @param string $option_group  The shared Wumate option group.
	 * @param string $prefix        Option name prefix ('wumate_').
	 */
	public function register_settings( string $option_group, string $prefix ): void;

	/**
	 * Output the settings HTML for this module's tab/section.
	 *
	 * Called inside the admin page render loop. Output is captured via ob_start()
	 * and injected into the correct tab panel.
	 */
	public function render_settings(): void;
}


/**
 * WUMATE Settings Registry.
 *
 * Collects all WUMATE_Settings_Provider instances and exposes them to Admin.php.
 * Admin.php never needs to know about individual modules.
 *
 * @package Wumate
 * @since   1.0.0
 */
class WUMATE_Settings_Registry {

	/**
	 * @var WUMATE_Settings_Provider[]
	 */
	private $providers = [];

	/**
	 * @var self|null
	 */
	private static $instance = null;

	private function __construct() {}

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Register a settings provider.
	 *
	 * @param WUMATE_Settings_Provider $provider
	 */
	public function add_provider( WUMATE_Settings_Provider $provider ): void {
		$this->providers[ $provider->settings_tab() ] = $provider;
	}

	/**
	 * Get all providers.
	 *
	 * @return WUMATE_Settings_Provider[]
	 */
	public function all(): array {
		return $this->providers;
	}

	/**
	 * Get providers grouped by parent tab.
	 *
	 * @return array<string, WUMATE_Settings_Provider[]>
	 */
	public function grouped(): array {
		$grouped = [];
		foreach ( $this->providers as $provider ) {
			$parent = $provider->settings_parent_tab();
			$grouped[ $parent ][] = $provider;
		}
		return $grouped;
	}

	/**
	 * Call register_settings() on every provider.
	 * Hooked to admin_init via Admin.php.
	 *
	 * @param string $option_group
	 * @param string $prefix
	 */
	public function register_all( string $option_group, string $prefix ): void {
		foreach ( $this->providers as $provider ) {
			$provider->register_settings( $option_group, $prefix );
		}
	}
}
