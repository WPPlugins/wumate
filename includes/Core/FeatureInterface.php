<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Minimal contract for feature modules.
 */
interface WUMATE_Feature_Interface {
	/**
	 * Unique feature ID (slug).
	 *
	 * @return string
	 */
	public function id();

	/**
	 * Human readable title.
	 *
	 * @return string
	 */
	public function title();

	/**
	 * Whether the feature is enabled.
	 *
	 * @return bool
	 */
	public function is_enabled();

	/**
	 * Boot feature (register hooks, instantiate services).
	 *
	 * @return void
	 */
	public function register();
}
