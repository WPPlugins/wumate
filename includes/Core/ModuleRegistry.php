<?php
/**
 * WUMATE Module Registry
 *
 * Central registry for all feature modules.
 * Handles auto-discovery, conditional loading, dependency checks and the
 * wumate_is_module_enabled() public helper.
 *
 * @package Wumate
 * @since   1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WUMATE_Module_Registry {

	/**
	 * Registered module definitions.
	 *
	 * Each entry is an array:
	 *   'id'       => string   Unique slug, e.g. 'addtocart'
	 *   'class'    => string   FQCN of the Feature class
	 *   'file'     => string   Absolute path to the Feature class file
	 *   'instance' => object|null  Populated after registration
	 *
	 * @var array[]
	 */
	private $modules = [];

	/**
	 * Directories already scanned this request (prevents repeat glob() calls).
	 *
	 * @var string[]
	 */
	private $scanned = [];

	/**
	 * Whether boot_all() has run.
	 *
	 * @var bool
	 */
	private $booted_all = false;

	/**
	 * Module IDs currently being booted (circular dependency guard).
	 *
	 * @var bool[]
	 */
	private $booting = [];

	/**
	 * Singleton instance.
	 *
	 * @var self|null
	 */
	private static $instance = null;

	private function __construct() {}

	/**
	 * Get singleton.
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Whether WooCommerce is loaded.
	 */
	public static function woocommerce_active(): bool {
		return class_exists( 'WooCommerce' );
	}

	// -------------------------------------------------------------------------
	// Registration
	// -------------------------------------------------------------------------

	/**
	 * Register a module.
	 *
	 * @param string $id    Unique slug (lowercase, no spaces).
	 * @param string $class Feature class name.
	 * @param string $file  Absolute path to the file containing $class.
	 */
	public function register( string $id, string $class, string $file ): void {
		$id = strtolower( sanitize_key( $id ) );

		if ( '' === $id || isset( $this->modules[ $id ] ) ) {
			return; // invalid or already registered
		}

		$this->modules[ $id ] = [
			'id'       => $id,
			'class'    => $class,
			'file'     => $file,
			'instance' => null,
		];
	}

	/**
	 * Auto-discover modules from a Features directory.
	 *
	 * Expects each module to live at:
	 *   {$base_dir}/{ModuleName}/Feature.php
	 * with a class named WUMATE_Feature_{ModuleName}. {ModuleName} must be a
	 * valid PHP identifier fragment (letters, digits, underscore); other
	 * folders are ignored.
	 *
	 * Each directory is scanned at most once per request.
	 *
	 * @param string $base_dir Absolute path to includes/Features/.
	 */
	public function auto_discover( string $base_dir ): void {
		$base_dir = rtrim( $base_dir, '/' );

		if ( isset( $this->scanned[ $base_dir ] ) || ! is_dir( $base_dir ) ) {
			return;
		}
		$this->scanned[ $base_dir ] = true;

		$files = glob( $base_dir . '/*/Feature.php' );
		if ( ! $files ) {
			return;
		}

		foreach ( $files as $file ) {
			$module_name = basename( dirname( $file ) );          // e.g. "AddToCart"

			if ( ! preg_match( '/^[A-Za-z][A-Za-z0-9_]*$/', $module_name ) ) {
				continue;
			}

			$class = 'WUMATE_Feature_' . $module_name;             // e.g. "WUMATE_Feature_AddToCart"
			$id    = strtolower( sanitize_key( $module_name ) );   // e.g. "addtocart"

			$this->register( $id, $class, $file );
		}
	}

	// -------------------------------------------------------------------------
	// Activation
	// -------------------------------------------------------------------------

	/**
	 * Boot all enabled modules (runs once per request).
	 */
	public function boot_all(): void {
		if ( $this->booted_all ) {
			return;
		}
		$this->booted_all = true;

		foreach ( array_keys( $this->modules ) as $id ) {
			if ( $this->is_enabled( $id ) ) {
				$this->boot( $id );
			}
		}
	}

	/**
	 * Boot a single module by ID.
	 *
	 * Invalid modules (missing file, missing class, wrong type) are skipped
	 * silently. A module is skipped when it requires WooCommerce and
	 * WooCommerce is not active, or when one of its dependencies is
	 * unknown, disabled or fails to boot.
	 *
	 * @return bool Whether the module is booted after this call.
	 */
	public function boot( string $id ): bool {
		$id = strtolower( $id );

		if ( ! isset( $this->modules[ $id ] ) ) {
			return false;
		}

		$def = &$this->modules[ $id ];

		if ( null !== $def['instance'] ) {
			return true; // already booted
		}

		if ( isset( $this->booting[ $id ] ) ) {
			return false; // circular dependency
		}

		// Load the file if the class doesn't exist yet.
		if ( ! class_exists( $def['class'] ) ) {
			if ( ! is_readable( $def['file'] ) ) {
				return false;
			}
			require_once $def['file'];
		}

		if ( ! class_exists( $def['class'] ) ) {
			return false;
		}

		$feature = new $def['class']();

		if ( ! ( $feature instanceof WUMATE_Feature_Interface ) ) {
			return false;
		}

		if ( ! $feature->is_enabled() ) {
			return false;
		}

		// Optional contract (provided by WUMATE_Feature_Base).
		if ( method_exists( $feature, 'requires_woocommerce' ) && $feature->requires_woocommerce() && ! self::woocommerce_active() ) {
			return false;
		}

		if ( method_exists( $feature, 'dependencies' ) ) {
			$this->booting[ $id ] = true;
			foreach ( (array) $feature->dependencies() as $dep ) {
				$dep = strtolower( (string) $dep );
				if ( ! $this->is_enabled( $dep ) || ! $this->boot( $dep ) ) {
					unset( $this->booting[ $id ] );
					return false;
				}
			}
			unset( $this->booting[ $id ] );
		}

		$feature->register();
		$def['instance'] = $feature;

		return true;
	}

	// -------------------------------------------------------------------------
	// Status helpers
	// -------------------------------------------------------------------------

	/**
	 * Check whether a module is enabled.
	 *
	 * Priority:
	 *   1. Filter  wumate_module_enabled_{$id}
	 *   2. DB option wumate_module_{$id}  (1 = on, 0 = off)
	 *   3. Enabled by default (un-persisted modules)
	 *
	 * @param string $id Module slug.
	 */
	public function is_enabled( string $id ): bool {
		$id = strtolower( $id );

		// Allow hard override via filter.
		if ( has_filter( "wumate_module_enabled_{$id}" ) ) {
			return (bool) apply_filters( "wumate_module_enabled_{$id}", true );
		}

		// DB option (null means not yet persisted → treat as enabled by default).
		$opt = get_option( "wumate_module_{$id}", null );

		if ( null !== $opt ) {
			return (bool) absint( $opt );
		}

		// No persisted preference → enabled by default.
		return true;
	}

	/**
	 * Whether a module ID is registered.
	 */
	public function has( string $id ): bool {
		return isset( $this->modules[ strtolower( $id ) ] );
	}

	/**
	 * Get all registered module definitions (without instances for safety).
	 *
	 * @return array[]
	 */
	public function all(): array {
		$out = [];
		foreach ( $this->modules as $id => $def ) {
			$out[ $id ] = [
				'id'      => $def['id'],
				'class'   => $def['class'],
				'enabled' => $this->is_enabled( $id ),
				'booted'  => null !== $def['instance'],
			];
		}
		return $out;
	}

	/**
	 * Get a booted module instance, or null.
	 *
	 * @param string $id Module slug.
	 * @return object|null
	 */
	public function get_instance( string $id ) {
		$id = strtolower( $id );
		return $this->modules[ $id ]['instance'] ?? null;
	}
}
