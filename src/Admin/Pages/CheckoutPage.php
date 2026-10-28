<?php
/**
 * Checkout experience settings.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\Pages;

use PaywallProjectAccess\Admin\CheckoutPreviewRenderer;
use PaywallProjectAccess\Support\Settings;

/**
 * Checkout experience settings page.
 *
 * @package PaywallProjectAccess
 */
final class CheckoutPage extends BasePage {

	/**
	 * The page slug.
	 *
	 * @var string
	 */
	protected string $slug = 'ppaccess-checkout';

	/**
	 * The page title.
	 *
	 * @var string
	 */
	protected string $title = 'Checkout';

	/**
	 * The page intro text.
	 *
	 * @var string
	 */
	protected string $intro = 'Configure checkout style, form flow, and page templates.';

	/**
	 * Renders the page content.
	 *
	 * @return void
	 */
	protected function render_content(): void {
		$this->maybe_render_settings_notice();

		/** @var Settings $settings */
		$settings     = $this->container->get( Settings::class );
		$mode         = (string) $settings->get( 'stripe_checkout_mode', 'redirect' );
		$element_type = (string) $settings->get( 'stripe_element_type', 'card' );
		$form_layout  = (string) $settings->get( 'checkout_form_layout', 'default' );
		$page_tpl     = (string) $settings->get( 'checkout_page_template', 'default' );

		// Live preview of the storefront checkout, shown above the settings form.
		( new CheckoutPreviewRenderer( $this->container ) )->render( $mode, $element_type, $form_layout, $page_tpl );
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ppaccess-card">
			<?php wp_nonce_field( 'ppaccess_save_settings' ); ?>
			<input type="hidden" name="action" value="ppaccess_save_settings">
			<input type="hidden" name="tab" value="checkout">
			<input type="hidden" name="redirect_to" value="ppaccess-checkout">

			<div class="ppaccess-form-row">
				<label><?php esc_html_e( 'Checkout style', 'paywallproject' ); ?></label>
				<div>
					<label style="display:block"><input type="radio" name="stripe_checkout_mode" value="redirect" <?php checked( $mode, 'redirect' ); ?>> <strong><?php esc_html_e( 'Stripe Checkout (redirect)', 'paywallproject' ); ?></strong> — <?php esc_html_e( 'Sends the visitor to checkout.stripe.com. Fastest to set up; supports Apple Pay, Google Pay, Link, and ACH out of the box.', 'paywallproject' ); ?></label>
					<label style="display:block;margin-top:8px"><input type="radio" name="stripe_checkout_mode" value="inline" <?php checked( $mode, 'inline' ); ?>> <strong><?php esc_html_e( 'Inline checkout', 'paywallproject' ); ?></strong> — <?php esc_html_e( 'Mounts a Stripe payment form directly on your page. The visitor never leaves your site.', 'paywallproject' ); ?></label>
					<p class="description" data-ppaccess-redirect-checkout-note style="<?php echo 'redirect' === $mode ? '' : 'display:none'; ?>"><?php esc_html_e( 'Form layout and page template options apply to inline checkout only.', 'paywallproject' ); ?></p>
				</div>
			</div>

			<div data-ppaccess-inline-checkout-options style="<?php echo 'inline' === $mode ? '' : 'display:none'; ?>">
				<div class="ppaccess-form-row">
					<label><?php esc_html_e( 'Payment element', 'paywallproject' ); ?></label>
					<div>
						<label style="display:block">
							<input type="radio" name="stripe_element_type" value="card" <?php checked( $element_type, 'card' ); ?>>
							<strong><?php esc_html_e( 'Classic card element', 'paywallproject' ); ?></strong> — <?php esc_html_e( 'Card number, expiry, CVC, and ZIP in one combined field.', 'paywallproject' ); ?>
						</label>
						<label style="display:block;margin-top:8px">
							<input type="radio" name="stripe_element_type" value="payment" <?php checked( $element_type, 'payment' ); ?>>
							<strong><?php esc_html_e( 'Payment Element', 'paywallproject' ); ?></strong> — <?php esc_html_e( 'Stripe\'s modern multi-method form. Supports Apple Pay, Google Pay, Link, and more based on the customer\'s browser and location.', 'paywallproject' ); ?>
						</label>
					</div>
				</div>

				<div class="ppaccess-form-row">
					<label><?php esc_html_e( 'Form layout', 'paywallproject' ); ?></label>
					<div>
						<label style="display:block"><input type="radio" name="checkout_form_layout" value="default" <?php checked( $form_layout, 'default' ); ?>> <strong><?php esc_html_e( 'Default', 'paywallproject' ); ?></strong> — <?php esc_html_e( 'Shows the existing checkout fields in one form.', 'paywallproject' ); ?></label>
						<label style="display:block;margin-top:8px"><input type="radio" name="checkout_form_layout" value="stepped" <?php checked( $form_layout, 'stepped' ); ?>> <strong><?php esc_html_e( 'Step by step', 'paywallproject' ); ?></strong> — <?php esc_html_e( 'Splits inline checkout into Account, Payment, Billing, and Review sections.', 'paywallproject' ); ?></label>
						<p class="description"><?php esc_html_e( 'Step by step layout applies to the inline Payment Element checkout style.', 'paywallproject' ); ?></p>
					</div>
				</div>

				<div class="ppaccess-form-row">
					<label><?php esc_html_e( 'Page template', 'paywallproject' ); ?></label>
					<div>
						<label style="display:block"><input type="radio" name="checkout_page_template" value="default" <?php checked( $page_tpl, 'default' ); ?>> <strong><?php esc_html_e( 'Default Template', 'paywallproject' ); ?></strong> — <?php esc_html_e( 'Renders checkout inside the current page content.', 'paywallproject' ); ?></label>
						<label style="display:block;margin-top:8px"><input type="radio" name="checkout_page_template" value="full_page" <?php checked( $page_tpl, 'full_page' ); ?>> <strong><?php esc_html_e( 'Full Page Template', 'paywallproject' ); ?></strong> — <?php esc_html_e( 'Replaces the content area with a two-column checkout and order summary.', 'paywallproject' ); ?></label>
						<label style="display:block;margin-top:8px"><input type="radio" name="checkout_page_template" value="standalone" <?php checked( $page_tpl, 'standalone' ); ?>> <strong><?php esc_html_e( 'Standalone Template', 'paywallproject' ); ?></strong> — <?php esc_html_e( 'Uses a focused checkout page with only the checkout form, order summary, site brand, and small footer.', 'paywallproject' ); ?></label>
						<label style="display:block;margin-top:8px"><input type="radio" name="checkout_page_template" value="standalone_full" <?php checked( $page_tpl, 'standalone_full' ); ?>> <strong><?php esc_html_e( 'Standalone Full Width Template', 'paywallproject' ); ?></strong> — <?php esc_html_e( 'Uses the focused standalone checkout shell with a single centered content column.', 'paywallproject' ); ?></label>
					</div>
				</div>
			</div>

			<p>
				<button class="ppaccess-button" type="submit"><?php esc_html_e( 'Save changes', 'paywallproject' ); ?></button>
			</p>
		</form>
		<?php
	}
}
