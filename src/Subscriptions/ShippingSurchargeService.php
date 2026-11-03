<?php
/**
 * Shipping surcharge service.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Subscriptions;

use PaywallProjectAccess\Domain\Level;
use PaywallProjectAccess\Gateways\Stripe\StripeGateway;
use PaywallProjectAccess\Support\OperationException;

/**
 * Resolves whether a shipping surcharge applies and returns the Stripe price ID for it.
 *
 * @package PaywallProjectAccess\Subscriptions
 */
final class ShippingSurchargeService {

	/**
	 * Constructor.
	 *
	 * @param StripeGateway $stripe Stripe gateway.
	 */
	public function __construct(
		private readonly StripeGateway $stripe
	) {}

	/**
	 * Determine if a surcharge applies for the given postal code and level.
	 *
	 * Returns true when the level has surcharges enabled and the postal code is
	 * NOT in the configured list of local (exempt) postal codes.
	 *
	 * @param Level  $level       Level being purchased.
	 * @param string $postal_code Shipping postal code.
	 * @return bool
	 */
	public function applies( Level $level, string $postal_code ): bool {
		if ( ! $level->surcharge_enabled || $level->surcharge_amount_cents <= 0 ) {
			return false;
		}
		$normalized = strtoupper( preg_replace( '/\s+/', '', $postal_code ) );
		if ( '' === $normalized ) {
			return false;
		}
		// No local codes configured → surcharge applies to everyone.
		if ( empty( $level->surcharge_postal_codes ) ) {
			return true;
		}
		return ! in_array( $normalized, $level->surcharge_postal_codes, true );
	}

	/**
	 * Get or create a recurring Stripe price for just the surcharge amount.
	 *
	 * Added as a second subscription item alongside the base price so the
	 * surcharge shows as a separate line item on the invoice. A genuine plan
	 * change drops this item (update_subscription_items() with an empty
	 * surcharge), and the plan-change preview mirrors that.
	 *
	 * Cached in wp_options keyed on level_id + surcharge_amount_cents so the
	 * cache self-invalidates when the surcharge amount is changed in admin.
	 *
	 * @param Level       $level           Level being purchased.
	 * @param string|null $idempotency_key Stripe idempotency key for the price it creates.
	 * @return string Stripe price ID for the surcharge.
	 * @throws OperationException When the Stripe price cannot be created.
	 */
	public function surcharge_stripe_price_id( Level $level, ?string $idempotency_key = null ): string {
		// Key includes product ID so the cache self-invalidates when the Stripe
		// product is replaced (e.g. after archiving and re-saving the level), and
		// the billing interval so it self-invalidates when the level's interval
		// changes — otherwise a stale surcharge price keeps the old interval while
		// the base price is regenerated, producing a mixed-interval subscription
		// that Stripe rejects unless flexible billing mode is enabled.
		$cache_key = 'ppaccess_surcharge_price_' . $level->id . '_' . $level->surcharge_amount_cents . '_' . $level->interval . '_' . $level->interval_count . '_' . sanitize_key( $level->stripe_product_id );
		$cached    = (string) get_option( $cache_key, '' );
		if ( '' !== $cached ) {
			return $cached;
		}

		$product_id = $level->stripe_product_id;
		if ( empty( $product_id ) ) {
			throw new OperationException( 'ppaccess_surcharge_no_product', esc_html__( 'Could not create surcharge price: level has no Stripe product.', 'paywallproject' ), 502 );
		}

		$price = $this->stripe->request(
			'POST',
			'prices',
			array(
				'currency'                  => strtolower( $level->currency ),
				'unit_amount'               => $level->surcharge_amount_cents,
				'recurring[interval]'       => $level->interval,
				'recurring[interval_count]' => $level->interval_count,
				'product'                   => $product_id,
				'nickname'                  => 'Shipping surcharge',
				'metadata[level_id]'        => $level->id,
				'metadata[type]'            => 'shipping_surcharge',
			),
			$idempotency_key
		);

		if ( empty( $price['id'] ) ) {
			throw new OperationException( 'ppaccess_surcharge_price_failed', esc_html__( 'Could not create Stripe price for shipping surcharge.', 'paywallproject' ), 502 );
		}

		$price_id = (string) $price['id'];
		update_option( $cache_key, $price_id, false );

		return $price_id;
	}
}
