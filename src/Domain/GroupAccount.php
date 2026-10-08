<?php
/**
 * Group account domain model.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Domain;

/**
 * Lightweight value object representing a group account (stored as a WP post).
 *
 * @package PaywallProjectAccess
 */
final class GroupAccount {

	public const POST_TYPE = 'ppaccess_group';

	public const META_OWNER_ID     = '_ppaccess_group_owner_id';
	public const META_LEVEL_ID     = '_ppaccess_group_level_id';
	public const META_SEATS        = '_ppaccess_group_seats';
	public const META_DATE_CREATED = '_ppaccess_group_date_created';

	// User meta keys.
	public const USER_META_GROUP_ID     = '_ppaccess_group_id';
	public const USER_META_ROLE         = '_ppaccess_group_role';
	public const USER_META_STATUS       = '_ppaccess_group_member_status';
	public const USER_META_ADDED        = '_ppaccess_group_member_added';
	public const USER_META_INVITE_KEY   = '_ppaccess_group_invite_key';

	public const ROLE_OWNER  = 'owner';
	public const ROLE_MEMBER = 'member';

	public const MEMBER_STATUS_PENDING  = 'pending';
	public const MEMBER_STATUS_ACTIVE   = 'active';
	public const MEMBER_STATUS_REMOVED  = 'removed';

	/**
	 * Constructor.
	 *
	 * @param int    $id       Post ID.
	 * @param string $name     Group name.
	 * @param int    $owner_id Owner user ID.
	 * @param int    $level_id Subscription level ID.
	 * @param int    $seats    Total seat count.
	 */
	public function __construct(
		public readonly int $id,
		public readonly string $name,
		public readonly int $owner_id,
		public readonly int $level_id,
		public readonly int $seats,
	) {}

	/**
	 * Load a GroupAccount from a post ID.
	 *
	 * @param int $post_id Post ID.
	 * @return self|null
	 */
	public static function find( int $post_id ): ?self {
		$post = get_post( $post_id );
		if ( ! $post || self::POST_TYPE !== $post->post_type ) {
			return null;
		}
		return new self(
			$post->ID,
			$post->post_title,
			(int) get_post_meta( $post->ID, self::META_OWNER_ID, true ),
			(int) get_post_meta( $post->ID, self::META_LEVEL_ID, true ),
			(int) get_post_meta( $post->ID, self::META_SEATS, true ),
		);
	}

	/**
	 * Load the group a user belongs to (owner or member).
	 *
	 * @param int $user_id User ID.
	 * @return self|null
	 */
	public static function for_user( int $user_id ): ?self {
		$group_id = (int) get_user_meta( $user_id, self::USER_META_GROUP_ID, true );
		if ( ! $group_id ) {
			return null;
		}
		return self::find( $group_id );
	}

	/**
	 * Number of seats currently occupied (pending + active members).
	 *
	 * @return int
	 */
	public function used_seats(): int {
		return count( $this->members() );
	}

	/**
	 * Whether the group still has open seats.
	 *
	 * @return bool
	 */
	public function has_open_seats(): bool {
		return $this->used_seats() < $this->seats;
	}

	/**
	 * Returns all WP_User objects that are members of this group.
	 *
	 * @return \WP_User[]
	 */
	public function members(): array {
		$users = get_users(
			array(
				'meta_key'   => self::USER_META_GROUP_ID, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- usermeta.meta_key is indexed; one group's members.
				'meta_value' => $this->id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Paired with the indexed meta_key above.
				'fields'     => 'all',
			)
		);
		return is_array( $users ) ? $users : array();
	}
}
