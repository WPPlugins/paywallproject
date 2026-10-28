<?php
/**
 * How many payments a coupon discounts.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Subscriptions;

/**
 * How many payments a coupon discounts.
 *
 * Mirrors Stripe's coupon `duration` so a stored coupon maps onto a Stripe
 * coupon one-to-one: the first payment only, every payment, or every payment
 * for a set number of months. Only matters for recurring levels — a one-time
 * purchase has a single payment however the coupon is set.
 */
final class CouponDuration {

	public const ONCE      = 'once';
	public const FOREVER   = 'forever';
	public const REPEATING = 'repeating';

	/**
	 * Upper bound on a repeating coupon's months. Stripe accepts more, but ten
	 * years of discount is far more likely a typo than an intention.
	 *
	 * @var int
	 */
	public const MAX_MONTHS = 120;

	/**
	 * Normalise submitted form values into the stored columns.
	 *
	 * Anything unrecognised falls back to once, the behaviour every coupon had
	 * before durations existed. A repeating coupon with no usable month count
	 * becomes once rather than forever: discounting a single payment by
	 * mistake is cheap to fix, discounting every payment by mistake is not.
	 *
	 * @param mixed $duration Submitted duration.
	 * @param mixed $months   Submitted month count.
	 * @return array{duration:string,duration_in_months:int|null}
	 */
	public static function from_input( mixed $duration, mixed $months ): array {
		$duration = is_string( $duration ) ? $duration : '';
		$months   = is_numeric( $months ) ? (int) $months : 0;

		if ( self::FOREVER === $duration ) {
			return array(
				'duration'           => self::FOREVER,
				'duration_in_months' => null,
			);
		}
		if ( self::REPEATING === $duration && $months > 0 ) {
			return array(
				'duration'           => self::REPEATING,
				'duration_in_months' => min( self::MAX_MONTHS, $months ),
			);
		}
		return array(
			'duration'           => self::ONCE,
			'duration_in_months' => null,
		);
	}

	/**
	 * Stripe coupon parameters for a stored coupon row.
	 *
	 * Rows saved before the duration columns existed have none, and read as
	 * once — exactly what they always did.
	 *
	 * @param array<string,mixed> $coupon Coupon row.
	 * @return array<string,string|int>
	 */
	public static function stripe_params( array $coupon ): array {
		$normalised = self::from_input( $coupon['duration'] ?? self::ONCE, $coupon['duration_in_months'] ?? 0 );
		$params     = array( 'duration' => $normalised['duration'] );
		if ( self::REPEATING === $normalised['duration'] ) {
			$params['duration_in_months'] = (int) $normalised['duration_in_months'];
		}
		return $params;
	}

	/**
	 * Short human label for a stored coupon's duration, e.g. "3 months".
	 *
	 * @param array<string,mixed> $coupon Coupon row.
	 * @return string
	 */
	public static function label( array $coupon ): string {
		$normalised = self::from_input( $coupon['duration'] ?? self::ONCE, $coupon['duration_in_months'] ?? 0 );
		if ( self::FOREVER === $normalised['duration'] ) {
			return __( 'Every payment', 'paywallproject' );
		}
		if ( self::REPEATING === $normalised['duration'] ) {
			$months = (int) $normalised['duration_in_months'];
			/* translators: %d: number of months the discount lasts. */
			return sprintf( _n( '%d month', '%d months', $months, 'paywallproject' ), $months );
		}
		return __( 'First payment', 'paywallproject' );
	}

	/**
	 * Whether an edit changes what the Stripe coupon would contain.
	 *
	 * Stripe coupons cannot have their discount or duration changed after
	 * creation, so a cached Stripe coupon built from the old values has to be
	 * dropped and a new one created on next use. Subscriptions that already
	 * redeemed the old one keep it, which is what a subscriber who signed up
	 * under those terms should get.
	 *
	 * @param array<string,mixed> $before Stored row before the edit.
	 * @param array<string,mixed> $after  Values being saved.
	 * @return bool
	 */
	public static function stripe_terms_changed( array $before, array $after ): bool {
		$old = self::stripe_params( $before );
		$new = self::stripe_params( $after );
		return $old !== $new
			|| (string) ( $before['type'] ?? '' ) !== (string) ( $after['type'] ?? '' )
			|| round( (float) ( $before['value'] ?? 0 ), 2 ) !== round( (float) ( $after['value'] ?? 0 ), 2 );
	}
}
