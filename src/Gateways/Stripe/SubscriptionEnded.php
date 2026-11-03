<?php
/**
 * The local state change for a Stripe subscription that has ended.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Gateways\Stripe;

use PaywallProjectAccess\Domain\Subscriber;

/**
 * What this site does to a subscriber when their Stripe subscription ends.
 *
 * One path for both callers: the `customer.subscription.deleted` webhook, and
 * the Stripe status reconciler that repairs subscribers whose webhook never
 * arrived (most often accounts imported from Leaky Paywall). If they drifted
 * apart, a reconciled subscriber would end up in a state no webhook produces.
 *
 * Local only. It never calls Stripe.
 */
final class SubscriptionEnded {

	public const CANCELED               = 'canceled';
	public const SKIPPED_NO_SUBSCRIBER  = 'skipped_no_subscriber';
	public const SKIPPED_WOOCOMMERCE    = 'skipped_woocommerce';
	public const SKIPPED_OTHER_SUB      = 'skipped_other_subscription';
	public const SKIPPED_NON_RECURRING  = 'skipped_non_recurring';
	public const SKIPPED_ALREADY_CLOSED = 'skipped_already_canceled';

	/**
	 * Mark a subscriber canceled because a Stripe subscription ended.
	 *
	 * @param int    $user_id          Subscriber.
	 * @param string $ended_sub_id     The Stripe subscription that ended, or '' when unknown.
	 * @param string $source           Status history source, such as `webhook`.
	 * @param bool   $no_sub_confirmed The caller has checked Stripe and the customer has no
	 *                                 live subscription, so a subscriber with no stored
	 *                                 subscription ID is a lost recurring one rather than a
	 *                                 one-time purchase. The webhook never knows this.
	 * @return string One of the class constants.
	 */
	public static function apply( int $user_id, string $ended_sub_id, string $source, bool $no_sub_confirmed = false ): string {
		$subscriber = Subscriber::for_user( $user_id );
		if ( ! $subscriber ) {
			return self::SKIPPED_NO_SUBSCRIBER;
		}
		if ( 'woocommerce' === strtolower( trim( $subscriber->gateway() ) ) ) {
			return self::SKIPPED_WOOCOMMERCE;
		}
		// Only mark canceled if this ended subscription is still the one
		// on the account. If the user switched to a new plan the sub ID will
		// already be cleared, so we must not override the new active status.
		$current_sub_id = $subscriber->subscription_id();
		if ( '' !== $ended_sub_id && '' !== $current_sub_id && $ended_sub_id !== $current_sub_id ) {
			return self::SKIPPED_OTHER_SUB;
		}
		if ( '' === $current_sub_id && ! $no_sub_confirmed && $subscriber->is_active() ) {
			// User is active on a non-recurring plan — don't cancel them.
			return self::SKIPPED_NON_RECURRING;
		}
		if ( Subscriber::STATUS_CANCELED === $subscriber->status() ) {
			return self::SKIPPED_ALREADY_CLOSED;
		}
		$subscriber->set_status( Subscriber::STATUS_CANCELED, $source );
		return self::CANCELED;
	}
}
