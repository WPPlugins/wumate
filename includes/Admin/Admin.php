<?php

/**
 * The admin-specific functionality.
 *
 * @link       https://zeireed.com
 * @since      1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WUMATE_Admin {

	/**
	 * The ID of this plugin.
	 *
	 * @since    1.0.0
	 * @access   private
	 * @var      string    $plugin_name    The ID of this plugin.
	 */
	private $plugin_name;

	/**
	 * The version of this plugin.
	 *
	 * @since    1.0.0
	 * @access   private
	 * @var      string    $version    The current version of this plugin.
	 */
	private $version;

	// Option Group and prefix
	private $option_group = 'wumate_settings_group';
	private $option_name_prefix = 'wumate_';

	/**
	 * Initialize the class and set its properties.
	 *
	 * @since    1.0.0
	 * @param      string    $plugin_name       The name of this plugin.
	 * @param      string    $version    The version of this plugin.
	 */
	public function __construct( $plugin_name, $version ) {

		$this->plugin_name = $plugin_name;
		$this->version     = $version;

		// Register admin menu
		add_action( 'admin_menu', [ $this, 'register_admin_menu' ] );

		// Head tags
		add_action( 'admin_head', [ $this, 'add_head_tags' ] );

		// Register settings function
		add_action( 'admin_init', [ $this, 'shop_register_settings' ] );

		// AJAX save endpoint for the settings page (keeps normal submit fallback)
		add_action( 'wp_ajax_wumate_save_settings', [ $this, 'wumate_ajax_save_settings' ] );

		// Admin toolbar shortcuts (NEW)
		add_action( 'admin_bar_menu', [ $this, 'wumate_add_admin_toolbar_shortcuts' ], 80 );

		add_action( 'wp_ajax_wumate_reset_settings', [ $this, 'wumate_ajax_reset_settings' ] );
		add_action( 'wp_ajax_wumate_toggle_module', [ $this, 'wumate_ajax_toggle_module' ] );

		// "Settings" link under Wumate on the Plugins screen.
		add_filter( 'plugin_action_links_' . plugin_basename( WUMATE_FILE ), [ $this, 'plugin_action_links' ] );

		// Import / Export tab (+ version and last-saved time in the page footer).
		new WUMATE_Settings_Tools( $this );
		new WUMATE_Recommended_Settings( $this ); // Tools → Recommended Settings
		new WUMATE_Uninstall_Settings();          // Tools → Uninstall

	}

	/**
	 * Register the stylesheets for the admin area.
	 *
	 * @since    1.0.0
	 */
	public function enqueue_styles() {
		// Only on Wumate's own screens (settings page, product edit fields):
		// keeps Wumate's admin styles away from other plugins' pages.
		if ( ! wumate_is_settings_screen() && ! wumate_is_product_edit_screen() ) {
			return;
		}
		wp_enqueue_style( $this->plugin_name, WUMATE_URL . 'assets/admin/css/admin.css', array(), $this->version, 'all' );
	}

	/**
	 * Head Tags
	 * @since 1.0.0
	 */
	public function add_head_tags() {
	}

	/**
	 * Register the JavaScript for the admin area.
	 *
	 * @since    1.0.0
	 */
	public function enqueue_scripts() {
		// Only load on Wumate settings page.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( 'wumate' !== $page ) {
			return;
		}

		// Required for Media Library uploader fields.
		wp_enqueue_media();

		// Depend on media-editor so wp.media is always available.
		wp_enqueue_script(
			$this->plugin_name,
			WUMATE_URL . 'assets/admin/js/admin.js',
			array( 'jquery', 'media-editor' ),
			$this->version,
			true
		);

		wp_localize_script(
			$this->plugin_name,
			'WumateAdmin',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'wumate_admin_nonce' ),
				'i18n'    => array(
					'save'         => __( 'Save changes', 'wumate' ),
					'saving'       => __( 'Saving…', 'wumate' ),
					'saved'        => __( 'Settings saved', 'wumate' ),
					'saveFailed'   => __( 'Save failed. Please try again.', 'wumate' ),
					'unsavedLeave' => __( 'You have unsaved changes. Leave anyway?', 'wumate' ),
					'on'           => __( 'On', 'wumate' ),
					'off'          => __( 'Off', 'wumate' ),
					/* translators: %s: module name */
					'moduleOn'     => __( '%s is on', 'wumate' ),
					/* translators: %s: module name */
					'moduleOff'    => __( '%s is off', 'wumate' ),
					'toggleFailed' => __( 'Could not change the module. Please try again.', 'wumate' ),
					'resetting'    => __( 'Resetting…', 'wumate' ),
					'resetDone'    => __( 'Reset complete. Reloading…', 'wumate' ),
					'resetFailed'  => __( 'Reset failed.', 'wumate' ),
					'noResults'    => __( 'No settings match your search.', 'wumate' ),
					/* translators: 1: modules shown, 2: all modules */
					'count'        => __( '%1$d of %2$d', 'wumate' ),
					'mediaTitle'   => __( 'Select payment logos', 'wumate' ),
					'mediaButton'  => __( 'Use selected logos', 'wumate' ),
				),
			)
		);
	}

	/**
	 * Add a "Settings" link next to Deactivate on the Plugins screen.
	 *
	 * @param string[] $links Action links.
	 * @return string[]
	 */
	public function plugin_action_links( $links ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return $links;
		}
		$settings = sprintf(
			'<a href="%1$s">%2$s</a>',
			esc_url( admin_url( 'admin.php?page=wumate' ) ),
			esc_html__( 'Settings', 'wumate' )
		);
		return array_merge( (array) $links, [ 'settings' => $settings ] );
	}

	/**
	 * Register Wumate main admin menu.
	 */
	public function register_admin_menu() {
		add_menu_page(
			__( 'Wumate', 'wumate' ), // Page title
			'Wumate',                   // Menu title
			'manage_options',                  // Capability
			'wumate',                   // Menu slug
			[ $this, 'render_settings_page' ], // Callback
			'dashicons-cart',                  // Icon
			81                                 // Position (below Settings)
		);
	}

	// -------------------------------------------------------------------------
	// Settings structure
	// -------------------------------------------------------------------------

	/**
	 * Top-level sections of the settings page, in display order.
	 *
	 * Modules and Tools are special: Modules is the module dashboard, Tools
	 * holds Import / Export, Recommended Settings and Uninstall. Every other
	 * section lists the settings tabs that belong to it.
	 *
	 * @return array<string, array{label: string, icon: string, desc: string}>
	 */
	public function sections(): array {
		$sections = [
			'modules'        => [ 'label' => __( 'Modules', 'wumate' ), 'icon' => 'screenoptions', 'desc' => __( 'Turn features on or off.', 'wumate' ) ],
			'general'        => [ 'label' => __( 'General', 'wumate' ), 'icon' => 'admin-generic', 'desc' => __( 'Settings that apply to the whole store.', 'wumate' ) ],
			'shop'           => [ 'label' => __( 'Shop', 'wumate' ), 'icon' => 'store', 'desc' => __( 'Shop and category pages, product cards and add to cart.', 'wumate' ) ],
			'single-product' => [ 'label' => __( 'Product Page', 'wumate' ), 'icon' => 'products', 'desc' => __( 'Everything shoppers see on a single product page.', 'wumate' ) ],
			'cart-checkout'  => [ 'label' => __( 'Cart & Checkout', 'wumate' ), 'icon' => 'cart', 'desc' => __( 'Cart messages, checkout fields and notices.', 'wumate' ) ],
			'marketing'      => [ 'label' => __( 'Marketing', 'wumate' ), 'icon' => 'megaphone', 'desc' => __( 'Popups and timers that encourage shoppers to buy.', 'wumate' ) ],
			'offers'         => [ 'label' => __( 'Offers & Rules', 'wumate' ), 'icon' => 'tickets-alt', 'desc' => __( 'Deals, gifts, discounts and IF/THEN rules.', 'wumate' ) ],
			'tools'          => [ 'label' => __( 'Tools', 'wumate' ), 'icon' => 'admin-tools', 'desc' => __( 'Import, export, recommended settings and uninstall.', 'wumate' ) ],
		];

		/**
		 * Filter the sections of the Wumate settings page.
		 *
		 * @param array $sections Section ID => [ label, icon, desc ].
		 */
		return (array) apply_filters( 'wumate_admin_sections', $sections );
	}

	/**
	 * Admin metadata for each module (title, description, icon, section, tab, enable option).
	 *
	 * @return array<string, array>
	 */
	public function module_meta(): array {
		static $meta = null;
		if ( null === $meta ) {
			$file = WUMATE_PATH . 'includes/Admin/module-meta.php';
			$meta = file_exists( $file ) ? (array) require $file : [];

			/**
			 * Filter the admin metadata of Wumate modules.
			 *
			 * @param array $meta Module ID => [ title, desc, icon, section, tab, enable ].
			 */
			$meta = (array) apply_filters( 'wumate_module_meta', $meta );
		}
		return $meta;
	}

	/**
	 * Full option names of the modules' main on/off settings.
	 *
	 * @return string[]
	 */
	private function enable_options(): array {
		$out = [];
		foreach ( $this->module_meta() as $meta ) {
			if ( ! empty( $meta['enable'] ) ) {
				$out[] = $this->option_name_prefix . $meta['enable'];
			}
		}
		return $out;
	}

	/**
	 * Module metadata keyed by settings tab ID.
	 *
	 * @return array<string, array>
	 */
	private function meta_by_tab(): array {
		$out = [];
		foreach ( $this->module_meta() as $id => $meta ) {
			if ( ! empty( $meta['tab'] ) ) {
				$out[ $meta['tab'] ] = $meta + [ 'module' => $id ];
			}
		}
		return $out;
	}

	/**
	 * Settings Wumate owns directly (not a module's settings provider).
	 *
	 * Rendered and registered with the same helpers as module settings
	 * (wumate_render_settings_fields() / wumate_register_settings_fields()).
	 *
	 * @return array<string, array{parent: string, label: string, fields: array[]}>
	 */
	private function core_tabs(): array {
		$meta_tag = [
			'depends_on' => 'single_show_meta',
		];

		return [
			'admin-toolbar'         => [
				'parent' => 'general',
				'label'  => __( 'Admin Toolbar', 'wumate' ),
				'desc'   => __( 'Quick links in the black WordPress toolbar at the top of every admin page.', 'wumate' ),
				'fields' => [
					[ 'id' => 'toolbar_wc_shortcut', 'label' => __( 'WooCommerce Shortcut', 'wumate' ), 'type' => 'toggle', 'default' => 0, 'description' => __( 'Adds a WooCommerce menu, with all its pages, to the admin toolbar.', 'wumate' ) ],
					[ 'id' => 'toolbar_products_shortcut', 'label' => __( 'Products Shortcut', 'wumate' ), 'type' => 'toggle', 'default' => 0, 'description' => __( 'Adds a Products menu, with all its pages, to the admin toolbar.', 'wumate' ) ],
				],
			],
			'shop-layout'           => [
				'parent' => 'shop',
				'label'  => __( 'Shop Layout', 'wumate' ),
				'desc'   => __( 'How products are laid out on shop and category pages.', 'wumate' ),
				'fields' => [
					[ 'id' => 'product_number', 'label' => __( 'Products Per Page', 'wumate' ), 'type' => 'number', 'default' => 12, 'min' => 1, 'max' => 9999, 'description' => __( 'How many products each shop and category page shows.', 'wumate' ) ],
					[ 'id' => 'column_number', 'label' => __( 'Columns', 'wumate' ), 'type' => 'number', 'default' => 4, 'min' => 1, 'max' => 12, 'description' => __( 'Products per row. Some themes set their own column count.', 'wumate' ) ],
					[ 'id' => 'disable_product_count', 'label' => __( 'Hide Result Count', 'wumate' ), 'type' => 'toggle', 'default' => 0, 'description' => __( 'Removes the "Showing 1–12 of 40 results" text above the products.', 'wumate' ) ],
					[ 'id' => 'disable_sorting', 'label' => __( 'Hide Sorting Dropdown', 'wumate' ), 'type' => 'toggle', 'default' => 0, 'description' => __( 'Removes the "Default sorting" dropdown above the products.', 'wumate' ) ],
				],
			],
			'product-page-elements' => [
				'parent' => 'single-product',
				'label'  => __( 'Product Page Elements', 'wumate' ),
				'desc'   => __( 'Turn off any part of the product page you do not want to show.', 'wumate' ),
				'fields' => [
					[ 'id' => 'single_show_title', 'label' => __( 'Title', 'wumate' ), 'type' => 'toggle', 'default' => 1 ],
					[ 'id' => 'single_show_price', 'label' => __( 'Price', 'wumate' ), 'type' => 'toggle', 'default' => 1 ],
					[ 'id' => 'single_show_excerpt', 'label' => __( 'Short Description', 'wumate' ), 'type' => 'toggle', 'default' => 1 ],
					[ 'id' => 'single_show_add_to_cart', 'label' => __( 'Add To Cart Button', 'wumate' ), 'type' => 'toggle', 'default' => 1 ],
					[ 'id' => 'single_show_stock', 'label' => __( 'Stock Status', 'wumate' ), 'type' => 'toggle', 'default' => 1, 'description' => __( 'The "In stock" / "Out of stock" line.', 'wumate' ) ],
					[ 'id' => 'single_show_sharing', 'label' => __( 'Sharing Icons', 'wumate' ), 'type' => 'toggle', 'default' => 0, 'description' => __( 'Social sharing icons added by your theme or a sharing plugin.', 'wumate' ) ],
					[ 'id' => 'single_show_meta', 'label' => __( 'Product Meta', 'wumate' ), 'type' => 'toggle', 'default' => 1, 'description' => __( 'The block with SKU, categories and tags. Turn it on to choose its parts.', 'wumate' ) ],
					[ 'id' => 'single_show_meta_sku', 'label' => __( 'SKU', 'wumate' ), 'type' => 'toggle', 'default' => 1 ] + $meta_tag,
					[ 'id' => 'single_show_meta_categories', 'label' => __( 'Categories', 'wumate' ), 'type' => 'toggle', 'default' => 1 ] + $meta_tag,
					[ 'id' => 'single_show_meta_tags', 'label' => __( 'Tags', 'wumate' ), 'type' => 'toggle', 'default' => 1 ] + $meta_tag,
				],
			],
		];
	}

	/**
	 * Register Wumate's own settings, then every module's.
	 */
	public function shop_register_settings() {
		foreach ( $this->core_tabs() as $tab ) {
			wumate_register_settings_fields( $this->option_group, $tab['fields'] );
		}

		WUMATE_Settings_Registry::instance()->register_all( $this->option_group, $this->option_name_prefix );
	}

	/**
	 * Section a settings provider belongs to.
	 */
	private function provider_section( WUMATE_Settings_Provider $provider, array $meta_by_tab, array $sections ): string {
		$tab = $provider->settings_tab();
		if ( isset( $meta_by_tab[ $tab ]['section'] ) && isset( $sections[ $meta_by_tab[ $tab ]['section'] ] ) ) {
			return $meta_by_tab[ $tab ]['section'];
		}
		$parent = $provider->settings_parent_tab();
		if ( 'single' === $parent ) {
			$parent = 'single-product';
		}
		return ( isset( $sections[ $parent ] ) && 'modules' !== $parent ) ? $parent : 'general';
	}

	/**
	 * Settings tabs of one section, in display order: Wumate's own tabs first,
	 * then module tabs in the order of module-meta.php, then any others.
	 *
	 * @return array<string, array{title: string, desc: string, html: string}>
	 */
	private function section_tabs( string $section ): array {
		$sections    = $this->sections();
		$meta_by_tab = $this->meta_by_tab();
		$tabs        = [];

		foreach ( $this->core_tabs() as $key => $core ) {
			if ( $core['parent'] !== $section ) {
				continue;
			}
			ob_start();
			wumate_render_settings_fields( $core['fields'] );
			$tabs[ $key ] = [
				'title' => $core['label'],
				'desc'  => $core['desc'] ?? '',
				'html'  => (string) ob_get_clean(),
			];
		}

		$order     = array_flip( array_keys( $meta_by_tab ) );
		$providers = [];
		$index     = 0;
		foreach ( WUMATE_Settings_Registry::instance()->all() as $tab_id => $provider ) {
			if ( $this->provider_section( $provider, $meta_by_tab, $sections ) === $section ) {
				$providers[] = [ $order[ $tab_id ] ?? ( 1000 + $index ), $tab_id, $provider ];
			}
			$index++;
		}
		usort(
			$providers,
			static function ( $a, $b ) {
				return $a[0] <=> $b[0];
			}
		);

		foreach ( $providers as $entry ) {
			list( , $tab_id, $provider ) = $entry;
			ob_start();
			$provider->render_settings();
			$tabs[ $tab_id ] = [
				'title' => $provider->settings_tab_label(),
				'desc'  => $meta_by_tab[ $tab_id ]['desc'] ?? '',
				'html'  => (string) ob_get_clean(),
			];
		}

		return $tabs;
	}

	/**
	 * Render one section: a sidebar of its tabs and one panel per tab.
	 *
	 * @param string $section    Section ID.
	 * @param array  $tabs       From section_tabs().
	 * @param string $active_sub Tab to show first (from the URL), if it is in this section.
	 */
	private function render_section( string $section, array $tabs, string $active_sub ): void {
		if ( empty( $tabs ) ) {
			echo '<div class="wumate-empty"><span class="dashicons dashicons-admin-plugins" aria-hidden="true"></span><p>'
				. esc_html__( 'Nothing to set up here yet. Turn on a module in this section on the Modules screen.', 'wumate' )
				. '</p></div>';
			return;
		}

		if ( ! isset( $tabs[ $active_sub ] ) ) {
			$active_sub = (string) array_key_first( $tabs );
		}

		$single   = count( $tabs ) < 2;
		$sections = $this->sections();

		printf( '<div class="wumate-section%1$s" data-section="%2$s">', $single ? ' wumate-section--single' : '', esc_attr( $section ) );

		if ( ! $single ) {
			printf(
				'<nav class="wumate-subnav" aria-label="%s"><ul class="wumate-subnav__list">',
				/* translators: %s: section name, e.g. "Shop" */
				esc_attr( sprintf( __( '%s settings', 'wumate' ), $sections[ $section ]['label'] ?? $section ) )
			);
			foreach ( $tabs as $key => $tab ) {
				$url = add_query_arg( [ 'page' => 'wumate', 'tab' => $section, 'sub' => $key ], admin_url( 'admin.php' ) );
				printf(
					'<li><a href="%1$s" class="wumate-subnav__link%3$s" data-sub="%2$s"%4$s>%5$s</a></li>',
					esc_url( $url ),
					esc_attr( $key ),
					$key === $active_sub ? ' is-active' : '',
					$key === $active_sub ? ' aria-current="true"' : '',
					esc_html( $tab['title'] )
				);
			}
			echo '</ul></nav>';
		}

		echo '<div class="wumate-section__panels">';
		foreach ( $tabs as $key => $tab ) {
			printf(
				'<section class="wumate-panel" data-sub="%1$s" data-title="%2$s" aria-labelledby="wumate-panel-title-%1$s"%3$s>',
				esc_attr( $key ),
				esc_attr( $tab['title'] ),
				$key === $active_sub ? '' : ' hidden'
			);
			echo '<header class="wumate-panel__head">';
			printf( '<h2 id="wumate-panel-title-%1$s" class="wumate-panel__title">%2$s</h2>', esc_attr( $key ), esc_html( $tab['title'] ) );
			if ( '' !== $tab['desc'] ) {
				echo '<p class="wumate-panel__desc">' . esc_html( $tab['desc'] ) . '</p>';
			}
			echo '</header>';
			echo '<div class="wumate-panel__body">';
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- settings markup generated by Wumate's own renderers (escaped there).
			echo $tab['html'];
			echo '</div></section>';
		}
		echo '</div></div>';
	}

	/**
	 * Sanitize settings values recursively before saving them.
	 *
	 * @param mixed $value Raw option value.
	 * @return mixed Sanitized option value.
	 */
	private function wumate_sanitize_setting_value( $value ) {
		if ( is_array( $value ) ) {
			$sanitized = array();
			foreach ( $value as $sub_key => $sub_value ) {
				$sanitized[ sanitize_key( (string) $sub_key ) ] = $this->wumate_sanitize_setting_value( $sub_value );
			}
			return $sanitized;
		}

		$value = trim( (string) $value );

		if ( wp_http_validate_url( $value ) ) {
			return esc_url_raw( $value );
		}

		return sanitize_text_field( $value );
	}

	/**
	 * AJAX handler to save settings and additionally store a JSON snapshot.
	 */
	public function wumate_ajax_save_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'wumate' ) ), 403 );
		}

		check_ajax_referer( 'wumate_admin_nonce', 'nonce' );

		// Collect and sanitize submitted options.
		$data = isset( $_POST['data'] ) ? wp_unslash( $_POST['data'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized per option in save_values().
		$data = is_array( $data ) ? $data : array();

		$settings = $this->save_values( $data );

		update_option( 'wumate_settings_json', wp_json_encode( $settings ) );
		WUMATE_Settings_Tools::touch_last_saved();

		wp_send_json_success( array( 'message' => __( 'Settings saved.', 'wumate' ) ) );
	}

	/**
	 * Sanitize and write wumate_* option values (settings form and import).
	 *
	 * @param array $data Option name => raw value.
	 * @return array Option name => saved value.
	 */
	public function save_values( array $data ): array {
		$settings = array();

		/**
		 * Option names whose value is kept as submitted (rich text, JSON with
		 * HTML) instead of passing through sanitize_text_field(). Only honoured
		 * for options registered with their own sanitize_callback, which
		 * update_option() runs (sanitize_option_{$option}).
		 *
		 * @param string[] $keys Full option names (wumate_…).
		 */
		$raw_keys   = (array) apply_filters( 'wumate_raw_setting_keys', array() );
		$registered = get_registered_settings();

		foreach ( $data as $key => $raw ) {
			if ( strpos( (string) $key, $this->option_name_prefix ) !== 0 ) {
				continue;
			}

			$opt_key = sanitize_key( (string) $key );

			if ( in_array( $opt_key, $raw_keys, true ) && ! is_array( $raw ) && ! empty( $registered[ $opt_key ]['sanitize_callback'] ) ) {
				$this->wumate_write_option( $opt_key, (string) $raw ); // sanitized by its registered callback
				$settings[ $opt_key ] = get_option( $opt_key );
				continue;
			}

			$val = $this->wumate_sanitize_setting_value( $raw );

			// Normalize checkboxes.
			if ( $val === '0' || $val === '1' ) {
				$val = (string) ( (int) $val );
			}

			// update_option() skips the write when the value equals the
			// register_setting() default, leaving no row for the frontend
			// (where that default isn't registered). Insert missing rows explicitly.
			$this->wumate_write_option( $opt_key, $val );
			$settings[ $opt_key ] = $val;
		}

		return $settings;
	}


	/**
	 * Write an option so it always has a row.
	 *
	 * update_option() skips the write when the new value equals the
	 * register_setting() default, leaving no row; on the frontend that default
	 * is not registered, so the setting would read as false. add_option()
	 * inserts the missing row instead.
	 */
	private function wumate_write_option( $option, $value ) {
		// add_option() fails when the row exists with another value; it
		// inserts (or upserts) otherwise, so the row is always there.
		if ( ! add_option( $option, $value ) ) {
			update_option( $option, $value );
		}
	}

	/**
	 * Every wumate_* option name the plugin uses: registered settings, module
	 * switches and internal keys (built from the APIs, no SQL).
	 *
	 * @return string[]
	 */
	public static function wumate_option_names(): array {
		$names = [];
		foreach ( array_keys( get_registered_settings() ) as $name ) {
			if ( 0 === strpos( $name, 'wumate_' ) ) {
				$names[] = $name;
			}
		}
		foreach ( array_keys( WUMATE_Module_Registry::instance()->all() ) as $id ) {
			$names[] = 'wumate_module_' . $id;
		}
		$names = array_merge( $names, class_exists( 'WUMATE_Settings_Tools' ) ? WUMATE_Settings_Tools::INTERNAL : [ 'wumate_settings_json', 'wumate_last_saved', 'wumate_delete_data_on_uninstall' ] );
		return array_values( array_unique( $names ) );
	}

	public function wumate_ajax_reset_settings() {

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( 'You are not allowed to do this.', 'wumate' ) ], 403 );
		}

		check_ajax_referer( 'wumate_admin_nonce', 'nonce' );

		// Delete all options that belong to this plugin.
		foreach ( self::wumate_option_names() as $name ) {
			delete_option( $name );
		}

		// Delete JSON snapshot as well.
		delete_option( 'wumate_settings_json' );

		// Optional: if you have defaults you set on activation, re-apply them here.
		// Example defaults (adjust to what you want enabled by default):
		$this->wumate_write_option( $this->option_name_prefix . 'loop_show_featured_image', '1' );
		$this->wumate_write_option( $this->option_name_prefix . 'loop_show_title', '1' );
		$this->wumate_write_option( $this->option_name_prefix . 'loop_show_price', '1' );
		$this->wumate_write_option( $this->option_name_prefix . 'loop_show_add_to_cart_simple', '1' );


		$defaults = [
			'wumate_single_show_title'           => '1',
			'wumate_single_show_price'           => '1',
			'wumate_single_show_excerpt'         => '1',
			'wumate_single_show_add_to_cart'     => '1',
			'wumate_single_show_stock'           => '1',
			'wumate_single_show_meta'            => '1',
			'wumate_single_show_meta_sku'        => '1',
			'wumate_single_show_meta_categories' => '1',
			'wumate_single_show_meta_tags'       => '1',
			'wumate_single_show_sharing'         => '0',
		];

		foreach ( $defaults as $key => $value ) {
			$this->wumate_write_option( $key, $value );
		}

		wp_send_json_success( [ 'message' => __( 'Settings reset.', 'wumate' ) ] );
	}

	/**
	 * AJAX handler: turn a module on or off from its card on the Modules screen.
	 *
	 * Modules with an "enable" option (see module-meta.php) have a single
	 * switch: the card writes that option. Turning such a module off keeps its
	 * code loaded, so its settings stay visible and can be set up before it is
	 * switched back on. Modules without one are loaded or unloaded as before.
	 */
	public function wumate_ajax_toggle_module(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( 'You are not allowed to do this.', 'wumate' ) ], 403 );
		}

		check_ajax_referer( 'wumate_admin_nonce', 'nonce' );

		$module_id = isset( $_POST['module_id'] ) ? sanitize_key( wp_unslash( $_POST['module_id'] ) ) : '';
		$enabled   = isset( $_POST['enabled'] ) ? absint( wp_unslash( $_POST['enabled'] ) ) : 0;
		$registry  = WUMATE_Module_Registry::instance();

		if ( '' === $module_id || ! $registry->has( $module_id ) ) {
			wp_send_json_error( [ 'message' => __( 'Unknown module.', 'wumate' ) ] );
		}

		$enabled     = $enabled ? 1 : 0;
		$module_key  = 'wumate_module_' . $module_id;
		$meta        = $this->module_meta()[ $module_id ] ?? [];
		$enable_opt  = ! empty( $meta['enable'] ) ? $this->option_name_prefix . sanitize_key( $meta['enable'] ) : '';
		$was_loaded  = $registry->is_enabled( $module_id );

		if ( '' !== $enable_opt ) {
			$this->wumate_write_option( $enable_opt, (string) $enabled );
			if ( $enabled ) {
				$this->wumate_write_option( $module_key, 1 );
			}
		} else {
			$this->wumate_write_option( $module_key, $enabled );
		}

		if ( '' === $enable_opt && (int) get_option( $module_key ) !== $enabled ) {
			wp_send_json_error( [ 'message' => __( 'Could not save the module state.', 'wumate' ) ] );
		}

		if ( class_exists( 'WUMATE_Settings_Tools' ) ) {
			WUMATE_Settings_Tools::touch_last_saved();
		}

		wp_send_json_success(
			[
				'module_id'     => $module_id,
				'enabled'       => $enabled,
				'enable_option' => $enable_opt,
				// The settings tabs on the page were built with the old set of loaded modules.
				'reload'        => $was_loaded !== $registry->is_enabled( $module_id ),
			]
		);
	}


	/**
	 * Add Admin Toolbar shortcuts (NEW)
	 */

	private function wumate_add_toolbar_submenus( $admin_bar, $parent_id, $menu_slug ) {

		global $submenu;

		if ( empty( $submenu[ $menu_slug ] ) || ! is_array( $submenu[ $menu_slug ] ) ) {
			return;
		}

		foreach ( $submenu[ $menu_slug ] as $index => $item ) {

			$title = isset( $item[0] ) ? $item[0] : '';
			$cap   = isset( $item[1] ) ? (string) $item[1] : '';
			$href  = isset( $item[2] ) ? (string) $item[2] : '';

			if ( empty( $title ) || empty( $href ) ) {
				continue;
			}

			// Remove update count HTML properly
			$title = preg_replace( '/<span.*?<\/span>/i', '', $title );
			$title = wp_strip_all_tags( $title );

			// Respect capability
			if ( $cap && ! current_user_can( $cap ) ) {
				continue;
			}

			// Fix URL handling
			if ( strpos( $href, 'http' ) === 0 ) {
				$url = $href;
			} elseif ( strpos( $href, '.php' ) !== false ) {
				$url = admin_url( $href );
			} elseif ( strpos( $href, 'admin.php' ) === 0 ) {
				$url = admin_url( $href );
			} else {
				$url = admin_url( 'admin.php?page=' . $href );
			}

			$node_id = sanitize_key( $parent_id . '_' . md5( $href ) );

			$admin_bar->add_node( [
				'id'     => $node_id,
				'parent' => $parent_id,
				'title'  => $title,
				'href'   => $url,
			] );
		}
	}



	public function wumate_add_admin_toolbar_shortcuts( $admin_bar ) {

		if ( ! is_admin_bar_showing() ) {
			return;
		}

		$show_wc  = (int) get_option( $this->option_name_prefix . 'toolbar_wc_shortcut' );
		$show_prd = (int) get_option( $this->option_name_prefix . 'toolbar_products_shortcut' );

		if ( ! $show_wc && ! $show_prd ) {
			return;
		}

		// WooCommerce shortcut (dynamic submenu)
		if ( $show_wc && current_user_can( 'manage_woocommerce' ) ) {

			$admin_bar->add_node( [
				'id'    => 'wumate_toolbar_woocommerce',
				'title' => __( 'WooCommerce', 'wumate' ),
				'href'  => admin_url( 'admin.php?page=wc-admin' ),
			] );

			// Pull all WooCommerce submenu items (including Extensions added by plugins)
			$this->wumate_add_toolbar_submenus( $admin_bar, 'wumate_toolbar_woocommerce', 'woocommerce' );
		}

		// Products shortcut (dynamic submenu)
		if ( $show_prd && current_user_can( 'edit_products' ) ) {

			$admin_bar->add_node( [
				'id'    => 'wumate_toolbar_products',
				'title' => __( 'Products', 'wumate' ),
				'href'  => admin_url( 'edit.php?post_type=product' ),
			] );

			// Pull all Products submenu items (including Reviews etc.)
			$this->wumate_add_toolbar_submenus( $admin_bar, 'wumate_toolbar_products', 'edit.php?post_type=product' );
		}

	}

	/**
	 * Render the Wumate main settings page.
	 *
	 * Wrapper kept for the add_menu_page() callback.
	 */
	public function render_settings_page() {
		$this->wumate_render_settings_page();
	}

	/**
	 * Render the Wumate main settings page.
	 *
	 * One form holds every section (so search can find any setting and one
	 * Save button saves everything); only the active section is shown.
	 */
	public function wumate_render_settings_page() {
		$sections = $this->sections();

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only view state.
		$active = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'modules';
		$sub    = isset( $_GET['sub'] ) ? sanitize_key( wp_unslash( $_GET['sub'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( 'single' === $active ) {
			$active = 'single-product';
		}
		if ( ! isset( $sections[ $active ] ) ) {
			$active = 'modules';
		}
		?>
		<div class="wrap wumate-admin wumate_panel_wrapper">
		<form method="post" action="options.php" id="wumate-settings-form" novalidate data-enable-options="<?php echo esc_attr( wp_json_encode( $this->enable_options() ) ); ?>">
			<?php settings_fields( $this->option_group ); ?>

			<header class="wumate-header">
				<div class="wumate-header__brand">
					<span class="wumate-logo" aria-hidden="true">W</span>
					<h1 class="wumate-header__title"><?php esc_html_e( 'Wumate', 'wumate' ); ?></h1>
					<span class="wumate-header__version"><?php echo esc_html( 'v' . $this->version ); ?></span>
				</div>

				<div class="wumate-search" role="search">
					<span class="dashicons dashicons-search" aria-hidden="true"></span>
					<input
						type="search"
						id="wumate-settings-search"
						class="wumate-search__input"
						placeholder="<?php esc_attr_e( 'Search settings…', 'wumate' ); ?>"
						aria-label="<?php esc_attr_e( 'Search settings', 'wumate' ); ?>"
						aria-controls="wumate-search-results"
						aria-expanded="false"
						autocomplete="off"
					/>
					<kbd class="wumate-search__hint" aria-hidden="true">/</kbd>
					<div id="wumate-search-results" class="wumate-search__results" role="listbox" hidden></div>
				</div>

				<div class="wumate-header__actions">
					<span class="wumate-dirty" role="status" hidden><?php esc_html_e( 'Unsaved changes', 'wumate' ); ?></span>
					<a
						href="https://zeireed.com/docs/wumate"
						class="wumate-icon-btn"
						target="_blank"
						rel="noopener noreferrer"
						title="<?php esc_attr_e( 'Documentation', 'wumate' ); ?>"
					>
						<span class="dashicons dashicons-book" aria-hidden="true"></span>
						<span class="screen-reader-text"><?php esc_html_e( 'Documentation (opens in a new tab)', 'wumate' ); ?></span>
					</a>
					<button type="submit" class="button button-primary wumate-save-btn">
						<span class="wumate-save-btn__label"><?php esc_html_e( 'Save changes', 'wumate' ); ?></span>
					</button>
				</div>
			</header>

			<nav class="wumate-nav" aria-label="<?php esc_attr_e( 'Wumate sections', 'wumate' ); ?>">
				<ul class="wumate-nav__list">
					<?php foreach ( $sections as $slug => $config ) : ?>
						<li>
							<a
								href="<?php echo esc_url( add_query_arg( [ 'page' => 'wumate', 'tab' => $slug ], admin_url( 'admin.php' ) ) ); ?>"
								class="wumate-nav__link<?php echo $slug === $active ? ' is-active' : ''; ?>"
								data-tab="<?php echo esc_attr( $slug ); ?>"
								<?php echo $slug === $active ? 'aria-current="page"' : ''; ?>
							>
								<span class="dashicons dashicons-<?php echo esc_attr( $config['icon'] ); ?>" aria-hidden="true"></span>
								<?php echo esc_html( $config['label'] ); ?>
							</a>
						</li>
					<?php endforeach; ?>
				</ul>
			</nav>

			<hr class="wp-header-end" />

			<div class="wumate-body">
				<?php foreach ( $sections as $slug => $config ) : ?>
					<div
						class="wumate-tab-panel"
						data-tab="<?php echo esc_attr( $slug ); ?>"
						data-label="<?php echo esc_attr( $config['label'] ); ?>"
						<?php echo $slug === $active ? '' : 'hidden'; ?>
					>
						<?php
						if ( 'modules' === $slug ) {
							$this->render_modules_tab();
						} else {
							$this->render_section( $slug, $this->section_tabs( $slug ), $slug === $active ? $sub : '' );
						}
						?>
					</div>
				<?php endforeach; ?>
			</div>

			<div id="wumate-reset-modal" class="wumate-help-modal" aria-hidden="true" style="display:none;">
				<div class="wumate-help-modal__overlay"></div>
				<div class="wumate-help-modal__dialog" role="dialog" aria-modal="true" aria-labelledby="wumate-reset-title">
					<div class="wumate-help-modal__header">
						<strong id="wumate-reset-title"><?php esc_html_e( 'Reset all settings?', 'wumate' ); ?></strong>
						<button type="button" class="wumate-help-modal__close" data-wumate-reset-close aria-label="<?php esc_attr_e( 'Close', 'wumate' ); ?>">+</button>
					</div>
					<div class="wumate-help-modal__body">
						<p class="wumate-help-modal__content">
							<?php esc_html_e( 'Every Wumate setting goes back to its default. This cannot be undone. Export your settings first if you may want them back.', 'wumate' ); ?>
						</p>
						<div class="wumate-reset-actions">
							<button type="button" class="button button-secondary" data-wumate-reset-cancel><?php esc_html_e( 'Cancel', 'wumate' ); ?></button>
							<button type="button" class="button button-primary wumate-button-danger" data-wumate-reset-confirm><?php esc_html_e( 'Yes, reset', 'wumate' ); ?></button>
						</div>
						<p class="wumate-reset-status" role="status" style="display:none;"></p>
					</div>
				</div>
			</div>

			<div class="wumate-toast" role="status" aria-live="polite" hidden>
				<span class="dashicons dashicons-yes-alt" aria-hidden="true"></span>
				<span class="wumate-toast__text"></span>
			</div>
		</form>
		</div>
		<?php
	}

	// -------------------------------------------------------------------------
	// Modules dashboard
	// -------------------------------------------------------------------------

	/**
	 * Render the Modules screen: one card per module, grouped by section.
	 */
	private function render_modules_tab(): void {
		$modules = WUMATE_Module_Registry::instance()->all();

		if ( empty( $modules ) ) {
			echo '<p>' . esc_html__( 'No modules registered.', 'wumate' ) . '</p>';
			return;
		}

		$sections = $this->sections();
		$meta     = $this->module_meta();
		$groups   = [];
		$on_count = 0;

		// Cards in module-meta.php order, then any module it does not list.
		$ids = array_merge(
			array_values( array_intersect( array_keys( $meta ), array_keys( $modules ) ) ),
			array_values( array_diff( array_keys( $modules ), array_keys( $meta ) ) )
		);

		foreach ( $ids as $id ) {
			$module  = $modules[ $id ];
			$info    = $meta[ $id ] ?? [];
			$section = isset( $info['section'], $sections[ $info['section'] ] ) ? $info['section'] : 'other';
			$enable  = ! empty( $info['enable'] ) ? $this->option_name_prefix . $info['enable'] : '';
			$loaded  = (bool) $module['enabled'];
			$on      = $loaded && ( '' === $enable || '1' === (string) get_option( $enable, '0' ) );

			if ( $on ) {
				$on_count++;
			}

			$groups[ $section ][] = [
				'id'     => $id,
				'title'  => $info['title'] ?? $this->module_display_name( $module['class'] ),
				'desc'   => $info['desc'] ?? '',
				'icon'   => $info['icon'] ?? 'admin-plugins',
				'tab'    => $info['tab'] ?? '',
				'enable' => $enable,
				'loaded' => $loaded,
				'booted' => (bool) $module['booted'],
				'on'     => $on,
				'link'   => $section,
			];
		}

		$total = count( $ids );
		?>
		<div class="wumate-modules">
			<div class="wumate-modules__intro">
				<div>
					<h2 class="wumate-modules__title"><?php esc_html_e( 'Modules', 'wumate' ); ?></h2>
					<p class="wumate-modules__lead">
						<?php esc_html_e( 'Turn features on or off. Changes here are saved straight away.', 'wumate' ); ?>
					</p>
				</div>
				<p class="wumate-modules__summary">
					<?php
					printf(
						/* translators: 1: number of modules that are on, 2: number of modules */
						esc_html__( '%1$s of %2$s on', 'wumate' ),
						'<strong class="wumate-modules__on-count">' . (int) $on_count . '</strong>',
						(int) $total
					);
					?>
				</p>
			</div>

			<div class="wumate-modules__toolbar">
				<div class="wumate-module-search">
					<span class="dashicons dashicons-search" aria-hidden="true"></span>
					<input type="search" class="wumate-module-search__input" placeholder="<?php esc_attr_e( 'Search modules…', 'wumate' ); ?>" aria-label="<?php esc_attr_e( 'Search modules', 'wumate' ); ?>" autocomplete="off" />
					<span class="wumate-module-search__count" aria-live="polite"></span>
				</div>
				<div class="wumate-segmented" role="group" aria-label="<?php esc_attr_e( 'Show modules', 'wumate' ); ?>">
					<button type="button" class="wumate-segmented__btn is-active" data-filter="all" aria-pressed="true"><?php esc_html_e( 'All', 'wumate' ); ?></button>
					<button type="button" class="wumate-segmented__btn" data-filter="on" aria-pressed="false"><?php esc_html_e( 'On', 'wumate' ); ?></button>
					<button type="button" class="wumate-segmented__btn" data-filter="off" aria-pressed="false"><?php esc_html_e( 'Off', 'wumate' ); ?></button>
				</div>
			</div>

			<p class="wumate-module-search__empty" hidden><?php esc_html_e( 'No modules match your search.', 'wumate' ); ?></p>

			<?php foreach ( array_merge( array_keys( $sections ), [ 'other' ] ) as $section ) : ?>
				<?php
				if ( empty( $groups[ $section ] ) ) {
					continue;
				}
				$group_label = 'other' === $section ? __( 'Other', 'wumate' ) : $sections[ $section ]['label'];
				?>
				<section class="wumate-module-group" aria-label="<?php echo esc_attr( $group_label ); ?>">
					<h3 class="wumate-module-group__title"><?php echo esc_html( $group_label ); ?></h3>
					<div class="wumate-module-grid">
						<?php foreach ( $groups[ $section ] as $card ) : ?>
							<?php $this->render_module_card( $card ); ?>
						<?php endforeach; ?>
					</div>
				</section>
			<?php endforeach; ?>
		</div>
		<?php
	}

	/**
	 * One module card.
	 *
	 * @param array $card Card data from render_modules_tab().
	 */
	private function render_module_card( array $card ): void {
		$input_id   = 'wumate-module-toggle-' . $card['id'];
		$has_link   = '' !== $card['tab'] && 'other' !== $card['link'];
		$link_ready = $has_link && $card['loaded'];
		$unavailable = $card['loaded'] && ! $card['booted'];
		?>
		<div
			class="wumate-module-card<?php echo $card['on'] ? ' is-on' : ''; ?>"
			data-module-id="<?php echo esc_attr( $card['id'] ); ?>"
			data-search="<?php echo esc_attr( strtolower( $card['title'] . ' ' . $card['desc'] ) ); ?>"
		>
			<div class="wumate-module-card__top">
				<span class="wumate-module-card__icon dashicons dashicons-<?php echo esc_attr( $card['icon'] ); ?>" aria-hidden="true"></span>
				<div class="wooast_field wumate-switch">
					<input
						type="checkbox"
						class="wumate-module-toggle"
						id="<?php echo esc_attr( $input_id ); ?>"
						data-module-id="<?php echo esc_attr( $card['id'] ); ?>"
						data-enable-option="<?php echo esc_attr( $card['enable'] ); ?>"
						aria-describedby="<?php echo esc_attr( $input_id ); ?>-desc"
						<?php checked( $card['on'] ); ?>
					/>
					<label for="<?php echo esc_attr( $input_id ); ?>">
						<?php
						/* translators: %s: module name */
						echo esc_html( sprintf( __( 'Turn %s on or off', 'wumate' ), $card['title'] ) );
						?>
					</label>
				</div>
			</div>
			<h4 class="wumate-module-name"><?php echo esc_html( $card['title'] ); ?></h4>
			<p class="wumate-module-card__desc" id="<?php echo esc_attr( $input_id ); ?>-desc"><?php echo esc_html( $card['desc'] ); ?></p>
			<div class="wumate-module-card__foot">
				<span class="wumate-module-status<?php echo $card['on'] ? ' is-enabled' : ''; ?>">
					<?php echo $card['on'] ? esc_html__( 'On', 'wumate' ) : esc_html__( 'Off', 'wumate' ); ?>
				</span>
				<?php if ( $unavailable ) : ?>
					<span class="wumate-module-card__note" title="<?php esc_attr_e( 'This module needs WooCommerce or another Wumate module that is not active.', 'wumate' ); ?>">
						<?php esc_html_e( 'Needs another module', 'wumate' ); ?>
					</span>
				<?php elseif ( $link_ready ) : ?>
					<a
						class="wumate-module-card__settings"
						href="<?php echo esc_url( add_query_arg( [ 'page' => 'wumate', 'tab' => $card['link'], 'sub' => $card['tab'] ], admin_url( 'admin.php' ) ) ); ?>"
						data-tab="<?php echo esc_attr( $card['link'] ); ?>"
						data-sub="<?php echo esc_attr( $card['tab'] ); ?>"
					>
						<?php esc_html_e( 'Settings', 'wumate' ); ?>
						<span class="screen-reader-text"><?php echo esc_html( $card['title'] ); ?></span>
						<span aria-hidden="true">&rarr;</span>
					</a>
				<?php elseif ( $has_link ) : ?>
					<span class="wumate-module-card__note"><?php esc_html_e( 'Turn on to set up', 'wumate' ); ?></span>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Convert a Feature class name to a human-readable title.
	 *
	 * WUMATE_Feature_AddToCart  →  "Add To Cart"
	 * WUMATE_Feature_ShopLoop   →  "Shop Loop"
	 */
	private function module_display_name( string $class ): string {
		$name = str_replace( 'WUMATE_Feature_', '', $class );
		// "ShopLoop" → "Shop Loop", "ProductFAQ" → "Product FAQ".
		return trim( preg_replace( '/(?<=[a-z])(?=[A-Z])|(?<=[A-Z])(?=[A-Z][a-z])/', ' ', $name ) );
	}
}
