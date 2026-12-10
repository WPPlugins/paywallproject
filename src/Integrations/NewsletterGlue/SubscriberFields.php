<?php
/**
 * The Newsletter Glue custom fields that describe a subscriber.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Integrations\NewsletterGlue;

use PaywallProjectAccess\Domain\GroupAccount;
use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use WP_User;

/**
 * The Newsletter Glue custom fields that describe a subscriber.
 *
 * A person's subscription is mirrored into custom fields rather than into
 * list membership or subscribe/unsubscribe state. Unsubscribing is the
 * reader's choice about email and must never be made for them because a
 * card expired; segments built on these fields decide who gets which
 * newsletter instead.
 */
final class SubscriberFields {

	public const STATUS  = 'PP Status';
	public const ACCESS  = 'PP Access';
	public const LEVEL   = 'PP Level';
	public const EXPIRES = 'PP Expires';

	/**
	 * Statuses that do not make someone a subscriber yet: a paid checkout
	 * that has not been paid for, and a double opt-in that has not been
	 * confirmed. Nobody in one of these is added to a mailing list.
	 *
	 * @var string[]
	 */
	private const NOT_YET_SUBSCRIBED = array( '', 'pending', Subscriber::STATUS_PENDING );

	/**
	 * Constructor.
	 *
	 * @param LevelRepository $levels Level repository.
	 */
	public function __construct( private readonly LevelRepository $levels ) {}

	/**
	 * Every field this integration writes, in display order.
	 *
	 * @return string[]
	 */
	public static function names(): array {
		return array( self::STATUS, self::ACCESS, self::LEVEL, self::EXPIRES );
	}

	/**
	 * Field values for a user, and whether they may be added to the list.
	 *
	 * A seated group member has no billing of their own, so their access,
	 * status and expiry are the group owner's and their level is the group's.
	 *
	 * @param WP_User $user User.
	 * @return array{profile:array{status:?string,plan:string,expires:string},fields:array<string,string>,eligible:bool,level_id:int}
	 */
	public function for_user( WP_User $user ): array {
		$subscriber = new Subscriber( $user );
		$level_id   = $subscriber->level_id();

		$group = $this->seated_group( (int) $user->ID );
		if ( null !== $group ) {
			$owner = get_user_by( 'id', $group->owner_id );
			if ( $owner instanceof WP_User ) {
				$subscriber = new Subscriber( $owner );
				$level_id   = $group->level_id > 0 ? $group->level_id : $subscriber->level_id();
			}
		}

		$status  = $subscriber->status();
		$expires = $subscriber->expires_at();
		$level   = $level_id > 0 ? $this->levels->find( $level_id ) : null;

		return array(
			'profile'  => array(
				'status'  => self::profile_status( $status, null !== $level && $level->is_free() ),
				'plan'    => null !== $level ? $level->name : '',
				'expires' => $expires > 0 ? wp_date( 'Y-m-d', $expires ) : '',
			),
			'fields'   => array(
				self::STATUS  => $status,
				self::ACCESS  => $subscriber->is_active() ? 'yes' : 'no',
				self::LEVEL   => null !== $level ? $level->name : '',
				self::EXPIRES => $expires > 0 ? wp_date( 'Y-m-d', $expires ) : '',
			),
			'eligible' => null !== $group || ! in_array( $status, self::NOT_YET_SUBSCRIBED, true ),
			'level_id' => null !== $level ? $level_id : 0,
		);
	}

	/**
	 * The status Newsletter Glue ESP keeps on a reader's profile, for a PaywallProject status.
	 *
	 * Newsletter Glue uses it to put paying members on paid-only newsletters and take them off
	 * when they stop paying, and publishers filter sends on it. Null for someone who isn't a
	 * subscriber yet (an unpaid checkout or an unconfirmed signup).
	 *
	 * @param string $status     PaywallProject status.
	 * @param bool   $free_level Whether their level costs nothing.
	 * @return string|null free, active, failed, expired or canceled.
	 */
	public static function profile_status( string $status, bool $free_level ): ?string {
		switch ( $status ) {
			case Subscriber::STATUS_ACTIVE:
			case Subscriber::STATUS_TRIALING:
			case Subscriber::STATUS_PENDING_CANCEL:
				return $free_level ? 'free' : 'active';
			case Subscriber::STATUS_PAST_DUE:
				return 'failed';
			case Subscriber::STATUS_CANCELED:
				return 'canceled';
			case Subscriber::STATUS_EXPIRED:
				return 'expired';
		}
		return null;
	}

	/**
	 * The group a user holds an active member seat in, if any. Owners are
	 * described by their own subscription, so they are not "seated".
	 *
	 * @param int $user_id User ID.
	 * @return GroupAccount|null
	 */
	private function seated_group( int $user_id ): ?GroupAccount {
		if ( GroupAccount::ROLE_MEMBER !== (string) get_user_meta( $user_id, GroupAccount::USER_META_ROLE, true ) ) {
			return null;
		}
		if ( GroupAccount::MEMBER_STATUS_ACTIVE !== (string) get_user_meta( $user_id, GroupAccount::USER_META_STATUS, true ) ) {
			return null;
		}
		return GroupAccount::for_user( $user_id );
	}
}
