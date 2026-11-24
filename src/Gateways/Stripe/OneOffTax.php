<?php
/**
 * Stripe Tax for one-off charges.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Gateways\Stripe;

use PaywallProjectAccess\Support\OperationException;
use PaywallProjectAccess\Support\Settings;

/**
 * Tax on a charge that isn't a subscription: a one-time level, a one-time
 * add-on, products and gifts, all paid with a PaymentIntent.
 *
 * A PaymentIntent can't compute tax by itself (Stripe refuses
 * automatic_tax on one), so the tax is worked out first with a Tax
 * Calculation, the PaymentIntent charges that total and carries the
 * calculation's id, and once it succeeds the calculation becomes a Tax
 * Transaction, which is what Stripe's tax reports count. Subscriptions and
 * Stripe-hosted checkout keep using automatic tax.
 *
 * @package PaywallProjectAccess
 */
final class OneOffTax {

	/** PaymentIntent metadata key holding the Tax Calculation id. */
	public const META = 'ppaccess_tax_calculation';

	/** Stripe's code for tangible goods, the default for physical products. */
	public const PHYSICAL_DEFAULT = 'txcd_99999999';

	/** Stripe's code for non-taxable items, the default for contributions. */
	public const CONTRIBUTION_DEFAULT = 'txcd_00000000';

	/**
	 * Constructor.
	 *
	 * @param StripeGateway $stripe   Stripe.
	 * @param Settings      $settings Site settings.
	 */
	public function __construct(
		private readonly StripeGateway $stripe,
		private readonly Settings $settings
	) {}

	/**
	 * Whether Stripe Tax is on for this site.
	 *
	 * @return bool
	 */
	public function enabled(): bool {
		return (bool) $this->settings->get( 'stripe_tax_enabled' );
	}

	/**
	 * The tax code for a level (a subscription or one-time plan).
	 *
	 * @return string '' to let Stripe use the account default.
	 */
	public function level_code(): string {
		return trim( (string) $this->settings->get( 'stripe_tax_code', '' ) );
	}

	/**
	 * The tax code for a product.
	 *
	 * @param bool $physical Whether it is mailed.
	 * @return string
	 */
	public function product_code( bool $physical ): string {
		$code = $physical
			? trim( (string) $this->settings->get( 'stripe_tax_code_physical', self::PHYSICAL_DEFAULT ) )
			: trim( (string) $this->settings->get( 'stripe_tax_code_contribution', self::CONTRIBUTION_DEFAULT ) );
		return '' !== $code ? $code : ( $physical ? self::PHYSICAL_DEFAULT : self::CONTRIBUTION_DEFAULT );
	}

	/**
	 * Work out the tax on some lines for an address.
	 *
	 * @param string                                                   $currency Currency.
	 * @param list<array{amount:int,tax_code:string,reference:string}> $lines    What is being charged, in cents, before tax.
	 * @param array<string,string>                                     $address  Any of line1, city, state, postal_code, country.
	 * @return array{id:string,amount_total:int,tax:int}|null Null when tax is off, nothing is charged, or there is no address to tax.
	 * @throws OperationException When Stripe can't place the address.
	 */
	public function calculate( string $currency, array $lines, array $address ): ?array {
		$lines = array_values( array_filter( $lines, static fn( array $l ): bool => (int) $l['amount'] > 0 ) );
		$zip   = trim( (string) ( $address['postal_code'] ?? '' ) );
		if ( ! $this->enabled() || array() === $lines || '' === $zip ) {
			return null;
		}
		$country = strtoupper( trim( (string) ( $address['country'] ?? '' ) ) );
		$body    = array(
			'currency'                               => strtolower( $currency ),
			'customer_details[address][postal_code]' => $zip,
			'customer_details[address][country]'     => '' !== $country ? $country : 'US',
			'customer_details[address_source]'       => ! empty( $address['shipping'] ) ? 'shipping' : 'billing',
		);
		foreach ( array( 'line1', 'city', 'state' ) as $key ) {
			$value = trim( (string) ( $address[ $key ] ?? '' ) );
			if ( '' !== $value ) {
				$body[ 'customer_details[address][' . $key . ']' ] = $value;
			}
		}
		foreach ( $lines as $i => $line ) {
			$body[ "line_items[$i][amount]" ]       = (int) $line['amount'];
			$body[ "line_items[$i][reference]" ]    = '' !== $line['reference'] ? $line['reference'] : 'item-' . $i;
			$body[ "line_items[$i][tax_behavior]" ] = 'exclusive';
			if ( '' !== $line['tax_code'] ) {
				$body[ "line_items[$i][tax_code]" ] = $line['tax_code'];
			}
		}
		$calc = $this->stripe->request( 'POST', 'tax/calculations', $body );
		if ( empty( $calc['id'] ) ) {
			throw new OperationException(
				'ppaccess_tax_location_invalid',
				esc_html__( 'We couldn\'t calculate tax for that address. Please double-check your ZIP / postal code and country, then try again.', 'paywallproject' ),
				400,
				array( 'fields' => array( 'address_postal_code', 'shipping_postal_code' ) )
			);
		}
		return array(
			'id'           => (string) $calc['id'],
			'amount_total' => (int) ( $calc['amount_total'] ?? 0 ),
			'tax'          => (int) ( $calc['tax_amount_exclusive'] ?? 0 ),
		);
	}

	/**
	 * Put a calculation on a PaymentIntent body: charge the total with tax,
	 * and remember the calculation so the charge can be recorded.
	 *
	 * @param array<string,mixed>                            $body PaymentIntent parameters.
	 * @param array{id:string,amount_total:int,tax:int}|null $calc From calculate().
	 * @return array<string,mixed>
	 */
	public static function apply( array $body, ?array $calc ): array {
		if ( null === $calc || $calc['amount_total'] <= 0 ) {
			return $body;
		}
		$body['amount']                         = $calc['amount_total'];
		$body[ 'metadata[' . self::META . ']' ] = $calc['id'];
		$body['metadata[ppaccess_tax_cents]']   = $calc['tax'];
		return $body;
	}

	/**
	 * Record a paid PaymentIntent's tax with Stripe, once. Safe to call from
	 * the browser path and the webhook both; the second is a no-op.
	 *
	 * @param array<string,mixed> $payment_intent Paid PaymentIntent.
	 * @return void
	 */
	public function record( array $payment_intent ): void {
		$calc_id = (string) ( $payment_intent['metadata'][ self::META ] ?? '' );
		$pi_id   = (string) ( $payment_intent['id'] ?? '' );
		if ( '' === $calc_id || '' === $pi_id || 'succeeded' !== ( $payment_intent['status'] ?? '' ) ) {
			return;
		}
		$this->stripe->request(
			'POST',
			'tax/transactions/create_from_calculation',
			array(
				'calculation' => $calc_id,
				'reference'   => $pi_id,
			),
			'ppaccess-tax-txn-' . md5( $calc_id . '|' . $pi_id )
		);
	}
}
