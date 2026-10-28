<?php
/**
 * Canonical analytics and outgoing integration event names.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Insights;

/**
 * Canonical analytics and outgoing integration event names.
 *
 * @package PaywallProjectAccess
 */
final class AnalyticsEventTypes {

	public const SUBSCRIBER_CREATED        = 'subscriber.created';
	public const SUBSCRIBER_STATUS_CHANGED = 'subscriber.status_changed';
	public const SUBSCRIBER_PLAN_CHANGED   = 'subscriber.plan_changed';
	public const TRANSACTION_RECORDED      = 'transaction.recorded';
	public const PAYMENT_FAILED            = 'payment.failed';

	/**
	 * Fired once per active group member when their group owner's subscription
	 * status changes — members inherit the owner's access, so this is the only
	 * signal that a member gained or lost access.
	 */
	public const GROUP_MEMBER_ACCESS_CHANGED = 'group.member_access_changed';

	public const CHECKOUT_STARTED       = 'checkout.started';
	public const SUBSCRIBE_INTENT       = 'subscribe.intent';
	public const SUBSCRIPTION_ACTIVATED = 'subscription.activated';
	public const GIFT_PAID              = 'gift.paid';
	public const GIFT_REDEEMED          = 'gift.redeemed';
	public const FREE_CONVERSION        = 'free_conversion';

	private const WEBHOOK_TEST_EVENTS = array(
		self::SUBSCRIBER_CREATED,
		self::SUBSCRIBER_STATUS_CHANGED,
		self::SUBSCRIBER_PLAN_CHANGED,
		self::TRANSACTION_RECORDED,
		self::GROUP_MEMBER_ACCESS_CHANGED,
	);

	private const FUNNEL_ATTEMPT_EVENTS = array(
		self::CHECKOUT_STARTED,
		self::SUBSCRIBE_INTENT,
	);

	/**
	 * @return string[]
	 */
	public static function webhook_test_events(): array {
		return self::WEBHOOK_TEST_EVENTS;
	}

	/**
	 * The outgoing webhook catalogue: every event a subscriber can pick, with a
	 * label and a plain description of when it fires.
	 *
	 * Deliberately built from WEBHOOK_TEST_EVENTS rather than from every
	 * constant on this class. Most of them — checkout.started, payment.failed,
	 * free_conversion — are recorded for the reports and never reach
	 * Zapier::dispatch(), so listing them would offer subscriptions to events
	 * that can never arrive.
	 *
	 * @return array<string,array{label:string,description:string}>
	 */
	public static function webhook_catalogue(): array {
		$described = array(
			self::SUBSCRIBER_CREATED          => array(
				'label'       => __( 'Subscriber created', 'paywallproject' ),
				'description' => __( 'Someone becomes a subscriber — a paid signup, a free registration, or a group member accepting an invitation.', 'paywallproject' ),
			),
			self::SUBSCRIBER_STATUS_CHANGED   => array(
				'label'       => __( 'Subscriber status changed', 'paywallproject' ),
				'description' => __( 'A subscription moves between active, past due, canceled, expired, or trialing. Carries both the old and new status.', 'paywallproject' ),
			),
			self::SUBSCRIBER_PLAN_CHANGED     => array(
				'label'       => __( 'Subscriber plan changed', 'paywallproject' ),
				'description' => __( 'An existing subscriber switches to a different plan — from My Account, the Stripe dashboard or Customer Portal, or an admin edit. Carries the old and new plan, and whether it was an upgrade or downgrade by yearly price.', 'paywallproject' ),
			),
			self::TRANSACTION_RECORDED        => array(
				'label'       => __( 'Transaction recorded', 'paywallproject' ),
				'description' => __( 'A payment is recorded, including renewals. Carries the amount, currency, and gateway.', 'paywallproject' ),
			),
			self::GROUP_MEMBER_ACCESS_CHANGED => array(
				'label'       => __( 'Group member access changed', 'paywallproject' ),
				'description' => __( 'One event per group member when their owner\'s status changes, or when a member is removed. Group members have no billing of their own, so this is the only signal that one gained or lost access — branch on member_has_access, not the owner fields.', 'paywallproject' ),
			),
		);

		$catalogue = array();
		foreach ( self::WEBHOOK_TEST_EVENTS as $event ) {
			if ( isset( $described[ $event ] ) ) {
				$catalogue[ $event ] = $described[ $event ];
			}
		}
		return $catalogue;
	}

	/**
	 * @return string[]
	 */
	public static function funnel_attempt_events(): array {
		return self::FUNNEL_ATTEMPT_EVENTS;
	}
}
