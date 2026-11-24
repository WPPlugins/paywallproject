<?php
/**
 * Reconcile Stripe subscription periods against local expiry.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Subscriptions;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are escaped at REST/admin output boundaries.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value, WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- One batched reporting query over plugin-owned user meta; table names come from $wpdb and every value goes through prepare().

use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Gateways\Stripe\StripeGateway;
use PaywallProjectAccess\Support\ActorContext;
use PaywallProjectAccess\Support\AuditLog;
use PaywallProjectAccess\Support\AuditUnavailableException;
use PaywallProjectAccess\Support\OperationException;

/**
 * Compare each live Stripe subscription's current period end against the
 * subscriber's local expiry, for the whole site or for one subscriber, and
 * optionally move a lagging expiry forward.
 *
 * Scoped deliberately to that one comparison. Earlier versions also flagged
 * missing transaction rows and status differences, but those produced noise —
 * a subscription legitimately canceled in both Stripe and WordPress would be
 * reported purely because an old invoice had been paid. The period end vs.
 * expiry comparison is the signal: it is the value the renewal webhook is
 * supposed to write, so a gap means a renewal did not apply.
 *
 * @package PaywallProjectAccess
 */
final class ReconcileService {

	/**
	 * Max subscription pages to pull (100 per page) before stopping.
	 *
	 * Bounds the run so a large account cannot hang the request.
	 */
	private const MAX_PAGES = 20;

	/**
	 * Ignore gaps smaller than this, so timezone and rounding differences
	 * between Stripe's period end and the stored expiry aren't reported.
	 */
	private const TOLERANCE = DAY_IN_SECONDS;

	/**
	 * Stripe statuses whose period end is a real, current billing period.
	 *
	 * `past_due` is included: Stripe is still retrying, the subscription is
	 * still live, and its period end is still the date access should run to.
	 */
	private const REPAIRABLE_STRIPE_STATUSES = array( 'active', 'trialing', 'past_due' );

	/**
	 * Constructor.
	 *
	 * @param StripeGateway $stripe Stripe gateway.
	 * @param AuditLog      $audit  Audit log.
	 */
	public function __construct(
		private readonly StripeGateway $stripe,
		private readonly AuditLog $audit
	) {}

	/**
	 * Report every live subscription whose local expiry lags, biggest gap
	 * first, and repair each one when asked.
	 *
	 * @param bool         $repair Move lagging expiry dates forward.
	 * @param ActorContext $actor  Who runs the repair.
	 * @return list<array<string,mixed>> Rows keyed by report column, `repaired` last.
	 * @throws OperationException When a repair cannot be recorded, saying how far the repair got.
	 */
	public function reconcile_site( bool $repair, ActorContext $actor ): array {
		$subscriptions = $this->fetch_subscriptions();
		$user_map      = $this->map_customers_to_users( $subscriptions );

		$found = array();
		foreach ( $subscriptions as $subscription ) {
			$row = $this->build_row( $subscription, $user_map );
			if ( null !== $row ) {
				$found[] = array( $row, $this->current_period_end( $subscription ) );
			}
		}

		// Biggest gap first.
		usort(
			$found,
			static fn( array $a, array $b ): int => (int) $b[0]['days_behind'] <=> (int) $a[0]['days_behind']
		);

		$rows = array();
		foreach ( $found as [ $row, $period_end ] ) {
			try {
				$row['repaired'] = $repair ? $this->repair_row( $row, $period_end, $actor ) : 'dry_run';
			} catch ( AuditUnavailableException $e ) {
				throw new OperationException(
					'ppaccess_audit_unavailable',
					sprintf(
						/* translators: 1: rows handled, 2: rows in the report. */
						__( 'Repair stopped after %1$d of %2$d rows because the change log is unavailable. Repaired rows are recorded; nothing else changed.', 'paywallproject' ),
						count( $rows ),
						count( $found )
					),
					503,
					array(),
					$e
				);
			}
			$rows[] = $row;
		}
		return $rows;
	}

