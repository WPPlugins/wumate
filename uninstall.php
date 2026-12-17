<?php
/**
 * Fired when Wumate is deleted from the Plugins screen.
 *
 * Data is removed only when "Delete data on uninstall" (Tools → Uninstall)
 * is on for that site; otherwise everything is kept so a reinstall restores
 * the store as it was. On multisite each site follows its own setting.
 *
 * Removed: all wumate_* options and Wumate's product-level meta.
 * Kept:    order data (delivery instructions, free gift line markers),
 *          because orders are store records.
 *
 * @link  https://zeireed.com
 * @since 1.0.0
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Delete Wumate data for the current site if its owner opted in.
 */
function wumate_uninstall_site() {
	global $wpdb;

	if ( '1' !== (string) get_option( 'wumate_delete_data_on_uninstall', '0' ) ) {
		return;
	}

	// Product-level data saved by Wumate's product edit fields.
	$product_meta = [
		'_wumate_badge_text',
		'_wumate_faq_items',
		'_wumate_faq_mode',
		'_wumate_size_chart',
		'_wumate_size_chart_mode',
		'_wumate_size_chart_guide',
		'_wumate_tabs_items',
		'_wumate_tabs_mode',
	];
	foreach ( $product_meta as $key ) {
		delete_post_meta_by_key( $key );
	}

	// Settings, module switches and internal options.
	$names = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->prepare(
			"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
			$wpdb->esc_like( 'wumate_' ) . '%'
		)
	);
	foreach ( (array) $names as $name ) {
		delete_option( $name );
	}

	wp_cache_delete( 'alloptions', 'options' );
}

if ( is_multisite() ) {
	$wumate_site_ids = get_sites(
		[
			'fields' => 'ids',
			'number' => 0,
		]
	);
	foreach ( $wumate_site_ids as $wumate_site_id ) {
		switch_to_blog( $wumate_site_id );
		wumate_uninstall_site();
		restore_current_blog();
	}
} else {
	wumate_uninstall_site();
}
