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
		add_action( 'ppaccess_captcha_fields', array( $this, 'render_widget' ) );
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
	 * @param string $context The context for rendering (default empty).
	 */
	public function render_widget( string $context = '' ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Required by WP callback signature.
		$key = $this->site_key();
		if ( '' === $key ) {
			return;
		}
		switch ( $this->provider() ) {
			case 'recaptcha_v2':
				printf( '<div class="g-recaptcha" data-sitekey="%s"></div>', esc_attr( $key ) );
				$this->render_recaptcha_legal();
				break;
			case 'recaptcha_v3':
				printf( '<input type="hidden" name="captcha_token" data-recaptcha-key="%s">', esc_attr( $key ) );
				$this->render_recaptcha_legal();
				break;
			case 'turnstile':
				printf( '<div class="cf-turnstile" data-sitekey="%s"></div>', esc_attr( $key ) );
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

		$token = $this->token_from_request( $request );
		if ( '' === $token ) {
			return new \WP_Error( 'ppaccess_captcha_failed', __( 'Captcha token is missing. Please try again.', 'paywallproject' ), array( 'status' => 400 ) );
		}
		if ( ! $this->verify_token( $token ) ) {
			return new \WP_Error( 'ppaccess_captcha_failed', __( 'Captcha verification failed. Please try again or contact support if the issue persists.', 'paywallproject' ), array( 'status' => 400 ) );
		}
		return $result;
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
