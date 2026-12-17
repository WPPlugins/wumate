<?php
/**
 * Shared AJAX base class.
 *
 * Features that need AJAX endpoints extend this instead of manually
 * adding wp_ajax_* actions and duplicating nonce checks.
 *
 * Usage in a frontend class:
 *
 *   class WUMATE_Add_To_Cart extends WUMATE_Ajax_Handler {
 *
 *       protected function ajax_actions(): array {
 *           return [
 *               'wumate_add_to_cart'     => [ 'callback' => 'handle_add',    'public' => true ],
 *               'wumate_remove_cart_item' => [ 'callback' => 'handle_remove', 'public' => true ],
 *           ];
 *       }
 *
 *       protected function nonce_action(): string {
 *           return 'wumate_cart_panel';
 *       }
 *
 *       public function handle_add(): void {
 *           $this->verify_nonce();
 *           // ... logic ...
 *           $this->send_success( [ 'fragments' => [...] ] );
 *       }
 *   }
 *
 * @package Wumate
 * @since   1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

abstract class WUMATE_Ajax_Handler {

	/**
	 * Register all AJAX actions defined by the subclass.
	 *
	 * Call this from __construct() after your other hook registrations.
	 */
	protected function register_ajax(): void {
		foreach ( $this->ajax_actions() as $action => $config ) {
			$callback = [ $this, $config['callback'] ];
			$public   = ! empty( $config['public'] );

			add_action( 'wp_ajax_' . $action, $callback );
			if ( $public ) {
				add_action( 'wp_ajax_nopriv_' . $action, $callback );
			}
		}
	}

	/**
	 * Define AJAX actions as:
	 *
	 *   'action_name' => [
	 *       'callback' => 'method_name',
	 *       'public'   => true,   // also register wp_ajax_nopriv_
	 *       'nonce'    => 'override_nonce_action', // optional per-action nonce
	 *   ]
	 *
	 * @return array[]
	 */
	abstract protected function ajax_actions(): array;

	/**
	 * Default nonce action used by verify_nonce().
	 * Override per-class or pass to verify_nonce() directly.
	 */
	protected function nonce_action(): string {
		return 'wumate_ajax';
	}

	// -------------------------------------------------------------------------
	// Response helpers
	// -------------------------------------------------------------------------

	/**
	 * Send a JSON success response and exit.
	 *
	 * @param mixed $data
	 */
	protected function send_success( $data = [] ): void {
		wp_send_json_success( $data );
	}

	/**
	 * Send a JSON error response and exit.
	 *
	 * @param string $message
	 * @param int    $status  HTTP status code.
	 */
	protected function send_error( string $message = '', int $status = 400 ): void {
		wp_send_json_error( [ 'message' => $message ], $status );
	}

	// -------------------------------------------------------------------------
	// Nonce helpers
	// -------------------------------------------------------------------------

	/**
	 * Verify the request nonce.
	 *
	 * Calls wp_die() on failure (standard WP behavior for AJAX nonce failures).
	 *
	 * @param string|null $action  Override nonce action; uses $this->nonce_action() if null.
	 * @param string      $field   POST/GET field name. Defaults to 'nonce'.
	 */
	protected function verify_nonce( ?string $action = null, string $field = 'nonce' ): void {
		$action = $action ?? $this->nonce_action();
		check_ajax_referer( $action, $field );
	}

	// -------------------------------------------------------------------------
	// Request helpers
	// -------------------------------------------------------------------------

	/**
	 * Get a sanitized string from $_POST.
	 */
	protected function post_string( string $key, string $default = '' ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- callers run verify_nonce() first.
		return isset( $_POST[ $key ] ) && is_scalar( $_POST[ $key ] )
			? sanitize_text_field( wp_unslash( (string) $_POST[ $key ] ) )
			: $default;
	}

	/**
	 * Get a sanitized integer from $_POST.
	 */
	protected function post_int( string $key, int $default = 0 ): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- callers run verify_nonce() first.
		return isset( $_POST[ $key ] ) && is_scalar( $_POST[ $key ] )
			? absint( wp_unslash( $_POST[ $key ] ) )
			: $default;
	}
}
