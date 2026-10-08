<?php
/**
 * IpExceptionRepository — CRUD for ppaccess_ip_exceptions.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Restrictions;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Custom plugin tables and reporting queries intentionally use wpdb with sanitized values.

/**
 * Repository for managing IP exceptions.
 *
 * @package PaywallProjectAccess
 */
final class IpExceptionRepository {

	/**
	 * Get the database table name.
	 *
	 * @return string Table name.
	 */
	private function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'ppaccess_ip_exceptions';
	}

	/**
	 * Get all IP exceptions.
	 *
	 * @param bool $include_deleted Whether to include deleted exceptions.
	 * @return array List of IP exceptions.
	 */
	public function all( bool $include_deleted = false ): array {
		global $wpdb;
		if ( $include_deleted ) {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC', $this->table() ), ARRAY_A );
		} else {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE status <> %s ORDER BY id DESC', $this->table(), 'deleted' ), ARRAY_A );
		}
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Find an IP exception by ID.
	 *
	 * @param int $id Exception ID.
	 * @return array|null Exception or null.
	 */
	public function find( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $this->table(), $id ), ARRAY_A );
		return $row ? (array) $row : null;
	}

	/**
	 * Save an IP exception.
	 *
	 * @param array $data Exception data.
	 * @return int Exception ID.
	 */
	public function save( array $data ): int {
		global $wpdb;
		$now  = current_time( 'mysql', true );
		$id   = (int) ( $data['id'] ?? 0 );
		$data = $this->prepare_for_db( $data );

		if ( $id > 0 ) {
			unset( $data['id'] );
			$wpdb->update( $this->table(), $data, array( 'id' => $id ), array( '%s', '%s', '%s', '%s' ), array( '%d' ) );
			return $id;
		}

		$data['created_at'] = $now;
		$wpdb->insert( $this->table(), $data, array( '%s', '%s', '%s', '%s', '%s' ) );
		return (int) $wpdb->insert_id;
	}

	/**
	 * Delete an IP exception (soft delete).
	 *
	 * @param int $id Exception ID.
	 * @return void
	 */
	public function delete( int $id ): void {
		global $wpdb;
		$wpdb->update(
			$this->table(),
			array(
				'status' => 'deleted',
			),
			array( 'id' => $id ),
			array( '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Prepare data for database.
	 *
	 * @param array $data Raw data.
	 * @return array Prepared data.
	 */
	private function prepare_for_db( array $data ): array {
		$out = array();
		foreach ( array( 'id', 'group_name', 'cidr', 'notes', 'status', 'created_at' ) as $k ) {
			if ( ! array_key_exists( $k, $data ) ) {
				continue;
			}
			$out[ $k ] = $data[ $k ];
		}
		return $out;
	}
}
