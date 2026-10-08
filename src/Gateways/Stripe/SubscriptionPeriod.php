<?php
/**
 * Where Stripe keeps a subscription's current billing period.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Gateways\Stripe;

/**
 * Reads current_period_start / current_period_end from a Stripe subscription,
 * whichever shape the endpoint's pinned API version returns.
 *
 * Older versions expose these at the top level of the subscription. Since
 * 2025-03-31 they live on each subscription item instead, and the top-level
 * fields are gone.
 *
 * Reading only the top level fails silently and expensively: the value comes
 * back 0, the caller's `if ( $expires )` guard skips the write, and the webhook
 * still answers 200. Access then stops being extended on renewal while payments
 * keep recording perfectly — the subscriber's expiry sits in the past behind a
 * column of successful transactions, and nothing anywhere reports an error.
 *
 * Both shapes are supported rather than one, because which arrives depends on
 * the version each site's webhook endpoint happens to be pinned to.
 *
 * @package PaywallProjectAccess
 */
final class SubscriptionPeriod {

	/**
	 * End of the current billing period, or 0 when the subscription carries none.
	 *
	 * @param array<string,mixed> $subscription Stripe subscription object.
	 * @return int Unix timestamp.
	 */
	public static function end( array $subscription ): int {
		return self::read( $subscription, 'current_period_end' );
	}

	/**
	 * Start of the current billing period, or 0 when the subscription carries none.
	 *
	 * @param array<string,mixed> $subscription Stripe subscription object.
	 * @return int Unix timestamp.
	 */
	public static function start( array $subscription ): int {
		return self::read( $subscription, 'current_period_start' );
	}

	/**
	 * Top level first, then the items.
	 *
	 * A subscription can hold several items — a plan plus a shipping surcharge,
	 * for instance. They bill together, so their periods agree; the first item
	 * carrying a value answers for all of them.
	 *
	 * @param array<string,mixed> $subscription Stripe subscription object.
	 * @param string              $field        current_period_start or current_period_end.
	 * @return int Unix timestamp.
	 */
	private static function read( array $subscription, string $field ): int {
		$value = (int) ( $subscription[ $field ] ?? 0 );
		if ( $value > 0 ) {
			return $value;
		}

		if ( empty( $subscription['items']['data'] ) || ! is_array( $subscription['items']['data'] ) ) {
			return 0;
		}

		foreach ( $subscription['items']['data'] as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$candidate = (int) ( $item[ $field ] ?? 0 );
			if ( $candidate > 0 ) {
				return $candidate;
			}
		}

		return 0;
	}
}
