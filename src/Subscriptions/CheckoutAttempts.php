<?php
/**
 * Per-IP cap on checkout attempts.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Subscriptions;

use PaywallProjectAccess\Support\RateBucket;
use PaywallProjectAccess\Support\Request;
use WP_Error;

/**
 * Caps how many checkouts one IP address can start per hour.
 *
 * Card testers run stolen cards through a checkout over and over. The
 * CAPTCHA stops most of them before this point, and a reader it turns away
 * can get through by email code; this cap stops the rest from one address,
 * before Stripe is asked. A reader whose card is declined has room to retry
 * many times.
 *
 * @package PaywallProjectAccess\Subscriptions
 */
final class CheckoutAttempts {

	/** RateBucket option prefix; the rest is a hash of the IP. */
	public const PREFIX = 'ppaccess_checkout_try_ip_';

	/** Window, in seconds. */
	public const WINDOW = HOUR_IN_SECONDS;

	/** Attempts per IP per window. */
	public const PER_IP = 30;

	/**
	 * Take one attempt for the caller's IP address.
	 *
	 * @return WP_Error|null An error when this address is out of attempts.
	 */
	public static function take(): ?WP_Error {
		/**
		 * Filters how many checkouts (Pay or Subscribe) one IP address may
		 * start per hour. Many readers can share an address (an office, a
		 * school), so keep it well above what one reader needs.
		 *
		 * @param int $limit Attempts per IP per hour.
		 */
		$limit = (int) apply_filters( 'ppaccess_checkout_attempt_limit', self::PER_IP );
		$ip    = Request::remote_ip();
		$key   = '' !== $ip ? hash_hmac( 'sha256', $ip, wp_salt( 'auth' ) ) : 'unknown';
		RateBucket::sweep( self::PREFIX, time() - DAY_IN_SECONDS );
		if ( RateBucket::take( self::PREFIX . $key, $limit, self::WINDOW ) ) {
			return null;
		}
		return new WP_Error(
			'ppaccess_checkout_throttled',
			__( 'Too many payment attempts from your network. Please try again later.', 'paywallproject' ),
			array(
				'status'      => 429,
				'retry_after' => self::WINDOW,
			)
		);
	}
}
