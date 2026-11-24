<?php
/**
 * Find subscribers who are active here but whose Stripe subscription ended.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Subscriptions;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Batched keyset scan over plugin-owned user meta; every value goes through prepare().

use PaywallProjectAccess\Domain\GroupAccount;
use PaywallProjectAccess\Domain\Level;
use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Gateways\Stripe\StripeGateway;
use PaywallProjectAccess\Gateways\Stripe\SubscriptionEnded;
use PaywallProjectAccess\Support\ActorContext;
use PaywallProjectAccess\Support\AuditLog;

/**
 * Compare each locally live subscriber with Stripe, read-only, and on request
 * apply the change a `customer.subscription.deleted` webhook would have made.
 *
 * The usual cause is an account imported from Leaky Paywall whose subscription
 * was canceled in Stripe while Leaky Paywall's webhook endpoint was gone, so
 * nothing ever told this site.
 *
 * Stripe is only ever read. Applying goes through {@see SubscriptionEnded},
 * the webhook's own path, and records the previous state so a run can be
 * undone.
 */
final class StripeStatusReconciler {

	public const MISMATCH_CANCELED  = 'mismatch_canceled';
	public const MISMATCH_NO_ACTIVE = 'mismatch_no_active';
	public const DIFFERENT_SUB      = 'different_subscription';
	public const OK                 = 'ok';
	public const SKIP               = 'skip';
	public const ERROR              = 'error';

	/**
	 * Local statuses that grant, or claim, a live subscription.
	 */
	public const LOCAL_STATUSES = array(
		Subscriber::STATUS_ACTIVE,
		Subscriber::STATUS_TRIALING,
		Subscriber::STATUS_PENDING_CANCEL,
		Subscriber::STATUS_PAST_DUE,
	);

	/**
	 * Stripe statuses for a subscription that is still running.
	 *
	 * `incomplete` is a first payment still settling (ACH takes days) and
	 * `paused` can be resumed, so neither is treated as ended.
	 */
	private const STRIPE_LIVE = array( 'active', 'trialing', 'past_due', 'incomplete', 'paused' );

	/**
	 * Stripe statuses for a subscription that will never bill again. The
	 * webhook cancels on `unpaid` too.
	 */
	private const STRIPE_ENDED = array( 'canceled', 'incomplete_expired', 'unpaid' );

	public const RUNS_OPTION        = 'ppaccess_stripe_status_runs';
	private const RUN_OPTION        = 'ppaccess_stripe_status_run_';
	private const MAX_RUNS          = 20;
	private const MAX_ATTEMPTS      = 4;
	private const MAX_LIST_PAGES    = 20;
	private const STATUS_SOURCE     = 'reconcile';
	private const UNDO_SOURCE       = 'reconcile_undo';
	private const AUDIT_OPERATION   = 'reconcile_stripe_status';
	private const SUPPRESS_PRIORITY = PHP_INT_MAX;

	/**
	 * Levels by ID, loaded once.
	 *
	 * @var array<int,Level>|null
	 */
	private ?array $levels = null;

	/**
	 * Constructor.
	 *
	 * @param StripeGateway   $stripe     Stripe gateway, used for reads only.
	 * @param AuditLog        $audit      Audit log.
	 * @param LevelRepository $level_repo Levels.
	 * @param int             $backoff_ms  First wait after a Stripe rate limit; doubles each retry.
	 * @param float           $time_budget Seconds a batch may spend before it stops and
	 *                                     hands the rest back; at least one subscriber always runs.
	 */
	public function __construct(
		private readonly StripeGateway $stripe,
		private readonly AuditLog $audit,
		private readonly LevelRepository $level_repo,
		private readonly int $backoff_ms = 1000,
		private readonly float $time_budget = 15.0
	) {}

	/**
	 * Whether a batch that started at `$started` has used its time.
	 *
	 * @param float $started microtime( true ) at the start.
	 * @return bool
	 */
	private function out_of_time( float $started ): bool {
		return microtime( true ) - $started >= $this->time_budget;
	}

