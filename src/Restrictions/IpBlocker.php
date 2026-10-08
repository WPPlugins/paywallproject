<?php
/**
 * IP blocker — defeats incognito reset by tracking IP+post pairs.
 *
 * Also serves as an authoritative server-side meter for full-page-cached sites:
 * the REST resolve endpoint is never cached (POST), so the IP view count is
 * always current regardless of page caching.
 *
 * When an anonymous IP registers as a free user, their existing IP view count
 * is migrated to user meta so they don't get a fresh quota just by registering.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Restrictions;

use PaywallProjectAccess\Support\Settings;
use WP_Post;

/**
 * IP blocker — defeats incognito reset by tracking IP+post pairs.
 *
 * Also serves as an authoritative server-side meter for full-page-cached sites:
 * the REST resolve endpoint is never cached (POST), so the IP view count is
 * always current regardless of page caching.
 *
 * When an anonymous IP registers as a free user, their existing IP view count
 * is migrated to user meta so they don't get a fresh quota just by registering.
 *
 * @package PaywallProjectAccess
 */
final class IpBlocker {

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Settings.
	 */
	public function __construct( private readonly Settings $settings ) {}

	/**
	 * Register.
	 *
	 * @return void
	 */
	public function register(): void {}

	// -------------------------------------------------------------------------
	// Public API
	// -------------------------------------------------------------------------

