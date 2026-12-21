<?php
/**
 * Shared subscriber list filters.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\Queries;

use PaywallProjectAccess\Admin\SubscriberSearch;
use PaywallProjectAccess\Admin\ListTables\SubscriberLevelFilter;
use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Subscriptions\TransactionRepository;
use PaywallProjectAccess\Support\Capabilities;

/** Subscriber list query. */
final class SubscriberQuery {

	/**
	 * Sort keys: the user columns the Subscribers list has always sorted by
	 * (so old bookmarked URLs keep working), plus last_payment, which joins
	 * each reader's latest subscription payment.
	 */
	public const ORDERBY = array( 'user_registered', 'display_name', 'user_email', 'last_payment' );

	/**
	 * Fetch one page with the same filters as wp-admin.
	 *
	 * @param array<string,mixed> $filters Status, level_ids, search, page, per_page, subscribers_only,
	 *                                     orderby (one of ORDERBY, default user_registered) and order (ASC|DESC, default DESC).
	 * @return array{items:array,total:int}
	 */
	public function query( array $filters = array() ): array {
		$status    = (string) ( $filters['status'] ?? '' );
		$level_ids = SubscriberLevelFilter::parse_ids( $filters['level_ids'] ?? array() );
		$search    = (string) ( $filters['search'] ?? '' );
		$order     = 'ASC' === strtoupper( (string) ( $filters['order'] ?? 'DESC' ) ) ? 'ASC' : 'DESC';
		$orderby   = (string) ( $filters['orderby'] ?? 'user_registered' );
		$orderby   = in_array( $orderby, self::ORDERBY, true ) ? $orderby : 'user_registered';
		$payments  = 'last_payment' === $orderby ? ( new TransactionRepository() )->latest_subscription_payment_table() : '';
		$inject    = static function ( \WP_User_Query $query ) use ( $search, $payments, $order ): void {
			$where = SubscriberSearch::where_clause( $search );
			if ( '' !== $where ) {
				$query->query_where .= ' AND ' . $where;
			}
			if ( '' !== $payments ) {
				global $wpdb;
				// Readers who never paid go last in either direction.
				$query->query_from   .= " LEFT JOIN ( {$payments} ) AS ppaccess_last_payment ON ppaccess_last_payment.user_id = {$wpdb->users}.ID";
				$query->query_orderby = "ORDER BY ppaccess_last_payment.last_paid IS NULL ASC, ppaccess_last_payment.last_paid {$order}, {$wpdb->users}.user_registered {$order}, {$wpdb->users}.ID {$order}";
			}
		};
		$column    = 'last_payment' === $orderby ? 'user_registered' : $orderby;
		$args      = array(
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Subscriber list filters by plugin-owned user meta.
			'meta_query'  => array(
				'relation' => 'AND',
			),
			'number'      => max( 1, min( 100, (int) ( $filters['per_page'] ?? 25 ) ) ),
			'paged'       => max( 1, (int) ( $filters['page'] ?? 1 ) ),
			'count_total' => true,
			'orderby'     => array(
				$column => $order,
				'ID'    => $order,
			),
			'order'       => $order,
		);

		if ( '' !== $status ) {
			$args['meta_query'][] = array(
				'key'   => Subscriber::META_STATUS,
				'value' => $status,
			);
		} else {
			$args['meta_query'][] = array(
				'key'     => Subscriber::META_STATUS,
				'compare' => 'EXISTS',
			);
		}
		$level_clause = SubscriberLevelFilter::meta_query_clause( $level_ids, Subscriber::META_LEVEL_ID );
		if ( null !== $level_clause ) {
			$args['meta_query'][] = $level_clause;
		}

		if ( ! empty( $filters['subscribers_only'] ) ) {
			if ( '' === $status ) {
				$args['meta_query'][] = array(
					'relation' => 'OR',
					array(
						'key'     => Subscriber::META_STATUS,
						'value'   => '',
						'compare' => '!=',
					),
					array(
						'key'     => Subscriber::META_LEVEL_ID,
						'value'   => 0,
						'compare' => '>',
						'type'    => 'NUMERIC',
					),
					array(
						'key'     => Subscriber::META_CUSTOMER_ID,
						'value'   => '',
						'compare' => '!=',
					),
				);
			}
			$args['exclude'] = get_users(
				array(
					'capability__in' => array( Capabilities::MANAGE, Capabilities::VIEW, 'list_users', 'edit_posts' ),
					'fields'         => 'ID',
					'number'         => -1,
				)
			);
		}

		add_action( 'pre_user_query', $inject );
		try {
			$query = new \WP_User_Query( $args );
		} finally {
			remove_action( 'pre_user_query', $inject );
		}

		return array(
			'items' => $query->get_results(),
			'total' => (int) $query->get_total(),
		);
	}
}
