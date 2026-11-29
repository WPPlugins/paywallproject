<?php
/**
 * Extras admin page (list + create/edit form).
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\Pages;

use PaywallProjectAccess\Domain\Extra;
use PaywallProjectAccess\Extras\ExtraRepository;
use PaywallProjectAccess\Frontend\ExtrasView;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Support\CurrencyFormatter;
use PaywallProjectAccess\Support\Settings;

/**
 * Extras: things readers buy on top of their plan.
 *
 * @package PaywallProjectAccess
 */
final class ExtrasPage extends BasePage {

	/**
	 * The page slug.
	 *
	 * @var string
	 */
	protected string $slug = 'ppaccess-extras';

	/**
	 * The page title.
	 *
	 * @var string
	 */
	protected string $title = 'Products';

	/**
	 * The page intro text.
	 *
	 * @var string
	 */
	protected string $intro = 'Things readers add on top of their plan: a print edition, a mug, a supporter contribution. Products never open content; levels do.';

	/**
	 * Renders the page content.
	 *
	 * @return void
	 */
	protected function render_content(): void {
		$this->maybe_render_settings_notice();
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only display parameters.
		$action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( (string) $_GET['action'] ) ) : '';
		$id     = isset( $_GET['id'] ) ? absint( wp_unslash( $_GET['id'] ) ) : 0;
		// phpcs:enable
		/** @var ExtraRepository $repo */
		$repo = $this->container->get( ExtraRepository::class );
		if ( in_array( $action, array( 'edit', 'new' ), true ) ) {
			$this->render_form( 'edit' === $action ? $repo->find( $id ) : null );
			return;
		}
		$this->render_list( $repo->all() );
	}

	/**
	 * The list of extras.
	 *
	 * @param Extra[] $extras Extras.
	 * @return void
	 */
	private function render_list( array $extras ): void {
		$new_url = add_query_arg(
			array(
				'page'   => $this->slug,
				'action' => 'new',
			),
			admin_url( 'admin.php' )
		);
		/** @var ExtrasView $view */
		$view = $this->container->get( ExtrasView::class );
		?>
		<div class="ppaccess-table-toolbar"><a class="ppaccess-button" href="<?php echo esc_url( $new_url ); ?>"><?php esc_html_e( 'Add product', 'paywallproject' ); ?></a></div>
		<?php if ( array() === $extras ) : ?>
			<div class="ppaccess-card" style="padding:32px;text-align:center">
				<h2 style="margin:0 0 6px"><?php esc_html_e( 'No products yet', 'paywallproject' ); ?></h2>
				<p class="description" style="margin:0"><?php esc_html_e( 'Sell a print edition, merch or a supporter contribution beside your plans. Then tick it on each level that offers it, under “Add-ons at checkout”.', 'paywallproject' ); ?></p>
			</div>
			<?php
			// The promo bar can feature add-on levels too, so a site with no products still needs it.
			$this->render_promo_bar( $extras );
			return;
		endif;
		?>
		<table class="wp-list-table widefat striped ppaccess-extras-table">
			<thead><tr>
				<th style="width:56px"><span class="screen-reader-text"><?php esc_html_e( 'Photo', 'paywallproject' ); ?></span></th>
				<th><?php esc_html_e( 'Product', 'paywallproject' ); ?></th>
				<th><?php esc_html_e( 'Price', 'paywallproject' ); ?></th>
				<th><?php esc_html_e( 'Ships', 'paywallproject' ); ?></th>
				<th><?php esc_html_e( 'Offered with', 'paywallproject' ); ?></th>
				<th><?php esc_html_e( 'Stock', 'paywallproject' ); ?></th>
				<th><?php esc_html_e( 'Status', 'paywallproject' ); ?></th>
			</tr></thead>
			<tbody>
			<?php foreach ( $extras as $extra ) : ?>
				<?php
				$edit_url = add_query_arg(
					array(
						'page'   => $this->slug,
						'action' => 'edit',
						'id'     => $extra->id,
					),
					admin_url( 'admin.php' )
				);
				?>
				<tr>
					<td><?php echo ! empty( $extra->image_ids[0] ) ? wp_get_attachment_image( (int) $extra->image_ids[0], array( 40, 40 ), false, array( 'style' => 'border-radius:6px;object-fit:cover;width:40px;height:40px' ) ) : '<span class="dashicons dashicons-archive" style="color:#8c8f94;font-size:28px;width:40px;height:40px;line-height:40px;text-align:center" aria-hidden="true"></span>'; ?></td>
					<td><a href="<?php echo esc_url( $edit_url ); ?>"><strong><?php echo esc_html( $extra->name ); ?></strong></a></td>
					<td><?php echo esc_html( $view->price_label( $extra ) ); ?></td>
					<td><?php echo $extra->physical ? esc_html__( 'Yes', 'paywallproject' ) : '—'; ?></td>
					<td>
						<?php $with = $this->offered_with( $extra->id ); ?>
						<?php if ( array() === $with ) : ?>
							<span class="description"><?php esc_html_e( 'Not offered yet', 'paywallproject' ); ?></span>
						<?php else : ?>
							<?php echo esc_html( implode( ', ', $with ) ); ?>
						<?php endif; ?>
					</td>
					<td><?php echo null === $extra->stock ? esc_html__( 'Unlimited', 'paywallproject' ) : esc_html( (string) $extra->stock ); ?></td>
					<td><?php echo Extra::ARCHIVED === $extra->status ? esc_html__( 'Archived', 'paywallproject' ) : esc_html__( 'Active', 'paywallproject' ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
		$this->render_promo_bar( $extras );
	}

	/**
	 * The promo bar's settings.
	 *
	 * @param Extra[] $extras Products.
	 * @return void
	 */
	private function render_promo_bar( array $extras ): void {
		$settings = $this->container->get( Settings::class );
		$featured = \PaywallProjectAccess\Frontend\PromoBar::featured( $settings );
		$local    = static function ( int $ts ): string {
			return $ts > 0 ? wp_date( 'Y-m-d\TH:i', $ts ) : '';
		};
		$offered  = array();
		foreach ( $this->container->get( \PaywallProjectAccess\Subscriptions\LevelRepository::class )->all() as $level ) {
			foreach ( (array) $level->offer_levels as $id ) {
				$offered[ (int) $id ] = true;
			}
		}
		$choices = array();
		foreach ( $extras as $extra ) {
			if ( Extra::ACTIVE === $extra->status ) {
				$choices[ 'extra:' . $extra->id ] = $extra->name;
			}
		}
		foreach ( $this->container->get( \PaywallProjectAccess\Subscriptions\LevelRepository::class )->all() as $level ) {
			if ( isset( $offered[ $level->id ] ) ) {
				/* translators: %s: level name. */
				$choices[ 'level:' . $level->id ] = sprintf( __( '%s (add-on level)', 'paywallproject' ), $level->name );
			}
		}
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ppaccess-card ppaccess-promo-settings" style="padding:8px 24px;max-width:760px;margin-top:24px" data-ppaccess-promo-settings>
			<?php wp_nonce_field( 'ppaccess_save_promo_bar' ); ?>
			<input type="hidden" name="action" value="ppaccess_save_promo_bar">
			<h2 style="margin:16px 0 4px"><?php esc_html_e( 'Promo bar', 'paywallproject' ); ?></h2>
			<p class="description" style="margin:0 0 8px"><?php esc_html_e( 'A bar at the top of every page for signed-in subscribers, such as for Black Friday. It names the add-ons their level offers that they don’t have yet, and its button opens My Account with them ready to add on the card they already pay with. Readers with nothing left to add don’t see it.', 'paywallproject' ); ?></p>
			<div class="ppaccess-form-row">
				<span class="ppaccess-form-row-label" style="font-weight:600"><?php esc_html_e( 'Show it', 'paywallproject' ); ?></span>
				<div><label><input type="checkbox" name="promo_bar_enabled" value="1" <?php checked( 1, (int) $settings->get( \PaywallProjectAccess\Frontend\PromoBar::ENABLED, 0 ) ); ?>> <?php esc_html_e( 'Show the promo bar', 'paywallproject' ); ?></label></div>
			</div>
			<div class="ppaccess-form-row">
				<label for="ppaccess-promo-message"><?php esc_html_e( 'Message', 'paywallproject' ); ?></label>
				<div>
					<input type="text" id="ppaccess-promo-message" name="promo_bar_message" class="large-text" value="<?php echo esc_attr( (string) $settings->get( \PaywallProjectAccess\Frontend\PromoBar::MESSAGE, '' ) ); ?>" placeholder="<?php esc_attr_e( 'Black Friday: {items} are on sale for subscribers.', 'paywallproject' ); ?>">
					<p class="description"><?php esc_html_e( '{items} becomes the names of what the reader can add. Leave empty for a standard message that lists them.', 'paywallproject' ); ?></p>
				</div>
			</div>
			<div class="ppaccess-form-row">
				<label for="ppaccess-promo-button"><?php esc_html_e( 'Button', 'paywallproject' ); ?></label>
				<div><input type="text" id="ppaccess-promo-button" name="promo_bar_button" class="regular-text" value="<?php echo esc_attr( (string) $settings->get( \PaywallProjectAccess\Frontend\PromoBar::BUTTON, '' ) ); ?>" placeholder="<?php esc_attr_e( 'See add-ons', 'paywallproject' ); ?>"></div>
			</div>
			<div class="ppaccess-form-row">
				<span class="ppaccess-form-row-label" style="font-weight:600"><?php esc_html_e( 'Dates', 'paywallproject' ); ?></span>
				<div>
					<div style="display:flex;gap:16px;flex-wrap:wrap">
						<label><?php esc_html_e( 'Starts', 'paywallproject' ); ?><br><input type="datetime-local" name="promo_bar_starts" value="<?php echo esc_attr( $local( (int) $settings->get( \PaywallProjectAccess\Frontend\PromoBar::STARTS, 0 ) ) ); ?>"></label>
						<label><?php esc_html_e( 'Ends', 'paywallproject' ); ?><br><input type="datetime-local" name="promo_bar_ends" value="<?php echo esc_attr( $local( (int) $settings->get( \PaywallProjectAccess\Frontend\PromoBar::ENDS, 0 ) ) ); ?>"></label>
					</div>
					<p class="description">
						<?php
						printf(
							/* translators: %s: the site's timezone, such as America/New_York. */
							esc_html__( 'Optional. Leave Starts empty to show it now and Ends empty to show it until you turn it off. Times are in %s.', 'paywallproject' ),
							esc_html( wp_timezone_string() )
						);
						?>
					</p>
				</div>
			</div>
			<div class="ppaccess-form-row">
				<span class="ppaccess-form-row-label" style="font-weight:600"><?php esc_html_e( 'Signed-out visitors', 'paywallproject' ); ?></span>
				<div>
					<label><input type="checkbox" name="promo_bar_guest_enabled" value="1" <?php checked( 1, (int) $settings->get( \PaywallProjectAccess\Frontend\PromoBar::GUEST_ENABLED, 0 ) ); ?>> <?php esc_html_e( 'Also show a bar to visitors who aren’t signed in', 'paywallproject' ); ?></label>
					<input type="text" name="promo_bar_guest_message" class="large-text" style="margin-top:8px" value="<?php echo esc_attr( (string) $settings->get( \PaywallProjectAccess\Frontend\PromoBar::GUEST_MESSAGE, '' ) ); ?>" placeholder="<?php esc_attr_e( 'Our sale is on. Subscribe today and add extras for less.', 'paywallproject' ); ?>" aria-label="<?php esc_attr_e( 'Message for signed-out visitors', 'paywallproject' ); ?>">
					<input type="text" name="promo_bar_guest_button" class="regular-text" style="margin-top:8px" value="<?php echo esc_attr( (string) $settings->get( \PaywallProjectAccess\Frontend\PromoBar::GUEST_BUTTON, '' ) ); ?>" placeholder="<?php esc_attr_e( 'See plans', 'paywallproject' ); ?>" aria-label="<?php esc_attr_e( 'Button for signed-out visitors', 'paywallproject' ); ?>">
					<p class="description"><?php esc_html_e( 'Its button goes to your subscribe page, where checkout shows the sale prices. It also links “Already a subscriber? Sign in”, which signs subscribers in and opens My Account with their add-ons ready to add. It uses the same dates.', 'paywallproject' ); ?></p>
				</div>
			</div>
			<?php if ( array() !== $choices ) : ?>
				<div class="ppaccess-form-row">
					<span class="ppaccess-form-row-label" style="font-weight:600"><?php esc_html_e( 'Feature', 'paywallproject' ); ?></span>
					<div>
						<fieldset style="display:flex;flex-direction:column;gap:6px">
							<legend class="screen-reader-text"><?php esc_html_e( 'Feature', 'paywallproject' ); ?></legend>
							<?php foreach ( $choices as $key => $label ) : ?>
								<label><input type="checkbox" name="promo_bar_items[]" value="<?php echo esc_attr( $key ); ?>" <?php checked( in_array( $key, $featured, true ) ); ?>> <?php echo esc_html( $label ); ?></label>
							<?php endforeach; ?>
						</fieldset>
						<p class="description"><?php esc_html_e( 'Leave all unticked to feature everything each reader’s level offers. Tick some to feature only those.', 'paywallproject' ); ?></p>
					</div>
				</div>
			<?php endif; ?>
			<p style="margin:12px 0 18px"><button type="submit" class="ppaccess-button"><?php esc_html_e( 'Save promo bar', 'paywallproject' ); ?></button></p>
		</form>
		<?php
	}

	/**
	 * Names of the levels that offer a product at checkout.
	 *
	 * @param int $extra_id Product.
	 * @return string[]
	 */
	private function offered_with( int $extra_id ): array {
		$names = array();
		foreach ( $this->container->get( LevelRepository::class )->all() as $level ) {
			if ( in_array( $extra_id, $level->offer_extras, true ) ) {
				$names[] = $level->name;
			}
		}
		return $names;
	}

	/**
	 * The create/edit form: four questions, then more options.
	 *
	 * @param Extra|null $extra Extra being edited, or null for a new one.
	 * @return void
	 */
	private function render_form( ?Extra $extra ): void {
		wp_enqueue_media();
		$is_edit  = null !== $extra;
		$settings = $this->container->get( Settings::class );
		$currency = strtoupper( (string) $settings->get( 'currency', 'USD' ) );
		$back     = add_query_arg( array( 'page' => $this->slug ), admin_url( 'admin.php' ) );
		$billing  = $is_edit ? $extra->billing : Extra::ONCE;
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ppaccess-extra-form">
			<?php wp_nonce_field( 'ppaccess_save_extra' ); ?>
			<input type="hidden" name="action" value="ppaccess_save_extra">
			<input type="hidden" name="id" value="<?php echo $is_edit ? (int) $extra->id : 0; ?>">
			<p style="margin:0 0 12px"><a href="<?php echo esc_url( $back ); ?>">← <?php esc_html_e( 'Products', 'paywallproject' ); ?></a></p>

			<div class="ppaccess-card" style="padding:8px 24px;max-width:760px">
				<div class="ppaccess-form-row">
					<label for="ppaccess-extra-name"><?php esc_html_e( '1. What is it?', 'paywallproject' ); ?></label>
					<div>
						<input type="text" id="ppaccess-extra-name" name="name" class="regular-text" required value="<?php echo esc_attr( $is_edit ? $extra->name : '' ); ?>" placeholder="<?php esc_attr_e( 'Print edition, Logo mug, Supporter…', 'paywallproject' ); ?>">
						<textarea name="description" rows="2" class="large-text" style="margin-top:8px" placeholder="<?php esc_attr_e( 'One line readers see under the name (optional)', 'paywallproject' ); ?>"><?php echo esc_textarea( $is_edit ? $extra->description : '' ); ?></textarea>
						<div class="ppaccess-extra-photos" data-ppaccess-extra-photos style="display:flex;flex-wrap:wrap;gap:10px;margin-top:10px">
							<?php foreach ( $is_edit ? $extra->image_ids : array() as $image_id ) : ?>
								<span class="ppaccess-extra-photo" data-id="<?php echo (int) $image_id; ?>" style="position:relative">
									<?php echo wp_get_attachment_image( (int) $image_id, array( 80, 80 ), false, array( 'style' => 'width:80px;height:80px;object-fit:cover;border-radius:8px' ) ); ?>
									<input type="hidden" name="image_ids[]" value="<?php echo (int) $image_id; ?>">
									<button type="button" class="button-link" data-ppaccess-remove-photo aria-label="<?php esc_attr_e( 'Remove photo', 'paywallproject' ); ?>" style="position:absolute;top:2px;right:4px;color:#b32d2e;font-weight:700">×</button>
								</span>
							<?php endforeach; ?>
							<button type="button" class="ppaccess-photo-add" data-ppaccess-add-photo><span class="dashicons dashicons-format-image" aria-hidden="true"></span><span><?php esc_html_e( 'Add photo', 'paywallproject' ); ?></span></button>
						</div>
						<p class="description"><?php esc_html_e( 'Photos are optional. The first one shows at checkout, in My Account and on the Shipping page.', 'paywallproject' ); ?></p>
					</div>
				</div>

				<div class="ppaccess-form-row">
					<label for="ppaccess-extra-price"><?php esc_html_e( '2. Price', 'paywallproject' ); ?></label>
					<div>
						<input type="number" id="ppaccess-extra-price" name="price" min="0.5" step="0.01" required style="width:120px" value="<?php echo esc_attr( $is_edit ? number_format( $extra->price, 2, '.', '' ) : '' ); ?>"> <?php echo esc_html( $currency ); ?>
						<fieldset style="margin-top:10px;display:flex;gap:16px;flex-wrap:wrap">
							<legend class="screen-reader-text"><?php esc_html_e( 'How often', 'paywallproject' ); ?></legend>
							<label><input type="radio" name="billing" value="once" <?php checked( Extra::ONCE, $billing ); ?>> <?php esc_html_e( 'Once', 'paywallproject' ); ?></label>
							<label><input type="radio" name="billing" value="month" <?php checked( Extra::MONTH, $billing ); ?>> <?php esc_html_e( 'Monthly', 'paywallproject' ); ?></label>
							<label><input type="radio" name="billing" value="year" <?php checked( Extra::YEAR, $billing ); ?>> <?php esc_html_e( 'Yearly', 'paywallproject' ); ?></label>
						</fieldset>
						<p class="description"><?php esc_html_e( 'Monthly and yearly products are their own subscription on the reader’s card, renewing on the day they were bought. Each recurring product pays the platform fee; one-time physical items do not.', 'paywallproject' ); ?></p>
					</div>
				</div>

				<?php
				$sale       = $is_edit ? $extra->sale() : null;
				$sale_local = static fn( ?int $ts ): string => null === $ts ? '' : wp_date( 'Y-m-d\TH:i', $ts );
				?>
				<div class="ppaccess-form-row" data-ppaccess-sale-row<?php echo Extra::ONCE === $billing ? '' : ' hidden'; ?>>
					<label for="ppaccess-extra-sale-price"><?php esc_html_e( 'Sale price', 'paywallproject' ); ?></label>
					<div>
						<input type="number" id="ppaccess-extra-sale-price" name="sale_price" min="0.5" step="0.01" style="width:120px" value="<?php echo esc_attr( $sale && null !== $sale->sale ? number_format( $sale->sale, 2, '.', '' ) : '' ); ?>" placeholder="<?php esc_attr_e( 'None', 'paywallproject' ); ?>"> <?php echo esc_html( $currency ); ?>
						<div style="display:flex;gap:16px;flex-wrap:wrap;margin-top:10px">
							<label><?php esc_html_e( 'Starts', 'paywallproject' ); ?><br><input type="datetime-local" name="sale_starts" value="<?php echo esc_attr( $sale ? $sale_local( $sale->starts ) : '' ); ?>"></label>
							<label><?php esc_html_e( 'Ends', 'paywallproject' ); ?><br><input type="datetime-local" name="sale_ends" value="<?php echo esc_attr( $sale ? $sale_local( $sale->ends ) : '' ); ?>"></label>
						</div>
						<p class="description">
							<?php
							printf(
								/* translators: %s: the site's timezone, such as America/New_York. */
								esc_html__( 'Optional, for a sale such as Black Friday. Readers see the regular price crossed out and pay the sale price while it runs. Only one-time products go on sale. Leave Starts empty to start now and Ends empty to run until you clear it. Times are in %s.', 'paywallproject' ),
								esc_html( wp_timezone_string() )
							);
							?>
						</p>
						<?php if ( $sale && $sale->running() ) : ?>
							<p class="ppaccess-badge ppaccess-badge--ok" style="display:inline-block;margin:4px 0 0"><?php esc_html_e( 'On sale now', 'paywallproject' ); ?></p>
						<?php endif; ?>
					</div>
				</div>

				<?php
				$kind = ! $is_edit || $extra->physical ? 'physical' : 'nothing';
				?>
				<div class="ppaccess-form-row" data-ppaccess-extra-kind>
					<span class="ppaccess-form-row-label" style="font-weight:600"><?php esc_html_e( '3. What does it give?', 'paywallproject' ); ?></span>
					<div>
						<fieldset style="display:flex;flex-direction:column;gap:8px">
							<legend class="screen-reader-text"><?php esc_html_e( 'What does it give?', 'paywallproject' ); ?></legend>
							<label><input type="radio" name="kind" value="physical" <?php checked( 'physical', $kind ); ?>> <?php esc_html_e( 'A physical item I mail to the reader', 'paywallproject' ); ?></label>
							<label><input type="radio" name="kind" value="nothing" <?php checked( 'nothing', $kind ); ?>> <?php esc_html_e( 'Nothing extra (a contribution)', 'paywallproject' ); ?></label>
						</fieldset>
						<p class="description" data-ppaccess-kind-help="physical"><?php esc_html_e( 'Readers are asked for an address. One-time items appear under Shipping → Orders to ship. Monthly or yearly ones can be picked for Shipping → Print mailing list.', 'paywallproject' ); ?></p>
					</div>
				</div>
				<?php
				\PaywallProjectAccess\Support\InlineAssets::script(
					<<<'PPACCESS_JS'
				(function () {
					// The sale price is for one-time products only.
					var sale = document.querySelector('[data-ppaccess-sale-row]');
					document.querySelectorAll('input[name="billing"]').forEach(function (radio) {
						radio.addEventListener('change', function () {
							if (sale && radio.checked) { sale.hidden = radio.value !== 'once'; }
						});
					});
				}());
				(function () {
					var row = document.querySelector('[data-ppaccess-extra-kind]');
					if (!row) { return; }
					function sync() {
						var picked = row.querySelector('input[name="kind"]:checked');
						document.querySelectorAll('[data-ppaccess-kind-help]').forEach(function (el) {
							el.hidden = !picked || el.getAttribute('data-ppaccess-kind-help') !== picked.value;
						});
					}
					row.addEventListener('change', sync);
					sync();
				}());
				PPACCESS_JS
				);
				?>

				<div data-ppaccess-kind-help="physical">
					<div class="ppaccess-form-row">
						<label for="ppaccess-extra-sizes"><?php esc_html_e( 'Options', 'paywallproject' ); ?></label>
						<div>
							<input type="text" id="ppaccess-extra-sizes" name="sizes" class="regular-text" value="<?php echo esc_attr( $is_edit ? implode( ', ', $extra->sizes ) : '' ); ?>" placeholder="S, M, L, XL">
							<p class="description"><?php esc_html_e( 'Comma-separated, for sizes or colours. Leave empty for none.', 'paywallproject' ); ?></p>
						</div>
					</div>
					<div class="ppaccess-form-row">
						<label for="ppaccess-extra-stock"><?php esc_html_e( 'Stock', 'paywallproject' ); ?></label>
						<div>
							<input type="number" id="ppaccess-extra-stock" name="stock" min="0" step="1" style="width:120px" value="<?php echo esc_attr( $is_edit && null !== $extra->stock ? (string) $extra->stock : '' ); ?>" placeholder="<?php esc_attr_e( 'Unlimited', 'paywallproject' ); ?>">
							<p class="description"><?php esc_html_e( 'Leave empty for unlimited. At 0 the product stops being offered.', 'paywallproject' ); ?></p>
						</div>
					</div>
				</div>

				<div class="ppaccess-form-row">
					<span class="ppaccess-form-row-label" style="font-weight:600"><?php esc_html_e( '4. Offered with', 'paywallproject' ); ?></span>
					<div>
						<?php $with = $is_edit ? $this->offered_with( $extra->id ) : array(); ?>
						<p style="margin:0"><?php echo array() === $with ? esc_html__( 'No level yet.', 'paywallproject' ) : esc_html( implode( ', ', $with ) ); ?></p>
						<p class="description">
							<?php
							printf(
								/* translators: %s: link to the Levels screen. */
								esc_html__( 'Readers see it only with the levels that offer it. Tick it on each level under “Add-ons at checkout” on %s.', 'paywallproject' ),
								'<a href="' . esc_url( add_query_arg( array( 'page' => 'ppaccess-levels' ), admin_url( 'admin.php' ) ) ) . '">' . esc_html__( 'Levels', 'paywallproject' ) . '</a>'
							);
							?>
						</p>
					</div>
				</div>
				<?php if ( $is_edit ) : ?>
					<div class="ppaccess-form-row">
						<span class="ppaccess-form-row-label" style="font-weight:600"><?php esc_html_e( 'Status', 'paywallproject' ); ?></span>
						<div>
							<label><input type="checkbox" name="archived" value="1" <?php checked( Extra::ARCHIVED === $extra->status ); ?>> <?php esc_html_e( 'Archived: stop offering it. Readers who have it keep it.', 'paywallproject' ); ?></label>
						</div>
					</div>
				<?php endif; ?>
			</div>

			<p style="margin-top:18px"><button type="submit" class="ppaccess-button"><?php esc_html_e( 'Save product', 'paywallproject' ); ?></button></p>
		</form>
		<?php
		\PaywallProjectAccess\Support\InlineAssets::script(
			<<<'PPACCESS_JS'
		(function () {
			var box = document.querySelector('[data-ppaccess-extra-photos]');
			if (!box || !window.wp || !wp.media) { return; }
			var add = box.querySelector('[data-ppaccess-add-photo]');
			box.addEventListener('click', function (e) {
				var remove = e.target.closest('[data-ppaccess-remove-photo]');
				if (remove) { remove.closest('.ppaccess-extra-photo').remove(); }
			});
			add.addEventListener('click', function () {
				var frame = wp.media({ title: add.textContent, multiple: true, library: { type: 'image' } });
				frame.on('select', function () {
					frame.state().get('selection').each(function (attachment) {
						var a = attachment.toJSON();
						var span = document.createElement('span');
						span.className = 'ppaccess-extra-photo';
						span.style.position = 'relative';
						var img = document.createElement('img');
						img.src = (a.sizes && a.sizes.thumbnail ? a.sizes.thumbnail.url : a.url);
						img.alt = '';
						img.style.cssText = 'width:80px;height:80px;object-fit:cover;border-radius:8px';
						var input = document.createElement('input');
						input.type = 'hidden'; input.name = 'image_ids[]'; input.value = a.id;
						var x = document.createElement('button');
						x.type = 'button'; x.className = 'button-link'; x.setAttribute('data-ppaccess-remove-photo', '');
						x.setAttribute('aria-label', 'Remove photo'); x.textContent = '×';
						x.style.cssText = 'position:absolute;top:2px;right:4px;color:#b32d2e;font-weight:700';
						span.appendChild(img); span.appendChild(input); span.appendChild(x);
						box.insertBefore(span, add);
					});
				});
				frame.open();
			});
		}());
		PPACCESS_JS
		);
	}
}
