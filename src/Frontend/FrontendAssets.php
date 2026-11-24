<?php
/**
 * Frontend asset registration and resolver enqueueing.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Frontend;

use PaywallProjectAccess\Gateways\Stripe\StripeGateway;
use PaywallProjectAccess\Rest\RestController;
use PaywallProjectAccess\Restrictions\RestrictionEngine;
use PaywallProjectAccess\Support\ContentSelector;
use PaywallProjectAccess\Support\CurrencyFormatter;
use PaywallProjectAccess\Support\ScriptTranslations;
use PaywallProjectAccess\Support\Settings;

/**
 * Frontend asset registration and resolver enqueueing.
 *
 * @package PaywallProjectAccess
 */
final class FrontendAssets {

	/**
	 * Constructor.
	 *
	 * @param RestrictionEngine      $restrictions       The restriction engine.
	 * @param Settings               $settings           The settings service.
	 * @param StripeGateway          $stripe             The Stripe gateway.
	 * @param CurrencyFormatter|null $currency_formatter The currency formatter (optional).
	 */
	public function __construct(
		private readonly RestrictionEngine $restrictions,
		private readonly Settings $settings,
		private readonly StripeGateway $stripe,
		private readonly ?CurrencyFormatter $currency_formatter = null
	) {}

	/**
	 * Maybe enqueue the restriction resolver script.
	 *
	 * @return void
	 */
	public function maybe_enqueue_resolver(): void {
		if ( is_admin() || is_feed() ) {
			return;
		}
		// is_singular() covers standard CPTs. For plugins that render a CPT
		// single via a page + rewrite (e.g. Local Calendar eec_events), fall
		// back to get_queried_object() so the resolver still loads.
		$post = is_singular() ? get_post() : get_queried_object();
		if ( ! $post instanceof \WP_Post ) {
			return;
		}
		$decision = $this->restrictions->decide_server_side( $post );
		// Enqueue the resolver for any gated decision.
		// - defer: meter/anonymous path, final decision made client-side via REST.
		// - block: subscriber wrong level or always_require; REST confirms and returns paywall HTML.
		// Allow decisions never need the resolver — content is already visible.
		if ( 'allow' === $decision['action'] ) {
			return;
		}

		// When the inline paywall is rendered server-side by RestrictionEngine,
		// skip the resolver entirely so there is no REST round-trip and no flash of
		// hidden content. Shared gate keeps the two paths in sync.
		if ( $this->restrictions->can_render_paywall_server_side( $post, $decision ) ) {
			return;
		}

		// Logged-in server-authoritative metering is resolved and rendered in
		// the_content (real article or paywall), so the resolver would only
		// re-hide/replace it — skip it.
		if ( $this->restrictions->can_meter_server_side( $post, $decision ) ) {
			return;
		}

		$post_container = ContentSelector::resolve( (string) $this->settings->get( 'js_post_container', ContentSelector::DEFAULT ) );
		$page_container = ContentSelector::resolve( (string) $this->settings->get( 'js_page_container', ContentSelector::DEFAULT ) );
		$post_container = (string) apply_filters( 'ppaccess_js_post_container', $post_container );
		$page_container = (string) apply_filters( 'ppaccess_js_page_container', $page_container );
		$layout         = (string) $this->settings->get( 'paywall_layout', 'inline' );
		$layout         = 'modal' === $layout ? 'modal' : 'inline';
		if ( ! is_user_logged_in() && (int) $this->settings->get( 'paywall_free_registration_enabled', 0 ) === 1 ) {
			$layout = 'inline';
		}

		wp_register_script(
			'ppaccess-resolver',
			PPACCESS_PLUGIN_URL . 'assets/frontend/js/restriction-resolver.js',
			array(),
			PPACCESS_VERSION,
			true
		);
		// Check for per-post lead-in override (word count).
		$lead_in_global   = (int) $this->settings->get( 'lead_in_words', 75 );
		$lead_in          = $lead_in_global;
		$lead_in_override = get_post_meta( $post->ID, '_ppaccess_lead_in_words', true );
		if ( '' !== $lead_in_override ) {
			$lead_in = max( 0, (int) $lead_in_override );
		}

		wp_localize_script(
			'ppaccess-resolver',
			'ppaccessResolver',
			array(
				'rest_url'       => esc_url_raw( rest_url( 'ppaccess/v1/public/restrictions/resolve' ) ),
				'nonce'          => wp_create_nonce( 'wp_rest' ),
				'post_container' => $post_container,
				'page_container' => $page_container,
				'lead_in_words'  => $lead_in,
				'layout'         => $layout,
				'fade_color'     => (string) $this->settings->get( 'paywall_fade_color', '#ffffff' ),
				'post_id'        => (int) get_the_ID(),
				'ip_meter'       => (bool) (int) $this->settings->get( 'ip_blocker_enabled', 0 ),
			)
		);
		wp_enqueue_script( 'ppaccess-resolver' );

		// Modal layout never hides the article — the overlay sits on top, so
		// readers see the article behind it (and we get scroll-depth telemetry
		// before the trigger fires). Inline layout still hides the container.
		if ( 'inline' === $layout ) {
			$selectors = array_filter( array_map( 'trim', explode( ',', is_page() ? $page_container : $post_container ) ) );
			$hide      = '';
			$scope     = is_page() ? '.page ' : '.single ';
			foreach ( array_filter( $selectors, array( self::class, 'is_safe_selector' ) ) as $sel ) {
				$hide .= $scope . $sel . '{visibility:hidden;}';
			}
			if ( '' !== $hide ) {
				wp_register_style( 'ppaccess-resolver-hide', false, array(), PPACCESS_VERSION );
				wp_enqueue_style( 'ppaccess-resolver-hide' );
				// Selectors passed is_safe_selector() above; stripping tags as well
				// guarantees nothing can close the style element.
				wp_add_inline_style( 'ppaccess-resolver-hide', wp_strip_all_tags( $hide ) );
			}
		}
	}

