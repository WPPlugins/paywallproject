<?php
/**
 * Free registration REST endpoint.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Rest\Routes;

use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Emails\EmailService;
use PaywallProjectAccess\Insights\AnalyticsEvents;
use PaywallProjectAccess\Registration\Captcha;
use PaywallProjectAccess\Registration\EmailDomainPolicy;
use PaywallProjectAccess\Registration\OtpService;
use PaywallProjectAccess\Rest\RestController;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Subscriptions\SubscriptionService;
use PaywallProjectAccess\Support\RateBucket;
use PaywallProjectAccess\Support\Request;
use PaywallProjectAccess\Support\Settings;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Free registration REST endpoint.
 *
 * @package PaywallProjectAccess
 */
final class FreeRegistrationController extends RestController {

	/** Option name prefix of the per-IP email-check buckets. */
	public const CHECK_BUCKET_PREFIX = 'ppaccess_free_check_ip_';

	/** Window the email checks are counted in. */
	public const CHECK_WINDOW = 15 * MINUTE_IN_SECONDS;

	/** Email checks one IP address may make per window. */
	public const CHECK_PER_IP = 30;

	/** Option name prefix of the per-IP buckets for checks whose CAPTCHA failed. */
	public const UNVERIFIED_BUCKET_PREFIX = 'ppaccess_free_check_uv_ip_';

	/** Window the checks whose CAPTCHA failed are counted in. */
	public const UNVERIFIED_WINDOW = HOUR_IN_SECONDS;

	/**
	 * Checks whose CAPTCHA failed that one IP address may make per window.
	 * A real reader needs one; a script that cannot pass the CAPTCHA gets
	 * too few to be worth running.
	 */
	public const UNVERIFIED_PER_IP = 5;

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		// The free-registration routes are intentionally public: they are the
		// sign-up flow for visitors who have no account yet. Each step is gated by
		// proof of inbox ownership rather than by login — see the notes per route.
		register_rest_route(
			$this->namespace,
			'/public/free-registration/check-email',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'check_email' ),
				// Public on purpose: a visitor with no account must be able to ask
				// which step comes next. An existing reader goes straight to
				// sign-in instead of being emailed a code for an account they
				// already have. Checkout's own email step answers the same question
				// (/public/check-account-email), so this reveals nothing new, and
				// it is harder to use for probing than that route:
				// - the page's REST nonce is required (check_public_nonce), so
				// another site cannot call it from a visitor's browser;
				// - the site's CAPTCHA, when one is set, is checked
				// (Captcha::protected_routes()); a check that fails it is still
				// answered, but only 5 times per IP per hour (check_email()),
				// so an existing reader whose CAPTCHA fails is not sent a code;
				// - lookups are capped per IP address (take_check_slot());
				// - the reply is only exists: true/false.
				'permission_callback' => array( $this, 'check_public_nonce' ),
				'args'                => array(
					'email' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_email',
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/public/free-registration/request-otp',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'request_otp' ),
				// Public: emails a code to the address given. Throttled per email
				// and per IP in OtpService::request_code().
				'permission_callback' => '__return_true',
				'args'                => array(
					'email' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_email',
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/public/free-registration/verify-otp',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'verify_otp' ),
				// Public: checks a code. Brute force is capped by a lockout after
				// 5 wrong codes per issued code (OtpService::verify_code()) plus the
				// per-email / per-IP limit on issuing codes.
				'permission_callback' => '__return_true',
				'args'                => array(
					'email' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_email',
					),
					'code'  => array(
						'required' => true,
						'type'     => 'string',
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/public/free-registration/submit',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'submit' ),
				// Public: creates the account, but only for a browser holding the
				// single-use otp_token that verify-otp returned for this email.
				'permission_callback' => '__return_true',
				'args'                => array(
					'email'     => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_email',
					),
					'otp_token' => array(
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'otp_code'  => array(
						'required'          => false,
						'sanitize_callback' => 'sanitize_text_field',
					),
					'level'     => array(
						'required' => false,
						'type'     => 'string',
					),
				),
			)
		);
	}

