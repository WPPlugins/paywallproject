<?php
/**
 * Something a publisher sells on top of a plan.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Domain;

/**
 * An extra: a product (a mug, a shirt, a print edition) or a contribution,
 * charged once, monthly or yearly. An extra never opens content; only levels
 * do. A monthly or yearly extra is its own Stripe subscription beside the
 * reader's plan.
 *
 * @package PaywallProjectAccess
 */
final class Extra {

	public const ONCE  = 'once';
	public const MONTH = 'month';
	public const YEAR  = 'year';

	public const BILLINGS = array( self::ONCE, self::MONTH, self::YEAR );

	public const ACTIVE   = 'active';
	public const ARCHIVED = 'archived';

	/**
	 * Constructor.
	 *
	 * @param int        $id                Row id.
	 * @param string     $name              Name readers see.
	 * @param string     $description       Short description.
	 * @param int[]      $image_ids         Media Library attachment ids; the first is the main photo.
	 * @param float      $price             Price per charge.
	 * @param string     $currency          Currency code.
	 * @param string     $billing           once, month or year.
	 * @param bool       $physical          Whether it is mailed, so the reader gives an address.
	 * @param string[]   $sizes             Options the reader picks from (size, colour); empty for none.
	 * @param int|null   $stock             How many are left; null for unlimited.
	 * @param string     $status            active or archived.
	 * @param int        $position          Sort order.
	 * @param string     $stripe_product_id Stripe product id.
	 * @param string     $stripe_price_id   Stripe price id.
	 * @param float|null $sale_price      Sale price, or null for none.
	 * @param int|null   $sale_starts     When the sale starts (timestamp), or null.
	 * @param int|null   $sale_ends       When the sale ends (timestamp), or null.
	 */
	public function __construct(
		public int $id,
		public string $name,
		public string $description = '',
		public array $image_ids = array(),
		public float $price = 0.0,
		public string $currency = 'USD',
		public string $billing = self::ONCE,
		public bool $physical = false,
		public array $sizes = array(),
		public ?int $stock = null,
		public string $status = self::ACTIVE,
		public int $position = 0,
		public string $stripe_product_id = '',
		public string $stripe_price_id = '',
		public ?float $sale_price = null,
		public ?int $sale_starts = null,
		public ?int $sale_ends = null,
	) {}

	/**
	 * From a database row.
	 *
	 * @param array<string,mixed> $row Row.
	 * @return self
	 */
	public static function from_row( array $row ): self {
		$billing = (string) ( $row['billing'] ?? self::ONCE );
		$sale    = SalePrice::from_columns( (float) ( $row['price'] ?? 0 ), $row['sale_price'] ?? null, $row['sale_starts'] ?? null, $row['sale_ends'] ?? null );
		return new self(
			id: (int) ( $row['id'] ?? 0 ),
			name: (string) ( $row['name'] ?? '' ),
			description: (string) ( $row['description'] ?? '' ),
			image_ids: array_values( array_filter( array_map( 'absint', self::json_list( $row['image_ids'] ?? null ) ) ) ),
			price: (float) ( $row['price'] ?? 0 ),
			currency: strtoupper( (string) ( $row['currency'] ?? 'USD' ) ),
			billing: in_array( $billing, self::BILLINGS, true ) ? $billing : self::ONCE,
			physical: ! empty( $row['physical'] ),
			sizes: array_values( array_filter( array_map( 'strval', self::json_list( $row['sizes'] ?? null ) ), static fn( string $size ): bool => '' !== trim( $size ) ) ),
			stock: isset( $row['stock'] ) && '' !== (string) $row['stock'] ? max( 0, (int) $row['stock'] ) : null,
			status: self::ARCHIVED === ( $row['status'] ?? '' ) ? self::ARCHIVED : self::ACTIVE,
			position: (int) ( $row['position'] ?? 0 ),
			stripe_product_id: (string) ( $row['stripe_product_id'] ?? '' ),
			stripe_price_id: (string) ( $row['stripe_price_id'] ?? '' ),
			sale_price: $sale->sale,
			sale_starts: $sale->starts,
			sale_ends: $sale->ends,
		);
	}

	/**
	 * Whether it renews.
	 *
	 * @return bool
	 */
	public function is_recurring(): bool {
		return self::ONCE !== $this->billing;
	}

	/**
	 * Price in cents.
	 *
	 * @return int
	 */
	public function amount_cents(): int {
		return (int) round( $this->price * 100 );
	}

	/**
	 * The product's sale price, set or not.
	 *
	 * @return SalePrice
	 */
	public function sale(): SalePrice {
		// Only one-time products go on sale. A monthly or yearly one (a
		// contribution, say) always charges its price.
		if ( $this->is_recurring() ) {
			return new SalePrice( $this->price );
		}
		return new SalePrice( $this->price, $this->sale_price, $this->sale_starts, $this->sale_ends );
	}

	/**
	 * What a charge costs now, in cents: the sale price while a sale runs on
	 * a one-time product, the regular price otherwise.
	 *
	 * @return int
	 */
	public function charge_cents(): int {
		return $this->sale()->cents();
	}

	/**
	 * Whether a reader can buy it now.
	 *
	 * @return bool
	 */
	public function on_sale(): bool {
		return self::ACTIVE === $this->status && $this->price > 0 && ( null === $this->stock || $this->stock > 0 );
	}

	/**
	 * Decode a JSON list column.
	 *
	 * @param mixed $value Stored value.
	 * @return array<int,mixed>
	 */
	private static function json_list( mixed $value ): array {
		if ( is_array( $value ) ) {
			return array_values( $value );
		}
		if ( ! is_string( $value ) || '' === $value ) {
			return array();
		}
		$decoded = json_decode( $value, true );
		return is_array( $decoded ) ? array_values( $decoded ) : array();
	}
}
