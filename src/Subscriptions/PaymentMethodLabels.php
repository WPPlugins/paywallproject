<?php
/**
 * "Visa •••• 4242" for each of a reader's subscriptions.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Subscriptions;

use PaywallProjectAccess\Gateways\Stripe\StripeGateway;

/**
 * Each add-on keeps its own payment method, so My Account says which one
 * pays for what. One Stripe call per reader (their subscriptions, with the
 * payment method expanded), kept for ten minutes and dropped when they
 * change a payment method or buy something.
 *
 * @package PaywallProjectAccess
 */
final class PaymentMethodLabels {

	private const CACHE = 'ppaccess_pm_labels_';

	/**
	 * Constructor.
	 *
	 * @param StripeGateway $stripe Stripe.
	 */
	public function __construct( private readonly StripeGateway $stripe ) {}

	/**
	 * Labels by Stripe subscription id. A subscription with no payment method
	 * of its own uses the customer's default, under the key ''.
	 *
	 * @param int    $user_id     Reader.
	 * @param string $customer_id Their Stripe customer.
	 * @return array<string,string>
	 */
	public function for_customer( int $user_id, string $customer_id ): array {
		if ( $user_id <= 0 || '' === $customer_id ) {
			return array();
		}
		$cached = get_transient( self::CACHE . $user_id );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$labels = array();
		$list   = $this->stripe->request(
			'GET',
			'subscriptions',
			array(
				'customer'  => $customer_id,
				'status'    => 'all',
				'limit'     => 100,
				'expand[0]' => 'data.default_payment_method',
			)
		);
		foreach ( (array) ( $list['data'] ?? array() ) as $sub ) {
			$label = self::label( $sub['default_payment_method'] ?? null );
			if ( '' !== $label && ! empty( $sub['id'] ) ) {
				$labels[ (string) $sub['id'] ] = $label;
			}
		}
		$customer = $this->stripe->request( 'GET', 'customers/' . rawurlencode( $customer_id ), array( 'expand[0]' => 'invoice_settings.default_payment_method' ) );
		$fallback = self::label( $customer['invoice_settings']['default_payment_method'] ?? null );
		if ( '' !== $fallback ) {
			$labels[''] = $fallback;
		}
		if ( empty( $list['error'] ) ) {
			set_transient( self::CACHE . $user_id, $labels, 10 * MINUTE_IN_SECONDS );
		}
		return $labels;
	}

	/**
	 * The label for one subscription.
	 *
	 * @param array<string,string> $labels          From for_customer().
	 * @param string               $subscription_id Subscription.
	 * @return string
	 */
	public static function pick( array $labels, string $subscription_id ): string {
		return $labels[ $subscription_id ] ?? ( $labels[''] ?? '' );
	}

	/**
	 * Forget a reader's labels after a change.
	 *
	 * @param int $user_id Reader.
	 * @return void
	 */
	public static function forget( int $user_id ): void {
		delete_transient( self::CACHE . $user_id );
	}

	/**
	 * "Visa •••• 4242", "STRIPE TEST BANK •••• 6789", "Link".
	 *
	 * @param mixed $pm Expanded payment method.
	 * @return string
	 */
	public static function label( mixed $pm ): string {
		if ( ! is_array( $pm ) ) {
			return '';
		}
		$type = (string) ( $pm['type'] ?? '' );
		if ( 'card' === $type ) {
			$brand = ucwords( str_replace( '_', ' ', (string) ( $pm['card']['display_brand'] ?? $pm['card']['brand'] ?? '' ) ) );
			$brand = 'Amex' === $brand ? 'American Express' : $brand;
			/* translators: 1: card brand such as Visa, 2: last four digits. */
			return sprintf( __( '%1$s •••• %2$s', 'paywallproject' ), '' !== $brand ? $brand : __( 'Card', 'paywallproject' ), (string) ( $pm['card']['last4'] ?? '' ) );
		}
		if ( 'us_bank_account' === $type ) {
			$bank = (string) ( $pm['us_bank_account']['bank_name'] ?? '' );
			/* translators: 1: bank name, 2: last four digits of the account. */
			return sprintf( __( '%1$s •••• %2$s', 'paywallproject' ), '' !== $bank ? $bank : __( 'Bank account', 'paywallproject' ), (string) ( $pm['us_bank_account']['last4'] ?? '' ) );
		}
		if ( 'link' === $type ) {
			return __( 'Link', 'paywallproject' );
		}
		return '' !== $type ? ucwords( str_replace( '_', ' ', $type ) ) : '';
	}
}