	/**
	 * Whether a configured container selector is safe to write into a stylesheet.
	 *
	 * Allows class, id, element, attribute and pseudo-class selectors with
	 * combinators. Anything that could end the rule or the style tag
	 * (braces, semicolons, '<', '@', backslashes, '/') is rejected rather
	 * than cleaned.
	 *
	 * @param string $selector One selector from a comma-separated list.
	 * @return bool
	 */
	public static function is_safe_selector( string $selector ): bool {
		return 1 === preg_match( '/^[A-Za-z0-9_\-.#\s>+~:()\[\]="\'*^$|]+$/', $selector );
	}

	/**
	 * Enqueue frontend assets.
	 *
	 * @return void
	 */
	public function enqueue_frontend_assets(): void {
		wp_register_style(
			'ppaccess-frontend',
			PPACCESS_PLUGIN_URL . 'assets/frontend/css/paywall.css',
			array(),
			PPACCESS_VERSION
		);
		$mode = (string) $this->settings->get( 'stripe_checkout_mode', 'redirect' );
		// phpcs:ignore PluginCheck.CodeAnalysis.EnqueuedResourceOffloading.OffloadedContent -- Stripe requires Stripe.js to load from js.stripe.com for PCI compliance; listed under External services in readme.txt.
		wp_register_script( 'ppaccess-stripe', 'https://js.stripe.com/v3/', array(), PPACCESS_VERSION, true );
		$this->register_core_scripts();
		$deps = array(
			'wp-i18n',
			'ppaccess-core-api',
			'ppaccess-core-money',
			'ppaccess-core-coupon',
			'ppaccess-core-captcha',
			'ppaccess-core-stripe-card',
			'ppaccess-core-email-code',
		);
		if ( 'inline' === $mode ) {
			$deps[] = 'ppaccess-stripe';
		}
		wp_register_script(
			'ppaccess-frontend',
			PPACCESS_PLUGIN_URL . 'assets/frontend/js/paywall.js',
			$deps,
			PPACCESS_VERSION,
			true
		);
		ScriptTranslations::attach( 'ppaccess-frontend' );
		$account_page = (int) $this->settings->get( 'page_for_account', 0 );
		$publishable  = '';
		if ( 'inline' === $mode ) {
			$publishable = $this->stripe->publishable_key();
		}

		// Determine the source post ID for redirect after subscription.
		$source_post_id = 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only data used for redirect, no state change.
		if ( isset( $_GET['ppaccess_source_post'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only data used for redirect, no state change.
			$source_post_id = absint( wp_unslash( $_GET['ppaccess_source_post'] ) );
		}
		if ( $source_post_id <= 0 && '' !== \PaywallProjectAccess\Support\Request::cookie( 'ppaccess_nag_loc' ) ) {
			$source_post_id = absint( \PaywallProjectAccess\Support\Request::cookie( 'ppaccess_nag_loc' ) );
		}

		// Build the return URL - prefer source post, fall back to account page.
		$return_url = '';
		if ( $source_post_id > 0 && get_post( $source_post_id ) ) {
			$return_url = add_query_arg( 'ppaccess_subscribed', 1, (string) get_permalink( $source_post_id ) );
		} elseif ( $account_page ) {
			$return_url = add_query_arg( 'ppaccess_subscribed', 1, (string) get_permalink( $account_page ) );
		} else {
			$return_url = add_query_arg( 'ppaccess_subscribed', 1, home_url( '/' ) );
		}

		$user_id       = get_current_user_id();
		$account_token = $user_id > 0
			? RestController::create_account_token( $user_id )
			: '';

		wp_localize_script(
			'ppaccess-frontend',
			'ppaccessFrontend',
			array(
				'rest'             => esc_url_raw( rest_url( 'ppaccess/v1' ) ),
				'nonce'            => wp_create_nonce( 'wp_rest' ),
				'account_token'    => $account_token,
				'checkout_mode'    => $mode,
				'publishable_key'  => $publishable,
				// Empty unless the site charges through the PaywallProject
				// platform. Stripe.js needs it there: the payment is created on
				// the publisher's connected account, and without naming it the
				// browser builds one for the platform's account instead.
				'stripe_account'   => '' !== $publishable ? $this->stripe->connected_account_id() : '',
				'currency'         => strtolower( (string) $this->settings->get( 'currency', 'USD' ) ),
				'currency_format'  => $this->formatter()->script_config(),
				'return_url'       => $return_url,
				'captcha_provider' => (string) $this->settings->get( 'captcha_provider', 'none' ),
				'captcha_site_key' => (string) $this->settings->get( 'captcha_site_key', '' ),
			)
		);
		wp_enqueue_style( 'ppaccess-frontend' );
		if ( 'inline' === $mode ) {
			wp_enqueue_script( 'ppaccess-stripe' );
		}
		wp_enqueue_script( 'ppaccess-frontend' );

		// Extras: printed (and enqueued) only where the checkout list or the
		// My Account card appears. It confirms card checks with Stripe.js, so
		// it carries the publishable key in redirect mode too.
		wp_register_script(
			'ppaccess-extras',
			PPACCESS_PLUGIN_URL . 'assets/frontend/js/extras.js',
			array( 'wp-i18n', 'ppaccess-stripe', 'ppaccess-frontend' ),
			PPACCESS_VERSION,
			true
		);
		ScriptTranslations::attach( 'ppaccess-extras' );
		$extras_key = '' !== $publishable ? $publishable : $this->stripe->publishable_key();
		wp_localize_script(
			'ppaccess-extras',
			'ppaccessExtras',
			array(
				'publishable_key' => $extras_key,
				'stripe_account'  => '' !== $extras_key ? $this->stripe->connected_account_id() : '',
			)
		);
	}

	/**
	 * Get currency formatter.
	 *
	 * @return CurrencyFormatter The currency formatter.
	 */
	private function formatter(): CurrencyFormatter {
		return $this->currency_formatter ?? new CurrencyFormatter( $this->settings );
	}

	/**
	 * Set the ppaccess_nag_loc cookie before any output so post-checkout
	 * redirect knows which article the visitor was trying to read.
	 */
	public function maybe_set_nag_loc_cookie(): void {
		if ( ! is_singular() ) {
			return;
		}
		$post = get_post();
		if ( ! $post instanceof \WP_Post ) {
			return;
		}
		$decision = $this->restrictions->decide_server_side( $post );
		if ( 'allow' === $decision['action'] ) {
			return;
		}
		setcookie(
			'ppaccess_nag_loc',
			(string) $post->ID,
			array(
				'expires'  => time() + 30 * MINUTE_IN_SECONDS,
				'path'     => '/',
				'secure'   => is_ssl(),
				'samesite' => 'Lax',
			)
		);
		$_COOKIE['ppaccess_nag_loc'] = (string) $post->ID;
	}

	/**
	 * Register core frontend scripts.
	 *
	 * @return void
	 */
	private function register_core_scripts(): void {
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
		ScriptTranslations::attach( 'ppaccess-core-email-code' );
	}
}
