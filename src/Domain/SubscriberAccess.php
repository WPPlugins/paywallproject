<?php
/**
 * Whether a user currently has a paid-up subscription, counting group plans.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Domain;

/**
 * Resolves the subscription that gives a user access: their own when it is
 * active, otherwise their group owner's when they are an active member of a
 * group whose owner is active. This is the same rule RestrictionEngine uses,
 * and it backs the public ppaccess_is_active_subscriber() helper.
 *
 * Staff roles that bypass the paywall are not subscribers here: this answers
 * "does this person hold a subscription", not "can this person read a post".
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
		if ( ! $subscriber ) {
			return false;
		}
		if ( array() === $level_ids ) {
			return true;
		}
		return in_array( $subscriber->level_id(), array_map( 'intval', $level_ids ), true );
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
