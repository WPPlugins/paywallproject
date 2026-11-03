<?php
/**
 * Atomic write reservations for MCP callers.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Abilities;

use Closure;
use PaywallProjectAccess\Support\ActorContext;
use WP_Error;

/**
 * One non-autoloaded bucket per user and Application Password.
 */
final class RateLimiter {

	/**
	 * Constructor.
	 *
	 * @param Closure|null $clock Unix time, for deterministic window tests.
	 */
	public function __construct( private readonly ?Closure $clock = null ) {}

	/**
	 * Reserve one write in the current UTC minute, before executing the tool.
	 *
	 * @return WP_Error|null Error when no reservation was made.
	 */
	public function reserve(): ?WP_Error {
		global $wpdb;

		if ( ! wp_is_serving_rest_request() ) {
			return null;
		}
		$limit = max( 0, (int) apply_filters( 'ppaccess_mcp_write_limit', 30 ) );
		if ( 0 === $limit ) {
			return new WP_Error( 'ppaccess_mcp_writes_disabled', __( 'MCP writes are disabled on this site.', 'paywallproject' ), array( 'status' => 403 ) );
		}
		$now    = (int) apply_filters( 'ppaccess_mcp_write_time', null !== $this->clock ? ( $this->clock )() : time() );
		$minute = intdiv( $now, 60 );
		$wait   = 60 - ( $now % 60 );
		$uuid   = ActorContext::authenticated_app_password_uuid();
		$actor  = get_current_user_id() . ':' . ( $uuid ?? 'user' );
		$key    = 'ppaccess_mcp_write_' . hash( 'sha256', $actor );

		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded cleanup of expired, non-cached buckets.
			$wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND CAST(SUBSTRING_INDEX(option_value, ':', 1) AS UNSIGNED) < %d LIMIT 100", $wpdb->esc_like( 'ppaccess_mcp_write_' ) . '%', $minute - 1440 )
		);
		$inserted = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Seed without relying on INSERT affected-row semantics.
			$wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')", $key, $minute . ':0' )
		);
		if ( false === $inserted ) {
			return new WP_Error( 'ppaccess_mcp_rate_limit_unavailable', __( 'Cannot reserve an MCP write. Try again later.', 'paywallproject' ), array( 'status' => 503 ) );
		}
		$changed = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Every matching row changes, including with CLIENT_FOUND_ROWS.
			$wpdb->prepare(
				"UPDATE {$wpdb->options} SET option_value = CASE
				WHEN CAST(SUBSTRING_INDEX(option_value, ':', 1) AS UNSIGNED) < %d THEN %s
				ELSE CONCAT(SUBSTRING_INDEX(option_value, ':', 1), ':', CAST(SUBSTRING_INDEX(option_value, ':', -1) AS UNSIGNED) + 1) END
				WHERE option_name = %s AND (CAST(SUBSTRING_INDEX(option_value, ':', 1) AS UNSIGNED) < %d
				OR CAST(SUBSTRING_INDEX(option_value, ':', -1) AS UNSIGNED) < %d)",
				$minute,
				$minute . ':1',
				$key,
				$minute,
				$limit
			)
		);
		if ( false === $changed ) {
			return new WP_Error( 'ppaccess_mcp_rate_limit_unavailable', __( 'Cannot reserve an MCP write. Try again later.', 'paywallproject' ), array( 'status' => 503 ) );
		}
		if ( 0 < $changed ) {
			return null;
		}

		return new WP_Error(
			'ppaccess_mcp_rate_limited',
			/* translators: %d: seconds until the next write window. */
			sprintf( _n( 'MCP write limit reached. Wait %d second before trying again.', 'MCP write limit reached. Wait %d seconds before trying again.', $wait, 'paywallproject' ), $wait ),
			array(
				'status'      => 429,
				'retry_after' => $wait,
			)
		);
	}
}
