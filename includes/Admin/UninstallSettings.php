<?php
/**
 * Tools → Uninstall: "Delete data on uninstall" option.
 *
 * Off by default, so deleting the plugin keeps every setting (reinstalling
 * brings the store back as it was). When on, uninstall.php removes Wumate's
 * settings and product-level data; order data is always kept.
 *
 * @package Wumate
 * @since   1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! class_exists( 'WUMATE_Uninstall_Settings' ) ) :

class WUMATE_Uninstall_Settings implements WUMATE_Settings_Provider {

	/** Full option name (also read directly by uninstall.php). */
	const OPTION = 'wumate_delete_data_on_uninstall';

	public function __construct() {
		WUMATE_Settings_Registry::instance()->add_provider( $this );
	}

	public function settings_tab(): string {
		return 'uninstall';
	}

	public function settings_tab_label(): string {
		return 'Uninstall';
	}

	public function settings_parent_tab(): string {
		return 'tools';
	}

	private function fields(): array {
		return [
			[
				'id'          => 'delete_data_on_uninstall',
				'label'       => 'Delete data on uninstall',
				'type'        => 'toggle',
				'default'     => 0,
				'description' => 'When you delete Wumate from the Plugins screen, also remove all Wumate settings and the Wumate data saved on products (badge text, FAQ, size chart and custom tabs). Orders are never changed: delivery instructions and free gift markers stay on them. Leave this off to keep your settings if you reinstall later. This cannot be undone, so export your settings first (Tools → Import / Export).',
			],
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
