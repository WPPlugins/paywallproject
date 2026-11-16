<?php
/**
 * Captcha (reCAPTCHA v2/v3 + Cloudflare Turnstile).
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Registration;

use PaywallProjectAccess\Support\Settings;

/**
 * Captcha verification handler.
 *
 * Handles reCAPTCHA v2/v3 and Cloudflare Turnstile integration
 * for form protection.
 *
 * @package PaywallProjectAccess\Registration
 */
final class Captcha {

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
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'ppaccess_captcha_fields', array( $this, 'render_widget' ), 10, 2 );
		add_filter( 'rest_pre_dispatch', array( $this, 'maybe_verify_rest' ), 10, 3 );
	}

	/**
	 * Get the configured CAPTCHA provider.
	 *
	 * @return string The provider key.
	 */
	public function provider(): string {
		return (string) $this->settings->get( 'captcha_provider', 'none' );
	}

	/**
	 * Get the site key.
	 *
	 * @return string The site key.
	 */
	public function site_key(): string {
		return (string) $this->settings->get( 'captcha_site_key', '' );
	}

	/**
	 * Get the secret key.
	 *
	 * @return string The secret key.
	 */
	public function secret(): string {
		return (string) $this->settings->get( 'captcha_secret_key', '' );
	}

	/**
	 * Enqueue CAPTCHA scripts.
	 */
	public function enqueue(): void {
		$key      = $this->site_key();
		$provider = $this->provider();
		if ( '' === $key || 'none' === $provider ) {
			return;
		}

		switch ( $provider ) {
			case 'recaptcha_v2':
				// phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion, PluginCheck.CodeAnalysis.EnqueuedResourceOffloading.OffloadedContent -- Google requires its captcha API to load from its own servers; opt-in via the captcha setting and listed under External services in readme.txt.
				wp_enqueue_script( 'google-recaptcha-v2', 'https://www.google.com/recaptcha/api.js', array(), null, true );
				break;
			case 'recaptcha_v3':
				// Load with explicit render and onload callback to ensure API is ready.
				$script_url = 'https://www.google.com/recaptcha/api.js?render=' . esc_attr( $key ) . '&onload=ppaccessRecaptchaReady';
				// phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion, PluginCheck.CodeAnalysis.EnqueuedResourceOffloading.OffloadedContent -- Google requires its captcha API to load from its own servers; opt-in via the captcha setting and listed under External services in readme.txt.
				wp_enqueue_script( 'google-recaptcha-v3', $script_url, array(), null, true );
				// Add inline script to set up the ready callback.
				wp_add_inline_script( 'google-recaptcha-v3', 'window.ppaccessRecaptchaReady = function() { window.ppaccessRecaptchaLoaded = true; console.log("PaywallProject: reCAPTCHA v3 API ready"); };', 'before' );
				break;
			case 'turnstile':
				// phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion, PluginCheck.CodeAnalysis.EnqueuedResourceOffloading.OffloadedContent -- Cloudflare requires its captcha API to load from its own servers; opt-in via the captcha setting and listed under External services in readme.txt.
				wp_enqueue_script( 'cloudflare-turnstile', 'https://challenges.cloudflare.com/turnstile/v0/api.js', array(), null, true );
				break;
		}

		/**
		 * Allow a site-specific integration to enqueue additional captcha scripts or overrides.
		 *
		 * @param string $provider CAPTCHA provider key.
		 * @param string $key      Public site key.
		 */
		do_action( 'ppaccess_captcha_enqueue', $provider, $key );
	}

	/**
	 * Render the CAPTCHA widget.
	 *
	 * The paywall card passes $with_legal false: it keeps the form clean, with
	 * no reCAPTCHA notice between the email field and the button.
	 *
	 * @param string $context    The context for rendering (default empty).
	 * @param bool   $with_legal Whether to print the reCAPTCHA notice here.
	 */
	public function render_widget( string $context = '', bool $with_legal = true ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Required by WP callback signature.
		$key = $this->site_key();
		if ( '' === $key ) {
			return;
		}
		switch ( $this->provider() ) {
			case 'recaptcha_v2':
				printf( '<div class="g-recaptcha" data-sitekey="%s"></div>', esc_attr( $key ) );
				if ( $with_legal ) {
					$this->render_recaptcha_legal();
				}
				break;
			case 'recaptcha_v3':
				printf( '<input type="hidden" name="captcha_token" data-recaptcha-key="%s">', esc_attr( $key ) );
				if ( $with_legal ) {
					$this->render_recaptcha_legal();
				}
				break;
			case 'turnstile':
				// Shown only when Cloudflare needs the reader to do something,
				// and then as wide as the form it sits in.
				printf( '<div class="cf-turnstile" data-sitekey="%s" data-appearance="interaction-only" data-error-callback="ppaccessTurnstileError"></div>', esc_attr( $key ) );
				break;
		}
	}

	/**
	 * Render the reCAPTCHA legal notice.
	 */
	private function render_recaptcha_legal(): void {
		printf(
			'<p class="ppaccess-recaptcha-legal">%s</p>',
			wp_kses(
				sprintf(
					/* translators: 1: Privacy Policy URL, 2: Terms of Service URL */
					__( 'This site is protected by reCAPTCHA and the Google <a href="%1$s" target="_blank" rel="noopener noreferrer">Privacy Policy</a> and <a href="%2$s" target="_blank" rel="noopener noreferrer">Terms of Service</a> apply.', 'paywallproject' ),
					'https://policies.google.com/privacy',
					'https://policies.google.com/terms'
				),
				array(
					'a' => array(
						'href'   => array(),
						'target' => array(),
						'rel'    => array(),
					),
				)
			)
		);
	}

	/**
	 * Verify CAPTCHA on REST API requests.
	 *
	 * @param mixed  $result  The result to return.
	 * @param object $server  The server object.
	 * @param object $request The request object.
	 * @return mixed|\WP_Error The result or error.
	 */
	public function maybe_verify_rest( $result, $server, $request ) {
		if ( 'none' === $this->provider() ) {
			return $result;
		}
		$route = is_object( $request ) && method_exists( $request, 'get_route' ) ? (string) $request->get_route() : '';
		if ( ! in_array( $route, $this->protected_routes(), true ) ) {
			return $result;
		}

		/**
		* Allow a trusted server-side integration (e.g. a companion-app REST
		* bridge making an internal rest_do_request() loopback, which still
		* passes through this same rest_pre_dispatch filter) to skip CAPTCHA
		* verification for one specific request. Default false — public/browser
		* traffic is unaffected unless something explicitly opts a request out.
		*
		* @param bool             $bypass  Whether to skip CAPTCHA verification.
		* @param \WP_REST_Request $request The request being dispatched.
		*/
		if ( apply_filters( 'ppaccess_captcha_bypass', false, $request ) ) {
			return $result;
		}

		// A reader who confirmed a code emailed to this address has proved
		// more than a CAPTCHA can: the code stands in for it. That is how the
		// paywall's free sign-up finishes (its code step carries no CAPTCHA),
		// and how a reader the CAPTCHA turned away gets through (below).
		if ( self::confirmed_by_email_code( $route, $request ) ) {
			return $result;
		}

		$token   = $this->token_from_request( $request );
		$message = '';
		if ( '' === $token ) {
			$message = __( 'We couldn’t run our security check. If you use an ad or privacy blocker, allow this site and try again.', 'paywallproject' );
		} elseif ( ! $this->verify_token( $token ) ) {
			$message = __( 'We couldn’t confirm this request came from a person. Please try again, or contact us if it keeps happening.', 'paywallproject' );
		}
		if ( '' === $message ) {
			return $result;
		}

		// A route that still answers without a passed check: the request goes
		// on, marked, and the route answers it from a smaller allowance.
		if ( in_array( $route, self::lenient_routes(), true ) && is_object( $request ) ) {
			self::unverified_requests()[ $request ] = true;
			return $result;
		}

		// Everywhere else the reader is offered a way through: the browser
		// emails them a code (/public/captcha-code), and the request sent
		// again with the confirmed code's token passes the check above. The
		// message is for a browser running older script that cannot.
		return new \WP_Error(
			'ppaccess_captcha_failed',
			$message,
			array(
				'status'   => 400,
				'fallback' => 'email_code',
			)
		);
	}

	/**
	 * Whether a request carries the token of a code confirmed for its email
	 * (verify-otp hands it to the browser that typed the code).
	 *
	 * @param string $route   The REST route.
	 * @param object $request The REST request.
	 * @return bool
	 */
	private static function confirmed_by_email_code( string $route, object $request ): bool {
		if ( in_array( $route, self::lenient_routes(), true ) || ! method_exists( $request, 'get_param' ) ) {
			return false;
		}
		$token_email = OtpService::submit_token_email( (string) $request->get_param( 'otp_token' ) );
		$email       = self::request_email( $request );
		return '' !== $token_email && '' !== $email && strtolower( $token_email ) === strtolower( $email );
	}

	/**
	 * The email a protected request is for: the one it sends, or the signed-in
	 * reader's when it sends none (a signed-in checkout).
	 *
	 * @param object $request The REST request.
	 * @return string Sanitized email, or ''.
	 */
	public static function request_email( object $request ): string {
		$email = '';
		if ( method_exists( $request, 'get_param' ) ) {
			// The gift checkout names its buyer purchaser_email.
			$email = sanitize_email( (string) ( $request->get_param( 'email' ) ?? '' ) );
			if ( '' === $email ) {
				$email = sanitize_email( (string) ( $request->get_param( 'purchaser_email' ) ?? '' ) );
			}
		}
		if ( '' === $email && is_user_logged_in() ) {
			$email = sanitize_email( (string) wp_get_current_user()->user_email );
		}
		return is_email( $email ) ? $email : '';
	}

	/**
	 * Whether this request reached a lenient route without passing the
	 * CAPTCHA. Kept on the request object, not in its params, so a caller
	 * cannot claim to have passed.
	 *
	 * @param object $request The REST request.
	 * @return bool
	 */
	public static function is_unverified( object $request ): bool {
		return isset( self::unverified_requests()[ $request ] );
	}

	/**
	 * Routes that answer a request whose CAPTCHA failed instead of refusing
	 * it, and limit those requests more tightly themselves.
	 *
	 * The free-registration email check is one: refusing it sent an
	 * existing reader whose CAPTCHA failed (a blocker, a low score) down the
	 * new-account path and emailed them a code. It now answers them from a
	 * small per-IP allowance (FreeRegistrationController::check_email()).
	 *
	 * @return array<int,string>
	 */
	public static function lenient_routes(): array {
		return array( '/ppaccess/v1/public/free-registration/check-email' );
	}

	/**
	 * Requests marked unverified, held only for as long as the request lives.
	 *
	 * @return \WeakMap<object,bool>
	 */
	private static function unverified_requests(): \WeakMap {
		static $map = null;
		if ( null === $map ) {
			$map = new \WeakMap();
		}
		return $map;
	}

	/**
	 * Get protected routes that require CAPTCHA.
	 *
	 * @return array Protected route paths.
	 */
	private function protected_routes(): array {
		return array(
			'/ppaccess/v1/public/register',
			'/ppaccess/v1/public/claim-free',
			'/ppaccess/v1/public/subscribe',
			'/ppaccess/v1/public/create-subscription-intent',
			'/ppaccess/v1/public/free-registration/submit',
			// Charges a card: without the CAPTCHA a bot could test stolen cards
			// by buying gifts.
			'/ppaccess/v1/public/gifts/checkout-intent',
			// Says whether an email has an account; the CAPTCHA makes probing costly.
			'/ppaccess/v1/public/free-registration/check-email',
		);
	}

	/**
	 * Extract the CAPTCHA token from a request.
	 *
	 * @param object $request The request object.
	 * @return string The token or empty string.
	 */
	private function token_from_request( $request ): string {
		foreach ( array( 'captcha_token', 'g-recaptcha-response', 'cf-turnstile-response' ) as $key ) {
			$value = is_object( $request ) && method_exists( $request, 'get_param' ) ? (string) $request->get_param( $key ) : '';
			if ( '' !== $value ) {
				return $value;
			}
		}
		return '';
	}

	/**
	 * Verify a CAPTCHA token with the provider.
	 *
	 * @param string $token The token to verify.
	 * @return bool True if valid, false otherwise.
	 */
	private function verify_token( string $token ): bool {
		$secret = $this->secret();
		if ( '' === $secret ) {
			return true;
		}
		$endpoint = 'turnstile' === $this->provider()
			? 'https://challenges.cloudflare.com/turnstile/v0/siteverify'
			: 'https://www.google.com/recaptcha/api/siteverify';
		$response = wp_remote_post(
			$endpoint,
			array(
				'timeout' => 8,
				'body'    => array(
					'secret'   => $secret,
					'response' => $token,
					'remoteip' => \PaywallProjectAccess\Support\Request::remote_ip(),
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			return false;
		}
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $body ) || empty( $body['success'] ) ) {
			return false;
		}
		if ( 'recaptcha_v3' !== $this->provider() ) {
			return true;
		}

		$threshold = max( 0.0, min( 1.0, (float) $this->settings->get( 'captcha_score_threshold', 0.4 ) ) );
		$score     = isset( $body['score'] ) ? (float) $body['score'] : 0;
		return $score >= $threshold;
	}
}
