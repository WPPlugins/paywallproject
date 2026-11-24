<?php
/**
 * Request handler for standalone checkout shortcode pages.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Frontend;

use PaywallProjectAccess\Subscriptions\AddOns;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Support\Settings;

/**
 * Request handler for standalone checkout shortcode pages.
 *
 * @package PaywallProjectAccess
 */
final class StandaloneCheckoutController {

	/**
	 * Constructor.
	 *
	 * @param LevelRepository     $levels   The level repository.
	 * @param Settings            $settings The settings service.
	 * @param CheckoutRenderer    $checkout The checkout renderer.
	 * @param FrontendUrlResolver $urls     The URL resolver.
	 */
	public function __construct(
		private readonly LevelRepository $levels,
		private readonly Settings $settings,
		private readonly CheckoutRenderer $checkout,
		private readonly FrontendUrlResolver $urls
	) {}

	/**
	 * Draw the standalone checkout in place of the theme's template.
	 *
	 * Hooked to template_include rather than template_redirect so that every
	 * template_redirect handler has run first, exactly as on any other page.
	 * Other plugins set up what they print in wp_head() there — Site Kit
	 * registers its Google tag on template_redirect at the default priority —
	 * and taking over the request before them left the checkout without
	 * analytics tags even though it calls wp_head().
	 *
	 * @param string $template The template WordPress would load.
	 * @return string The same template, when this is not a standalone checkout.
	 */
	public function filter_template_include( string $template ): string {
		$this->maybe_render_standalone_checkout();
		return $template;
	}

	/**
	 * Maybe render standalone checkout page.
	 *
	 * Renders the whole document and exits when the request is a standalone
	 * checkout; returns without output otherwise.
	 *
	 * @return void
	 */
	public function maybe_render_standalone_checkout(): void {
		if ( is_admin() || is_feed() || ! is_singular() ) {
			return;
		}

		$post = get_post();
		if ( ! $post instanceof \WP_Post || ! has_shortcode( (string) $post->post_content, 'ppaccess_subscribe' ) ) {
			return;
		}

		$atts           = $this->first_subscribe_shortcode_atts( (string) $post->post_content );
		$from_url       = isset( $_GET['ppaccess_level'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only checkout prefill (level/coupon); no state change.
		$prefill_coupon = isset( $_GET['ppaccess_coupon'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['ppaccess_coupon'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only checkout prefill (level/coupon); no state change.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only checkout prefill (level/coupon); no state change.
		$slug = $from_url ? sanitize_key( wp_unslash( (string) $_GET['ppaccess_level'] ) ) : sanitize_key( (string) ( $atts['level'] ?? '' ) );
		if ( '' === $slug ) {
			return;
		}

		$level = $this->levels->find_by_slug( $slug );
		// Free levels are rendered here too. They were excluded while the
		// standalone document could only draw a payment form; it now renders a
		// free plan's sign-up in the same chrome, and a publisher who chose a
		// standalone checkout meant it for every plan they sell, including the
		// ones that cost nothing.
		if ( ! $level || ( $from_url && $level->disable_direct_signup ) ) {
			return;
		}

		$mode          = (string) $this->settings->get( 'stripe_checkout_mode', 'redirect' );
		$page_template = $this->checkout->checkout_page_template( sanitize_key( (string) ( $atts['page_template'] ?? '' ) ), (string) $level->checkout_page_template, $mode );
		if ( ! in_array( $page_template, array( 'standalone', 'standalone_full' ), true ) ) {
			return;
		}

		// The shortcode renders the refusal and its next step using the theme.
		if ( $level->addon && null !== AddOns::purchase_refusal( get_current_user_id(), $level ) ) {
			return;
		}

		add_filter( 'show_admin_bar', '__return_false', 99 );

		$layout         = $this->checkout->checkout_form_layout( sanitize_key( (string) ( $atts['form_layout'] ?? '' ) ), (string) $level->checkout_form_layout, $mode );
		$logged_in      = is_user_logged_in();
		$source_post_id = $this->urls->source_post_id_from_request();

		// Prevent full-page caches (LiteSpeed, Nginx FastCGI, WP Super Cache,
		// W3 Total Cache, etc.) from storing this page. The HTML contains a
		// WP nonce that expires after 12 hours; a cached copy would hand every
		// visitor the same stale nonce and break checkout with a 403.
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Shared constant that page-cache plugins read.
		}
		nocache_headers();
		$this->checkout->render_standalone_checkout_document( $level, $mode, $layout, $logged_in, $source_post_id, $page_template, $prefill_coupon );
		exit;
	}

	/**
	 * Get first subscribe shortcode attributes from content.
	 *
	 * @param string $content The post content.
	 * @return array The shortcode attributes.
	 */
	private function first_subscribe_shortcode_atts( string $content ): array {
		$pattern = get_shortcode_regex( array( 'ppaccess_subscribe' ) );
		if ( ! preg_match( '/' . $pattern . '/s', $content, $matches ) ) {
			return array();
		}

		$atts = shortcode_parse_atts( $matches[3] ?? '' );
		return is_array( $atts ) ? $atts : array();
	}
}
