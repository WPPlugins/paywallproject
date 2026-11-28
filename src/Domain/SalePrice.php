<?php
/**
 * A time-boxed sale price.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Domain;

/**
 * A sale price with an optional start and end, for a product or a level sold
 * as an add-on. One-time items charge the sale price. Monthly and yearly ones
 * charge it for the first payment, then the regular price.
 *
 * Times are Unix timestamps; null means "from now on" or "until turned off".
 */
final class SalePrice {

	/**
	 * Smallest sale price Stripe charges.
	 */
	public const MIN = 0.5;

	/**
	 * Constructor.
	 *
	 * @param float      $regular Regular price.
	 * @param float|null $sale    Sale price, or null for none.
	 * @param int|null   $starts  When the sale starts.
	 * @param int|null   $ends    When the sale ends.
	 */
	public function __construct(
		public readonly float $regular,
		public readonly ?float $sale = null,
		public readonly ?int $starts = null,
		public readonly ?int $ends = null,
	) {}

	/**
	 * Build from table columns.
	 *
	 * @param float $regular Regular price.
	 * @param mixed $sale    Stored sale price (DECIMAL or null).
	 * @param mixed $starts  Stored start (GMT DATETIME or null).
	 * @param mixed $ends    Stored end (GMT DATETIME or null).
	 * @return self
	 */
	public static function from_columns( float $regular, mixed $sale, mixed $starts, mixed $ends ): self {
		return new self(
			$regular,
			null === $sale || '' === (string) $sale ? null : (float) $sale,
			self::time( $starts ),
			self::time( $ends ),
		);
	}

	/**
	 * A stored GMT DATETIME as a timestamp.
	 *
	 * @param mixed $value Column value.
	 * @return int|null
	 */
	private static function time( mixed $value ): ?int {
		if ( null === $value || '' === (string) $value || str_starts_with( (string) $value, '0000' ) ) {
			return null;
		}
		$ts = strtotime( (string) $value . ' UTC' );
		return false === $ts ? null : $ts;
	}

	/**
	 * Whether a sale price is set at all, running or not.
	 *
	 * @return bool
	 */
	public function is_set(): bool {
		return null !== $this->sale && $this->sale >= self::MIN && $this->sale < $this->regular;
	}

	/**
	 * Whether the sale price applies now.
	 *
	 * @param int|null $now Time to check, or null for now.
	 * @return bool
	 */
	public function running( ?int $now = null ): bool {
		$now = $now ?? time();
		return $this->is_set()
			&& ( null === $this->starts || $now >= $this->starts )
			&& ( null === $this->ends || $now < $this->ends );
	}

	/**
	 * Whether the sale is set and still to come or running.
	 *
	 * @param int|null $now Time to check, or null for now.
	 * @return bool
	 */
	public function upcoming_or_running( ?int $now = null ): bool {
		$now = $now ?? time();
		return $this->is_set() && ( null === $this->ends || $now < $this->ends );
	}

	/**
	 * What one charge costs now, in cents.
	 *
	 * @param int|null $now Time to check, or null for now.
	 * @return int
	 */
	public function cents( ?int $now = null ): int {
		return (int) round( ( $this->running( $now ) ? (float) $this->sale : $this->regular ) * 100 );
	}

	/**
	 * The regular price in cents.
	 *
	 * @return int
	 */
	public function regular_cents(): int {
		return (int) round( $this->regular * 100 );
	}

	/**
	 * The discount as a percentage of the regular price, to two decimals
	 * (what a Stripe coupon takes). 0 when no sale runs.
	 *
	 * @param int|null $now Time to check, or null for now.
	 * @return float
	 */
	public function percent_off( ?int $now = null ): float {
		if ( ! $this->running( $now ) || $this->regular <= 0 ) {
			return 0.0;
		}
		return round( ( 1 - ( (float) $this->sale / $this->regular ) ) * 100, 2 );
	}

	/**
	 * A datetime-local value (2026-11-27T00:00) in the site's timezone as a
	 * timestamp.
	 *
	 * @param string $value Value from a datetime-local field.
	 * @return int|null Null when empty or unreadable.
	 */
	public static function local_time( string $value ): ?int {
		$value = trim( $value );
		if ( '' === $value ) {
			return null;
		}
		$date = date_create_immutable( str_replace( 'T', ' ', $value ), wp_timezone() );
		return false === $date ? null : $date->getTimestamp();
	}

	/**
	 * What is wrong with a sale, or '' when nothing is.
	 *
	 * @param float      $price  Regular price.
	 * @param float|null $sale   Sale price, or null for none.
	 * @param int|null   $starts When it starts.
	 * @param int|null   $ends   When it ends.
	 * @return string
	 */
	public static function error( float $price, ?float $sale, ?int $starts, ?int $ends ): string {
		if ( null === $sale ) {
			return '';
		}
		if ( $sale < self::MIN ) {
			return __( 'A sale price needs to be at least 0.50.', 'paywallproject' );
		}
		if ( $sale >= $price ) {
			return __( 'A sale price needs to be lower than the regular price.', 'paywallproject' );
		}
		if ( null !== $starts && null !== $ends && $ends <= $starts ) {
			return __( 'The sale needs to end after it starts.', 'paywallproject' );
		}
		return '';
	}
}
