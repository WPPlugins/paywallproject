<?php
/**
 * Helper for parsing the Subscribers list level filter.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\ListTables;

/**
 * Pure helpers to parse the `ppaccess_level` request parameter (which may be a
 * scalar for old bookmarked URLs or an array from the multi-select) into a
 * normalised list of level IDs and a matching WP_User_Query meta clause.
 *
 * @package PaywallProjectAccess
 */
final class SubscriberLevelFilter {

	/**
	 * Normalise the raw `ppaccess_level` request value into a deduped list of
	 * positive integer level IDs.
	 *
	 * Accepts either a scalar (back-compat with old single-select URLs) or an
	 * array (the multi-select). Zero / invalid / empty values are dropped.
	 *
	 * @param mixed $raw Raw request value (scalar or array).
	 * @return int[] Deduped, re-indexed list of level IDs.
	 */
	public static function parse_ids( $raw ): array {
		if ( null === $raw ) {
			return array();
		}
		$values = is_array( $raw ) ? $raw : array( $raw );
		$ids    = array_map( 'absint', $values );
		$ids    = array_filter(
			$ids,
			static function ( int $id ): bool {
				return $id > 0;
			}
		);

		return array_values( array_unique( $ids ) );
	}

	/**
	 * Build the WP_User_Query meta_query clause for the given level IDs.
	 *
	 * @param int[]  $ids      Level IDs (as returned by parse_ids()).
	 * @param string $meta_key The level-id user meta key.
	 * @return array<string,mixed>|null Meta clause, or null when no filter applies.
	 */
	public static function meta_query_clause( array $ids, string $meta_key ): ?array {
		if ( empty( $ids ) ) {
			return null;
		}

		return array(
			'key'     => $meta_key,
			'value'   => array_map( 'strval', $ids ),
			'compare' => 'IN',
		);
	}
}
