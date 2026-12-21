<?php
/**
 * Checkout markup renderer for subscription shortcodes.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Frontend;

use PaywallProjectAccess\Database\DatabasePruner;
use PaywallProjectAccess\Integrations\Minilytics\Tracker as MinilyticsTracker;
use PaywallProjectAccess\Subscriptions\CheckoutLeads;
use PaywallProjectAccess\Subscriptions\FormFields;
use PaywallProjectAccess\Support\CurrencyFormatter;
use PaywallProjectAccess\Support\Settings;

/**
 * Renders checkout markup for subscription shortcodes.
 *
 * @package PaywallProjectAccess\Frontend
 */
final class CheckoutRenderer {

	/**
	 * Coupon code to prefill in the form being rendered.
	 *
	 * @var string
	 */
	private string $prefill_coupon = '';

	/**
	 * Email a reminder link fills in for a signed-out reader.
	 *
	 * @var string
	 */
	private string $prefill_email = '';

	/**
	 * Constructor.
	 *
	 * @param Settings               $settings          Plugin settings.
	 * @param CurrencyFormatter|null $currency_formatter Optional currency formatter.
	 */
	public function __construct(
		private readonly Settings $settings,
		private readonly ?CurrencyFormatter $currency_formatter = null
	) {}

	/**
	 * Render the full-page checkout layout as a string.
	 *
	 * @param object $level          Subscription level object.
	 * @param string $mode           Checkout mode ('inline' or 'redirect').
	 * @param string $layout         Form layout ('default' or 'stepped').
	 * @param bool   $logged_in      Whether the visitor is logged in.
	 * @param int    $source_post_id ID of the post that triggered the paywall.
	 * @param string $template       Checkout template name.
	 * @param string $prefill_coupon Coupon code to prefill.
	 * @return string Rendered HTML.
	 */
	public function render_full_page_checkout( $level, string $mode, string $layout, bool $logged_in, int $source_post_id, string $template = 'full_page', string $prefill_coupon = '' ): string {
		$template_class = 'ppaccess-subscribe--template-full_page';
		ob_start();
		try {
			?>
		<section class="ppaccess-subscribe ppaccess-subscribe--layout-<?php echo esc_attr( $layout ); ?> <?php echo esc_attr( $template_class ); ?>" data-level="<?php echo esc_attr( $level->slug ); ?>" data-mode="<?php echo esc_attr( $mode ); ?>" data-layout="<?php echo esc_attr( $layout ); ?>" data-template="<?php echo esc_attr( $template ); ?>">
			<div class="ppaccess-checkout-fullpage">
				<div class="ppaccess-checkout-main">
					<div class="ppaccess-checkout-form-wrap">
						<h1 class="ppaccess-checkout-title"><?php echo esc_html( in_array( $template, array( 'standalone', 'standalone_full' ), true ) ? __( 'Checkout', 'paywallproject' ) : $level->name ); ?></h1>
						<?php $this->render_subscribe_form( $level, $mode, $layout, $logged_in, $source_post_id, $prefill_coupon ); ?>
					</div>
				</div>
				<aside class="ppaccess-checkout-summary" aria-label="<?php esc_attr_e( 'Order summary', 'paywallproject' ); ?>">
					<?php $this->render_checkout_order_summary( $level ); ?>
				</aside>
			</div>
		</section>
			<?php
		} finally {
			$html = (string) ob_get_clean();
		}
		return $html;
	}

	/**
	 * Output a complete standalone HTML document for the checkout page.
	 *
	 * @param object $level          Subscription level object.
	 * @param string $mode           Checkout mode.
	 * @param string $layout         Form layout.
	 * @param bool   $logged_in      Whether the visitor is logged in.
	 * @param int    $source_post_id ID of the post that triggered the paywall.
	 * @param string $template       Checkout template name.
	 * @param string $prefill_coupon Coupon code to prefill.
	 */
	public function render_standalone_checkout_document( $level, string $mode, string $layout, bool $logged_in, int $source_post_id, string $template, string $prefill_coupon = '' ): void {
		$is_full_width = 'standalone_full' === $template;
		$page_class    = 'ppaccess-standalone-page';
		$body_class    = 'ppaccess-checkout-standalone-body';
		if ( $is_full_width ) {
			$page_class .= ' ppaccess-standalone-page--full';
			$body_class .= ' ppaccess-checkout-standalone-full-body';
		}
		status_header( 200 );
		?>
		<!doctype html>
		<html <?php language_attributes(); ?>>
		<head>
			<meta charset="<?php bloginfo( 'charset' ); ?>">
			<meta name="viewport" content="width=device-width, initial-scale=1">
		<?php wp_head(); ?>
		</head>
		<body <?php body_class( $body_class ); ?>>
		<?php if ( function_exists( 'wp_body_open' ) ) : ?>
				<?php wp_body_open(); ?>
			<?php endif; ?>
			<div class="<?php echo esc_attr( $page_class ); ?>">
				<div class="ppaccess-standalone-left">
					<header class="ppaccess-standalone-header">
					<?php $this->render_standalone_brand(); ?>
					</header>
					<main class="ppaccess-standalone-main">
					<?php if ( $is_full_width ) : ?>
							<div class="ppaccess-standalone-single-column">
								<div class="ppaccess-standalone-inline-summary">
									<?php $this->render_checkout_order_summary( $level ); ?>
								</div>
								<?php $this->render_standalone_checkout_section( $level, $mode, $layout, $logged_in, $source_post_id, $template, $prefill_coupon ); ?>
							</div>
						<?php else : ?>
							<?php $this->render_standalone_checkout_section( $level, $mode, $layout, $logged_in, $source_post_id, $template, $prefill_coupon ); ?>
						<?php endif; ?>
					</main>
					<footer class="ppaccess-standalone-footer">
						<span>&copy; <?php echo esc_html( trim( wp_date( 'Y' ) . ' ' . get_bloginfo( 'name' ) ) ); ?></span>
					</footer>
				</div>
			<?php if ( ! $is_full_width ) : ?>
					<aside class="ppaccess-standalone-summary" aria-label="<?php esc_attr_e( 'Order summary', 'paywallproject' ); ?>">
						<?php $this->render_checkout_order_summary( $level ); ?>
					</aside>
				<?php endif; ?>
			</div>
		<?php wp_footer(); ?>
		</body>
		</html>
		<?php
	}

	/**
	 * Render the site logo / brand link inside the standalone checkout header.
	 */
	private function render_standalone_brand(): void {
		$site_name      = trim( (string) get_bloginfo( 'name' ) );
		$home_url       = home_url( '/' );
		$custom_logo_id = (int) get_theme_mod( 'custom_logo' );
		$brand_text     = '' !== $site_name ? $site_name : __( 'Home', 'paywallproject' );
		$label          = sprintf(
		/* translators: %s: site name */
			__( 'Go to %s home', 'paywallproject' ),
			$brand_text
		);
		?>
		<div class="ppaccess-standalone-brand">
			<a class="ppaccess-standalone-brand-link" href="<?php echo esc_url( $home_url ); ?>" aria-label="<?php echo esc_attr( $label ); ?>">
			<?php if ( $custom_logo_id > 0 ) : ?>
					<span class="ppaccess-standalone-logo">
						<?php echo wp_get_attachment_image( $custom_logo_id, 'full', false, array( 'class' => 'ppaccess-standalone-logo-img' ) ); ?>
					</span>
				<?php else : ?>
					<span class="ppaccess-standalone-site-title"><?php echo esc_html( $brand_text ); ?></span>
				<?php endif; ?>
			</a>
		</div>
		<?php
	}

	/**
	 * Render the inner checkout section used inside the standalone document.
	 *
	 * @param object $level          Subscription level object.
	 * @param string $mode           Checkout mode.
	 * @param string $layout         Form layout.
	 * @param bool   $logged_in      Whether the visitor is logged in.
	 * @param int    $source_post_id ID of the post that triggered the paywall.
	 * @param string $template       Checkout template name.
	 * @param string $prefill_coupon Coupon code to prefill.
	 */
	private function render_standalone_checkout_section( $level, string $mode, string $layout, bool $logged_in, int $source_post_id, string $template, string $prefill_coupon = '' ): void {
		$template_class = 'ppaccess-subscribe--template-standalone';
		if ( 'standalone_full' === $template ) {
			$template_class .= ' ppaccess-subscribe--template-standalone_full';
		}
		?>
		<section class="ppaccess-subscribe ppaccess-subscribe--layout-<?php echo esc_attr( $layout ); ?> <?php echo esc_attr( $template_class ); ?>" data-level="<?php echo esc_attr( $level->slug ); ?>" data-mode="<?php echo esc_attr( $mode ); ?>" data-layout="<?php echo esc_attr( $layout ); ?>" data-template="<?php echo esc_attr( $template ); ?>">
			<div class="ppaccess-standalone-form-wrap">
				<h1 class="ppaccess-checkout-title"><?php esc_html_e( 'Checkout', 'paywallproject' ); ?></h1>
			<?php $this->render_subscribe_form( $level, $mode, $layout, $logged_in, $source_post_id, $prefill_coupon ); ?>
			</div>
		</section>
		<?php
	}

	/**
	 * Data attributes for a level limited by postal code, or empty.
	 *
	 * @param object $level Subscription level object.
	 * @return string Escaped attribute markup with a leading space.
	 */
	private function postal_code_attributes( $level ): string {
		if ( ! $level instanceof \PaywallProjectAccess\Domain\Level || ! \PaywallProjectAccess\Subscriptions\PostalCodePolicy::restricts( $level ) ) {
			return '';
		}
		return \PaywallProjectAccess\Subscriptions\PostalCodePolicy::form_attributes(
			$level,
			\PaywallProjectAccess\Subscriptions\PostalCodePolicy::alternative( $level, new \PaywallProjectAccess\Subscriptions\LevelRepository(), $this->settings )
		);
	}

	/**
	 * Tell the reader which addresses a postal-code-limited level is for, and
	 * ask for their postal code before the rest of the form.
	 *
	 * The postal-code step is markup the script reveals: it hides the form
	 * until the code is checked, so nobody fills in a whole checkout only to be
	 * refused at the end. Without the script the step stays hidden and the
	 * plain form works as before; the server checks the code either way.
	 *
	 * @param object $level   Subscription level object.
	 * @param string $form_id ID of the form the step stands in front of.
	 * @return void
	 */
	private function render_postal_code_notice( $level, string $form_id ): void {
		if ( ! $level instanceof \PaywallProjectAccess\Domain\Level ) {
			return;
		}
		$notice = \PaywallProjectAccess\Subscriptions\PostalCodePolicy::notice_for( $level );
		if ( '' === $notice ) {
			return;
		}
		$input_id = $form_id . '-postal-gate';
		?>
		<p class="ppaccess-free-intro ppaccess-postal-intro"><?php echo esc_html( $notice ); ?></p>
		<div class="ppaccess-postal-gate" data-postal-gate-for="<?php echo esc_attr( $form_id ); ?>" hidden>
			<label for="<?php echo esc_attr( $input_id ); ?>"><?php esc_html_e( 'Delivery postal code', 'paywallproject' ); ?></label>
			<div class="ppaccess-postal-gate__row">
				<input type="text" id="<?php echo esc_attr( $input_id ); ?>" autocomplete="shipping postal-code" data-postal-gate-input>
				<button type="button" class="ppaccess-button" data-postal-gate-check><?php esc_html_e( 'Check', 'paywallproject' ); ?></button>
			</div>
			<div class="ppaccess-postal-gate__refused" role="alert" data-postal-gate-refused hidden></div>
		</div>
		<p class="ppaccess-postal-gate__ok" data-postal-gate-ok="<?php echo esc_attr( $form_id ); ?>" hidden>
			<?php esc_html_e( 'Delivering to', 'paywallproject' ); ?> <strong data-postal-gate-value></strong>
			<button type="button" class="ppaccess-link-button" data-postal-gate-change><?php esc_html_e( 'Change', 'paywallproject' ); ?></button>
		</p>
		<?php
	}

