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
use PaywallProjectAccess\Domain\Subscriber;

/**
 * Repository for managing subscription levels.
 *
 * @package PaywallProjectAccess
 */
final class LevelRepository {

	/**
	 * Autoloaded option holding the ids of every level flagged as an add-on.
	 */
	public const ADDON_INDEX_OPTION = 'ppaccess_addon_level_ids';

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
	 * @return int Level ID, or 0 when the write failed.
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
			$result             = $wpdb->update( $this->table(), $data, array( 'id' => $id ) );
			if ( array_key_exists( 'addon', $data ) || array_key_exists( 'offer_levels', $data ) || array_key_exists( 'include_levels', $data ) ) {
				$this->refresh_addon_index();
			}
			return false === $result ? 0 : $id;
		}

		$data['created_at'] = $now;
		$data['updated_at'] = $now;
		$wpdb->insert( $this->table(), $data );
		if ( ! empty( $data['addon'] ) || ! empty( $data['offer_levels'] ) || ! empty( $data['include_levels'] ) ) {
			$this->refresh_addon_index();
		}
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
		$this->refresh_addon_index();
	}

	/**
	 * Ids of every level a reader can hold on top of their plan: levels
	 * another level offers at checkout ("Add-ons at checkout"), and older
	 * levels flagged as add-on only. Empty on a site that sells no add-ons,
	 * which lets the add-on code skip its work there.
	 *
	 * @return int[]
	 */
	public static function addon_level_ids(): array {
		$ids = get_option( self::ADDON_INDEX_OPTION, array() );
		return array_values( array_filter( array_map( 'intval', is_array( $ids ) ? $ids : array() ), static fn( int $id ): bool => $id > 0 ) );
	}

	/**
	 * Rebuild the add-on index from the table.
	 *
	 * @return void
	 */
	public function refresh_addon_index(): void {
		global $wpdb;
		$ids     = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE addon = 1 ORDER BY id ASC', $this->table() ) );
		$ids     = array_map( 'intval', is_array( $ids ) ? $ids : array() );
		$offered = $wpdb->get_col( $wpdb->prepare( 'SELECT offer_levels FROM %i WHERE status <> %s AND offer_levels IS NOT NULL', $this->table(), 'deleted' ) );
		$include = $wpdb->get_col( $wpdb->prepare( 'SELECT include_levels FROM %i WHERE status <> %s AND include_levels IS NOT NULL', $this->table(), 'deleted' ) );
		foreach ( array_merge( is_array( $offered ) ? $offered : array(), is_array( $include ) ? $include : array() ) as $json ) {
			$list = json_decode( (string) $json, true );
			$ids  = array_merge( $ids, array_map( 'intval', is_array( $list ) ? $list : array() ) );
		}
		// A level readers already hold as an add-on stays indexed after the
		// publisher stops offering it, or their add-on would stop opening it.
		$held = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT level_id FROM %i', $wpdb->prefix . \PaywallProjectAccess\Database\TableRegistry::ADDONS ) );
		$ids  = array_merge( $ids, array_map( 'intval', is_array( $held ) ? $held : array() ) );
		$ids  = array_values( array_unique( array_filter( $ids, static fn( int $id ): bool => $id > 0 ) ) );
		sort( $ids );
		update_option( self::ADDON_INDEX_OPTION, $ids, true );
	}

	/**
	 * Carry "Included in these plans", set on an add-on level by earlier
	 * builds, over to "Already includes" on each of those plans, then clear
	 * it. A no-op once done.
	 *
	 * @return void
	 */
	public function move_included_in(): void {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, addon_included_in FROM %i WHERE addon_included_in IS NOT NULL AND addon_included_in NOT IN ('', '[]')", $this->table() ), ARRAY_A );
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$plans = json_decode( (string) $row['addon_included_in'], true );
			foreach ( is_array( $plans ) ? array_map( 'absint', $plans ) : array() as $plan_id ) {
				$plan = $plan_id > 0 ? $this->find( $plan_id ) : null;
				if ( $plan && ! in_array( (int) $row['id'], $plan->include_levels, true ) ) {
					$wpdb->update( $this->table(), array( 'include_levels' => wp_json_encode( array_merge( $plan->include_levels, array( (int) $row['id'] ) ) ) ), array( 'id' => $plan_id ) );
				}
			}
			$wpdb->update( $this->table(), array( 'addon_included_in' => '[]' ), array( 'id' => (int) $row['id'] ) );
		}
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
	 * Count the users on a level whose status is one of the given statuses.
	 *
	 * @param int      $id       Level ID.
	 * @param string[] $statuses Subscriber statuses.
	 * @return int
	 */
	public function count_subscribers( int $id, array $statuses ): int {
		global $wpdb;
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(DISTINCT l.user_id) FROM %i l INNER JOIN %i s ON s.user_id = l.user_id AND s.meta_key = %s WHERE l.meta_key = %s AND l.meta_value = %s AND s.meta_value IN (' . implode( ',', array_fill( 0, count( $statuses ), '%s' ) ) . ')',
				...array_merge( array( $wpdb->usermeta, $wpdb->usermeta, Subscriber::META_STATUS, Subscriber::META_LEVEL_ID, (string) $id ), array_values( $statuses ) )
			)
		);
	}

	/**
	 * Count the users whose subscriber record points at a level, whatever
	 * their status.
	 *
	 * @param int $id Level ID.
	 * @return int
	 */
	public function count_level_holders( int $id ): int {
		global $wpdb;
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(DISTINCT user_id) FROM %i WHERE meta_key = %s AND meta_value = %s',
				$wpdb->usermeta,
				Subscriber::META_LEVEL_ID,
				(string) $id
			)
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
		foreach ( array( 'id', 'slug', 'name', 'description', 'price', 'currency', 'interval', 'interval_count', 'trial_days', 'trial_type', 'trial_amount', 'trial_period_count', 'trial_period_unit', 'trial_discount_amount', 'post_types', 'taxonomies', 'access_rules', 'recurring', 'form_fields', 'checkout_form_layout', 'checkout_page_template', 'stripe_product_id', 'stripe_price_id', 'group_accounts', 'group_seats', 'article_gifts', 'article_gifts_quota', 'article_gifts_scope', 'article_gifts_terms', 'meter_opt_out', 'meter_opt_out_days', 'meter_opt_out_label', 'free_signup_password', 'free_signup_otp', 'surcharge_enabled', 'surcharge_amount_cents', 'surcharge_postal_codes', 'postal_codes_mode', 'postal_codes', 'postal_codes_notice', 'postal_codes_alt_level', 'tos_enabled', 'tos_text', 'hidden_from_subscribe', 'disable_direct_signup', 'free_email_domains', 'domain_notice', 'subscribe_button_label', 'custom_amount_enabled', 'custom_amount_min', 'custom_amount_max', 'custom_amount_default', 'position', 'status', 'addon', 'plan_change_billing', 'addon_included_in', 'offer_levels', 'offer_extras', 'include_levels', 'addon_sale_price', 'addon_sale_starts', 'addon_sale_ends', 'addons_account_only' ) as $k ) {
			if ( ! array_key_exists( $k, $data ) ) {
				continue;
			}
			$v = $data[ $k ];
			if ( 'addon_sale_price' === $k ) {
				$v = null === $v || '' === $v ? null : round( (float) $v, 2 );
			} elseif ( in_array( $k, array( 'addon_sale_starts', 'addon_sale_ends' ), true ) ) {
				// Held as timestamps, stored as GMT DATETIME.
				$v = is_numeric( $v ) && (int) $v > 0 ? gmdate( 'Y-m-d H:i:s', (int) $v ) : ( is_string( $v ) && '' !== $v && ! is_numeric( $v ) ? $v : null );
			}
			if ( in_array( $k, array( 'post_types', 'taxonomies', 'access_rules', 'form_fields', 'surcharge_postal_codes', 'postal_codes', 'free_email_domains', 'article_gifts_terms', 'addon_included_in', 'offer_levels', 'offer_extras', 'include_levels' ), true ) && is_array( $v ) ) {
				$v = wp_json_encode( $v );
			}
			$out[ $k ] = $v;
		}
		return $out;
	}
}
