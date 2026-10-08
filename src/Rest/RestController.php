<?php
/**
 * Base REST controller.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Rest;

use PaywallProjectAccess\Container;
use WP_Error;
use WP_REST_Request;

/**
 * Base REST controller.
 *
 * @package PaywallProjectAccess
 */
abstract class RestController {

	/**
	 * REST namespace.
	 *
	 * @var string
	 */
	protected string $namespace = RestRouter::NAMESPACE;

	/** Transient prefix for short-lived checkout tokens. */
	public const CHECKOUT_TOKEN_PREFIX = 'ppaccess_ckt_';

	/** Lifetime in seconds for a checkout token (15 minutes). */
	public const CHECKOUT_TOKEN_TTL = 900;

	/** Transient prefix for post-payment login tokens. */
	public const LOGIN_TOKEN_PREFIX = 'ppaccess_ltk_';

	/** Lifetime in seconds for a login token (5 minutes). */
	public const LOGIN_TOKEN_TTL = 300;

	/**
	 * Lifetime in seconds for a login token minted before redirect (hosted)
	 * checkout (30 minutes). Longer than LOGIN_TOKEN_TTL because the token is
	 * created when the Checkout Session is created — before the customer fills
	 * in Stripe's hosted form — so they may linger for several minutes
	 * (entering card details, completing 3-D Secure) before being redirected
	 * back to the success URL that carries the token.
	 */
	public const REDIRECT_LOGIN_TOKEN_TTL = 1800;

	/** Transient prefix for short-lived account action tokens. */
	public const ACCOUNT_TOKEN_PREFIX = 'ppaccess_atk_';

	/** Lifetime in seconds for an account token (30 minutes). */
	public const ACCOUNT_TOKEN_TTL = 1800;

	/**
	 * Generate a short-lived login token for a user.
	 * Used to log the user in automatically after payment succeeds,
	 * without relying on the auth cookie from a REST response.
	 *
	 * @param int      $user_id User ID.
	 * @param int|null $ttl     Optional lifetime in seconds. Defaults to LOGIN_TOKEN_TTL.
	 * @return string Token.
	 */
	public static function create_login_token( int $user_id, ?int $ttl = null ): string {
		$token = wp_generate_password( 48, false );
		set_transient( self::LOGIN_TOKEN_PREFIX . $token, $user_id, $ttl ?? self::LOGIN_TOKEN_TTL );
		return $token;
	}

	/**
	 * Consume a login token and return the user ID (single-use).
	 * Returns 0 if the token is absent, invalid, or expired.
	 *
	 * @param string $token Token.
	 * @return int User ID.
	 */
	public static function consume_login_token( string $token ): int {
		$token = sanitize_text_field( $token );
		if ( '' === $token ) {
			return 0;
		}
		$key     = self::LOGIN_TOKEN_PREFIX . $token;
		$user_id = (int) get_transient( $key );
		if ( $user_id > 0 ) {
			delete_transient( $key );
		}
		return $user_id;
	}

	/**
	 * Generate a short-lived account action token for a logged-in user.
	 * Used by the My Account page so that cached pages with stale nonces
	 * can still fire authenticated account actions without triggering
	 * rest_cookie_invalid_nonce in WP core's rest_authentication_errors.
	 *
	 * @param int $user_id User ID.
	 * @return string Token.
	 */
	public static function create_account_token( int $user_id ): string {
		$token = wp_generate_password( 48, false );
		set_transient( self::ACCOUNT_TOKEN_PREFIX . $token, $user_id, self::ACCOUNT_TOKEN_TTL );
		return $token;
	}

	/**
	 * Resolve an account token to a user ID (NOT single-use — valid for TTL).
	 * Returns 0 if the token is absent, invalid, or expired.
	 *
	 * @param string $token Token.
	 * @return int User ID.
	 */
	public static function resolve_account_token( string $token ): int {
		$token = sanitize_text_field( $token );
		if ( '' === $token ) {
			return 0;
		}
		return (int) get_transient( self::ACCOUNT_TOKEN_PREFIX . $token );
	}

