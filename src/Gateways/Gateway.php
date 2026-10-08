<?php
/**
 * Gateway interface.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Gateways;

use PaywallProjectAccess\Domain\Level;

/**
 * Gateway interface.
 *
 * @package PaywallProjectAccess
 */
interface Gateway {

	/**
	 * Get gateway ID.
	 *
	 * @return string
	 */
	public function id(): string;

	/**
	 * Get gateway label.
	 *
	 * @return string
	 */
	public function label(): string;

	/**
	 * Check if gateway is configured.
	 *
	 * @return bool
	 */
	public function is_configured(): bool;

	/**
	 * Create checkout session.
	 *
	 * @param int   $user_id User ID.
	 * @param Level $level Subscription level.
	 * @param array $args Additional arguments.
	 * @return array
	 */
	public function create_checkout_session( int $user_id, Level $level, array $args = array() ): array;

	/**
	 * Cancel subscription.
	 *
	 * @param string $subscription_id Subscription ID.
	 * @param bool   $at_period_end Whether to cancel at period end.
	 * @return array
	 */
	public function cancel_subscription( string $subscription_id, bool $at_period_end = true ): array;

	/**
	 * Resume subscription.
	 *
	 * @param string $subscription_id Subscription ID.
	 * @return array
	 */
	public function resume_subscription( string $subscription_id ): array;

	/**
	 * Create billing portal session.
	 *
	 * @param string $customer_id Customer ID.
	 * @param string $return_url Return URL.
	 * @return string
	 */
	public function create_billing_portal_session( string $customer_id, string $return_url ): string;
}