	/**
	 * Tell the free-registration form whether an email already has an account,
	 * so an existing reader is asked to sign in instead of being sent a code.
	 *
	 * A blocked email domain is not refused here: an account that already
	 * exists may always sign in, and a new address on a blocked domain is
	 * refused by request_otp() as before.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error Response.
	 */
	public function check_email( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$email = sanitize_email( (string) $request->get_param( 'email' ) );
		if ( ! is_email( $email ) ) {
			return new WP_Error( 'ppaccess_invalid_email', __( 'Please enter a valid email.', 'paywallproject' ), array( 'status' => 400 ) );
		}

		// A check whose CAPTCHA failed (a blocker, a low score, the provider
		// unreachable) is still answered, from a much smaller allowance.
		// Refusing it sent existing readers down the new-account path.
		if ( ! self::take_check_slot( Captcha::is_unverified( $request ) ) ) {
			return new WP_Error(
				'ppaccess_email_check_throttled',
				__( 'Too many requests. Please try again later.', 'paywallproject' ),
				array(
					'status'      => 429,
					'retry_after' => self::CHECK_WINDOW,
				)
			);
		}

		return new WP_REST_Response( array( 'exists' => false !== get_user_by( 'email', $email ) ), 200 );
	}

	/**
	 * Take one email-check slot for the caller's IP address.
	 *
	 * @param bool $unverified Whether the request's CAPTCHA failed.
	 * @return bool False when this IP has used up its lookups for the window.
	 */
	private static function take_check_slot( bool $unverified = false ): bool {
		$ip  = Request::remote_ip();
		$key = '' !== $ip ? hash_hmac( 'sha256', $ip, wp_salt( 'auth' ) ) : 'unknown';

		if ( $unverified ) {
			/**
			 * Filters how many free-registration email checks whose CAPTCHA
			 * failed one IP address may make per hour. Each reader needs one.
			 *
			 * @param int $limit Checks per IP per hour.
			 */
			$limit = (int) apply_filters( 'ppaccess_free_registration_unverified_check_limit', self::UNVERIFIED_PER_IP );
			RateBucket::sweep( self::UNVERIFIED_BUCKET_PREFIX, time() - DAY_IN_SECONDS );
			return RateBucket::take( self::UNVERIFIED_BUCKET_PREFIX . $key, $limit, self::UNVERIFIED_WINDOW );
		}

		/**
		 * Filters how many free-registration email checks one IP address may
		 * make per 15 minutes. Many readers can share one address (an office,
		 * a school), so keep it well above what one reader needs.
		 *
		 * @param int $limit Checks per IP per window.
		 */
		$limit = (int) apply_filters( 'ppaccess_free_registration_check_limit', self::CHECK_PER_IP );
		RateBucket::sweep( self::CHECK_BUCKET_PREFIX, time() - DAY_IN_SECONDS );
		return RateBucket::take( self::CHECK_BUCKET_PREFIX . $key, $limit, self::CHECK_WINDOW );
	}

	/**
	 * Request OTP.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error Response.
	 */
	public function request_otp( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$email = sanitize_email( (string) $request->get_param( 'email' ) );
		if ( ! is_email( $email ) ) {
			return new WP_Error( 'ppaccess_invalid_email', __( 'Please enter a valid email.', 'paywallproject' ), array( 'status' => 400 ) );
		}

		if ( EmailDomainPolicy::is_blocked( $this->container->get( Settings::class ), $email ) ) {
			return $this->blocked_domain_error();
		}

		$otp    = $this->otp_service();
		$result = $otp->request_code( $email );

		if ( ! $result['success'] ) {
			return new WP_Error( 'ppaccess_otp_rate_limited', $result['message'], array( 'status' => 429 ) );
		}

		return new WP_REST_Response(
			array(
				'sent'    => true,
				'message' => $result['message'],
			),
			200
		);
	}

