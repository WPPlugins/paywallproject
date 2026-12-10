<?php
/**
 * Gift subscription shortcodes.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Frontend;

use PaywallProjectAccess\Domain\Level;
use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Gateways\Stripe\StripeGateway;
use PaywallProjectAccess\Subscriptions\FormFields;
use PaywallProjectAccess\Subscriptions\Gifts;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Support\CurrencyFormatter;
use PaywallProjectAccess\Support\ScriptTranslations;
use PaywallProjectAccess\Support\Settings;

/**
 * Gift subscription shortcodes.
 *
 * @package PaywallProjectAccess
 */
final class GiftShortcodes {

	/**
	 * Constructor.
	 *
	 * @param Gifts             $gifts              The gifts service.
	 * @param LevelRepository   $levels             The level repository.
	 * @param Settings          $settings           The settings service.
	 * @param StripeGateway     $stripe             The Stripe gateway.
	 * @param CurrencyFormatter $currency_formatter The currency formatter.
	 * @param ExtrasView|null   $extras_view        Products a gift can carry.
	 */
	public function __construct(
		private readonly Gifts $gifts,
		private readonly LevelRepository $levels,
		private readonly Settings $settings,
		private readonly StripeGateway $stripe,
		private readonly CurrencyFormatter $currency_formatter,
		private readonly ?ExtrasView $extras_view = null
	) {}

	/**
	 * Register shortcodes and assets.
	 *
	 * @return void
	 */
	public function register(): void {
		add_shortcode( 'ppaccess_gift_subscriptions', array( $this, 'gift_subscriptions' ) );
		add_shortcode( 'ppaccess_gift_redemptions', array( $this, 'gift_redemptions' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'register_assets' ) );
		add_action( 'template_redirect', array( $this, 'maybe_redirect_gift_token' ) );
	}

