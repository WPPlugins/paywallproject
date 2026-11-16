<?php
/**
 * OTP email verification service for free registration.
 *
 * Generates, validates, and manages 6-digit one-time codes sent via email,
 * with per-email and per-network throttling and a failed-attempt lockout.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Registration;

use PaywallProjectAccess\Emails\EmailService;
use PaywallProjectAccess\Support\Settings;

/**
 * Email one-time-passcode service used by the free-registration flow.
 *
 * @package PaywallProjectAccess\Registration
 */
final class OtpService {

	/** Transient key prefixes. */
	private const PREFIX_CODE       = 'ppaccess_otp_';
	private const PREFIX_VERIFIED   = 'ppaccess_otp_v_';
	private const PREFIX_ATTEMPTS   = 'ppaccess_otp_a_';
	private const PREFIX_EMAIL_RATE = 'ppaccess_otp_r_';
	private const PREFIX_IP_RATE    = 'ppaccess_otp_ip_';
	private const PREFIX_TOKEN      = 'ppaccess_otp_tok_';

	/** Lifetimes, in seconds. */
	private const CODE_TTL     = 15 * MINUTE_IN_SECONDS;
	private const VERIFIED_TTL = 30 * MINUTE_IN_SECONDS;
	private const THROTTLE_TTL = HOUR_IN_SECONDS;
	private const LOCKOUT_TTL  = 15 * MINUTE_IN_SECONDS;

	/** Throttling thresholds. */
	private const MAX_CODES_PER_EMAIL = 10;
	private const MAX_CODES_PER_IP    = 20;
	private const MAX_VERIFY_TRIES    = 5;

	/**
	 * Constructor.
	 *
	 * @param EmailService $email_service Email service instance.
	 * @param Settings     $settings      Settings instance.
	 */
	public function __construct(
		private readonly EmailService $email_service,
		private readonly Settings $settings
	) {}

	/**
	 * Issue a fresh code for an email and deliver it, subject to throttling.
	 *
	 * @param string $email The email address to send the code to.
	 * @return array{success: bool, message: string}
	 */
	public function request_code( string $email ): array {
		$email = sanitize_email( $email );
		if ( ! is_email( $email ) ) {
			return $this->fail( __( 'Please enter a valid email address.', 'paywallproject' ) );
		}

		$slug          = $this->key_for( $email );
		$email_counter = self::PREFIX_EMAIL_RATE . $slug;
		$ip_counter    = self::PREFIX_IP_RATE . $this->key_for( $this->request_ip() );

		if ( $this->counter( $email_counter ) >= self::MAX_CODES_PER_EMAIL ) {
			return $this->fail( __( 'Too many code requests. Please try again later.', 'paywallproject' ) );
		}
		if ( $this->counter( $ip_counter ) >= self::MAX_CODES_PER_IP ) {
			return $this->fail( __( 'Too many requests from your network. Please try again later.', 'paywallproject' ) );
		}

		$code = $this->new_code();
		set_transient( self::PREFIX_CODE . $slug, $code, self::CODE_TTL );
		$this->increment( $email_counter, self::THROTTLE_TTL );
		$this->increment( $ip_counter, self::THROTTLE_TTL );

		// A new code resets any prior failed-attempt lockout.
		delete_transient( self::PREFIX_ATTEMPTS . $slug );

		$this->deliver( $email, $code );

		return array(
			'success' => true,
			'message' => __( 'We sent a verification code to your email.', 'paywallproject' ),
		);
	}

	/**
	 * Check a submitted code, flagging the email verified on success.
	 *
	 * @param string $email The email address to verify.
	 * @param string $code  The verification code.
	 * @return array{success: bool, message: string}
	 */
	public function verify_code( string $email, string $code ): array {
		$email = sanitize_email( $email );
		$code  = (string) preg_replace( '/\D/', '', $code );

		if ( ! is_email( $email ) || 6 !== strlen( $code ) ) {
			return $this->fail( __( 'Invalid verification code.', 'paywallproject' ) );
		}

		$slug     = $this->key_for( $email );
		$lock_key = self::PREFIX_ATTEMPTS . $slug;

		if ( $this->counter( $lock_key ) >= self::MAX_VERIFY_TRIES ) {
			return $this->fail( __( 'Too many failed attempts. Please request a new code.', 'paywallproject' ) );
		}

		$expected = (string) get_transient( self::PREFIX_CODE . $slug );
		if ( '' === $expected ) {
			return $this->fail( __( 'Your code has expired. Please request a new one.', 'paywallproject' ) );
		}

		if ( ! hash_equals( $expected, $code ) ) {
			$this->increment( $lock_key, self::LOCKOUT_TTL );
			return $this->fail( __( 'Incorrect code. Please try again.', 'paywallproject' ) );
		}

		// Leave the code transient in place so submit() can re-check it; it is
		// cleared by consume_code() once the account is created.
		delete_transient( $lock_key );
		set_transient( self::PREFIX_VERIFIED . $slug, 1, self::VERIFIED_TTL );

		return array(
			'success' => true,
			'message' => __( 'Email verified.', 'paywallproject' ),
		);
	}

