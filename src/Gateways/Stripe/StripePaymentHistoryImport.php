<?php
/**
 * Copy readers' past Stripe payments into Transactions.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Gateways\Stripe;

use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Subscriptions\TransactionRepository;

/**
 * Copy readers' past Stripe payments into Transactions.
 *
 * Readers who came over by import kept their Stripe subscriptions, so Stripe
 * holds every payment they made, but this site recorded none of them: "Last
 * paid" and the export stay blank until their next renewal. This walks
 * everyone with a Stripe subscription on their account and records each paid
 * invoice of that subscription that isn't recorded yet.
 *
 * The rows are history, so nothing is announced: no admin email, Zapier,
 * CRM or analytics call. Payments already recorded (by the webhook or
 * checkout, keyed on the payment intent, or by an earlier run, keyed on the
 * invoice) are skipped, so it is safe to run again. The platform fee is taken
 * by Stripe at payment time, never from these rows, so it isn't affected.
 *
 * Runs in batches like the Newsletter Glue sync: from WP-Cron, and from the
 * Tools page while it is open, with a lock so batches never overlap.
 */
final class StripePaymentHistoryImport {

	public const HOOK   = 'ppaccess_stripe_payment_history';
	public const OPTION = 'ppaccess_stripe_payment_history';
	public const LOCK   = 'ppaccess_stripe_payment_history_lock';

	/** Marks the rows this writes, in their metadata. */
	public const SOURCE = 'stripe_history';

	/** Seconds a batch keeps going. */
	private const TIME_LIMIT = 20;

	/** Readers a batch always covers, however slow Stripe is. */
	private const MIN_PEOPLE = 5;

	/** Readers fetched at a time. */
	private const PAGE = 50;

	/** Pages of invoices fetched for one reader, at most (100 a page). */
	private const MAX_INVOICE_PAGES = 10;

	/** A lock older than this belongs to a batch that died. */
	private const LOCK_STALE = 120;

	/**
	 * Constructor.
	 *
	 * @param StripeGateway         $gateway      Stripe.
	 * @param TransactionRepository $transactions Transactions.
	 * @param \Closure|null         $people       For tests: fn( int $after, int $limit ): array<int,string>
	 *                                            (user ID → subscription ID, ascending; -1 limit means all).
	 * @param \Closure|null         $clock        For tests: seconds now.
	 */
	public function __construct(
		private readonly StripeGateway $gateway,
		private readonly TransactionRepository $transactions,
		private readonly ?\Closure $people = null,
		private readonly ?\Closure $clock = null
	) {}

	/**
	 * Register the cron handler.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( self::HOOK, array( $this, 'run_step' ) );
	}

	/**
	 * Start a run. A run already in progress is left to finish.
	 *
	 * @return bool Whether a new run was started.
	 */
	public function start(): bool {
		if ( 'running' === ( $this->state()['status'] ?? '' ) ) {
			return false;
		}
		update_option(
			self::OPTION,
			array(
				'status'     => 'running',
				'total'      => $this->count_people(),
				'processed'  => 0,
				'recorded'   => 0,
				'failed'     => 0,
				'last_id'    => 0,
				'started_at' => time(),
			),
			false
		);
		wp_schedule_single_event( time(), self::HOOK );
		return true;
	}

	/**
	 * Handle readers for up to TIME_LIMIT seconds, then, if there are more,
	 * schedule the next batch. Does nothing while another batch is running.
	 *
	 * @return array<string,int|string> Progress after the batch.
	 */
	public function run_step(): array {
		$state = $this->state();
		if ( 'running' !== ( $state['status'] ?? '' ) ) {
			return $state;
		}
		$lock = $this->claim_lock();
		if ( null === $lock ) {
			return $state;
		}
		wp_cache_delete( self::OPTION, 'options' );
		$state = $this->state();
		if ( 'running' !== ( $state['status'] ?? '' ) ) {
			$this->release_lock( $lock );
			return $state;
		}

		$started = $this->now();
		$count   = 0;
		$done    = false;

		try {
			while ( ! $done && ! $this->out_of_time( $started, $count ) ) {
				$page = $this->people_after( (int) ( $state['last_id'] ?? 0 ), self::PAGE );
				$done = count( $page ) < self::PAGE;
				foreach ( $page as $user_id => $subscription_id ) {
					$result = $this->import_reader( (int) $user_id, (string) $subscription_id );
					if ( null === $result ) {
						++$state['failed'];
					} else {
						$state['recorded'] += $result;
					}
					++$state['processed'];
					++$count;
					$state['last_id'] = (int) $user_id;
					if ( $this->out_of_time( $started, $count ) ) {
						$done = false;
						break 2;
					}
				}
				update_option( self::OPTION, $state, false );
			}
		} finally {
			if ( $done ) {
				$state['status']      = 'done';
				$state['finished_at'] = time();
			} else {
				wp_schedule_single_event( time(), self::HOOK );
			}
			update_option( self::OPTION, $state, false );
			$this->release_lock( $lock );
		}

		return $state;
	}

