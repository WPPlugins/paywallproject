<?php
/**
 * Short-lived quotes that bind a preview to its commit.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Subscriptions;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A single-row DELETE is the claim; the object cache cannot make it atomic.

/**
 * A quote is what a preview showed. The commit takes it back exactly once, so
 * the amounts the human approved are the amounts Stripe charges.
 *
 * Each quote is one non-autoloaded options row. take() claims it with a
 * single DELETE and only returns the quote when that DELETE removed a row, so
 * two concurrent takers cannot both win.
 *
 * @package PaywallProjectAccess
 */
final class QuoteStore {

	public const TTL = 10 * MINUTE_IN_SECONDS;

	private const PREFIX = 'ppaccess_quote_';

	private const PURGE_LIMIT = 100;

	/**
	 * @param \Closure|null $clock Returns the current Unix time. Tests pass a fixed one.
	 */
	public function __construct( private readonly ?\Closure $clock = null ) {}

	/**
	 * Store a quote and return its ID.
	 *
	 * @param int                 $user_id        Subscriber the quote is for.
	 * @param array<string,mixed> $inputs         Inputs the preview was computed from.
	 * @param array<string,mixed> $amounts        Amounts the preview showed.
	 * @param string              $stripe_mode    `test` or `live`.
	 * @param int                 $proration_date Timestamp the preview prorated at.
	 * @param int                 $ttl            Seconds the quote lasts.
	 * @return string Quote ID.
	 * @throws \RuntimeException When the quote cannot be stored.
	 */
	public function put( int $user_id, array $inputs, array $amounts, string $stripe_mode, int $proration_date, int $ttl = self::TTL ): string {
		$this->purge_expired();
		$id    = ( $this->now() + max( 1, $ttl ) ) . '-' . bin2hex( random_bytes( 16 ) );
		$added = add_option(
			self::PREFIX . $id,
			array(
				'user_id'        => $user_id,
				'inputs'         => $inputs,
				'amounts'        => $amounts,
				'stripe_mode'    => $stripe_mode,
				'proration_date' => $proration_date,
			),
			'',
			false
		);
		if ( ! $added ) {
			throw new \RuntimeException( 'Could not store the quote.' );
		}
		return $id;
	}

	/**
	 * Read a quote without spending it, or null when it is missing or expired.
	 * A commit validates against this first, so a refused commit does not
	 * burn the quote; take() still claims it exactly once.
	 *
	 * @param string $id Quote ID.
	 * @return array<string,mixed>|null
	 */
	public function peek( string $id ): ?array {
		if ( 1 !== preg_match( '/\A[0-9]+-[0-9a-f]{32}\z/', $id ) ) {
			return null;
		}
		$name  = self::PREFIX . $id;
		$quote = get_option( $name );
		if ( ! is_array( $quote ) || self::expires_at( $name ) <= $this->now() ) {
			return null;
		}
		return $quote;
	}

	/**
	 * Return a quote and delete it, or null when it is missing, expired, or
	 * already taken.
	 *
	 * @param string $id Quote ID.
	 * @return array<string,mixed>|null
	 */
	public function take( string $id ): ?array {
		if ( 1 !== preg_match( '/\A[0-9]+-[0-9a-f]{32}\z/', $id ) ) {
			return null;
		}
		$name  = self::PREFIX . $id;
		$quote = get_option( $name );
		if ( ! is_array( $quote ) ) {
			return null;
		}
		if ( self::expires_at( $name ) <= $this->now() ) {
			$this->claim( $name );
			return null;
		}
		return $this->claim( $name ) ? $quote : null;
	}

	/**
	 * Delete the row. True only for the caller whose DELETE removed it.
	 *
	 * @param string $name Option name.
	 * @return bool
	 */
	private function claim( string $name ): bool {
		global $wpdb;
		$deleted = $wpdb->delete( $wpdb->options, array( 'option_name' => $name ) );
		wp_cache_delete( $name, 'options' );
		return 1 === (int) $deleted;
	}

	/**
	 * Drop quotes nobody took before they expired.
	 *
	 * @return void
	 */
	private function purge_expired(): void {
		global $wpdb;
		$names = $wpdb->get_col(
			$wpdb->prepare( 'SELECT option_name FROM %i WHERE option_name LIKE %s LIMIT %d', $wpdb->options, $wpdb->esc_like( self::PREFIX ) . '%', self::PURGE_LIMIT )
		);
		foreach ( (array) $names as $name ) {
			if ( self::expires_at( (string) $name ) <= $this->now() ) {
				$this->claim( (string) $name );
			}
		}
	}

	/**
	 * @param string $name Option name, `ppaccess_quote_<expires>-<random>`.
	 * @return int
	 */
	private static function expires_at( string $name ): int {
		return (int) substr( $name, strlen( self::PREFIX ) );
	}

	/**
	 * @return int
	 */
	private function now(): int {
		return null === $this->clock ? time() : (int) ( $this->clock )();
	}
}
