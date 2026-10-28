<?php
/**
 * Newsletter Glue integration bootstrap.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Integrations\NewsletterGlue;

use PaywallProjectAccess\Domain\GroupAccount;
use PaywallProjectAccess\Domain\Subscriber;
use WP_User;

/**
 * Queues a Newsletter Glue sync whenever something that the synced fields
 * describe changes: someone subscribes, their status, level or expiry
 * changes, they join or leave a group, a group owner's access changes, or
 * they edit their name or email.
 *
 * Only registered when the integration is switched on in settings.
 */
final class NewsletterGlueIntegration {

	/**
	 * Constructor.
	 *
	 * @param SyncQueue                 $queue       Sync queue.
	 * @param Backfill                  $backfill    Backfill runner.
	 * @param NewsletterPreferencesCard $card        My Account preferences card.
	 * @param NewsletterPreferences     $preferences My Account preferences.
	 */
	public function __construct(
		private readonly SyncQueue $queue,
		private readonly Backfill $backfill,
		private readonly NewsletterPreferencesCard $card,
		private readonly NewsletterPreferences $preferences
	) {}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		$this->queue->register();
		$this->backfill->register();
		$this->card->register();

		add_action( 'ppaccess_subscriber_created', array( $this, 'queue_user' ), 30, 1 );
		add_action( 'ppaccess_subscriber_level_changed', array( $this, 'queue_user' ), 30, 1 );
		// Plan switches by an admin or from Stripe go through
		// Subscriber::switch_level(), which fires only this action.
		add_action( 'ppaccess_subscriber_plan_changed', array( $this, 'on_plan_changed' ), 30, 1 );
		add_action( 'ppaccess_subscriber_status_changed', array( $this, 'on_status_changed' ), 30, 3 );
		add_action( 'ppaccess_group_invitation_accepted', array( $this, 'queue_user' ), 30, 1 );
		add_action( 'ppaccess_group_member_added', array( $this, 'queue_user' ), 30, 1 );
		add_action( 'ppaccess_group_member_removed', array( $this, 'queue_user' ), 30, 1 );
		add_action( 'profile_update', array( $this, 'on_profile_update' ), 30, 2 );

		// Expiry is written directly to user meta from many places (Stripe and
		// WooCommerce renewals, gifts, admin edits, imports), and a renewal of
		// an already-active subscriber changes nothing else, so no subscriber
		// action fires for it. Watch the meta itself.
		foreach ( array( 'added_user_meta', 'updated_user_meta', 'deleted_user_meta' ) as $hook ) {
			add_action( $hook, array( $this, 'on_user_meta_changed' ), 30, 3 );
		}
	}

	/**
	 * Queue a sync for one user.
	 *
	 * @param int $user_id User ID.
	 * @return void
	 */
	public function queue_user( $user_id ): void {
		$this->queue->enqueue( (int) $user_id );
	}

	/**
	 * Queue the user whose status changed, and every seated member of a group
	 * they own.
	 *
	 * @param int    $user_id    User ID.
	 * @param string $new_status New status.
	 * @param string $old_status Previous status.
	 * @return void
	 */
	public function on_status_changed( $user_id, $new_status = '', $old_status = '' ): void {
		if ( (string) $new_status === (string) $old_status ) {
			$this->queue->enqueue( (int) $user_id );
			return;
		}
		$this->queue_with_members( (int) $user_id );
	}

	/**
	 * Queue the user whose plan changed, and every seated member of a group
	 * they own — a member's level falls back to the owner's.
	 *
	 * @param int $user_id User ID.
	 * @return void
	 */
	public function on_plan_changed( $user_id ): void {
		$this->queue_with_members( (int) $user_id );
	}

	/**
	 * Queue a sync when someone's expiry date is set, changed or cleared.
	 *
	 * @param int|int[] $meta_id  Meta ID (an array of them for deletions).
	 * @param int       $user_id  User ID.
	 * @param string    $meta_key Meta key.
	 * @return void
	 */
	public function on_user_meta_changed( $meta_id, $user_id, $meta_key = '' ): void {
		if ( Subscriber::META_EXPIRES === (string) $meta_key ) {
			$this->queue_with_members( (int) $user_id );
		}
	}

	/**
	 * Queue a user, and every seated member of a group they own — members
	 * inherit the owner's access and expiry, and nothing else fires for them
	 * when those change.
	 *
	 * @param int $user_id User ID.
	 * @return void
	 */
	private function queue_with_members( int $user_id ): void {
		$this->queue->enqueue( $user_id );

		if ( GroupAccount::ROLE_OWNER !== (string) get_user_meta( $user_id, GroupAccount::USER_META_ROLE, true ) ) {
			return;
		}
		$group = GroupAccount::for_user( $user_id );
		if ( null === $group || $group->owner_id !== $user_id ) {
			return;
		}
		foreach ( $group->members() as $member ) {
			if ( $member instanceof WP_User && (int) $member->ID !== $user_id
				&& GroupAccount::MEMBER_STATUS_ACTIVE === (string) get_user_meta( $member->ID, GroupAccount::USER_META_STATUS, true ) ) {
				$this->queue->enqueue( (int) $member->ID );
			}
		}
	}

	/**
	 * Queue a sync after a profile edit, but only for someone already linked
	 * to a Newsletter Glue list: editing a profile is not a reason to add
	 * anyone to a list.
	 *
	 * A changed email also moves the account's subscriber on every linked
	 * list to the new address, so My Account still controls them.
	 *
	 * @param int          $user_id       User ID.
	 * @param WP_User|null $old_user_data The user before the edit.
	 * @return void
	 */
	public function on_profile_update( $user_id, $old_user_data = null ): void {
		$user_id = (int) $user_id;
		if ( array() === SubscriberLinks::all( $user_id ) ) {
			return;
		}
		$user = get_user_by( 'id', $user_id );
		if ( $user instanceof WP_User && $old_user_data instanceof WP_User && 0 !== strcasecmp( (string) $old_user_data->user_email, (string) $user->user_email ) ) {
			$this->preferences->follow_email_change( $user );
		}
		$this->queue->enqueue( $user_id );
	}
}
