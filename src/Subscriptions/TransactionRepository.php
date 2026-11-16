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
	 * @param array $data Transaction data.
	 * @return int Transaction ID.
	 */
	public function record( array $data ): int {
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
		if ( $id > 0 ) {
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
