<?php
/**
 * LevelRepository — CRUD for ppaccess_levels.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Subscriptions;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value, WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Custom plugin tables and reporting queries intentionally use wpdb with sanitized values.

use PaywallProjectAccess\Domain\Level;

/**
 * Repository for managing subscription levels.
 *
 * @package PaywallProjectAccess
 */
final class LevelRepository {

	/**
	 * Get the database table name.
	 *
	 * @return string Table name.
	 */
	private function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'ppaccess_levels';
	}

	/**
	 * Get all levels.
	 *
	 * @param bool $include_deleted Whether to include deleted levels.
	 * @return Level[] List of levels.
	 */
	public function all( bool $include_deleted = false ): array {
		global $wpdb;
		if ( $include_deleted ) {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY position ASC, id ASC', $this->table() ), ARRAY_A );
		} else {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE status <> %s ORDER BY position ASC, id ASC', $this->table(), 'deleted' ), ARRAY_A );
		}
		return array_map( static fn( array $r ) => Level::from_row( $r ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Find a level by ID.
	 *
	 * @param int $id Level ID.
	 * @return Level|null Level or null.
	 */
	public function find( int $id ): ?Level {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $this->table(), $id ), ARRAY_A );
		return $row ? Level::from_row( $row ) : null;
	}

	/**
	 * Find a level by slug.
	 *
	 * @param string $slug Level slug.
	 * @return Level|null Level or null.
	 */
	public function find_by_slug( string $slug ): ?Level {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE slug = %s', $this->table(), $slug ), ARRAY_A );
		return $row ? Level::from_row( $row ) : null;
	}

	/**
	 * Save a level.
	 *
	 * @param array $data Level data.
	 * @return int Level ID.
	 */
	public function save( array $data ): int {
		global $wpdb;
		$now    = current_time( 'mysql', true );
		$data   = $this->prepare_for_db( $data );
		$id     = (int) ( $data['id'] ?? 0 );
		$format = array(
			'%s',
			'%s',
			'%s',
			'%f',
			'%s',
			'%s',
			'%d',
			'%d',
			'%s',
			'%s',
			'%d',
			'%s',
			'%s',
			'%d',
			'%s',
			'%s',
			'%s',
		);

		if ( $id > 0 ) {
			unset( $data['id'] );
			$data['updated_at'] = $now;
			$wpdb->update( $this->table(), $data, array( 'id' => $id ) );
			return $id;
		}

		$data['created_at'] = $now;
		$data['updated_at'] = $now;
		$wpdb->insert( $this->table(), $data );
		return (int) $wpdb->insert_id;
	}

	/**
	 * Delete a level (soft delete).
	 *
	 * @param int $id Level ID.
	 * @return void
	 */
	public function delete( int $id ): void {
		global $wpdb;
		$wpdb->update(
			$this->table(),
			array(
				'status'     => 'deleted',
				'updated_at' => current_time( 'mysql', true ),
			),
			array( 'id' => $id )
		);
	}

	/**
	 * Set Stripe product and price IDs.
	 *
	 * @param int         $id Level ID.
	 * @param string|null $product_id Stripe product ID.
	 * @param string|null $price_id Stripe price ID.
	 * @return void
	 */
	public function set_stripe_ids( int $id, ?string $product_id, ?string $price_id ): void {
		global $wpdb;
		$wpdb->update(
			$this->table(),
			array(
				'stripe_product_id' => $product_id,
				'stripe_price_id'   => $price_id,
				'updated_at'        => current_time( 'mysql', true ),
			),
			array( 'id' => $id )
		);
	}

	/**
	 * Set the position of a level.
	 *
	 * @param int $id       Level ID.
	 * @param int $position New position value.
	 * @return void
	 */
	public function set_position( int $id, int $position ): void {
		global $wpdb;
		$wpdb->update(
			$this->table(),
			array( 'position' => $position ),
			array( 'id' => $id )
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
		foreach ( array( 'id', 'slug', 'name', 'description', 'price', 'currency', 'interval', 'interval_count', 'trial_days', 'trial_type', 'trial_amount', 'trial_period_count', 'trial_period_unit', 'trial_discount_amount', 'post_types', 'taxonomies', 'access_rules', 'recurring', 'form_fields', 'checkout_form_layout', 'checkout_page_template', 'stripe_product_id', 'stripe_price_id', 'group_accounts', 'group_seats', 'article_gifts', 'article_gifts_quota', 'surcharge_enabled', 'surcharge_amount_cents', 'surcharge_postal_codes', 'tos_enabled', 'tos_text', 'hidden_from_subscribe', 'disable_direct_signup', 'free_email_domains', 'domain_notice', 'subscribe_button_label', 'custom_amount_enabled', 'custom_amount_min', 'custom_amount_max', 'custom_amount_default', 'position', 'status' ) as $k ) {
			if ( ! array_key_exists( $k, $data ) ) {
				continue;
			}
			$v = $data[ $k ];
			if ( in_array( $k, array( 'post_types', 'taxonomies', 'access_rules', 'form_fields', 'surcharge_postal_codes', 'free_email_domains' ), true ) && is_array( $v ) ) {
				$v = wp_json_encode( $v );
			}
			$out[ $k ] = $v;
		}
		return $out;
	}
}
