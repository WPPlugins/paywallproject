<?php
/**
 * Coupon repository.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Subscriptions;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value, WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Custom plugin tables and reporting queries intentionally use wpdb with sanitized values.

/**
 * Repository for managing coupons.
 *
 * @package PaywallProjectAccess
 */
final class CouponRepository {

	/**
	 * Get the database table name.
	 *
	 * @return string Table name.
	 */
	private function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'ppaccess_coupons';
	}

	/**
	 * Get all coupons.
	 *
	 * @param bool $include_inactive Whether to include inactive coupons.
	 * @return array List of coupons.
	 */
	public function all( bool $include_inactive = false ): array {
		global $wpdb;
		if ( $include_inactive ) {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC', $this->table() ), ARRAY_A );
		} else {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE status = %s ORDER BY id DESC', $this->table(), 'active' ), ARRAY_A );
		}
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Find a coupon by ID.
	 *
	 * @param int $id Coupon ID.
	 * @return array|null Coupon data or null.
	 */
	public function find( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $this->table(), $id ), ARRAY_A );
		return $row ? $row : null;
	}

	/**
	 * Find a coupon by code, whatever its status.
	 *
	 * @param string $code Coupon code.
	 * @return array|null Coupon data or null.
	 */
	public function find_by_code( string $code ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE code = %s LIMIT 1', $this->table(), strtoupper( $code ) ), ARRAY_A );
		return $row ? $row : null;
	}

	/**
	 * Find an active coupon by code.
	 *
	 * @param string $code Coupon code.
	 * @return array|null Coupon data or null.
	 */
	public function find_active_by_code( string $code ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE code = %s AND status = 'active' LIMIT 1", $this->table(), strtoupper( $code ) ), ARRAY_A );
		if ( ! $row ) {
			return null;
		}
		if ( ! empty( $row['expires_at'] ) && strtotime( (string) $row['expires_at'] ) < time() ) {
			return null;
		}
		if ( ! empty( $row['max_redemptions'] ) && (int) $row['redemptions'] >= (int) $row['max_redemptions'] ) {
			return null;
		}
		return $row;
	}

	/**
	 * Check if a coupon applies to a level.
	 *
	 * @param array $coupon Coupon data.
	 * @param int   $level_id Level ID.
	 * @return bool True if applies.
	 */
	public function applies_to_level( array $coupon, int $level_id ): bool {
		if ( empty( $coupon['level_ids'] ) ) {
			return true;
		}
		$ids = json_decode( (string) $coupon['level_ids'], true );
		if ( ! is_array( $ids ) || empty( $ids ) ) {
			return true;
		}
		return in_array( $level_id, array_map( 'absint', $ids ), true );
	}

	/**
	 * Count one redemption unless the coupon has reached its limit, in one
	 * statement so two concurrent claims of the last redemption cannot both
	 * win. A NULL or zero max_redemptions means no limit.
	 *
	 * @param int $coupon_id Coupon ID.
	 * @return bool Whether exactly one row changed.
	 */
	public function increment_redemptions( int $coupon_id ): bool {
		global $wpdb;
		return 1 === $wpdb->query( $wpdb->prepare( 'UPDATE %i SET redemptions = redemptions + 1 WHERE id = %d AND ( max_redemptions IS NULL OR max_redemptions = 0 OR redemptions < max_redemptions )', $this->table(), $coupon_id ) );
	}

	/**
	 * Give back one redemption counted for an apply that then failed.
	 *
	 * @param int $coupon_id Coupon ID.
	 * @return bool Whether exactly one row changed.
	 */
	public function release_redemption( int $coupon_id ): bool {
		global $wpdb;
		return 1 === $wpdb->query( $wpdb->prepare( 'UPDATE %i SET redemptions = redemptions - 1 WHERE id = %d AND redemptions > 0', $this->table(), $coupon_id ) );
	}

	/**
	 * Set Stripe coupon ID.
	 *
	 * @param int    $coupon_id Coupon ID.
	 * @param string $stripe_coupon_id Stripe coupon ID.
	 * @return void
	 */
	public function set_stripe_coupon_id( int $coupon_id, string $stripe_coupon_id ): void {
		global $wpdb;
		$wpdb->update(
			$this->table(),
			array( 'stripe_coupon_id' => $stripe_coupon_id ),
			array( 'id' => $coupon_id )
		);
	}

	/**
	 * Save a coupon.
	 *
	 * @param array $data Coupon data.
	 * @return int Coupon ID.
	 */
	public function save( array $data ): int {
		global $wpdb;
		$id = (int) ( $data['id'] ?? 0 );
		unset( $data['id'] );
		$data['code'] = strtoupper( (string) $data['code'] );
		if ( isset( $data['level_ids'] ) && is_array( $data['level_ids'] ) ) {
			$data['level_ids'] = wp_json_encode( $data['level_ids'] );
		}
		if ( $id > 0 ) {
			$wpdb->update( $this->table(), $data, array( 'id' => $id ) );
			return $id;
		}
		$data['created_at'] = current_time( 'mysql', true );
		$wpdb->insert( $this->table(), $data );
		return (int) $wpdb->insert_id;
	}

	/**
	 * Delete a coupon (soft delete).
	 *
	 * @param int $id Coupon ID.
	 * @return void
	 */
	public function delete( int $id ): void {
		global $wpdb;
		$wpdb->update( $this->table(), array( 'status' => 'deleted' ), array( 'id' => $id ) );
	}
}
