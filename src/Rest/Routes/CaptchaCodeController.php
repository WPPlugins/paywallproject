<?php
/**
 * Email-code way past a failed CAPTCHA.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Rest\Routes;

use PaywallProjectAccess\Emails\EmailService;
use PaywallProjectAccess\Registration\Captcha;
use PaywallProjectAccess\Registration\DisposableDomains;
use PaywallProjectAccess\Registration\EmailDomainPolicy;
use PaywallProjectAccess\Registration\OtpService;
use PaywallProjectAccess\Rest\RestController;
use PaywallProjectAccess\Support\Settings;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Emails a 6-digit code to a reader the CAPTCHA turned away.
 *
 * When a protected form (register, free claim, checkout) fails the CAPTCHA,
 * the refusal carries `fallback: email_code` (Captcha::maybe_verify_rest()).
 * The browser then asks this route to email the reader a code, confirms it
 * with /public/free-registration/verify-otp, and sends the form again with
 * the token that returns. The CAPTCHA gate lets that token through for the
 * same email, so a real reader is never stuck, while a bot still needs a
 * working inbox for every address it tries.
 *
 * @package PaywallProjectAccess\Rest\Routes
 */
final class CaptchaCodeController extends RestController {

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/public/captcha-code',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'send' ),
				// Guests may ask: they are the readers the CAPTCHA turned away.
				// A signed-in reader must send a valid nonce, and the code then
				// goes to their own address. Codes are capped per email and per
				// IP (OtpService::request_code()), and throwaway inboxes are
				// refused, so this cannot flood an inbox or the site's mail.
				'permission_callback' => array( $this, 'check_guest_or_nonce' ),
				'args'                => array(
					'email' => array(
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_email',
					),
				),
			)
		);
	}

	/**
	 * Email a code to the request's address.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function send( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$email = Captcha::request_email( $request );
		if ( '' === $email ) {
			return new WP_Error( 'ppaccess_invalid_email', __( 'Please enter a valid email.', 'paywallproject' ), array( 'status' => 400 ) );
		}

		/** @var Settings $settings */
		$settings = $this->container->get( Settings::class );
		if ( DisposableDomains::is_disposable( $email ) || EmailDomainPolicy::is_blocked( $settings, $email ) ) {
			return new WP_Error(
				'ppaccess_email_disposable',
				__( 'We can’t send a code to this email address. Please use a different one.', 'paywallproject' ),
				array( 'status' => 403 )
			);
		}

		/** @var EmailService $email_service */
		$email_service = $this->container->get( EmailService::class );
		$result        = ( new OtpService( $email_service, $settings ) )->request_code( $email );
		if ( ! $result['success'] ) {
			return new WP_Error( 'ppaccess_otp_rate_limited', $result['message'], array( 'status' => 429 ) );
		}

		return new WP_REST_Response(
			array(
				'sent'  => true,
				'email' => $email,
			),
			200
		);
	}
}
