<?php
/**
 * Live checkout preview for the Checkout settings page.
 *
 * Renders an approximate, schematic mock of the storefront checkout shown above
 * the Checkout settings form. It deliberately does NOT reuse the frontend
 * CheckoutRenderer: the real form mounts Stripe.js (which cannot run in wp-admin)
 * and lives inside its own <form> with element IDs that would collide here. Instead
 * this duplicates the markup using the same component CSS classes (styled by the
 * enqueued paywall.css) so the preview visually mirrors the live checkout, while a
 * small amount of admin-only CSS handles the per-template arrangement and the live
 * show/hide toggling driven by the inline script.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin;

use PaywallProjectAccess\Container;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Support\CurrencyFormatter;

/**
 * Renders the live checkout preview shown on the Checkout settings page.
 *
 * @package PaywallProjectAccess\Admin
 */
final class CheckoutPreviewRenderer {

	/**
	 * Constructor.
	 *
	 * @param Container $container DI container.
	 */
	public function __construct( private readonly Container $container ) {}

	/**
	 * Render the live checkout preview.
	 *
	 * Reacts live to the four checkout options (style, payment element, form layout,
	 * page template) via the inline script, which toggles state classes on the root.
	 *
	 * @param string $mode         Saved checkout mode ('redirect' or 'inline').
	 * @param string $element_type Saved payment element type ('card' or 'payment').
	 * @param string $form_layout  Saved form layout ('default' or 'stepped').
	 * @param string $page_tpl     Saved page template slug.
	 */
	public function render( string $mode, string $element_type, string $form_layout, string $page_tpl ): void {
		$brand = trim( (string) get_bloginfo( 'name' ) );
		if ( '' === $brand ) {
			$brand = __( 'Your Site', 'paywallproject' );
		}
		// Mirror the standalone header: show the site logo when one is set, else the name.
		$logo_id  = (int) get_theme_mod( 'custom_logo' );
		$logo_img = $logo_id > 0 ? (string) wp_get_attachment_image( $logo_id, 'full', false, array( 'class' => 'ppaccess-co-logo-img' ) ) : '';

		// Use a real plan for the title / price when one exists, otherwise fall back to a sample.
		/** @var LevelRepository $levels */
		$levels = $this->container->get( LevelRepository::class );
		$all    = array_values( array_filter( $levels->all(), static fn( $l ) => ! $l->hidden_from_subscribe && $l->price > 0 ) );
		$all     = $all ?: $levels->all();
		$level   = $all[0] ?? null;

		if ( $level ) {
			$plan_name = $level->name;
			$price     = $this->format_money( (float) $level->price, (string) $level->currency );
			$interval  = (string) $level->interval;
		} else {
			$plan_name = __( 'Premium Membership', 'paywallproject' );
			$price     = '$10.00';
			$interval  = 'month';
		}
		$recurring    = $level ? (bool) $level->recurring : true;
		$interval_cnt = $level ? max( 1, (int) $level->interval_count ) : 1;
		// One-time / lifetime levels are not billed per interval, so show the bare price.
		$price_line = $recurring
			/* translators: 1: formatted price, 2: billing interval (e.g. month) */
			? sprintf( __( '%1$s / %2$s', 'paywallproject' ), $price, $interval )
			: $price;

		// Billing-frequency label (mirrors CheckoutRenderer::checkout_billing_label for the common cases).
		if ( $recurring ) {
			$billing_label = 1 === $interval_cnt
				/* translators: %s: billing interval (e.g. month) */
				? sprintf( __( 'Every %s', 'paywallproject' ), $interval )
				/* translators: 1: interval count, 2: interval unit (e.g. months) */
				: sprintf( __( 'Every %1$d %2$s', 'paywallproject' ), $interval_cnt, $interval . 's' );
		} else {
			$billing_label = __( 'Lifetime access', 'paywallproject' );
		}

		// "What's included" bullets — from the level description if set, else the same defaults the frontend uses.
		$items       = array( __( 'Access to protected content included in this level.', 'paywallproject' ) );
		$items[]     = $recurring
			? __( 'Renews automatically until canceled.', 'paywallproject' )
			: __( 'Access starts after checkout is complete.', 'paywallproject' );
		$plain_lines = array();
		if ( $level ) {
			$desc = trim( wp_strip_all_tags( (string) $level->description ) );
			if ( '' !== $desc ) {
				$all_lines   = array_values( array_filter( array_map( 'trim', (array) preg_split( '/\r\n|\r|\n/', $desc ) ) ) );
				$list_items  = array();
				foreach ( $all_lines as $line ) {
					if ( preg_match( '/^[-*]\s+(.+)/', $line, $m ) ) {
						$list_items[] = $m[1];
					} else {
						$plain_lines[] = $line;
					}
				}
				if ( ! empty( $list_items ) || ! empty( $plain_lines ) ) {
					$items = array_slice( $list_items, 0, 5 );
				}
			}
		}

		/* translators: %s: formatted price */
		$inline_btn = $recurring ? __( 'Subscribe', 'paywallproject' ) : sprintf( __( 'Pay %s', 'paywallproject' ), $price );

		// Redirect checkout ignores the inline page template, so force the default
		// chrome in that case — mirrors the JS effective-template logic on change.
		$effective_tpl = ( 'inline' === $mode && in_array( $page_tpl, array( 'full_page', 'standalone', 'standalone_full' ), true ) )
			? $page_tpl
			: 'default';

		// Big checkout heading text depends on the template (none for default, plan name for full page, "Checkout" for standalone).
		$title_checkout = __( 'Checkout', 'paywallproject' );
		if ( 'full_page' === $effective_tpl ) {
			$title_text = $plan_name;
		} elseif ( in_array( $effective_tpl, array( 'standalone', 'standalone_full' ), true ) ) {
			$title_text = $title_checkout;
		} else {
			$title_text = '';
		}

		$root_classes = sprintf(
			'is-mode-%s is-el-%s is-layout-%s is-tpl-%s',
			'inline' === $mode ? 'inline' : 'redirect',
			'payment' === $element_type ? 'payment' : 'card',
			'stepped' === $form_layout ? 'stepped' : 'default',
			$effective_tpl
		);
		?>
		<div class="ppaccess-card ppaccess-co-preview-card" style="margin-bottom:16px;padding:16px">
			<div style="margin-bottom:12px">
				<h3 style="margin:0 0 2px 0;font-size:14px"><?php esc_html_e( 'Live preview', 'paywallproject' ); ?></h3>
				<p class="description" style="margin:0;font-size:11px"><?php esc_html_e( 'This is an approximate preview that updates as you change the options below — it may not be 100% accurate. Card fields are mocked (the real form mounts Stripe) and heading fonts come from your theme. View the checkout on your site to see exactly how it will look.', 'paywallproject' ); ?></p>
			</div>

			<div class="ppaccess-co-preview <?php echo esc_attr( $root_classes ); ?>" data-ppaccess-checkout-preview
				data-plan="<?php echo esc_attr( $plan_name ); ?>"
				data-title-checkout="<?php echo esc_attr( $title_checkout ); ?>">

				<div class="ppaccess-co-canvas">
					<header class="ppaccess-co-brand">
						<?php if ( '' !== $logo_img ) : ?>
							<span class="ppaccess-co-logo"><?php echo wp_kses( $logo_img, \PaywallProjectAccess\Support\AllowedHtml::image() ); ?></span>
						<?php else : ?>
							<span class="ppaccess-co-brand-name"><?php echo esc_html( $brand ); ?></span>
						<?php endif; ?>
					</header>

					<div class="ppaccess-co-cols">
						<aside class="ppaccess-co-summary-pane">
							<?php $this->render_order_summary( $plan_name, $price, $billing_label, $items, $plain_lines ); ?>
						</aside>

						<main class="ppaccess-co-main-pane">
							<div class="ppaccess-subscribe ppaccess-co-subscribe">
								<h1 class="ppaccess-checkout-title ppaccess-co-title" data-ppaccess-preview-title style="<?php echo '' === $title_text ? 'display:none' : ''; ?>"><?php echo esc_html( $title_text ); ?></h1>

								<!-- Redirect: the visitor is sent to checkout.stripe.com. -->
								<div class="ppaccess-co-redirect">
									<p class="ppaccess-co-redirect-note"><?php esc_html_e( 'Clicking the button sends the visitor to checkout.stripe.com to complete payment, then returns them to your site.', 'paywallproject' ); ?></p>
									<button type="button" class="ppaccess-button ppaccess-subscribe-button"><?php esc_html_e( 'Continue to checkout', 'paywallproject' ); ?></button>
								</div>

								<!-- Inline / default (single-form) layout. -->
								<div class="ppaccess-co-flat">
									<h3 class="ppaccess-form-section"><?php esc_html_e( 'Contact info', 'paywallproject' ); ?></h3>
									<div class="ppaccess-form-grid">
										<div class="ppaccess-form-field">
											<label><?php esc_html_e( 'First Name', 'paywallproject' ); ?></label>
											<input type="text" disabled>
										</div>
										<div class="ppaccess-form-field">
											<label><?php esc_html_e( 'Last Name', 'paywallproject' ); ?></label>
											<input type="text" disabled>
										</div>
										<div class="ppaccess-form-field ppaccess-full">
											<label><?php esc_html_e( 'Email', 'paywallproject' ); ?> <span aria-hidden="true">*</span></label>
											<input type="email" disabled>
										</div>
									</div>
									<h3 class="ppaccess-form-section"><?php esc_html_e( 'Payment info', 'paywallproject' ); ?></h3>
									<div class="ppaccess-form-field">
										<label class="ppaccess-co-card-label"><?php esc_html_e( 'Card details', 'paywallproject' ); ?></label>
										<?php $this->render_payment_field( $brand ); ?>
									</div>
									<div class="ppaccess-order-total">
										<span><?php esc_html_e( 'Amount due', 'paywallproject' ); ?></span>
										<strong><?php echo esc_html( $price ); ?></strong>
									</div>
									<button type="button" class="ppaccess-button ppaccess-subscribe-button"><?php echo esc_html( $inline_btn ); ?></button>
								</div>

								<!-- Inline / stepped layout. Account complete, Payment active — the same
								     mid-checkout snapshot a visitor sees after entering their email. -->
								<div class="ppaccess-checkout-steps ppaccess-co-stepped">
									<section class="ppaccess-checkout-step is-complete">
										<header class="ppaccess-checkout-step-header">
											<span class="ppaccess-step-marker" aria-hidden="true">✓</span>
											<div>
												<h3><?php esc_html_e( 'Account', 'paywallproject' ); ?></h3>
												<p>you@example.com</p>
											</div>
											<button type="button" class="ppaccess-step-edit"><?php esc_html_e( 'Edit', 'paywallproject' ); ?></button>
										</header>
									</section>
									<section class="ppaccess-checkout-step is-active">
										<header class="ppaccess-checkout-step-header">
											<span class="ppaccess-step-marker" aria-hidden="true">2</span>
											<div>
												<h3><?php esc_html_e( 'Payment', 'paywallproject' ); ?></h3>
												<p><?php esc_html_e( 'Choose a payment method.', 'paywallproject' ); ?></p>
											</div>
										</header>
										<div class="ppaccess-checkout-step-body">
											<div class="ppaccess-payment-choice">
												<div class="ppaccess-payment-choice-top">
													<span class="ppaccess-payment-radio" aria-hidden="true"></span>
													<strong><?php esc_html_e( 'Credit / Debit Card', 'paywallproject' ); ?></strong>
													<span class="ppaccess-card-badges" aria-hidden="true">
														<span>Amex</span><span>Visa</span><span>MC</span>
													</span>
												</div>
												<div class="ppaccess-form-field">
													<?php $this->render_payment_field( $brand ); ?>
												</div>
											</div>
											<button type="button" class="ppaccess-button ppaccess-step-button"><?php esc_html_e( 'Continue', 'paywallproject' ); ?></button>
										</div>
									</section>
									<section class="ppaccess-checkout-step is-locked">
										<header class="ppaccess-checkout-step-header">
											<span class="ppaccess-step-marker" aria-hidden="true">3</span>
											<div>
												<h3><?php esc_html_e( 'Billing', 'paywallproject' ); ?></h3>
												<p><?php esc_html_e( 'Add the details required for this plan.', 'paywallproject' ); ?></p>
											</div>
										</header>
									</section>
									<section class="ppaccess-checkout-step is-locked">
										<header class="ppaccess-checkout-step-header">
											<span class="ppaccess-step-marker" aria-hidden="true">4</span>
											<div>
												<h3><?php esc_html_e( 'Review', 'paywallproject' ); ?></h3>
												<p><?php esc_html_e( 'Confirm your subscription.', 'paywallproject' ); ?></p>
											</div>
										</header>
									</section>
								</div>
							</div>
						</main>
					</div>

					<footer class="ppaccess-co-footer"><span>&copy; <?php echo esc_html( wp_date( 'Y' ) . ' ' . $brand ); ?></span></footer>
				</div>
			</div>
		</div>

		<?php
		\PaywallProjectAccess\Support\InlineAssets::style(
			<<<'PPACCESS_CSS'
			/* The preview reuses frontend component classes (steps, payment choice, order
			   summary, form fields) styled by paywall.css. These rules only handle the
			   admin-shell arrangement per template and the live show/hide toggling. */
			/* The frontend stylesheet (loaded so the preview matches the storefront)
			   also defines .ppaccess-form-row; re-assert the admin look for the settings
			   form below so it is not restyled. Higher specificity wins regardless of load order. */
			.ppaccess-admin .ppaccess-form-row { grid-template-columns: 200px minmax(0, 1fr); gap: 16px; padding: 12px 0; border-bottom: 1px solid #e5e7eb; align-items: start; }

			.ppaccess-co-preview { background: #e9ebef; border: 1px solid #dcdcde; border-radius: 8px; padding: 20px; overflow: hidden; }
			.ppaccess-co-preview * { box-sizing: border-box; }
			.ppaccess-co-canvas { max-width: 940px; margin: 0 auto; background: #fff; border-radius: 6px; overflow: hidden; box-shadow: 0 1px 3px rgba(0,0,0,.08); }
			.ppaccess-co-cols { display: grid; }
			.ppaccess-co-main-pane { padding: 40px clamp(20px, 4vw, 56px); min-width: 0; }
			.ppaccess-co-summary-pane { padding: 40px clamp(20px, 3vw, 40px); }

			/* Approximate the theme's serif headings shown on the storefront. */
			.ppaccess-co-preview .ppaccess-checkout-title,
			.ppaccess-co-preview .ppaccess-order-summary-panel h2,
			.ppaccess-co-preview .ppaccess-checkout-step-header h3 { font-family: Georgia, "Times New Roman", serif; }
			.ppaccess-co-title { font-size: 30px; font-weight: 700; margin: 0 0 24px; color: #151515; }
			.ppaccess-co-subscribe { max-width: 100%; margin: 0; }

			/* Disabled mock inputs should still look like real inputs, not greyed out. */
			.ppaccess-co-preview .ppaccess-form-field input:disabled { background: #fff; color: #1f2937; opacity: 1; cursor: default; }

			/* Mock card / payment field (Stripe mounts here on the real site). */
			.ppaccess-co-cc { display: flex; align-items: center; gap: 12px; color: #6b7280; font-size: 14px; }
			.ppaccess-co-cc-icon { width: 26px; height: 18px; border-radius: 3px; background: linear-gradient(135deg,#dbe3ef,#c3cede); flex: 0 0 auto; }
			.ppaccess-co-cc-num { flex: 1 1 auto; }
			.ppaccess-co-cc-meta { color: #9ca3af; }
			/* Payment Element mock — Stripe's tabbed multi-method form. */
			.ppaccess-co-pe { display: flex; flex-direction: column; gap: 14px; }
			.ppaccess-co-pe-tabs { display: flex; gap: 8px; }
			.ppaccess-co-pe-tab { flex: 1 1 0; min-width: 0; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 5px; padding: 9px 4px; border: 1px solid #e6e6e6; border-radius: 7px; background: #fff; color: #30313d; font-size: 11px; line-height: 1.1; text-align: center; }
			.ppaccess-co-pe-tab.is-selected { border: 2px solid #2454c6; color: #2454c6; font-weight: 600; }
			.ppaccess-co-pe-tab-label { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; max-width: 100%; }
			.ppaccess-co-pe-more { flex: 0 0 32px; color: #6b7280; font-size: 13px; }
			.ppaccess-co-pe-ico { width: 26px; height: 18px; border-radius: 3px; flex: 0 0 auto; background: #e5e7eb; }
			.ppaccess-co-pe-ico-card { background: #2454c6; box-shadow: inset 0 5px 0 -3px #fff, inset 0 -6px 0 -5px rgba(255,255,255,.7); }
			.ppaccess-co-pe-ico-applepay { background: #000; }
			.ppaccess-co-pe-ico-cashapp { background: #00d54b; }
			.ppaccess-co-pe-ico-pix { background: #32bcad; border-radius: 4px; transform: rotate(45deg); width: 16px; height: 16px; }

			.ppaccess-co-pe-fields { display: flex; flex-wrap: wrap; gap: 12px; }
			.ppaccess-co-pe-field { display: flex; flex-direction: column; gap: 6px; min-width: 0; }
			.ppaccess-co-pe-field > label { font-size: 13px; font-weight: 500; color: #30313d; }
			.ppaccess-co-pe-num { flex: 2 1 200px; }
			.ppaccess-co-pe-exp { flex: 1 1 110px; }
			.ppaccess-co-pe-cvc { flex: 1 1 110px; }
			.ppaccess-co-pe-full { flex: 1 1 100%; }
			.ppaccess-co-pe-input { display: flex; align-items: center; gap: 8px; padding: 10px 12px; border: 1px solid #d1d5db; border-radius: 6px; background: #fff; color: #9ca3af; font-size: 14px; min-height: 40px; }
			.ppaccess-co-pe-input .ph { flex: 1 1 auto; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
			.ppaccess-co-pe-select .ph { color: #30313d; }
			.ppaccess-co-pe-caret { color: #6b7280; }
			.ppaccess-co-pe-cvcico { width: 24px; height: 15px; border: 1px solid #d1d5db; border-radius: 2px; flex: 0 0 auto; }
			.ppaccess-co-pe-brands { display: inline-flex; gap: 3px; flex: 0 0 auto; }
			.ppaccess-co-pe-brands span { width: 26px; height: 16px; border-radius: 2px; display: inline-flex; align-items: center; justify-content: center; font-size: 7px; font-weight: 800; color: #fff; letter-spacing: .3px; }
			.ppaccess-co-pe-brands .b-visa { background: #1a1f71; }
			.ppaccess-co-pe-brands .b-mc { background: linear-gradient(90deg,#eb001b 0 50%,#f79e1b 50% 100%); }
			.ppaccess-co-pe-brands .b-amex { background: #2e77bb; }
			.ppaccess-co-pe-mandate { margin: 0; font-size: 12px; color: #6b7280; line-height: 1.45; }

			/* Brand + footer chrome (standalone templates only). */
			.ppaccess-co-brand { display: none; padding: 28px clamp(20px, 4vw, 56px) 0; }
			.ppaccess-co-brand-name { font-family: Georgia, "Times New Roman", serif; font-size: 22px; font-weight: 700; color: #151515; }
			.ppaccess-co-logo { display: inline-flex; }
			.ppaccess-co-logo-img { display: block; width: auto; max-width: 160px; max-height: 52px; }
			.ppaccess-co-footer { display: none; padding: 18px clamp(20px, 4vw, 56px) 28px; color: #6b7280; font-size: 12px; }

			/* Redirect block (shown only in redirect mode). */
			.ppaccess-co-redirect { display: none; }
			.ppaccess-co-redirect-note { margin: 0 0 16px; padding: 14px 16px; background: #f0f9ff; border: 1px solid #bae6fd; border-radius: 6px; color: #075985; font-size: 14px; line-height: 1.5; }

			/* ---------- Template arrangement ---------- */
			/* Default: single centered column, no summary / brand / footer. */
			.ppaccess-co-preview.is-tpl-default .ppaccess-co-summary-pane { display: none; }
			.ppaccess-co-preview.is-tpl-default .ppaccess-co-main-pane { max-width: 640px; margin: 0 auto; }

			/* Full page + standalone: two columns, form left, summary right (tinted). */
			.ppaccess-co-preview.is-tpl-full_page .ppaccess-co-cols,
			.ppaccess-co-preview.is-tpl-standalone .ppaccess-co-cols { grid-template-columns: minmax(0,1fr) minmax(280px, 34%); }
			.ppaccess-co-preview.is-tpl-full_page .ppaccess-co-summary-pane,
			.ppaccess-co-preview.is-tpl-standalone .ppaccess-co-summary-pane { order: 2; background: #f5f4ef; border-left: 1px solid #e2ded6; }

			/* Standalone (focused): brand header + footer. */
			.ppaccess-co-preview.is-tpl-standalone .ppaccess-co-brand,
			.ppaccess-co-preview.is-tpl-standalone .ppaccess-co-footer,
			.ppaccess-co-preview.is-tpl-standalone_full .ppaccess-co-brand,
			.ppaccess-co-preview.is-tpl-standalone_full .ppaccess-co-footer { display: block; }

			/* Standalone full width: brand centered, summary stacked on top, single column. */
			.ppaccess-co-preview.is-tpl-standalone_full .ppaccess-co-canvas { background: #f7f7f5; }
			.ppaccess-co-preview.is-tpl-standalone_full .ppaccess-co-brand { text-align: center; }
			.ppaccess-co-preview.is-tpl-standalone_full .ppaccess-co-footer { text-align: center; }
			.ppaccess-co-preview.is-tpl-standalone_full .ppaccess-co-cols { max-width: 680px; margin: 0 auto; }
			.ppaccess-co-preview.is-tpl-standalone_full .ppaccess-co-summary-pane { order: -1; padding-bottom: 0; }
			.ppaccess-co-preview.is-tpl-standalone_full .ppaccess-co-summary-pane .ppaccess-order-summary-panel { background: #fff; border: 1px solid #e6e3dc; border-radius: 4px; padding: 24px; width: 100%; }
			.ppaccess-co-preview.is-tpl-standalone_full .ppaccess-co-main-pane { padding-top: 24px; }

			/* The inline "amount due" row is replaced by the summary panel when one is shown. */
			.ppaccess-co-preview:not(.is-tpl-default) .ppaccess-order-total { display: none; }

			/* ---------- Mode: redirect vs inline ---------- */
			.ppaccess-co-preview.is-mode-redirect .ppaccess-co-flat,
			.ppaccess-co-preview.is-mode-redirect .ppaccess-co-stepped,
			.ppaccess-co-preview.is-mode-redirect .ppaccess-co-title { display: none; }
			.ppaccess-co-preview.is-mode-redirect .ppaccess-co-redirect { display: block; }

			/* ---------- Form layout: default (flat) vs stepped ---------- */
			.ppaccess-co-flat { display: none; }
			.ppaccess-co-stepped { display: none; }
			.ppaccess-co-preview.is-mode-inline.is-layout-default .ppaccess-co-flat { display: block; }
			.ppaccess-co-preview.is-mode-inline.is-layout-stepped .ppaccess-co-stepped { display: flex; }

			/* ---------- Payment element: card vs Payment Element ---------- */
			.ppaccess-co-pay-multi { display: none; }
			.ppaccess-co-preview.is-el-payment .ppaccess-co-pay-card { display: none; }
			.ppaccess-co-preview.is-el-payment .ppaccess-co-pay-multi { display: block; }
			/* The "Card details" label only applies to the classic card element. */
			.ppaccess-co-preview.is-el-payment .ppaccess-co-card-label { display: none; }

			@media (max-width: 782px) {
				.ppaccess-co-preview.is-tpl-full_page .ppaccess-co-cols,
				.ppaccess-co-preview.is-tpl-standalone .ppaccess-co-cols { grid-template-columns: 1fr; }
				.ppaccess-co-preview.is-tpl-full_page .ppaccess-co-summary-pane,
				.ppaccess-co-preview.is-tpl-standalone .ppaccess-co-summary-pane { order: 2; border-left: 0; border-top: 1px solid #e2ded6; }
			}
			PPACCESS_CSS
		);
		?>

		<?php
		\PaywallProjectAccess\Support\InlineAssets::script(
			<<<'PPACCESS_JS'
		// Drive the live preview from the four checkout option radios. Inlined here
		// (rather than in an enqueued file) so it can never be served stale from cache.
		(function () {
			function init() {
			var preview = document.querySelector('[data-ppaccess-checkout-preview]');
			if (!preview) { return; }

			function radioValue(name, fallback) {
				var el = document.querySelector('input[name="' + name + '"]:checked');
				return el ? el.value : fallback;
			}

			function applyPreview() {
				var mode = radioValue('stripe_checkout_mode', 'redirect') === 'inline' ? 'inline' : 'redirect';
				var el = radioValue('stripe_element_type', 'card') === 'payment' ? 'payment' : 'card';
				var layout = radioValue('checkout_form_layout', 'default') === 'stepped' ? 'stepped' : 'default';
				var tpl = radioValue('checkout_page_template', 'default');
				if (['full_page', 'standalone', 'standalone_full'].indexOf(tpl) === -1) { tpl = 'default'; }

				// Redirect checkout ignores the inline page template chrome.
				var effectiveTpl = mode === 'redirect' ? 'default' : tpl;

				preview.className = preview.className
					.replace(/\bis-(mode|el|layout|tpl)-[\w]+/g, '')
					.replace(/\s+/g, ' ')
					.trim();
				preview.classList.add('is-mode-' + mode, 'is-el-' + el, 'is-layout-' + layout, 'is-tpl-' + effectiveTpl);

				// Big heading text follows the template: none (default), plan name
				// (full page), or "Checkout" (standalone). Hidden entirely in redirect.
				var title = preview.querySelector('[data-ppaccess-preview-title]');
				if (title) {
					if (effectiveTpl === 'full_page') {
						title.textContent = preview.getAttribute('data-plan') || '';
						title.style.display = '';
					} else if (effectiveTpl === 'standalone' || effectiveTpl === 'standalone_full') {
						title.textContent = preview.getAttribute('data-title-checkout') || 'Checkout';
						title.style.display = '';
					} else {
						title.style.display = 'none';
					}
				}
			}

			['stripe_checkout_mode', 'stripe_element_type', 'checkout_form_layout', 'checkout_page_template'].forEach(function (name) {
				document.querySelectorAll('input[name="' + name + '"]').forEach(function (input) {
					input.addEventListener('change', applyPreview);
				});
			});
			applyPreview();
			}

			// The radios live in the form rendered below this script, so wait for the
			// full DOM before querying for them.
			if (document.readyState === 'loading') {
				document.addEventListener('DOMContentLoaded', init);
			} else {
				init();
			}
		})();
		PPACCESS_JS
		);
		?>
		<?php
	}

	/**
	 * Render the mocked payment field — both the classic card element and the
	 * Payment Element variants, using the real frontend wrapper classes. CSS shows
	 * whichever matches the selected payment element. Stripe mounts here for real;
	 * the Payment Element markup below is a static mock of Stripe's tabbed form.
	 *
	 * @param string $brand Site/brand name, shown in the Payment Element mandate line.
	 */
	private function render_payment_field( string $brand ): void {
		// Representative express/method tabs Stripe shows (varies by browser & region).
		$tabs = array(
			array( 'card', __( 'Card', 'paywallproject' ), true ),
			array( 'applepay', __( 'Apple Pay', 'paywallproject' ), false ),
			array( 'cashapp', __( 'Cash App Pay', 'paywallproject' ), false ),
			array( 'pix', __( 'Pix', 'paywallproject' ), false ),
		);
		?>
		<div class="ppaccess-card-element ppaccess-co-cc ppaccess-co-pay-card" aria-hidden="true">
			<span class="ppaccess-co-cc-icon"></span>
			<span class="ppaccess-co-cc-num"><?php esc_html_e( 'Card number', 'paywallproject' ); ?></span>
			<span class="ppaccess-co-cc-meta">MM / YY</span>
			<span class="ppaccess-co-cc-meta">CVC</span>
		</div>
		<div class="ppaccess-payment-element ppaccess-co-pe ppaccess-co-pay-multi" aria-hidden="true">
			<div class="ppaccess-co-pe-tabs">
				<?php foreach ( $tabs as [ $key, $label, $selected ] ) : ?>
					<div class="ppaccess-co-pe-tab <?php echo $selected ? 'is-selected' : ''; ?>">
						<span class="ppaccess-co-pe-ico ppaccess-co-pe-ico-<?php echo esc_attr( $key ); ?>"></span>
						<span class="ppaccess-co-pe-tab-label"><?php echo esc_html( $label ); ?></span>
					</div>
				<?php endforeach; ?>
				<div class="ppaccess-co-pe-tab ppaccess-co-pe-more" aria-hidden="true">&#9662;</div>
			</div>

			<div class="ppaccess-co-pe-fields">
				<div class="ppaccess-co-pe-field ppaccess-co-pe-num">
					<label><?php esc_html_e( 'Card number', 'paywallproject' ); ?></label>
					<div class="ppaccess-co-pe-input">
						<span class="ph">1234 1234 1234 1234</span>
						<span class="ppaccess-co-pe-brands">
							<span class="b-visa">VISA</span><span class="b-mc"></span><span class="b-amex">AE</span>
						</span>
					</div>
				</div>
				<div class="ppaccess-co-pe-field ppaccess-co-pe-exp">
					<label><?php esc_html_e( 'Expiration date', 'paywallproject' ); ?></label>
					<div class="ppaccess-co-pe-input"><span class="ph">MM / YY</span></div>
				</div>
				<div class="ppaccess-co-pe-field ppaccess-co-pe-cvc">
					<label><?php esc_html_e( 'Security code', 'paywallproject' ); ?></label>
					<div class="ppaccess-co-pe-input"><span class="ph">CVC</span><span class="ppaccess-co-pe-cvcico"></span></div>
				</div>
			</div>

			<div class="ppaccess-co-pe-field ppaccess-co-pe-full">
				<label><?php esc_html_e( 'Country', 'paywallproject' ); ?></label>
				<div class="ppaccess-co-pe-input ppaccess-co-pe-select"><span class="ph"><?php esc_html_e( 'United States', 'paywallproject' ); ?></span><span class="ppaccess-co-pe-caret">&#9662;</span></div>
			</div>

			<p class="ppaccess-co-pe-mandate">
				<?php
				printf(
					/* translators: %s: site / brand name */
					esc_html__( 'By providing your card information, you allow %s to charge your card for future payments in accordance with their terms.', 'paywallproject' ),
					esc_html( $brand )
				);
				?>
			</p>
		</div>
		<?php
	}

	/**
	 * Render the order-summary panel using the real frontend markup/classes.
	 *
	 * @param string   $plan_name     Plan display name.
	 * @param string   $price         Formatted price (the "due today" amount).
	 * @param string   $billing_label Billing-frequency label (e.g. "Every month").
	 * @param string[] $items         "What's included" checklist items (from `-` list lines).
	 * @param string[] $plain_lines   Plain-text description lines (no checkmark icon).
	 */
	private function render_order_summary( string $plan_name, string $price, string $billing_label, array $items, array $plain_lines = array() ): void {
		?>
		<div class="ppaccess-order-summary-panel">
			<p class="ppaccess-order-summary-kicker"><?php esc_html_e( 'Your subscription', 'paywallproject' ); ?></p>
			<h2><?php echo esc_html( $plan_name ); ?></h2>
			<div class="ppaccess-order-summary-line">
				<span><?php esc_html_e( 'Due today:', 'paywallproject' ); ?></span>
				<strong><?php echo esc_html( $price ); ?></strong>
			</div>
			<div class="ppaccess-order-summary-line">
				<span><?php esc_html_e( 'Billing', 'paywallproject' ); ?></span>
				<strong><?php echo esc_html( $billing_label ); ?></strong>
			</div>
			<?php if ( ! empty( $plain_lines ) || ! empty( $items ) ) : ?>
				<div class="ppaccess-order-summary-includes">
					<p><?php esc_html_e( "What's included:", 'paywallproject' ); ?></p>
					<?php foreach ( $plain_lines as $line ) : ?>
						<p class="ppaccess-order-summary-plain"><?php echo esc_html( $line ); ?></p>
					<?php endforeach; ?>
					<?php if ( ! empty( $items ) ) : ?>
						<ul>
							<?php foreach ( $items as $item ) : ?>
								<li><?php echo esc_html( $item ); ?></li>
							<?php endforeach; ?>
						</ul>
					<?php endif; ?>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Format a monetary amount using the site currency formatter.
	 *
	 * @param float  $amount   Amount to format.
	 * @param string $currency ISO currency code.
	 * @return string Formatted money string.
	 */
	private function format_money( float $amount, string $currency ): string {
		/** @var CurrencyFormatter $formatter */
		$formatter = $this->container->get( CurrencyFormatter::class );

		return $formatter->format( $amount, $currency );
	}
}
