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
use PaywallProjectAccess\Support\Capabilities;

/** Subscriber list query. */
final class SubscriberQuery {

	/**
	 * Fetch one page with the same filters as wp-admin.
	 *
	 * @param array<string,mixed> $filters Status, level_ids, search, page, per_page, subscribers_only.
	 * @return array{items:array,total:int}
	 */
	public function query( array $filters = array() ): array {
		$status    = (string) ( $filters['status'] ?? '' );
		$level_ids = SubscriberLevelFilter::parse_ids( $filters['level_ids'] ?? array() );
		$search    = (string) ( $filters['search'] ?? '' );
		$order     = 'ASC' === strtoupper( (string) ( $filters['order'] ?? 'DESC' ) ) ? 'ASC' : 'DESC';
		$inject    = static function ( \WP_User_Query $query ) use ( $search ): void {
			$where = SubscriberSearch::where_clause( $search );
			if ( '' !== $where ) {
				$query->query_where .= ' AND ' . $where;
			}
		};
		$args      = array(
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Subscriber list filters by plugin-owned user meta.
			'meta_query'  => array(
				'relation' => 'AND',
			),
			'number'      => max( 1, min( 100, (int) ( $filters['per_page'] ?? 25 ) ) ),
			'paged'       => max( 1, (int) ( $filters['page'] ?? 1 ) ),
			'count_total' => true,
			'orderby'     => array(
				'user_registered' => $order,
				'ID'              => $order,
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
