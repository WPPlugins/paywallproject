<?php
/**
 * Pure proration math helpers for plan-change previews.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Subscriptions;

/**
 * Stateless helpers for the customer-facing proration amounts shown when
 * switching plans. Kept free of WordPress and the Stripe SDK so the math can be
 * unit-tested in isolation.
 *
 * @package PaywallProjectAccess\Subscriptions
 */
final class ProrationCalculator {

	/**
	 * Sum the prorated CHARGE for a given price from a Stripe invoice preview's
	 * line items.
	 *
	 * Reads Stripe's own computed proration amounts rather than re-deriving them
	 * from period math. Period math is only valid when the old and new plans share
	 * a billing interval; switching across intervals (e.g. yearly -> monthly) makes
	 * any period-based estimate wrong, so we trust the preview's line items instead.
	 *
	 * Only positive (charge) lines are summed. Negative lines are credits for the
	 * plan being left behind and must not be attributed to the new plan. Matching
	 * by price ID also naturally excludes shipping-surcharge lines (a different
	 * price), so the caller can discount the base plan without touching surcharge.
	 *
	 * @param array<int,mixed> $lines        Stripe `invoice.lines.data`.
	 * @param string           $new_price_id New base price ID to match.
	 * @return int Prorated charge for the new price, in the smallest currency unit.
	 */
	public static function new_plan_charge_cents( array $lines, string $new_price_id ): int {
		if ( '' === $new_price_id ) {
			return 0;
		}
		$sum = 0;
		foreach ( $lines as $line ) {
			if ( ! is_array( $line ) ) {
				continue;
			}
			$amount = (int) ( $line['amount'] ?? 0 );
			if ( $amount > 0 && self::line_price_id( $line ) === $new_price_id ) {
				$sum += $amount;
			}
		}
		return $sum;
	}

	/**
	 * Extract the price ID from a Stripe invoice line item, tolerating the field
	 * moving from `price.id` (API <= 2024) to `pricing.price_details.price`
	 * (API 2025+), and the legacy `plan.id`.
	 *
	 * @param array<string,mixed> $line Single invoice line item.
	 * @return string Price ID, or '' when none is present.
	 */
	private static function line_price_id( array $line ): string {
		if ( isset( $line['price']['id'] ) ) {
			return (string) $line['price']['id'];
		}
		if ( isset( $line['pricing']['price_details']['price'] ) ) {
			return (string) $line['pricing']['price_details']['price'];
		}
		if ( isset( $line['plan']['id'] ) ) {
			return (string) $line['plan']['id'];
		}
		return '';
	}

	/**
	 * Estimate a prorated charge for a price over the time remaining in the
	 * current billing period. Used only as a fallback when the Stripe preview
	 * exposes no line item for the new price.
	 *
	 * The denominator is the NEW plan's own interval length — never the current
	 * (old) plan's period — so a yearly -> monthly switch is not scaled by the
	 * fraction of a *year* remaining.
	 *
	 * @param int    $price_cents    Full per-interval price of the new plan, in cents.
	 * @param int    $remaining_secs Seconds remaining in the current billing period.
	 * @param string $interval       New plan interval: day|week|month|year.
	 * @param int    $interval_count New plan interval count.
	 * @return int Estimated prorated charge in cents.
	 */
	public static function estimate_prorated_cents( int $price_cents, int $remaining_secs, string $interval, int $interval_count ): int {
		$interval_secs = self::interval_seconds( $interval, $interval_count );
		if ( $interval_secs <= 0 ) {
			return max( 0, $price_cents );
		}
		return (int) round( $price_cents * max( 0, $remaining_secs ) / $interval_secs );
	}

	/**
	 * Approximate the number of seconds in one billing interval. Month and year
	 * use nominal 30- and 365-day lengths; this only feeds the rare estimate
	 * fallback, never the primary line-item path.
	 *
	 * @param string $interval       Interval unit: day|week|month|year.
	 * @param int    $interval_count Number of units per interval.
	 * @return int Seconds in the interval.
	 */
	public static function interval_seconds( string $interval, int $interval_count ): int {
		$units = array(
			'day'   => 86400,
			'week'  => 604800,
			'month' => 2592000,  // 30 days.
			'year'  => 31536000, // 365 days.
		);
		return ( $units[ $interval ] ?? $units['month'] ) * max( 1, $interval_count );
	}

	/**
	 * Apply a coupon to an amount in cents, mirroring the discount semantics used
	 * elsewhere in checkout: `percent` reduces by a percentage (0-100), `fixed`
	 * subtracts a dollar amount. Unknown types leave the amount unchanged. A
	 * positive amount is never discounted below zero; non-positive amounts (there
	 * is nothing to discount) pass through unchanged.
	 *
	 * @param int    $amount_cents Amount to discount, in cents.
	 * @param string $type         Coupon type: percent|fixed.
	 * @param float  $value        Percentage (percent) or dollar amount (fixed).
	 * @return int Discounted amount in cents.
	 */
	public static function apply_coupon_cents( int $amount_cents, string $type, float $value ): int {
		if ( $amount_cents <= 0 ) {
			return $amount_cents;
		}
		if ( 'percent' === $type ) {
			$factor = max( 0.0, min( 1.0, 1.0 - $value / 100.0 ) );
			return (int) round( $amount_cents * $factor );
		}
		if ( 'fixed' === $type ) {
			return max( 0, $amount_cents - (int) round( $value * 100 ) );
		}
		return $amount_cents;
	}
}
