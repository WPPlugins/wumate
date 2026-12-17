<?php
/**
 * Recommended Settings (Tools → Recommended Settings).
 *
 * A one-click starting point for new stores: switches on the features that
 * help most stores and need no content to be written first, using real
 * store data only (no random "people viewing" numbers, no popups). Shows,
 * per feature, whether it is already on; applying asks for confirmation,
 * then writes only the listed settings (same sanitizing as Save Changes)
 * and switches on the modules they belong to. Everything else is left as
 * it is.
 *
 * @package Wumate
 * @since   1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! class_exists( 'WUMATE_Recommended_Settings' ) ) :

class WUMATE_Recommended_Settings implements WUMATE_Settings_Provider {

	/** @var WUMATE_Admin */
	private $admin;

	public function __construct( $admin ) {
		$this->admin = $admin;
		WUMATE_Settings_Registry::instance()->add_provider( $this );
		add_action( 'wp_ajax_wumate_apply_recommended', [ $this, 'ajax_apply' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue' ] );
		add_action( 'admin_notices', [ $this, 'new_store_notice' ] );
	}

	/**
	 * The preset: label, why, module (switched on too) and settings.
	 *
	 * @return array[]
	 */
	public static function preset(): array {
		$items = [
			[
				'label'    => __( 'Performance Mode', 'wumate' ),
				'why'      => __( 'Wumate\'s scripts load at the end of the page.', 'wumate' ),
				'module'   => '',
				'settings' => [ 'wumate_performance_mode' => '1' ],
			],
			[
				'label'    => __( 'Sale and low stock badges', 'wumate' ),
				'why'      => __( 'Product cards show the discount and "Only X left" (real stock).', 'wumate' ),
				'module'   => 'productbadges',
				'settings' => [ 'wumate_badges_sale_enable' => '1', 'wumate_badges_lowstock_enable' => '1' ],
			],
			[
				'label'    => __( 'Stock urgency message', 'wumate' ),
				'why'      => __( '"Only X left in stock!" on product pages, from real stock. (The random "people viewing" message is not turned on.)', 'wumate' ),
				'module'   => 'stockurgency',
				'settings' => [ 'wumate_stock_urgency_enable' => '1' ],
			],
			[
				'label'    => __( 'Free shipping progress bar', 'wumate' ),
				'why'      => __( 'Shows how much more is needed for free shipping (uses your Free shipping method\'s minimum; hidden when there is none).', 'wumate' ),
				'module'   => 'shippingprogressbar',
				'settings' => [ 'wumate_fsb_enable' => '1' ],
			],
			[
				'label'    => __( 'Delivery estimate', 'wumate' ),
				'why'      => __( 'An estimated delivery date range on product pages (business days).', 'wumate' ),
				'module'   => 'deliveryestimate',
				'settings' => [ 'wumate_delivery_enable' => '1' ],
			],
			[
				'label'    => __( 'Trust badges', 'wumate' ),
				'why'      => __( 'Secure checkout / returns badges below the add to cart button.', 'wumate' ),
				'module'   => 'trustbadges',
				'settings' => [ 'wumate_trust_badges_enable' => '1' ],
			],
			[
				'label'    => __( 'Sticky add to cart bar', 'wumate' ),
				'why'      => __( 'Keeps the add to cart button in reach on long product pages.', 'wumate' ),
				'module'   => 'stickyaddtocart',
				'settings' => [ 'wumate_sticky_atc_enable' => '1' ],
			],
			[
				'label'    => __( 'Recently viewed products', 'wumate' ),
				'why'      => __( 'Lets shoppers get back to products they looked at.', 'wumate' ),
				'module'   => 'recentlyviewed',
				'settings' => [ 'wumate_rv_enable' => '1' ],
			],
		];
		/**
		 * Recommended settings preset.
		 *
		 * @param array[] $items
		 */
		return (array) apply_filters( 'wumate_recommended_settings', $items );
	}

	private function is_applied( array $item ): bool {
		if ( '' !== $item['module'] && ! wumate_is_module_enabled( $item['module'] ) ) {
			return false;
		}
		foreach ( $item['settings'] as $key => $value ) {
			if ( (string) get_option( $key, '' ) !== (string) $value ) {
				return false;
			}
		}
		return true;
	}

	// -------------------------------------------------------------------------
	// Apply
	// -------------------------------------------------------------------------

	public function ajax_apply(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( 'You are not allowed to do this.', 'wumate' ) ], 403 );
		}
		check_ajax_referer( 'wumate_recommended', 'nonce' );

		$values  = [];
		$modules = [];
		foreach ( self::preset() as $item ) {
			$values = array_merge( $values, (array) $item['settings'] );
			if ( '' !== $item['module'] && WUMATE_Module_Registry::instance()->has( $item['module'] ) ) {
				$modules[] = $item['module'];
			}
		}
		$this->admin->save_values( $values );
		foreach ( array_unique( $modules ) as $id ) {
			update_option( 'wumate_module_' . $id, 1 );
		}
		WUMATE_Settings_Tools::touch_last_saved();

		wp_send_json_success( [ 'message' => __( 'Recommended settings applied.', 'wumate' ) ] );
	}

	// -------------------------------------------------------------------------
	// UI
	// -------------------------------------------------------------------------

	public function enqueue(): void {
		if ( ! wumate_is_settings_screen() ) {
			return;
		}
		wp_add_inline_script(
			'wumate-settings-tools',
			'window.WumateRecommended = ' . wp_json_encode(
				[
					'nonce'    => wp_create_nonce( 'wumate_recommended' ),
					'applying' => __( 'Applying…', 'wumate' ),
					'failed'   => __( 'Something went wrong. Nothing was changed.', 'wumate' ),
				]
			) . ';',
			'before'
		);
	}

	/**
	 * Wumate settings page, before anything was ever saved.
	 */
	public function new_store_notice(): void {
		if ( ! wumate_is_settings_screen() || get_option( WUMATE_Settings_Tools::LAST_SAVED ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		printf(
			'<div class="notice notice-info wumate-recommended-notice"><p>%1$s <a href="%2$s">%3$s</a></p></div>',
			esc_html__( 'New to Wumate? Start with the recommended settings — one click, and you can change everything afterwards.', 'wumate' ),
			esc_url( admin_url( 'admin.php?page=wumate&tab=tools' ) ),
			esc_html__( 'See recommended settings', 'wumate' )
		);
	}

	public function settings_tab(): string {
		return 'recommended';
	}

	public function settings_tab_label(): string {
		return 'Recommended Settings';
	}

	public function settings_parent_tab(): string {
		return 'tools';
	}

	public function register_settings( string $option_group, string $prefix ): void {}

	public function render_settings(): void {
		$items   = self::preset();
		$pending = 0;
		?>
		<div class="wumate-tools">
			<div class="wumate-tools__card">
				<h3><span class="dashicons dashicons-star-filled" aria-hidden="true"></span> <?php esc_html_e( 'Recommended settings for new stores', 'wumate' ); ?></h3>
				<p><?php esc_html_e( 'A sensible starting point: features that help most stores and use your real store data. Applying switches these on and leaves every other setting as it is; you can change or turn off anything afterwards.', 'wumate' ); ?></p>
				<table class="widefat striped wumate-recommended">
					<thead><tr><th><?php esc_html_e( 'Feature', 'wumate' ); ?></th><th><?php esc_html_e( 'Why', 'wumate' ); ?></th><th><?php esc_html_e( 'Now', 'wumate' ); ?></th></tr></thead>
					<tbody>
					<?php foreach ( $items as $item ) : ?>
						<?php
						$on = $this->is_applied( $item );
						if ( ! $on ) {
							++$pending;
						}
						?>
						<tr>
							<td><strong><?php echo esc_html( $item['label'] ); ?></strong></td>
							<td><?php echo esc_html( $item['why'] ); ?></td>
							<td><span class="wumate-recommended__state <?php echo $on ? 'is-on' : 'is-off'; ?>"><?php echo esc_html( $on ? __( 'Already on', 'wumate' ) : __( 'Will be turned on', 'wumate' ) ); ?></span></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				<p>
					<button type="button" class="button button-primary wumate-recommended__apply" <?php disabled( 0, $pending ); ?>>
						<?php echo esc_html( $pending ? __( 'Apply recommended settings', 'wumate' ) : __( 'All recommended settings are on', 'wumate' ) ); ?>
					</button>
				</p>
				<p class="wumate-tools__status wumate-tools__status--recommended" role="status" hidden></p>
			</div>
		</div>

		<div id="wumate-recommended-modal" class="wumate-help-modal" aria-hidden="true" style="display:none;">
			<div class="wumate-help-modal__overlay" data-wumate-recommended-cancel></div>
			<div class="wumate-help-modal__dialog" role="dialog" aria-modal="true" aria-labelledby="wumate-recommended-title">
				<div class="wumate-help-modal__header">
					<strong id="wumate-recommended-title"><?php esc_html_e( 'Apply recommended settings?', 'wumate' ); ?></strong>
					<button type="button" class="wumate-help-modal__close" data-wumate-recommended-cancel aria-label="<?php esc_attr_e( 'Close', 'wumate' ); ?>">+</button>
				</div>
				<div class="wumate-help-modal__body">
					<p class="wumate-help-modal__content">
						<?php
						printf(
							/* translators: %d: number of features */
							esc_html( _n( '%d feature will be turned on. Your other settings are not changed.', '%d features will be turned on. Your other settings are not changed.', $pending, 'wumate' ) ),
							(int) $pending
						);
						?>
					</p>
					<div class="wumate-reset-actions">
						<button type="button" class="button button-secondary" data-wumate-recommended-cancel><?php esc_html_e( 'No', 'wumate' ); ?></button>
						<button type="button" class="button button-primary" data-wumate-recommended-confirm><?php esc_html_e( 'Yes, apply', 'wumate' ); ?></button>
					</div>
				</div>
			</div>
		</div>
		<?php
	}
}

endif;