	/**
	 * Compare one subscriber's live Stripe subscriptions with their local
	 * expiry.
	 *
	 * @param int          $user_id Subscriber.
	 * @param bool         $repair  Move a lagging expiry forward.
	 * @param ActorContext $actor   Who runs the repair.
	 * @return array<string,mixed>
	 * @throws OperationException When the subscriber is missing or Stripe cannot be read, or AuditUnavailableException when a repair cannot be recorded.
	 */
	public function reconcile_subscriber( int $user_id, bool $repair, ActorContext $actor ): array {
		$subscriber = Subscriber::for_user( $user_id );
		if ( ! $subscriber ) {
			throw new OperationException( 'subscriber_not_found', __( 'No subscriber has this user_id.', 'paywallproject' ), 404 );
		}
		$customer = $subscriber->customer_id();
		$expires  = $subscriber->expires_at();
		$result   = array(
			'user_id'          => $user_id,
			'stripe_mode'      => $this->stripe->mode(),
			'stripe_customer'  => $customer,
			'local_status'     => $subscriber->status(),
			'local_expires_at' => $expires > 0 ? $expires : null,
			'subscriptions'    => array(),
		);
		if ( '' === $customer ) {
			return $result;
		}

		$response = $this->stripe->request_idempotent(
			'GET',
			'subscriptions',
			array(
				'customer' => $customer,
				'limit'    => 100,
			)
		);
		if ( ! empty( $response['error'] ) || ! isset( $response['data'] ) || ! is_array( $response['data'] ) ) {
			throw new OperationException( 'stripe_read_failed', __( 'Could not read this customer’s subscriptions from Stripe. Check the Stripe connection.', 'paywallproject' ), 502 );
		}

		$user     = get_user_by( 'id', $user_id );
		$user_map = array(
			$customer => array(
				'user_id' => $user_id,
				'email'   => $user ? (string) $user->user_email : '',
				'expires' => $expires,
				'status'  => $subscriber->status(),
			),
		);
		foreach ( $response['data'] as $subscription ) {
			if ( AddOns::is_addon_object( (array) $subscription ) ) {
				continue;
			}
			$row        = $this->build_row( $subscription, $user_map );
			$period_end = $this->current_period_end( $subscription );
			$outcome    = null;
			if ( null !== $row ) {
				$compared = 'expiry_behind';
				$outcome  = $repair ? $this->repair_row( $row, $period_end, $actor ) : 'dry_run';
			} elseif ( $period_end <= 0 || $expires <= 0 ) {
				$compared = 'not_compared';
			} else {
				$compared = 'in_sync';
			}
			$result['subscriptions'][] = array(
				'stripe_subscription' => (string) ( $subscription['id'] ?? '' ),
				'stripe_status'       => (string) ( $subscription['status'] ?? '' ),
				'stripe_period_end'   => $period_end > 0 ? $period_end : null,
				'result'              => $compared,
				'days_behind'         => null !== $row ? (int) $row['days_behind'] : 0,
				'repaired'            => $outcome,
			);
		}
		$after                      = Subscriber::for_user( $user_id );
		$after_expires              = $after ? $after->expires_at() : 0;
		$result['local_expires_at'] = $after_expires > 0 ? $after_expires : null;
		return $result;
	}

	/**
	 * Pull live plan subscriptions from Stripe.
	 *
	 * Stripe's default for this endpoint excludes canceled subscriptions, which
	 * is what we want: a canceled subscription's period end is history and has
	 * no local expiry to keep in step. Add-on subscriptions bill an add-on row,
	 * not the plan, so they are left out.
	 *
	 * @return array<int,array<string,mixed>> Subscription objects.
	 */
	private function fetch_subscriptions(): array {
		$subscriptions  = array();
		$starting_after = '';

		for ( $page = 0; $page < self::MAX_PAGES; $page++ ) {
			$query = array( 'limit' => 100 );
			if ( '' !== $starting_after ) {
				$query['starting_after'] = $starting_after;
			}
			$response = $this->stripe->request( 'GET', 'subscriptions', $query );
			if ( ! empty( $response['error'] ) || empty( $response['data'] ) || ! is_array( $response['data'] ) ) {
				break;
			}
			foreach ( $response['data'] as $subscription ) {
				$starting_after = (string) ( $subscription['id'] ?? $starting_after );
				if ( ! AddOns::is_addon_object( (array) $subscription ) ) {
					$subscriptions[] = $subscription;
				}
			}
			if ( empty( $response['has_more'] ) ) {
				break;
			}
		}

		return $subscriptions;
	}

