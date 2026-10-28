<?php
/**
 * Public auth REST: register / login / passwordless / account.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Rest\Routes;

use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Frontend\ProfilePhoto;
use PaywallProjectAccess\Gateways\Stripe\SubscriptionPeriod;
use PaywallProjectAccess\Registration\Redirects;
use PaywallProjectAccess\Rest\RestController;
use PaywallProjectAccess\Rss\SubscriberFeed;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Subscriptions\ProrationCalculator;
use PaywallProjectAccess\Subscriptions\SubscriptionService;
use PaywallProjectAccess\Support\Logger;
use Throwable;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * REST controller for public authentication actions (register, login, account management).
 *
 * @package PaywallProjectAccess\Rest\Routes
 */
final class PublicAuthController extends RestController {

	/**
	 * Register all public auth REST routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/public/register',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'register' ),
				'permission_callback' => array( $this, 'check_public_nonce' ),
				'args'                => array(
					'email'    => array(
						'required' => true,
						'type'     => 'string',
					),
					'password' => array(
						'required' => false,
						'type'     => 'string',
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/public/login',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'login' ),
				'permission_callback' => array( $this, 'check_public_nonce' ),
			)
		);
		// Lightweight endpoint that returns a fresh WP REST nonce.
		// Called on page load by cached pages to replace the baked-in
		// (potentially stale) nonce before any authenticated request fires.
		register_rest_route(
			$this->namespace,
			'/public/nonce',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'fresh_nonce' ),
				// Intentionally public: read-only, changes nothing, and must work
				// before the page holds a valid nonce. It returns a logged-in nonce
				// only for a same-origin request (see fresh_nonce()).
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			$this->namespace,
			'/public/check-account-email',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'check_account_email' ),
				'permission_callback' => array( $this, 'check_public_nonce' ),
				'args'                => array(
					'email' => array(
						'required' => true,
						'type'     => 'string',
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/public/checkout-account',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'checkout_account' ),
				'permission_callback' => array( $this, 'check_public_nonce' ),
				'args'                => array(
					'email'    => array(
						'required' => true,
						'type'     => 'string',
					),
					'password' => array(
						'required' => true,
						'type'     => 'string',
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/public/passwordless',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'passwordless' ),
				'permission_callback' => array( $this, 'check_public_nonce' ),
			)
		);
		register_rest_route(
			$this->namespace,
			'/public/lost-password',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'lost_password' ),
				'permission_callback' => array( $this, 'check_public_nonce' ),
			)
		);
		register_rest_route(
			$this->namespace,
			'/public/reset-password',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'reset_password' ),
				'permission_callback' => array( $this, 'check_public_nonce' ),
			)
		);
		register_rest_route(
			$this->namespace,
			'/public/account/cancel',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'cancel' ),
				'permission_callback' => array( $this, 'check_logged_in_with_nonce' ),
			)
		);
		register_rest_route(
			$this->namespace,
			'/public/account/resume',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'resume' ),
				'permission_callback' => array( $this, 'check_logged_in_with_nonce' ),
			)
		);
		register_rest_route(
			$this->namespace,
			'/public/account/update-profile',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'update_profile' ),
				'permission_callback' => array( $this, 'check_logged_in_with_nonce' ),
				'args'                => array(
					'first_name'       => array(
						'required' => false,
						'type'     => 'string',
					),
					'last_name'        => array(
						'required' => false,
						'type'     => 'string',
					),
					'email'            => array(
						'required' => false,
						'type'     => 'string',
					),
					'new_password'     => array(
						'required' => false,
						'type'     => 'string',
					),
					'confirm_password' => array(
						'required' => false,
						'type'     => 'string',
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/public/account/profile-photo',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'upload_profile_photo' ),
				'permission_callback' => array( $this, 'check_logged_in_with_nonce' ),
			)
		);
		register_rest_route(
			$this->namespace,
			'/public/account/profile-photo/remove',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'remove_profile_photo' ),
				'permission_callback' => array( $this, 'check_logged_in_with_nonce' ),
			)
		);
		register_rest_route(
			$this->namespace,
			'/public/account/preview-plan-change',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'preview_plan_change' ),
				'permission_callback' => array( $this, 'check_plan_preview_permission' ),
				'args'                => array(
					'level' => array(
						'required' => true,
						'type'     => 'string',
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/public/account/change-plan',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'change_plan' ),
				'permission_callback' => array( $this, 'check_logged_in_with_nonce' ),
				'args'                => array(
					'level'          => array(
						'required' => true,
						'type'     => 'string',
					),
					'coupon'         => array(
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'source_post_id' => array(
						'required'          => false,
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/public/account/update-payment-method',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'update_payment_method' ),
				'permission_callback' => array( $this, 'check_logged_in_with_nonce' ),
				'args'                => array(
					'return_url' => array(
						'required' => false,
						'type'     => 'string',
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/public/account/rss-feed/regenerate',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'regenerate_rss_feed' ),
				'permission_callback' => array( $this, 'check_logged_in_with_nonce' ),
			)
		);
	}

	/**
	 * Check whether an email address already has a WordPress account.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error Response with 'exists' and 'logged_in' booleans.
	 */
	public function check_account_email( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$email = sanitize_email( (string) $request->get_param( 'email' ) );
		if ( ! is_email( $email ) ) {
			return new WP_Error( 'ppaccess_invalid_email', __( 'Please enter a valid email address.', 'paywallproject' ), array( 'status' => 400 ) );
		}

		$user = get_user_by( 'email', $email );

		return new WP_REST_Response(
			array(
				'exists'    => (bool) $user,
				'logged_in' => is_user_logged_in(),
			)
		);
	}

	/**
	 * Return a fresh WP REST nonce (used by cached pages to refresh stale nonces).
	 *
	 * @return WP_REST_Response Response containing the new nonce.
	 */
	public function fresh_nonce(): WP_REST_Response {
		$user_id = get_current_user_id();

		// Core logs a cookie-only REST request out when it carries no valid nonce,
		// so a member on a cached page would get a guest nonce here. Recover the
		// member from the auth cookie, but ONLY for a same-origin request: a
		// cross-origin page must never be able to read this member's nonce or
		// account token (WP REST answers CORS requests with credentials allowed).
		if ( 0 === $user_id && self::is_same_origin_request() ) {
			$cookie_user_id = (int) wp_validate_auth_cookie( '', 'logged_in' );
			if ( $cookie_user_id > 0 ) {
				wp_set_current_user( $cookie_user_id );
				$user_id = $cookie_user_id;
			}
		} elseif ( $user_id > 0 && ! self::is_same_origin_request() && ! self::is_authenticated_without_cookie() ) {
			// Never hand a cross-origin caller a logged-in nonce or account token.
			wp_set_current_user( 0 );
			$user_id = 0;
		}

		$account_token = $user_id > 0 ? \PaywallProjectAccess\Rest\RestController::create_account_token( $user_id ) : null;
		$data          = array(
			'nonce'       => wp_create_nonce( 'wp_rest' ),
			'expiry_tick' => (int) ceil( time() / ( DAY_IN_SECONDS / 2 ) ), // Changes every 12 hours.
		);
		if ( $account_token ) {
			$data['account_token'] = $account_token;
		}
		return new WP_REST_Response(
			$data,
			200,
			array( 'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0' )
		);
	}

