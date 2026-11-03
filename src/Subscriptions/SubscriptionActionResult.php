<?php
/**
 * What a staff cancel or resume did.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Subscriptions;

/**
 * @package PaywallProjectAccess
 */
final class SubscriptionActionResult {

	public const CHANGED    = 'changed';
	public const UNCHANGED  = 'unchanged';
	public const LOCAL_ONLY = 'local_only';

	/**
	 * Constructor.
	 *
	 * @param string $status  Subscriber status after the action.
	 * @param string $outcome CHANGED in Stripe and here, UNCHANGED because it was already so, or LOCAL_ONLY with Stripe untouched.
	 * @param string $message What happened, in words.
	 */
	public function __construct(
		public readonly string $status,
		public readonly string $outcome,
		public readonly string $message
	) {}
}