	/**
	 * Record one reader's paid invoices that aren't recorded yet.
	 *
	 * @param int    $user_id         Reader.
	 * @param string $subscription_id Their Stripe subscription.
	 * @return int|null Payments recorded, or null when Stripe couldn't be read.
	 */
	public function import_reader( int $user_id, string $subscription_id ): ?int {
		$recorded = 0;
		$after    = '';
		for ( $page = 0; $page < self::MAX_INVOICE_PAGES; $page++ ) {
			$query = array(
				'subscription' => $subscription_id,
				'status'       => 'paid',
				'limit'        => 100,
				'expand[0]'    => 'data.charge',
			);
			if ( '' !== $after ) {
				$query['starting_after'] = $after;
			}
			$response = $this->gateway->request_idempotent( 'GET', 'invoices', $query );
			if ( ! empty( $response['error'] ) || ! isset( $response['data'] ) || ! is_array( $response['data'] ) ) {
				return 0 === $page ? null : $recorded;
			}
			foreach ( $response['data'] as $invoice ) {
				if ( is_array( $invoice ) && $this->record_invoice( $user_id, $invoice ) ) {
					++$recorded;
				}
			}
			$last = end( $response['data'] );
			if ( empty( $response['has_more'] ) || ! is_array( $last ) || '' === (string) ( $last['id'] ?? '' ) ) {
				break;
			}
			$after = (string) $last['id'];
		}
		return $recorded;
	}

	/**
	 * Record one paid invoice, unless it is recorded already or kept no money.
	 *
	 * @param int                 $user_id Reader.
	 * @param array<string,mixed> $invoice Stripe invoice (charge expanded when Stripe allowed it).
	 * @return bool Whether a row was written.
	 */
	private function record_invoice( int $user_id, array $invoice ): bool {
		$invoice_id = (string) ( $invoice['id'] ?? '' );
		$amount     = (int) ( $invoice['amount_paid'] ?? 0 );
		if ( '' === $invoice_id || $amount <= 0 ) {
			return false;
		}
		$pi = $invoice['payment_intent'] ?? '';
		$pi = is_array( $pi ) ? (string) ( $pi['id'] ?? '' ) : (string) $pi;
		if ( null !== $this->transactions->find_by_gateway_txn( 'stripe', $invoice_id ) ) {
			return false;
		}
		if ( '' !== $pi && null !== $this->transactions->find_by_gateway_txn( 'stripe', $pi ) ) {
			return false;
		}

		$charge   = is_array( $invoice['charge'] ?? null ) ? $invoice['charge'] : array();
		$refunded = (int) ( $charge['amount_refunded'] ?? 0 );
		if ( ! empty( $charge['refunded'] ) || $refunded >= $amount ) {
			return false; // Fully refunded: not a payment that counts.
		}

		$meta     = (array) ( $invoice['subscription_details']['metadata'] ?? array() );
		$level_id = (int) ( $meta['level_id'] ?? 0 );
		if ( $level_id <= 0 ) {
			$level_id = (int) get_user_meta( $user_id, Subscriber::META_LEVEL_ID, true );
		}
		$paid_at = (int) ( $invoice['status_transitions']['paid_at'] ?? 0 );
		$paid_at = $paid_at > 0 ? $paid_at : (int) ( $invoice['created'] ?? time() );

		$row = array(
			'user_id'        => $user_id,
			'level_id'       => max( 0, $level_id ),
			'gateway'        => 'stripe',
			'gateway_txn_id' => '' !== $pi ? $pi : $invoice_id,
			'amount'         => $amount / 100.0,
			'currency'       => strtoupper( (string) ( $invoice['currency'] ?? 'usd' ) ),
			'status'         => $refunded > 0 ? 'partially_refunded' : 'succeeded',
			'metadata'       => array(
				'source'         => self::SOURCE,
				'invoice_id'     => $invoice_id,
				'subscription'   => (string) ( is_array( $invoice['subscription'] ?? null ) ? ( $invoice['subscription']['id'] ?? '' ) : ( $invoice['subscription'] ?? '' ) ),
				'billing_reason' => (string) ( $invoice['billing_reason'] ?? '' ),
			),
			'created_at'     => gmdate( 'Y-m-d H:i:s', $paid_at ),
		);
		if ( $refunded > 0 ) {
			$row['amount_refunded'] = $refunded / 100.0;
		}
		return $this->transactions->record( $row, false ) > 0;
	}