	/**
	 * Constructor.
	 *
	 * @param Container $container Container.
	 */
	public function __construct( protected readonly Container $container ) {}

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	abstract public function register_routes(): void;

	/**
	 * Generate a short-lived checkout token for a user.
	 * Stored as a transient so it works on any host config without relying on cookies.
	 *
	 * @param int $user_id User ID.
	 * @return string Token.
	 */
	public static function create_checkout_token( int $user_id ): string {
		$token = wp_generate_password( 48, false );
		set_transient( self::CHECKOUT_TOKEN_PREFIX . $token, $user_id, self::CHECKOUT_TOKEN_TTL );
		return $token;
	}

	/**
	 * Resolve a checkout token to a user ID and delete it (single-use).
	 * Returns 0 if the token is absent, invalid, or expired.
	 *
	 * @param string $token Token.
	 * @return int User ID.
	 */
	public static function consume_checkout_token( string $token ): int {
		$token = sanitize_text_field( $token );
		if ( '' === $token ) {
			return 0;
		}
		$key     = self::CHECKOUT_TOKEN_PREFIX . $token;
		$user_id = (int) get_transient( $key );
		if ( $user_id > 0 ) {
			delete_transient( $key ); // single-use.
		}
		return $user_id;
	}

	/**
	 * Check public nonce.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error Result.
	 */
	public function check_public_nonce( WP_REST_Request $request ): bool|WP_Error {
		// Primary path: standard WP REST nonce (works for logged-in users whose
		// auth cookie was already present when the page loaded).
		if ( self::has_valid_rest_nonce( $request ) ) {
			return true;
		}

		// Fallback path: checkout token issued by /public/checkout-account.
		// This handles the case where the auth cookie set during that REST response
		// hasn't been stored/sent by the browser yet on the immediately following request.
		$token   = $request->get_header( 'X-PPAccess-Checkout-Token' );
		$user_id = $token ? self::consume_checkout_token( $token ) : 0;
		if ( $user_id > 0 ) {
			wp_set_current_user( $user_id );
			// Also stash the ID directly on the request so route callbacks can
			// read it via $request->get_param('_ppaccess_token_user_id') even if
			// wp_set_current_user() gets overwritten by a later WP hook.
			$request->set_param( '_ppaccess_token_user_id', $user_id );
			return true;
		}

		// Non-cookie authentication (e.g. Application Passwords). A request that
		// relies on the auth cookie alone is never accepted without a valid nonce:
		// that is what stops a cross-site request from acting as the visitor.
		if ( self::is_authenticated_without_cookie() ) {
			return true;
		}

		return new WP_Error( 'ppaccess_invalid_nonce', __( 'Invalid security token.', 'paywallproject' ), array( 'status' => 403 ) );
	}

	/**
	 * Check logged in with nonce.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error Result.
	 */
	public function check_logged_in_with_nonce( WP_REST_Request $request ): bool|WP_Error {
		// Path 1: valid WP REST nonce — standard authenticated session.
		if ( self::has_valid_rest_nonce( $request ) ) {
			if ( ! is_user_logged_in() ) {
				return new WP_Error( 'ppaccess_not_logged_in', __( 'You must be logged in.', 'paywallproject' ), array( 'status' => 401 ) );
			}
			return true;
		}

		// Path 2: account token issued by /public/nonce (or baked into the page).
		// Sent as X-PPAccess-Account-Token so X-WP-Nonce is absent and WP core's
		// rest_cookie_check_errors never fires for this request.
		$token   = $request->get_header( 'X-PPAccess-Account-Token' );
		$user_id = $token ? self::resolve_account_token( $token ) : 0;
		if ( $user_id > 0 ) {
			wp_set_current_user( $user_id );
			return true;
		}

		// Path 3: non-cookie authentication (e.g. Application Passwords), which a
		// cross-site request cannot forge. The auth cookie alone is NOT enough:
		// without a valid nonce or account token the request is refused, so a
		// cross-site request can never act on the logged-in user's account.
		if ( self::is_authenticated_without_cookie() ) {
			return true;
		}

		return new WP_Error( 'ppaccess_not_logged_in', __( 'You must be logged in.', 'paywallproject' ), array( 'status' => 401 ) );
	}

