<?php
/**
 * Transaction repository.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Subscriptions;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value, WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Custom plugin tables and reporting queries intentionally use wpdb with sanitized values.

/**
 * Repository for managing transactions.
 *
 * @package PaywallProjectAccess
 */
final class TransactionRepository {

	public const KIND_NEW         = 'new';
	public const KIND_RENEWAL     = 'renewal';
	public const KIND_PLAN_CHANGE = 'plan_change';

	/**
	 * Get the database table name.
	 *
	 * @return string Table name.
	 */
	public function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'ppaccess_transactions';
	}

	/**
	 * Record a transaction.
	 *
	 * @param array $data     Transaction data.
	 * @param bool  $announce Fire ppaccess_transaction_recorded (admin email, Zapier, CRM, analytics).
	 *                        False for past payments copied in as history.
	 * @return int Transaction ID.
	 */
	public function record( array $data, bool $announce = true ): int {
		global $wpdb;
		$data = array_merge(
			array(
				'user_id'            => 0,
				'level_id'           => 0,
				'gateway'            => 'stripe',
				'gateway_txn_id'     => null,
				'gateway_session_id' => null,
				'amount'             => 0,
				'currency'           => 'USD',
				'status'             => 'pending',
				'metadata'           => null,
				'created_at'         => current_time( 'mysql', true ),
			),
			$data
		);
		if ( is_array( $data['metadata'] ) ) {
			$data['metadata'] = wp_json_encode( $data['metadata'] );
		}
		$wpdb->insert( $this->table(), $data );
		$id = (int) $wpdb->insert_id;
		if ( $id > 0 && $announce ) {
			$transaction       = $data;
			$transaction['id'] = $id;
			if ( is_string( $transaction['metadata'] ) && '' !== $transaction['metadata'] ) {
				$decoded = json_decode( $transaction['metadata'], true );
				if ( is_array( $decoded ) ) {
					$transaction['metadata'] = $decoded;
				}
			}
			do_action( 'ppaccess_transaction_recorded', (int) $transaction['user_id'], $transaction );
		}
		return $id;
	}

	/**
	 * Find a transaction by its primary key.
	 *
	 * @param int $id Transaction ID.
	 * @return array|null Transaction row or null.
	 */
	public function find( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE id = %d LIMIT 1', $this->table(), $id ),
			ARRAY_A
		);
		return $row ? $row : null;
	}

	/**
	 * Find transaction by gateway transaction ID.
	 *
	 * @param string $gateway Gateway name.
	 * @param string $txn_id Transaction ID.
	 * @return array|null Transaction or null.
	 */
	public function find_by_gateway_txn( string $gateway, string $txn_id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE gateway = %s AND gateway_txn_id = %s LIMIT 1', $this->table(), $gateway, $txn_id ),
			ARRAY_A
		);
		return $row ? $row : null;
	}

	/**
	 * Update transaction status.
	 *
	 * @param int    $id Transaction ID.
	 * @param string $status New status.
	 * @return void
	 */
	public function update_status( int $id, string $status ): void {
		global $wpdb;
		$before = 'refunded' === $status ? $this->find( $id ) : null;
		$wpdb->update( $this->table(), array( 'status' => $status ), array( 'id' => $id ) );
		if ( null !== $before && 'refunded' !== (string) $before['status'] ) {
			$this->announce_refund( $id, (float) $before['amount'], (float) ( $before['amount_refunded'] ?? 0 ) );
		}
	}

	/**
	 * Record a refund against a transaction. The stored amount only ever grows,
	 * so a late or replayed event cannot lower it.
	 *
	 * @param int    $id              Transaction ID.
	 * @param string $status          New status.
	 * @param float  $amount_refunded Total refunded so far, in major units.
	 * @return void
	 */
	public function update_refund( int $id, string $status, float $amount_refunded ): void {
		global $wpdb;
		$amount   = number_format( $amount_refunded, 2, '.', '' );
		$previous = (float) $wpdb->get_var( $wpdb->prepare( 'SELECT amount_refunded FROM %i WHERE id = %d', $this->table(), $id ) );
		$changed  = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET status = %s, amount_refunded = %s WHERE id = %d AND amount_refunded <= %s',
				$this->table(),
				$status,
				$amount,
				$id,
				$amount
			)
		);
		if ( $changed ) {
			$this->announce_refund( $id, (float) $amount, $previous );
		}
	}

	/**
	 * Tell listeners how much more of a transaction was refunded.
	 *
	 * @param int   $id       Transaction ID.
	 * @param float $total    Total refunded now, in major units.
	 * @param float $previous Total refunded before, in major units.
	 * @return void
	 */
	private function announce_refund( int $id, float $total, float $previous ): void {
		if ( round( $total, 2 ) > round( $previous, 2 ) ) {
			do_action( 'ppaccess_transaction_refunded', $id, $total, $previous );
		}
	}

	/**
	 * Get recent transactions for user.
	 *
	 * @param int $user_id User ID.
	 * @param int $limit Limit.
	 * @return array List of transactions.
	 */
	public function recent_for_user( int $user_id, int $limit = 25 ): array {
		global $wpdb;
		return (array) $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM %i WHERE user_id = %d ORDER BY created_at DESC LIMIT %d', $this->table(), $user_id, $limit ),
			ARRAY_A
		);
	}

	/**
	 * Whether a user has completed a payment, refunded or not.
	 *
	 * @param int    $user_id User ID.
	 * @param string $since   Only count payments at or after this UTC datetime; '' for ever.
	 * @return bool
	 */
	public function has_completed_for_user( int $user_id, string $since = '' ): bool {
		global $wpdb;
		return null !== $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE user_id = %d AND status IN ( %s, %s, %s ) AND created_at >= %s LIMIT 1',
				$this->table(),
				$user_id,
				'succeeded',
				'partially_refunded',
				'refunded',
				'' !== $since ? $since : '1970-01-01 00:00:00'
			)
		);
	}

	/**
	 * Sum succeeded transactions by metadata source.
	 *
	 * @param string $source Source.
	 * @param string $from From date.
	 * @param string $to To date.
	 * @return float Sum.
	 */
	public function sum_succeeded_by_metadata_source( string $source, string $from, string $to ): float {
		global $wpdb;
		return (float) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COALESCE(SUM(amount - amount_refunded), 0) FROM %i WHERE status IN (%s, %s) AND metadata LIKE %s AND created_at BETWEEN %s AND %s',
				$this->table(),
				'succeeded',
				'partially_refunded',
				$this->metadata_source_like( $source ),
				$from,
				$to
			)
		);
	}

	/**
	 * Count succeeded transactions by metadata source.
	 *
	 * @param string $source Source.
	 * @param string $from From date.
	 * @param string $to To date.
	 * @return int Count.
	 */
	public function count_succeeded_by_metadata_source( string $source, string $from, string $to ): int {
		global $wpdb;
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE status IN (%s, %s) AND metadata LIKE %s AND created_at BETWEEN %s AND %s',
				$this->table(),
				'succeeded',
				'partially_refunded',
				$this->metadata_source_like( $source ),
				$from,
				$to
			)
		);
	}

	/**
	 * What a payment was for: 'renewal', 'plan_change' or 'new'.
	 *
	 * Stripe says which on the invoice (billing_reason). WooCommerce renewal
	 * orders are flagged `renewal` and Authorize.net renewals `type: renewal`
	 * when they are recorded. Anything else, such as a checkout or a one-time
	 * purchase, is a new subscription.
	 *
	 * @param array<string,mixed> $transaction Transaction row; metadata may still be JSON.
	 * @return string
	 */
	public static function payment_kind( array $transaction ): string {
		$metadata = $transaction['metadata'] ?? array();
		if ( is_string( $metadata ) ) {
			$metadata = json_decode( $metadata, true );
		}
		$metadata = is_array( $metadata ) ? $metadata : array();
		$reason   = (string) ( $metadata['billing_reason'] ?? '' );

		if ( 'subscription_cycle' === $reason || ! empty( $metadata['renewal'] ) || 'renewal' === ( $metadata['type'] ?? '' ) ) {
			return self::KIND_RENEWAL;
		}
		if ( 'subscription_update' === $reason ) {
			return self::KIND_PLAN_CHANGE;
		}
		return self::KIND_NEW;
	}

	/**
	 * Each reader's latest subscription payment: when it was made and what
	 * it was for (see payment_kind()).
	 *
	 * A subscription payment is one that kept money (succeeded or partly
	 * refunded), for a level, by a reader. Gifts (no reader), add-on extras
	 * (no level), free trials and fully refunded payments do not count.
	 *
	 * @param int[] $user_ids Users to look up.
	 * @return array<int,array{at:int,kind:string}> By user ID; users with no payment are left out.
	 */
	public function latest_subscription_payments( array $user_ids ): array {
		global $wpdb;
		$user_ids = array_values( array_unique( array_filter( array_map( 'intval', $user_ids ) ) ) );
		if ( array() === $user_ids ) {
			return array();
		}
		$placeholders = implode( ', ', array_fill( 0, count( $user_ids ), '%d' ) );
		$rows         = (array) $wpdb->get_results(
			$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- One %d placeholder per user ID.
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- One %d placeholder per user ID.
				"SELECT user_id, created_at, metadata FROM %i WHERE status IN ( %s, %s ) AND amount > 0 AND level_id > 0 AND user_id IN ( {$placeholders} ) ORDER BY created_at DESC, id DESC",
				$this->table(),
				'succeeded',
				'partially_refunded',
				...$user_ids
			),
			ARRAY_A
		);
		$out = array();
		foreach ( $rows as $row ) {
			$user_id = (int) ( $row['user_id'] ?? 0 );
			if ( isset( $out[ $user_id ] ) ) {
				continue;
			}
			$at = strtotime( (string) ( $row['created_at'] ?? '' ) . ' UTC' );
			if ( false === $at ) {
				continue;
			}
			$out[ $user_id ] = array(
				'at'   => $at,
				'kind' => self::payment_kind( $row ),
			);
		}
		return $out;
	}

	/**
	 * When every reader last made a subscription payment (same rule as
	 * latest_subscription_payments()).
	 *
	 * @return array<int,int> Unix time by user ID.
	 */
	public function latest_subscription_payment_times(): array {
		global $wpdb;
		$rows = (array) $wpdb->get_results( $this->latest_subscription_payment_table(), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared in latest_subscription_payment_table().
		$out  = array();
		foreach ( $rows as $row ) {
			$at = strtotime( (string) ( $row['last_paid'] ?? '' ) . ' UTC' );
			if ( false !== $at ) {
				$out[ (int) $row['user_id'] ] = $at;
			}
		}
		return $out;
	}

	/**
	 * A derived table of each reader's latest subscription payment, with
	 * columns user_id and last_paid, to join a user query on.
	 *
	 * @return string SQL, already prepared.
	 */
	public function latest_subscription_payment_table(): string {
		global $wpdb;
		return (string) $wpdb->prepare(
			'SELECT user_id, MAX(created_at) AS last_paid FROM %i WHERE status IN ( %s, %s ) AND amount > 0 AND level_id > 0 AND user_id > 0 GROUP BY user_id',
			$this->table(),
			'succeeded',
			'partially_refunded'
		);
	}

	/**
	 * Get metadata source LIKE pattern.
	 *
	 * @param string $source Source.
	 * @return string LIKE pattern.
	 */
	private function metadata_source_like( string $source ): string {
		global $wpdb;
		return '%' . $wpdb->esc_like( '"source":"' . $source . '"' ) . '%';
	}
}
