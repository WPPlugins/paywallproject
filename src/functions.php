<?php
/**
 * Public template functions for themes and other plugins.
 *
 * These are the supported way to ask PaywallProject about a reader. Call them
 * after `plugins_loaded`; wrap calls in function_exists() so a site keeps
 * working while the plugin is deactivated.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

use PaywallProjectAccess\Domain\SubscriberAccess;

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'ppaccess_is_active_subscriber' ) ) {
	/**
	 * Whether a user has an active subscription.
	 *
	 * Active means the subscription is active, trialing or set to cancel at the
	 * end of its period, or cancelled with paid-up time left. Members of a group
	 * plan count while they are active members and the group owner is active.
	 * Administrators and other roles that bypass the paywall are not counted
	 * unless they hold a subscription themselves.
	 *
	 *     if ( function_exists( 'ppaccess_is_active_subscriber' ) && ppaccess_is_active_subscriber() ) {
	 *         // Current user is a subscriber.
	 *     }
	 *     ppaccess_is_active_subscriber( $user_id, array( 2, 3 ) ); // On level 2 or 3.
	 *
	 * @since 4.2.0
	 *
	 * @param int|null $user_id   User ID. Defaults to the current user.
	 * @param int[]    $level_ids Only count subscriptions on these level IDs. Empty means any level.
	 * @return bool
	 */
	function ppaccess_is_active_subscriber( ?int $user_id = null, array $level_ids = array() ): bool {
		$user_id = $user_id ?? get_current_user_id();
		$active  = SubscriberAccess::is_active( $user_id, $level_ids );

		/**
		 * Filters whether a user counts as an active subscriber.
		 *
		 * @since 4.2.0
		 *
		 * @param bool  $active    Whether the user is an active subscriber.
		 * @param int   $user_id   User ID.
		 * @param int[] $level_ids Level IDs the caller asked about; empty means any.
		 */
		return (bool) apply_filters( 'ppaccess_is_active_subscriber', $active, $user_id, $level_ids );
	}
}

if ( ! function_exists( 'ppaccess_get_subscriber_level_id' ) ) {
	/**
	 * The subscription level ID a user's access comes from.
	 *
	 * For a group member this is the group owner's level.
	 *
	 * @since 4.2.0
	 *
	 * @param int|null $user_id User ID. Defaults to the current user.
	 * @return int Level ID, or 0 when the user has no active subscription.
	 */
	function ppaccess_get_subscriber_level_id( ?int $user_id = null ): int {
		return SubscriberAccess::level_id( $user_id ?? get_current_user_id() );
	}
}