	/**
	 * Handle checkout account step: authenticate or create an account for the checkout.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error Account data with nonce and checkout token, or error.
	 */
	public function checkout_account( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( is_user_logged_in() ) {
			$user = wp_get_current_user();
			return $this->checkout_account_response( (int) $user->ID, (string) $user->user_email, false );
		}

		$email    = sanitize_email( (string) $request->get_param( 'email' ) );
		$password = (string) $request->get_param( 'password' );

		if ( ! is_email( $email ) ) {
			return new WP_Error( 'ppaccess_invalid_email', __( 'Please enter a valid email address.', 'paywallproject' ), array( 'status' => 400 ) );
		}
		if ( '' === trim( $password ) ) {
			return new WP_Error( 'ppaccess_missing_password', __( 'Please enter a password.', 'paywallproject' ), array( 'status' => 400 ) );
		}

		$existing = get_user_by( 'email', $email );
		if ( $existing ) {
			$user = wp_authenticate( $email, $password );
			if ( is_wp_error( $user ) ) {
				return new WP_Error( 'ppaccess_login_failed', __( 'Invalid email or password.', 'paywallproject' ), array( 'status' => 401 ) );
			}

			// Do NOT set the auth cookie here. Setting it inside a REST callback causes
			// wp_create_nonce() to generate a nonce without a session token, which then
			// mismatches the session token in the cookie on the next request, producing
			// rest_cookie_invalid_nonce. Authentication for the next request is handled
			// entirely by the checkout_token returned in the response body.
			return $this->checkout_account_response( (int) $user->ID, (string) $user->user_email, true );
		}

		$user_id = wp_create_user( $email, $password, $email );
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}

		update_user_meta( (int) $user_id, Subscriber::META_STATUS, Subscriber::STATUS_PENDING );
		do_action( 'ppaccess_subscriber_created', $user_id, array( 'source' => 'checkout_account_step' ) );