	/**
	 * Redirect ?ppaccess_gift=TOKEN to the configured redemption page when the
	 * current page is not already the redemption page. This lets gift emails
	 * point to the site root and still land the recipient on the right form.
	 *
	 * @return void
	 */
	public function maybe_redirect_gift_token(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public gift link; the redeem token is the credential and is validated before use.
		if ( empty( $_GET['ppaccess_gift'] ) ) {
			return;
		}
		$redemption_page_id = (int) $this->settings->get( 'page_for_gift_redemptions', 0 );
		if ( $redemption_page_id <= 0 ) {
			return;
		}
		// Already on the redemption page — let the shortcode handle it.
		if ( is_page( $redemption_page_id ) ) {
			return;
		}
		$token       = sanitize_text_field( wp_unslash( (string) $_GET['ppaccess_gift'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public gift link; the redeem token is the credential and is validated before use.
		$base        = (string) get_permalink( $redemption_page_id );
		$redirect_to = add_query_arg( 'ppaccess_gift', rawurlencode( $token ), $base );
		wp_safe_redirect( $redirect_to, 302 );
		exit;
	}

	/**
	 * Register frontend assets.
	 *
	 * @return void
	 */
	public function register_assets(): void {
		wp_register_style(
			'ppaccess-frontend',
			PPACCESS_PLUGIN_URL . 'assets/frontend/css/paywall.css',
			array(),
			PPACCESS_VERSION
		);
		$anet_enabled   = \PaywallProjectAccess\Gateways\GatewayResolver::is_authorizenet_enabled( $this->settings );
		$active_gateway = \PaywallProjectAccess\Gateways\GatewayResolver::active_id_from_settings( $this->settings );
		$is_anet        = $anet_enabled && 'authorizenet' === $active_gateway;
		$anet           = $is_anet ? new \PaywallProjectAccess\Gateways\AuthorizeNet\AuthorizeNetGateway( $this->settings ) : null;

		// phpcs:ignore PluginCheck.CodeAnalysis.EnqueuedResourceOffloading.OffloadedContent -- Stripe requires Stripe.js to load from js.stripe.com for PCI compliance; listed under External services in readme.txt.
		wp_register_script( 'ppaccess-stripe', 'https://js.stripe.com/v3/', array(), PPACCESS_VERSION, true );
		if ( $is_anet && null !== $anet ) {
			// phpcs:ignore PluginCheck.CodeAnalysis.EnqueuedResourceOffloading.OffloadedContent -- Authorize.net requires Accept.js to load from authorize.net for PCI SAQ A-EP compliance.
			wp_register_script( 'ppaccess-authorizenet', $anet->accept_js_url(), array(), PPACCESS_VERSION, true );
		}
		$this->register_core_scripts( $is_anet );
		$gift_deps = array(
			'wp-i18n',
			$is_anet ? 'ppaccess-authorizenet' : 'ppaccess-stripe',
			'ppaccess-core-api',
			'ppaccess-core-money',
			'ppaccess-core-coupon',
			'ppaccess-core-captcha',
			'ppaccess-core-stripe-card',
			'ppaccess-core-email-code',
		);
		if ( $is_anet ) {
			$gift_deps[] = 'ppaccess-core-authorizenet-card';
		}
		wp_register_script(
			'ppaccess-gifts',
			PPACCESS_PLUGIN_URL . 'assets/frontend/js/gifts.js',
			$gift_deps,
			PPACCESS_VERSION,
			true
		);
		ScriptTranslations::attach( 'ppaccess-gifts' );
		wp_localize_script(
			'ppaccess-gifts',
			'ppaccessGifts',
			array(
				'rest'                    => esc_url_raw( rest_url( 'ppaccess/v1' ) ),
				'nonce'                   => wp_create_nonce( 'wp_rest' ),
				'payment_gateway'         => $active_gateway,
				'publishable_key'         => $is_anet ? '' : $this->publishable_key(),
				// Empty unless the site charges through the PaywallProject
				// platform. Stripe.js needs it there: the payment is created on
				// the publisher's connected account, and without naming it the
				// browser builds one for the platform's account instead.
				'stripe_account'          => $is_anet ? '' : $this->stripe->connected_account_id(),
				'authorizenet_login_id'   => ( $is_anet && null !== $anet ) ? $anet->api_login_id() : '',
				'authorizenet_client_key' => ( $is_anet && null !== $anet ) ? $anet->client_key() : '',
				'currency_format'         => $this->currency_formatter->script_config(),
				'account_url'             => $this->account_url(),
				// The gift checkout charges a card, so it carries the CAPTCHA.
				'captcha_provider'        => (string) $this->settings->get( 'captcha_provider', 'none' ),
				'captcha_site_key'        => (string) $this->settings->get( 'captcha_site_key', '' ),
			)
		);
	}

	/**
	 * Gift subscriptions shortcode handler.
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string The rendered shortcode.
	 */
	public function gift_subscriptions( array $atts = array() ): string {
		$atts   = shortcode_atts(
			array(
				'page_template' => '',
				'level_ids'     => '',
			),
			$atts,
			'ppaccess_gift_subscriptions'
		);
		$levels = $this->giftable_levels( $atts['level_ids'] );
		wp_enqueue_style( 'ppaccess-frontend' );
		if ( 'authorizenet' === \PaywallProjectAccess\Gateways\GatewayResolver::active_id_from_settings( $this->settings ) ) {
			wp_enqueue_script( 'ppaccess-authorizenet' );
		} else {
			wp_enqueue_script( 'ppaccess-stripe' );
		}
		wp_enqueue_script( 'ppaccess-gifts' );

		if ( empty( $levels ) ) {
			return '<div class="ppaccess-empty">' . esc_html__( 'No giftable subscription levels are available yet.', 'paywallproject' ) . '</div>';
		}

		return $this->render_gift_checkout( $levels, $this->gift_checkout_page_template( sanitize_key( (string) $atts['page_template'] ) ) );
	}

	/**
	 * Render gift checkout.
	 *
	 * @param Level[] $levels   The subscription levels.
	 * @param string  $template The page template.
	 * @return string The rendered checkout.
	 */
	private function render_gift_checkout( array $levels, string $template ): string {
		$uid = wp_unique_id( 'ppaccess-gift-' );

		ob_start();
		try {
			if ( 'default' === $template ) {
				$this->render_default_gift_checkout( $levels, $uid );
			} else {
				$this->render_full_page_gift_checkout( $levels, $uid );
			}
		} finally {
			$html = (string) ob_get_clean();
		}
		return $html;
	}

	/**
	 * Render default gift checkout template.
	 *
	 * @param Level[] $levels The subscription levels.
	 * @param string  $uid    The unique ID.
	 * @return void
	 */
	private function render_default_gift_checkout( array $levels, string $uid ): void {
		?>
			<section class="ppaccess-subscribe ppaccess-subscribe--layout-default ppaccess-subscribe--template-default ppaccess-gift-checkout ppaccess-gift-checkout--template-default" data-ppaccess-gift-checkout>
				<div class="ppaccess-gift-message" data-ppaccess-gift-message hidden></div>
				<form class="ppaccess-gift-form" data-ppaccess-gift-form>
					<h2><?php esc_html_e( 'Gift subscription', 'paywallproject' ); ?></h2>
					<div class="ppaccess-gift-inline-summary">
						<?php $this->render_gift_order_summary(); ?>
					</div>
					<?php $this->render_gift_checkout_fields( $levels, $uid ); ?>
					<?php $this->render_gift_submit_button(); ?>
				</form>
			</section>
		<?php
	}

	/**
	 * Render full page gift checkout template.
	 *
	 * @param Level[] $levels The subscription levels.
	 * @param string  $uid    The unique ID.
	 * @return void
	 */
	private function render_full_page_gift_checkout( array $levels, string $uid ): void {
		?>
		<section class="ppaccess-subscribe ppaccess-subscribe--layout-default ppaccess-subscribe--template-full_page ppaccess-gift-checkout ppaccess-gift-checkout--template-full_page" data-ppaccess-gift-checkout>
			<div class="ppaccess-gift-message" data-ppaccess-gift-message hidden></div>
			<form class="ppaccess-gift-form" data-ppaccess-gift-form>
				<div class="ppaccess-checkout-fullpage">
					<div class="ppaccess-checkout-main">
						<div class="ppaccess-checkout-form-wrap">
							<h1 class="ppaccess-checkout-title"><?php esc_html_e( 'Gift subscription', 'paywallproject' ); ?></h1>
							<?php $this->render_gift_checkout_fields( $levels, $uid ); ?>
							<?php $this->render_gift_submit_button(); ?>
						</div>
					</div>

					<aside class="ppaccess-checkout-summary ppaccess-gift-review" aria-label="<?php esc_attr_e( 'Gift order summary', 'paywallproject' ); ?>">
						<?php $this->render_gift_order_summary(); ?>
					</aside>
				</div>
			</form>
		</section>
		<?php
	}

	/**
	 * Render gift checkout fields.
	 *
	 * @param Level[] $levels The subscription levels.
	 * @param string  $uid    The unique ID.
	 * @return void
	 */
	private function render_gift_checkout_fields( array $levels, string $uid ): void {
		?>
		<h3 class="ppaccess-form-section"><?php esc_html_e( 'Gift', 'paywallproject' ); ?></h3>
		<div class="ppaccess-form-grid">
			<div class="ppaccess-form-field ppaccess-full">
				<label for="<?php echo esc_attr( $uid . 'level' ); ?>"><?php esc_html_e( 'Subscription level', 'paywallproject' ); ?></label>
				<select id="<?php echo esc_attr( $uid . 'level' ); ?>" name="level" required data-ppaccess-gift-level>
					<option value=""><?php esc_html_e( 'Select a gift', 'paywallproject' ); ?></option>
					<?php foreach ( $levels as $level ) : ?>
						<?php
						$price_label    = $this->currency_formatter->format( $level->price, $level->currency );
						$duration_label = $this->duration_label( $level );
						?>
						<option
							value="<?php echo esc_attr( $level->slug ); ?>"
							data-label="<?php echo esc_attr( $level->name ); ?>"
							data-price-label="<?php echo esc_attr( $price_label ); ?>"
							data-duration="<?php echo esc_attr( $duration_label ); ?>"
							data-amount="<?php echo esc_attr( (string) (int) round( $level->price * 100 ) ); ?>"
							data-currency="<?php echo esc_attr( strtolower( $level->currency ) ); ?>"
						>
							<?php echo esc_html( sprintf( '%1$s — %2$s · %3$s', $level->name, $price_label, $duration_label ) ); ?>
						</option>
					<?php endforeach; ?>
				</select>
			</div>
		</div>

		<h3 class="ppaccess-form-section"><?php esc_html_e( 'Recipient', 'paywallproject' ); ?></h3>
		<div class="ppaccess-form-grid">
			<div class="ppaccess-form-field">
				<label for="<?php echo esc_attr( $uid . 'recipient-first-name' ); ?>"><?php esc_html_e( 'First Name', 'paywallproject' ); ?> <span aria-hidden="true">*</span></label>
				<input id="<?php echo esc_attr( $uid . 'recipient-first-name' ); ?>" type="text" name="recipient_first_name" autocomplete="given-name" required>
			</div>
			<div class="ppaccess-form-field">
				<label for="<?php echo esc_attr( $uid . 'recipient-last-name' ); ?>"><?php esc_html_e( 'Last Name', 'paywallproject' ); ?> <span aria-hidden="true">*</span></label>
				<input id="<?php echo esc_attr( $uid . 'recipient-last-name' ); ?>" type="text" name="recipient_last_name" autocomplete="family-name" required>
			</div>
			<div class="ppaccess-form-field ppaccess-full">
				<label for="<?php echo esc_attr( $uid . 'recipient-email' ); ?>"><?php esc_html_e( 'Recipient email', 'paywallproject' ); ?> <span aria-hidden="true">*</span></label>
				<input id="<?php echo esc_attr( $uid . 'recipient-email' ); ?>" type="email" name="recipient_email" autocomplete="email" required>
			</div>
		</div>

		<h3 class="ppaccess-form-section"><?php esc_html_e( 'Buyer', 'paywallproject' ); ?></h3>
		<div class="ppaccess-form-grid">
			<div class="ppaccess-form-field">
				<label for="<?php echo esc_attr( $uid . 'purchaser-first-name' ); ?>"><?php esc_html_e( 'First Name', 'paywallproject' ); ?> <span aria-hidden="true">*</span></label>
				<input id="<?php echo esc_attr( $uid . 'purchaser-first-name' ); ?>" type="text" name="purchaser_first_name" autocomplete="billing given-name" required>
			</div>
			<div class="ppaccess-form-field">
				<label for="<?php echo esc_attr( $uid . 'purchaser-last-name' ); ?>"><?php esc_html_e( 'Last Name', 'paywallproject' ); ?> <span aria-hidden="true">*</span></label>
				<input id="<?php echo esc_attr( $uid . 'purchaser-last-name' ); ?>" type="text" name="purchaser_last_name" autocomplete="billing family-name" required>
			</div>
			<div class="ppaccess-form-field ppaccess-full">
				<label for="<?php echo esc_attr( $uid . 'purchaser-email' ); ?>"><?php esc_html_e( 'Buyer email', 'paywallproject' ); ?> <span aria-hidden="true">*</span></label>
				<input id="<?php echo esc_attr( $uid . 'purchaser-email' ); ?>" type="email" name="purchaser_email" autocomplete="billing email" required>
			</div>
		</div>

		<h3 class="ppaccess-form-section"><?php esc_html_e( 'Delivery', 'paywallproject' ); ?></h3>
		<div class="ppaccess-form-grid">
			<div class="ppaccess-form-field ppaccess-full">
				<label for="<?php echo esc_attr( $uid . 'delivery-at' ); ?>"><?php esc_html_e( 'Delivery date', 'paywallproject' ); ?></label>
				<input id="<?php echo esc_attr( $uid . 'delivery-at' ); ?>" type="date" name="delivery_at" min="<?php echo esc_attr( gmdate( 'Y-m-d' ) ); ?>">
			</div>
			<?php if ( 1 === (int) $this->settings->get( 'gift_allow_message', 1 ) ) : ?>
				<div class="ppaccess-form-field ppaccess-full">
					<label for="<?php echo esc_attr( $uid . 'message' ); ?>"><?php esc_html_e( 'Gift message', 'paywallproject' ); ?></label>
					<textarea id="<?php echo esc_attr( $uid . 'message' ); ?>" name="message" rows="4" maxlength="1200"></textarea>
				</div>
			<?php endif; ?>
		</div>

		<h3 class="ppaccess-form-section"><?php esc_html_e( 'Discount', 'paywallproject' ); ?></h3>
		<div class="ppaccess-form-grid ppaccess-gift-coupon">
			<div class="ppaccess-form-field ppaccess-full">
				<label for="<?php echo esc_attr( $uid . 'coupon' ); ?>"><?php esc_html_e( 'Coupon code', 'paywallproject' ); ?></label>
				<input id="<?php echo esc_attr( $uid . 'coupon' ); ?>" type="text" name="coupon" autocomplete="off">
			</div>
			<div class="ppaccess-form-field ppaccess-full">
				<p class="ppaccess-gift-coupon-message" role="status" aria-live="polite" data-ppaccess-gift-coupon-message></p>
			</div>
		</div>
		<?php
		$products = null !== $this->extras_view ? $this->extras_view->gift_section() : '';
		if ( '' !== $products ) {
			wp_enqueue_script( 'ppaccess-extras' );
			echo $products; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in ExtrasView.
		}
		?>

			<h3 class="ppaccess-form-section"><?php esc_html_e( 'Payment info', 'paywallproject' ); ?></h3>
			<div class="ppaccess-form-field ppaccess-full ppaccess-gift-payment">
				<div
					id="<?php echo esc_attr( $uid . 'payment-element' ); ?>"
					class="ppaccess-card-element ppaccess-gift-card-element"
					data-ppaccess-gift-payment-element
				></div>
				<div class="ppaccess-card-errors" role="alert" data-ppaccess-gift-card-errors></div>
			</div>
			<?php
	}

	/**
	 * Render gift order summary.
	 *
	 * @return void
	 */
	private function render_gift_order_summary(): void {
		?>
		<div class="ppaccess-order-summary-panel">
			<p class="ppaccess-order-summary-kicker"><?php esc_html_e( 'Gift order', 'paywallproject' ); ?></p>
			<h2 data-ppaccess-gift-summary-plan><?php esc_html_e( 'Select a gift', 'paywallproject' ); ?></h2>
			<div class="ppaccess-order-summary-line">
				<span><?php esc_html_e( 'Access', 'paywallproject' ); ?></span>
				<strong data-ppaccess-gift-summary-duration><?php esc_html_e( 'Pending', 'paywallproject' ); ?></strong>
			</div>
			<div class="ppaccess-order-summary-line">
				<span><?php esc_html_e( 'Delivery', 'paywallproject' ); ?></span>
				<strong data-ppaccess-gift-summary-delivery><?php esc_html_e( 'Today', 'paywallproject' ); ?></strong>
			</div>
			<div class="ppaccess-gift-total">
				<span><?php esc_html_e( 'Total', 'paywallproject' ); ?></span>
				<strong data-ppaccess-gift-summary-total><?php esc_html_e( 'Select a gift', 'paywallproject' ); ?></strong>
			</div>
			<?php if ( (bool) $this->settings->get( 'stripe_tax_enabled' ) ) : ?>
				<p class="ppaccess-order-summary-tax" style="margin:4px 0 0;font-size:13px;color:#64748b"><?php esc_html_e( 'Plus sales tax, worked out when you pay.', 'paywallproject' ); ?></p>
			<?php endif; ?>
			<div class="ppaccess-order-summary-includes">
				<p><?php esc_html_e( 'Included', 'paywallproject' ); ?></p>
				<ul>
					<li><?php esc_html_e( 'Gift delivery by email.', 'paywallproject' ); ?></li>
					<li><?php esc_html_e( 'Recipient redeems into their own account.', 'paywallproject' ); ?></li>
				</ul>
			</div>
			<p class="ppaccess-order-summary-secure" data-ppaccess-gift-summary-stage><?php esc_html_e( 'Ready when your gift details are complete.', 'paywallproject' ); ?></p>
		</div>
		<?php
	}

	/**
	 * Render gift submit button.
	 *
	 * @return void
	 */
	private function render_gift_submit_button(): void {
		?>
		<?php do_action( 'ppaccess_captcha_fields', 'gift' ); ?>
		<button class="ppaccess-button ppaccess-subscribe-button" type="submit" data-ppaccess-gift-submit><?php esc_html_e( 'Pay now', 'paywallproject' ); ?></button>
		<?php
	}

	/**
	 * Get gift checkout page template.
	 *
	 * @param string $shortcode_template The shortcode template.
	 * @return string The page template.
	 */
	private function gift_checkout_page_template( string $shortcode_template = '' ): string {
		if ( in_array( $shortcode_template, array( 'default', 'full_page' ), true ) ) {
			return $shortcode_template;
		}

		$template = (string) $this->settings->get( 'gift_checkout_page_template', 'full_page' );

		return 'default' === $template ? 'default' : 'full_page';
	}

	/**
	 * Gift redemptions shortcode handler.
	 *
	 * @param array $atts Shortcode attributes (unused).
	 * @return string The rendered shortcode.
	 */
	public function gift_redemptions( array $atts = array() ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Required by WP shortcode callback signature.
		wp_enqueue_style( 'ppaccess-frontend' );
		wp_enqueue_script( 'ppaccess-gifts' );

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Public gift link; the redeem token is the credential and is validated before use.
		$token = isset( $_GET['ppaccess_gift'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['ppaccess_gift'] ) ) : '';
		if ( '' === $token && isset( $_GET['redeem'] ) ) {
			$token = sanitize_text_field( wp_unslash( (string) $_GET['redeem'] ) );
		}
		// phpcs:enable

		$gift = '' !== $token ? $this->gifts->find_by_token( $token ) : null;
		ob_start();
		try {
			?>
		<div class="ppaccess-gift-redemption" data-ppaccess-gift-redemption>
			<div class="ppaccess-gift-message" data-ppaccess-gift-message hidden></div>
			<?php if ( ! $gift ) : ?>
				<form class="ppaccess-form ppaccess-gift-code-form" method="get">
					<label>
						<span><?php esc_html_e( 'Redemption code', 'paywallproject' ); ?></span>
						<input type="text" name="ppaccess_gift" required>
					</label>
					<button class="wp-element-button" type="submit"><?php esc_html_e( 'Redeem gift', 'paywallproject' ); ?></button>
				</form>
			<?php elseif ( Gifts::STATUS_REDEEMED === (string) $gift['status'] ) : ?>
				<div class="ppaccess-empty"><?php esc_html_e( 'This gift has already been redeemed.', 'paywallproject' ); ?></div>
			<?php else : ?>
				<?php $vars = $this->gifts->email_vars( $gift ); ?>
				<div class="ppaccess-gift-summary">
					<h2><?php echo esc_html( sprintf( /* translators: %s: sender name. */ __( '%s sent you a subscription', 'paywallproject' ), $vars['sender_name'] ) ); ?></h2>
					<p><?php echo esc_html( sprintf( /* translators: %s: subscription level name. */ __( 'Gift: %s', 'paywallproject' ), $vars['level_name'] ) ); ?></p>
					<?php if ( '' !== (string) $gift['message'] ) : ?>
						<div class="ppaccess-gift-personal-note">
							<span><?php echo esc_html( sprintf( /* translators: %s: sender name. */ __( 'Message from %s', 'paywallproject' ), $vars['sender_name'] ) ); ?></span>
							<blockquote><?php echo esc_html( (string) $gift['message'] ); ?></blockquote>
						</div>
					<?php endif; ?>
				</div>
				<?php
				$recipient_has_account = ! is_user_logged_in() && (bool) get_user_by( 'email', (string) $gift['recipient_email'] );
				$return_url            = add_query_arg( 'ppaccess_gift', rawurlencode( $token ), get_permalink() );
				?>
				<?php if ( $recipient_has_account ) : ?>
					<p><?php esc_html_e( 'An account already exists for this email address. Sign in to redeem your gift.', 'paywallproject' ); ?></p>
					<a class="wp-element-button" href="<?php echo esc_url( wp_login_url( $return_url ) ); ?>"><?php esc_html_e( 'Sign in to redeem', 'paywallproject' ); ?></a>
				<?php else : ?>
					<form class="ppaccess-form ppaccess-gift-redeem-form" data-ppaccess-gift-redeem-form>
						<input type="hidden" name="token" value="<?php echo esc_attr( $token ); ?>">
						<?php if ( is_user_logged_in() ) : ?>
							<?php
							$current_subscriber = Subscriber::for_user( get_current_user_id() );
							$has_active_sub     = $current_subscriber && '' !== $current_subscriber->subscription_id() && $current_subscriber->is_active();
							?>
							<?php if ( $has_active_sub ) : ?>
								<p class="description"><?php esc_html_e( 'Redeem this gift into your signed-in account. Note: your current subscription will be cancelled immediately and replaced with this gift.', 'paywallproject' ); ?></p>
							<?php else : ?>
								<p class="description"><?php esc_html_e( 'Redeem this gift into your signed-in account.', 'paywallproject' ); ?></p>
							<?php endif; ?>
						<?php else : ?>
							<div class="ppaccess-form-grid">
								<label><span><?php esc_html_e( 'First name', 'paywallproject' ); ?></span><input type="text" name="first_name" autocomplete="given-name"></label>
								<label><span><?php esc_html_e( 'Last name', 'paywallproject' ); ?></span><input type="text" name="last_name" autocomplete="family-name"></label>
							</div>
							<label><span><?php esc_html_e( 'Email', 'paywallproject' ); ?></span><input type="email" name="email" value="<?php echo esc_attr( (string) $gift['recipient_email'] ); ?>" required></label>
							<div class="ppaccess-form-grid">
								<label><span><?php esc_html_e( 'Password', 'paywallproject' ); ?></span><input type="password" name="password" autocomplete="new-password" required></label>
								<label><span><?php esc_html_e( 'Confirm password', 'paywallproject' ); ?></span><input type="password" name="password_confirm" autocomplete="new-password" required></label>
							</div>
						<?php endif; ?>
						<?php $this->render_gift_shipping_fields( (int) $gift['level_id'] ); ?>
						<button class="wp-element-button" type="submit" data-ppaccess-gift-redeem-submit><?php esc_html_e( 'Activate gift', 'paywallproject' ); ?></button>
					</form>
				<?php endif; ?>
			<?php endif; ?>
		</div>
			<?php
		} finally {
			$html = (string) ob_get_clean();
		}
		return $html;
	}

	/**
	 * Render shipping address fields on the gift redemption form when the gifted
	 * level collects a shipping address. Required fields are marked required so a
	 * physical-fulfilment gift can't be activated without an address. For a
	 * signed-in recipient, any address already on file is pre-filled so they can
	 * confirm or change it.
	 *
	 * @param int $level_id The gifted level ID.
	 * @return void
	 */
	private function render_gift_shipping_fields( int $level_id ): void {
		$level = $this->levels->find( $level_id );
		if ( ! $level instanceof Level || ! FormFields::is_visible( (array) $level->form_fields, 'shipping' ) ) {
			return;
		}
		$required = FormFields::is_required( (array) $level->form_fields, 'shipping' );
		$req_attr = $required ? ' required' : '';

		$existing = array();
		if ( is_user_logged_in() ) {
			$existing = (array) get_user_meta( get_current_user_id(), '_ppaccess_shipping_address', true );
		}
		$val = static function ( string $key ) use ( $existing, $level ): string {
			if ( '' !== (string) ( $existing[ $key ] ?? '' ) ) {
				return (string) $existing[ $key ];
			}
			if ( 'state' === $key ) {
				return (string) ( $level->form_fields['shipping_default_state'] ?? '' );
			}
			if ( 'country' === $key ) {
				$default = (string) ( $level->form_fields['shipping_default_country'] ?? '' );
				return '' !== $default ? $default : 'US';
			}
			return '';
		};
		?>
		<fieldset class="ppaccess-gift-shipping">
			<legend><?php esc_html_e( 'Shipping address', 'paywallproject' ); ?></legend>
			<label><span><?php esc_html_e( 'Address', 'paywallproject' ); ?></span><input type="text" name="shipping_line1" autocomplete="shipping address-line1" value="<?php echo esc_attr( $val( 'line1' ) ); ?>"<?php echo esc_attr( $req_attr ); ?>></label>
			<label><span><?php esc_html_e( 'Apartment, suite, etc. (optional)', 'paywallproject' ); ?></span><input type="text" name="shipping_line2" autocomplete="shipping address-line2" value="<?php echo esc_attr( $val( 'line2' ) ); ?>"></label>
			<div class="ppaccess-form-grid">
				<label><span><?php esc_html_e( 'City', 'paywallproject' ); ?></span><input type="text" name="shipping_city" autocomplete="shipping address-level2" value="<?php echo esc_attr( $val( 'city' ) ); ?>"<?php echo esc_attr( $req_attr ); ?>></label>
				<label><span><?php esc_html_e( 'State', 'paywallproject' ); ?></span>
					<select name="shipping_state" autocomplete="shipping address-level1"<?php echo esc_attr( $req_attr ); ?>>
						<option value=""><?php esc_html_e( '— Select state —', 'paywallproject' ); ?></option>
						<?php foreach ( CheckoutRenderer::us_state_options() as $abbr => $name ) : ?>
							<option value="<?php echo esc_attr( $abbr ); ?>" <?php selected( $val( 'state' ), $abbr ); ?>><?php echo esc_html( $name ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
			</div>
			<div class="ppaccess-form-grid">
				<label><span><?php esc_html_e( 'Postal code', 'paywallproject' ); ?></span><input type="text" name="shipping_postal_code" autocomplete="shipping postal-code" value="<?php echo esc_attr( $val( 'postal_code' ) ); ?>"<?php echo esc_attr( $req_attr ); ?>></label>
				<label><span><?php esc_html_e( 'Country', 'paywallproject' ); ?></span>
					<select name="shipping_country" autocomplete="shipping country-name"<?php echo esc_attr( $req_attr ); ?>>
						<?php foreach ( CheckoutRenderer::country_options() as $code => $cname ) : ?>
							<option value="<?php echo esc_attr( $code ); ?>" <?php selected( $val( 'country' ), $code ); ?>><?php echo esc_html( $cname ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
			</div>
		</fieldset>
		<?php
	}

	/**
	 * @param string $level_ids Comma-separated list of level IDs to include (empty = all).
	 * @return Level[]
	 */
	private function giftable_levels( string $level_ids = '' ): array {
		$allowed = array_filter( array_map( 'intval', explode( ',', $level_ids ) ) );

		return array_values(
			array_filter(
				$this->levels->all(),
				function ( Level $level ) use ( $allowed ): bool {
					if ( ! $this->gifts->is_giftable_level( $level ) ) {
						return false;
					}
					return empty( $allowed ) || in_array( (int) $level->id, $allowed, true );
				}
			)
		);
	}

	/**
	 * Get duration label for a level.
	 *
	 * @param Level $level The subscription level.
	 * @return string The duration label.
	 */
	private function duration_label( Level $level ): string {
		if ( 0 >= (int) $level->interval_count ) {
			return __( 'Lifetime access', 'paywallproject' );
		}
		$count = max( 1, (int) $level->interval_count );
		$unit  = \PaywallProjectAccess\Support\IntervalLabels::unit( $level->interval, $count );
		return sprintf( /* translators: 1: interval count, 2: interval unit. */ _n( '%1$d %2$s access', '%1$d %2$s access', $count, 'paywallproject' ), $count, $unit );
	}

	/**
	 * Get Stripe publishable key.
	 *
	 * @return string The publishable key.
	 */
	private function publishable_key(): string {
		return $this->stripe->publishable_key();
	}

	/**
	 * Get account URL.
	 *
	 * @return string The account URL.
	 */
	private function account_url(): string {
		$page_id = (int) $this->settings->get( 'page_for_account', 0 );
		$url     = $page_id > 0 ? (string) get_permalink( $page_id ) : '';
		return '' !== $url ? $url : home_url( '/' );
	}

	/**
	 * Register core frontend scripts.
	 *
	 * @param bool $include_authorizenet Whether to register the Authorize.net card helper.
	 * @return void
	 */
	private function register_core_scripts( bool $include_authorizenet = false ): void {
		$scripts = array(
			'ppaccess-core-api'         => 'assets/frontend/js/core/api.js',
			'ppaccess-core-money'       => 'assets/frontend/js/core/money.js',
			'ppaccess-core-coupon'      => 'assets/frontend/js/core/coupon.js',
			'ppaccess-core-captcha'     => 'assets/frontend/js/core/captcha.js',
			'ppaccess-core-stripe-card' => 'assets/frontend/js/core/stripe-card.js',
			'ppaccess-core-email-code'  => 'assets/frontend/js/core/email-code.js',
		);
		$deps    = array(
			'ppaccess-core-api'        => array( 'wp-i18n' ),
			'ppaccess-core-email-code' => array( 'wp-i18n', 'ppaccess-core-api' ),
		);
		if ( $include_authorizenet ) {
			$scripts['ppaccess-core-authorizenet-card'] = 'assets/frontend/js/core/authorizenet-card.js';
			$deps['ppaccess-core-authorizenet-card']    = array( 'wp-i18n' );
		}

		foreach ( $scripts as $handle => $asset ) {
			wp_register_script(
				$handle,
				PPACCESS_PLUGIN_URL . $asset,
				$deps[ $handle ] ?? array(),
				PPACCESS_VERSION,
				true
			);
		}
		ScriptTranslations::attach( 'ppaccess-core-api' );
		if ( $include_authorizenet ) {
			ScriptTranslations::attach( 'ppaccess-core-authorizenet-card' );
		}
		ScriptTranslations::attach( 'ppaccess-core-email-code' );
	}
}
