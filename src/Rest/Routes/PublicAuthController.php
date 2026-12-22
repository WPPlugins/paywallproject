<?php
/**
 * Public auth REST: register / login / passwordless / account.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Rest\Routes;

use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Emails\EmailService;
use PaywallProjectAccess\Frontend\PasswordlessLogin;
use PaywallProjectAccess\Frontend\ProfilePhoto;
use PaywallProjectAccess\Gateways\Stripe\SubscriptionPeriod;
use PaywallProjectAccess\Registration\Redirects;
use PaywallProjectAccess\Rest\RestController;
use PaywallProjectAccess\Rss\SubscriberFeed;
use PaywallProjectAccess\Subscriptions\AddOns;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Subscriptions\PaymentHistory;
use PaywallProjectAccess\Subscriptions\ShippingSurchargeService;
use PaywallProjectAccess\Subscriptions\SubscriberAdminService;
use PaywallProjectAccess\Subscriptions\SubscriptionActionResult;
use PaywallProjectAccess\Subscriptions\CheckoutResume;
use PaywallProjectAccess\Subscriptions\SubscriptionCheckoutService;
use PaywallProjectAccess\Subscriptions\SubscriptionService;
use PaywallProjectAccess\Support\LoginThrottle;
use PaywallProjectAccess\Support\Logger;
use PaywallProjectAccess\Support\RateBucket;
use PaywallProjectAccess\Support\Request;
use Throwable;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use PaywallProjectAccess\Support\ActorContext;
use PaywallProjectAccess\Support\OperationException;
use PaywallProjectAccess\Support\AuditUnavailableException;

/**
 * REST controller for public authentication actions (register, login, account management).
 *
 * @package PaywallProjectAccess\Rest\Routes
 */
final class PublicAuthController extends RestController {

	/** Option name prefix of the sign-in link email rate buckets. */
	public const SIGN_IN_MAIL_PREFIX = 'ppaccess_signin_mail_';

	/** Option name prefix of the per-IP checkout email-check buckets. */
	public const ACCOUNT_CHECK_PREFIX = 'ppaccess_account_check_ip_';

	/** Window the checkout email checks are counted in. */
	public const ACCOUNT_CHECK_WINDOW = 15 * MINUTE_IN_SECONDS;

