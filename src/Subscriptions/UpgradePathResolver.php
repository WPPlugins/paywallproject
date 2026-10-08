<?php
/**
 * Pure decision logic for how a checkout interacts with an existing subscription.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Subscriptions;

use PaywallProjectAccess\Domain\Level;
use PaywallProjectAccess\Domain\Subscriber;

/**
 * Decides whether a checkout for a target level should update the buyer's
 * existing Stripe subscription in place, cancel it and start a fresh checkout,
 * or simply proceed as a new checkout.
 *
 * Extracted from SubscriptionCheckoutService (where the same condition was
 * duplicated across the redirect and inline flows) and kept free of WordPress
 * and the Stripe SDK so the full decision matrix can be unit-tested.
 *
 * @package PaywallProjectAccess\Subscriptions
 */
final class UpgradePathResolver {

	public const NEW_CHECKOUT            = 'new_checkout';
	public const IN_PLACE_UPGRADE        = 'in_place_upgrade';
	public const CANCEL_AND_NEW_CHECKOUT = 'cancel_and_new_checkout';

	/**
	 * Whether the buyer has an existing subscription that checkout must deal
	 * with (upgrade in place or cancel first) before charging them again.
	 *
	 * One-time purchases have no Stripe subscription ID, and stale statuses
	 * (canceled, expired, pending_confirmation) never gate a new checkout.
	 *
	 * @param string $subscription_id   Stripe subscription ID ('' when none).
	 * @param string $subscriber_status Local subscriber status.
	 * @return bool
	 */
	public static function is_upgrade_candidate( string $subscription_id, string $subscriber_status ): bool {
		return '' !== $subscription_id && in_array(
			$subscriber_status,
			array( Subscriber::STATUS_ACTIVE, Subscriber::STATUS_TRIALING, Subscriber::STATUS_PENDING_CANCEL, Subscriber::STATUS_PAST_DUE ),
			true
		);
	}

	/**
	 * Whether the buyer is trying to buy the level they already hold.
	 *
	 * Neither checkout path can do anything useful with that. An in-place
	 * update changes nothing; cancel-and-new ends a subscription they have paid
	 * for and bills them again for the same access. A lapsed (past_due)
	 * subscriber is let through, since paying afresh is how they recover.
	 *
	 * @param int    $current_level_id  Level the subscriber holds now.
	 * @param string $subscriber_status Local subscriber status.
	 * @param Level  $level             Target level.
	 * @return bool
	 */
	public static function already_has_level( int $current_level_id, string $subscriber_status, Level $level ): bool {
		return $level->id > 0 && $current_level_id === $level->id && in_array(
			$subscriber_status,
			array( Subscriber::STATUS_ACTIVE, Subscriber::STATUS_TRIALING, Subscriber::STATUS_PENDING_CANCEL ),
			true
		);
	}

	/**
	 * Whether the target level starts with a trial of either kind.
	 *
	 * @param Level $level Target level.
	 * @return bool
	 */
	public static function level_has_trial( Level $level ): bool {
		return ( 'paid_delay' === $level->trial_type && (int) $level->trial_period_count > 0 ) || (int) $level->trial_days > 0;
	}

	/**
	 * Resolve the checkout path for a buyer with a (possible) existing subscription.
	 *
	 * In-place upgrade requires a healthy recurring-to-recurring switch: the
	 * target level is recurring with no trial and no pay-what-you-want amount,
	 * and the current subscription is neither trialing (locally or at Stripe)
	 * nor past_due. Everything else with a live subscription cancels first;
	 * no live subscription means a plain new checkout.
	 *
	 * @param Level               $level             Target level.
	 * @param string              $subscriber_status Local subscriber status.
	 * @param string              $subscription_id   Stripe subscription ID ('' when none).
	 * @param array<string,mixed> $stripe_sub        Stripe subscription payload (status, trial_end).
	 * @param int                 $now               Current UNIX timestamp.
	 * @return string One of the path constants.
	 */
	public static function resolve( Level $level, string $subscriber_status, string $subscription_id, array $stripe_sub, int $now ): string {
		if ( ! self::is_upgrade_candidate( $subscription_id, $subscriber_status ) ) {
			return self::NEW_CHECKOUT;
		}

		$stripe_trial_end = (int) ( $stripe_sub['trial_end'] ?? 0 );
		$current_is_trial = ( 'trialing' === ( $stripe_sub['status'] ?? '' ) )
			|| Subscriber::STATUS_TRIALING === $subscriber_status
			|| ( $stripe_trial_end > 0 && $stripe_trial_end > $now );

		if ( ! self::level_has_trial( $level ) && ! $current_is_trial && $level->recurring && ! $level->custom_amount_active() && Subscriber::STATUS_PAST_DUE !== $subscriber_status ) {
			return self::IN_PLACE_UPGRADE;
		}

		return self::CANCEL_AND_NEW_CHECKOUT;
	}
}