	/**
	 * Resolve every Stripe customer id in the batch to its local subscriber row.
	 *
	 * One query for the whole batch. Resolving per subscription instead
	 * (get_users, then get_userdata and get_user_meta per row) cost roughly two
	 * queries per subscriber, which made the report drag well before the volume
	 * justified it.
	 *
	 * @param array<int,array<string,mixed>> $subscriptions Subscription objects.
	 * @return array<string,array<string,mixed>> Customer id => user_id/email/expires/status.
	 */
	private function map_customers_to_users( array $subscriptions ): array {
		global $wpdb;

		$customer_ids = array();
		foreach ( $subscriptions as $subscription ) {
			$customer = (string) ( $subscription['customer'] ?? '' );
			if ( '' !== $customer ) {
				$customer_ids[ $customer ] = true;
			}
		}
		if ( empty( $customer_ids ) ) {
			return array();
		}
		$customer_ids = array_keys( $customer_ids );

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT u.ID,
					u.user_email,
					MAX( CASE WHEN m.meta_key = %s THEN m.meta_value END ) AS customer_id,
					MAX( CASE WHEN m.meta_key = %s THEN m.meta_value END ) AS expires,
					MAX( CASE WHEN m.meta_key = %s THEN m.meta_value END ) AS status
				FROM %i u
				INNER JOIN %i m ON m.user_id = u.ID
				WHERE u.ID IN (
					SELECT user_id FROM %i
					WHERE meta_key = %s AND meta_value IN ( ' . implode( ', ', array_fill( 0, count( $customer_ids ), '%s' ) ) . ' )
				)
				AND m.meta_key IN ( %s, %s, %s )
				GROUP BY u.ID, u.user_email',
				array_merge(
					array(
						Subscriber::META_CUSTOMER_ID,
						Subscriber::META_EXPIRES,
						Subscriber::META_STATUS,
						$wpdb->users,
						$wpdb->usermeta,
						$wpdb->usermeta,
						Subscriber::META_CUSTOMER_ID,
					),
					$customer_ids,
					array(
						Subscriber::META_CUSTOMER_ID,
						Subscriber::META_EXPIRES,
						Subscriber::META_STATUS,
					)
				)
			),
			ARRAY_A
		);
		$map  = array();
		foreach ( (array) $rows as $row ) {
			$customer = (string) ( $row['customer_id'] ?? '' );
			if ( '' === $customer ) {
				continue;
			}
			$map[ $customer ] = array(
				'user_id' => (int) $row['ID'],
				'email'   => (string) $row['user_email'],
				'expires' => (int) $row['expires'],
				'status'  => (string) $row['status'],
			);
		}
		return $map;
	}

	/**
	 * Compare one subscription's period end against local expiry.
	 *
	 * @param array<string,mixed>               $subscription Stripe subscription.
	 * @param array<string,array<string,mixed>> $user_map     Customer id => local subscriber row.
	 * @return array<string,mixed>|null Report row, or null when nothing needs attention.
	 */
	private function build_row( array $subscription, array $user_map ): ?array {
		$customer   = (string) ( $subscription['customer'] ?? '' );
		$period_end = $this->current_period_end( $subscription );
		if ( $period_end <= 0 ) {
			return null;
		}

		$row = array(
			'result'              => 'expiry_behind',
			'email'               => '',
			'user_id'             => '',
			'stripe_customer'     => $customer,
			'stripe_subscription' => (string) ( $subscription['id'] ?? '' ),
			'stripe_status'       => (string) ( $subscription['status'] ?? '' ),
			'current_period_end'  => gmdate( 'Y-m-d', $period_end ),
			'local_expires'       => '',
			'local_status'        => '',
			'days_behind'         => 0,
		);

		$local = $user_map[ $customer ] ?? null;
		if ( null === $local ) {
			// A live subscription with no matching WordPress account — we can't
			// compare it, and nothing on the site is granting access for it.
			$row['result'] = 'no_local_user';
			return $row;
		}

		$local_expires        = (int) $local['expires'];
		$row['user_id']       = (int) $local['user_id'];
		$row['email']         = (string) $local['email'];
		$row['local_status']  = (string) $local['status'];
		$row['local_expires'] = $local_expires > 0 ? gmdate( 'Y-m-d', $local_expires ) : '';

		// An empty/zero expiry means "never expires" locally, so it can't lag.
		if ( $local_expires <= 0 ) {
			return null;
		}
		if ( $local_expires >= ( $period_end - self::TOLERANCE ) ) {
			return null;
		}

		$row['days_behind'] = (int) ceil( ( $period_end - $local_expires ) / DAY_IN_SECONDS );
		return $row;
	}

	/**
	 * Write one subscriber's expiry forward to the period Stripe is billing.
	 *
	 * Deliberately narrow. It only ever moves an expiry *forward*, and only for
	 * a subscription Stripe still considers live against a local record that is
	 * still active. Anything else is reported and left alone: a canceled or
	 * expired local record may have lapsed for a reason that has nothing to do
	 * with this, and handing it a future date would silently restore access
	 * somebody chose to end.
	 *
	 * Status is not touched either. These subscribers are already `active`
	 * locally — it is only the expiry that is stale, which is exactly why the
	 * failure was invisible: nothing looked wrong except that access was denied.
	 *
	 * @param array<string,mixed> $row        Row from build_row().
	 * @param int                 $period_end The subscription's current period end.
	 * @param ActorContext        $actor      Who runs the repair.
	 * @return string Outcome, recorded in the report.
	 * @throws \Throwable AuditUnavailableException when the repair cannot be recorded, or whatever the expiry write threw.
	 */
	private function repair_row( array $row, int $period_end, ActorContext $actor ): string {
		$user_id = (int) ( $row['user_id'] ?? 0 );

		if ( $user_id <= 0 || $period_end <= 0 ) {
			return 'skipped_no_local_user';
		}
		if ( ! in_array( (string) ( $row['stripe_status'] ?? '' ), self::REPAIRABLE_STRIPE_STATUSES, true ) ) {
			return 'skipped_stripe_status';
		}
		if ( Subscriber::STATUS_ACTIVE !== (string) ( $row['local_status'] ?? '' ) ) {
			return 'skipped_local_status';
		}
		$local = (int) get_user_meta( $user_id, Subscriber::META_EXPIRES, true );
		if ( $period_end <= $local ) {
			return 'skipped_not_behind';
		}

		$subscription_id = (string) ( $row['stripe_subscription'] ?? '' );
		$key             = $this->audit->begin(
			$actor,
			'subscriber',
			(string) $user_id,
			array(
				'repair'              => true,
				'stripe_subscription' => $subscription_id,
				'expires_from'        => $local,
				'expires_to'          => $period_end,
			),
			$this->stripe->mode()
		);
		try {
			PaymentHistory::mark_outside_checkout( $user_id, 'reconcile' );
			update_user_meta( $user_id, Subscriber::META_EXPIRES, $period_end );
		} catch ( \Throwable $e ) {
			$this->audit->fail( $key, $e->getMessage() );
			throw $e;
		}
		$this->audit->succeed( $key, array( $subscription_id ) );
		return 'repaired';
	}

	/**
	 * The subscription's current period end, across Stripe API versions.
	 *
	 * Older versions expose a top-level `current_period_end`; since 2025-03-31
	 * it lives on the subscription item.
	 *
	 * @param array<string,mixed> $subscription Stripe subscription.
	 * @return int Unix timestamp, or 0.
	 */
	private function current_period_end( array $subscription ): int {
		$end = (int) ( $subscription['current_period_end'] ?? 0 );
		if ( $end > 0 ) {
			return $end;
		}
		if ( ! empty( $subscription['items']['data'] ) && is_array( $subscription['items']['data'] ) ) {
			foreach ( $subscription['items']['data'] as $item ) {
				$candidate = (int) ( $item['current_period_end'] ?? 0 );
				if ( $candidate > 0 ) {
					return $candidate;
				}
			}
		}
		return 0;
	}
}
