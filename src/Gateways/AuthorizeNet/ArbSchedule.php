<?php
/**
 * What an Authorize.net ARB subscription bills, and how a coupon spreads over it.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Gateways\AuthorizeNet;

use PaywallProjectAccess\Subscriptions\CouponDuration;

/**
 * ARB billing schedule.
 *
 * ARB has one way to discount: a number of "trial" occurrences at a lower amount
 * before the regular amount. A coupon becomes a window: every ARB billing date
 * before `discount_ends_at` is charged `discount_amount_cents`. The same window
 * is stored on the reader, so a resume (which creates a new ARB subscription)
 * keeps the discount that is left and the amount that was really being billed.
 */
final class ArbSchedule {

	/**
	 * User meta holding the reader's ARB billing terms.
	 */
	public const META = '_ppaccess_authorizenet_billing';

	/**
	 * Work out the ARB terms for a new subscription.
	 *
	 * @param array<string,mixed>|null      $coupon                   Coupon row, or null.
	 * @param int                           $full_cents               Regular amount per period, surcharge included.
	 * @param int                           $discounted_cents         Amount per period with the coupon, surcharge included.
	 * @param bool                          $paid_at_signup_discounted Whether a payment at signup already used the coupon.
	 * @param int                           $signup                   Signup timestamp.
	 * @param int                           $arb_start                First ARB billing timestamp.
	 * @param array{length:int,unit:string} $interval                 ARB interval.
	 * @return array{amount_cents:int,discount_amount_cents:int,discount_ends_at:int,trial_occurrences:int}
	 */
	public static function for_checkout( ?array $coupon, int $full_cents, int $discounted_cents, bool $paid_at_signup_discounted, int $signup, int $arb_start, array $interval ): array {
		$terms = array(
			'amount_cents'          => $full_cents,
			'discount_amount_cents' => 0,
			'discount_ends_at'      => 0,
			'trial_occurrences'     => 0,
		);
		if ( null === $coupon || $discounted_cents >= $full_cents ) {
			return $terms;
		}

		$duration = CouponDuration::from_input( $coupon['duration'] ?? CouponDuration::ONCE, $coupon['duration_in_months'] ?? 0 );
		if ( CouponDuration::FOREVER === $duration['duration'] ) {
			$terms['amount_cents'] = $discounted_cents;
			return $terms;
		}

		if ( CouponDuration::REPEATING === $duration['duration'] ) {
			$ends = strtotime( '+' . (int) $duration['duration_in_months'] . ' months', $signup );
			$ends = false !== $ends ? $ends : $signup;
		} elseif ( $paid_at_signup_discounted ) {
			// "First payment only", and the first payment was the one at signup.
			return $terms;
		} else {
			// "First payment only" with nothing charged at signup: the first ARB charge.
			$ends = $arb_start + 1;
		}

		$terms['discount_amount_cents'] = $discounted_cents;
		$terms['discount_ends_at']      = $ends;
		$terms['trial_occurrences']     = AuthorizeNetGateway::occurrences_before( $arb_start, $interval, $ends );
		return $terms;
	}

	/**
	 * Terms for a new ARB subscription that replaces a canceled one (resume).
	 *
	 * @param array<string,mixed>           $stored        Terms saved by save(), or empty.
	 * @param int                           $level_cents   The level's list price, used when nothing was saved.
	 * @param int                           $arb_start     First billing timestamp of the new subscription.
	 * @param array{length:int,unit:string} $interval      ARB interval.
	 * @return array{amount_cents:int,discount_amount_cents:int,discount_ends_at:int,trial_occurrences:int}
	 */
	public static function for_resume( array $stored, int $level_cents, int $arb_start, array $interval ): array {
		$amount = isset( $stored['amount_cents'] ) ? max( 0, (int) $stored['amount_cents'] ) : $level_cents;
		$terms  = array(
			'amount_cents'          => $amount,
			'discount_amount_cents' => max( 0, (int) ( $stored['discount_amount_cents'] ?? 0 ) ),
			'discount_ends_at'      => (int) ( $stored['discount_ends_at'] ?? 0 ),
			'trial_occurrences'     => 0,
		);
		if ( $terms['discount_ends_at'] > $arb_start ) {
			$terms['trial_occurrences'] = AuthorizeNetGateway::occurrences_before( $arb_start, $interval, $terms['discount_ends_at'] );
		}
		return $terms;
	}

	/**
	 * Add the discount to create_subscription() arguments.
	 *
	 * @param array<string,mixed> $args  Arguments for AuthorizeNetGateway::create_subscription().
	 * @param array<string,int>   $terms Terms from for_checkout() or for_resume().
	 * @return array<string,mixed>
	 */
	public static function apply( array $args, array $terms ): array {
		$args['amount_cents'] = (int) $terms['amount_cents'];
		if ( (int) $terms['trial_occurrences'] > 0 ) {
			$args['trial_occurrences']  = (int) $terms['trial_occurrences'];
			$args['trial_amount_cents'] = (int) $terms['discount_amount_cents'];
		}
		return $args;
	}

	/**
	 * Remember the reader's terms for a later resume.
	 *
	 * @param int               $user_id User ID.
	 * @param array<string,int> $terms   Terms.
	 * @return void
	 */
	public static function save( int $user_id, array $terms ): void {
		update_user_meta(
			$user_id,
			self::META,
			array(
				'amount_cents'          => (int) $terms['amount_cents'],
				'discount_amount_cents' => (int) $terms['discount_amount_cents'],
				'discount_ends_at'      => (int) $terms['discount_ends_at'],
			)
		);
	}

	/**
	 * The reader's saved terms.
	 *
	 * @param int $user_id User ID.
	 * @return array<string,mixed>
	 */
	public static function stored( int $user_id ): array {
		$value = get_user_meta( $user_id, self::META, true );
		return is_array( $value ) ? $value : array();
	}
}