	/**
	 * Permission check for endpoints a guest may call but that act on the
	 * current user when one is logged in (e.g. starting a checkout).
	 *
	 * Guests are allowed: the request can only act on the data in its own body.
	 * A logged-in user must prove the request came from this site with a valid
	 * `wp_rest` nonce (X-WP-Nonce) or use non-cookie authentication, so a
	 * cross-site request can never act on the logged-in user's subscription.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error Result.
	 */
	public function check_guest_or_nonce( WP_REST_Request $request ): bool|WP_Error {
		if ( ! is_user_logged_in() ) {
			return true;
		}
		if ( self::has_valid_rest_nonce( $request ) || self::is_authenticated_without_cookie() ) {
			return true;
		}
		return new WP_Error( 'ppaccess_invalid_nonce', __( 'Invalid security token.', 'paywallproject' ), array( 'status' => 403 ) );
	}

	/**
	 * Whether the request carries a valid `wp_rest` nonce in X-WP-Nonce.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool
	 */
	public static function has_valid_rest_nonce( WP_REST_Request $request ): bool {
		$nonce = sanitize_text_field( wp_unslash( (string) $request->get_header( 'X-WP-Nonce' ) ) );
		return '' !== $nonce && false !== wp_verify_nonce( $nonce, 'wp_rest' );
	}

	/**
	 * Whether the current user was authenticated by something other than the
	 * auth cookie (for example Application Passwords). A cross-site request
	 * cannot forge these credentials, so they need no nonce.
	 *
	 * @return bool
	 */
	public static function is_authenticated_without_cookie(): bool {
		global $wp_rest_auth_cookie;
		return is_user_logged_in() && true !== $wp_rest_auth_cookie;
	}

	/**
	 * Whether the request comes from this site, judged by the headers a browser
	 * adds itself and page scripts cannot change.
	 *
	 * Browsers always send Origin on cross-origin (CORS) requests, so a missing
	 * Origin means a same-origin request or a non-browser client (which does not
	 * hold the visitor's cookies). Sec-Fetch-Site, when sent, must not be
	 * "cross-site".
	 *
	 * @return bool
	 */
	public static function is_same_origin_request(): bool {
		$fetch_site = strtolower( \PaywallProjectAccess\Support\Request::server( 'HTTP_SEC_FETCH_SITE' ) );
		if ( 'cross-site' === $fetch_site || 'same-site' === $fetch_site ) {
			return false;
		}
		$origin = (string) get_http_origin();
		if ( '' === $origin ) {
			return true;
		}
		// is_allowed_http_origin() returns the origin when allowed, '' otherwise.
		return '' !== (string) is_allowed_http_origin( $origin );
	}

	/**
	 * Log a user in after the plugin has verified their identity by a
	 * single-use token, an email OTP, or account creation.
	 *
	 * Sets the auth cookie and fires the core `wp_login` action, so security
	 * and audit plugins see the login exactly as they see a wp-login.php login.
	 * Password logins do not use this: they go through wp_signon().
	 *
	 * @param int $user_id User ID.
	 * @return void
	 */
	public static function log_in_user( int $user_id ): void {
		$user = get_user_by( 'id', $user_id );
		if ( ! $user ) {
			return;
		}
		wp_set_current_user( $user_id );
		wp_set_auth_cookie( $user_id, true );
		do_action( 'wp_login', $user->user_login, $user );
	}

	/**
	 * Permission public.
	 *
	 * @return bool True.
	 */
	public function permission_public(): bool {
		return true;
	}
}