	/**
	 * Render the sign-up form for a level that costs nothing.
	 *
	 * The same fields the level's Subscribe form is configured with, minus
	 * everything to do with paying. It lives here rather than beside the
	 * shortcode so that the full-page and standalone chrome can render it too:
	 * a free plan is still a checkout as far as the reader is concerned, and
	 * dropping them onto a bare form when every paid plan opens a designed
	 * checkout page looks like a different site.
	 *
	 * @param object $level          Subscription level object.
	 * @param bool   $logged_in      Whether the visitor is logged in.
	 * @param int    $source_post_id ID of the post that triggered the paywall.
	 * @return void
	 */
	public function render_free_signup_form( $level, bool $logged_in, int $source_post_id ): void {
		$current_user = $logged_in ? wp_get_current_user() : null;

		$ff            = (array) $level->form_fields;
		$show_first    = FormFields::is_visible( $ff, 'first_name' );
		$req_first     = FormFields::is_required( $ff, 'first_name' );
		$show_last     = FormFields::is_visible( $ff, 'last_name' );
		$req_last      = FormFields::is_required( $ff, 'last_name' );
		$show_phone    = FormFields::is_visible( $ff, 'phone' );
		$req_phone     = FormFields::is_required( $ff, 'phone' );
		$show_company  = FormFields::is_visible( $ff, 'company' );
		$req_company   = FormFields::is_required( $ff, 'company' );
		$show_address  = FormFields::is_visible( $ff, 'address' );
		$req_address   = FormFields::is_required( $ff, 'address' );
		$show_shipping = FormFields::is_visible( $ff, 'shipping' );
		$req_shipping  = FormFields::is_required( $ff, 'shipping' );
		$has_profile   = $show_first || $show_last || $show_phone || $show_company || $show_address || $show_shipping;

		// A level that names email domains is open only to those addresses, and
		// the reader has to confirm the one they typed before it is granted.
		$domain_required = \PaywallProjectAccess\Registration\LevelDomainPolicy::restricts( $level );

		// What the level asks a new reader for: their own password, and/or a
		// code emailed to them to confirm the address before the account is
		// created. A domain-restricted level always asks for the code.
		$ask_password = ! $logged_in && \PaywallProjectAccess\Registration\FreeSignupPolicy::asks_password( $level );
		$ask_code     = ! $logged_in && \PaywallProjectAccess\Registration\FreeSignupPolicy::requires_code( $level );
		$postal_attrs = $this->postal_code_attributes( $level );
		?>
		<?php if ( $domain_required && ! $logged_in ) : ?>
			<p class="ppaccess-free-intro">
				<?php echo esc_html( \PaywallProjectAccess\Registration\LevelDomainPolicy::notice_for( $level ) ); ?>
			</p>
		<?php endif; ?>
		<?php $this->render_postal_code_notice( $level, 'ppaccess-claim-free' ); ?>
		<form id="ppaccess-claim-free" data-level="<?php echo esc_attr( $level->slug ); ?>"<?php echo $domain_required ? ' data-domain-required="1"' : ''; ?><?php echo $ask_code ? ' data-otp-required="1"' : ''; ?><?php echo $postal_attrs; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in PostalCodePolicy::form_attributes(). ?>>
			<?php if ( $source_post_id > 0 ) : ?>
				<input type="hidden" name="source_post_id" value="<?php echo esc_attr( (string) $source_post_id ); ?>">
			<?php endif; ?>
		<?php if ( $logged_in && ! $has_profile ) : ?>
				<p><?php esc_html_e( 'Click below to add this free plan to your account.', 'paywallproject' ); ?></p>
			<?php else : ?>
				<div class="ppaccess-form-grid">
				<?php if ( $show_first ) : ?>
						<div class="ppaccess-form-field">
							<label for="ppaccess-free-first"><?php esc_html_e( 'First name', 'paywallproject' ); ?> <?php echo $req_first ? '<span aria-hidden="true">*</span>' : ''; ?></label>
							<input id="ppaccess-free-first" type="text" name="first_name" autocomplete="given-name" value="<?php echo esc_attr( $current_user ? $current_user->first_name : '' ); ?>" <?php echo $req_first ? 'required' : ''; ?>>
						</div>
					<?php endif; ?>
				<?php if ( $show_last ) : ?>
						<div class="ppaccess-form-field">
							<label for="ppaccess-free-last"><?php esc_html_e( 'Last name', 'paywallproject' ); ?> <?php echo $req_last ? '<span aria-hidden="true">*</span>' : ''; ?></label>
							<input id="ppaccess-free-last" type="text" name="last_name" autocomplete="family-name" value="<?php echo esc_attr( $current_user ? $current_user->last_name : '' ); ?>" <?php echo $req_last ? 'required' : ''; ?>>
						</div>
					<?php endif; ?>
				<?php if ( ! $logged_in ) : ?>
						<div class="ppaccess-form-field ppaccess-full">
							<label for="ppaccess-free-email"><?php esc_html_e( 'Email', 'paywallproject' ); ?> <span aria-hidden="true">*</span></label>
							<input id="ppaccess-free-email" type="email" name="email" required autocomplete="email">
						</div>
					<?php endif; ?>
				<?php if ( $ask_password ) : ?>
						<div class="ppaccess-form-field ppaccess-full" data-ppaccess-free-password>
							<label for="ppaccess-free-password"><?php esc_html_e( 'Password', 'paywallproject' ); ?> <span aria-hidden="true">*</span></label>
							<input id="ppaccess-free-password" type="password" name="password" required minlength="<?php echo esc_attr( (string) \PaywallProjectAccess\Registration\FreeSignupPolicy::MIN_PASSWORD_LENGTH ); ?>" autocomplete="new-password">
							<p class="ppaccess-muted">
								<?php
								printf(
									/* translators: %d: minimum number of characters. */
									esc_html__( 'At least %d characters.', 'paywallproject' ),
									(int) \PaywallProjectAccess\Registration\FreeSignupPolicy::MIN_PASSWORD_LENGTH
								);
								?>
							</p>
						</div>
					<?php endif; ?>
				<?php if ( $show_phone ) : ?>
						<div class="ppaccess-form-field">
							<label for="ppaccess-free-phone"><?php esc_html_e( 'Phone number', 'paywallproject' ); ?> <?php echo $req_phone ? '<span aria-hidden="true">*</span>' : ''; ?></label>
							<input id="ppaccess-free-phone" type="tel" name="phone" autocomplete="tel" <?php echo $req_phone ? 'required' : ''; ?>>
						</div>
					<?php endif; ?>
				<?php if ( $show_company ) : ?>
						<div class="ppaccess-form-field ppaccess-full">
							<label for="ppaccess-free-company"><?php esc_html_e( 'Company name', 'paywallproject' ); ?> <?php echo $req_company ? '<span aria-hidden="true">*</span>' : ''; ?></label>
							<input id="ppaccess-free-company" type="text" name="company" autocomplete="organization" <?php echo $req_company ? 'required' : ''; ?>>
						</div>
					<?php endif; ?>
				</div>
				<?php $this->render_address_sections( $ff, $show_address, $req_address, $show_shipping, $req_shipping ); ?>
			<?php endif; ?>
			<?php do_action( 'ppaccess_captcha_fields', 'claim_free' ); ?>
			<button type="submit" class="ppaccess-button"<?php echo MinilyticsTracker::goal_attributes( 'free_signup_submit', array( 'plan' => (string) $level->name ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in goal_attributes(). ?>><?php echo $logged_in ? esc_html__( 'Activate free access', 'paywallproject' ) : esc_html__( 'Create free account', 'paywallproject' ); ?></button>
			<?php if ( ! $logged_in ) : ?>
				<?php
				// Says what happens next. Nothing ever mailed a password, so
				// a reader who did not choose one signs in later by link.
				if ( $ask_code ) {
					$next_step = __( 'We will email you a 6-digit code to confirm your address.', 'paywallproject' );
				} elseif ( $ask_password ) {
					$next_step = __( 'You will be signed in right away.', 'paywallproject' );
				} else {
					$next_step = __( 'You will be signed in right away. To sign in later, we can email you a sign-in link.', 'paywallproject' );
				}
				?>
				<p class="ppaccess-muted" data-ppaccess-free-next><?php echo esc_html( $next_step ); ?></p>
			<?php endif; ?>
			<div class="ppaccess-form-result" role="status" aria-live="polite"></div>
		</form>
		<?php
	}

	/**
	 * Render the subscription form markup.
	 *
	 * @param object $level          Subscription level object.
	 * @param string $mode           Checkout mode.
	 * @param string $layout         Form layout.
	 * @param bool   $logged_in      Whether the visitor is logged in.
	 * @param int    $source_post_id ID of the post that triggered the paywall.
	 * @param string $prefill_coupon Coupon code to prefill.
	 */
	public function render_subscribe_form( $level, string $mode, string $layout, bool $logged_in, int $source_post_id, string $prefill_coupon = '' ): void {
		$is_anet = 'authorizenet' === \PaywallProjectAccess\Gateways\GatewayResolver::active_id_from_settings( $this->settings );
		if ( $is_anet ) {
			$mode = 'inline';
		}
		// Nothing below this point applies to a level that costs nothing: no
		// amount, no card, no coupon, no tax. Branching here rather than at
		// each caller means the inline, full-page and standalone chrome all
		// render a free plan the same way, through their own templates.
		// Deliberately the same test the subscribe shortcode uses to decide a
		// level is free, rather than Level::is_free(), which also requires the
		// level to be non-recurring. A recurring level priced at zero still has
		// nothing to charge, and the two must not disagree about which form to
		// draw.
		if ( $level->price <= 0 && ! $level->custom_amount_active() ) {
			$this->render_free_signup_form( $level, $logged_in, $source_post_id );
			return;
		}

		$this->prefill_coupon = $prefill_coupon;
		$this->prefill_email  = $logged_in ? '' : (string) apply_filters( 'ppaccess_checkout_prefill_email', '' );
		// Donation / pay-what-you-want levels start the running total at the
		// suggested default so coupon/tax/surcharge math has a sane base before
		// the buyer types their own amount.
		$initial_amount_cents = $level->custom_amount_active()
			? $level->resolve_amount_cents( null )
			: (int) round( $level->price * 100 );

		// Marks a level that is free to some email domains, so the checkout
		// only asks about eligibility when there is something to ask about.
		// Without this every checkout on every site would make the call.
		$domain_offer = ! empty( \PaywallProjectAccess\Registration\LevelDomainPolicy::domains_for( $level ) );
		$postal_attrs = $this->postal_code_attributes( $level );
		$this->render_postal_code_notice( $level, 'ppaccess-subscribe-form' );
		?>
		<form id="ppaccess-subscribe-form" data-level="<?php echo esc_attr( $level->slug ); ?>" data-ppaccess-amount-cents="<?php echo (int) round( (float) ( 'paid_delay' === $level->trial_type && (int) $level->trial_period_count > 0 ? $level->trial_amount : $level->price ) * 100 ); ?>"<?php echo $level->addon ? ' data-addon="1"' : ''; ?><?php echo $domain_offer ? ' data-domain-offer="1"' : ''; ?><?php echo $postal_attrs; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in PostalCodePolicy::form_attributes(). ?>
		<?php
		if ( '' !== $prefill_coupon ) :
			?>
			data-prefill-coupon="<?php echo esc_attr( $prefill_coupon ); ?>"<?php endif; ?> data-level-id="<?php echo esc_attr( (string) $level->id ); ?>" data-mode="<?php echo esc_attr( $mode ); ?>" data-layout="<?php echo esc_attr( $layout ); ?>" data-element-type="<?php echo esc_attr( $is_anet ? 'card' : (string) $this->settings->get( 'stripe_element_type', 'card' ) ); ?>" data-logged-in="<?php echo $logged_in ? '1' : '0'; ?>" data-account-complete="<?php echo $logged_in ? '1' : '0'; ?>" data-amount="<?php echo esc_attr( (string) $initial_amount_cents ); ?>" data-currency="<?php echo esc_attr( strtolower( $level->currency ) ); ?>" data-recurring="<?php echo $level->recurring ? '1' : '0'; ?>" data-has-trial="<?php echo ( ( 'paid_delay' === $level->trial_type && (int) $level->trial_period_count > 0 ) || (int) $level->trial_days > 0 ) ? '1' : '0'; ?>" data-tax-enabled="<?php echo (bool) apply_filters( 'ppaccess_level_taxable', (bool) $this->settings->get( 'stripe_tax_enabled' ) && ! $level->custom_amount_active(), $level ) ? '1' : '0'; ?>"
			<?php
			if ( $level->surcharge_enabled && $level->surcharge_amount_cents > 0 ) :
				?>
			data-surcharge-amount="<?php echo esc_attr( (string) $level->surcharge_amount_cents ); ?>" data-surcharge-postal-codes="<?php echo esc_attr( implode( ',', $level->surcharge_postal_codes ) ); ?>"<?php endif; ?> novalidate>
		<?php if ( $source_post_id > 0 ) : ?>
				<input type="hidden" name="source_post_id" value="<?php echo esc_attr( (string) $source_post_id ); ?>">
			<?php endif; ?>

		<?php $this->render_switch_notice( $level, $logged_in ); ?>

		<?php
		// Show a renewal notice when a logged-in non-recurring subscriber is
		// purchasing the same (or a new) non-recurring level — time will be
		// added on top of their existing expiry, not reset from today.
		if ( ! $level->recurring && $logged_in ) {
			$_subscriber = \PaywallProjectAccess\Domain\Subscriber::for_user( get_current_user_id() );
			if ( $_subscriber && $_subscriber->is_active() && '' === $_subscriber->subscription_id() && $_subscriber->expires_at() ) {
				$_new_base   = max( $_subscriber->expires_at(), time() );
				$_map        = array(
					'day'   => 'day',
					'week'  => 'week',
					'month' => 'month',
					'year'  => 'year',
				);
				$_unit       = $_map[ $level->interval ] ?? 'month';
				$_new_expiry = strtotime( '+' . max( 1, (int) $level->interval_count ) . ' ' . $_unit, $_new_base );
				?>
					<div class="ppaccess-renew-notice" style="background:#f0f9ff;border:1px solid #bae6fd;border-radius:6px;padding:12px 16px;margin-bottom:16px;font-size:14px;line-height:1.5">
						<strong><?php esc_html_e( 'Renewing your subscription', 'paywallproject' ); ?></strong><br>
					<?php
					printf(
						/* translators: 1: current expiry date, 2: new expiry date after renewal. */
						esc_html__( 'Your current access expires %1$s. Completing this purchase will extend it to %2$s.', 'paywallproject' ),
						esc_html( wp_date( get_option( 'date_format' ), $_subscriber->expires_at() ) ),
						esc_html( wp_date( get_option( 'date_format' ), ( $_new_expiry ? $_new_expiry : $_new_base ) ) )
					);
					?>
					</div>
					<?php
			}
		}
		?>

		<?php $this->render_custom_amount_field( $level ); ?>

			<?php if ( 'inline' === $mode ) : ?>
				<?php if ( 'stepped' === $layout ) : ?>
					<?php $this->render_stepped_inline_checkout( $level, $logged_in ); ?>
				<?php else : ?>
					<?php $this->render_default_inline_checkout( $level, $logged_in ); ?>
				<?php endif; ?>
			<?php else : ?>
				<?php
				$ff           = (array) $level->form_fields;
				$show_address = FormFields::is_visible( $ff, 'address' );
				$req_address  = FormFields::is_required( $ff, 'address' );
				$show_coupon  = FormFields::is_visible( $ff, 'coupon' );
				?>
				<?php if ( ! $logged_in ) : ?>
					<div class="ppaccess-form-row">
						<label for="ppaccess-email"><?php esc_html_e( 'Email', 'paywallproject' ); ?></label>
						<input type="email" id="ppaccess-email" name="email" required autocomplete="email" value="<?php echo esc_attr( $this->prefill_email ); ?>">
					</div>
					<div class="ppaccess-form-row">
						<label for="ppaccess-password"><?php esc_html_e( 'Password', 'paywallproject' ); ?></label>
						<input type="password" id="ppaccess-password" name="password" required autocomplete="new-password">
					</div>
				<?php endif; ?>
				<?php $this->render_recovery_notice(); ?>
				<?php $this->render_reminder_consent(); ?>
				<?php if ( $show_address ) : ?>
					<?php $this->render_address_fields( $req_address ); ?>
				<?php endif; ?>
				<?php
				// Stripe's hosted page collects the shipping address after the
				// reader has left, too late to decide eligibility. A level
				// limited by postal code asks for it here first.
				if ( $level instanceof \PaywallProjectAccess\Domain\Level && \PaywallProjectAccess\Subscriptions\PostalCodePolicy::restricts( $level ) ) :
					?>
					<div class="ppaccess-form-row">
						<label for="ppaccess-shipping-postal"><?php esc_html_e( 'Delivery postal code', 'paywallproject' ); ?></label>
						<input type="text" id="ppaccess-shipping-postal" name="shipping_postal_code" autocomplete="shipping postal-code" required>
					</div>
				<?php endif; ?>
				<?php $this->render_extras( $level, $logged_in ); ?>
				<?php if ( $show_coupon ) : ?>
					<div class="ppaccess-form-row">
						<label for="ppaccess-coupon"><?php esc_html_e( 'Coupon code', 'paywallproject' ); ?></label>
						<input type="text" id="ppaccess-coupon" name="coupon" value="<?php echo esc_attr( $prefill_coupon ); ?>">
					</div>
				<?php endif; ?>
			<?php endif; ?>

			<?php if ( 'stepped' !== $layout ) : ?>
				<?php $this->render_tos_banner( $level ); ?>
				<?php do_action( 'ppaccess_captcha_fields', 'subscribe' ); ?>

				<button type="submit" class="ppaccess-button ppaccess-subscribe-button"<?php echo MinilyticsTracker::goal_attributes( 'checkout_submit', array( 'plan' => (string) $level->name ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in goal_attributes(). ?>>
					<?php echo esc_html( $this->checkout_button_label( $level, $mode ) ); ?>
				</button>
			<?php endif; ?>
			<div class="ppaccess-form-result" role="status" aria-live="polite"></div>
		</form>
		<?php
	}

	/**
	 * Tell a reader who already has a plan that this checkout replaces it, and
	 * what happens to their add-ons. Prints nothing for a first plan, an
	 * add-on, or the plan they already hold.
	 *
	 * @param \PaywallProjectAccess\Domain\Level|mixed $level     Level being bought.
	 * @param bool                                     $logged_in Whether the reader is signed in.
	 * @return void
	 */
	private function render_switch_notice( $level, bool $logged_in ): void {
		if ( ! $logged_in || ! $level instanceof \PaywallProjectAccess\Domain\Level || $level->addon ) {
			return;
		}
		$user_id    = get_current_user_id();
		$subscriber = \PaywallProjectAccess\Domain\Subscriber::for_user( $user_id );
		$live       = array( \PaywallProjectAccess\Domain\Subscriber::STATUS_ACTIVE, \PaywallProjectAccess\Domain\Subscriber::STATUS_TRIALING, \PaywallProjectAccess\Domain\Subscriber::STATUS_PENDING_CANCEL, \PaywallProjectAccess\Domain\Subscriber::STATUS_PAST_DUE );
		if ( ! $subscriber || ! in_array( $subscriber->status(), $live, true ) || $subscriber->level_id() <= 0 || $subscriber->level_id() === $level->id ) {
			return;
		}
		$levels  = \PaywallProjectAccess\Plugin::instance()->container()->get( \PaywallProjectAccess\Subscriptions\LevelRepository::class );
		$current = $levels->find( $subscriber->level_id() );
		if ( ! $current ) {
			return;
		}
		$keeps = array();
		$ends  = array();
		$moves = false;
		foreach ( \PaywallProjectAccess\Subscriptions\AddOns::for_user( $user_id ) as $row ) {
			$addon = $row->is_active() ? $levels->find( $row->level_id ) : null;
			if ( ! $addon ) {
				continue;
			}
			if ( $row->level_id === $level->id ) {
				$moves = true;
			} elseif ( in_array( $row->level_id, (array) $level->include_levels, true ) ) {
				$ends[] = $addon->name;
			} else {
				$keeps[] = $addon->name;
			}
		}
		?>
		<div class="ppaccess-switch-notice" data-ppaccess-switch-notice>
			<strong><?php esc_html_e( 'Switching plans', 'paywallproject' ); ?></strong>
			<p>
				<?php
				printf(
					/* translators: 1: the reader's current plan, 2: the plan they are buying. */
					esc_html__( 'You\'re switching from %1$s to %2$s.', 'paywallproject' ),
					'<b>' . esc_html( $current->name ) . '</b>',
					'<b>' . esc_html( $level->name ) . '</b>'
				);
				if ( array() !== $keeps ) {
					echo ' ' . esc_html( _n( 'Your add-on stays as it is.', 'Your add-ons stay as they are.', count( $keeps ), 'paywallproject' ) );
				}
				if ( $moves ) {
					echo ' ' . esc_html(
						sprintf(
							/* translators: %s: the plan they are buying, which they now have as an add-on. */
							__( 'You have %s as an add-on now; it becomes your plan instead.', 'paywallproject' ),
							$level->name
						)
					);
				}
				foreach ( $ends as $name ) {
					echo ' ' . esc_html(
						sprintf(
							/* translators: 1: an add-on the reader has, 2: the plan they are buying. */
							__( '%1$s ends, because %2$s includes it.', 'paywallproject' ),
							$name,
							$level->name
						)
					);
				}
				?>
			</p>
		</div>
		<?php
	}

	/**
	 * The unticked "remind me" checkbox, for signed-out readers while
	 * reminders are on and the site requires consent for them.
	 *
	 * @return void
	 */
	private function render_reminder_consent(): void {
		if ( is_user_logged_in() || 1 !== (int) $this->settings->get( 'abandoned_checkout_enabled', 0 ) || 1 !== (int) $this->settings->get( CheckoutLeads::CONSENT_SETTING, 0 ) ) {
			return;
		}
		?>
		<label class="ppaccess-reminder-consent">
			<input type="checkbox" name="<?php echo esc_attr( CheckoutLeads::CONSENT_FIELD ); ?>" value="1">
			<?php esc_html_e( 'Email me a reminder if I don’t finish', 'paywallproject' ); ?>
		</label>
		<?php
	}

	/**
	 * Tell the reader, by the email field, that an unfinished checkout keeps
	 * their email and may bring reminders. Only while those reminders are on
	 * and the site has chosen to show the notice.
	 *
	 * @return void
	 */
	private function render_recovery_notice(): void {
		if ( 1 !== (int) $this->settings->get( 'abandoned_checkout_enabled', 0 ) || 1 !== (int) $this->settings->get( 'abandoned_checkout_show_notice', 0 ) ) {
			return;
		}
		$reminders = 1 === (int) $this->settings->get( 'abandoned_checkout_reminders', 2 ) ? 1 : 2;
		$policy    = (string) get_privacy_policy_url();
		?>
		<p class="ppaccess-recovery-notice">
			<?php
			echo esc_html(
				sprintf(
					/* translators: 1: number of reminders, 2: days the email is kept. */
					_n(
						'If you don’t finish checking out, we keep your email for %2$d days and may send you %1$d reminder. It has a link to unsubscribe.',
						'If you don’t finish checking out, we keep your email for %2$d days and may send you up to %1$d reminders. Each has a link to unsubscribe.',
						$reminders,
						'paywallproject'
					),
					$reminders,
					DatabasePruner::ABANDONED_RETENTION_DAYS
				)
			);
			if ( '' !== $policy ) {
				echo ' <a href="' . esc_url( $policy ) . '" target="_blank" rel="noopener">' . esc_html__( 'Privacy policy', 'paywallproject' ) . '</a>';
			}
			?>
		</p>
		<?php
	}

	/**
	 * Resolve the effective form layout for a checkout shortcode.
	 *
	 * @param string $shortcode_layout Layout requested by the shortcode attribute.
	 * @param string $level_layout     Layout set on the subscription level.
	 * @param string $mode             Checkout mode ('inline' or 'redirect').
	 * @return string Resolved layout slug ('default' or 'stepped').
	 */
	public function checkout_form_layout( string $shortcode_layout, string $level_layout, string $mode ): string {
		if ( in_array( $shortcode_layout, array( 'default', 'stepped' ), true ) ) {
			$layout = $shortcode_layout;
		} elseif ( in_array( $level_layout, array( 'default', 'stepped' ), true ) ) {
			$layout = $level_layout;
		} else {
			$layout = (string) $this->settings->get( 'checkout_form_layout', 'default' );
		}

		return 'inline' === $mode && 'stepped' === $layout ? 'stepped' : 'default';
	}

	/**
	 * Resolve the effective page template for a checkout shortcode.
	 *
	 * @param string $shortcode_template Template requested by the shortcode attribute.
	 * @param string $level_template     Template set on the subscription level.
	 * @param string $mode               Checkout mode.
	 * @return string Resolved template slug.
	 */
	public function checkout_page_template( string $shortcode_template, string $level_template, string $mode ): string {
		if ( 'inline' !== $mode ) {
			return 'default';
		}
		if ( in_array( $shortcode_template, array( 'default', 'full_page', 'standalone', 'standalone_full' ), true ) ) {
			return $shortcode_template;
		}
		if ( in_array( $level_template, array( 'default', 'full_page', 'standalone', 'standalone_full' ), true ) ) {
			return $level_template;
		}
		$template = (string) $this->settings->get( 'checkout_page_template', 'default' );
		return in_array( $template, array( 'full_page', 'standalone', 'standalone_full' ), true ) ? $template : 'default';
	}

	/**
	 * Get the submit-button label for the checkout form.
	 *
	 * @param object $level Subscription level object.
	 * @param string $mode  Checkout mode.
	 * @return string Translated button label.
	 */
	private function checkout_button_label( $level, string $mode ): string {
		if ( 'inline' !== $mode ) {
			return __( 'Continue to checkout', 'paywallproject' );
		}

		// Custom-amount levels have no fixed price to print on the button;
		// recurring ones read as "Subscribe", one-time ones as "Pay".
		if ( $level->custom_amount_active() ) {
			return $level->recurring
				? __( 'Subscribe', 'paywallproject' )
				: __( 'Pay', 'paywallproject' );
		}

		return $level->recurring
		? __( 'Subscribe', 'paywallproject' )
		: sprintf( /* translators: %s: formatted price. */ __( 'Pay %s', 'paywallproject' ), $this->format_money( $level->price, $level->currency ) );
	}

	/**
	 * Render the buyer-entered amount field for donation / pay-what-you-want levels.
	 *
	 * @param object $level Subscription level object.
	 * @return void
	 */
	private function render_custom_amount_field( $level ): void {
		if ( ! $level->custom_amount_active() ) {
			return;
		}
		$min     = (float) $level->custom_amount_min;
		$max     = (float) $level->custom_amount_max;
		$default = (float) $level->custom_amount_default;
		if ( $default <= 0 && $min > 0 ) {
			$default = $min;
		}

		$hint = '';
		if ( $min > 0 && $max > 0 ) {
			/* translators: 1: minimum amount, 2: maximum amount. */
			$hint = sprintf( __( 'Enter an amount between %1$s and %2$s.', 'paywallproject' ), $this->format_money( $min, $level->currency ), $this->format_money( $max, $level->currency ) );
		} elseif ( $min > 0 ) {
			/* translators: %s: minimum amount. */
			$hint = sprintf( __( 'Minimum %s.', 'paywallproject' ), $this->format_money( $min, $level->currency ) );
		} elseif ( $max > 0 ) {
			/* translators: %s: maximum amount. */
			$hint = sprintf( __( 'Maximum %s.', 'paywallproject' ), $this->format_money( $max, $level->currency ) );
		}
		?>
		<h3 class="ppaccess-form-section"><?php esc_html_e( 'Amount', 'paywallproject' ); ?></h3>
		<div class="ppaccess-form-grid">
			<div class="ppaccess-form-field ppaccess-full ppaccess-custom-amount-field">
				<label for="ppaccess-custom-amount"><?php esc_html_e( 'Choose your amount', 'paywallproject' ); ?> <span aria-hidden="true">*</span></label>
				<input
					type="number"
					id="ppaccess-custom-amount"
					name="custom_amount"
					inputmode="decimal"
					step="0.01"
					<?php
					if ( $min > 0 ) :
						?>
						min="<?php echo esc_attr( (string) $min ); ?>"<?php endif; ?>
					<?php
					if ( $max > 0 ) :
						?>
						max="<?php echo esc_attr( (string) $max ); ?>"<?php endif; ?>
					value="<?php echo esc_attr( $default > 0 ? (string) $default : '' ); ?>"
					required
				>
				<?php if ( '' !== $hint ) : ?>
					<p class="ppaccess-field-hint"><?php echo esc_html( $hint ); ?></p>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the default (single-step) inline checkout fields.
	 *
	 * @param object $level     Subscription level object.
	 * @param bool   $logged_in Whether the visitor is logged in.
	 */
	private function render_default_inline_checkout( $level, bool $logged_in ): void {
		$ff            = (array) $level->form_fields;
		$show_first    = FormFields::is_visible( $ff, 'first_name' );
		$req_first     = FormFields::is_required( $ff, 'first_name' );
		$show_last     = FormFields::is_visible( $ff, 'last_name' );
		$req_last      = FormFields::is_required( $ff, 'last_name' );
		$show_phone    = FormFields::is_visible( $ff, 'phone' );
		$req_phone     = FormFields::is_required( $ff, 'phone' );
		$show_company  = FormFields::is_visible( $ff, 'company' );
		$req_company   = FormFields::is_required( $ff, 'company' );
		$show_address  = FormFields::is_visible( $ff, 'address' );
		$req_address   = FormFields::is_required( $ff, 'address' );
		$show_shipping = FormFields::is_visible( $ff, 'shipping' ) || ( $level->surcharge_enabled && $level->surcharge_amount_cents > 0 );
		$req_shipping  = FormFields::is_required( $ff, 'shipping' );
		$show_coupon   = FormFields::is_visible( $ff, 'coupon' );
		$has_contact   = $show_first || $show_last || $show_phone || $show_company;
		?>
		<h3 class="ppaccess-form-section"><?php esc_html_e( 'Contact info', 'paywallproject' ); ?></h3>
		<div class="ppaccess-form-grid">
		<?php if ( $show_first ) : ?>
				<div class="ppaccess-form-field">
					<label for="ppaccess-first-name"><?php esc_html_e( 'First Name', 'paywallproject' ); ?> <?php echo $req_first ? '<span aria-hidden="true">*</span>' : ''; ?></label>
					<input type="text" id="ppaccess-first-name" name="first_name" autocomplete="given-name" <?php echo $req_first ? 'required' : ''; ?>>
				</div>
			<?php endif; ?>
		<?php if ( $show_last ) : ?>
				<div class="ppaccess-form-field">
					<label for="ppaccess-last-name"><?php esc_html_e( 'Last Name', 'paywallproject' ); ?> <?php echo $req_last ? '<span aria-hidden="true">*</span>' : ''; ?></label>
					<input type="text" id="ppaccess-last-name" name="last_name" autocomplete="family-name" <?php echo $req_last ? 'required' : ''; ?>>
				</div>
			<?php endif; ?>
			<div class="ppaccess-form-field <?php echo $has_contact ? '' : 'ppaccess-full'; ?>">
				<label for="ppaccess-email"><?php esc_html_e( 'Email', 'paywallproject' ); ?> <span aria-hidden="true">*</span></label>
				<input type="email" id="ppaccess-email" name="email" required autocomplete="email" <?php echo $logged_in ? 'value="' . esc_attr( wp_get_current_user()->user_email ) . '" readonly' : 'value="' . esc_attr( $this->prefill_email ) . '"'; ?>>
				<?php $this->render_recovery_notice(); ?>
				<?php $this->render_reminder_consent(); ?>
			</div>
		<?php if ( $show_phone ) : ?>
				<div class="ppaccess-form-field">
					<label for="ppaccess-phone"><?php esc_html_e( 'Phone Number', 'paywallproject' ); ?> <?php echo $req_phone ? '<span aria-hidden="true">*</span>' : ''; ?></label>
					<input type="tel" id="ppaccess-phone" name="phone" autocomplete="tel" <?php echo $req_phone ? 'required' : ''; ?>>
				</div>
			<?php endif; ?>
		<?php if ( $show_company ) : ?>
				<div class="ppaccess-form-field ppaccess-full">
					<label for="ppaccess-company"><?php esc_html_e( 'Company Name', 'paywallproject' ); ?> <?php echo $req_company ? '<span aria-hidden="true">*</span>' : ''; ?></label>
					<input type="text" id="ppaccess-company" name="company" autocomplete="organization" <?php echo $req_company ? 'required' : ''; ?>>
				</div>
			<?php endif; ?>
		</div>

		<?php $this->render_address_sections( $ff, $show_address, $req_address, $show_shipping, $req_shipping ); ?>

		<h3 class="ppaccess-form-section"><?php esc_html_e( 'Payment info', 'paywallproject' ); ?></h3>
		<?php $this->render_card_element(); ?>

		<?php $this->render_extras( $level, $logged_in ); ?>

		<?php if ( $show_coupon ) : ?>
			<div class="ppaccess-form-field">
				<label for="ppaccess-coupon"><?php esc_html_e( 'Coupon code', 'paywallproject' ); ?></label>
				<input type="text" id="ppaccess-coupon" name="coupon" value="<?php echo esc_attr( $this->prefill_coupon ); ?>">
			</div>
		<?php endif; ?>

		<?php $this->render_order_total( $level ); ?>
		<?php
	}

	/**
	 * Render the stepped (multi-step) inline checkout fields.
	 *
	 * @param object $level     Subscription level object.
	 * @param bool   $logged_in Whether the visitor is logged in.
	 */
	private function render_stepped_inline_checkout( $level, bool $logged_in ): void {
		$current_email = $logged_in ? (string) wp_get_current_user()->user_email : '';
		?>
		<div class="ppaccess-checkout-steps" data-ppaccess-checkout-steps>
			<section class="ppaccess-checkout-step <?php echo $logged_in ? 'is-complete' : 'is-active'; ?>" data-ppaccess-step="account">
				<header class="ppaccess-checkout-step-header">
					<span class="ppaccess-step-marker" aria-hidden="true"><?php echo $logged_in ? '✓' : '1'; ?></span>
					<div>
						<h3><?php esc_html_e( 'Account', 'paywallproject' ); ?></h3>
						<p data-ppaccess-account-summary><?php echo $current_email ? esc_html( $current_email ) : esc_html__( 'Enter your email to continue.', 'paywallproject' ); ?></p>
					</div>
					<button type="button" class="ppaccess-step-edit" data-ppaccess-edit-step="account" hidden><?php esc_html_e( 'Edit', 'paywallproject' ); ?></button>
				</header>
				<div class="ppaccess-checkout-step-body">
					<div class="ppaccess-form-grid">
						<div class="ppaccess-form-field ppaccess-full">
							<label for="ppaccess-email"><?php esc_html_e( 'Email', 'paywallproject' ); ?> <span aria-hidden="true">*</span></label>
							<input type="email" id="ppaccess-email" name="email" required autocomplete="email" <?php echo $current_email ? 'value="' . esc_attr( $current_email ) . '" readonly' : 'value="' . esc_attr( $this->prefill_email ) . '"'; ?>>
							<?php $this->render_recovery_notice(); ?>
							<?php $this->render_reminder_consent(); ?>
							</div>
						<?php if ( ! $logged_in ) : ?>
								<div class="ppaccess-form-field ppaccess-full" data-ppaccess-password-field hidden>
									<label for="ppaccess-password"><?php esc_html_e( 'Password', 'paywallproject' ); ?> <span aria-hidden="true">*</span></label>
									<input type="password" id="ppaccess-password" name="password" required autocomplete="current-password" disabled>
									<p class="ppaccess-account-forgot" data-ppaccess-forgot hidden>
										<button type="button" class="ppaccess-link-button" data-ppaccess-passwordless><?php esc_html_e( 'Forgot your password? Email me a sign-in link', 'paywallproject' ); ?></button>
									</p>
								</div>
							<?php endif; ?>
					</div>
					<p class="ppaccess-account-hint" data-ppaccess-account-hint><?php esc_html_e( 'We will check whether this email already has an account.', 'paywallproject' ); ?></p>
				<?php if ( ! $logged_in ) : ?>
						<button type="button" class="ppaccess-button ppaccess-step-button" data-ppaccess-account-continue><?php esc_html_e( 'Continue', 'paywallproject' ); ?></button>
					<?php endif; ?>
				</div>
			</section>

			<section class="ppaccess-checkout-step <?php echo $logged_in ? 'is-active' : 'is-locked'; ?>" data-ppaccess-step="payment">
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
					<?php $this->render_card_element(); ?>
					</div>
					<button type="button" class="ppaccess-button ppaccess-step-button" data-ppaccess-next-step="billing"><?php esc_html_e( 'Continue', 'paywallproject' ); ?></button>
				</div>
			</section>

			<section class="ppaccess-checkout-step is-locked" data-ppaccess-step="billing">
				<header class="ppaccess-checkout-step-header">
					<span class="ppaccess-step-marker" aria-hidden="true">3</span>
					<div>
						<h3><?php esc_html_e( 'Billing', 'paywallproject' ); ?></h3>
						<p><?php esc_html_e( 'Add the details required for this plan.', 'paywallproject' ); ?></p>
					</div>
				</header>
				<div class="ppaccess-checkout-step-body">
				<?php $this->render_billing_fields( $level ); ?>
					<button type="button" class="ppaccess-button ppaccess-step-button" data-ppaccess-next-step="review"><?php esc_html_e( 'Continue', 'paywallproject' ); ?></button>
				</div>
			</section>

			<section class="ppaccess-checkout-step is-locked" data-ppaccess-step="review">
				<header class="ppaccess-checkout-step-header">
					<span class="ppaccess-step-marker" aria-hidden="true">4</span>
					<div>
						<h3><?php esc_html_e( 'Review', 'paywallproject' ); ?></h3>
						<p><?php esc_html_e( 'Confirm your subscription.', 'paywallproject' ); ?></p>
					</div>
				</header>
				<div class="ppaccess-checkout-step-body">
					<div class="ppaccess-review-panel">
						<div>
							<span><?php esc_html_e( 'Plan', 'paywallproject' ); ?></span>
							<strong><?php echo esc_html( $level->name ); ?></strong>
						</div>
						<div>
							<span><?php esc_html_e( 'Billing', 'paywallproject' ); ?></span>
							<strong><?php echo esc_html( $level->recurring ? sprintf( /* translators: %s: billing interval. */ __( 'Every %s', 'paywallproject' ), \PaywallProjectAccess\Support\IntervalLabels::unit( $level->interval ) ) : __( 'One time', 'paywallproject' ) ); ?></strong>
						</div>
					<?php if ( 'paid_delay' === $level->trial_type && (int) $level->trial_period_count > 0 ) : ?>
							<div>
								<span><?php esc_html_e( 'Due today', 'paywallproject' ); ?></span>
								<strong data-ppaccess-amount-due><?php echo esc_html( $this->format_money( $level->trial_amount, $level->currency ) ); ?></strong>
							</div>
							<div>
								<span><?php esc_html_e( 'Billing starts', 'paywallproject' ); ?></span>
								<strong><?php printf( /* translators: 1: trial period count, 2: trial period unit. */ esc_html__( 'In %1$d %2$s', 'paywallproject' ), (int) $level->trial_period_count, esc_html( \PaywallProjectAccess\Support\IntervalLabels::unit( $level->trial_period_unit, (int) $level->trial_period_count ) ) ); ?></strong>
							</div>
							<div style="grid-column:1/-1">
								<div style="padding:10px 12px;background:#f0f4ff;border:1px solid #c7d2fe;border-radius:6px;font-size:13px;line-height:1.5">
									<?php
									printf(
										/* translators: 1: trial amount, 2: subscription price, 3: billing interval, 4: trial period count, 5: trial period unit. */
										esc_html__( 'You\'ll be charged %1$s today as an introductory fee. Your recurring subscription of %2$s/%3$s begins in %4$d %5$s.', 'paywallproject' ),
										'<strong>' . esc_html( $this->format_money( $level->trial_amount, $level->currency ) ) . '</strong>',
										'<strong>' . esc_html( $this->format_money( $level->price, $level->currency ) ) . '</strong>',
										esc_html( \PaywallProjectAccess\Support\IntervalLabels::unit( $level->interval ) ),
										(int) $level->trial_period_count,
										esc_html( \PaywallProjectAccess\Support\IntervalLabels::unit( $level->trial_period_unit, (int) $level->trial_period_count ) )
									);
									?>
								</div>
							</div>
						<?php else : ?>
							<div>
								<span data-ppaccess-amount-label><?php esc_html_e( 'Amount due', 'paywallproject' ); ?></span>
								<strong data-ppaccess-amount-due><?php echo esc_html( $this->format_money( $level->price, $level->currency ) ); ?></strong>
							</div>
						<?php endif; ?>
						<?php $this->render_addon_totals( 'div' ); ?>
					</div>
					<?php $this->render_tos_banner( $level ); ?>
					<?php do_action( 'ppaccess_captcha_fields', 'subscribe' ); ?>
					<button type="submit" class="ppaccess-button ppaccess-subscribe-button"<?php echo MinilyticsTracker::goal_attributes( 'checkout_submit', array( 'plan' => (string) $level->name ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in goal_attributes(). ?>>
						<?php echo esc_html( $this->checkout_button_label( $level, 'inline' ) ); ?>
					</button>
				</div>
			</section>
		</div>
		<?php
	}

	/**
	 * Render optional billing / contact fields inside the stepped checkout.
	 *
	 * @param object $level Subscription level object.
	 */
	private function render_billing_fields( $level ): void {
		$ff            = (array) $level->form_fields;
		$show_first    = FormFields::is_visible( $ff, 'first_name' );
		$req_first     = FormFields::is_required( $ff, 'first_name' );
		$show_last     = FormFields::is_visible( $ff, 'last_name' );
		$req_last      = FormFields::is_required( $ff, 'last_name' );
		$show_phone    = FormFields::is_visible( $ff, 'phone' );
		$req_phone     = FormFields::is_required( $ff, 'phone' );
		$show_company  = FormFields::is_visible( $ff, 'company' );
		$req_company   = FormFields::is_required( $ff, 'company' );
		$show_address  = FormFields::is_visible( $ff, 'address' );
		$req_address   = FormFields::is_required( $ff, 'address' );
		$show_shipping = FormFields::is_visible( $ff, 'shipping' ) || ( $level->surcharge_enabled && $level->surcharge_amount_cents > 0 );
		$req_shipping  = FormFields::is_required( $ff, 'shipping' );
		$show_coupon   = FormFields::is_visible( $ff, 'coupon' );
		// Show minimal country + postal code when using the Payment Element with
		// tax enabled but no other address source (billing or shipping) is collected.
		// Shipping address is already a usable fallback for the tax estimate, so
		// we only add this when shipping is also absent.
		$use_payment_element = 'payment' === (string) $this->settings->get( 'stripe_element_type', 'card' );
		// Donations / pay-what-you-want levels are non-taxable by default, so the
		// tax address field isn't required for them (see ppaccess_level_taxable).
		$tax_enabled      = (bool) apply_filters( 'ppaccess_level_taxable', (bool) $this->settings->get( 'stripe_tax_enabled' ) && ! $level->custom_amount_active(), $level );
		$show_tax_address = $use_payment_element && $tax_enabled && ! $show_address && ! $show_shipping;
		$has_fields       = $show_first || $show_last || $show_phone || $show_company || $show_address || $show_shipping || $show_coupon || $show_tax_address;
		?>
		<?php if ( $show_first || $show_last || $show_phone || $show_company ) : ?>
			<div class="ppaccess-form-grid">
				<?php if ( $show_first ) : ?>
					<div class="ppaccess-form-field">
						<label for="ppaccess-first-name"><?php esc_html_e( 'First Name', 'paywallproject' ); ?> <?php echo $req_first ? '<span aria-hidden="true">*</span>' : ''; ?></label>
						<input type="text" id="ppaccess-first-name" name="first_name" autocomplete="given-name" <?php echo $req_first ? 'required' : ''; ?>>
					</div>
				<?php endif; ?>
				<?php if ( $show_last ) : ?>
					<div class="ppaccess-form-field">
						<label for="ppaccess-last-name"><?php esc_html_e( 'Last Name', 'paywallproject' ); ?> <?php echo $req_last ? '<span aria-hidden="true">*</span>' : ''; ?></label>
						<input type="text" id="ppaccess-last-name" name="last_name" autocomplete="family-name" <?php echo $req_last ? 'required' : ''; ?>>
					</div>
				<?php endif; ?>
				<?php if ( $show_phone ) : ?>
					<div class="ppaccess-form-field">
						<label for="ppaccess-phone"><?php esc_html_e( 'Phone Number', 'paywallproject' ); ?> <?php echo $req_phone ? '<span aria-hidden="true">*</span>' : ''; ?></label>
						<input type="tel" id="ppaccess-phone" name="phone" autocomplete="tel" <?php echo $req_phone ? 'required' : ''; ?>>
					</div>
				<?php endif; ?>
				<?php if ( $show_company ) : ?>
					<div class="ppaccess-form-field ppaccess-full">
						<label for="ppaccess-company"><?php esc_html_e( 'Company Name', 'paywallproject' ); ?> <?php echo $req_company ? '<span aria-hidden="true">*</span>' : ''; ?></label>
						<input type="text" id="ppaccess-company" name="company" autocomplete="organization" <?php echo $req_company ? 'required' : ''; ?>>
					</div>
				<?php endif; ?>
			</div>
		<?php endif; ?>

		<?php if ( $show_tax_address ) : ?>
			<div class="ppaccess-form-grid">
				<div class="ppaccess-form-field">
					<label for="ppaccess-address-country"><?php esc_html_e( 'Country', 'paywallproject' ); ?> <span aria-hidden="true">*</span></label>
					<select id="ppaccess-address-country" name="address_country" autocomplete="country" required>
						<option value=""><?php esc_html_e( '— Select —', 'paywallproject' ); ?></option>
						<?php foreach ( self::country_options() as $code => $label ) : ?>
							<option value="<?php echo esc_attr( $code ); ?>"><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>
				<div class="ppaccess-form-field">
					<label for="ppaccess-address-postal"><?php esc_html_e( 'Postal code', 'paywallproject' ); ?> <span aria-hidden="true">*</span></label>
					<input type="text" id="ppaccess-address-postal" name="address_postal_code" autocomplete="postal-code" required>
				</div>
			</div>
		<?php endif; ?>

		<?php $this->render_address_sections( $ff, $show_address, $req_address, $show_shipping, $req_shipping ); ?>

		<?php $this->render_extras( $level, true ); ?>

		<?php if ( $show_coupon ) : ?>
			<div class="ppaccess-form-field">
				<label for="ppaccess-coupon"><?php esc_html_e( 'Coupon code', 'paywallproject' ); ?></label>
				<input type="text" id="ppaccess-coupon" name="coupon" value="<?php echo esc_attr( $this->prefill_coupon ); ?>">
			</div>
		<?php endif; ?>

		<?php if ( ! $has_fields ) : ?>
			<p class="ppaccess-muted"><?php esc_html_e( 'No extra billing details are required for this plan.', 'paywallproject' ); ?></p>
		<?php endif; ?>
		<?php
	}

	/**
	 * The optional "Add to your order" list: the levels and products this
	 * level offers (never for an add-on or a free level). Prints nothing
	 * when the level offers nothing, or offers it in My Account only.
	 *
	 * @param mixed $level     Level being bought.
	 * @param bool  $logged_in Whether the buyer is signed in.
	 * @return void
	 */
	private function render_extras( $level, bool $logged_in ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Kept for callers that know the state.
		static $printed = false;
		if ( $printed || ! $level instanceof \PaywallProjectAccess\Domain\Level || $level->addon || $level->is_free() || $level->addons_account_only || ( array() === $level->offer_levels && ( array() === $level->offer_extras || ! \PaywallProjectAccess\Extras\ExtraRepository::any_on_sale() ) ) ) {
			return;
		}
		$html = \PaywallProjectAccess\Plugin::instance()->container()->get( \PaywallProjectAccess\Frontend\ExtrasView::class )->checkout_section( get_current_user_id(), $level->id );
		if ( '' === $html ) {
			return;
		}
		$printed = true;
		wp_enqueue_script( 'ppaccess-extras' );
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in ExtrasView.
	}

	/**
	 * Render the Stripe card-element container and error placeholder.
	 */
	private function render_card_element(): void {
		$is_anet      = 'authorizenet' === \PaywallProjectAccess\Gateways\GatewayResolver::active_id_from_settings( $this->settings );
		$element_type = $is_anet ? 'card' : (string) $this->settings->get( 'stripe_element_type', 'card' );
		?>
		<div class="ppaccess-form-field">
			<?php if ( 'payment' === $element_type ) : ?>
				<div id="ppaccess-payment-element" class="ppaccess-payment-element"></div>
				<div id="ppaccess-card-errors" class="ppaccess-card-errors" role="alert"></div>
			<?php else : ?>
				<label><?php esc_html_e( 'Card details', 'paywallproject' ); ?></label>
				<div id="ppaccess-card-element" class="ppaccess-card-element"></div>
				<?php if ( (bool) $this->settings->get( 'stripe_tax_enabled' ) ) : ?>
				<input type="hidden" name="card_postal_code">
				<?php endif; ?>
				<div id="ppaccess-card-errors" class="ppaccess-card-errors" role="alert"></div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Render the order-total row (or paid-delay breakdown) in the inline form.
	 *
	 * @param object $level Subscription level object.
	 */
	private function render_order_total( $level ): void {
		?>
		<?php if ( 'paid_delay' === $level->trial_type && (int) $level->trial_period_count > 0 ) : ?>
		<div class="ppaccess-order-total">
			<span><?php esc_html_e( 'Due today', 'paywallproject' ); ?></span>
			<strong data-ppaccess-amount-due><?php echo esc_html( $this->format_money( $level->trial_amount, $level->currency ) ); ?></strong>
		</div>
		<div style="margin-top:10px;padding:10px 12px;background:#f0f4ff;border:1px solid #c7d2fe;border-radius:6px;font-size:13px;line-height:1.5">
			<?php
			printf(
				/* translators: 1: trial amount, 2: subscription price, 3: billing interval, 4: trial period count, 5: trial period unit. */
				esc_html__( 'You\'ll be charged %1$s today as an introductory fee. Your recurring subscription of %2$s/%3$s begins in %4$d %5$s.', 'paywallproject' ),
				'<strong>' . esc_html( $this->format_money( $level->trial_amount, $level->currency ) ) . '</strong>',
				'<strong>' . esc_html( $this->format_money( $level->price, $level->currency ) ) . '</strong>',
				esc_html( \PaywallProjectAccess\Support\IntervalLabels::unit( $level->interval ) ),
				(int) $level->trial_period_count,
				esc_html( \PaywallProjectAccess\Support\IntervalLabels::unit( $level->trial_period_unit, (int) $level->trial_period_count ) )
			);
			?>
		</div>
		<?php else : ?>
		<div class="ppaccess-order-total">
			<span data-ppaccess-amount-label><?php esc_html_e( 'Amount due', 'paywallproject' ); ?></span>
			<strong data-ppaccess-amount-due><?php echo esc_html( $this->format_money( $level->price, $level->currency ) ); ?></strong>
		</div>
		<?php endif; ?>
		<?php $this->render_addon_totals( 'order' ); ?>
		<?php
	}

	/**
	 * Rows for add-ons ticked in "Add to your order", and the total charged
	 * today. Hidden until something is ticked; extras.js fills them in.
	 *
	 * @param string $style "div" for the review panel, "order" for the order summary.
	 * @return void
	 */
	private function render_addon_totals( string $style ): void {
		$class = 'order' === $style ? ' class="ppaccess-order-total"' : '';
		?>
		<div<?php echo $class; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed markup. ?> data-ppaccess-addons-row hidden>
			<span><?php esc_html_e( 'Add-ons today', 'paywallproject' ); ?></span>
			<strong data-ppaccess-addons-due></strong>
		</div>
		<div<?php echo $class; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed markup. ?> data-ppaccess-total-row hidden>
			<span><?php esc_html_e( 'Total today', 'paywallproject' ); ?></span>
			<strong data-ppaccess-total-today></strong>
		</div>
		<?php
	}

	/**
	 * Render the TOS banner and required checkbox when the level has TOS enabled.
	 *
	 * @param object $level Subscription level object.
	 */
	private function render_tos_banner( $level ): void {
		if ( empty( $level->tos_enabled ) || '' === trim( (string) $level->tos_text ) ) {
			return;
		}
		?>
		<div class="ppaccess-tos-banner">
			<?php echo wp_kses_post( $level->tos_text ); ?>
		</div>
		<label class="ppaccess-tos-label">
			<input type="checkbox" name="tos_accepted" class="ppaccess-tos-checkbox" required>
			<span><?php esc_html_e( 'I agree to the terms above', 'paywallproject' ); ?></span>
		</label>
		<?php
	}

	/**
	 * Render the order-summary side panel shown in full-page and standalone layouts.
	 *
	 * @param object $level Subscription level object.
	 */
	private function render_checkout_order_summary( $level ): void {
		$items       = $this->checkout_summary_items( $level );
		$plain_lines = $this->checkout_summary_plain( $level );
		?>
		<?php $summary_is_free = $level->price <= 0 && ! $level->custom_amount_active(); ?>
		<div class="ppaccess-order-summary-panel">
			<p class="ppaccess-order-summary-kicker"><?php esc_html_e( 'Your subscription', 'paywallproject' ); ?></p>
			<h2><?php echo esc_html( $level->name ); ?></h2>
			<?php $included = $level instanceof \PaywallProjectAccess\Domain\Level ? IncludedLevels::line( $level ) : ''; ?>
			<?php if ( '' !== $included ) : ?>
				<p class="ppaccess-includes-free"><?php echo esc_html( $included ); ?></p>
			<?php endif; ?>
			<div class="ppaccess-order-summary-line">
				<span><?php esc_html_e( 'Due today:', 'paywallproject' ); ?></span>
				<strong data-ppaccess-amount-due>
					<?php
					if ( $summary_is_free ) {
						esc_html_e( 'Free', 'paywallproject' );
					} else {
						echo esc_html( ( 'paid_delay' === $level->trial_type && (int) $level->trial_period_count > 0 ) ? $this->format_money( $level->trial_amount, $level->currency ) : $this->format_money( $level->price, $level->currency ) );
					}
					?>
				</strong>
			</div>
			<?php if ( ! $summary_is_free ) : ?>
				<div class="ppaccess-order-summary-line">
					<span><?php esc_html_e( 'Billing', 'paywallproject' ); ?></span>
					<strong><?php echo esc_html( $this->checkout_billing_label( $level ) ); ?></strong>
				</div>
			<?php endif; ?>
		<?php if ( 'paid_delay' === $level->trial_type && (int) $level->trial_period_count > 0 ) : ?>
				<div class="ppaccess-order-summary-line">
					<span><?php esc_html_e( 'Billing starts', 'paywallproject' ); ?></span>
					<strong><?php printf( /* translators: 1: trial period count, 2: trial period unit. */ esc_html__( 'In %1$d %2$s', 'paywallproject' ), (int) $level->trial_period_count, esc_html( \PaywallProjectAccess\Support\IntervalLabels::unit( $level->trial_period_unit, (int) $level->trial_period_count ) ) ); ?></strong>
				</div>
				<div class="ppaccess-order-summary-notice" style="margin-top:10px;padding:10px 12px;background:#f0f4ff;border:1px solid #c7d2fe;border-radius:6px;font-size:13px;line-height:1.5">
					<?php
					printf(
						/* translators: 1: trial amount, 2: level name, 3: trial period count, 4: trial period unit, 5: subscription price and interval. */
						esc_html__( 'You\'ll be charged %1$s today. Your %2$s subscription begins in %3$d %4$s at %5$s.', 'paywallproject' ),
						'<strong>' . esc_html( $this->format_money( $level->trial_amount, $level->currency ) ) . '</strong>',
						esc_html( $level->name ),
						(int) $level->trial_period_count,
						esc_html( \PaywallProjectAccess\Support\IntervalLabels::unit( $level->trial_period_unit, (int) $level->trial_period_count ) ),
						'<strong>' . esc_html( $this->format_money( $level->price, $level->currency ) . '/' . \PaywallProjectAccess\Support\IntervalLabels::unit( $level->interval ) ) . '</strong>'
					);
					?>
				</div>
			<?php elseif ( (int) $level->trial_days > 0 ) : ?>
				<div class="ppaccess-order-summary-line">
					<span><?php esc_html_e( 'Trial', 'paywallproject' ); ?></span>
					<strong>
						<?php
						printf(
							/* translators: %d: number of trial days */
							esc_html__( '%d days free', 'paywallproject' ),
							(int) $level->trial_days
						);
						?>
					</strong>
				</div>
			<?php endif; ?>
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
	 * Build a human-readable billing-frequency label for the order summary.
	 *
	 * @param object $level Subscription level object.
	 * @return string Billing label (e.g. 'Every month', 'Lifetime access').
	 */
	private function checkout_billing_label( $level ): string {
		$key      = (string) ( $level->interval ? $level->interval : 'month' );
		$count    = max( 1, (int) $level->interval_count );
		$interval = \PaywallProjectAccess\Support\IntervalLabels::unit( $key );
		$unit     = \PaywallProjectAccess\Support\IntervalLabels::unit( $key, $count );

		if ( $level->recurring ) {
			return 1 === $count
				? sprintf( /* translators: %s: billing interval. */ __( 'Every %s', 'paywallproject' ), $interval )
				: sprintf( /* translators: 1: interval count, 2: interval unit. */ __( 'Every %1$d %2$s', 'paywallproject' ), $count, $unit );
		}

		if ( (int) $level->interval_count <= 0 ) {
			return __( 'Lifetime access', 'paywallproject' );
		}

		return 1 === $count
		? sprintf( /* translators: %s: access interval. */ __( 'Access for 1 %s', 'paywallproject' ), $interval )
		: sprintf( /* translators: 1: interval count, 2: interval unit. */ __( 'Access for %1$d %2$s', 'paywallproject' ), $count, $unit );
	}

	/**
	 * Build the list of bullet-point items shown in the order summary.
	 *
	 * @param object $level Subscription level object.
	 * @return string[] Up to 5 summary items.
	 */
	private function checkout_summary_items( $level ): array {
		$description = trim( wp_strip_all_tags( (string) $level->description ) );
		if ( '' !== $description ) {
			$lines_raw = preg_split( '/\r\n|\r|\n/', $description );
			$lines     = ( false !== $lines_raw ) ? $lines_raw : array();
			$all_lines = array_values( array_filter( array_map( 'trim', $lines ) ) );
			$items     = array();
			foreach ( $all_lines as $line ) {
				if ( preg_match( '/^[-*]\s+(.+)/', $line, $m ) ) {
					$items[] = $m[1];
				}
			}
			return array_slice( $items, 0, 5 );
		}

		$items = array( __( 'Access to protected content included in this level.', 'paywallproject' ) );
		if ( $level->recurring ) {
			$items[] = __( 'Renews automatically until canceled.', 'paywallproject' );
		} else {
			$items[] = __( 'Access starts after checkout is complete.', 'paywallproject' );
		}
		return $items;
	}

	/**
	 * The level description as plain summary lines, for descriptions that do
	 * not use bullet points.
	 *
	 * @param object $level Subscription level object.
	 * @return string[] Summary lines.
	 */
	private function checkout_summary_plain( $level ): array {
		$description = trim( wp_strip_all_tags( (string) $level->description ) );
		if ( '' === $description ) {
			return array();
		}
		$lines_raw = preg_split( '/\r\n|\r|\n/', $description );
		$lines     = ( false !== $lines_raw ) ? $lines_raw : array();
		$plain     = array();
		foreach ( array_map( 'trim', $lines ) as $line ) {
			if ( '' !== $line && ! preg_match( '/^[-*]\s+/', $line ) ) {
				$plain[] = $line;
			}
		}
		return $plain;
	}

	/**
	 * Render the billing and shipping address sections a level asks for.
	 *
	 * A level that asks for both chooses how (FormFields::ADDRESS_ORDER). By
	 * default both are asked for separately, billing first, as before. It can
	 * instead ask for one address and offer a ticked "… is the same as my …"
	 * box: shipping first, or billing first. While the box is ticked the
	 * second address stays hidden and a script copies the first into it, so
	 * everything that reads either set of fields (tax, Stripe, the saved
	 * addresses) gets the address the reader typed. Unticking it shows the
	 * second address to fill in.
	 *
	 * @param array<string,mixed> $ff            Level form field configuration.
	 * @param bool                $show_address  Whether the level shows the billing address.
	 * @param bool                $req_address   Whether the billing address is required.
	 * @param bool                $show_shipping Whether the level shows the shipping address.
	 * @param bool                $req_shipping  Whether the shipping address is required.
	 */
	private function render_address_sections( array $ff, bool $show_address, bool $req_address, bool $show_shipping, bool $req_shipping ): void {
		$default_state   = (string) ( $ff['shipping_default_state'] ?? '' );
		$default_country = (string) ( $ff['shipping_default_country'] ?? '' );
		$order           = FormFields::address_order( $ff );

		if ( ! ( $show_address && $show_shipping ) || FormFields::ADDRESSES_SEPARATE === $order ) {
			if ( $show_address ) {
				$this->render_address_fields( $req_address );
			}
			if ( $show_shipping ) {
				$this->render_shipping_fields( $req_shipping, $default_state, $default_country );
			}
			return;
		}

		$shipping_first = FormFields::ADDRESSES_SHIPPING_FIRST === $order;
		if ( $shipping_first ) {
			$this->render_shipping_fields( $req_shipping, $default_state, $default_country );
		} else {
			$this->render_address_fields( $req_address );
		}
		?>
		<label class="ppaccess-address-same">
			<?php if ( $shipping_first ) : ?>
				<input type="checkbox" name="billing_same_as_shipping" value="1" checked data-ppaccess-address-same data-from="shipping" data-to="address">
				<span><?php esc_html_e( 'Billing address is the same as my shipping address', 'paywallproject' ); ?></span>
			<?php else : ?>
				<input type="checkbox" name="shipping_same_as_billing" value="1" checked data-ppaccess-address-same data-from="address" data-to="shipping">
				<span><?php esc_html_e( 'Shipping address is the same as my billing address', 'paywallproject' ); ?></span>
			<?php endif; ?>
		</label>
		<div class="ppaccess-address-same-fields" data-ppaccess-address-same-fields hidden>
			<?php
			if ( $shipping_first ) {
				$this->render_address_fields( $req_address );
			} else {
				$this->render_shipping_fields( $req_shipping, $default_state, $default_country );
			}
			?>
		</div>
		<?php
		$this->render_address_same_script();
	}

	/**
	 * Output the script behind the "… is the same as my …" box, once.
	 *
	 * While the box is ticked it hides the second address, takes its required
	 * flags off (a hidden required field would block the form), puts those
	 * flags on the matching fields of the first address instead, and copies
	 * every change of the first address into the second. The box says which
	 * is which in data-from and data-to ("shipping" or "address").
	 */
	private function render_address_same_script(): void {
		static $done = false;
		if ( $done ) {
			return;
		}
		$done = true;
		\PaywallProjectAccess\Support\InlineAssets::script(
			<<<'PPACCESS_JS'
	(function () {
		var parts = ['line1', 'line2', 'city', 'postal_code', 'country'];
		function wire(box) {
			var form = box.form || box.closest('form') || document;
			var wrap = form.querySelector('[data-ppaccess-address-same-fields]');
			var src = box.getAttribute('data-from');
			var dst = box.getAttribute('data-to');
			if (!wrap || !src || !dst || box.getAttribute('data-ppaccess-wired')) { return; }
			box.setAttribute('data-ppaccess-wired', '1');
			var srcPattern = new RegExp('^' + src + '_');
			function field(prefix, part) { return form.querySelector('[name="' + prefix + '_' + part + '"]'); }
			function enabled(name) {
				var els = form.querySelectorAll('[name="' + name + '"]');
				for (var i = 0; i < els.length; i++) { if (!els[i].disabled) { return els[i]; } }
				return null;
			}
			function copy() {
				if (!box.checked) { return; }
				parts.forEach(function (part) {
					var from = field(src, part);
					var to = field(dst, part);
					if (!from || !to || to.value === from.value) { return; }
					to.value = from.value;
					if (part === 'country') { to.dispatchEvent(new Event('change', { bubbles: true })); }
				});
				var state = enabled(src + '_state');
				form.querySelectorAll('[name="' + dst + '_state"]').forEach(function (el) { el.value = state ? state.value : ''; });
			}
			function sync() {
				var same = box.checked;
				wrap.hidden = same;
				parts.forEach(function (part) {
					var hidden = field(dst, part);
					var shown = field(src, part);
					if (!hidden) { return; }
					if (same && hidden.required) {
						hidden.required = false;
						hidden.setAttribute('data-ppaccess-was-required', '1');
						if (shown && !shown.required) {
							shown.required = true;
							shown.setAttribute('data-ppaccess-made-required', '1');
						}
					} else if (!same && hidden.getAttribute('data-ppaccess-was-required')) {
						hidden.required = true;
						hidden.removeAttribute('data-ppaccess-was-required');
						if (shown && shown.getAttribute('data-ppaccess-made-required')) {
							shown.required = false;
							shown.removeAttribute('data-ppaccess-made-required');
						}
					}
				});
				copy();
			}
			box.addEventListener('change', sync);
			form.addEventListener('input', function (e) { if (e.target && srcPattern.test(e.target.name || '')) { copy(); } });
			form.addEventListener('change', function (e) { if (e.target && srcPattern.test(e.target.name || '')) { copy(); } });
			form.addEventListener('submit', copy, true);
			sync();
		}
		document.querySelectorAll('[data-ppaccess-address-same]').forEach(wire);
	}());
	PPACCESS_JS
		);
	}

	/**
	 * Render billing address fields.
	 *
	 * @param bool $required Whether address fields are required.
	 */
	public function render_address_fields( bool $required = true ): void {
		$req_attr = $required ? 'required' : '';
		$req_mark = $required ? ' <span aria-hidden="true">*</span>' : '';
		$uid      = 'addr';
		?>
		<h3 class="ppaccess-form-section"><?php esc_html_e( 'Billing address', 'paywallproject' ); ?></h3>
		<div class="ppaccess-form-grid">
			<div class="ppaccess-form-field ppaccess-full">
				<label for="ppaccess-address-line1"><?php esc_html_e( 'Street address', 'paywallproject' ); ?><?php echo wp_kses( $req_mark, array( 'span' => array( 'aria-hidden' => true ) ) ); ?></label>
				<input type="text" id="ppaccess-address-line1" name="address_line1" autocomplete="address-line1" <?php echo esc_attr( $req_attr ); ?>>
			</div>
			<div class="ppaccess-form-field ppaccess-full">
				<label for="ppaccess-address-line2"><?php esc_html_e( 'Apt, suite, unit (optional)', 'paywallproject' ); ?></label>
				<input type="text" id="ppaccess-address-line2" name="address_line2" autocomplete="address-line2">
			</div>
			<div class="ppaccess-form-field">
				<label for="ppaccess-address-city"><?php esc_html_e( 'City', 'paywallproject' ); ?><?php echo wp_kses( $req_mark, array( 'span' => array( 'aria-hidden' => true ) ) ); ?></label>
				<input type="text" id="ppaccess-address-city" name="address_city" autocomplete="address-level2" <?php echo esc_attr( $req_attr ); ?>>
			</div>
			<div class="ppaccess-form-field">
				<label for="ppaccess-address-country"><?php esc_html_e( 'Country', 'paywallproject' ); ?><?php echo wp_kses( $req_mark, array( 'span' => array( 'aria-hidden' => true ) ) ); ?></label>
				<select id="ppaccess-address-country" name="address_country" autocomplete="country" <?php echo esc_attr( $req_attr ); ?> data-ppaccess-country="<?php echo esc_attr( $uid ); ?>">
					<option value=""><?php esc_html_e( '— Select country —', 'paywallproject' ); ?></option>
				<?php foreach ( self::country_options() as $code => $label ) : ?>
						<option value="<?php echo esc_attr( $code ); ?>"><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
			</div>
			<div class="ppaccess-form-field" id="ppaccess-<?php echo esc_attr( $uid ); ?>-state-us" style="display:none">
				<label for="ppaccess-address-state-us"><?php esc_html_e( 'State', 'paywallproject' ); ?></label>
				<select id="ppaccess-address-state-us" name="address_state" autocomplete="address-level1" disabled>
					<option value=""><?php esc_html_e( '— Select state —', 'paywallproject' ); ?></option>
				<?php foreach ( self::us_state_options() as $abbr => $name ) : ?>
						<option value="<?php echo esc_attr( $abbr ); ?>"><?php echo esc_html( $name ); ?></option>
					<?php endforeach; ?>
				</select>
			</div>
			<div class="ppaccess-form-field" id="ppaccess-<?php echo esc_attr( $uid ); ?>-state-other">
				<label for="ppaccess-address-state-other"><?php esc_html_e( 'State / Province', 'paywallproject' ); ?></label>
				<input type="text" id="ppaccess-address-state-other" name="address_state" autocomplete="address-level1" placeholder="<?php esc_attr_e( 'Optional', 'paywallproject' ); ?>">
			</div>
			<div class="ppaccess-form-field">
				<label for="ppaccess-address-postal"><?php esc_html_e( 'Postal code', 'paywallproject' ); ?><?php echo wp_kses( $req_mark, array( 'span' => array( 'aria-hidden' => true ) ) ); ?></label>
				<input type="text" id="ppaccess-address-postal" name="address_postal_code" autocomplete="postal-code" <?php echo esc_attr( $req_attr ); ?>>
			</div>
		</div>
		<?php
		$this->render_country_state_script( $uid );
	}

	/**
	 * Render shipping address fields.
	 *
	 * @param bool   $required        Whether shipping fields are required.
	 * @param string $default_state   Default state value.
	 * @param string $default_country Default country code.
	 */
	public function render_shipping_fields( bool $required = true, string $default_state = '', string $default_country = '' ): void {
		$req_attr       = $required ? 'required' : '';
		$req_mark       = $required ? ' <span aria-hidden="true">*</span>' : '';
		$uid            = 'ship';
		$preset_country = strtoupper( $default_country );
		$preset_state   = strtoupper( $default_state );
		$is_us_preset   = 'US' === $preset_country;
		?>
		<h3 class="ppaccess-form-section"><?php esc_html_e( 'Shipping address', 'paywallproject' ); ?></h3>
		<div class="ppaccess-form-grid">
			<div class="ppaccess-form-field ppaccess-full">
				<label for="ppaccess-shipping-line1"><?php esc_html_e( 'Street address', 'paywallproject' ); ?><?php echo wp_kses( $req_mark, array( 'span' => array( 'aria-hidden' => true ) ) ); ?></label>
				<input type="text" id="ppaccess-shipping-line1" name="shipping_line1" autocomplete="shipping address-line1" <?php echo esc_attr( $req_attr ); ?>>
			</div>
			<div class="ppaccess-form-field ppaccess-full">
				<label for="ppaccess-shipping-line2"><?php esc_html_e( 'Apt, suite, unit (optional)', 'paywallproject' ); ?></label>
				<input type="text" id="ppaccess-shipping-line2" name="shipping_line2" autocomplete="shipping address-line2">
			</div>
			<div class="ppaccess-form-field">
				<label for="ppaccess-shipping-city"><?php esc_html_e( 'City', 'paywallproject' ); ?><?php echo wp_kses( $req_mark, array( 'span' => array( 'aria-hidden' => true ) ) ); ?></label>
				<input type="text" id="ppaccess-shipping-city" name="shipping_city" autocomplete="shipping address-level2" <?php echo esc_attr( $req_attr ); ?>>
			</div>
			<div class="ppaccess-form-field">
				<label for="ppaccess-shipping-country"><?php esc_html_e( 'Country', 'paywallproject' ); ?><?php echo wp_kses( $req_mark, array( 'span' => array( 'aria-hidden' => true ) ) ); ?></label>
				<select id="ppaccess-shipping-country" name="shipping_country" autocomplete="shipping country" <?php echo esc_attr( $req_attr ); ?> data-ppaccess-country="<?php echo esc_attr( $uid ); ?>">
					<option value=""><?php esc_html_e( '— Select country —', 'paywallproject' ); ?></option>
				<?php foreach ( self::country_options() as $code => $label ) : ?>
						<option value="<?php echo esc_attr( $code ); ?>"<?php selected( $code, $preset_country ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
			</div>
			<div class="ppaccess-form-field" id="ppaccess-<?php echo esc_attr( $uid ); ?>-state-us"<?php echo $is_us_preset ? '' : ' style="display:none"'; ?>>
				<label for="ppaccess-shipping-state-us"><?php esc_html_e( 'State', 'paywallproject' ); ?></label>
				<select id="ppaccess-shipping-state-us" name="shipping_state" autocomplete="shipping address-level1"<?php echo $is_us_preset ? '' : ' disabled'; ?>>
					<option value=""><?php esc_html_e( '— Select state —', 'paywallproject' ); ?></option>
				<?php foreach ( self::us_state_options() as $abbr => $name ) : ?>
						<option value="<?php echo esc_attr( $abbr ); ?>"<?php selected( $abbr, $is_us_preset ? $preset_state : '' ); ?>><?php echo esc_html( $name ); ?></option>
					<?php endforeach; ?>
				</select>
			</div>
			<div class="ppaccess-form-field" id="ppaccess-<?php echo esc_attr( $uid ); ?>-state-other"<?php echo $is_us_preset ? ' style="display:none"' : ''; ?>>
				<label for="ppaccess-shipping-state-other"><?php esc_html_e( 'State / Province', 'paywallproject' ); ?></label>
				<input type="text" id="ppaccess-shipping-state-other" name="shipping_state" autocomplete="shipping address-level1" placeholder="<?php esc_attr_e( 'Optional', 'paywallproject' ); ?>" value="<?php echo $is_us_preset ? '' : esc_attr( $default_state ); ?>"<?php echo $is_us_preset ? ' disabled' : ''; ?>>
			</div>
			<div class="ppaccess-form-field">
				<label for="ppaccess-shipping-postal"><?php esc_html_e( 'Postal code', 'paywallproject' ); ?><?php echo wp_kses( $req_mark, array( 'span' => array( 'aria-hidden' => true ) ) ); ?></label>
				<input type="text" id="ppaccess-shipping-postal" name="shipping_postal_code" autocomplete="shipping postal-code" <?php echo esc_attr( $req_attr ); ?>>
			</div>
		</div>
		<?php
		$this->render_country_state_script( $uid );
	}

	/**
	 * Output inline JS that toggles the state field based on the selected country.
	 *
	 * @param string $uid Unique prefix used to target the correct DOM elements.
	 */
	private function render_country_state_script( string $uid ): void {
		?>
		<?php
		\PaywallProjectAccess\Support\InlineAssets::script(
			<<<'PPACCESS_JS'
	(function () {
		var uid = __PPACCESS_UID__;
		var countryEl = document.querySelector('[data-ppaccess-country="' + uid + '"]');
		if (!countryEl) { return; }
		function toggleState() {
			var isUs = countryEl.value === 'US';
			var usEl    = document.getElementById('ppaccess-' + uid + '-state-us');
			var otherEl = document.getElementById('ppaccess-' + uid + '-state-other');
			if (!usEl || !otherEl) { return; }
			usEl.style.display    = isUs ? '' : 'none';
			otherEl.style.display = isUs ? 'none' : '';
			var usSelect    = usEl.querySelector('select');
			var otherInput  = otherEl.querySelector('input');
			if (usSelect)   { usSelect.disabled   = !isUs; }
			if (otherInput) { otherInput.disabled  = isUs; }
		}
		toggleState();
		countryEl.addEventListener('change', toggleState);
	}());
	PPACCESS_JS,
			array(),
			array(
				'__PPACCESS_UID__' => $uid,
			)
		);
		?>
		<?php
	}

	/**
	 * Return an associative array of supported country codes and display names.
	 *
	 * @return array<string,string> Country-code => country-name map.
	 */
	public static function country_options(): array {
		return array(
			'US' => 'United States',
			'CA' => 'Canada',
			'GB' => 'United Kingdom',
			'AU' => 'Australia',
			'AT' => 'Austria',
			'BE' => 'Belgium',
			'BR' => 'Brazil',
			'BG' => 'Bulgaria',
			'HR' => 'Croatia',
			'CY' => 'Cyprus',
			'CZ' => 'Czech Republic',
			'DK' => 'Denmark',
			'EE' => 'Estonia',
			'FI' => 'Finland',
			'FR' => 'France',
			'DE' => 'Germany',
			'GR' => 'Greece',
			'HK' => 'Hong Kong',
			'HU' => 'Hungary',
			'IN' => 'India',
			'ID' => 'Indonesia',
			'IE' => 'Ireland',
			'IL' => 'Israel',
			'IT' => 'Italy',
			'JP' => 'Japan',
			'LV' => 'Latvia',
			'LT' => 'Lithuania',
			'LU' => 'Luxembourg',
			'MY' => 'Malaysia',
			'MT' => 'Malta',
			'MX' => 'Mexico',
			'NL' => 'Netherlands',
			'NZ' => 'New Zealand',
			'NO' => 'Norway',
			'PL' => 'Poland',
			'PT' => 'Portugal',
			'RO' => 'Romania',
			'SG' => 'Singapore',
			'SK' => 'Slovakia',
			'SI' => 'Slovenia',
			'ZA' => 'South Africa',
			'KR' => 'South Korea',
			'ES' => 'Spain',
			'SE' => 'Sweden',
			'CH' => 'Switzerland',
			'TW' => 'Taiwan',
			'TH' => 'Thailand',
			'TR' => 'Turkey',
			'AE' => 'United Arab Emirates',
			'VN' => 'Vietnam',
		);
	}

	/**
	 * Return an associative array of US state abbreviations and full names.
	 *
	 * @return array<string,string> State-abbreviation => state-name map.
	 */
	public static function us_state_options(): array {
		return array(
			'AL' => 'Alabama',
			'AK' => 'Alaska',
			'AZ' => 'Arizona',
			'AR' => 'Arkansas',
			'CA' => 'California',
			'CO' => 'Colorado',
			'CT' => 'Connecticut',
			'DE' => 'Delaware',
			'FL' => 'Florida',
			'GA' => 'Georgia',
			'HI' => 'Hawaii',
			'ID' => 'Idaho',
			'IL' => 'Illinois',
			'IN' => 'Indiana',
			'IA' => 'Iowa',
			'KS' => 'Kansas',
			'KY' => 'Kentucky',
			'LA' => 'Louisiana',
			'ME' => 'Maine',
			'MD' => 'Maryland',
			'MA' => 'Massachusetts',
			'MI' => 'Michigan',
			'MN' => 'Minnesota',
			'MS' => 'Mississippi',
			'MO' => 'Missouri',
			'MT' => 'Montana',
			'NE' => 'Nebraska',
			'NV' => 'Nevada',
			'NH' => 'New Hampshire',
			'NJ' => 'New Jersey',
			'NM' => 'New Mexico',
			'NY' => 'New York',
			'NC' => 'North Carolina',
			'ND' => 'North Dakota',
			'OH' => 'Ohio',
			'OK' => 'Oklahoma',
			'OR' => 'Oregon',
			'PA' => 'Pennsylvania',
			'RI' => 'Rhode Island',
			'SC' => 'South Carolina',
			'SD' => 'South Dakota',
			'TN' => 'Tennessee',
			'TX' => 'Texas',
			'UT' => 'Utah',
			'VT' => 'Vermont',
			'VA' => 'Virginia',
			'WA' => 'Washington',
			'WV' => 'West Virginia',
			'WI' => 'Wisconsin',
			'WY' => 'Wyoming',
			'DC' => 'District of Columbia',
			'PR' => 'Puerto Rico',
			'GU' => 'Guam',
			'VI' => 'U.S. Virgin Islands',
		);
	}

	/**
	 * Format a monetary amount using the site's currency formatter.
	 *
	 * @param float  $amount   Amount to format.
	 * @param string $currency ISO currency code.
	 * @return string Formatted money string.
	 */
	private function format_money( float $amount, string $currency ): string {
		return $this->formatter()->format( $amount, $currency );
	}

	/**
	 * Get (or lazily create) the CurrencyFormatter instance.
	 *
	 * @return CurrencyFormatter Currency formatter.
	 */
	private function formatter(): CurrencyFormatter {
		return $this->currency_formatter ?? new CurrencyFormatter( $this->settings );
	}
}