		// Same reason as above: do not set auth cookie mid-REST-request.
		return $this->checkout_account_response( (int) $user_id, $email, false, 201 );
	}

	/**
	 * Register a new WordPress user account.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error Created user data, or error.
	 */
	public function register( WP_REST_Request $request ) {
		$email    = sanitize_email( (string) $request->get_param( 'email' ) );
		$password = (string) ( $request->get_param( 'password' ) ?? '' );

		if ( ! is_email( $email ) ) {
			return new WP_Error( 'ppaccess_invalid_email', __( 'Please enter a valid email address.', 'paywallproject' ), array( 'status' => 400 ) );
		}
		if ( email_exists( $email ) ) {
			return new WP_Error( 'ppaccess_email_exists', __( 'An account with this email already exists.', 'paywallproject' ), array( 'status' => 409 ) );
		}

		if ( '' === $password ) {
			$password  = wp_generate_password( 16, true );
			$generated = true;
		} else {
			$generated = false;
		}

		$user_id = wp_create_user( $email, $password, $email );
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}

		do_action(
			'ppaccess_subscriber_created',
			$user_id,
			array(
				'source'             => 'rest',
				'generated_password' => $generated,
			)
		);

		return new WP_REST_Response(
			array(
				'user_id'  => $user_id,
				'redirect' => $this->redirects()->registration_redirect(
					(int) $user_id,
					(string) ( $request->get_param( 'redirect_to' ) ?? '' ),
					home_url( '/' )
				),
			),
			201
		);
	}

	/**
	 * Authenticate a user with email and password.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error User data with redirect URL, or error.
	 */
	public function login( WP_REST_Request $request ) {
		// The sign-in field accepts either an email address or a WordPress
		// username (wp_authenticate resolves both). Running a username through
		// sanitize_email() would mangle it, so normalise by type first.
		$identifier = self::normalize_login_identifier( (string) $request->get_param( 'email' ) );
		$password   = (string) $request->get_param( 'password' );

		// wp_signon() runs the 'authenticate' filters (so security / 2FA / lockout
		// plugins apply), sets the auth cookie and fires 'wp_login'.
		$user = wp_signon(
			array(
				'user_login'    => $identifier,
				'user_password' => $password,
				'remember'      => true,
			),
			is_ssl()
		);
		if ( is_wp_error( $user ) ) {
			return new WP_Error( 'ppaccess_login_failed', __( 'Invalid username or password.', 'paywallproject' ), array( 'status' => 401 ) );
		}

		wp_set_current_user( $user->ID );

		// Honor an optional same-site redirect supplied by the form (e.g. the
		// account page sends its own URL so login returns there). Off-site
		// targets are rejected by wp_validate_redirect(); default to home.
		$requested = (string) ( $request->get_param( 'redirect' ) ?? '' );
		$default   = '' !== $requested ? wp_validate_redirect( $requested, home_url( '/' ) ) : home_url( '/' );

		return new WP_REST_Response(
			array(
				'user_id'  => $user->ID,
				'redirect' => apply_filters( 'ppaccess_login_redirect', $default, $user ),
			)
		);
	}

	/**
	 * Send a passwordless sign-in link to the user's email address.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response Always returns sent: true to avoid revealing account existence.
	 */
	public function passwordless( WP_REST_Request $request ) {
		$email = sanitize_email( (string) $request->get_param( 'email' ) );
		$user  = $email ? get_user_by( 'email', $email ) : null;
		if ( ! $user ) {
			return new WP_REST_Response( array( 'sent' => true ), 200 ); // do not reveal account existence.
		}
		$token   = wp_generate_password( 32, false );
		$expires = time() + 30 * MINUTE_IN_SECONDS;
		update_user_meta( $user->ID, Subscriber::META_PASSWORDLESS_TOKEN, wp_hash_password( $token ) );
		update_user_meta( $user->ID, Subscriber::META_PASSWORDLESS_EXPIRES, $expires );

		$args = array(
			'ppaccess_passwordless' => 1,
			'user'                  => $user->ID,
			'token'                 => $token,
		);
		// Optionally return the user to where they requested the link (e.g. the
		// checkout they were on). wp_validate_redirect keeps it same-origin, so
		// this can't be turned into an open redirect.
		$redirect = wp_validate_redirect( (string) $request->get_param( 'redirect' ), '' );
		if ( '' !== $redirect ) {
			$args['redirect_to'] = $redirect;
		}
		$link = add_query_arg( $args, home_url( '/' ) );

		wp_mail(
			$user->user_email,
			__( 'Your sign-in link', 'paywallproject' ),
			sprintf( "%s\n\n%s", __( 'Click below to sign in:', 'paywallproject' ), $link )
		);
		return new WP_REST_Response( array( 'sent' => true ), 200 );
	}

	/**
	 * Send a styled password-reset link to the user's email address.
	 *
	 * Uses WordPress's native reset key but points the link at our own account
	 * page (?ppaccess_action=resetpass) so the flow stays on-brand instead of
	 * falling back to wp-login.php. Always reports success so the response never
	 * reveals whether an account exists.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response Always sent: true.
	 */
	public function lost_password( WP_REST_Request $request ) {
		$email   = sanitize_email( (string) $request->get_param( 'email' ) );
		$message = __( 'If that email is registered, we’ve sent a link to reset your password.', 'paywallproject' );
		$user    = $email ? get_user_by( 'email', $email ) : null;
		if ( ! $user ) {
			return new WP_REST_Response(
				array(
					'sent'    => true,
					'message' => $message,
				),
				200
			);
		}

		$key = get_password_reset_key( $user );
		if ( is_wp_error( $key ) ) {
			return new WP_REST_Response(
				array(
					'sent'    => true,
					'message' => $message,
				),
				200
			);
		}

		// Build the reset link back to the page the request came from (the
		// account page). Off-site values are rejected; fall back to home.
		$page = (string) ( $request->get_param( 'page' ) ?? '' );
		$base = $page ? wp_validate_redirect( $page, home_url( '/' ) ) : home_url( '/' );
		$link = add_query_arg(
			array(
				'ppaccess_action' => 'resetpass',
				'login'           => rawurlencode( $user->user_login ),
				'key'             => $key,
			),
			$base
		);

		wp_mail(
			$user->user_email,
			__( 'Reset your password', 'paywallproject' ),
			sprintf(
				/* translators: %s: password reset link. */
				__( "Someone requested a password reset for your account.\n\nUse the link below to choose a new password:\n%s\n\nIf you didn’t request this, you can safely ignore this email — your password won’t change.", 'paywallproject' ),
				$link
			)
		);

		return new WP_REST_Response(
			array(
				'sent'    => true,
				'message' => $message,
			),
			200
		);
	}

	/**
	 * Complete a password reset from the emailed link.
	 *
	 * Re-validates the WordPress reset key, checks the new password, then resets
	 * it via reset_password(). Returns a redirect back to the account page so the
	 * member can sign in with the new password.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error Result or error.
	 */
	public function reset_password( WP_REST_Request $request ) {
		$login   = sanitize_user( (string) $request->get_param( 'login' ) );
		$key     = (string) $request->get_param( 'key' );
		$new     = (string) $request->get_param( 'new_password' );
		$confirm = (string) $request->get_param( 'confirm_password' );

		$user = check_password_reset_key( $key, $login );
		if ( is_wp_error( $user ) ) {
			return new WP_Error( 'ppaccess_reset_invalid', __( 'This reset link is invalid or has expired. Please request a new one.', 'paywallproject' ), array( 'status' => 400 ) );
		}
		if ( strlen( $new ) < 8 ) {
			return new WP_Error( 'ppaccess_password_weak', __( 'Your new password must be at least 8 characters.', 'paywallproject' ), array( 'status' => 400 ) );
		}
		if ( $new !== $confirm ) {
			return new WP_Error( 'ppaccess_password_mismatch', __( 'The new passwords do not match.', 'paywallproject' ), array( 'status' => 400 ) );
		}

		reset_password( $user, $new );

		$page     = (string) ( $request->get_param( 'page' ) ?? '' );
		$redirect = $page ? wp_validate_redirect( $page, home_url( '/' ) ) : home_url( '/' );
		$redirect = add_query_arg( 'ppaccess_notice', 'password-reset', $redirect );

		return new WP_REST_Response(
			array(
				'reset'    => true,
				'message'  => __( 'Password updated. Redirecting…', 'paywallproject' ),
				'redirect' => $redirect,
			),
			200
		);
	}

	/**
	 * Update the current user's profile (name, email) and propagate changes to Stripe.
	 *
	 * Also changes the password when a non-empty new_password (matching
	 * confirm_password) is supplied; empty password fields leave it unchanged.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error Response with updated: true, or error.
	 */
	public function update_profile( WP_REST_Request $request ) {
		$user_id = get_current_user_id();
		$user    = get_user_by( 'id', $user_id );
		if ( ! $user ) {
			return new WP_Error( 'ppaccess_no_user', __( 'User not found.', 'paywallproject' ), array( 'status' => 404 ) );
		}

		$first_name = sanitize_text_field( (string) ( $request->get_param( 'first_name' ) ?? '' ) );
		$last_name  = sanitize_text_field( (string) ( $request->get_param( 'last_name' ) ?? '' ) );
		$email      = sanitize_email( (string) ( $request->get_param( 'email' ) ?? '' ) );

		$update = array( 'ID' => $user_id );

		if ( '' !== $first_name ) {
			$update['first_name'] = $first_name;
		}
		if ( '' !== $last_name ) {
			$update['last_name'] = $last_name;
		}
		if ( '' !== $email && is_email( $email ) && $email !== $user->user_email ) {
			if ( get_user_by( 'email', $email ) ) {
				return new WP_Error( 'ppaccess_email_exists', __( 'That email address is already in use.', 'paywallproject' ), array( 'status' => 409 ) );
			}
			$update['user_email'] = $email;
		}

		// Optional password change: only when a new password is supplied. Passwords
		// are used verbatim (never sanitized), matching WordPress core. There is no
		// current-password check, mirroring the native WP profile screen;
		// wp_update_user() re-issues the auth cookie so the user stays logged in and
		// sends WordPress's standard password-change notification.
		$new_password     = (string) ( $request->get_param( 'new_password' ) ?? '' );
		$confirm_password = (string) ( $request->get_param( 'confirm_password' ) ?? '' );
		if ( '' !== $new_password || '' !== $confirm_password ) {
			if ( strlen( $new_password ) < 8 ) {
				return new WP_Error( 'ppaccess_password_weak', __( 'Your new password must be at least 8 characters.', 'paywallproject' ), array( 'status' => 400 ) );
			}
			if ( $new_password !== $confirm_password ) {
				return new WP_Error( 'ppaccess_password_mismatch', __( 'The new passwords do not match.', 'paywallproject' ), array( 'status' => 400 ) );
			}
			$update['user_pass'] = $new_password;
		}

		$display = trim( ( $update['first_name'] ?? $first_name ) . ' ' . ( $update['last_name'] ?? $last_name ) );
		if ( '' !== $display ) {
			$update['display_name'] = $display;
		}

		$result = wp_update_user( $update );
		if ( is_wp_error( $result ) ) {
			return new WP_Error( 'ppaccess_update_failed', $result->get_error_message(), array( 'status' => 500 ) );
		}

		$subscriber = \PaywallProjectAccess\Domain\Subscriber::for_user( $user_id );
		if ( $subscriber && $this->is_stripe_subscriber( $subscriber ) ) {
			$customer_id = $subscriber->customer_id();
			if ( '' !== $customer_id ) {
				$stripe_params = array();
				$new_name      = trim( ( $update['first_name'] ?? $first_name ) . ' ' . ( $update['last_name'] ?? $last_name ) );
				if ( '' !== $new_name ) {
					$stripe_params['name'] = $new_name;
				}
				if ( isset( $update['user_email'] ) ) {
					$stripe_params['email'] = $update['user_email'];
				}
				if ( ! empty( $stripe_params ) ) {
					$this->stripe_gateway()->update_customer( $customer_id, $stripe_params );
				}
			}
		}

		return new WP_REST_Response( array( 'updated' => true ) );
	}

	/**
	 * Upload (or replace) the current user's profile photo. Expects a
	 * multipart request with the image in the "photo" field.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error Response with the new photo URL, or error.
	 */
	public function upload_profile_photo( WP_REST_Request $request ) {
		$user_id = get_current_user_id();
		if ( $user_id <= 0 ) {
			return new WP_Error( 'ppaccess_not_logged_in', __( 'You must be logged in.', 'paywallproject' ), array( 'status' => 401 ) );
		}

		$files = $request->get_file_params();
		$file  = isset( $files['photo'] ) && is_array( $files['photo'] ) ? $files['photo'] : array();

		$attachment_id = $this->profile_photo()->store( $user_id, $file );
		if ( is_wp_error( $attachment_id ) ) {
			return $attachment_id;
		}

		return new WP_REST_Response(
			array(
				'updated' => true,
				'url'     => $this->profile_photo()->url( $user_id ),
			)
		);
	}

	/**
	 * Remove the current user's profile photo.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response Response with removed: true.
	 */
	public function remove_profile_photo( WP_REST_Request $request ): WP_REST_Response { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- $request required by REST callback signature.
		$this->profile_photo()->remove( get_current_user_id() );
		return new WP_REST_Response( array( 'removed' => true ) );
	}

	/**
	 * Permission check for the plan-change preview.
	 *
	 * The preview reads the current user's subscription, so it needs an
	 * authenticated user: either a logged-in user with a valid nonce / account
	 * token (check_logged_in_with_nonce), or a stepped-checkout user holding a
	 * checkout token from /public/checkout-account. The checkout token is only
	 * peeked, not consumed, so it stays valid for the create-subscription-intent
	 * call that follows.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return true|WP_Error True when allowed, 401 error otherwise.
	 */
	public function check_plan_preview_permission( WP_REST_Request $request ): bool|WP_Error {
		$token = sanitize_text_field( wp_unslash( (string) $request->get_header( 'X-PPAccess-Checkout-Token' ) ) );
		if ( '' !== $token ) {
			$peeked_id = (int) get_transient( self::CHECKOUT_TOKEN_PREFIX . $token );
			if ( $peeked_id > 0 ) {
				wp_set_current_user( $peeked_id );
				return true;
			}
		}
		return $this->check_logged_in_with_nonce( $request );
	}

	/**
	 * Preview the proration cost for a plan change.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error Preview data or error.
	 */
	public function preview_plan_change( WP_REST_Request $request ) {
		$user_id    = get_current_user_id();
		$subscriber = Subscriber::for_user( $user_id );
		if ( ! $subscriber ) {
			return new WP_Error( 'ppaccess_no_subscriber', __( 'No subscription found.', 'paywallproject' ), array( 'status' => 404 ) );
		}
		if ( $this->is_external_subscriber( $subscriber ) ) {
			return $this->external_subscription_error();
		}

		$sub_id = $subscriber->subscription_id();
		$levels = $this->subscription_service()->levels();
		$slug   = sanitize_key( (string) $request->get_param( 'level' ) );
		$level  = $levels->find_by_slug( $slug );
		if ( ! $level ) {
			return new WP_Error( 'ppaccess_invalid_level', __( 'Level not found.', 'paywallproject' ), array( 'status' => 404 ) );
		}

		/** @var \PaywallProjectAccess\Support\Settings $settings */
		$settings     = $this->container->get( \PaywallProjectAccess\Support\Settings::class );
		$subscribe_id = (int) $settings->get( 'page_for_subscribe', 0 );
		$checkout_url = $subscribe_id
			? add_query_arg( 'ppaccess_level', $level->slug, (string) get_permalink( $subscribe_id ) )
			: add_query_arg( 'ppaccess_level', $level->slug, home_url( '/' ) );

		// No active subscription — either no sub on file, or the subscription is
		// cancelled/expired. Either way treat as fresh checkout; there's nothing to
		// prorate and a new subscription will be created when they complete checkout.
		$active_statuses = array(
			Subscriber::STATUS_ACTIVE,
			Subscriber::STATUS_TRIALING,
			Subscriber::STATUS_PENDING_CANCEL,
			Subscriber::STATUS_PAST_DUE,
		);
		if ( '' === $sub_id || ! in_array( $subscriber->status(), $active_statuses, true ) ) {
			// If the subscriber already has a Stripe customer, their balance
			// (negative = credit) will reduce the first invoice automatically.
			// Surface it so the checkout can show the correct amount due.
			$customer_balance_cents = 0;
			$customer_id            = $subscriber->customer_id();
			if ( '' !== $customer_id ) {
				$stripe   = $this->stripe_gateway();
				$customer = $stripe->retrieve_customer( $customer_id );
				if ( ! empty( $customer['balance'] ) ) {
					$customer_balance_cents = (int) $customer['balance'];
				}
			}
			return new WP_REST_Response(
				array(
					'fresh_checkout'         => true,
					'level_name'             => $level->name,
					'level_slug'             => $level->slug,
					'checkout_url'           => $checkout_url,
					'customer_balance_cents' => $customer_balance_cents,
					'level_price_cents'      => (int) round( $level->price * 100 ),
					'currency'               => $level->currency,
				)
			);
		}

		// Target has a trial, is non-recurring, or the current subscription is
		// trialing: the checkout flow cancels the old sub and starts fresh, so
		// proration preview is not applicable — redirect to fresh checkout instead.
		$level_has_trial  = \PaywallProjectAccess\Subscriptions\UpgradePathResolver::level_has_trial( $level );
		$stripe           = $this->stripe_gateway();
		$current_stripe   = $stripe->retrieve_subscription( $sub_id );
		$stripe_trial_end = (int) ( $current_stripe['trial_end'] ?? 0 );
		$current_is_trial = ( 'trialing' === ( $current_stripe['status'] ?? '' ) )
			|| Subscriber::STATUS_TRIALING === $subscriber->status()
			|| ( $stripe_trial_end > 0 && $stripe_trial_end > time() );
		if ( $current_is_trial || $level_has_trial ) {
			return new WP_REST_Response(
				array(
					'cancel_and_recheckout' => true,
					'current_is_trial'      => $current_is_trial,
					'level_name'            => $level->name,
					'level_slug'            => $level->slug,
					'checkout_url'          => $checkout_url,
				)
			);
		}

		if ( ! $level->recurring ) {
			return new WP_REST_Response(
				array(
					'non_recurring' => true,
					'level_name'    => $level->name,
					'level_slug'    => $level->slug,
					'checkout_url'  => $checkout_url,
				)
			);
		}

		// Pay-what-you-want target: the amount is chosen per-checkout and not a fixed
		// price, so there is no proration to preview here. The checkout flow cancels
		// the current subscription and starts a fresh one at the entered amount, so
		// route to re-checkout rather than previewing against the level's $0 price
		// (which would wrongly show a credit).
		if ( $level->custom_amount_active() ) {
			return new WP_REST_Response(
				array(
					'cancel_and_recheckout' => true,
					'level_name'            => $level->name,
					'level_slug'            => $level->slug,
					'checkout_url'          => $checkout_url,
				)
			);
		}

		// Same plan: normally skip the proration preview (always_invoice with same price
		// would show the full plan price). But if a surcharge is being added, we DO need
		// a real preview so the subscriber sees the $5 charge coming.
		//
		// Use the Stripe subscription's actual base price ID as the authoritative signal
		// rather than local level_id meta, which can be stale after multiple plan switches.
		$current_base_price_id = (string) ( $current_stripe['items']['data'][0]['price']['id'] ?? '' );
		$is_same_plan          = $subscriber->level_id() === $level->id
			|| ( '' !== $current_base_price_id && $current_base_price_id === (string) $level->stripe_price_id );
		$shipping_postal_code  = sanitize_text_field( (string) ( $request->get_param( 'shipping_postal_code' ) ?? '' ) );
		// Resolve coupon for the preview.
		// When a coupon is submitted in the form we always apply it locally to the
		// new plan's prorated charge only — never pass it to Stripe's preview API.
		// Passing it to Stripe produces inconsistent results: Stripe may ignore it
		// when the subscription already has that coupon, or may double-discount the
		// old plan credit by applying the coupon to both sides.
		// The old plan credit in Stripe's preview already reflects what the customer
		// actually paid (with any existing discount baked in), so applying the form
		// coupon locally to the new plan portion is always correct.
		// When there is NO form coupon, pass the subscription's existing discount
		// coupon to Stripe so both sides of the proration preview are consistently
		// discounted (the old credit and new charge both reflect the same coupon rate).
		$preview_coupon_code      = sanitize_text_field( (string) ( $request->get_param( 'coupon' ) ?? '' ) );
		$preview_stripe_coupon_id = '';
		$preview_local_coupon     = null; // Form coupon to apply locally after preview.

		if ( '' !== $preview_coupon_code ) {
			/** @var \PaywallProjectAccess\Subscriptions\CouponRepository $coupons */
			$coupons    = $this->container->get( \PaywallProjectAccess\Subscriptions\CouponRepository::class );
			$coupon_row = $coupons->find_active_by_code( $preview_coupon_code );
			if ( $coupon_row ) {
				// Always apply form coupons locally (see comment above).
				$preview_local_coupon = $coupon_row;
			}
		}

		if ( null === $preview_local_coupon ) {
			// No form coupon — use the existing subscription's discount coupon so
			// Stripe applies it consistently to both sides of the proration preview.
			$existing_coupon_id = (string) ( $current_stripe['discount']['coupon']['id']
				?? $current_stripe['discounts'][0]['coupon']['id']
				?? '' );
			if ( '' !== $existing_coupon_id ) {
				$preview_stripe_coupon_id = $existing_coupon_id;
			}
		}
		$surcharge_svc      = $this->container->get( \PaywallProjectAccess\Subscriptions\ShippingSurchargeService::class );
		$surcharge_price_id = ( '' !== $shipping_postal_code && $surcharge_svc->applies( $level, $shipping_postal_code ) )
			? $surcharge_svc->surcharge_stripe_price_id( $level )
			: '';

		// If no postal code was provided but the current subscription already has a
		// surcharge item, preserve it in the proration preview. Without this, the
		// preview deletes the existing surcharge item while the actual invoice keeps
		// it — causing the preview credit/charge amount to differ from the real one.
		if ( '' === $surcharge_price_id && ! empty( $current_stripe['items']['data'][1]['price']['id'] ) ) {
			$surcharge_price_id = (string) $current_stripe['items']['data'][1]['price']['id'];
		}

		// Same plan + surcharge: check whether the subscription already has that
		// surcharge item. If it does, this is a true no-charge same-plan visit.
		// If not, the surcharge is being newly added — compute the prorated amount
		// directly rather than relying on invoices/create_preview, which returns
		// the full plan price instead of just the surcharge delta.
		if ( $is_same_plan && '' !== $surcharge_price_id ) {
			$existing_price_ids       = array_column(
				array_column( (array) ( $current_stripe['items']['data'] ?? array() ), 'price' ),
				'id'
			);
			$surcharge_already_on_sub = in_array( $surcharge_price_id, $existing_price_ids, true );

			if ( ! $surcharge_already_on_sub ) {
				$period_start    = SubscriptionPeriod::start( $current_stripe );
				$period_end      = SubscriptionPeriod::end( $current_stripe );
				$now             = time();
				$period_length   = $period_end > $period_start ? $period_end - $period_start : 1;
				$remaining_secs  = max( 0, $period_end - $now );
				$surcharge_cents = (int) $level->surcharge_amount_cents;
				$prorated        = (int) round( $surcharge_cents * $remaining_secs / $period_length );
				return new WP_REST_Response(
					array(
						'level_name'     => $level->name,
						'level_slug'     => $level->slug,
						'amount_due'     => $prorated,
						'currency'       => strtoupper( (string) $level->currency ),
						'new_price'      => (int) round( $level->price * 100 ),
						'interval'       => $level->interval,
						'interval_count' => $level->interval_count,
						'same_plan'      => true,
						'surcharge_only' => true,
					)
				);
			}
			// Surcharge already present — treat as a no-charge same-plan visit.
			$is_same_plan_no_charge = true;
		}

		if ( $is_same_plan && ( '' === $surcharge_price_id || ! empty( $is_same_plan_no_charge ) ) ) {
			$same_plan_balance = 0;
			$same_plan_cid     = $subscriber->customer_id();
			if ( '' !== $same_plan_cid ) {
				$cust              = $this->stripe_gateway()->retrieve_customer( $same_plan_cid );
				$same_plan_balance = isset( $cust['balance'] ) ? (int) $cust['balance'] : 0;
			}
			return new WP_REST_Response(
				array(
					'level_name'       => $level->name,
					'level_slug'       => $level->slug,
					'amount_due'       => 0,
					'currency'         => strtoupper( (string) $level->currency ),
					'new_price'        => (int) round( $level->price * 100 ),
					'interval'         => $level->interval,
					'interval_count'   => $level->interval_count,
					'same_plan'        => true,
					'starting_balance' => $same_plan_balance,
				)
			);
		}

		// Ensure the new level has a Stripe price ID.
		if ( empty( $level->stripe_price_id ) ) {
			$ids = $stripe->ensure_product_and_price( $level );
			if ( empty( $ids['price'] ) ) {
				return new WP_Error( 'ppaccess_no_price', __( 'Could not determine price for this level.', 'paywallproject' ), array( 'status' => 502 ) );
			}
			$levels->set_stripe_ids( $level->id, $ids['product'], $ids['price'] );
			$refreshed = $levels->find( $level->id );
			$level     = ( null !== $refreshed ) ? $refreshed : $level;
		}

		// Only a genuine plan change reaches this point (every same-plan case has
		// already returned). A genuine plan change swaps the base price and drops
		// any existing shipping-surcharge item — that is exactly what change_plan
		// does via update_subscription_items() with an empty surcharge. The preview
		// must mirror that: carrying the current subscription's surcharge price into
		// the preview both disagrees with what actually happens AND, when the old
		// surcharge and the new base plan have different billing intervals (e.g. a
		// yearly surcharge against a new monthly base), makes Stripe reject the
		// preview for mixing intervals — leaving the customer with no proration
		// figure at all. So drop the surcharge from the plan-change preview.
		$surcharge_price_id = '';

		$preview = $stripe->preview_proration( $sub_id, (string) $level->stripe_price_id, $surcharge_price_id, $preview_stripe_coupon_id );
		if ( empty( $preview ) || ! empty( $preview['error'] ) || ! isset( $preview['amount_due'] ) ) {
			$stripe_error = (string) ( $preview['error']['message'] ?? '' );
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Preserve diagnostic context for failed Stripe previews.
			error_log(
				sprintf(
					'[ppaccess] preview_proration failed for sub %s -> price %s (surcharge "%s", coupon "%s"): %s | raw: %s',
					$sub_id,
					(string) $level->stripe_price_id,
					$surcharge_price_id,
					$preview_stripe_coupon_id,
					'' !== $stripe_error ? $stripe_error : '(empty/no amount_due)',
					wp_json_encode( $preview )
				)
			);
			return new WP_Error(
				'ppaccess_preview_failed',
				'' !== $stripe_error ? $stripe_error : __( 'Could not preview proration. Please try again.', 'paywallproject' ),
				array(
					'status'       => 502,
					'stripe_error' => $stripe_error,
				)
			);
		}

		$currency         = strtoupper( (string) ( $preview['currency'] ?? $level->currency ) );
		$amount_due       = (int) ( $preview['amount_due'] ?? 0 );
		$total            = (int) ( $preview['total'] ?? $amount_due );
		$starting_balance = (int) ( $preview['starting_balance'] ?? 0 ); // Negative = credit.

		// Apply the form coupon to the new plan's prorated portion only.
		// The old plan credit from Stripe already reflects what was actually charged
		// (with any existing discount baked in), so we isolate the new plan's prorated
		// amount from the preview total and apply the coupon just to that portion.
		if ( null !== $preview_local_coupon ) {
			$coupon_type  = (string) ( $preview_local_coupon['type'] ?? 'percent' );
			$coupon_value = (float) ( $preview_local_coupon['value'] ?? 0 );

			// Isolate the new plan's prorated charge from Stripe's actual preview
			// line items. Re-deriving it from the current subscription's period
			// (the previous behaviour) is only valid when the old and new plans
			// share a billing interval; switching across intervals (e.g. yearly ->
			// monthly) produced a wildly wrong split — and therefore a wrong amount
			// due — because the new monthly price was scaled by the fraction of a
			// *year* remaining. Reading Stripe's computed amounts is interval-agnostic
			// and naturally excludes the surcharge line (a different price).
			$new_plan_prorated = ProrationCalculator::new_plan_charge_cents(
				(array) ( $preview['lines']['data'] ?? array() ),
				(string) $level->stripe_price_id
			);

			// Defensive fallback: if the preview exposed no line for the new price,
			// estimate from the NEW plan's interval length (never the old period).
			if ( $new_plan_prorated <= 0 ) {
				$p_end             = SubscriptionPeriod::end( $current_stripe );
				$new_plan_prorated = ProrationCalculator::estimate_prorated_cents(
					(int) round( $level->price * 100 ),
					max( 0, $p_end - time() ),
					(string) $level->interval,
					(int) $level->interval_count
				);
			}

			// Everything else in the proration total — the credit for the plan being
			// left behind and any shipping surcharge lines — is preserved at full
			// value; only the new base plan is discounted by the form coupon.
			$old_plan_credit   = $total - $new_plan_prorated;
			$new_plan_prorated = ProrationCalculator::apply_coupon_cents( $new_plan_prorated, $coupon_type, $coupon_value );

			$total      = $new_plan_prorated + $old_plan_credit;
			$amount_due = max( 0, $total + $starting_balance );
		}

		return new WP_REST_Response(
			array(
				'level_name'       => $level->name,
				'level_slug'       => $level->slug,
				'amount_due'       => max( 0, $amount_due ), // Net charge; negative means $0 due.
				'proration_total'  => $total,                // Signed: negative = downgrade credit.
				'currency'         => $currency,
				'new_price'        => (int) round( $level->price * 100 ),
				'interval'         => $level->interval,
				'interval_count'   => $level->interval_count,
				'same_plan'        => $is_same_plan,         // true when only the surcharge is changing.
				'starting_balance' => $starting_balance,
			)
		);
	}

	/**
	 * Execute an immediate plan change for the current subscriber.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error Success data with redirect, or error.
	 */
	public function change_plan( WP_REST_Request $request ) {
		$user_id    = get_current_user_id();
		$subscriber = Subscriber::for_user( $user_id );
		if ( ! $subscriber ) {
			return new WP_Error( 'ppaccess_no_subscriber', __( 'No subscription found.', 'paywallproject' ), array( 'status' => 404 ) );
		}
		if ( $this->is_external_subscriber( $subscriber ) ) {
			return $this->external_subscription_error();
		}

		$sub_id = $subscriber->subscription_id();

		$service = $this->subscription_service();
		$levels  = $service->levels();
		$slug    = sanitize_key( (string) $request->get_param( 'level' ) );
		$level   = $levels->find_by_slug( $slug );
		if ( ! $level ) {
			return new WP_Error( 'ppaccess_invalid_level', __( 'Level not found.', 'paywallproject' ), array( 'status' => 404 ) );
		}

		// Switching to non-recurring: cancel any active Stripe subscription immediately
		// and redirect to the one-time checkout for that level.
		if ( ! $level->recurring ) {
			try {
				$service->cancel( $user_id, false );
			} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Stripe cancel failure must not block the local level switch.
			}
			/** @var \PaywallProjectAccess\Support\Settings $settings */
			$settings     = $this->container->get( \PaywallProjectAccess\Support\Settings::class );
			$subscribe_id = (int) $settings->get( 'page_for_subscribe', 0 );
			$checkout_url = $subscribe_id
				? add_query_arg( 'ppaccess_level', $level->slug, (string) get_permalink( $subscribe_id ) )
				: add_query_arg( 'ppaccess_level', $level->slug, home_url( '/' ) );
			return new WP_REST_Response(
				array(
					'non_recurring' => true,
					'redirect'      => $checkout_url,
				)
			);
		}

		// Recurring-to-recurring plan change requires an active subscription.
		if ( '' === $sub_id ) {
			return new WP_Error( 'ppaccess_not_recurring', __( 'Your current plan is not a recurring subscription.', 'paywallproject' ), array( 'status' => 400 ) );
		}

		$stripe = $this->stripe_gateway();
		if ( empty( $level->stripe_price_id ) ) {
			$ids = $stripe->ensure_product_and_price( $level );
			if ( empty( $ids['price'] ) ) {
				return new WP_Error( 'ppaccess_no_price', __( 'Could not determine price for this level.', 'paywallproject' ), array( 'status' => 502 ) );
			}
			$levels->set_stripe_ids( $level->id, $ids['product'], $ids['price'] );
			$refreshed_level = $levels->find( $level->id );
			$level           = ( null !== $refreshed_level ) ? $refreshed_level : $level;
		}

		// Resolve coupon: if one was submitted, get or create its Stripe coupon —
		// the cached ID is dropped whenever the coupon's terms are edited. If none,
		// pass a sentinel so update_subscription_items explicitly removes any
		// existing discount from the subscription.
		$coupon_code      = sanitize_text_field( (string) ( $request->get_param( 'coupon' ) ?? '' ) );
		$stripe_coupon_id = '';
		if ( '' !== $coupon_code ) {
			/** @var \PaywallProjectAccess\Subscriptions\CouponRepository $coupons */
			$coupons    = $this->container->get( \PaywallProjectAccess\Subscriptions\CouponRepository::class );
			$coupon_row = $coupons->find_active_by_code( $coupon_code );
			if ( $coupon_row ) {
				try {
					$stripe_coupon_id = $service->stripe_coupon_id_for( $coupon_row, $level );
				} catch ( \RuntimeException $e ) {
					return new WP_Error( 'ppaccess_coupon_stripe_failed', $e->getMessage(), array( 'status' => 502 ) );
				}
			}
		}

		try {
			$updated = $stripe->update_subscription_price( $sub_id, (string) $level->stripe_price_id, $level->id, $stripe_coupon_id, '' === $coupon_code );
			if ( empty( $updated['id'] ) ) {
				return new WP_Error( 'ppaccess_update_failed', __( 'Could not update subscription. Please contact support.', 'paywallproject' ), array( 'status' => 502 ) );
			}

			// Update local records: same subscription ID, new level, new period end.
			$new_expires = SubscriptionPeriod::end( $updated );
			if ( $new_expires > 0 ) {
				update_user_meta( $user_id, Subscriber::META_EXPIRES, $new_expires );
			}
			// Subscription ID stays the same — no new sub created.
			$subscriber->set_status( Subscriber::STATUS_ACTIVE, 'self_service' );
			// Last, so plan-changed listeners see the new period and status.
			$subscriber->switch_level( $level->id, 'self_service' );

			do_action( 'ppaccess_subscriber_level_changed', $user_id, $level->id );

			// Determine redirect URL — back to the article or account page.
			$source_post_id = absint( $request->get_param( 'source_post_id' ) );
			if ( $source_post_id <= 0 && '' !== \PaywallProjectAccess\Support\Request::cookie( 'ppaccess_nag_loc' ) ) {
				$source_post_id = absint( \PaywallProjectAccess\Support\Request::cookie( 'ppaccess_nag_loc' ) );
			}
			$account_id = (int) $this->container->get( \PaywallProjectAccess\Support\Settings::class )->get( 'page_for_account', 0 );
			if ( $source_post_id > 0 ) {
				$redirect = add_query_arg( 'ppaccess_subscribed', 1, (string) get_permalink( $source_post_id ) );
			} elseif ( $account_id ) {
				$redirect = add_query_arg( 'ppaccess_subscribed', 1, (string) get_permalink( $account_id ) );
			} else {
				$redirect = add_query_arg( 'ppaccess_subscribed', 1, home_url( '/' ) );
			}

			return new WP_REST_Response(
				array(
					'changed'    => true,
					'level_name' => $level->name,
					'status'     => Subscriber::STATUS_ACTIVE,
					'redirect'   => $redirect,
				)
			);
		} catch ( \Throwable $e ) {
			return new WP_Error( 'ppaccess_change_failed', $e->getMessage(), array( 'status' => 502 ) );
		}
	}

	/**
	 * Cancel the current user's subscription.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error Response with new status, or error.
	 */
	public function cancel( WP_REST_Request $request ) {
		$user_id    = get_current_user_id();
		$subscriber = Subscriber::for_user( $user_id );
		if ( ! $subscriber ) {
			return new WP_Error( 'ppaccess_no_subscriber', __( 'Subscription not found.', 'paywallproject' ), array( 'status' => 404 ) );
		}
		try {
			do_action( 'ppaccess_subscription_request_cancel', $user_id );
			$status = $this->subscription_service()->cancel( $user_id );
			return new WP_REST_Response( array( 'status' => $status ) );
		} catch ( Throwable $e ) {
			return $this->subscription_action_error( 'ppaccess_cancel_failed', $e, $user_id );
		}
	}

	/**
	 * Resume a canceled subscription for the current user.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error Response with new status, or error.
	 */
	public function resume( WP_REST_Request $request ) {
		$user_id    = get_current_user_id();
		$subscriber = Subscriber::for_user( $user_id );
		if ( ! $subscriber ) {
			return new WP_Error( 'ppaccess_no_subscriber', __( 'Subscription not found.', 'paywallproject' ), array( 'status' => 404 ) );
		}
		if ( Subscriber::STATUS_PAST_DUE === $subscriber->status() ) {
			return new WP_Error( 'ppaccess_past_due', __( 'Your payment is past due. Please update your payment method to reactivate.', 'paywallproject' ), array( 'status' => 403 ) );
		}
		try {
			do_action( 'ppaccess_subscription_request_resume', $user_id );
			$status = $this->subscription_service()->resume( $user_id );
			return new WP_REST_Response( array( 'status' => $status ) );
		} catch ( Throwable $e ) {
			return $this->subscription_action_error( 'ppaccess_resume_failed', $e, $user_id );
		}
	}

	/**
	 * Regenerate the current user's personal RSS feed token, invalidating the
	 * previous feed URL.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error New feed URL, or error.
	 */
	public function regenerate_rss_feed( WP_REST_Request $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- $request required by REST callback signature.
		if ( ! $this->feed()->is_enabled() ) {
			return new WP_Error( 'ppaccess_rss_feed_disabled', __( 'The subscriber RSS feed is disabled.', 'paywallproject' ), array( 'status' => 403 ) );
		}
		$user_id    = get_current_user_id();
		$subscriber = Subscriber::for_user( $user_id );
		if ( ! $subscriber || ! $subscriber->is_active() ) {
			return new WP_Error( 'ppaccess_no_active_subscription', __( 'An active subscription is required.', 'paywallproject' ), array( 'status' => 403 ) );
		}
		$this->feed()->regenerate_for_user( $user_id );
		return new WP_REST_Response( array( 'feed_url' => $this->feed()->feed_url_for_user( $user_id ) ) );
	}

	/**
	 * Redirect the current user to the Stripe billing portal to update their payment method.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error Redirect URL response, or error.
	 */
	public function update_payment_method( WP_REST_Request $request ) {
		$user_id    = get_current_user_id();
		$subscriber = Subscriber::for_user( $user_id );
		if ( ! $subscriber ) {
			return new WP_Error( 'ppaccess_no_subscriber', __( 'Subscription not found.', 'paywallproject' ), array( 'status' => 404 ) );
		}

		try {
			do_action( 'ppaccess_subscription_update_payment_method', $user_id );
			$url = $this->subscription_service()->billing_portal_url( $user_id, $this->safe_return_url( $request ) );

			return new WP_REST_Response(
				array(
					'status' => 'redirect',
					'url'    => $url,
				)
			);
		} catch ( Throwable $e ) {
			return $this->subscription_action_error( 'ppaccess_update_payment_failed', $e, $user_id );
		}
	}

	/**
	 * Resolve the SubscriptionService from the container.
	 *
	 * @return SubscriptionService Subscription service instance.
	 */
	private function subscription_service(): SubscriptionService {
		return $this->container->get( SubscriptionService::class );
	}

	/**
	 * Resolve the SubscriberFeed service from the container.
	 *
	 * @return SubscriberFeed Subscriber feed service instance.
	 */
	private function feed(): SubscriberFeed {
		return $this->container->get( SubscriberFeed::class );
	}

	/**
	 * Resolve the ProfilePhoto service from the container.
	 *
	 * @return ProfilePhoto Profile photo service instance.
	 */
	private function profile_photo(): ProfilePhoto {
		return $this->container->has( ProfilePhoto::class ) ? $this->container->get( ProfilePhoto::class ) : new ProfilePhoto();
	}

	/**
	 * Resolve the Stripe gateway from the container.
	 *
	 * @return \PaywallProjectAccess\Gateways\Stripe\StripeGateway Stripe gateway instance.
	 */
	private function stripe_gateway(): \PaywallProjectAccess\Gateways\Stripe\StripeGateway {
		return $this->container->get( \PaywallProjectAccess\Gateways\Stripe\StripeGateway::class );
	}

	/**
	 * Whether a subscriber is managed by WooCommerce (or another external gateway).
	 *
	 * @param Subscriber $subscriber Subscriber record.
	 * @return bool
	 */
	private function is_external_subscriber( Subscriber $subscriber ): bool {
		return 'woocommerce' === strtolower( $subscriber->gateway() );
	}

	/**
	 * Whether profile changes may be synchronized to Stripe.
	 *
	 * Empty gateway metadata is treated as legacy Stripe data; explicit external
	 * gateways are never sent to Stripe.
	 *
	 * @param Subscriber $subscriber Subscriber record.
	 * @return bool
	 */
	private function is_stripe_subscriber( Subscriber $subscriber ): bool {
		return '' === $subscriber->gateway() || 'stripe' === strtolower( $subscriber->gateway() );
	}

	/**
	 * Build the error returned when WooCommerce owns subscription management.
	 *
	 * @return WP_Error Error response.
	 */
	private function external_subscription_error(): WP_Error {
		return new WP_Error(
			'ppaccess_external_subscription',
			__( 'This subscription is managed by WooCommerce. Manage it from your WooCommerce account.', 'paywallproject' ),
			array( 'status' => 409 )
		);
	}

	/**
	 * Resolve the Logger from the container.
	 *
	 * @return Logger Logger instance.
	 */
	private function logger(): Logger {
		return $this->container->get( Logger::class );
	}

	/**
	 * Resolve the Redirects helper from the container.
	 *
	 * @return Redirects Redirects instance.
	 */
	private function redirects(): Redirects {
		return $this->container->get( Redirects::class );
	}

	/**
	 * Normalise a sign-in identifier that may be an email address or a username.
	 *
	 * Emails are cleaned with sanitize_email(); anything else is treated as a
	 * WordPress username and cleaned with sanitize_user(). This preserves plain
	 * usernames that sanitize_email() would otherwise strip, while still letting
	 * wp_authenticate() resolve either form.
	 *
	 * @param string $raw Raw identifier from the request.
	 * @return string Normalised identifier.
	 */
	public static function normalize_login_identifier( string $raw ): string {
		$raw = trim( $raw );
		if ( is_email( $raw ) ) {
			return sanitize_email( $raw );
		}
		return sanitize_user( $raw );
	}

	/**
	 * Build the checkout-account response payload.
	 *
	 * @param int    $user_id  WordPress user ID.
	 * @param string $email    User email address.
	 * @param bool   $existing Whether this is an existing account (as opposed to newly registered).
	 * @param int    $status   HTTP status code.
	 * @return WP_REST_Response Response with user data, nonce, and checkout token.
	 */
	private function checkout_account_response( int $user_id, string $email, bool $existing, int $status = 200 ): WP_REST_Response {
		$subscriber        = \PaywallProjectAccess\Domain\Subscriber::for_user( $user_id );
		$has_recurring_sub = $subscriber && '' !== $subscriber->subscription_id()
			&& in_array(
				$subscriber->status(),
				array(
					\PaywallProjectAccess\Domain\Subscriber::STATUS_ACTIVE,
					\PaywallProjectAccess\Domain\Subscriber::STATUS_TRIALING,
					\PaywallProjectAccess\Domain\Subscriber::STATUS_PENDING_CANCEL,
					\PaywallProjectAccess\Domain\Subscriber::STATUS_PAST_DUE,
				),
				true
			);

		return new WP_REST_Response(
			array(
				'user_id'           => $user_id,
				'email'             => $email,
				'existing'          => $existing,
				'has_recurring_sub' => (bool) $has_recurring_sub,
				'nonce'             => wp_create_nonce( 'wp_rest' ),
				// Single-use token that lets the next REST call (subscribe / intent)
				// authenticate without relying on the auth cookie being stored from
				// this response, which is unreliable on some browser/server combos.
				'checkout_token'    => \PaywallProjectAccess\Rest\RestController::create_checkout_token( $user_id ),
			),
			$status
		);
	}

	/**
	 * Log a subscription action error and return a generic WP_Error.
	 *
	 * @param string    $code    Error code.
	 * @param Throwable $e       The caught exception.
	 * @param int       $user_id WordPress user ID for log context.
	 * @return WP_Error Generic subscription error response.
	 */
	private function subscription_action_error( string $code, Throwable $e, int $user_id ): WP_Error {
		$this->logger()->error(
			$code,
			array(
				'message' => $e->getMessage(),
			),
			$user_id
		);

		return new WP_Error(
			$code,
			__( 'Could not update your subscription. Please contact support if this continues.', 'paywallproject' ),
			array( 'status' => 502 )
		);
	}

	/**
	 * Extract and validate a return URL from the request or referer header.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return string Validated absolute URL, falling back to home URL.
	 */
	private function safe_return_url( WP_REST_Request $request ): string {
		$fallback = home_url( '/' );
		$url      = (string) ( $request->get_param( 'return_url' ) ?? '' );
		if ( '' === $url ) {
			$url = (string) wp_get_referer();
		}

		return wp_validate_redirect( esc_url_raw( $url ), $fallback );
	}
}
