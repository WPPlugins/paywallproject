<?php
/**
 * Failed password attempts per account and per IP address.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Support;

use WP_Error;

/**
 * Caps failed passwords on the plugin's own sign-in endpoints. Once an
 * account or an IP address reaches its cap, every attempt is refused
 * without checking the password until the window closes, so the cap
 * cannot be used to test passwords. The reply never says which cap holds.
 */
final class LoginThrottle {

	/** Option name prefix of the failure buckets. */
	public const BUCKET_PREFIX = 'ppaccess_login_fail_';

	/** Window the failures are counted in. */
	public const WINDOW = 15 * MINUTE_IN_SECONDS;

	/** Failures one account may take per window. */
	public const PER_ACCOUNT = 5;

	/**
	 * Failures one IP address may cause per window, across accounts. Higher
	 * than the account cap, because many readers can share one address.
	 */
	public const PER_IP = 20;

	/**
	 * Whether attempts for this identifier, or from this IP, are refused now.
	 *
	 * @param string $identifier Email address or username typed.
	 * @return bool
	 */
	public static function is_locked( string $identifier ): bool {
		$limits = self::limits();
		foreach ( self::buckets( $identifier ) as $kind => $name ) {
			if ( RateBucket::is_full( $name, $limits[ $kind ], self::WINDOW ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Reserve one attempt before the password is checked. Each slot is
	 * taken with one atomic UPDATE, so overlapping requests cannot all pass
	 * a cap that only one of them fits under. A failed attempt keeps its
	 * slots; record_success() hands them back.
	 *
	 * @param string $identifier Email address or username typed.
	 * @return bool False when a cap is full; nothing is then reserved.
	 */
	public static function reserve( string $identifier ): bool {
		RateBucket::sweep( self::BUCKET_PREFIX, time() - DAY_IN_SECONDS );
		$limits = self::limits();
		$taken  = array();
		foreach ( self::buckets( $identifier ) as $kind => $name ) {
			if ( ! RateBucket::take( $name, $limits[ $kind ], self::WINDOW ) ) {
				array_map( array( RateBucket::class, 'release' ), $taken );
				return false;
			}
			$taken[] = $name;
		}
		return true;
	}

	/**
	 * Forget an account's failures once its owner signs in, and hand back
	 * the IP slot this attempt reserved.
	 *
	 * @param string $identifier Email address or username typed.
	 * @return void
	 */
	public static function record_success( string $identifier ): void {
		$buckets = self::buckets( $identifier );
		RateBucket::clear( $buckets['account'] );
		if ( isset( $buckets['ip'] ) ) {
			RateBucket::release( $buckets['ip'] );
		}
	}

	/**
	 * The reply while locked.
	 *
	 * @return WP_Error
	 */
	public static function error(): WP_Error {
		return new WP_Error(
			'ppaccess_login_throttled',
			__( 'Too many sign-in attempts. Please try again later.', 'paywallproject' ),
			array(
				'status'      => 429,
				'retry_after' => self::WINDOW,
			)
		);
	}

	/**
	 * Caps per account and per IP.
	 *
	 * @return array{account:int,ip:int}
	 */
	private static function limits(): array {
		/**
		 * Filters the failed-password caps per account and per IP address.
		 *
		 * @param array{account:int,ip:int} $limits Failures allowed per 15 minutes.
		 */
		$limits = (array) apply_filters(
			'ppaccess_login_throttle_limits',
			array(
				'account' => self::PER_ACCOUNT,
				'ip'      => self::PER_IP,
			)
		);
		return array(
			'account' => (int) ( $limits['account'] ?? self::PER_ACCOUNT ),
			'ip'      => (int) ( $limits['ip'] ?? self::PER_IP ),
		);
	}

	/**
	 * Bucket names. An identifier that names an account counts against that
	 * account whether it was typed as the email or the username.
	 *
	 * @param string $identifier Email address or username typed.
	 * @return array<string,string>
	 */
	private static function buckets( string $identifier ): array {
		$identifier = strtolower( trim( $identifier ) );
		$user       = is_email( $identifier ) ? get_user_by( 'email', $identifier ) : get_user_by( 'login', $identifier );
		$account    = $user ? 'u' . (int) $user->ID : 'id' . $identifier;
		$buckets    = array( 'account' => self::BUCKET_PREFIX . 'a_' . hash_hmac( 'sha256', $account, wp_salt( 'auth' ) ) );
		$ip         = Request::remote_ip();
		if ( '' !== $ip ) {
			$buckets['ip'] = self::BUCKET_PREFIX . 'ip_' . hash_hmac( 'sha256', $ip, wp_salt( 'auth' ) );
		}
		return $buckets;
	}
}
