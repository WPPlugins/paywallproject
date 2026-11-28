<?php
/**
 * Stripe coupons for a sale's first payment.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are escaped where they are shown (REST JSON, admin notices).

namespace PaywallProjectAccess\Extras;

use PaywallProjectAccess\Domain\SalePrice;
use PaywallProjectAccess\Gateways\Stripe\StripeGateway;
use PaywallProjectAccess\Support\OperationException;

/**
 * A recurring add-on level on sale charges the sale price once, then the
 * regular price. Stripe does that with a "once" coupon for the percentage
 * off, put on the add-on's subscription when it starts. Its first payment is
 * a full period, so the percentage comes to the sale price.
 *
 * Each coupon has an id made from the site, the item and the percentage, so
 * the same sale reuses one coupon and a changed sale gets a new one.
 */
final class SaleCoupons {

	/**
	 * Constructor.
	 *
	 * @param StripeGateway $stripe Stripe.
	 */
	public function __construct( private readonly StripeGateway $stripe ) {}

	/**
	 * The coupon for a sale running now, or '' when none runs.
	 *
	 * @param SalePrice $sale     The item's sale.
	 * @param string    $item_key Stable key for the item, such as extra-12 or level-3.
	 * @param string    $name     Item name, for the coupon's name in Stripe.
	 * @return string Coupon id.
	 * @throws OperationException When Stripe will not make the coupon.
	 */
	public function for_sale( SalePrice $sale, string $item_key, string $name ): string {
		$percent = $sale->percent_off();
		if ( $percent <= 0 ) {
			return '';
		}
		$id       = self::coupon_id( $item_key, $percent );
		$existing = $this->stripe->request( 'GET', 'coupons/' . rawurlencode( $id ), array() );
		if ( ! empty( $existing['id'] ) && ! empty( $existing['valid'] ) ) {
			return (string) $existing['id'];
		}
		$created = $this->stripe->request(
			'POST',
			'coupons',
			array(
				'id'                 => $id,
				'percent_off'        => $percent,
				'duration'           => 'once',
				/* translators: %s: product or level name. */
				'name'               => mb_substr( sprintf( __( 'Sale: %s', 'paywallproject' ), $name ), 0, 40 ),
				'metadata[ppaccess]' => '1',
				'metadata[item]'     => $item_key,
			),
			'ppaccess-sale-coupon-' . $id
		);
		if ( empty( $created['id'] ) ) {
			throw new OperationException( 'ppaccess_sale_coupon_failed', __( 'We could not apply the sale price, so you were not charged. Please try again.', 'paywallproject' ), 502 );
		}
		return (string) $created['id'];
	}

	/**
	 * The coupon id for an item and percentage on this site.
	 *
	 * @param string $item_key Item key.
	 * @param float  $percent  Percentage off.
	 * @return string
	 */
	public static function coupon_id( string $item_key, float $percent ): string {
		return 'ppsale_' . substr( md5( home_url() . '|' . $item_key . '|' . number_format( $percent, 2, '.', '' ) ), 0, 20 );
	}
}