	/**
	 * Verify OTP.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error Response.
	 */
	public function verify_otp( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$email = sanitize_email( (string) $request->get_param( 'email' ) );
		$code  = preg_replace( '/\D/', '', (string) $request->get_param( 'code' ) );

		$otp    = $this->otp_service();
		$result = $otp->verify_code( $email, (string) $code );

		if ( ! $result['success'] ) {
			return new WP_Error( 'ppaccess_otp_invalid', $result['message'], array( 'status' => 400 ) );
		}

		$token = $otp->generate_submit_token( $email );
		return new WP_REST_Response(
			array(
				'verified'  => true,
				'otp_token' => $token,
			),
			200
		);
	}

	/**
	 * Standard error for an email domain blocked from free registration.
	 *
	 * @return WP_Error
	 */
	private function blocked_domain_error(): WP_Error {
		return new WP_Error(
			'ppaccess_email_domain_blocked',
			__( 'This email address can’t be used for free registration. Please use a different email, or subscribe to a paid plan.', 'paywallproject' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * Get OTP service.
	 *
	 * @return OtpService OTP service.
	 */
	private function otp_service(): OtpService {
		/** @var EmailService $email_service */
		$email_service = $this->container->get( EmailService::class );
		/** @var Settings $settings */
		$settings = $this->container->get( Settings::class );
		return new OtpService( $email_service, $settings );
	}

	/**
	 * Submit registration.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error Response.
	 */
	public function submit( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$email = sanitize_email( (string) $request->get_param( 'email' ) );
		if ( ! is_email( $email ) ) {
			return new WP_Error( 'ppaccess_invalid_email', __( 'Please enter a valid email.', 'paywallproject' ), array( 'status' => 400 ) );
		}

		// Defense in depth: re-check the domain blocklist at account creation in
		// case the list changed after the OTP was requested, or the OTP step was
		// bypassed.
		if ( EmailDomainPolicy::is_blocked( $this->container->get( Settings::class ), $email ) ) {
			return $this->blocked_domain_error();
		}

		// Gate account creation: the email must have been verified via OTP, AND
		// the request must carry the single-use token verify-otp handed to the
		// browser that entered the code. The token binds the verification to
		// that browser, so nobody else can submit (and be logged in) for an
		// address someone else just verified.
		$otp         = $this->otp_service();
		$token_email = $otp->verify_submit_token( (string) $request->get_param( 'otp_token' ) );
		if ( ! $otp->is_verified( $email ) || '' === $token_email || strtolower( $token_email ) !== strtolower( $email ) ) {
			return new WP_Error( 'ppaccess_otp_required', __( 'Please verify your email before continuing.', 'paywallproject' ), array( 'status' => 403 ) );
		}

		$user = get_user_by( 'email', $email );
		if ( $user ) {
			// Existing account — do NOT auto-login. Ask them to authenticate.
			return new WP_REST_Response( array( 'user_exists' => true ), 200 );
		}

		$user_id = wp_create_user( $email, wp_generate_password( 16, true ), $email );
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}
		$user = get_user_by( 'id', $user_id );

		// Look up and assign a free level: prefer explicit param, fall back to admin setting.
		$level_slug = sanitize_key( (string) $request->get_param( 'level' ) );
		if ( '' === $level_slug ) {
			/** @var Settings $settings */
			$settings   = $this->container->get( Settings::class );
			$level_slug = sanitize_key( (string) $settings->get( 'paywall_free_registration_level', '' ) );
		}
		$level = null;
		if ( '' !== $level_slug ) {
			/** @var LevelRepository $levels */
			$levels = $this->container->get( LevelRepository::class );
			$level  = $levels->find_by_slug( $level_slug );
		}

		if ( $level && $level->is_free() ) {
			// Compute expiry from level interval; 0 interval_count = no expiry.
			$expires = null;
			if ( (int) $level->interval_count > 0 ) {
				$ts      = strtotime( '+' . max( 1, (int) $level->interval_count ) . ' ' . $level->interval );
				$expires = $ts ? (int) $ts : null;
			}
			/** @var SubscriptionService $service */
			$service = $this->container->get( SubscriptionService::class );
			$service->activate( $user->ID, $level->id, $expires, null, null );
			update_user_meta( $user->ID, '_ppaccess_payment_type', 'free' );
		} else {
			// No level: just mark active so the subscriber appears in the list.
			update_user_meta( $user->ID, Subscriber::META_STATUS, Subscriber::STATUS_ACTIVE );
		}

		// Consume OTP code and verified flag so neither can be reused.
		$otp->consume_code( $email );
		$otp->consume_verification( $email );

		// Log the new user in immediately: they just proved they own this inbox.
		self::log_in_user( (int) $user->ID );

		// Migrate any IP-tracked views to the new user account so registering
		// doesn't reset their meter quota (prevents incognito-then-register abuse).
		/** @var \PaywallProjectAccess\Restrictions\IpBlocker $ip_blocker */
		$ip_blocker = $this->container->get( \PaywallProjectAccess\Restrictions\IpBlocker::class );
		$ip_blocker->migrate_ip_views_to_user( $user->ID );

		// Set a long-lived cookie so that if the user later logs out, the
		// resolve endpoint can detect this browser already registered and
		// block anonymous meter access (requires login to read content).
		setcookie( 'ppaccess_registered', '1', time() + YEAR_IN_SECONDS, '/', '', is_ssl(), true );

		// Grant a one-time free-view pass so the user can read the article
		// they just registered to access. The resolve endpoint checks this
		// transient before blocking, then deletes it so it only works once.
		set_transient( 'ppaccess_free_view_' . $user->ID, 1, 5 * MINUTE_IN_SECONDS );

		// Record a free_conversion event attributed to the source post so Insights Top content is populated.
		$source_post_id = absint( $request->get_param( 'source_post_id' ) );
		if ( 0 === $source_post_id && '' !== \PaywallProjectAccess\Support\Request::cookie( 'ppaccess_nag_loc' ) ) {
			$source_post_id = absint( \PaywallProjectAccess\Support\Request::cookie( 'ppaccess_nag_loc' ) );
		}
		if ( $source_post_id > 0 ) {
			/** @var AnalyticsEvents $analytics */
			$analytics = $this->container->get( AnalyticsEvents::class );
			$analytics->free_conversion( $user->ID, $level ? $level->id : 0, $source_post_id );
		}

		do_action(
			'ppaccess_subscriber_created',
			$user->ID,
			array(
				'source'   => 'free_registration',
				'level_id' => $level ? $level->id : 0,
			)
		);
		do_action( 'ppaccess_free_registration_submit', $user->ID, $email, $request->get_params() );

		// Determine redirect: prefer nag_loc cookie (paywalled article), then
		// the admin-configured registration_redirect setting, then the page the
		// form was submitted from.
		$redirect = $this->resolve_redirect( $user->ID, $request );

		return new WP_REST_Response(
			array(
				'submitted' => true,
				'user_id'   => $user->ID,
				'redirect'  => $redirect,
			),
			200
		);
	}

	/**
	 * Resolve redirect URL.
	 *
	 * @param int             $user_id User ID.
	 * @param WP_REST_Request $request Request.
	 * @return string Redirect URL.
	 */
	private function resolve_redirect( int $user_id, WP_REST_Request $request ): string {
		// 1. nag_loc cookie — the exact article behind the paywall.
		if ( '' !== \PaywallProjectAccess\Support\Request::cookie( 'ppaccess_nag_loc' ) ) {
			$post_id   = absint( \PaywallProjectAccess\Support\Request::cookie( 'ppaccess_nag_loc' ) );
			$permalink = $post_id > 0 ? (string) get_permalink( $post_id ) : '';
			if ( '' !== $permalink ) {
				return $permalink;
			}
		}

		// 2. Admin-configured registration redirect.
		/** @var \PaywallProjectAccess\Support\Settings $settings */
		$settings = $this->container->get( \PaywallProjectAccess\Support\Settings::class );
		$override = (string) $settings->get( 'registration_redirect', '' );
		if ( '' !== $override ) {
			return wp_validate_redirect( esc_url_raw( $override ), home_url( '/' ) );
		}

		// 3. Referring page the form was on.
		$referer = (string) wp_get_referer();
		if ( '' !== $referer ) {
			return wp_validate_redirect( esc_url_raw( $referer ), home_url( '/' ) );
		}

		return home_url( '/' );
	}
}
