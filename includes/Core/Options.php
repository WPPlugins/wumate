<?php

/**
 * The file that defines the shop page's functions
 *
 * @link       http://zeireed.com
 * 
 * Shop related functions class
 *
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WUMATE_Theme_Options {

	public function __construct() {
		// Intentionally empty. Options are accessed statically by feature classes.
	}

	public static function wumate_option($option_value) {
		return get_option($option_value);
	}

}