	/**
	 * Current progress, or an empty array if no run has happened.
	 *
	 * @return array<string,int|string>
	 */
	public function state(): array {
		$state = get_option( self::OPTION, array() );
		return is_array( $state ) ? $state : array();
	}

	/**
	 * @param float $started Batch start.
	 * @param int   $count   Readers handled in this batch.
	 * @return bool
	 */
	private function out_of_time( float $started, int $count ): bool {
		return $count >= self::MIN_PEOPLE && $this->now() - $started >= self::TIME_LIMIT;
	}

	/**
	 * How many readers have a Stripe subscription on their account.
	 *
	 * @return int
	 */
	private function count_people(): int {
		if ( null !== $this->people ) {
			return count( ( $this->people )( 0, -1 ) );
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- One admin-triggered run.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(DISTINCT m.user_id) FROM %i m INNER JOIN %i u ON u.ID = m.user_id WHERE m.meta_key = %s AND m.meta_value LIKE %s', $wpdb->usermeta, $wpdb->users, Subscriber::META_SUBSCRIPTION, 'sub\_%' ) );
	}

	/**
	 * Readers with a Stripe subscription, after a user ID, oldest first.
	 *
	 * @param int $after User ID to start after.
	 * @param int $limit How many.
	 * @return array<int,string> User ID → subscription ID.
	 */
	private function people_after( int $after, int $limit ): array {
		if ( null !== $this->people ) {
			return ( $this->people )( $after, $limit );
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Paged by user ID on the meta_key index.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT m.user_id, m.meta_value FROM %i m INNER JOIN %i u ON u.ID = m.user_id WHERE m.meta_key = %s AND m.meta_value LIKE %s AND m.user_id > %d ORDER BY m.user_id ASC LIMIT %d', $wpdb->usermeta, $wpdb->users, Subscriber::META_SUBSCRIPTION, 'sub\_%', $after, $limit ), ARRAY_A );
		$out  = array();
		foreach ( $rows as $row ) {
			$out[ (int) $row['user_id'] ] = (string) $row['meta_value'];
		}
		return $out;
	}

	/**
	 * Take the batch lock (one INSERT IGNORE, so exactly one request wins).
	 *
	 * @return string|null The lock value this request owns, or null when another batch holds it.
	 */
	private function claim_lock(): ?string {
		$value = time() . ':' . wp_generate_uuid4();
		if ( $this->insert_lock( $value ) ) {
			return $value;
		}
		$held = $this->stored_lock();
		if ( '' !== $held && (int) strtok( $held, ':' ) > time() - self::LOCK_STALE ) {
			return null;
		}
		$this->release_lock( $held );
		return $this->insert_lock( $value ) ? $value : null;
	}

	/**
	 * @param string $value Lock value.
	 * @return bool Whether this call created the row.
	 */
	private function insert_lock( string $value ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The row is the lock.
		$rows = $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)', $wpdb->options, self::LOCK, $value, 'off' ) );
		return 1 === (int) $rows;
	}

	/**
	 * @return string The lock's value straight from the table ('' when free).
	 */
	private function stored_lock(): string {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The cache can hold a stale value.
		return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, self::LOCK ) );
	}

	/**
	 * Delete the lock only when it still holds this value.
	 *
	 * @param string $value Lock value.
	 * @return void
	 */
	private function release_lock( string $value ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Matching on the value keeps one request from deleting another's lock.
		$wpdb->delete(
			$wpdb->options,
			array(
				'option_name'  => self::LOCK,
				'option_value' => $value,
			)
		);
	}

	/**
	 * @return float Seconds now.
	 */
	private function now(): float {
		return null !== $this->clock ? (float) ( $this->clock )() : microtime( true );
	}
}
