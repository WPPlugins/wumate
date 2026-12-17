<?php
/**
 * Import / Export tab.
 *
 * - Export: every wumate_* setting (module switches included) as a JSON file.
 * - Import: upload such a file; each key is checked against the settings
 *   Wumate registers (unknown keys are skipped and listed), values are
 *   sanitized exactly like a normal save. The page asks for confirmation
 *   first ("this will overwrite your current settings").
 * - Reset: the existing "Reset all settings" dialog (WUMATE_Admin).
 * - The page footer shows the plugin version and when settings were last saved.
 *
 * @package Wumate
 * @since   1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! class_exists( 'WUMATE_Settings_Tools' ) ) :

class WUMATE_Settings_Tools implements WUMATE_Settings_Provider {

	const LAST_SAVED = 'wumate_last_saved';

	/** Internal options that are never exported or imported. */
	const INTERNAL = [ 'wumate_settings_json', self::LAST_SAVED, 'wumate_delete_data_on_uninstall' ];

	/** @var WUMATE_Admin */
	private $admin;

	public function __construct( $admin ) {
		$this->admin = $admin;
		WUMATE_Settings_Registry::instance()->add_provider( $this );

		add_action( 'wp_ajax_wumate_export_settings', [ $this, 'ajax_export' ] );
		add_action( 'wp_ajax_wumate_import_settings', [ $this, 'ajax_import' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue' ] );
		add_filter( 'admin_footer_text', [ $this, 'footer_text' ], 20 );
	}

	/**
	 * Remember when settings were last saved (settings form or import).
	 */
	public static function touch_last_saved(): void {
		update_option( self::LAST_SAVED, time(), false );
	}

	public static function last_saved_text(): string {
		$time = (int) get_option( self::LAST_SAVED, 0 );
		return $time
			? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $time )
			: __( 'not saved yet', 'wumate' );
	}

	public function footer_text( $text ) {
		if ( ! wumate_is_settings_screen() ) {
			return $text;
		}
		return sprintf(
			/* translators: 1: plugin version, 2: date and time */
			esc_html__( 'Wumate %1$s · Settings last saved: %2$s', 'wumate' ),
			esc_html( defined( 'WUMATE_VERSION' ) ? WUMATE_VERSION : '' ),
			esc_html( self::last_saved_text() )
		);
	}

	public function enqueue(): void {
		if ( ! wumate_is_settings_screen() ) {
			return;
		}
		wp_enqueue_style( 'wumate-admin-builders', WUMATE_URL . 'assets/admin/css/wumate-admin-builders.css', [ 'dashicons' ], WUMATE_VERSION ); // tools cards
		wp_enqueue_script( 'wumate-settings-tools', WUMATE_URL . 'assets/admin/js/wumate-settings-tools.js', [ 'jquery' ], WUMATE_VERSION, true );
		wp_localize_script(
			'wumate-settings-tools',
			'WumateTools',
			[
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'wumate_settings_tools' ),
				'i18n'    => [
					'exporting' => __( 'Preparing file…', 'wumate' ),
					'exported'  => __( 'Settings file downloaded.', 'wumate' ),
					'importing' => __( 'Importing…', 'wumate' ),
					'badFile'   => __( 'This is not a Wumate settings file (expected a .json file exported from Wumate).', 'wumate' ),
					'failed'    => __( 'Something went wrong. Nothing was changed.', 'wumate' ),
					'reloading' => __( 'Reloading…', 'wumate' ),
				],
			]
		);
	}

	// -------------------------------------------------------------------------
	// Data
	// -------------------------------------------------------------------------

	/**
	 * Option names an import may write: settings registered by Wumate (core
	 * and modules) and the module on/off switches.
	 *
	 * @return array<string, bool>
	 */
	private function allowed_keys(): array {
		$keys = [];
		foreach ( get_registered_settings() as $name => $args ) {
			if ( 0 === strpos( $name, 'wumate_' ) && ! in_array( $name, self::INTERNAL, true ) ) {
				$keys[ $name ] = true;
			}
		}
		foreach ( array_keys( WUMATE_Module_Registry::instance()->all() ) as $id ) {
			$keys[ 'wumate_module_' . $id ] = true;
		}
		return $keys;
	}

	/**
	 * All saved wumate_* options except internal ones.
	 */
	private function current_settings(): array {
		$names = array_keys( $this->allowed_keys() );
		sort( $names );
		$out = [];
		foreach ( $names as $name ) {
			$value = get_option( $name, null );
			if ( null !== $value ) { // saved settings only (no row: left out)
				$out[ $name ] = $value;
			}
		}
		return $out;
	}

	private function verify(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( 'You are not allowed to do this.', 'wumate' ) ], 403 );
		}
		check_ajax_referer( 'wumate_settings_tools', 'nonce' );
	}

	public function ajax_export(): void {
		$this->verify();
		wp_send_json_success(
			[
				'filename' => 'wumate-settings-' . wp_date( 'Y-m-d' ) . '.json',
				'data'     => [
					'plugin'   => 'wumate',
					'version'  => defined( 'WUMATE_VERSION' ) ? WUMATE_VERSION : '',
					'exported' => gmdate( 'c' ),
					'settings' => $this->current_settings(),
				],
			]
		);
	}

	public function ajax_import(): void {
		$this->verify();

		$raw  = isset( $_POST['file'] ) ? (string) wp_unslash( $_POST['file'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce checked in verify(); JSON, validated below.
		$data = json_decode( $raw, true );

		if ( ! is_array( $data ) || 'wumate' !== ( $data['plugin'] ?? '' ) || ! isset( $data['settings'] ) || ! is_array( $data['settings'] ) ) {
			wp_send_json_error( [ 'message' => __( 'This is not a Wumate settings file (expected a .json file exported from Wumate).', 'wumate' ) ] );
		}

		$allowed = $this->allowed_keys();
		$values  = [];
		$modules = [];
		$skipped = [];

		foreach ( $data['settings'] as $key => $value ) {
			$key = (string) $key;
			if ( ! isset( $allowed[ $key ] ) || sanitize_key( $key ) !== $key || ! ( is_scalar( $value ) || is_array( $value ) || null === $value ) ) {
				$skipped[] = $key;
				continue;
			}
			if ( 0 === strpos( $key, 'wumate_module_' ) ) {
				$modules[ $key ] = absint( $value ) ? 1 : 0;
				continue;
			}
			$values[ $key ] = is_bool( $value ) ? ( $value ? '1' : '0' ) : ( null === $value ? '' : $value );
		}

		if ( ! $values && ! $modules ) {
			wp_send_json_error( [ 'message' => __( 'The file has no Wumate settings that can be imported. Nothing was changed.', 'wumate' ) ] );
		}

		// Same sanitizing and writing as the Save Changes button.
		$this->admin->save_values( $values );
		foreach ( $modules as $key => $on ) {
			update_option( $key, $on );
		}
		self::touch_last_saved();

		wp_send_json_success(
			[
				'imported' => count( $values ) + count( $modules ),
				'skipped'  => array_slice( $skipped, 0, 50 ),
				'message'  => sprintf(
					/* translators: %d: number of settings */
					_n( '%d setting imported.', '%d settings imported.', count( $values ) + count( $modules ), 'wumate' ),
					count( $values ) + count( $modules )
				) . ( $skipped ? ' ' . sprintf(
					/* translators: %d: number of keys */
					_n( '%d unknown key was skipped.', '%d unknown keys were skipped.', count( $skipped ), 'wumate' ),
					count( $skipped )
				) : '' ),
			]
		);
	}

	// -------------------------------------------------------------------------
	// Tab
	// -------------------------------------------------------------------------

	public function settings_tab(): string {
		return 'importexport';
	}

	public function settings_tab_label(): string {
		return 'Import / Export';
	}

	public function settings_parent_tab(): string {
		return 'tools';
	}

	public function register_settings( string $option_group, string $prefix ): void {}

	public function render_settings(): void {
		?>
		<div class="wumate-tools">
			<div class="wumate-tools__card">
				<h3><span class="dashicons dashicons-download" aria-hidden="true"></span> <?php esc_html_e( 'Export settings', 'wumate' ); ?></h3>
				<p><?php esc_html_e( 'Download all Wumate settings (including which modules are on) as a .json file — as a backup, or to copy them to another site.', 'wumate' ); ?></p>
				<p><button type="button" class="button button-primary wumate-tools__export"><?php esc_html_e( 'Export settings', 'wumate' ); ?></button></p>
				<p class="wumate-tools__status wumate-tools__status--export" role="status" hidden></p>
			</div>

			<div class="wumate-tools__card">
				<h3><span class="dashicons dashicons-upload" aria-hidden="true"></span> <?php esc_html_e( 'Import settings', 'wumate' ); ?></h3>
				<p><?php esc_html_e( 'Upload a file exported from Wumate. Every setting in the file replaces the current one; unknown keys are skipped.', 'wumate' ); ?></p>
				<p>
					<input type="file" accept=".json,application/json" class="wumate-tools__file" aria-label="<?php esc_attr_e( 'Settings file', 'wumate' ); ?>" />
					<button type="button" class="button wumate-tools__import" disabled><?php esc_html_e( 'Import settings', 'wumate' ); ?></button>
				</p>
				<p class="wumate-tools__status wumate-tools__status--import" role="status" hidden></p>
			</div>

			<div class="wumate-tools__card wumate-tools__card--danger">
				<h3><span class="dashicons dashicons-update-alt" aria-hidden="true"></span> <?php esc_html_e( 'Reset all settings', 'wumate' ); ?></h3>
				<p><?php esc_html_e( 'Put every Wumate setting back to its default. Export your settings first if you may want them back.', 'wumate' ); ?></p>
				<p><button type="button" class="button wumate-reset-btn"><?php esc_html_e( 'Reset all settings…', 'wumate' ); ?></button></p>
			</div>

			<p class="wumate-tools__meta">
				<?php
				printf(
					/* translators: 1: plugin version, 2: date and time */
					esc_html__( 'Wumate version %1$s · Settings last saved: %2$s', 'wumate' ),
					'<strong>' . esc_html( defined( 'WUMATE_VERSION' ) ? WUMATE_VERSION : '' ) . '</strong>', // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped.
					'<strong>' . esc_html( self::last_saved_text() ) . '</strong>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped.
				);
				?>
			</p>
		</div>

		<div id="wumate-import-modal" class="wumate-help-modal" aria-hidden="true" style="display:none;">
			<div class="wumate-help-modal__overlay" data-wumate-import-cancel></div>
			<div class="wumate-help-modal__dialog" role="dialog" aria-modal="true" aria-labelledby="wumate-import-title">
				<div class="wumate-help-modal__header">
					<strong id="wumate-import-title"><?php esc_html_e( 'Import settings?', 'wumate' ); ?></strong>
					<button type="button" class="wumate-help-modal__close" data-wumate-import-cancel aria-label="<?php esc_attr_e( 'Close', 'wumate' ); ?>">+</button>
				</div>
				<div class="wumate-help-modal__body">
					<p class="wumate-help-modal__content">
						<?php esc_html_e( 'This will overwrite your current settings with the ones in the file. This cannot be undone — export your current settings first if you may want them back.', 'wumate' ); ?>
					</p>
					<p class="wumate-import-file"></p>
					<div class="wumate-reset-actions">
						<button type="button" class="button button-secondary" data-wumate-import-cancel><?php esc_html_e( 'No', 'wumate' ); ?></button>
						<button type="button" class="button button-primary" data-wumate-import-confirm><?php esc_html_e( 'Yes, import', 'wumate' ); ?></button>
					</div>
				</div>
			</div>
		</div>
		<?php
	}
}

endif;