	/**
	 * Record an IP+post view. Called when a visitor consumes a meter slot.
	 * Works for both anonymous AND logged-in free/unsubscribed users so that
	 * incognito-then-register abuse is caught.
	 *
	 * @param WP_Post $post Post.
	 * @return void
	 */
	public function record_view( WP_Post $post ): void {
		if ( ! (int) $this->settings->get( 'ip_blocker_enabled', 1 ) ) {
			return;
		}
		// Skip paid active subscribers — they have their own user-meta meter.
		if ( $this->current_user_is_paid_subscriber() ) {
			return;
		}
		$ip = $this->current_ip();
		if ( '' === $ip || $this->ip_is_in_exception( $ip ) ) {
			return;
		}
		global $wpdb;
		// INSERT ... ON DUPLICATE KEY UPDATE refreshes the timestamp when the same
		// IP revisits within a new meter window. The UNIQUE KEY (ip_text, post_id)
		// prevents race conditions — concurrent requests resolve atomically in MySQL.
		$ip_binary = inet_pton( $ip );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (ip, ip_text, post_id, viewed_at, fingerprint)
				 VALUES (%s, %s, %d, %s, %s)
				 ON DUPLICATE KEY UPDATE viewed_at = VALUES(viewed_at), fingerprint = VALUES(fingerprint)',
				$wpdb->prefix . 'ppaccess_ip_blocker',
				false !== $ip_binary ? $ip_binary : '',
				$ip,
				$post->ID,
				current_time( 'mysql', true ),
				substr( hash( 'sha256', \PaywallProjectAccess\Support\Request::user_agent() . $ip ), 0, 64 )
			)
		);
	}

	/**
	 * Returns the number of DISTINCT posts viewed by this IP within the window.
	 *
	 * @param string|null $ip IP address.
	 * @return int View count.
	 */
	public function ip_view_count( ?string $ip = null ): int {
		$ip = $ip ?? $this->current_ip();
		if ( '' === $ip ) {
			return 0;
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(DISTINCT post_id) FROM %i WHERE ip_text = %s AND viewed_at >= %s',
				$wpdb->prefix . 'ppaccess_ip_blocker',
				$ip,
				gmdate( 'Y-m-d H:i:s', time() - $this->window_seconds() )
			)
		);
	}

	/**
	 * Primary gate check. Returns a block decision if the IP has exceeded the
	 * meter threshold. Works for both anonymous and logged-in non-paid users.
	 *
	 * @param array   $decision Decision.
	 * @param WP_Post $post Post.
	 * @return array Updated decision.
	 */
	public function maybe_block( array $decision, WP_Post $post ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Required by filter callback signature.
		if ( ! (int) $this->settings->get( 'ip_blocker_enabled', 1 ) ) {
			return $decision;
		}
		if ( 'allow' !== $decision['action'] ) {
			return $decision;
		}
		if ( $this->current_user_is_paid_subscriber() ) {
			return $decision;
		}
		$ip = $this->current_ip();
		if ( '' === $ip || $this->ip_is_in_exception( $ip ) ) {
			return $decision;
		}
		$threshold = $this->threshold();
		$count     = $this->ip_view_count( $ip );
		if ( $count >= $threshold ) {
			return array(
				'action'         => 'block',
				'reason'         => 'ip_blocker',
				'required_level' => null,
			);
		}
		return $decision;
	}

	/**
	 * When a visitor registers, migrate their IP view history to user meta so
	 * their quota isn't reset. Call this from FreeRegistrationController after
	 * creating the account.
	 *
	 * @param int $user_id User ID.
	 * @return void
	 */
	public function migrate_ip_views_to_user( int $user_id ): void {
		if ( ! (int) $this->settings->get( 'ip_blocker_enabled', 1 ) ) {
			return;
		}
		$ip = $this->current_ip();
		if ( '' === $ip ) {
			return;
		}
		$count = $this->ip_view_count( $ip );
		if ( $count <= 0 ) {
			return;
		}
		// Store how many IP views this user "used up" before registering.
		$existing = (int) get_user_meta( $user_id, '_ppaccess_ip_migrated_views', true );
		update_user_meta( $user_id, '_ppaccess_ip_migrated_views', max( $existing, $count ) );
	}

	/**
	 * Returns migrated IP view count for a user (consumed before registration).
	 *
	 * @param int $user_id User ID.
	 * @return int Migrated views count.
	 */
	public function migrated_views_for_user( int $user_id ): int {
		return (int) get_user_meta( $user_id, '_ppaccess_ip_migrated_views', true );
	}

	/**
	 * Get views for the current IP in meter format for alt restriction handling.
	 * Returns array like [ 'post' => [ 12 => 1718000000 ], 'page' => [...] ].
	 * Only returns rows within the current meter period window.
	 *
	 * @return array Views data.
	 */
	public function get_views(): array {
		$ip = $this->current_ip();
		if ( '' === $ip ) {
			return array();
		}

		// Use IP blocker window for consistency with threshold checks.
		$window_seconds = $this->window_seconds();
		$window_start   = gmdate( 'Y-m-d H:i:s', time() - $window_seconds );
		// Expiry for new entries (views last until end of window).
		$expiry_ts = time() + $window_seconds;

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT p.post_id, p.viewed_at, pt.post_type
				FROM %i p
				INNER JOIN %i pt ON p.post_id = pt.ID
				WHERE p.ip_text = %s AND p.viewed_at >= %s
				ORDER BY p.viewed_at DESC',
				$wpdb->prefix . 'ppaccess_ip_blocker',
				$wpdb->posts,
				$ip,
				$window_start
			),
			ARRAY_A
		);

		if ( empty( $rows ) ) {
			return array();
		}

		$views = array();
		foreach ( $rows as $row ) {
			$post_type = (string) ( $row['post_type'] ?? 'post' );
			$post_id   = (int) $row['post_id'];
			$viewed_at = strtotime( (string) $row['viewed_at'] );
			if ( ! $viewed_at ) {
				continue;
			}
			$expiry = $viewed_at + ( $expiry_ts - time() );
			if ( ! isset( $views[ $post_type ] ) ) {
				$views[ $post_type ] = array();
			}
			$views[ $post_type ][ $post_id ] = $expiry;
		}

		return $views;
	}

	// -------------------------------------------------------------------------
	// Exception list helpers
	// -------------------------------------------------------------------------

	/**
	 * Check if IP is in exception list.
	 *
	 * @param string|null $ip IP address.
	 * @return bool True if in exception.
	 */
	public function ip_is_in_exception( ?string $ip = null ): bool {
		global $wpdb;
		$ip = null !== $ip ? $ip : $this->current_ip();
		if ( '' === $ip ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT cidr FROM %i WHERE status = %s', $wpdb->prefix . 'ppaccess_ip_exceptions', 'active' ), ARRAY_A );
		if ( empty( $rows ) ) {
			return false;
		}
		foreach ( $rows as $row ) {
			if ( $this->ip_in_cidr( $ip, (string) $row['cidr'] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Check if IP is in CIDR range.
	 *
	 * @param string $ip IP address.
	 * @param string $cidr CIDR notation.
	 * @return bool True if IP is in range.
	 */
	public function ip_in_cidr( string $ip, string $cidr ): bool {
		if ( ! str_contains( $cidr, '/' ) ) {
			return filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 )
				&& filter_var( $cidr, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 )
				&& $ip === $cidr;
		}
		[ $subnet, $bits ] = explode( '/', $cidr, 2 );
		$bits              = (int) $bits;
		if ( $bits < 0 || $bits > 32 ) {
			return false;
		}
		if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) && filter_var( $subnet, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			$ip_long     = ip2long( $ip );
			$subnet_long = ip2long( $subnet );
			$mask        = -1 << ( 32 - $bits );
			return ( $ip_long & $mask ) === ( $subnet_long & $mask );
		}
		return false;
	}

	/**
	 * Check if CIDR is a supported exception format.
	 *
	 * @param string $cidr CIDR notation.
	 * @return bool True if supported.
	 */
	public static function is_supported_exception( string $cidr ): bool {
		if ( ! str_contains( $cidr, '/' ) ) {
			return (bool) filter_var( $cidr, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 );
		}
		[ $subnet, $bits ] = explode( '/', $cidr, 2 );
		if ( ! ctype_digit( $bits ) ) {
			return false;
		}
		$bits = (int) $bits;
		return $bits >= 0
			&& $bits <= 32
			&& (bool) filter_var( $subnet, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 );
	}

	// -------------------------------------------------------------------------
	// Private helpers
	// -------------------------------------------------------------------------

	/**
	 * Get current IP address.
	 *
	 * @return string IP address.
	 */
	private function current_ip(): string {
		return \PaywallProjectAccess\Support\Request::remote_ip();
	}

	/**
	 * Get window seconds.
	 *
	 * @return int Window seconds.
	 */
	private function window_seconds(): int {
		$value = max( 1, (int) $this->settings->get( 'meter_period_value', 30 ) );
		$unit  = (string) $this->settings->get( 'meter_period_unit', 'days' );
		$map   = array(
			'hours'  => HOUR_IN_SECONDS,
			'days'   => DAY_IN_SECONDS,
			'weeks'  => WEEK_IN_SECONDS,
			'months' => 30 * DAY_IN_SECONDS,
		);
		return $value * ( $map[ $unit ] ?? DAY_IN_SECONDS );
	}

	/**
	 * Get threshold.
	 *
	 * @return int Threshold value.
	 */
	private function threshold(): int {
		return (int) apply_filters( 'ppaccess_ip_blocker_threshold', max( 1, (int) $this->settings->get( 'meter_count', 1 ) ) );
	}


	/**
	 * Check if current user is paid subscriber (public method).
	 *
	 * @return bool True if paid subscriber.
	 */
	public function current_user_is_paid_subscriber_public(): bool {
		return $this->current_user_is_paid_subscriber();
	}

	/**
	 * Check if current user is paid subscriber.
	 *
	 * @return bool True if paid subscriber.
	 */
	private function current_user_is_paid_subscriber(): bool {
		$user_id = get_current_user_id();
		if ( $user_id <= 0 ) {
			return false;
		}
		$subscriber = \PaywallProjectAccess\Domain\Subscriber::for_user( $user_id );
		return $subscriber && $subscriber->is_active() && '' !== $subscriber->subscription_id();
	}
}
