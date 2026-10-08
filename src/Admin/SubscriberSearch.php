<?php
/**
 * Shared subscriber search helper.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Table names are interpolated from $wpdb, all user values go through $wpdb->prepare().

use PaywallProjectAccess\Domain\Subscriber;

/**
 * Builds the SQL used to search subscribers by ID, email, login, name,
 * Stripe customer ID and subscription ID.
 *
 * Shared by the subscribers list table (admin search box) and the
 * subscriber-detail quick-jump autocomplete so both stay in sync.
 *
 * @package PaywallProjectAccess
 */
final class SubscriberSearch {

	/**
	 * Builds an OR-combined WHERE fragment matching the search term against a
	 * subscriber's ID, email, login, display name, first/last name, Stripe
	 * customer ID and subscription ID.
	 *
	 * The fragment is wrapped in parentheses and is safe to AND onto an
	 * existing WP_User_Query WHERE clause.
	 *
	 * @param string $search Raw search term.
	 * @return string Parenthesised SQL condition, or '' when the term is empty.
	 */
	public static function where_clause( string $search ): string {
		$search = trim( $search );
		if ( '' === $search ) {
			return '';
		}

		global $wpdb;
		$like = '%' . $wpdb->esc_like( $search ) . '%';

		$conditions = array();

		// User ID (exact) when the term is numeric.
		if ( is_numeric( $search ) ) {
			$conditions[] = $wpdb->prepare( '%i.ID = %d', $wpdb->users, (int) $search );
		}

		// Core user-table columns.
		$conditions[] = $wpdb->prepare( '%i.user_email LIKE %s', $wpdb->users, $like );
		$conditions[] = $wpdb->prepare( '%i.user_login LIKE %s', $wpdb->users, $like );
		$conditions[] = $wpdb->prepare( '%i.display_name LIKE %s', $wpdb->users, $like );

		// Single-token match against name + Stripe meta.
		$conditions[] = $wpdb->prepare(
			'%i.ID IN (
				SELECT user_id FROM %i
				WHERE meta_key IN (%s, %s, %s, %s)
				AND meta_value LIKE %s
			)',
			$wpdb->users,
			$wpdb->usermeta,
			'first_name',
			'last_name',
			Subscriber::META_CUSTOMER_ID,
			Subscriber::META_SUBSCRIPTION,
			$like
		);

		// Full-name match: "First Last" -> first_name LIKE the first token AND
		// last_name LIKE the remainder. Lets "Jane Doe" find Jane Doe even when
		// display_name was never set to the full name.
		$parts = preg_split( '/\s+/', $search );
		if ( is_array( $parts ) && count( $parts ) >= 2 ) {
			$first_like   = '%' . $wpdb->esc_like( $parts[0] ) . '%';
			$last_like    = '%' . $wpdb->esc_like( implode( ' ', array_slice( $parts, 1 ) ) ) . '%';
			$conditions[] = $wpdb->prepare(
				"%i.ID IN (
					SELECT fn.user_id FROM %i fn
					INNER JOIN %i ln ON fn.user_id = ln.user_id
					WHERE fn.meta_key = 'first_name' AND fn.meta_value LIKE %s
					AND ln.meta_key = 'last_name' AND ln.meta_value LIKE %s
				)",
				$wpdb->users,
				$wpdb->usermeta,
				$wpdb->usermeta,
				$first_like,
				$last_like
			);
		}

		return '(' . implode( ' OR ', $conditions ) . ')';
	}

	/**
	 * Searches subscribers for the quick-jump autocomplete.
	 *
	 * Limited to users who carry the plugin's subscriber status meta so it
	 * never returns unrelated WordPress accounts.
	 *
	 * @param string $term  Search term.
	 * @param int    $limit Maximum rows to return.
	 * @return array<int,array{id:int,name:string,email:string,status:string}>
	 */
	public static function search( string $term, int $limit = 10 ): array {
		$term = trim( $term );
		if ( '' === $term ) {
			return array();
		}

		$where = self::where_clause( $term );
		if ( '' === $where ) {
			return array();
		}

		$inject = static function ( \WP_User_Query $query ) use ( $where ): void {
			$query->query_where .= ' AND ' . $where;
		};

		add_action( 'pre_user_query', $inject );
		$query = new \WP_User_Query(
			array(
				'number'      => $limit,
				'count_total' => false,
				'orderby'     => 'display_name',
				'order'       => 'ASC',
				'fields'      => array( 'ID', 'user_email', 'display_name' ),
				'meta_query'  => array(
					array(
						'key'     => Subscriber::META_STATUS,
						'compare' => 'EXISTS',
					),
				),
			)
		);
		remove_action( 'pre_user_query', $inject );

		$results = array();
		foreach ( $query->get_results() as $row ) {
			$user_id   = (int) $row->ID;
			$first     = (string) get_user_meta( $user_id, 'first_name', true );
			$last      = (string) get_user_meta( $user_id, 'last_name', true );
			$name      = trim( $first . ' ' . $last );
			$results[] = array(
				'id'     => $user_id,
				'name'   => '' !== $name ? $name : (string) $row->display_name,
				'email'  => (string) $row->user_email,
				'status' => (string) get_user_meta( $user_id, Subscriber::META_STATUS, true ),
			);
		}

		return $results;
	}
}
