<?php
/**
 * Whether a user currently has a paid-up subscription, counting group plans.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Domain;

use PaywallProjectAccess\Subscriptions\AddOns;

/**
 * Resolves the subscription that gives a user access: their own when it is
 * active, otherwise their group owner's when they are an active member of a
 * group whose owner is active. This is the same rule RestrictionEngine uses,
 * and it backs the public ppaccess_is_active_subscriber() helper.
 *
 * Staff roles that bypass the paywall are not subscribers here: this answers
 * "does this person hold a subscription", not "can this person read a post".
 *
 * An add-on is an extra, not a plan: it counts when a check names levels,
 * never as "has a subscription" on its own.
 *
 * @package PaywallProjectAccess
 */
final class SubscriberAccess {

	/**
	 * The subscription a user's access comes from, or null when they have none.
	 *
	 * @param int $user_id User ID.
	 * @return Subscriber|null The user's own subscriber record, the group owner's, or null.
	 */
	public static function effective_subscriber( int $user_id ): ?Subscriber {
		if ( $user_id <= 0 ) {
			return null;
		}

		$subscriber = Subscriber::for_user( $user_id );
		if ( $subscriber && $subscriber->is_active() ) {
			return $subscriber;
		}

		$group = GroupAccount::for_user( $user_id );
		if ( ! $group || $group->owner_id === $user_id ) {
			return null;
		}
		if ( GroupAccount::MEMBER_STATUS_ACTIVE !== get_user_meta( $user_id, GroupAccount::USER_META_STATUS, true ) ) {
			return null;
		}

		$owner = Subscriber::for_user( $group->owner_id );
		return $owner && $owner->is_active() ? $owner : null;
	}

	/**
	 * Whether a user has an active subscription, optionally on one of the given levels.
	 *
	 * @param int   $user_id   User ID.
	 * @param int[] $level_ids Level IDs to match; empty means any level.
	 */
	public static function is_active( int $user_id, array $level_ids = array() ): bool {
		$subscriber = self::effective_subscriber( $user_id );
		if ( array() === $level_ids ) {
			return null !== $subscriber;
		}
		$level_ids = array_map( 'intval', $level_ids );
		if ( $subscriber && in_array( $subscriber->level_id(), $level_ids, true ) ) {
			return true;
		}
		return array() !== array_intersect( self::addon_level_ids( $user_id ), $level_ids );
	}

	/**
	 * Levels of the user's own add-ons that grant access now. Group members
	 * do not inherit an owner's add-ons.
	 *
	 * @param int $user_id User ID.
	 * @return int[]
	 */
	public static function addon_level_ids( int $user_id ): array {
		// Each add-on is its own subscription: it opens its level for as long
		// as it is paid for, whatever happens to the reader's plan. A plan
		// also opens the levels it lists under "Already includes".
		return array_values( array_unique( array_merge( AddOns::active_level_ids( $user_id ), self::included_level_ids( $user_id ) ) ) );
	}

	/**
	 * Levels the user's active plan lists under "Already includes".
	 *
	 * @param int $user_id User ID.
	 * @return int[]
	 */
	public static function included_level_ids( int $user_id ): array {
		$subscriber = self::effective_subscriber( $user_id );
		if ( ! $subscriber || ! $subscriber->is_active() ) {
			return array();
		}
		return AddOns::included_in_plan( $subscriber->level_id() );
	}

	/**
	 * The level a user's active subscription is on, or 0 when they have none.
	 *
	 * @param int $user_id User ID.
	 */
	public static function level_id( int $user_id ): int {
		$subscriber = self::effective_subscriber( $user_id );
		return $subscriber ? $subscriber->level_id() : 0;
	}
}
