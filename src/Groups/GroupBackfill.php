<?php
/**
 * Retroactively provision groups for subscribers already on a group-enabled level.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Groups;

use PaywallProjectAccess\Domain\GroupAccount;
use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Subscriptions\LevelRepository;

/**
 * Finds and provisions the groups an existing subscriber never got.
 *
 * Group provisioning is event-driven: it hangs off activation, subscriber
 * creation, and level changes, so it only ever fires at a moment in one
 * subscriber's lifecycle. Nothing listens for a *level* changing, which means
 * enabling "Group accounts" on a level people are already on leaves every one
 * of them without a group until their next renewal re-fires activation. This
 * closes that gap on demand.
 *
 * Preview and commit run the same query and the same per-subscriber decision,
 * so the count an admin approves is the count they get.
 *
 * @package PaywallProjectAccess
 */
final class GroupBackfill {

	/**
	 * Subscriber statuses that get a group by default.
	 *
	 * A group is only usable while its owner has access — members inherit it —
	 * so provisioning a lapsed owner creates a group nobody can use, whose
	 * seats can still be filled. Callers can opt into the wider set, but the
	 * default is the one that cannot produce that state.
	 */
	public const ACTIVE_STATUSES = array(
		Subscriber::STATUS_ACTIVE,
		Subscriber::STATUS_TRIALING,
		Subscriber::STATUS_PENDING_CANCEL,
	);

	/**
	 * Constructor.
	 *
	 * @param GroupService    $groups Group service.
	 * @param LevelRepository $levels Level repository.
	 */
	public function __construct(
		private readonly GroupService $groups,
		private readonly LevelRepository $levels
	) {}

	/**
	 * Levels that offer group accounts and so can be backfilled.
	 *
	 * @return array<int,\PaywallProjectAccess\Domain\Level>
	 */
	public function eligible_levels(): array {
		return array_values(
			array_filter(
				$this->levels->all(),
				static fn( $level ): bool => $level->group_accounts && $level->group_seats > 0
			)
		);
	}

	/**
	 * Subscribers on a level who hold no group.
	 *
	 * Excludes anyone already carrying group meta in either direction: an owner
	 * has their group, and a *member* of someone else's group must not be handed
	 * one of their own — they would stop inheriting the owner's access and start
	 * running a group off a subscription that is paying for a seat elsewhere.
	 *
	 * @param int  $level_id    Level to sweep.
	 * @param bool $active_only Restrict to statuses that currently grant access.
	 * @return array<int,int> User ids.
	 */
	public function candidates( int $level_id, bool $active_only = true ): array {
		$level = $this->levels->find( $level_id );
		if ( ! $level || ! $level->group_accounts || $level->group_seats < 1 ) {
			return array();
		}

		$meta_query = array(
			'relation' => 'AND',
			array(
				'key'   => Subscriber::META_LEVEL_ID,
				'value' => $level_id,
			),
			array(
				'key'     => GroupAccount::USER_META_GROUP_ID,
				'compare' => 'NOT EXISTS',
			),
		);
		if ( $active_only ) {
			$meta_query[] = array(
				'key'     => Subscriber::META_STATUS,
				'value'   => self::ACTIVE_STATUSES,
				'compare' => 'IN',
			);
		}

		$users = get_users(
			array(
				'fields' => 'ID',
				'number' => -1,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Admin-triggered one-off sweep over plugin-owned subscriber meta.
				'meta_query' => $meta_query,
			)
		);

		// NOT EXISTS covers the common case, but a removed member keeps a stale
		// group role, so re-check per user rather than trusting the query alone.
		return array_values(
			array_filter(
				array_map( 'intval', $users ),
				static fn( int $user_id ): bool => '' === (string) get_user_meta( $user_id, GroupAccount::USER_META_ROLE, true )
			)
		);
	}

	/**
	 * Report what a backfill would do, without writing anything.
	 *
	 * @param int  $level_id    Level to sweep.
	 * @param bool $active_only Restrict to statuses that currently grant access.
	 * @return array{level_name:string,seats:int,count:int,sample:array<int,string>}
	 */
	public function preview( int $level_id, bool $active_only = true ): array {
		$level      = $this->levels->find( $level_id );
		$candidates = $this->candidates( $level_id, $active_only );

		$sample = array();
		foreach ( array_slice( $candidates, 0, 10 ) as $user_id ) {
			$user = get_user_by( 'id', $user_id );
			if ( $user ) {
				$sample[] = (string) $user->user_email;
			}
		}

		return array(
			'level_name' => $level ? $level->name : '',
			'seats'      => $level ? (int) $level->group_seats : 0,
			'count'      => count( $candidates ),
			'sample'     => $sample,
		);
	}

	/**
	 * Create the missing groups.
	 *
	 * create_group() returns any existing group rather than duplicating, so a
	 * repeated run is safe — it is how the automated path stays idempotent too.
	 *
	 * @param int  $level_id    Level to sweep.
	 * @param bool $active_only Restrict to statuses that currently grant access.
	 * @return array{created:int,failed:int}
	 */
	public function run( int $level_id, bool $active_only = true ): array {
		$level = $this->levels->find( $level_id );
		if ( ! $level ) {
			return array(
				'created' => 0,
				'failed'  => 0,
			);
		}

		$created = 0;
		$failed  = 0;
		foreach ( $this->candidates( $level_id, $active_only ) as $user_id ) {
			$user = get_user_by( 'id', $user_id );
			if ( ! $user ) {
				++$failed;
				continue;
			}
			try {
				$this->groups->create_group(
					$user_id,
					'' !== (string) $user->display_name ? $user->display_name : (string) $user->user_email,
					$level_id,
					(int) $level->group_seats
				);
				++$created;
			} catch ( \Throwable $e ) {
				unset( $e );
				++$failed;
			}
		}

		return array(
			'created' => $created,
			'failed'  => $failed,
		);
	}
}