	/**
	 * Discard the stored code for an email (after the account is created).
	 *
	 * @param string $email The email address.
	 */
	public function consume_code( string $email ): void {
		$email = sanitize_email( $email );
		delete_transient( self::PREFIX_CODE . $this->key_for( $email ) );
	}

	/**
	 * Whether an email currently carries a valid verification flag.
	 *
	 * @param string $email The email address.
	 * @return bool
	 */
	public function is_verified( string $email ): bool {
		$email = sanitize_email( $email );
		if ( ! is_email( $email ) ) {
			return false;
		}
		return (bool) get_transient( self::PREFIX_VERIFIED . $this->key_for( $email ) );
	}

	/**
	 * Clear the verification flag (after the account is created).
	 *
	 * @param string $email The email address.
	 */
	public function consume_verification( string $email ): void {
		$email = sanitize_email( $email );
		delete_transient( self::PREFIX_VERIFIED . $this->key_for( $email ) );
	}

	/**
	 * Stash a verified email behind a random, single-use token and return it.
	 *
	 * @param string $email The email address.
	 * @return string The generated token.
	 */
	public function generate_submit_token( string $email ): string {
		$email = sanitize_email( $email );
		$token = bin2hex( random_bytes( 16 ) );
		set_transient( self::PREFIX_TOKEN . $token, $email, self::VERIFIED_TTL );
		return $token;
	}

	/**
	 * Resolve and consume a submit token, returning its email (or '' if invalid).
	 *
	 * @param string $token The token to verify.
	 * @return string The email address or empty string on failure.
	 */
	public function verify_submit_token( string $token ): string {
		$token = (string) preg_replace( '/[^a-f0-9]/', '', strtolower( $token ) );
		if ( 32 !== strlen( $token ) ) {
			return '';
		}
		$transient = self::PREFIX_TOKEN . $token;
		$email     = (string) get_transient( $transient );
		if ( '' === $email ) {
			return '';
		}
		delete_transient( $transient );
		return sanitize_email( $email );
	}

	/**
	 * The email a submit token was issued for, without spending the token
	 * ('' if invalid or expired).
	 *
	 * The CAPTCHA gate reads it to let a reader who confirmed an emailed code
	 * through (Captcha::maybe_verify_rest()); the route behind the gate still
	 * spends it where it must (free sign-up, free claim). A checkout can send
	 * it again after a declined card, within the token's 30 minutes.
	 *
	 * @param string $token The token.
	 * @return string The email address or empty string.
	 */
	public static function submit_token_email( string $token ): string {
		$token = (string) preg_replace( '/[^a-f0-9]/', '', strtolower( $token ) );
		if ( 32 !== strlen( $token ) ) {
			return '';
		}
		return sanitize_email( (string) get_transient( self::PREFIX_TOKEN . $token ) );
	}

	/**
	 * Build a uniform failure response.
	 *
	 * @param string $message User-facing message.
	 * @return array{success: bool, message: string}
	 */
	private function fail( string $message ): array {
		return array(
			'success' => false,
			'message' => $message,
		);
	}

	/**
	 * Read a throttle/attempt counter.
	 *
	 * @param string $key Transient key.
	 * @return int
	 */
	private function counter( string $key ): int {
		return (int) get_transient( $key );
	}

	/**
	 * Bump a throttle/attempt counter, (re)setting its window.
	 *
	 * @param string $key    Transient key.
	 * @param int    $window Time-to-live in seconds.
	 */
	private function increment( string $key, int $window ): void {
		set_transient( $key, $this->counter( $key ) + 1, $window );
	}

	/**
	 * Produce a stable, opaque key segment for an email or IP.
	 *
	 * @param string $value Email address or IP.
	 * @return string 32-char hex slug.
	 */
	private function key_for( string $value ): string {
		return substr( hash( 'sha256', strtolower( trim( $value ) ) ), 0, 32 );
	}

	/**
	 * Generate a zero-padded 6-digit numeric code using a CSPRNG.
	 *
	 * @return string
	 */
	private function new_code(): string {
		return sprintf( '%06d', random_int( 0, 999999 ) );
	}

	/**
	 * Send the OTP email through the email service.
	 *
	 * @param string $email Recipient email.
	 * @param string $code  The OTP code.
	 */
	private function deliver( string $email, string $code ): void {
		$this->email_service->send(
			'otp_code',
			$email,
			array(
				'otp_code'  => $code,
				'site_name' => (string) get_bloginfo( 'name' ),
			)
		);
	}

	/**
	 * Best-effort client IP, preferring proxy headers, validating each candidate.
	 *
	 * @return string A valid IP, or '0.0.0.0' when none can be determined.
	 */
	private function request_ip(): string {
		$sources = array( 'HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'REMOTE_ADDR' );
		foreach ( $sources as $source ) {
			$raw = \PaywallProjectAccess\Support\Request::server( $source );
			if ( '' === $raw ) {
				continue;
			}
			// A forwarded header may carry a comma-separated chain; accept the
			// first entry that is a syntactically valid address.
			foreach ( explode( ',', $raw ) as $entry ) {
				$entry = trim( $entry );
				if ( false !== filter_var( $entry, FILTER_VALIDATE_IP ) ) {
					return $entry;
				}
			}
		}
		return '0.0.0.0';
	}
}