	/**
	 * Scan the next batch of locally live subscribers.
	 *
	 * Keyset-paged by user ID, so a batch is cheap however far in it starts,
	 * and a subscriber canceled mid-scan can't shift the pages.
	 *
	 * @param int $after_user_id Last user ID of the previous batch, or 0.
	 * @param int $limit         Subscribers per batch.
	 * Stops early when the time budget runs out; `next_after` then points at
	 * the last subscriber scanned, so the next call carries on from there.
	 *
	 * @return array{rows:list<array<string,mixed>>,next_after:int,done:bool,total:int}
	 */
	public function scan_batch( int $after_user_id, int $limit ): array {
		global $wpdb;
		$started = microtime( true );
		$limit   = max( 1, min( 100, $limit ) );
		$ids     = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT user_id FROM %i WHERE meta_key = %s AND meta_value IN ( %s, %s, %s, %s ) AND user_id > %d ORDER BY user_id ASC LIMIT %d',
				$wpdb->usermeta,
				Subscriber::META_STATUS,
				Subscriber::STATUS_ACTIVE,
				Subscriber::STATUS_TRIALING,
				Subscriber::STATUS_PENDING_CANCEL,
				Subscriber::STATUS_PAST_DUE,
				$after_user_id,
				$limit
			)
		);
		$total   = 0 === $after_user_id ? $this->count_candidates() : 0;

		$rows    = array();
		$last    = $after_user_id;
		$stopped = false;
		foreach ( (array) $ids as $id ) {
			if ( ! empty( $rows ) && $this->out_of_time( $started ) ) {
				$stopped = true;
				break;
			}
			$last   = (int) $id;
			$rows[] = $this->scan_user( $last );
		}
		return array(
			'rows'       => $rows,
			'next_after' => $last,
			'done'       => ! $stopped && count( (array) $ids ) < $limit,
			'total'      => $total,
		);
	}

	/**
	 * Count the subscribers a full scan visits.
	 *
	 * @return int
	 */
	public function count_candidates(): int {
		global $wpdb;
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE meta_key = %s AND meta_value IN ( %s, %s, %s, %s )',
				$wpdb->usermeta,
				Subscriber::META_STATUS,
				Subscriber::STATUS_ACTIVE,
				Subscriber::STATUS_TRIALING,
				Subscriber::STATUS_PENDING_CANCEL,
				Subscriber::STATUS_PAST_DUE
			)
		);
	}

	/**
	 * Compare one subscriber with Stripe.
	 *
	 * @param int $user_id Subscriber.
	 * @return array<string,mixed> Report row.
	 */
	public function scan_user( int $user_id ): array {
		$local    = $this->local_state( $user_id );
		$verdict  = self::classify( $local, $this->needs_stripe( $local ) ? $this->fetch_remote( $local ) : array(), time() );
		$sub_id   = (string) ( $verdict['stripe_subscription'] ?? '' );
		$customer = (string) $local['customer_id'];
		if ( '' === $customer ) {
			$customer = (string) ( $verdict['stripe_customer'] ?? '' );
		}
		return array_merge(
			array(
				'user_id'       => $user_id,
				'email'         => $local['email'],
				'level'         => $local['level_name'],
				'local_status'  => $local['status'],
				'local_expires' => $local['expires'],
				'customer_id'   => $customer,
				'dashboard_url' => $this->dashboard_url( '' !== $sub_id ? 'subscriptions/' . $sub_id : ( '' !== $customer ? 'customers/' . $customer : '' ) ),
			),
			$verdict
		);
	}

	/**
	 * Decide what one subscriber's Stripe state means. Pure, so every edge
	 * case can be tested without Stripe.
	 *
	 * @param array<string,mixed> $local  From local_state().
	 * @param array<string,mixed> $remote From fetch_remote(): `subscription` (object or null),
	 *                                    `subscription_missing`, `customer_subscriptions` (list or
	 *                                    null), `customer_missing`, `error`.
	 * @param int                 $now    Current time.
	 * @return array<string,mixed> `class`, `reason`, `stripe_status`, `stripe_subscription`,
	 *                             `canceled_at`, `ended_at`, `proposed_expires`, `action`.
	 */
	public static function classify( array $local, array $remote, int $now ): array {
		$verdict = array(
			'class'               => self::SKIP,
			'reason'              => '',
			'stripe_status'       => '',
			'stripe_subscription' => (string) ( $local['subscription_id'] ?? '' ),
			'canceled_at'         => 0,
			'ended_at'            => 0,
			'proposed_expires'    => null,
			'action'              => 'none',
		);

		$skip = self::skip_reason( $local );
		if ( null !== $skip ) {
			$verdict['reason'] = $skip;
			return $verdict;
		}
		if ( ! empty( $remote['error'] ) ) {
			$verdict['class']  = self::ERROR;
			$verdict['reason'] = (string) $remote['error'];
			return $verdict;
		}

		$stored_id    = (string) $local['subscription_id'];
		$subscription = is_array( $remote['subscription'] ?? null ) ? $remote['subscription'] : null;
		if ( null !== $subscription ) {
			$verdict['stripe_customer'] = self::customer_of( $subscription );
		}
		$others = is_array( $remote['customer_subscriptions'] ?? null ) ? $remote['customer_subscriptions'] : array();

		if ( '' !== $stored_id ) {
			if ( null !== $subscription ) {
				$status                   = (string) ( $subscription['status'] ?? '' );
				$verdict['stripe_status'] = $status;
				$verdict['canceled_at']   = (int) ( $subscription['canceled_at'] ?? 0 );
				$verdict['ended_at']      = (int) ( $subscription['ended_at'] ?? 0 );
				if ( ! in_array( $status, self::STRIPE_ENDED, true ) ) {
					$verdict['class']  = self::OK;
					$verdict['reason'] = in_array( $status, self::STRIPE_LIVE, true ) ? 'stripe_live' : 'stripe_status_unknown';
					return $verdict;
				}
			} elseif ( ! empty( $remote['subscription_missing'] ) ) {
				$verdict['stripe_status'] = 'deleted';
			} else {
				$verdict['class']  = self::ERROR;
				$verdict['reason'] = 'stripe_unreadable';
				return $verdict;
			}
		} elseif ( ! empty( $remote['customer_missing'] ) ) {
			$verdict['stripe_status'] = 'customer_deleted';
		}

		// The stored subscription ended (or there isn't one). Any other live
		// subscription on the customer means this person is still paying —
		// possibly through a Leaky Paywall price this site doesn't know — so
		// it is never a mismatch.
		foreach ( $others as $other ) {
			$other_id = (string) ( $other['id'] ?? '' );
			if ( $other_id !== $stored_id && in_array( (string) ( $other['status'] ?? '' ), self::STRIPE_LIVE, true ) ) {
				$verdict['class']             = self::DIFFERENT_SUB;
				$verdict['reason']            = 'other_subscription_live';
				$verdict['stripe_status']     = (string) ( $other['status'] ?? '' );
				$verdict['live_subscription'] = $other_id;
				return $verdict;
			}
		}

		if ( '' === $stored_id ) {
			if ( empty( $remote['customer_missing'] ) ) {
				$verdict['stripe_status'] = empty( $others ) ? 'no_subscriptions' : 'none_live';
			}
			foreach ( $others as $other ) {
				$verdict['ended_at'] = max( $verdict['ended_at'], (int) ( $other['ended_at'] ?? 0 ) );
			}
			$verdict['class'] = self::MISMATCH_NO_ACTIVE;
		} else {
			$verdict['class'] = self::MISMATCH_CANCELED;
		}
		$verdict['reason']           = $verdict['stripe_status'];
		$verdict['action']           = 'mark_canceled';
		$verdict['proposed_expires'] = self::proposed_expires( $verdict['class'], (int) $local['expires'], $verdict['ended_at'], $now );
		return $verdict;
	}

	/**
	 * Why a subscriber is out of scope, or null when Stripe should be asked.
	 *
	 * @param array<string,mixed> $local From local_state().
	 * @return string|null
	 */
	private static function skip_reason( array $local ): ?string {
		if ( ! in_array( (string) $local['status'], self::LOCAL_STATUSES, true ) ) {
			return 'not_live_locally';
		}
		if ( 'woocommerce' === strtolower( trim( (string) $local['gateway'] ) ) ) {
			return 'woocommerce';
		}
		if ( GroupAccount::ROLE_MEMBER === (string) $local['group_role'] ) {
			return 'group_member';
		}
		$has_sub      = '' !== (string) $local['subscription_id'];
		$has_customer = '' !== (string) $local['customer_id'];
		if ( ! $has_sub && ! $has_customer ) {
			return 'no_stripe_ids';
		}
		if ( ! $has_sub && (int) $local['gift_id'] > 0 ) {
			return 'gift';
		}
		if ( true !== $local['level_recurring'] ) {
			// One-time, lifetime and unknown levels have no subscription to
			// lose. A stored subscription ID here is left over from an earlier
			// level (switching level keeps it), so it says nothing about the
			// access the reader holds now.
			return null === $local['level_recurring'] ? 'unknown_level' : 'non_recurring_level';
		}
		return null;
	}

	/**
	 * The expiry to write alongside the cancel, or null to leave it.
	 *
	 * A stored subscription's expiry is the Stripe period, kept by webhooks,
	 * so it moves to when Stripe ended it. Without one, a future expiry may
	 * have been set by hand, so it stays and the canceled subscriber keeps
	 * access until then, as any canceled subscriber with a future expiry does.
	 *
	 * @param string $kind     Classification.
	 * @param int    $expires  Local expiry, 0 for never.
	 * @param int    $ended_at Stripe's end time, 0 when unknown.
	 * @param int    $now      Current time.
	 * @return int|null
	 */
	private static function proposed_expires( string $kind, int $expires, int $ended_at, int $now ): ?int {
		$end = $ended_at > 0 && $ended_at <= $now ? $ended_at : 0;
		if ( self::MISMATCH_NO_ACTIVE === $kind ) {
			return 0 === $expires && $end > 0 ? $end : null;
		}
		// A deleted subscription leaves no end date; the reconcile is when
		// this site learns of it.
		$end = $end > 0 ? $end : ( $ended_at > $now ? 0 : $now );
		if ( 0 === $end ) {
			// Not ended yet: canceled at period end, which leaves expiry alone.
			return null;
		}
		return ( 0 === $expires || $expires > $end ) ? $end : null;
	}

	/**
	 * Mark selected mismatched subscribers canceled.
	 *
	 * Each one is re-read from Stripe first, so a stale scan can't cancel
	 * someone who resubscribed since, and running the same selection twice
	 * changes nothing the second time. No email goes out.
	 *
	 * Each subscriber's undo snapshot is saved before they change, so a
	 * request killed part way through still leaves an undoable run. When the
	 * time budget runs out, the rest are left for the caller to send again:
	 * they are the IDs after the last result.
	 *
	 * @param string       $run_id   Run to record against.
	 * @param int[]        $user_ids Subscribers.
	 * @param ActorContext $actor    Who applies.
	 * @return list<array<string,mixed>> Scan row plus `outcome`, in the order given.
	 * @throws \Throwable AuditUnavailableException when a change can't be recorded; nothing for that subscriber changes.
	 */
	public function apply( string $run_id, array $user_ids, ActorContext $actor ): array {
		$started = microtime( true );
		$run     = $this->run_snapshots( $run_id );
		$results = array();
		$this->suppress_emails( true );
		try {
			foreach ( $user_ids as $user_id ) {
				if ( ! empty( $results ) && $this->out_of_time( $started ) ) {
					break;
				}
				$row            = $this->scan_user( (int) $user_id );
				$row['outcome'] = $this->apply_row( $row, $run_id, $actor, $run );
				$results[]      = $row;
			}
		} finally {
			$this->suppress_emails( false );
			$this->save_run( $run_id, $run, $actor );
		}
		return $results;
	}

	/**
	 * Apply the cancel to one scanned row.
	 *
	 * @param array<string,mixed>            $row    Fresh scan row.
	 * @param string                         $run_id Run.
	 * @param ActorContext                   $actor  Who applies.
	 * @param array<int,array<string,mixed>> $run    Run snapshots, by user ID.
	 * @return string Outcome.
	 * @throws \Throwable See apply().
	 */
	private function apply_row( array $row, string $run_id, ActorContext $actor, array &$run ): string {
		if ( ! in_array( $row['class'], array( self::MISMATCH_CANCELED, self::MISMATCH_NO_ACTIVE ), true ) ) {
			return 'skipped_' . $row['class'];
		}
		$user_id     = (int) $row['user_id'];
		$expires     = (int) $row['local_expires'];
		$new_expires = $row['proposed_expires'];
		$previous    = $run[ $user_id ] ?? null;
		// Saved before the change: undo only restores a subscriber who is
		// still canceled with this expiry, so a snapshot for a change that
		// never happened is harmless, while a change with no snapshot can't
		// be undone.
		$run[ $user_id ] = array(
			'status'      => (string) $row['local_status'],
			'expires'     => $expires,
			'new_expires' => null !== $new_expires ? (int) $new_expires : $expires,
			'undone'      => false,
		);
		$this->save_run( $run_id, $run, $actor );
		$key = $this->audit->begin(
			$actor,
			'subscriber',
			(string) $user_id,
			array(
				'run_id'              => $run_id,
				'class'               => $row['class'],
				'stripe_subscription' => $row['stripe_subscription'],
				'stripe_status'       => $row['stripe_status'],
				'status_from'         => $row['local_status'],
				'expires_from'        => $expires,
				'expires_to'          => $new_expires ?? $expires,
			),
			$this->stripe->mode()
		);
		try {
			$outcome = SubscriptionEnded::apply( $user_id, (string) $row['stripe_subscription'], self::STATUS_SOURCE, self::MISMATCH_NO_ACTIVE === $row['class'] );
			if ( SubscriptionEnded::CANCELED === $outcome && null !== $new_expires ) {
				update_user_meta( $user_id, Subscriber::META_EXPIRES, (int) $new_expires );
			}
		} catch ( \Throwable $e ) {
			$this->forget_snapshot( $run_id, $run, $user_id, $previous, $actor );
			$this->audit->fail( $key, $e->getMessage() );
			throw $e;
		}
		$ids = array_values( array_filter( array( (string) $row['stripe_subscription'], (string) $row['customer_id'] ) ) );
		if ( SubscriptionEnded::CANCELED !== $outcome ) {
			$this->forget_snapshot( $run_id, $run, $user_id, $previous, $actor );
			$this->audit->succeed( $key, $ids, $outcome );
			return $outcome;
		}
		$this->audit->succeed( $key, $ids );
		return $outcome;
	}

	/**
	 * Drop a snapshot saved for a change that didn't happen, putting back any
	 * earlier one for the same subscriber.
	 *
	 * @param string                         $run_id   Run.
	 * @param array<int,array<string,mixed>> $run      Run snapshots, by user ID.
	 * @param int                            $user_id  Subscriber.
	 * @param array<string,mixed>|null       $previous Snapshot before this attempt.
	 * @param ActorContext                   $actor    Who applies.
	 */
	private function forget_snapshot( string $run_id, array &$run, int $user_id, ?array $previous, ActorContext $actor ): void {
		if ( null === $previous ) {
			unset( $run[ $user_id ] );
		} else {
			$run[ $user_id ] = $previous;
		}
		$this->save_run( $run_id, $run, $actor );
	}

	/**
	 * Put one run's subscribers back as they were, where nothing else has
	 * changed them since.
	 *
	 * @param string       $run_id Run.
	 * @param int          $limit  Subscribers per call.
	 * @param ActorContext $actor  Who undoes.
	 * @return array{results:list<array<string,mixed>>,remaining:int}
	 */
	public function undo( string $run_id, int $limit, ActorContext $actor ): array {
		$run     = $this->run_snapshots( $run_id );
		$results = array();
		$this->suppress_emails( true );
		try {
			foreach ( $run as $user_id => $snapshot ) {
				if ( ! empty( $snapshot['undone'] ) ) {
					continue;
				}
				if ( count( $results ) >= max( 1, $limit ) ) {
					break;
				}
				$outcome = $this->undo_one( (int) $user_id, $snapshot, $run_id, $actor );

				$run[ $user_id ]['undone'] = true;
				$results[]                 = array(
					'user_id' => (int) $user_id,
					'outcome' => $outcome,
				);
			}
		} finally {
			$this->suppress_emails( false );
			$this->save_run( $run_id, $run, $actor );
		}
		$remaining = count( array_filter( $run, static fn( array $s ): bool => empty( $s['undone'] ) ) );
		return array(
			'results'   => $results,
			'remaining' => $remaining,
		);
	}

	/**
	 * Restore one subscriber.
	 *
	 * @param int                 $user_id  Subscriber.
	 * @param array<string,mixed> $snapshot Previous state.
	 * @param string              $run_id   Run.
	 * @param ActorContext        $actor    Who undoes.
	 * @return string Outcome.
	 */
	private function undo_one( int $user_id, array $snapshot, string $run_id, ActorContext $actor ): string {
		$subscriber = Subscriber::for_user( $user_id );
		if ( ! $subscriber ) {
			return 'skipped_no_subscriber';
		}
		if ( Subscriber::STATUS_CANCELED !== $subscriber->status() || $subscriber->expires_at() !== (int) $snapshot['new_expires'] ) {
			return 'skipped_changed_since';
		}
		$this->audit->record(
			$actor,
			'subscriber',
			(string) $user_id,
			array(
				'run_id'     => $run_id,
				'undo'       => true,
				'status_to'  => $snapshot['status'],
				'expires_to' => $snapshot['expires'],
			),
			static function () use ( $subscriber, $user_id, $snapshot ): void {
				update_user_meta( $user_id, Subscriber::META_EXPIRES, (int) $snapshot['expires'] );
				$subscriber->set_status( (string) $snapshot['status'], self::UNDO_SOURCE );
			}
		);
		return 'restored';
	}

	/**
	 * Recent runs, newest first.
	 *
	 * @return list<array<string,mixed>>
	 */
	public function runs(): array {
		$runs = get_option( self::RUNS_OPTION, array() );
		return is_array( $runs ) ? array_values( $runs ) : array();
	}

	/**
	 * A new run ID.
	 *
	 * @return string
	 */
	public static function new_run_id(): string {
		return gmdate( 'Ymd-His' ) . '-' . substr( md5( wp_generate_uuid4() ), 0, 6 );
	}

	/**
	 * Whether a string is a run ID this class made.
	 *
	 * @param string $run_id Candidate.
	 * @return bool
	 */
	public static function is_run_id( string $run_id ): bool {
		return 1 === preg_match( '/^\d{8}-\d{6}-[a-f0-9]{6}$/', $run_id );
	}

	/**
	 * One run's snapshots.
	 *
	 * @param string $run_id Run.
	 * @return array<int,array<string,mixed>>
	 */
	private function run_snapshots( string $run_id ): array {
		$run = get_option( self::RUN_OPTION . $run_id, array() );
		return is_array( $run ) ? $run : array();
	}

	/**
	 * Store a run's snapshots and its summary.
	 *
	 * @param string                         $run_id Run.
	 * @param array<int,array<string,mixed>> $run    Snapshots.
	 * @param ActorContext                   $actor  Who ran it.
	 */
	private function save_run( string $run_id, array $run, ActorContext $actor ): void {
		$runs  = array();
		$found = false;
		foreach ( $this->runs() as $summary ) {
			if ( is_array( $summary ) && ( $summary['id'] ?? '' ) !== $run_id ) {
				$runs[] = $summary;
			} else {
				$found = true;
			}
		}
		if ( empty( $run ) ) {
			// A run with nothing in it isn't kept or listed.
			if ( $found ) {
				delete_option( self::RUN_OPTION . $run_id );
				update_option( self::RUNS_OPTION, $runs, false );
			}
			return;
		}
		update_option( self::RUN_OPTION . $run_id, $run, false );

		array_unshift(
			$runs,
			array(
				'id'      => $run_id,
				'user_id' => $actor->user_id,
				'count'   => count( $run ),
				'undone'  => count( array_filter( $run, static fn( array $s ): bool => ! empty( $s['undone'] ) ) ),
			)
		);
		foreach ( array_slice( $runs, self::MAX_RUNS ) as $dropped ) {
			delete_option( self::RUN_OPTION . (string) ( $dropped['id'] ?? '' ) );
		}
		update_option( self::RUNS_OPTION, array_slice( $runs, 0, self::MAX_RUNS ), false );
	}

	/**
	 * Hold back every email while a bulk change runs. Readers whose
	 * subscription ended long ago shouldn't get a cancellation notice now,
	 * and an undo shouldn't send a welcome.
	 *
	 * @param bool $on Start or stop.
	 */
	private function suppress_emails( bool $on ): void {
		if ( $on ) {
			add_filter( 'ppaccess_email_should_send', '__return_false', self::SUPPRESS_PRIORITY );
		} else {
			remove_filter( 'ppaccess_email_should_send', '__return_false', self::SUPPRESS_PRIORITY );
		}
	}

	/**
	 * Read what this site holds for a subscriber.
	 *
	 * Subscription and customer IDs are only taken when they look like
	 * Stripe's, since imports could leave another gateway's IDs in the same
	 * meta.
	 *
	 * @param int $user_id Subscriber.
	 * @return array<string,mixed>
	 */
	public function local_state( int $user_id ): array {
		$user     = get_user_by( 'id', $user_id );
		$level_id = (int) get_user_meta( $user_id, Subscriber::META_LEVEL_ID, true );
		$level    = $this->level( $level_id );
		$sub_id   = (string) get_user_meta( $user_id, Subscriber::META_SUBSCRIPTION, true );
		$customer = (string) get_user_meta( $user_id, Subscriber::META_CUSTOMER_ID, true );
		return array(
			'user_id'         => $user_id,
			'email'           => $user ? (string) $user->user_email : '',
			'level_id'        => $level_id,
			'level_name'      => $level ? $level->name : ( $level_id > 0 ? '#' . $level_id : '' ),
			'level_recurring' => $level ? ( $level->recurring && ! $level->is_free() ) : null,
			'status'          => (string) get_user_meta( $user_id, Subscriber::META_STATUS, true ),
			'expires'         => (int) get_user_meta( $user_id, Subscriber::META_EXPIRES, true ),
			'subscription_id' => str_starts_with( $sub_id, 'sub_' ) ? $sub_id : '',
			'customer_id'     => str_starts_with( $customer, 'cus_' ) ? $customer : '',
			'gateway'         => (string) get_user_meta( $user_id, Subscriber::META_PAYMENT_GATEWAY, true ),
			'group_role'      => (string) get_user_meta( $user_id, GroupAccount::USER_META_ROLE, true ),
			'gift_id'         => (int) get_user_meta( $user_id, '_ppaccess_gift_id', true ),
		);
	}

	/**
	 * Whether classify() will want Stripe's answer.
	 *
	 * @param array<string,mixed> $local From local_state().
	 * @return bool
	 */
	private function needs_stripe( array $local ): bool {
		return null === self::skip_reason( $local );
	}

	/**
	 * Read the subscriber's subscription, and the customer's other
	 * subscriptions when that one has ended or there isn't one.
	 *
	 * @param array<string,mixed> $local From local_state().
	 * @return array<string,mixed> Shape described on classify().
	 */
	private function fetch_remote( array $local ): array {
		$remote = array();
		$sub_id = (string) $local['subscription_id'];
		if ( '' !== $sub_id ) {
			$response = $this->read( 'subscriptions/' . rawurlencode( $sub_id ), array() );
			if ( isset( $response['error'] ) ) {
				if ( 'resource_missing' !== $response['error'] ) {
					return array( 'error' => $response['error'] );
				}
				$remote['subscription_missing'] = true;
			} else {
				$remote['subscription'] = $response;
				if ( ! in_array( (string) ( $response['status'] ?? '' ), self::STRIPE_ENDED, true ) ) {
					return $remote;
				}
			}
		}
		// Check every customer the subscriber is known by: the one stored
		// here and the one Stripe puts on the subscription. They normally
		// match; when they don't, a live subscription on either keeps access.
		$customers = array_values(
			array_unique(
				array_filter(
					array(
						(string) $local['customer_id'],
						isset( $remote['subscription'] ) ? self::customer_of( $remote['subscription'] ) : '',
					)
				)
			)
		);
		if ( empty( $customers ) ) {
			// Nothing to look for a replacement subscription under, so this
			// can't be shown to have ended for good.
			return array( 'error' => 'no_customer' );
		}
		$all     = array();
		$missing = 0;
		foreach ( $customers as $customer ) {
			$list = $this->list_subscriptions( $customer );
			if ( isset( $list['error'] ) ) {
				if ( 'resource_missing' !== $list['error'] ) {
					return array( 'error' => $list['error'] );
				}
				++$missing;
				continue;
			}
			$all = array_merge( $all, $list['data'] );
		}
		if ( count( $customers ) === $missing ) {
			$remote['customer_missing'] = true;
		}
		$remote['customer_subscriptions'] = $all;
		return $remote;
	}

	/**
	 * Every subscription on a customer, following Stripe's pages. Stops at
	 * the first live one, since that alone settles the verdict.
	 *
	 * @param string $customer Customer ID.
	 * @return array<string,mixed> `data` list, or `error`.
	 */
	private function list_subscriptions( string $customer ): array {
		$data  = array();
		$after = '';
		for ( $page = 1; $page <= self::MAX_LIST_PAGES; $page++ ) {
			$query = array(
				'customer' => $customer,
				'status'   => 'all',
				'limit'    => 100,
			);
			if ( '' !== $after ) {
				$query['starting_after'] = $after;
			}
			$response = $this->read( 'subscriptions', $query );
			if ( isset( $response['error'] ) ) {
				return array( 'error' => $response['error'] );
			}
			$items = is_array( $response['data'] ?? null ) ? array_values( $response['data'] ) : array();
			$last  = end( $items );
			$after = is_array( $last ) ? (string) ( $last['id'] ?? '' ) : '';
			$items = array_values( array_filter( $items, static fn( $item ): bool => ! is_array( $item ) || ! AddOns::is_addon_object( $item ) ) );
			$data  = array_merge( $data, $items );
			foreach ( $items as $item ) {
				if ( in_array( (string) ( $item['status'] ?? '' ), self::STRIPE_LIVE, true ) ) {
					return array( 'data' => $data );
				}
			}
			if ( empty( $response['has_more'] ) ) {
				return array( 'data' => $data );
			}
			if ( '' === $after ) {
				break;
			}
		}
		// Unread pages could hold a live subscription.
		return array( 'error' => 'too_many_subscriptions' );
	}

	/**
	 * The customer ID on a Stripe subscription, expanded or not.
	 *
	 * @param array<string,mixed> $subscription Subscription.
	 * @return string `cus_…`, or '' when absent.
	 */
	private static function customer_of( array $subscription ): string {
		$customer = $subscription['customer'] ?? '';
		if ( is_array( $customer ) ) {
			$customer = $customer['id'] ?? '';
		}
		$customer = is_string( $customer ) ? $customer : '';
		return str_starts_with( $customer, 'cus_' ) ? $customer : '';
	}

	/**
	 * One GET from Stripe, backing off when rate limited.
	 *
	 * Returns the object, or `error` set to `resource_missing` for a deleted
	 * object, `wrong_mode` for an ID from the other Stripe mode, or a message.
	 *
	 * @param string              $endpoint Endpoint.
	 * @param array<string,mixed> $query    Query.
	 * @return array<string,mixed>
	 */
	private function read( string $endpoint, array $query ): array {
		$response = array();
		for ( $attempt = 1; $attempt <= self::MAX_ATTEMPTS; $attempt++ ) {
			$response = $this->stripe->request( 'GET', $endpoint, $query );
			$error    = is_array( $response['error'] ?? null ) ? $response['error'] : null;
			$limited  = null !== $error && 'rate_limit' === ( $error['code'] ?? '' );
			if ( ! $limited && ! empty( $response ) ) {
				break;
			}
			if ( $attempt < self::MAX_ATTEMPTS && $this->backoff_ms > 0 ) {
				usleep( $this->backoff_ms * 1000 * ( 2 ** ( $attempt - 1 ) ) );
			}
		}
		if ( empty( $response ) ) {
			return array( 'error' => __( 'Stripe did not answer.', 'paywallproject' ) );
		}
		if ( ! isset( $response['error'] ) ) {
			return $response;
		}
		$error   = is_array( $response['error'] ) ? $response['error'] : array();
		$message = (string) ( $error['message'] ?? '' );
		if ( str_contains( $message, 'exists in test mode' ) || str_contains( $message, 'exists in live mode' ) ) {
			return array( 'error' => 'wrong_mode' );
		}
		if ( 'resource_missing' === ( $error['code'] ?? '' ) ) {
			return array( 'error' => 'resource_missing' );
		}
		return array( 'error' => '' !== $message ? $message : __( 'Stripe returned an error.', 'paywallproject' ) );
	}

	/**
	 * A Stripe Dashboard link in the site's current mode.
	 *
	 * @param string $path Such as `subscriptions/sub_123`, or '' for none.
	 * @return string
	 */
	private function dashboard_url( string $path ): string {
		if ( '' === $path ) {
			return '';
		}
		$account = $this->stripe->connected_account_id();
		return 'https://dashboard.stripe.com/'
			. ( '' !== $account ? $account . '/' : '' )
			. ( 'test' === $this->stripe->mode() ? 'test/' : '' )
			. $path;
	}

	/**
	 * A level by ID.
	 *
	 * @param int $level_id Level.
	 * @return Level|null
	 */
	private function level( int $level_id ): ?Level {
		if ( null === $this->levels ) {
			$this->levels = array();
			foreach ( $this->level_repo->all( true ) as $level ) {
				$this->levels[ $level->id ] = $level;
			}
		}
		return $this->levels[ $level_id ] ?? null;
	}
}
