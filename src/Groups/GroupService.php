<?php
/**
 * Group account service — business logic for creating and managing groups.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Groups;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are escaped at their presentation boundaries.

use PaywallProjectAccess\Domain\GroupAccount;
use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Emails\EmailService;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Subscriptions\SubscriptionService;
use PaywallProjectAccess\Support\OperationException;

/**
 * Handles group account creation, member management, and access grants.
 *
 * @package PaywallProjectAccess
 */
final class GroupService {

	/**
	 * Constructor.
	 *
	 * @param GroupRepository     $repository Group repository.
	 * @param EmailService        $emails     Email service.
	 * @param LevelRepository     $levels     Level repository.
	 * @param SubscriptionService $subscriptions Subscription service.
	 */
	public function __construct(
		private readonly GroupRepository $repository,
		private readonly EmailService $emails,
		private readonly LevelRepository $levels,
		private readonly SubscriptionService $subscriptions,
	) {}

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'init', array( $this->repository, 'register_post_type' ) );
		// Fire after confirmed payment — recurring and one-time paths both covered.
		add_action( 'ppaccess_subscription_activated', array( $this, 'maybe_create_group_on_activation' ), 20, 2 );
		add_action( 'ppaccess_payment_one_time_completed', array( $this, 'maybe_create_group_on_activation' ), 20, 2 );
		// Also catch free-level or admin-created subscribers.
		add_action( 'ppaccess_subscriber_created', array( $this, 'maybe_create_group_on_subscribe' ), 20, 2 );
		// Handle plan switches — dissolve or resize the group as needed.
		// ppaccess_subscriber_level_changed covers direct subscription swaps.
		// ppaccess_subscription_activated also covers the fresh-checkout path (e.g.
		// switching to a trial plan cancels the old sub and starts a new Stripe
		// Checkout session, so level_changed never fires for the old plan owner).
		add_action( 'ppaccess_subscriber_level_changed', array( $this, 'handle_plan_switch' ), 20, 2 );
		add_action( 'ppaccess_subscription_activated', array( $this, 'handle_plan_switch' ), 25, 2 );
	}

	/**
	 * Create a group after a confirmed paid subscription activation.
	 *
	 * @param int $user_id  User ID.
	 * @param int $level_id Level ID.
	 * @return void
	 */
	public function maybe_create_group_on_activation( int $user_id, int $level_id ): void {
		$this->maybe_provision_group( $user_id, $level_id );
	}

	/**
	 * Automatically create a group when a subscriber signs up for a group-enabled level.
	 *
	 * @param int   $user_id User ID.
	 * @param array $context Context array (may include level_id).
	 * @return void
	 */
	public function maybe_create_group_on_subscribe( int $user_id, array $context = array() ): void {
		$level_id = (int) ( $context['level_id'] ?? (int) get_user_meta( $user_id, Subscriber::META_LEVEL_ID, true ) );
		if ( ! $level_id ) {
			return;
		}

		$this->maybe_provision_group( $user_id, $level_id );
	}

	/**
	 * Provision a group for a user on a group-enabled level if one doesn't already exist.
	 *
	 * @param int $user_id  User ID.
	 * @param int $level_id Level ID.
	 * @return void
	 */
	private function maybe_provision_group( int $user_id, int $level_id ): void {
		$level = $this->levels->find( $level_id );
		if ( ! $level || ! $level->group_accounts || $level->group_seats < 1 ) {
			return;
		}

		$user = get_user_by( 'id', $user_id );
		if ( ! $user ) {
			return;
		}

		try {
			$this->create_group(
				$user_id,
				'' !== (string) $user->display_name ? $user->display_name : $user->user_email,
				$level_id,
				$level->group_seats
			);
		} catch ( OperationException $e ) {
			// Group already exists or failed — not fatal for the activation flow.
			unset( $e );
		}
	}

	/**
	 * Create a new group for an owner after they purchase a group-enabled level.
	 *
	 * @param int    $owner_id Owner user ID.
	 * @param string $name     Group name.
	 * @param int    $level_id Subscription level ID.
	 * @param int    $seats    Number of seats.
	 * @return GroupAccount
	 * @throws OperationException When creation fails.
	 */
	public function create_group( int $owner_id, string $name, int $level_id, int $seats ): GroupAccount {
		$existing_id = (int) get_user_meta( $owner_id, GroupAccount::USER_META_GROUP_ID, true );
		if ( $existing_id ) {
			$existing = GroupAccount::find( $existing_id );
			if ( $existing ) {
				return $existing;
			}
		}

		$group_id = $this->repository->create( $name, $owner_id, $level_id, $seats );
		if ( ! $group_id ) {
			throw new OperationException( __( 'Failed to create group account.', 'paywallproject' ) );
		}

		$this->set_owner( $group_id, $owner_id );

		do_action( 'ppaccess_group_created', $group_id, $owner_id );

		$group = GroupAccount::find( $group_id );
		if ( ! $group ) {
			throw new OperationException( __( 'Failed to load group account after creation.', 'paywallproject' ) );
		}
		return $group;
	}

	/**
	 * Add a member to a group by email. Creates a WP user if one doesn't exist.
	 *
	 * @param GroupAccount $group Group.
	 * @param int          $owner_id Owner user ID (must be group owner).
	 * @param string       $email    Member email.
	 * @param string       $first_name First name.
	 * @param string       $last_name  Last name.
	 * @param bool         $send_invite Whether to email an invitation.
	 * @return void
	 * @throws OperationException When the operation is not permitted.
	 */
	public function add_member( GroupAccount $group, int $owner_id, string $email, string $first_name, string $last_name, bool $send_invite = true ): void {
		if ( get_user_meta( $owner_id, GroupAccount::USER_META_ROLE, true ) !== GroupAccount::ROLE_OWNER ) {
			throw new OperationException( __( 'Only the group owner can add members.', 'paywallproject' ) );
		}

		if ( ! $group->has_open_seats() ) {
			throw new OperationException( __( 'No seats available in this group.', 'paywallproject' ) );
		}

		$user = get_user_by( 'email', $email );
		if ( $user ) {
			$user_id = $user->ID;
		} else {
			$user_id = wp_insert_user(
				array(
					'user_login' => $email,
					'user_email' => $email,
					'first_name' => $first_name,
					'last_name'  => $last_name,
					'user_pass'  => wp_generate_password(),
				)
			);
			if ( is_wp_error( $user_id ) ) {
				throw new OperationException( $user_id->get_error_message() );
			}
		}

		$status = $send_invite ? GroupAccount::MEMBER_STATUS_PENDING : GroupAccount::MEMBER_STATUS_ACTIVE;

		update_user_meta( $user_id, GroupAccount::USER_META_GROUP_ID, $group->id );
		update_user_meta( $user_id, GroupAccount::USER_META_ROLE, GroupAccount::ROLE_MEMBER );
		update_user_meta( $user_id, GroupAccount::USER_META_STATUS, $status );
		update_user_meta( $user_id, GroupAccount::USER_META_ADDED, time() );

		if ( $send_invite ) {
			update_user_meta( $user_id, GroupAccount::USER_META_INVITE_KEY, bin2hex( random_bytes( 16 ) ) );
			$invite_key = (string) get_user_meta( $user_id, GroupAccount::USER_META_INVITE_KEY, true );

			$this->emails->send(
				'group_invitation',
				$email,
				array(
					'group_name' => $group->name,
					'invite_url' => add_query_arg(
						array(
							'ppaccess_group_accept' => $invite_key,
							'user_id'               => $user_id,
						),
						home_url( '/' )
					),
					'first_name' => '' !== $first_name ? $first_name : $email,
					'site_name'  => get_bloginfo( 'name' ),
				),
				$user_id
			);
		}

		do_action( 'ppaccess_group_member_added', $user_id, $group->id );
	}

	/**
	 * Handle a subscriber changing to a different level.
	 *
	 * @param int $user_id      Subscriber user ID.
	 * @param int $new_level_id New level ID.
	 * @return void
	 */
	public function handle_plan_switch( int $user_id, int $new_level_id ): void {
		$new_level = $this->levels->find( $new_level_id );
		$group     = GroupAccount::for_user( $user_id );

		if ( ! $new_level || ! $new_level->group_accounts || $new_level->group_seats < 1 ) {
			// New plan has no group access — dissolve the group if one exists.
			if ( $group ) {
				foreach ( $group->members() as $member ) {
					delete_user_meta( $member->ID, GroupAccount::USER_META_GROUP_ID );
					delete_user_meta( $member->ID, GroupAccount::USER_META_ROLE );
					update_user_meta( $member->ID, GroupAccount::USER_META_STATUS, GroupAccount::MEMBER_STATUS_REMOVED );
					delete_user_meta( $member->ID, GroupAccount::USER_META_ADDED );
					delete_user_meta( $member->ID, GroupAccount::USER_META_INVITE_KEY );
				}
				delete_user_meta( $user_id, GroupAccount::USER_META_GROUP_ID );
				delete_user_meta( $user_id, GroupAccount::USER_META_ROLE );
				$this->repository->delete( $group->id );
			}

			// Also clear legacy group meta from the old standalone plugin so a user
			// who was created under that schema loses group owner/member access too.
			delete_user_meta( $user_id, '_leaky_paywall_group_owner' );
			delete_user_meta( $user_id, '_leaky_paywall_group_member' );

			return;
		}

		if ( $group ) {
			// Group exists — just update the seat count.
			$this->repository->update_seats( $group->id, $new_level->group_seats );
		} else {
			// Switching to a group-enabled plan with no existing group — provision one.
			$this->maybe_provision_group( $user_id, $new_level_id );
		}
	}

	/**
	 * Remove a member from a group.
	 *
	 * @param GroupAccount $group    Group.
	 * @param int          $owner_id Owner user ID.
	 * @param int          $user_id  Member user ID to remove.
	 * @return void
	 * @throws OperationException When the operation is not permitted.
	 */
	public function remove_member( GroupAccount $group, int $owner_id, int $user_id ): void {
		if ( get_user_meta( $owner_id, GroupAccount::USER_META_ROLE, true ) !== GroupAccount::ROLE_OWNER ) {
			throw new OperationException( __( 'Only the group owner can remove members.', 'paywallproject' ) );
		}

		if ( $user_id === $owner_id ) {
			throw new OperationException( __( 'The group owner cannot be removed.', 'paywallproject' ) );
		}

		$previous_status = (string) get_user_meta( $user_id, GroupAccount::USER_META_STATUS, true );

		update_user_meta( $user_id, GroupAccount::USER_META_STATUS, GroupAccount::MEMBER_STATUS_REMOVED );
		delete_user_meta( $user_id, GroupAccount::USER_META_GROUP_ID );
		delete_user_meta( $user_id, GroupAccount::USER_META_ROLE );

		$user = get_user_by( 'id', $user_id );
		if ( $user ) {
			$this->emails->send(
				'group_removal',
				$user->user_email,
				array(
					'group_name' => $group->name,
					'first_name' => $user->first_name,
					'site_name'  => get_bloginfo( 'name' ),
				),
				$user_id
			);
		}

		do_action( 'ppaccess_group_member_removed', $user_id, $group->id, $previous_status );
	}

	/**
	 * Accept a group invitation via invite key.
	 *
	 * @param int    $user_id    User ID.
	 * @param string $invite_key Invite key.
	 * @return bool
	 */
	public function accept_invitation( int $user_id, string $invite_key ): bool {
		$stored_key = (string) get_user_meta( $user_id, GroupAccount::USER_META_INVITE_KEY, true );
		if ( '' === $stored_key || ! hash_equals( $stored_key, $invite_key ) ) {
			return false;
		}

		// Belt-and-braces idempotence: if this user is already an active member,
		// there's nothing to cancel — an earlier acceptance already handled it.
		$already_active = GroupAccount::MEMBER_STATUS_ACTIVE === (string) get_user_meta( $user_id, GroupAccount::USER_META_STATUS, true );

		// The invite must point at a group that still exists and is active.
		// After a group is dissolved the stored group id can dangle, and we must
		// not cancel a subscription on the strength of a stale invite.
		$group = GroupAccount::for_user( $user_id );
		if ( null === $group ) {
			return false;
		}
		$group_post = get_post( $group->id );
		if ( ! $group_post || 'publish' !== (string) $group_post->post_status ) {
			return false;
		}

		// A user who already owns a group is themselves the paying subscriber
		// funding that group. Cancelling their subscription here would orphan
		// their own group (members keep access with no active subscription
		// behind them). Skip the cancel for owners — joining still proceeds.
		$owns_group = null !== $this->group_owned_by( $user_id );

		// The member now gets access through the group, so clear the personal
		// record they arrived with. Three cases, and they do not overlap:
		// 1. A paid Stripe subscription would keep billing them — redundant now
		// the group covers their access.
		// 2. A free (or manual/complimentary) level leaves them locally active,
		// which the RestrictionEngine reads as "has their own access" and so
		// never inherits the group owner's level — the member joins a paid
		// group but stays gated at their free tier. Cancelling clears their
		// expiry so is_active() is false and group inheritance takes over.
		// 3. A past_due subscriber has no access left to clear, but their Stripe
		// subscription is still live with an invoice in retry. This case is
		// why the condition is not is_active() alone: gating on it skipped
		// exactly these people, so they joined a group and Stripe carried on
		// charging them. Nothing cancelled, so no customer.subscription.deleted
		// arrived, so WebhookHandler never voided the invoice either.
		// cancel() skips the Stripe call when there's no subscription id, so it's
		// safe for a free level. A failed paid cancellation must leave membership
		// pending and the invite retryable; joining anyway recreates the exact
		// double-billing state this guard is intended to prevent.
		if ( ! $already_active && ! $owns_group ) {
			$subscriber = Subscriber::for_user( $user_id );
			if ( $subscriber && ( $subscriber->is_active() || '' !== $subscriber->subscription_id() ) ) {
				try {
					$this->subscriptions->cancel( $user_id, false );
				} catch ( \Throwable $e ) {
					error_log( 'ppaccess: failed to cancel personal subscription on group invite acceptance — ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
					return false;
				}
			}
		} elseif ( $owns_group ) {
			error_log( sprintf( 'ppaccess: user %d owns a group; skipping personal subscription cancel on group invite acceptance to avoid orphaning their group.', $user_id ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}

		// Consume the single-use key only after the group was validated and any
		// personal subscription was successfully cancelled. Failures above leave
		// the invitation usable for a safe retry.
		delete_user_meta( $user_id, GroupAccount::USER_META_INVITE_KEY );
		update_user_meta( $user_id, GroupAccount::USER_META_STATUS, GroupAccount::MEMBER_STATUS_ACTIVE );

		// Pass the member's context so listeners (e.g. the webhook dispatcher)
		// can report the new member with the group's level. The member inherits
		// the group owner's level for access.
		$context = array( 'source' => 'group_invite' );
		if ( null !== $group ) {
			$context['group_owner_id'] = $group->owner_id;
			$owner_subscriber          = Subscriber::for_user( $group->owner_id );
			if ( $owner_subscriber ) {
				$context['level_id'] = $owner_subscriber->level_id();
			}
		}
		do_action( 'ppaccess_group_invitation_accepted', $user_id, $context );
		return true;
	}

	/**
	 * Find the group a user owns, if any, using the authoritative owner meta on
	 * the group post itself. Not the user's own group role/id meta, which the
	 * invite flow overwrites when the owner is added as a member elsewhere.
	 *
	 * @param int $user_id User ID.
	 * @return GroupAccount|null
	 */
	private function group_owned_by( int $user_id ): ?GroupAccount {
		$posts = get_posts(
			array(
				'post_type'      => GroupAccount::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_key'       => GroupAccount::META_OWNER_ID, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Authoritative ownership lookup.
				'meta_value'     => $user_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Required owner match.
			)
		);

		if ( empty( $posts ) ) {
			return null;
		}

		return GroupAccount::find( (int) $posts[0] );
	}

	/**
	 * Resend the invitation email to a pending member.
	 *
	 * @param GroupAccount $group   Group.
	 * @param int          $user_id Member user ID.
	 * @return void
	 */
	public function resend_invitation( GroupAccount $group, int $user_id ): void {
		$user = get_user_by( 'id', $user_id );
		if ( ! $user ) {
			return;
		}

		$invite_key = (string) get_user_meta( $user_id, GroupAccount::USER_META_INVITE_KEY, true );

		$this->emails->send(
			'group_invitation',
			$user->user_email,
			array(
				'group_name' => $group->name,
				'invite_url' => add_query_arg(
					array(
						'ppaccess_group_accept' => $invite_key,
						'user_id'               => $user_id,
					),
					home_url( '/' )
				),
				'first_name' => $user->first_name,
				'site_name'  => get_bloginfo( 'name' ),
			),
			$user_id
		);
	}

	/**
	 * Set a user as the group owner.
	 *
	 * @param int $group_id Group post ID.
	 * @param int $user_id  User ID.
	 * @return void
	 */
	private function set_owner( int $group_id, int $user_id ): void {
		update_user_meta( $user_id, GroupAccount::USER_META_GROUP_ID, $group_id );
		update_user_meta( $user_id, GroupAccount::USER_META_ROLE, GroupAccount::ROLE_OWNER );
		update_user_meta( $user_id, GroupAccount::USER_META_STATUS, GroupAccount::MEMBER_STATUS_ACTIVE );
		update_user_meta( $user_id, GroupAccount::USER_META_ADDED, time() );
	}
}