	/** Checkout email checks one IP address may make per window. */
	public const ACCOUNT_CHECK_PER_IP = 30;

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
			'/public/account/addons/cancel',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'cancel_addon' ),
				'permission_callback' => array( $this, 'check_logged_in_with_nonce' ),
				'args'                => array(
					'addon_id' => array(
						'required' => true,
						'type'     => 'integer',
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/public/account/receipt',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'receipt' ),
				'permission_callback' => array( $this, 'check_receipt_link' ),
				'args'                => array(
					'txn' => array(
						'required' => true,
						'type'     => 'integer',
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/public/account/addons/resume',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'resume_addon' ),
				'permission_callback' => array( $this, 'check_logged_in_with_nonce' ),
				'args'                => array(
					'addon_id' => array(
						'required' => true,
						'type'     => 'integer',
					),
				),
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
			'/public/account/update-shipping',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'update_shipping' ),
				'permission_callback' => array( $this, 'check_logged_in_with_nonce' ),
				'args'                => array(
					'shipping' => array(
						'required' => true,
						'type'     => 'object',
					),
				),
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
					'quote_id'       => array(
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

		// Checkout degrades when throttled: the reader carries on as a new
		// account, and checkout refuses an email that has one (ppaccess_email_exists).
		if ( ! self::take_account_check_slot() ) {
			return new WP_Error(
				'ppaccess_email_check_throttled',
				__( 'Too many requests. Please try again later.', 'paywallproject' ),
				array(
					'status'      => 429,
					'retry_after' => self::ACCOUNT_CHECK_WINDOW,
				)
			);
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
	 * Take one checkout email-check slot for the caller's IP address.
	 *
	 * @return bool False when this IP has used up its lookups for the window.
	 */
	private static function take_account_check_slot(): bool {
		/**
		 * Filters how many checkout email checks (/public/check-account-email)
		 * one IP address may make per 15 minutes. Many readers can share one
		 * address (an office, a school), so keep it well above what one
		 * reader needs.
		 *
		 * @param int $limit Checks per IP per window.
		 */
		$limit = (int) apply_filters( 'ppaccess_check_account_email_limit', self::ACCOUNT_CHECK_PER_IP );
		$ip    = Request::remote_ip();
		$key   = '' !== $ip ? hash_hmac( 'sha256', $ip, wp_salt( 'auth' ) ) : 'unknown';
		RateBucket::sweep( self::ACCOUNT_CHECK_PREFIX, time() - DAY_IN_SECONDS );
		return RateBucket::take( self::ACCOUNT_CHECK_PREFIX . $key, $limit, self::ACCOUNT_CHECK_WINDOW );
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
			if ( ! LoginThrottle::reserve( $email ) ) {
				return LoginThrottle::error();
			}
			$user = wp_authenticate( $email, $password );
			if ( is_wp_error( $user ) ) {
				return new WP_Error( 'ppaccess_login_failed', __( 'Invalid email or password.', 'paywallproject' ), array( 'status' => 401 ) );
			}
			LoginThrottle::record_success( $email );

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
		PaymentHistory::mark_checkout_account( (int) $user_id );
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
		// Reserve the attempt before checking the password, so overlapping
		// requests cannot all slip under the cap.
		if ( ! LoginThrottle::reserve( $identifier ) ) {
			return LoginThrottle::error();
		}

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
		LoginThrottle::record_success( $identifier );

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
	 * Every reply is the same, whether a link went out or not, so it never
	 * reveals an account, its role, or a rate limit. Staff and site managers
	 * get no link (PasswordlessLogin::allowed_for()).
	 *
	 * @return WP_REST_Response Always sent: true and the same message.
	 */
	public function passwordless( WP_REST_Request $request ) {
		$email = sanitize_email( (string) $request->get_param( 'email' ) );
		$user  = $email ? get_user_by( 'email', $email ) : null;
		$reply = new WP_REST_Response(
			array(
				'sent'    => true,
				/* translators: %s: email address the link was sent to. */
				'message' => sprintf( __( 'Check your inbox. We sent a sign-in link to %s.', 'paywallproject' ), $email ),
			),
			200
		);
		if ( ! $user || ! PasswordlessLogin::allowed_for( (int) $user->ID ) || ! $this->may_send_sign_in_link( (int) $user->ID ) ) {
			return $reply;
		}
		// From a checkout, an unfinished checkout account (no password ever
		// chosen) gets the resume link instead: it returns to that level's
		// checkout and carries the resume limits and click-time checks.
		if ( '' !== (string) $request->get_param( 'level' ) ) {
			/** @var SubscriptionCheckoutService $checkout */
			$checkout = $this->container->get( SubscriptionCheckoutService::class );
			$message  = $checkout->send_sign_in_link(
				array(
					'level'      => $request->get_param( 'level' ),
					'email'      => $email,
					'coupon'     => $request->get_param( 'coupon' ),
					'return_url' => $request->get_param( 'redirect' ),
				)
			);
			if ( null !== $message ) {
				return $reply;
			}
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
		return $reply;
	}

	/**
	 * Reserve one sign-in link email: one per account per cooldown, and an
	 * hourly cap per IP address, the same caps as checkout resume links.
	 *
	 * @param int $user_id Account the link is for.
	 * @return bool Whether both limits had room.
	 */
	private function may_send_sign_in_link( int $user_id ): bool {
		RateBucket::sweep( self::SIGN_IN_MAIL_PREFIX, time() - DAY_IN_SECONDS );
		$ip = Request::remote_ip();
		return RateBucket::take( self::SIGN_IN_MAIL_PREFIX . 'u_' . $user_id, 1, CheckoutResume::SEND_COOLDOWN )
			&& ( '' === $ip || RateBucket::take( self::SIGN_IN_MAIL_PREFIX . 'ip_' . hash_hmac( 'sha256', $ip, wp_salt( 'auth' ) ), (int) apply_filters( 'ppaccess_sign_in_link_ip_limit', CheckoutResume::MAIL_PER_IP ), HOUR_IN_SECONDS ) );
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
	 * Change the current reader's shipping address, when the publisher lets
	 * readers do that (Settings → Stripe). The Stripe customer is updated
	 * first, then the address here, and the admin is emailed the old and new
	 * address, with a note when the plan's shipping surcharge now applies
	 * differently. The subscription itself is never changed.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_shipping( WP_REST_Request $request ) {
		$user_id = get_current_user_id();
		/** @var \PaywallProjectAccess\Support\Settings $settings */
		$settings = $this->container->get( \PaywallProjectAccess\Support\Settings::class );
		if ( 1 !== (int) $settings->get( 'reader_edit_shipping', 0 ) ) {
			return new WP_Error( 'ppaccess_shipping_locked', __( 'To change your shipping address, contact us.', 'paywallproject' ), array( 'status' => 403 ) );
		}
		$raw     = (array) $request->get_param( 'shipping' );
		$address = array();
		foreach ( SubscriberAdminService::SHIPPING_KEYS as $key ) {
			$address[ $key ] = sanitize_text_field( (string) ( $raw[ $key ] ?? '' ) );
		}
		$address['country'] = strtoupper( $address['country'] );
		if ( '' === $address['line1'] || '' === $address['city'] || '' === $address['postal_code'] ) {
			return new WP_Error( 'ppaccess_shipping_incomplete', __( 'Enter the address, city and postal code.', 'paywallproject' ), array( 'status' => 400 ) );
		}
		if ( '' !== $address['country'] && 1 !== preg_match( '/^[A-Z]{2}$/', $address['country'] ) ) {
			return new WP_Error( 'ppaccess_shipping_country', __( 'Enter the country as a two-letter code, such as US.', 'paywallproject' ), array( 'status' => 400 ) );
		}

		$old = get_user_meta( $user_id, SubscriberAdminService::META_SHIPPING, true );
		$old = is_array( $old ) ? $old : array();
		try {
			/** @var SubscriberAdminService $service */
			$service = $this->container->get( SubscriberAdminService::class );
			$result  = $service->update_profile( $user_id, array( 'shipping' => $address ), ActorContext::self_service( $user_id, 'update-shipping-address' ) );
		} catch ( OperationException $e ) {
			return new WP_Error( $e->operation_code(), __( 'We couldn’t save your address. Please try again, or contact us.', 'paywallproject' ), array( 'status' => $e->status() ) );
		}
		if ( SubscriptionActionResult::UNCHANGED !== $result->outcome ) {
			$this->notify_shipping_changed( $user_id, $old, $address );
		}
		return new WP_REST_Response( array( 'updated' => true ) );
	}

	/**
	 * Email the admins a reader's new shipping address.
	 *
	 * @param int                  $user_id Reader.
	 * @param array<string,mixed>  $old     Address before.
	 * @param array<string,string> $address Address now.
	 * @return void
	 */
	private function notify_shipping_changed( int $user_id, array $old, array $address ): void {
		/** @var EmailService $emails */
		$emails     = $this->container->get( EmailService::class );
		$subscriber = Subscriber::for_user( $user_id );
		$level      = $subscriber && $subscriber->level_id() > 0 ? $this->container->get( LevelRepository::class )->find( $subscriber->level_id() ) : null;
		$note       = '';
		if ( $level ) {
			/** @var ShippingSurchargeService $surcharge */
			$surcharge = $this->container->get( ShippingSurchargeService::class );
			$before    = $surcharge->applies( $level, (string) ( $old['postal_code'] ?? '' ) );
			$after     = $surcharge->applies( $level, $address['postal_code'] );
			if ( $before !== $after ) {
				$note = $after
					/* translators: %s: plan name. */
					? sprintf( __( 'The %s shipping surcharge now applies to this address. Their subscription was not changed; add the surcharge in Stripe if it should.', 'paywallproject' ), $level->name )
					/* translators: %s: plan name. */
					: sprintf( __( 'The %s shipping surcharge no longer applies to this address. Their subscription was not changed; remove the surcharge in Stripe if it should.', 'paywallproject' ), $level->name );
			}
		}
		$vars = array(
			'old_address'    => '' !== EmailService::format_address( $old ) ? EmailService::format_address( $old ) : __( 'None', 'paywallproject' ),
			'surcharge_note' => $note,
			'subscriber_url' => admin_url( 'admin.php?page=ppaccess-subscriber-detail&user=' . $user_id ),
		);
		foreach ( $emails->admin_recipients( $level ? (int) $level->id : 0 ) as $to ) {
			$emails->send( 'admin_shipping_changed', $to, $vars, $user_id );
		}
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
		try {
			AddOns::refuse_as_plan( $level );
		} catch ( OperationException $e ) {
			return $e->to_wp_error();
		}
		$postal_refusal = $this->postal_code_refusal( $level, $user_id, $request );
		if ( null !== $postal_refusal ) {
			return $postal_refusal;
		}

		/** @var \PaywallProjectAccess\Support\Settings $settings */
		$settings     = $this->container->get( \PaywallProjectAccess\Support\Settings::class );
		$subscribe_id = (int) $settings->get( 'page_for_subscribe', 0 );
		$checkout_url = $subscribe_id
			? add_query_arg( 'ppaccess_level', $level->slug, (string) get_permalink( $subscribe_id ) )
			: add_query_arg( 'ppaccess_level', $level->slug, home_url( '/' ) );

		// Authorize.net has no proration or customer balance. A plan change is a new
		// checkout that credits the unused time and cancels the old subscription,
		// so never ask Stripe about an Authorize.net subscription.
		if ( \PaywallProjectAccess\Gateways\AuthorizeNet\AuthorizeNetGateway::ID === $subscriber->gateway() ) {
			$credit = $this->container->get( \PaywallProjectAccess\Subscriptions\SubscriptionCheckoutService::class )->authorizenet_switch_credit_cents( $user_id, $level );
			return new WP_REST_Response(
				array(
					'fresh_checkout'         => true,
					'level_name'             => $level->name,
					'level_slug'             => $level->slug,
					'checkout_url'           => $checkout_url,
					// Negative balance = credit, as the Stripe branch reports it.
					'customer_balance_cents' => -$credit,
					'level_price_cents'      => (int) round( $level->price * 100 ),
					'currency'               => $level->currency,
				)
			);
		}

		if ( ! \PaywallProjectAccess\Subscriptions\UpgradePathResolver::is_upgrade_candidate( $sub_id, $subscriber->status() ) ) {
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

		// A trial on either side means the checkout flow cancels the old
		// subscription and starts fresh, so there is no proration to preview.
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

		$current_base_price_id = (string) ( $current_stripe['items']['data'][0]['price']['id'] ?? '' );
		$is_same_plan          = $subscriber->level_id() === $level->id
			|| ( '' !== $current_base_price_id && $current_base_price_id === (string) $level->stripe_price_id );
		$shipping_postal_code  = sanitize_text_field( (string) ( $request->get_param( 'shipping_postal_code' ) ?? '' ) );
		$preview_coupon_code   = sanitize_text_field( (string) ( $request->get_param( 'coupon' ) ?? '' ) );
		$surcharge_svc         = $this->container->get( \PaywallProjectAccess\Subscriptions\ShippingSurchargeService::class );
		$surcharge_price_id    = ( '' !== $shipping_postal_code && $surcharge_svc->applies( $level, $shipping_postal_code ) )
			? $surcharge_svc->surcharge_stripe_price_id( $level )
			: '';

		if ( '' === $surcharge_price_id && ! empty( $current_stripe['items']['data'][1]['price']['id'] ) ) {
			$surcharge_price_id = (string) $current_stripe['items']['data'][1]['price']['id'];
		}

		// Same plan with no coupon and no surcharge change: nothing to commit, so no quote.
		// With a coupon, the service quotes zero now and the commit applies the coupon.
		$same_plan_no_charge = $is_same_plan && '' === $surcharge_price_id && '' === $preview_coupon_code;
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
			$same_plan_no_charge = '' === $preview_coupon_code;
		}

		if ( $same_plan_no_charge ) {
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

		try {
			$quote = $this->subscription_service()->preview_plan_change( $user_id, $level, $preview_coupon_code, ActorContext::self_service( $user_id, 'preview_plan_change' ), $current_stripe, '' !== $shipping_postal_code ? $shipping_postal_code : null );
		} catch ( OperationException $e ) {
			return $e->to_wp_error();
		}
		$quote['other_subscriptions'] = $this->other_subscriptions( $user_id, $level->id, (string) ( $quote['billing_mode'] ?? '' ) );
		return new WP_REST_Response( $quote );
	}

	/**
	 * What a plan change does to the reader's add-ons, for the confirm step.
	 *
	 * @param int    $user_id      Reader.
	 * @param int    $level_id     Plan they are moving to.
	 * @param string $billing_mode How the change is billed.
	 * @return list<array<string,string>>
	 */
	private function other_subscriptions( int $user_id, int $level_id, string $billing_mode ): array {
		if ( ! $this->container->has( \PaywallProjectAccess\Frontend\ExtrasView::class ) ) {
			return array();
		}
		try {
			return $this->container->get( \PaywallProjectAccess\Frontend\ExtrasView::class )->plan_change_effects( $user_id, $level_id, $billing_mode );
		} catch ( Throwable $e ) {
			return array();
		}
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

		$service = $this->subscription_service();
		$slug    = sanitize_key( (string) $request->get_param( 'level' ) );
		$level   = $service->levels()->find_by_slug( $slug );
		if ( ! $level ) {
			return new WP_Error( 'ppaccess_invalid_level', __( 'Level not found.', 'paywallproject' ), array( 'status' => 404 ) );
		}
		try {
			AddOns::refuse_as_plan( $level );
		} catch ( OperationException $e ) {
			return $e->to_wp_error();
		}
		$postal_refusal = $this->postal_code_refusal( $level, $user_id, $request );
		if ( null !== $postal_refusal ) {
			return $postal_refusal;
		}

		if ( ! $level->recurring ) {
			try {
				$service->cancel( $user_id, false, ActorContext::self_service( $user_id, 'change_plan' ) );
			} catch ( AuditUnavailableException $e ) {
				return new WP_Error( $e->operation_code(), $e->getMessage(), array( 'status' => $e->status() ) );
			} catch ( \Throwable $e ) {
				return $this->subscription_action_error( 'ppaccess_cancel_failed', $e, $user_id );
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

		$quote_id = sanitize_text_field( (string) ( $request->get_param( 'quote_id' ) ?? '' ) );
		if ( '' === $quote_id ) {
			return new WP_Error( 'ppaccess_quote_required', __( 'Please reload the page and preview the plan change again.', 'paywallproject' ), array( 'status' => 400 ) );
		}
		try {
			$result = $service->change_plan( $user_id, $quote_id, ActorContext::self_service( $user_id, 'change_plan' ), null !== $request->get_param( 'shipping_postal_code' ) ? sanitize_text_field( (string) $request->get_param( 'shipping_postal_code' ) ) : null );
		} catch ( OperationException $e ) {
			return $e->to_wp_error();
		} catch ( \Throwable $e ) {
			return new WP_Error( 'ppaccess_change_failed', $e->getMessage(), array( 'status' => 502 ) );
		}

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
				'level_name' => $result['level_name'],
				'status'     => $result['status'],
				'redirect'   => $redirect,
			)
		);
	}

	/**
	 * Refuse a plan change to a level the subscriber's postal code may not take.
	 *
	 * The code typed on the form wins; otherwise the delivery address already
	 * on the account decides. With neither, the reader is refused and sent to
	 * the checkout, which asks for one.
	 *
	 * @param \PaywallProjectAccess\Domain\Level $level   Level being switched to.
	 * @param int                                $user_id Subscriber.
	 * @param WP_REST_Request                    $request REST request.
	 * @return WP_Error|null
	 */
	private function postal_code_refusal( \PaywallProjectAccess\Domain\Level $level, int $user_id, WP_REST_Request $request ): ?WP_Error {
		if ( ! \PaywallProjectAccess\Subscriptions\PostalCodePolicy::restricts( $level ) ) {
			return null;
		}
		$postal = sanitize_text_field( (string) ( $request->get_param( 'shipping_postal_code' ) ?? '' ) );
		if ( '' === trim( $postal ) ) {
			$stored = get_user_meta( $user_id, \PaywallProjectAccess\Subscriptions\SubscriberAdminService::META_SHIPPING, true );
			$postal = is_array( $stored ) ? (string) ( $stored['postal_code'] ?? '' ) : '';
		}
		$refusal = \PaywallProjectAccess\Subscriptions\PostalCodePolicy::refusal(
			$level,
			$postal,
			\PaywallProjectAccess\Subscriptions\PostalCodePolicy::alternative(
				$level,
				$this->subscription_service()->levels(),
				$this->container->get( \PaywallProjectAccess\Support\Settings::class )
			)
		);
		if ( null === $refusal ) {
			return null;
		}
		return new WP_Error(
			'ppaccess_postal_code_not_eligible',
			$refusal['message'],
			array(
				'status'    => 403,
				'alt_url'   => $refusal['alt_url'],
				'alt_label' => $refusal['alt_label'],
			)
		);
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
			$status = $this->subscription_service()->cancel( $user_id, true, ActorContext::self_service( $user_id, 'cancel_subscription' ) );
			if ( filter_var( $request->get_param( 'also_addons' ), FILTER_VALIDATE_BOOLEAN ) ) {
				$this->cancel_addons_too( $user_id );
			}
			return new WP_REST_Response( array( 'status' => $status ) );
		} catch ( AuditUnavailableException $e ) {
			return new WP_Error( $e->operation_code(), $e->getMessage(), array( 'status' => $e->status() ) );
		} catch ( Throwable $e ) {
			return $this->subscription_action_error( 'ppaccess_cancel_failed', $e, $user_id );
		}
	}

	/**
	 * Stop renewing everything the reader has besides their plan, when they
	 * ticked "Also cancel my add-ons". The plan is already cancelled, so a
	 * failure here is logged rather than reported.
	 *
	 * @param int $user_id Reader.
	 * @return void
	 */
	private function cancel_addons_too( int $user_id ): void {
		try {
			if ( $this->container->has( AddOns::class ) ) {
				$this->container->get( AddOns::class )->cancel_all( $user_id, ActorContext::self_service( $user_id, 'cancel_addons_with_plan' ) );
			}
			if ( $this->container->has( \PaywallProjectAccess\Extras\ExtraService::class ) ) {
				$this->container->get( \PaywallProjectAccess\Extras\ExtraService::class )->cancel_all( $user_id );
			}
		} catch ( Throwable $e ) {
			if ( $this->container->has( \PaywallProjectAccess\Support\Logger::class ) ) {
				$this->container->get( \PaywallProjectAccess\Support\Logger::class )->error( 'addon.cancel_with_plan_failed', array( 'error' => $e->getMessage() ), $user_id );
			}
		}
	}

	/**
	 * Start renewing again every add-on that was set to end, when the reader
	 * resumed their plan and kept "Also keep my add-ons" ticked. The plan is
	 * already resumed, so a failure here is logged rather than reported.
	 *
	 * @param int $user_id Reader.
	 * @return void
	 */
	private function resume_addons_too( int $user_id ): void {
		try {
			if ( $this->container->has( AddOns::class ) ) {
				$this->container->get( AddOns::class )->resume_all( $user_id, ActorContext::self_service( $user_id, 'resume_addons_with_plan' ) );
			}
			if ( $this->container->has( \PaywallProjectAccess\Extras\ExtraService::class ) ) {
				$this->container->get( \PaywallProjectAccess\Extras\ExtraService::class )->resume_all( $user_id );
			}
		} catch ( Throwable $e ) {
			if ( $this->container->has( \PaywallProjectAccess\Support\Logger::class ) ) {
				$this->container->get( \PaywallProjectAccess\Support\Logger::class )->error( 'addon.resume_with_plan_failed', array( 'error' => $e->getMessage() ), $user_id );
			}
		}
	}

	/**
	 * Stop one of the current user's add-ons at the end of its paid period.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error The add-on's new state, or error.
	 */
	public function cancel_addon( WP_REST_Request $request ) {
		$user_id = get_current_user_id();
		try {
			$addon = $this->container->get( AddOns::class )->cancel( $user_id, (int) $request->get_param( 'addon_id' ), ActorContext::self_service( $user_id, 'cancel_addon' ) );
		} catch ( OperationException $e ) {
			return $e->to_wp_error();
		} catch ( Throwable $e ) {
			return $this->subscription_action_error( 'ppaccess_addon_cancel_failed', $e, $user_id );
		}
		return new WP_REST_Response(
			array(
				'addon_id'   => $addon->id,
				'status'     => $addon->status,
				'expires_at' => $addon->expires_at,
				'message'    => $addon->expires_at > 0
					/* translators: %s: date the add-on ends. */
					? sprintf( __( 'Your add-on ends on %s.', 'paywallproject' ), wp_date( (string) get_option( 'date_format' ), $addon->expires_at ) )
					: __( 'Your add-on will not renew.', 'paywallproject' ),
			)
		);
	}

	/**
	 * The receipt link is a plain link (it opens in a new tab), so its nonce
	 * travels in the URL rather than a header.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return true|WP_Error
	 */
	public function check_receipt_link( WP_REST_Request $request ) {
		$nonce = sanitize_text_field( (string) ( $request->get_param( '_wpnonce' ) ?? '' ) );
		if ( is_user_logged_in() && '' !== $nonce && false !== wp_verify_nonce( $nonce, 'wp_rest' ) ) {
			return true;
		}
		return new WP_Error( 'ppaccess_not_logged_in', __( 'You must be logged in.', 'paywallproject' ), array( 'status' => 401 ) );
	}

	/**
	 * Send the reader to Stripe's receipt for one of their payments in
	 * Billing history.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error A redirect, or error.
	 */
	public function receipt( WP_REST_Request $request ) {
		$user_id = get_current_user_id();
		$row     = ( new \PaywallProjectAccess\Subscriptions\TransactionRepository() )->find( (int) $request->get_param( 'txn' ) );
		if ( null === $row || (int) $row['user_id'] !== $user_id || 'stripe' !== (string) $row['gateway'] || '' === (string) $row['gateway_txn_id'] ) {
			return new WP_Error( 'ppaccess_receipt_not_found', __( 'Receipt not found.', 'paywallproject' ), array( 'status' => 404 ) );
		}
		$stripe = $this->stripe_gateway();
		$id     = (string) $row['gateway_txn_id'];
		$url    = '';
		if ( str_starts_with( $id, 'in_' ) ) {
			$invoice = $stripe->request( 'GET', 'invoices/' . rawurlencode( $id ), array() );
			$url     = (string) ( $invoice['hosted_invoice_url'] ?? '' );
		} elseif ( str_starts_with( $id, 'pi_' ) ) {
			$intent = $stripe->request( 'GET', 'payment_intents/' . rawurlencode( $id ), array( 'expand[0]' => 'latest_charge' ) );
			$url    = (string) ( $intent['latest_charge']['receipt_url'] ?? '' );
		}
		if ( '' === $url ) {
			return new WP_Error( 'ppaccess_receipt_not_found', __( 'Stripe has no receipt for this payment.', 'paywallproject' ), array( 'status' => 404 ) );
		}
		$response = new WP_REST_Response( null, 302 );
		$response->header( 'Location', esc_url_raw( $url ) );
		return $response;
	}

	/**
	 * Start renewing one of the current user's add-ons again.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error The add-on's new state, or error.
	 */
	public function resume_addon( WP_REST_Request $request ) {
		$user_id = get_current_user_id();
		try {
			$addon = $this->container->get( AddOns::class )->resume( $user_id, (int) $request->get_param( 'addon_id' ), ActorContext::self_service( $user_id, 'resume_addon' ) );
		} catch ( OperationException $e ) {
			return $e->to_wp_error();
		} catch ( Throwable $e ) {
			return $this->subscription_action_error( 'ppaccess_addon_resume_failed', $e, $user_id );
		}
		return new WP_REST_Response(
			array(
				'addon_id' => $addon->id,
				'status'   => $addon->status,
			)
		);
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
			$status = $this->subscription_service()->resume( $user_id, ActorContext::self_service( $user_id, 'resume_subscription' ) );
			if ( filter_var( $request->get_param( 'also_addons' ), FILTER_VALIDATE_BOOLEAN ) ) {
				$this->resume_addons_too( $user_id );
			}
			return new WP_REST_Response( array( 'status' => $status ) );
		} catch ( AuditUnavailableException $e ) {
			return new WP_Error( $e->operation_code(), $e->getMessage(), array( 'status' => $e->status() ) );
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
		$user_id = get_current_user_id();
		$access  = $this->feed()->access_for( $user_id );
		if ( ! $access->allowed() ) {
			return new WP_Error( $access->error_code(), $access->message(), array( 'status' => 403 ) );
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

		$raw_pm = sanitize_text_field( (string) ( $request->get_param( 'payment_method' ) ?? '' ) );
		$opaque = \PaywallProjectAccess\Gateways\AuthorizeNet\AuthorizeNetGateway::parse_opaque_token(
			$raw_pm,
			sanitize_text_field( (string) ( $request->get_param( 'authorizenet_data_descriptor' ) ?? '' ) ),
			sanitize_text_field( (string) ( $request->get_param( 'authorizenet_data_value' ) ?? '' ) )
		);

		$customer_profile_id = $subscriber->customer_id();
		$sub_is_anet         = \PaywallProjectAccess\Gateways\AuthorizeNet\AuthorizeNetGateway::ID === $subscriber->gateway();
		if ( ! $sub_is_anet && str_starts_with( $customer_profile_id, 'cus_' ) && null !== $opaque ) {
			return new WP_Error( 'ppaccess_gateway_mismatch', __( 'Your subscription is managed through Stripe. Please reload the page to update your card.', 'paywallproject' ), array( 'status' => 409 ) );
		}
		if ( $sub_is_anet ) {
			if ( null === $opaque ) {
				return new WP_Error( 'ppaccess_missing_payment_method', __( 'Enter your new card details to update your payment method.', 'paywallproject' ), array( 'status' => 400 ) );
			}
			try {
				/** @var \PaywallProjectAccess\Gateways\AuthorizeNet\AuthorizeNetGateway $anet */
				$anet  = $this->container->get( \PaywallProjectAccess\Gateways\AuthorizeNet\AuthorizeNetGateway::class );
				$user  = get_userdata( $user_id );
				$email = $user ? (string) $user->user_email : '';

				if ( '' !== $customer_profile_id && ctype_digit( $customer_profile_id ) ) {
					$created = $anet->create_customer_payment_profile( $customer_profile_id, $opaque['data_descriptor'], $opaque['data_value'], array(), true );
				} else {
					$created = $anet->create_customer_profile( $email, 'user_' . $user_id, $opaque['data_descriptor'], $opaque['data_value'] );
				}
				\PaywallProjectAccess\Gateways\AuthorizeNet\AuthorizeNetGateway::assert_ok( $created, __( 'Could not save your new card with Authorize.net.', 'paywallproject' ), 402 );

				$customer_profile_id = (string) ( $created['customer_profile_id'] ?? $customer_profile_id );
				$payment_profile_id  = (string) ( $created['payment_profile_id'] ?? '' );
				update_user_meta( $user_id, Subscriber::META_CUSTOMER_ID, $customer_profile_id );
				update_user_meta( $user_id, \PaywallProjectAccess\Gateways\AuthorizeNet\AuthorizeNetGateway::META_PAYMENT_PROFILE_ID, $payment_profile_id );

				$sub_id = $subscriber->subscription_id();
				if ( '' !== $sub_id ) {
					$updated = $anet->update_subscription(
						$sub_id,
						array(
							'customer_profile_id' => $customer_profile_id,
							'payment_profile_id'  => $payment_profile_id,
						)
					);
					\PaywallProjectAccess\Gateways\AuthorizeNet\AuthorizeNetGateway::assert_ok( $updated, __( 'Card saved, but could not update your recurring subscription.', 'paywallproject' ), 502 );
				}

				do_action( 'ppaccess_subscription_update_payment_method', $user_id );

				return new WP_REST_Response(
					array(
						'status'     => 'updated',
						'gateway'    => \PaywallProjectAccess\Gateways\AuthorizeNet\AuthorizeNetGateway::ID,
						'card_label' => $anet->saved_card_label( $customer_profile_id, $payment_profile_id ),
						'message'    => __( 'Payment method updated.', 'paywallproject' ),
					)
				);
			} catch ( Throwable $e ) {
				return $this->subscription_action_error( 'ppaccess_update_payment_failed', $e, $user_id );
			}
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
