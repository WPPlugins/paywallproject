<?php
/**
 * Login + registration redirects.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Registration;

use PaywallProjectAccess\Support\HookArgs;
use PaywallProjectAccess\Support\Settings;

/**
 * Login and registration redirect handler.
 *
 * Manages redirect logic after login and registration.
 *
 * @package PaywallProjectAccess\Registration
 */
final class Redirects {

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Settings instance.
	 */
	public function __construct( private readonly Settings $settings ) {}

	/**
	 * Register WordPress hooks.
	 */
	public function register(): void {
		add_filter( 'login_redirect', array( $this, 'login_redirect' ), 10, 3 );
		add_filter( 'ppaccess_login_redirect', array( $this, 'login_redirect_rest' ), 10, 2 );
		add_action( 'ppaccess_subscriber_created', array( $this, 'maybe_set_register_redirect' ), 5, 2 );
	}

	/**
	 * Filter login redirect URL.
	 *
	 * Plugins call `apply_filters( 'login_redirect', ... )` themselves, often
	 * with null for the requested URL, so both URLs are read loosely.
	 *
	 * @param mixed $redirect_to Current redirect URL.
	 * @param mixed $request     Requested redirect URL.
	 * @param mixed $user        User object.
	 * @return string Redirect URL.
	 */
	public function login_redirect( mixed $redirect_to = '', mixed $request = '', $user = null ) {
		$redirect_to = HookArgs::string( $redirect_to );
		$request     = HookArgs::string( $request );

		$override = (string) $this->settings->get( 'login_redirect', '' );
		// Gift redemption links carry ?ppaccess_gift — honour them directly so
		// the recipient lands back on the redeem form, not a paywalled article.
		if ( ! empty( $request ) && str_contains( $request, 'ppaccess_gift' ) ) {
			return $request;
		}
		// Prefer redirect back to the paywalled article if set.
		$nag_loc = $this->nag_loc_url();
		if ( $nag_loc ) {
			return $nag_loc;
		}
		if ( '' !== $override && is_object( $user ) && empty( $user->errors ) ) {
			return $this->safe_redirect( $override, $redirect_to );
		}
		return $redirect_to;
	}

	/**
	 * Filter REST API login redirect URL.
	 *
	 * @param string $redirect_to Current redirect URL.
	 * @param mixed  $user        User object.
	 * @return string Redirect URL.
	 */
	public function login_redirect_rest( string $redirect_to, $user ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Required by WP callback signature.
		$nag_loc = $this->nag_loc_url();
		if ( $nag_loc ) {
			return $nag_loc;
		}
		$override = (string) $this->settings->get( 'login_redirect', '' );
		return '' !== $override ? $this->safe_redirect( $override, $redirect_to ) : $redirect_to;
	}

	/**
	 * Store redirect URL after registration.
	 *
	 * @param int   $user_id User ID.
	 * @param array $context  Context data (unused).
	 */
	public function maybe_set_register_redirect( int $user_id, array $context = array() ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Required by WP callback signature.
		// Check nag_loc cookie first (article being paywalled).
		$nag_loc = $this->nag_loc_url();
		if ( $nag_loc ) {
			set_transient( 'ppaccess_redirect_' . $user_id, $nag_loc, 5 * MINUTE_IN_SECONDS );
			return;
		}
		// Stored in transient; consumed by the response (handled by caller filter).
		$override = (string) $this->settings->get( 'registration_redirect', '' );
		if ( '' !== $override ) {
			set_transient( 'ppaccess_redirect_' . $user_id, $this->safe_redirect( $override ), 5 * MINUTE_IN_SECONDS );
		}
	}

	/**
	 * Returns a safe redirect URL from the ppaccess_nag_loc cookie, or '' if absent/invalid.
	 *
	 * @return string Redirect URL or empty string.
	 */
	private function nag_loc_url(): string {
		if ( '' === \PaywallProjectAccess\Support\Request::cookie( 'ppaccess_nag_loc' ) ) {
			return '';
		}
		$post_id = absint( \PaywallProjectAccess\Support\Request::cookie( 'ppaccess_nag_loc' ) );
		if ( $post_id <= 0 ) {
			return '';
		}
		$permalink = (string) get_permalink( $post_id );
		return '' !== $permalink ? $this->safe_redirect( $permalink ) : '';
	}

	/**
	 * Get registration redirect URL.
	 *
	 * @param int    $user_id   User ID.
	 * @param string $requested Requested redirect URL.
	 * @param string $fallback  Fallback URL.
	 * @return string Redirect URL.
	 */
	public function registration_redirect( int $user_id, string $requested = '', string $fallback = '' ): string {
		$fallback = '' !== $fallback ? $fallback : home_url( '/' );
		if ( '' !== $requested ) {
			return $this->safe_redirect( $requested, $fallback );
		}

		$stored = (string) get_transient( 'ppaccess_redirect_' . $user_id );
		if ( '' !== $stored ) {
			delete_transient( 'ppaccess_redirect_' . $user_id );
			return $this->safe_redirect( $stored, $fallback );
		}

		$override = (string) $this->settings->get( 'registration_redirect', '' );
		return '' !== $override ? $this->safe_redirect( $override, $fallback ) : $fallback;
	}

	/**
	 * Validate and return a safe redirect URL.
	 *
	 * @param string $url      URL to validate.
	 * @param string $fallback Fallback URL if invalid.
	 * @return string Safe redirect URL.
	 */
	public function safe_redirect( string $url, string $fallback = '' ): string {
		$fallback = '' !== $fallback ? $fallback : home_url( '/' );
		return wp_validate_redirect( esc_url_raw( $url ), $fallback );
	}
}
