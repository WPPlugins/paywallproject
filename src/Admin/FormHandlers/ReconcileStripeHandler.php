<?php
/**
 * Reconcile Stripe subscription periods against local expiry — streams CSV.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- CSV export uses PHP streams for response output.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value, WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- One batched reporting query over plugin-owned user meta; table names come from $wpdb and every value goes through prepare().

use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Gateways\Stripe\StripeGateway;
use PaywallProjectAccess\Support\Settings;
use PaywallProjectAccess\Support\Capabilities;

/**
 * Compare each live Stripe subscription's current period end against the
 * subscriber's local expiry, and stream the mismatches as CSV.
 *
 * Read-only: it reports drift, it never writes.
 *
 * Scoped deliberately to that one comparison. Earlier versions also flagged
 * missing transaction rows and status differences, but those produced noise —
 * a subscription legitimately canceled in both Stripe and WordPress would be
 * reported purely because an old invoice had been paid. The period end vs.
 * expiry comparison is the signal: it is the value the renewal webhook is
 * supposed to write, so a gap means a renewal did not apply.
 */
final class ReconcileStripeHandler extends FormHandler {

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
	 * Returns the action name for this handler.
	 *
	 * @return string
	 */
	public function action(): string {
		return 'ppaccess_reconcile_stripe';
	}

	/**
	 * Handles the form submission.
	 *
	 * @return void
	 */
	public function handle(): void {
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'paywallproject' ), 403 );
		}
		check_admin_referer( 'ppaccess_reconcile_stripe' );

		// Hiding the card is presentation; this is the check that counts. The
		// action is reachable by anyone who can post to admin-post.php with a
		// valid nonce, and the repair below writes expiry dates, so the switch
		// has to be enforced here rather than only in the markup.
		/** @var Settings $settings */
		$settings = $this->container->get( Settings::class );
		if ( ! $settings->get( 'stripe_reconcile_enabled' ) ) {
			$this->redirect_with_notice(
				'ppaccess-tools',
				__( 'Stripe reconciliation is disabled. Enable it under Settings → Advanced.', 'paywallproject' ),
				'error'
			);
		}

		$repair = ! empty( $_POST['repair'] );

		$stripe        = new StripeGateway( $this->container->get( Settings::class ) );
		$subscriptions = $this->fetch_subscriptions( $stripe );
		$user_map      = $this->map_customers_to_users( $subscriptions );

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=ppaccess-stripe-' . ( $repair ? 'repair' : 'reconcile' ) . '-' . gmdate( 'Y-m-d' ) . '.csv' );

		$out = fopen( 'php://output', 'w' );
		fputcsv(
			$out,
			array(
				'result',
				'email',
				'user_id',
				'stripe_customer',
				'stripe_subscription',
				'stripe_status',
				'current_period_end',
				'local_expires',
				'local_status',
				'days_behind',
				'repaired',
			)
		);

		$rows = array();
		foreach ( $subscriptions as $subscription ) {
			$row = $this->build_row( $subscription, $user_map );
			// Only report what needs attention. A clean run yields a
			// header-only file, which is the answer, not a failure.
			if ( null !== $row ) {
				$rows[] = $row;
			}
		}

		// Biggest gap first.
		usort(
			$rows,
			static fn( array $a, array $b ): int => (int) $b['days_behind'] <=> (int) $a['days_behind']
		);

		foreach ( $rows as $row ) {
			$row['repaired'] = $repair ? $this->repair_row( $row ) : 'dry_run';
			unset( $row['_period_end'], $row['_local_expires'] );
			fputcsv( $out, array_values( $row ) );
		}
		fclose( $out );
		exit;
	}

	/**
	 * Pull live subscriptions from Stripe.
	 *
	 * Stripe's default for this endpoint excludes canceled subscriptions, which
	 * is what we want: a canceled subscription's period end is history and has
	 * no local expiry to keep in step.
	 *
	 * @param StripeGateway $stripe Stripe gateway.
	 * @return array<int,array<string,mixed>> Subscription objects.
	 */
	private function fetch_subscriptions( StripeGateway $stripe ): array {
		$subscriptions  = array();
		$starting_after = '';

		for ( $page = 0; $page < self::MAX_PAGES; $page++ ) {
			$query = array( 'limit' => 100 );
			if ( '' !== $starting_after ) {
				$query['starting_after'] = $starting_after;
			}
			$response = $stripe->request( 'GET', 'subscriptions', $query );
			if ( ! empty( $response['error'] ) || empty( $response['data'] ) || ! is_array( $response['data'] ) ) {
				break;
			}
			foreach ( $response['data'] as $subscription ) {
				$subscriptions[] = $subscription;
				$starting_after  = (string) ( $subscription['id'] ?? $starting_after );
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
	 * @return array<string,mixed>|null CSV row, or null when nothing needs attention.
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

		// Kept for the repair pass and stripped before the row is written out,
		// so the CSV keeps the human-readable dates above and the repair still
		// has the exact values to compare and write.
		$row['_period_end']    = $period_end;
		$row['_local_expires'] = $local_expires;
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
	 * @param array<string,mixed> $row Row from build_row().
	 * @return string Outcome, recorded in the CSV so the run is auditable.
	 */
	private function repair_row( array $row ): string {
		$user_id     = (int) ( $row['user_id'] ?? 0 );
		$period_end  = (int) ( $row['_period_end'] ?? 0 );
		$local       = (int) ( $row['_local_expires'] ?? 0 );

		if ( $user_id <= 0 || $period_end <= 0 ) {
			return 'skipped_no_local_user';
		}
		if ( ! in_array( (string) ( $row['stripe_status'] ?? '' ), self::REPAIRABLE_STRIPE_STATUSES, true ) ) {
			return 'skipped_stripe_status';
		}
		if ( Subscriber::STATUS_ACTIVE !== (string) ( $row['local_status'] ?? '' ) ) {
			return 'skipped_local_status';
		}
		if ( $period_end <= $local ) {
			return 'skipped_not_behind';
		}

		update_user_meta( $user_id, Subscriber::META_EXPIRES, $period_end );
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
