<?php
/**
 * Extras storage.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Extras;

use PaywallProjectAccess\Database\TableRegistry;
use PaywallProjectAccess\Domain\Extra;

/**
 * Reads and writes the extras table.
 *
 * @package PaywallProjectAccess
 */
class ExtraRepository {

	/**
	 * Autoloaded option: 1 once any extra is on sale, so checkout and My
	 * Account skip every extras query on sites that sell none.
	 */
	public const ANY_OPTION = 'ppaccess_extras_on_sale';

	/**
	 * Whether this site sells any extra.
	 *
	 * @return bool
	 */
	public static function any_on_sale(): bool {
		return 1 === (int) get_option( self::ANY_OPTION, 0 );
	}

	/**
	 * Table name.
	 *
	 * @return string
	 */
	private function table(): string {
		global $wpdb;
		return $wpdb->prefix . TableRegistry::EXTRAS;
	}

	/**
	 * Every extra, active first, in the publisher's order.
	 *
	 * @param bool $include_archived Whether to include archived extras.
	 * @return Extra[]
	 */
	public function all( bool $include_archived = true ): array {
		global $wpdb;
		$sql  = $include_archived
			? $wpdb->prepare( 'SELECT * FROM %i ORDER BY status ASC, position ASC, id ASC', $this->table() )
			: $wpdb->prepare( 'SELECT * FROM %i WHERE status = %s ORDER BY position ASC, id ASC', $this->table(), Extra::ACTIVE );
		$rows = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
		return array_map( array( Extra::class, 'from_row' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * One extra.
	 *
	 * @param int $id Row id.
	 * @return Extra|null
	 */
	public function find( int $id ): ?Extra {
		if ( $id <= 0 ) {
			return null;
		}
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $this->table(), $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table.
		return is_array( $row ) ? Extra::from_row( $row ) : null;
	}

	/**
	 * Create or update an extra.
	 *
	 * @param array<string,mixed> $data Columns; `id` 0 creates.
	 * @return int Row id, or 0 when the write failed.
	 */
	public function save( array $data ): int {
		global $wpdb;
		$now = current_time( 'mysql', true );
		$row = array(
			'name'        => (string) ( $data['name'] ?? '' ),
			'description' => (string) ( $data['description'] ?? '' ),
			'image_ids'   => wp_json_encode( array_values( array_map( 'absint', (array) ( $data['image_ids'] ?? array() ) ) ) ),
			'price'       => (float) ( $data['price'] ?? 0 ),
			'currency'    => strtoupper( (string) ( $data['currency'] ?? 'USD' ) ),
			'billing'     => (string) ( $data['billing'] ?? Extra::ONCE ),
			'physical'    => ! empty( $data['physical'] ) ? 1 : 0,
			'sizes'       => wp_json_encode( array_values( array_map( 'strval', (array) ( $data['sizes'] ?? array() ) ) ) ),
			'stock'       => isset( $data['stock'] ) && null !== $data['stock'] && '' !== (string) $data['stock'] ? max( 0, (int) $data['stock'] ) : null,
			'status'      => Extra::ARCHIVED === ( $data['status'] ?? '' ) ? Extra::ARCHIVED : Extra::ACTIVE,
			'position'    => (int) ( $data['position'] ?? 0 ),
			'sale_price'  => isset( $data['sale_price'] ) && null !== $data['sale_price'] ? round( (float) $data['sale_price'], 2 ) : null,
			'sale_starts' => isset( $data['sale_starts'] ) && (int) $data['sale_starts'] > 0 ? gmdate( 'Y-m-d H:i:s', (int) $data['sale_starts'] ) : null,
			'sale_ends'   => isset( $data['sale_ends'] ) && (int) $data['sale_ends'] > 0 ? gmdate( 'Y-m-d H:i:s', (int) $data['sale_ends'] ) : null,
			'updated_at'  => $now,
		);
		$id  = (int) ( $data['id'] ?? 0 );
		if ( $id > 0 ) {
			$ok = false !== $wpdb->update( $this->table(), $row, array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table.
		} else {
			$row['created_at'] = $now;
			$ok                = false !== $wpdb->insert( $this->table(), $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin-owned table.
			$id                = $ok ? (int) $wpdb->insert_id : 0;
		}
		$this->refresh_flag();
		return $ok ? $id : 0;
	}

	/**
	 * Remember the Stripe product and price an extra bills with.
	 *
	 * @param int    $id         Row id.
	 * @param string $product_id Stripe product id.
	 * @param string $price_id   Stripe price id.
	 * @return void
	 */
	public function set_stripe_ids( int $id, string $product_id, string $price_id ): void {
		global $wpdb;
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table.
			$this->table(),
			array(
				'stripe_product_id' => $product_id,
				'stripe_price_id'   => $price_id,
			),
			array( 'id' => $id )
		);
	}

	/**
	 * Take one from stock, never below zero. Unlimited stock is untouched.
	 *
	 * @param int $id       Row id.
	 * @param int $quantity How many sold.
	 * @return void
	 */
	public function take_stock( int $id, int $quantity = 1 ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET stock = GREATEST( stock - %d, 0 ) WHERE id = %d AND stock IS NOT NULL', $this->table(), max( 1, $quantity ), $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table.
		$this->refresh_flag();
	}

	/**
	 * Recompute the on-sale flag.
	 *
	 * @return void
	 */
	public function refresh_flag(): void {
		global $wpdb;
		$count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE status = %s AND price > 0 AND ( stock IS NULL OR stock > 0 )', $this->table(), Extra::ACTIVE ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table.
		update_option( self::ANY_OPTION, $count > 0 ? 1 : 0, true );
	}
}
