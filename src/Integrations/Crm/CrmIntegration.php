<?php
/**
 * Hooks that queue CRM syncs.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Integrations\Crm;

use PaywallProjectAccess\Domain\GroupAccount;
use WP_User;

/**
 * Queues a CRM sync whenever something it writes changes: someone
 * subscribes, their status or level changes, they join or leave a group, a
 * group owner's access changes, they edit their name or email, or a payment
 * succeeds.
 *
 * Only registered when the CRM is switched on in settings.
 */
final class CrmIntegration {

	/**
	 * Constructor.
	 *
	 * @param CrmSync     $sync     CRM sync.
	 * @param CrmQueue    $queue    Sync queue.
	 * @param CrmBackfill $backfill Backfill runner.
	 * @param string      $synced_meta User meta that marks someone already in the CRM.
	 */
	public function __construct(
		private readonly CrmSync $sync,
		private readonly CrmQueue $queue,
		private readonly CrmBackfill $backfill,
		private readonly string $synced_meta
	) {}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		$this->queue->register();
		$this->backfill->register();

		add_action( 'ppaccess_subscriber_created', array( $this, 'queue_user' ), 30, 1 );
		add_action( 'ppaccess_free_level_claimed', array( $this, 'queue_user' ), 30, 1 );
		add_action( 'ppaccess_subscriber_level_changed', array( $this, 'queue_user' ), 30, 1 );
		add_action( 'ppaccess_subscriber_plan_changed', array( $this, 'queue_with_members' ), 30, 1 );
		add_action( 'ppaccess_subscriber_status_changed', array( $this, 'on_status_changed' ), 30, 3 );
		add_action( 'ppaccess_group_invitation_accepted', array( $this, 'queue_user' ), 30, 1 );
		add_action( 'ppaccess_group_member_added', array( $this, 'queue_user' ), 30, 1 );
		add_action( 'ppaccess_group_member_removed', array( $this, 'queue_user' ), 30, 1 );
		add_action( 'profile_update', array( $this, 'on_profile_update' ), 30, 1 );
		add_action( 'ppaccess_transaction_recorded', array( $this, 'on_transaction_recorded' ), 30, 2 );
	}

	/**
	 * Queue a sync for one user.
	 *
	 * @param int $user_id User ID.
	 * @return void
	 */
	public function queue_user( $user_id ): void {
		$this->queue->enqueue_contact( (int) $user_id );
	}

	/**
	 * Queue a successful payment, and its payer so they exist first.
	 *
	 * @param int                 $user_id     Payer.
	 * @param array<string,mixed> $transaction Transaction row.
	 * @return void
	 */
	public function on_transaction_recorded( $user_id, $transaction = array() ): void {
		if ( ! $this->sync->syncs_payments() || ! is_array( $transaction ) || 'succeeded' !== (string) ( $transaction['status'] ?? '' ) ) {
			return;
		}
		$this->queue->enqueue_contact( (int) $user_id );
		$this->queue->enqueue_payment( (int) ( $transaction['id'] ?? 0 ) );
	}

	/**
	 * Queue the user whose status changed, and the members of a group they own.
	 *
	 * @param int    $user_id    User ID.
	 * @param string $new_status New status.
	 * @param string $old_status Previous status.
	 * @return void
	 */
	public function on_status_changed( $user_id, $new_status = '', $old_status = '' ): void {
		if ( (string) $new_status === (string) $old_status ) {
			$this->queue->enqueue_contact( (int) $user_id );
			return;
		}
		$this->queue_with_members( (int) $user_id );
	}

	/**
	 * Queue a sync after a profile edit, but only for someone already in the
	 * CRM: editing a profile is not a reason to add anyone.
	 *
	 * @param int $user_id User ID.
	 * @return void
	 */
	public function on_profile_update( $user_id ): void {
		if ( '' !== (string) get_user_meta( (int) $user_id, $this->synced_meta, true ) ) {
			$this->queue->enqueue_contact( (int) $user_id );
		}
	}

	/**
	 * Queue a user, and every seated member of a group they own: members
	 * take the owner's access, and nothing else fires for them.
	 *
	 * @param int $user_id User ID.
	 * @return void
	 */
	public function queue_with_members( $user_id ): void {
		$user_id = (int) $user_id;
		$this->queue->enqueue_contact( $user_id );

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
				$this->queue->enqueue_contact( (int) $member->ID );
			}
		}
	}
}
