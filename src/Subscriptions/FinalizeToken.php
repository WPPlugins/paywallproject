<?php
/**
 * Single-use proof that a caller started a given inline payment.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Subscriptions;

/**
 * Issued to the browser that started a payment needing confirmation (an
 * inline subscription or a gift purchase), and required to finalize it.
 *
 * Neither a Stripe ID nor our own gift ID is a secret: they show up in admin
 * screens, logs, emails and the buyer's network traffic, and gift IDs are
 * sequential. Finalizing hands back a login token or a gift's redeem code, so
 * knowing the ID alone must not be enough. Only the hash of the token is
 * stored, bound to the payment and user it was issued for.
 *
 * @package PaywallProjectAccess\Subscriptions
 */
final class FinalizeToken {

	/** Transient prefix; the suffix is the SHA-256 of the token. */
	public const PREFIX = 'ppaccess_ftk_';

	/**
	 * Lifetime in seconds. Long enough for the buyer to finish 3-D Secure,
	 * short enough that a leaked token goes stale quickly.
	 */
	public const TTL = 3600;

	/**
	 * Issue a token for a payment and the user it belongs to.
	 *
	 * @param string $subject Stripe subscription ID, or gift_subject() for a gift.
	 * @param int    $user_id WordPress user ID (0 for a guest gift buyer).
	 * @return string Token to hand to the browser.
	 */
	public static function issue( string $subject, int $user_id = 0 ): string {
		$token = wp_generate_password( 48, false );
		set_transient(
			self::key( $token ),
			array(
				'subject' => $subject,
				'user_id' => $user_id,
			),
			self::TTL
		);
		return $token;
	}

	/**
	 * Subject for a gift purchase.
	 *
	 * @param int $gift_id Gift ID.
	 * @return string Subject.
	 */
	public static function gift_subject( int $gift_id ): string {
		return 'gift:' . $gift_id;
	}

	/**
	 * Whether the token was issued for this payment. Does not consume it.
	 *
	 * @param string $token   Token from the request.
	 * @param string $subject Payment the request claims.
	 * @return bool True when the token is live and matches.
	 */
	public static function matches( string $token, string $subject ): bool {
		return null !== self::stored_for( $token, $subject );
	}

	/**
	 * Return the user ID the token was issued for, when it matches the
	 * subscription. Does not consume the token.
	 *
	 * @param string $token           Token from the request.
	 * @param string $subscription_id Stripe subscription ID from the request.
	 * @return int User ID, or 0 when the token is missing, expired or for another subscription.
	 */
	public static function user_for( string $token, string $subscription_id ): int {
		$stored = self::stored_for( $token, $subscription_id );
		return null === $stored ? 0 : (int) ( $stored['user_id'] ?? 0 );
	}

	/**
	 * Invalidate a token once it has been used.
	 *
	 * @param string $token Token from the request.
	 */
	public static function consume( string $token ): void {
		if ( '' !== $token ) {
			delete_transient( self::key( $token ) );
		}
	}

	/**
	 * Stored record for a token, when it matches the subject.
	 *
	 * @param string $token   Token from the request.
	 * @param string $subject Payment the request claims.
	 * @return array<string,mixed>|null Record, or null.
	 */
	private static function stored_for( string $token, string $subject ): ?array {
		if ( '' === $token || '' === $subject ) {
			return null;
		}
		$stored = get_transient( self::key( $token ) );
		if ( ! is_array( $stored ) || ! hash_equals( (string) ( $stored['subject'] ?? '' ), $subject ) ) {
			return null;
		}
		return $stored;
	}

	/**
	 * Transient key for a token.
	 *
	 * @param string $token Token.
	 * @return string Key.
	 */
	private static function key( string $token ): string {
		return self::PREFIX . hash( 'sha256', $token );
	}
}
