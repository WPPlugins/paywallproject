<?php
/**
 * Shared transaction list filters.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\Queries;

use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Support\Capabilities;

/** Transaction list query. */
final class TransactionQuery {

	/**
	 * Fetch one page with the same filters as wp-admin.
	 *
	 * @param array<string,mixed> $filters List filters, pagination, and optional subscriber_search.
	 * @return array{items:array,total:int}
	 */
	public function query( array $filters = array() ): array {
		global $wpdb;
		$per_page        = max( 1, min( 100, (int) ( $filters['per_page'] ?? 25 ) ) );
		$offset          = ( max( 1, (int) ( $filters['page'] ?? 1 ) ) - 1 ) * $per_page;
		$search          = (string) ( $filters['search'] ?? '' );
		$orderby         = (string) ( $filters['orderby'] ?? 'created_at' );
		$order           = 'ASC' === strtoupper( (string) ( $filters['order'] ?? 'DESC' ) ) ? 'ASC' : 'DESC';
		$allowed_orderby = array( 'created_at', 'amount', 'status', 'gateway' );
		if ( ! in_array( $orderby, $allowed_orderby, true ) ) {
			$orderby = 'created_at';
		}

		$status       = (string) ( $filters['status'] ?? '' );
		$payment_kind = in_array( $status, array( 'paid', 'free' ), true ) ? $status : '';
		if ( '' !== $payment_kind ) {
			$status = 'succeeded';
		}
		$gateway = (string) ( $filters['gateway'] ?? '' );
		$gifts   = 'gift' === ( $filters['kind'] ?? '' ) ? 1 : 0;
		$level   = (int) ( $filters['level_id'] ?? 0 );
		$from    = empty( $filters['from'] ) ? '' : $filters['from'] . ' 00:00:00';
		$to      = empty( $filters['to'] ) ? '' : $filters['to'] . ' 23:59:59';
		$user_id = (int) ( $filters['user_id'] ?? 0 );

		$like = '' !== $search ? '%' . $wpdb->esc_like( $search ) . '%' : '';

		$safe     = ! empty( $filters['subscribers_only'] );
		$excluded = $safe ? implode(
			',',
			array_map(
				'intval',
				get_users(
					array(
						'capability__in' => array( Capabilities::MANAGE, Capabilities::VIEW, 'list_users', 'edit_posts' ),
						'fields'         => 'ID',
						'number'         => -1,
					)
				)
			)
		) : '';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom transaction table reads.
		$from_where = $wpdb->prepare(
			"FROM %i
				WHERE ( %d = 0 OR user_id = 0 OR ( user_id IN ( SELECT ID FROM %i ) AND user_id IN ( SELECT user_id FROM %i WHERE meta_key IN ( %s, %s, %s ) AND meta_value NOT IN ( '', '0' ) ) AND FIND_IN_SET( user_id, %s ) = 0 ) )
				AND ( %d = 0 OR user_id = 0 OR user_id IN ( SELECT user_id FROM %i WHERE meta_key = %s ) )
				AND ( %d = 0 OR user_id = %d ) AND ( %s = '' OR status = %s OR ( %s = 'succeeded' AND status = 'partially_refunded' ) )
				AND ( %s != 'paid' OR amount > 0 ) AND ( %s != 'free' OR amount <= 0 )
				AND ( %s = '' OR gateway = %s )
				AND ( %d = 0 OR metadata LIKE %s )
				AND ( %d = 0 OR level_id = %d )
				AND ( %s = '' OR created_at >= %s )
				AND ( %s = '' OR created_at <= %s )
				AND ( %s = '' OR gateway_txn_id LIKE %s OR gateway_session_id LIKE %s OR user_id IN ( SELECT ID FROM %i WHERE user_login LIKE %s OR user_email LIKE %s ) OR ( %d = 1 AND ( user_id IN ( SELECT ID FROM %i WHERE display_name LIKE %s ) OR user_id IN ( SELECT user_id FROM %i WHERE meta_key IN ( %s, %s, %s, %s ) AND meta_value LIKE %s ) OR user_id IN ( SELECT fn.user_id FROM %i fn INNER JOIN %i ln ON fn.user_id = ln.user_id WHERE fn.meta_key = 'first_name' AND ln.meta_key = 'last_name' AND CONCAT( fn.meta_value, ' ', ln.meta_value ) LIKE %s ) ) ) )",
			array(
				$wpdb->prefix . 'ppaccess_transactions',
				$safe ? 1 : 0,
				$wpdb->users,
				$wpdb->usermeta,
				Subscriber::META_STATUS,
				Subscriber::META_LEVEL_ID,
				Subscriber::META_CUSTOMER_ID,
				$excluded,
				$safe && is_multisite() ? 1 : 0,
				$wpdb->usermeta,
				$wpdb->prefix . 'capabilities',
				$user_id,
				$user_id,
				$status,
				$status,
				$status,
				$payment_kind,
				$payment_kind,
				$gateway,
				$gateway,
				$gifts,
				'%gift_subscription%',
				$level,
				$level,
				$from,
				$from,
				$to,
				$to,
				$like,
				$like,
				$like,
				$wpdb->users,
				$like,
				$like,
				empty( $filters['subscriber_search'] ) ? 0 : 1,
				$wpdb->users,
				$like,
				$wpdb->usermeta,
				'first_name',
				'last_name',
				Subscriber::META_CUSTOMER_ID,
				Subscriber::META_SUBSCRIPTION,
				$like,
				$wpdb->usermeta,
				$wpdb->usermeta,
				$like,
			)
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- FROM and WHERE are prepared once above and shared by both reads.
		$total = (int) $wpdb->get_var( 'SELECT COUNT(*) ' . $from_where );
		if ( '' !== $wpdb->last_error ) {
			return array(
				'items' => array(),
				'total' => 0,
			);
		}
		$sql = 'SELECT * ' . $from_where;
		if ( 'ASC' === $order ) {
			$sql .= $wpdb->prepare( ' ORDER BY %i ASC, id ASC LIMIT %d OFFSET %d', $orderby, $per_page, $offset );
		} else {
			$sql .= $wpdb->prepare( ' ORDER BY %i DESC, id DESC LIMIT %d OFFSET %d', $orderby, $per_page, $offset );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Both fragments are prepared above; sort direction is a literal in each branch.
		$rows = (array) $wpdb->get_results( $sql, ARRAY_A );
		if ( '' !== $wpdb->last_error ) {
			return array(
				'items' => array(),
				'total' => 0,
			);
		}
		// phpcs:enable

		return array(
			'items' => $rows,
			'total' => $total,
		);
	}
}
