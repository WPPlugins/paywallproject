<?php
/**
 * Extra orders storage.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Extras;

use PaywallProjectAccess\Database\TableRegistry;
use PaywallProjectAccess\Domain\ExtraOrder;

/**
 * Reads and writes the extra orders table.
 *
 * @package PaywallProjectAccess
 */
class ExtraOrders {

	/**
	 * Table name.
	 *
	 * @return string
	 */
	private function table(): string {
		global $wpdb;
		return $wpdb->prefix . TableRegistry::EXTRA_ORDERS;
	}

	/**
	 * A reader's orders, newest first.
	 *
	 * @param int $user_id Reader.
	 * @return ExtraOrder[]
	 */
	public function for_user( int $user_id ): array {
		if ( $user_id <= 0 || ( ! ExtraRepository::any_on_sale() && ! $this->has_any( $user_id ) ) ) {
			return array();
		}
		return $this->rows( 'SELECT * FROM %i WHERE user_id = %d ORDER BY id DESC', $user_id );
	}

	/**
	 * Whether the reader has ever bought an extra (so My Account still shows
	 * their orders after a publisher stops selling extras).
	 *
	 * @param int $user_id Reader.
	 * @return bool
	 */
	private function has_any( int $user_id ): bool {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE user_id = %d LIMIT 1', $this->table(), $user_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table.
	}

	/**
	 * One order.
	 *
	 * @param int $id Row id.
	 * @return ExtraOrder|null
	 */
	public function find( int $id ): ?ExtraOrder {
		$rows = $this->rows( 'SELECT * FROM %i WHERE id = %d', $id );
		return $rows[0] ?? null;
	}

	/**
	 * The order a Stripe subscription bills.
	 *
	 * @param string $subscription_id Stripe subscription id.
	 * @return ExtraOrder|null
	 */
	public function by_subscription( string $subscription_id ): ?ExtraOrder {
		if ( '' === $subscription_id ) {
			return null;
		}
		$rows = $this->rows( 'SELECT * FROM %i WHERE subscription_id = %s LIMIT 1', $subscription_id );
		return $rows[0] ?? null;
	}

	/**
	 * Orders one PaymentIntent paid for.
	 *
	 * @param string $payment_intent_id Stripe PaymentIntent id.
	 * @return ExtraOrder[]
	 */
	public function by_payment_intent( string $payment_intent_id ): array {
		if ( '' === $payment_intent_id ) {
			return array();
		}
		return $this->rows( 'SELECT * FROM %i WHERE payment_intent_id = %s ORDER BY id ASC', $payment_intent_id );
	}

	/**
	 * Orders bought with a gift.
	 *
	 * @param int $gift_id Gift id.
	 * @return ExtraOrder[]
	 */
	public function for_gift( int $gift_id ): array {
		if ( $gift_id <= 0 ) {
			return array();
		}
		return $this->rows( 'SELECT * FROM %i WHERE gift_id = %d ORDER BY id ASC', $gift_id );
	}

	/**
	 * Physical one-time orders waiting to be mailed, oldest first.
	 *
	 * @return ExtraOrder[]
	 */
	public function to_ship(): array {
		return $this->rows( "SELECT * FROM %i WHERE status = %s AND subscription_id = '' AND ship_to <> '' ORDER BY id ASC", ExtraOrder::PAID );
	}

	/**
	 * How many orders wait to be mailed.
	 *
	 * @return int
	 */
	public function to_ship_count(): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE status = %s AND subscription_id = '' AND ship_to <> ''", $this->table(), ExtraOrder::PAID ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table.
	}

	/**
	 * Shipped orders, newest first.
	 *
	 * @param int $limit Most to return.
	 * @return ExtraOrder[]
	 */
	public function shipped( int $limit = 200 ): array {
		return $this->rows( 'SELECT * FROM %i WHERE status = %s ORDER BY shipped_at DESC, id DESC LIMIT %d', ExtraOrder::SHIPPED, max( 1, $limit ) );
	}

	/**
	 * Live recurring orders for some extras, for the print mailing list.
	 *
	 * @param int[]    $extra_ids Extras.
	 * @param string[] $statuses  Statuses to include.
	 * @return ExtraOrder[]
	 */
	public function recurring_for( array $extra_ids, array $statuses ): array {
		$extra_ids = array_values( array_filter( array_map( 'absint', $extra_ids ) ) );
		$statuses  = array_values( array_filter( array_map( 'sanitize_key', $statuses ) ) );
		if ( array() === $extra_ids || array() === $statuses ) {
			return array();
		}
		global $wpdb;
		$ids_in    = implode( ',', array_fill( 0, count( $extra_ids ), '%d' ) );
		$status_in = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
		$sql       = $wpdb->prepare( "SELECT * FROM %i WHERE subscription_id <> '' AND extra_id IN ({$ids_in}) AND status IN ({$status_in}) ORDER BY user_id ASC", array_merge( array( $this->table() ), $extra_ids, $statuses ) ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Placeholders built above.
		$rows      = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
		return array_map( array( ExtraOrder::class, 'from_row' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Add an order.
	 *
	 * @param array<string,mixed> $data Columns.
	 * @return int Row id, or 0 when the write failed.
	 */
	public function insert( array $data ): int {
		global $wpdb;
		$now = current_time( 'mysql', true );
		$ok  = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin-owned table.
			$this->table(),
			array(
				'user_id'           => (int) $data['user_id'],
				'extra_id'          => (int) $data['extra_id'],
				'status'            => (string) $data['status'],
				'size'              => (string) ( $data['size'] ?? '' ),
				'quantity'          => max( 1, (int) ( $data['quantity'] ?? 1 ) ),
				'amount_cents'      => (int) ( $data['amount_cents'] ?? 0 ),
				'currency'          => strtoupper( (string) ( $data['currency'] ?? 'USD' ) ),
				'subscription_id'   => (string) ( $data['subscription_id'] ?? '' ),
				'payment_intent_id' => (string) ( $data['payment_intent_id'] ?? '' ),
				'ship_to'           => ! empty( $data['ship_to'] ) ? (string) wp_json_encode( $data['ship_to'] ) : '',
				'expires_at'        => (int) ( $data['expires_at'] ?? 0 ),
				'gift_id'           => (int) ( $data['gift_id'] ?? 0 ),
				'created_at'        => $now,
				'updated_at'        => $now,
			)
		);
		return false !== $ok ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Change an order.
	 *
	 * @param int                 $id     Row id.
	 * @param array<string,mixed> $values Columns to write.
	 * @return bool
	 */
	public function update( int $id, array $values ): bool {
		global $wpdb;
		$allowed = array( 'status', 'carrier', 'tracking_number', 'shipped_at', 'expires_at', 'payment_intent_id', 'subscription_id', 'approve_url' );
		$data    = array_intersect_key( $values, array_flip( $allowed ) );
		if ( array() === $data ) {
			return true;
		}
		$data['updated_at'] = current_time( 'mysql', true );
		return false !== $wpdb->update( $this->table(), $data, array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table.
	}

	/**
	 * Run a SELECT with the table as its first placeholder.
	 *
	 * @param string $sql  Query with %i for the table first.
	 * @param mixed  ...$args Other placeholder values.
	 * @return ExtraOrder[]
	 */
	private function rows( string $sql, mixed ...$args ): array {
		global $wpdb;
		$prepared = $wpdb->prepare( $sql, $this->table(), ...$args ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Callers pass literal SQL with placeholders.
		$rows     = $wpdb->get_results( $prepared, ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
		return array_map( array( ExtraOrder::class, 'from_row' ), is_array( $rows ) ? $rows : array() );
	}
}
