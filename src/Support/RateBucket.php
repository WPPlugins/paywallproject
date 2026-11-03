<?php
/**
 * Fixed-window rate buckets stored as single options rows.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Support;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reservations are single atomic statements; the object cache cannot make them atomic.

/**
 * A bucket is one non-autoloaded options row, `<window start>:<count>`. A
 * window opens on the first take after the last one closed. Rows are read
 * and written with SQL only, never through the options cache, so every
 * request sees the same count.
 */
final class RateBucket {

	/**
	 * Take one slot. The conditional UPDATE is the reservation and changes
	 * every row it matches, so its count is right even with CLIENT_FOUND_ROWS.
	 *
	 * @param string $name   Option name of the bucket.
	 * @param int    $limit  Slots per window.
	 * @param int    $window Window length in seconds.
	 * @return bool Whether a slot was taken.
	 */
	public static function take( string $name, int $limit, int $window ): bool {
		global $wpdb;
		if ( $limit <= 0 ) {
			return false;
		}
		$now   = time();
		$stale = $now - $window;
		// Seeded as an already closed window, not 0:0, so another request's
		// cleanup of old buckets cannot delete it before the UPDATE.
		$seeded = $wpdb->query(
			$wpdb->prepare( "INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'off')", $wpdb->options, $name, $stale . ':0' )
		);
		if ( false === $seeded ) {
			return false;
		}
		$taken = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET option_value = CASE
				WHEN CAST(SUBSTRING_INDEX(option_value, ':', 1) AS UNSIGNED) <= %d THEN %s
				ELSE CONCAT(SUBSTRING_INDEX(option_value, ':', 1), ':', CAST(SUBSTRING_INDEX(option_value, ':', -1) AS UNSIGNED) + 1) END
				WHERE option_name = %s AND (CAST(SUBSTRING_INDEX(option_value, ':', 1) AS UNSIGNED) <= %d
				OR CAST(SUBSTRING_INDEX(option_value, ':', -1) AS UNSIGNED) < %d)",
				$wpdb->options,
				$stale,
				$now . ':1',
				$name,
				$stale,
				$limit
			)
		);
		return 0 < (int) $taken;
	}

	/**
	 * Whether the bucket's current window has no slot left. Takes nothing.
	 *
	 * @param string $name   Option name of the bucket.
	 * @param int    $limit  Slots per window.
	 * @param int    $window Window length in seconds.
	 * @return bool
	 */
	public static function is_full( string $name, int $limit, int $window ): bool {
		global $wpdb;
		if ( $limit <= 0 ) {
			return true;
		}
		$value = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $name ) );
		if ( null === $value ) {
			return false;
		}
		$parts = explode( ':', (string) $value );
		return (int) $parts[0] > time() - $window && (int) ( $parts[1] ?? 0 ) >= $limit;
	}

	/**
	 * Hand back one slot taken in the current window. Never goes below 0.
	 *
	 * @param string $name Option name of the bucket.
	 * @return void
	 */
	public static function release( string $name ): void {
		global $wpdb;
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET option_value = CONCAT(SUBSTRING_INDEX(option_value, ':', 1), ':', CAST(SUBSTRING_INDEX(option_value, ':', -1) AS UNSIGNED) - 1)
				WHERE option_name = %s AND CAST(SUBSTRING_INDEX(option_value, ':', -1) AS UNSIGNED) > 0",
				$wpdb->options,
				$name
			)
		);
	}

	/**
	 * Empty a bucket.
	 *
	 * @param string $name Option name of the bucket.
	 * @return void
	 */
	public static function clear( string $name ): void {
		global $wpdb;
		$wpdb->delete( $wpdb->options, array( 'option_name' => $name ) );
	}

	/**
	 * Delete up to 100 buckets under a prefix whose window opened before a time.
	 *
	 * @param string $prefix Option name prefix.
	 * @param int    $before Unix time.
	 * @return void
	 */
	public static function sweep( string $prefix, int $before ): void {
		global $wpdb;
		$wpdb->query(
			$wpdb->prepare( "DELETE FROM %i WHERE option_name LIKE %s AND CAST(SUBSTRING_INDEX(option_value, ':', 1) AS UNSIGNED) < %d LIMIT 100", $wpdb->options, $wpdb->esc_like( $prefix ) . '%', $before )
		);
	}
}
