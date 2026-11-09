<?php
/**
 * WooCommerce admin level mapping UI.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Integrations\WooCommerce;

use PaywallProjectAccess\Domain\Level;
use PaywallProjectAccess\Support\HookArgs;

/**
 * Adds a catalog selector to each Paywall Project level form.
 */
final class AdminIntegration {

	/**
	 * Constructor.
	 *
	 * @param MappingRepository $mappings Mapping repository.
	 */
	public function __construct( private readonly MappingRepository $mappings ) {}

	/** Register neutral level-form extension hooks. */
	public function register(): void {
		add_action( 'ppaccess_level_form_fields', array( $this, 'render_level_fields' ), 20, 2 );
		add_action( 'ppaccess_level_saved', array( $this, 'save_level_mapping' ), 20, 2 );
		add_action( 'ppaccess_level_deleted', array( $this, 'delete_level_mapping' ), 20, 1 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ), 20, 1 );
	}

	/**
	 * Enqueue Woo's Select2-compatible assets when available.
	 *
	 * @param mixed $hook_suffix Current admin screen (core passes a string).
	 * @return void
	 */
	public function enqueue_assets( mixed $hook_suffix = '' ): void {
		if ( ! $this->is_levels_screen( HookArgs::string( $hook_suffix ) ) ) {
			return;
		}
		if ( function_exists( 'wp_enqueue_script' ) ) {
			wp_enqueue_script( 'wc-enhanced-select' );
		}
		if ( function_exists( 'wp_enqueue_style' ) ) {
			wp_enqueue_style( 'woocommerce_admin_styles' );
		}
	}

	/**
	 * Render level mapping controls.
	 *
	 * @param Level|null $level   Current level.
	 * @param bool       $is_edit Whether editing an existing level.
	 * @return void
	 */
	public function render_level_fields( ?Level $level, bool $is_edit = false ): void {
		if ( ! $this->dependency_available() ) {
			return;
		}
		$level_id = $is_edit && $level ? (int) $level->id : 0;
		$mapping  = $level_id > 0 ? $this->mappings->for_level( $level_id ) : null;
		$selected = $mapping['product_ids'] ?? array();
		$products = $this->products( $selected );
		?>
		<?php if ( $is_edit ) : ?>
		<div class="ppaccess-card ppaccess-section ppaccess-woocommerce-level-fields">
			<div style="display:grid;grid-template-columns:200px 1fr;gap:24px;align-items:start">
				<h3 style="margin:0;font-size:15px;font-weight:600;color:#1f2937;padding-top:12px"><?php esc_html_e( 'WooCommerce', 'paywallproject' ); ?></h3>
				<div>
					<div class="ppaccess-form-row">
						<label for="ppaccess_woocommerce_product_ids"><?php esc_html_e( 'Products / variations', 'paywallproject' ); ?></label>
						<div>
							<select id="ppaccess_woocommerce_product_ids" name="woocommerce_product_ids[]" multiple class="wc-product-search" style="width:100%" data-placeholder="<?php esc_attr_e( 'Search products…', 'paywallproject' ); ?>" data-action="woocommerce_json_search_products_and_variations">
								<?php foreach ( $products as $product ) : ?>
									<?php $product_id = $this->product_id( $product ); ?>
									<option value="<?php echo esc_attr( (string) $product_id ); ?>" selected><?php echo esc_html( $this->product_label( $product ) ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="description"><?php esc_html_e( 'The first mapped order item grants its level. If the same product or variation is mapped to multiple levels, the lowest level ID wins.', 'paywallproject' ); ?></p>
						</div>
					</div>
					<div class="ppaccess-form-row">
						<label><?php esc_html_e( 'Welcome email', 'paywallproject' ); ?></label>
						<div>
							<label><input type="checkbox" name="woocommerce_disable_welcome_email" value="1" <?php checked( ! empty( $mapping['disable_welcome_email'] ) ); ?>> <?php esc_html_e( 'Disable Paywall Project welcome email for WooCommerce purchases on this level', 'paywallproject' ); ?></label>
							<p class="description"><?php esc_html_e( 'WooCommerce transactional emails continue to send.', 'paywallproject' ); ?></p>
						</div>
					</div>
				</div>
			</div>
		</div>
		<?php endif; ?>
		<?php
	}

	/**
	 * Persist mapping after the level entity is saved.
	 *
	 * @param int   $level_id Saved level ID.
	 * @param array $post     Uns lashed level form data.
	 * @return void
	 */
	public function save_level_mapping( int $level_id, array $post = array() ): void {
		$ids      = $post['woocommerce_product_ids'] ?? array();
		$disabled = $post['woocommerce_disable_welcome_email'] ?? false;
		$this->mappings->save( $level_id, is_array( $ids ) ? $ids : array( $ids ), ! empty( $disabled ) );
	}

	/**
	 * Remove mapping when the level entity is deleted.
	 *
	 * @param int $level_id Deleted level ID.
	 * @return void
	 */
	public function delete_level_mapping( int $level_id ): void {
		$this->mappings->delete( $level_id );
	}

	/**
	 * Whether the required WooCommerce product APIs are loaded.
	 *
	 * @return bool
	 */
	private function dependency_available(): bool {
		return function_exists( 'wc_get_products' ) && function_exists( 'wc_get_product' );
	}

	/**
	 * Hydrate selected products, including hidden catalog entries.
	 *
	 * @param array<int,mixed> $selected Selected IDs.
	 * @return array<int,mixed>
	 */
	private function products( array $selected ): array {
		$selected = array_values( array_unique( array_filter( array_map( 'absint', $selected ) ) ) );
		if ( empty( $selected ) ) {
			return array();
		}

		$products = array();
		if ( function_exists( 'wc_get_products' ) ) {
			$products = wc_get_products(
				array(
					'limit'    => count( $selected ),
					'orderby'  => 'title',
					'order'    => 'ASC',
					'include'  => array_values( array_filter( array_map( 'absint', $selected ) ) ),
					'paginate' => false,
				)
			);
		}
		// A selected item may be hidden or excluded by a store query. Hydrate it
		// explicitly so editing a level never drops a saved mapping silently.
		$found = array();
		foreach ( is_array( $products ) ? $products : array() as $product ) {
			$found[ $this->product_id( $product ) ] = $product;
		}
		foreach ( $selected as $id ) {
			$id = absint( $id );
			if ( $id > 0 && ! isset( $found[ $id ] ) && function_exists( 'wc_get_product' ) ) {
				$product = wc_get_product( $id );
				if ( $product ) {
					$found[ $id ] = $product;
				}
			}
		}
		return array_values( $found );
	}

	/**
	 * Get a product ID from a WC product or array payload.
	 *
	 * @param mixed $product Product value.
	 * @return int
	 */
	private function product_id( mixed $product ): int {
		if ( is_object( $product ) && method_exists( $product, 'get_id' ) ) {
			return absint( $product->get_id() );
		}
		return is_array( $product ) ? absint( $product['id'] ?? $product['ID'] ?? 0 ) : 0;
	}

	/**
	 * Build a human-readable product selector label.
	 *
	 * @param mixed $product Product value.
	 * @return string
	 */
	private function product_label( mixed $product ): string {
		$id    = $this->product_id( $product );
		$name  = '';
		$price = '';
		if ( is_object( $product ) ) {
			$name  = method_exists( $product, 'get_name' ) ? (string) $product->get_name() : '';
			$price = method_exists( $product, 'get_price' ) ? (string) $product->get_price() : '';
		}
		$label = 'ID: ' . $id . ( '' !== $name ? ' — ' . $name : '' );
		return '' !== $price ? $label . ' (' . $price . ')' : $label;
	}

	/**
	 * Whether the current screen is Paywall Project levels.
	 *
	 * @param string $hook_suffix Current admin hook suffix.
	 * @return bool
	 */
	private function is_levels_screen( string $hook_suffix ): bool {
		if ( '' === $hook_suffix ) {
			return true;
		}
		return false !== strpos( $hook_suffix, 'ppaccess-levels' ) || ( isset( $_GET['page'] ) && 'ppaccess-levels' === sanitize_key( wp_unslash( (string) $_GET['page'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- screen routing only.
	}
}
