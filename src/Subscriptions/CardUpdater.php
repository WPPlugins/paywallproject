<?php
/**
 * Puts a reader's add-on (and optionally everything else) on a new card.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are escaped at REST output.

namespace PaywallProjectAccess\Subscriptions;

use PaywallProjectAccess\Gateways\Stripe\StripeGateway;
use PaywallProjectAccess\Support\OperationException;

/**
 * Each add-on keeps its own card on its own Stripe subscription, so a card
 * changed for the plan does not reach it. This saves a new card on one
 * subscription, pays the renewal that failed with it, and on request moves
 * the reader's plan and other subscriptions to the same card.
 *
 * @package PaywallProjectAccess
 */
final class CardUpdater {

	/**
	 * Constructor.
	 *
	 * @param StripeGateway $stripe Stripe.
	 */
	public function __construct( private readonly StripeGateway $stripe ) {}

	/**
	 * Make sure a payment method the reader just entered belongs to their
	 * customer. One saved through a SetupIntent (the Payment Element, and
	 * every bank account) is already attached; a bare card is attached here.
	 * One that belongs to someone else is refused.
	 *
	 * @param StripeGateway $stripe         Stripe.
	 * @param string        $payment_method Payment method.
	 * @param string        $customer_id    Reader's customer.
	 * @param string        $key            Idempotency key for the attach.
	 * @return void
	 * @throws OperationException When it cannot be used.
	 */
	public static function make_customers( StripeGateway $stripe, string $payment_method, string $customer_id, string $key ): void {
		$found = $stripe->request( 'GET', 'payment_methods/' . rawurlencode( $payment_method ), array() );
		$owner = $found['customer'] ?? '';
		$owner = is_array( $owner ) ? (string) ( $owner['id'] ?? '' ) : (string) $owner;
		if ( $owner === $customer_id && '' !== $owner ) {
			return;
		}
		if ( '' !== $owner || ! empty( $found['error'] ) ) {
			throw new OperationException( 'ppaccess_card_refused', __( 'That payment method could not be used. Please try another.', 'paywallproject' ), 402 );
		}
		$attached = $stripe->attach_payment_method( $payment_method, $customer_id, $key );
		if ( ! empty( $attached['error'] ) || empty( $attached['id'] ) ) {
			throw new OperationException( 'ppaccess_card_refused', (string) ( $attached['error']['message'] ?? __( 'That payment method could not be used. Please try another.', 'paywallproject' ) ), 402 );
		}
	}

	/**
	 * Save the card and pay what is owed.
	 *
	 * @param int      $user_id         Reader.
	 * @param string   $customer_id     Their Stripe customer.
	 * @param string   $subscription_id The subscription the card is for.
	 * @param string   $payment_method  New card (created in the browser).
	 * @param string[] $others          Other subscriptions to move to the card too (empty for none).
	 * @return array{paid:bool,client_secret:string,processing?:bool,owed:int,currency:string} client_secret when the bank wants the reader to approve; processing for a bank debit that is clearing; owed is what failed and was charged (cents).
	 * @throws OperationException When Stripe refuses the card.
	 */
	public function replace( int $user_id, string $customer_id, string $subscription_id, string $payment_method, array $others = array() ): array {
		if ( '' === $customer_id || '' === $payment_method ) {
			throw new OperationException( 'ppaccess_card_missing', __( 'That payment method could not be used. Please try another.', 'paywallproject' ), 400 );
		}
		$key = md5( home_url() . '|' . $user_id . '|' . $payment_method );
		PaymentMethodLabels::forget( $user_id );
		self::make_customers( $this->stripe, $payment_method, $customer_id, 'ppaccess-card-attach-' . $key );
		// One payment method for everything the reader has.
		$this->stripe->request( 'POST', 'customers/' . rawurlencode( $customer_id ), array( 'invoice_settings[default_payment_method]' => $payment_method ), 'ppaccess-card-customer-' . $key );
		$subs = array_values( array_unique( array_filter( array_merge( array( $subscription_id ), $others ) ) ) );
		foreach ( $subs as $sub ) {
			$this->stripe->request( 'POST', 'subscriptions/' . rawurlencode( (string) $sub ), array( 'default_payment_method' => $payment_method ), 'ppaccess-card-sub-' . md5( $key . '|' . $sub ) );
		}

		// Then pay whatever failed on any of them with it.
		$result = array(
			'paid'          => true,
			'client_secret' => '',
			'processing'    => false,
			'owed'          => 0,
			'currency'      => '',
		);
		foreach ( $subs as $sub ) {
			$one = $this->settle( $user_id, (string) $sub, $payment_method, $key );
			if ( (int) ( $one['owed'] ?? 0 ) > 0 && in_array( $result['currency'], array( '', (string) $one['currency'] ), true ) ) {
				$result['owed']    += (int) $one['owed'];
				$result['currency'] = (string) $one['currency'];
			}
			if ( '' !== $one['client_secret'] && '' === $result['client_secret'] ) {
				$result['client_secret'] = $one['client_secret'];
			}
			$result['processing'] = $result['processing'] || $one['processing'];
			$result['paid']       = $result['paid'] && $one['paid'];
		}
		return $result;
	}

	/**
	 * Pay a subscription's open invoice with the new payment method, if it
	 * has one.
	 *
	 * @param int    $user_id         Reader.
	 * @param string $subscription_id Subscription.
	 * @param string $payment_method  Payment method.
	 * @param string $key             Idempotency key base.
	 * @return array{paid:bool,client_secret:string,processing:bool}
	 * @throws OperationException When the payment is declined.
	 */
	private function settle( int $user_id, string $subscription_id, string $payment_method, string $key ): array {
		$nothing      = array(
			'paid'          => true,
			'client_secret' => '',
			'processing'    => false,
		);
		$subscription = $this->stripe->retrieve_subscription( $subscription_id );
		$invoice      = $subscription['latest_invoice'] ?? '';
		$invoice_id   = is_array( $invoice ) ? (string) ( $invoice['id'] ?? '' ) : (string) $invoice;
		if ( '' === $invoice_id ) {
			return $nothing;
		}
		$invoice = $this->stripe->request( 'GET', 'invoices/' . rawurlencode( $invoice_id ), array() );
		if ( 'open' !== (string) ( $invoice['status'] ?? '' ) ) {
			return $nothing;
		}
		// What is owed, so the reader can be told what was charged.
		$owed = array(
			'owed'     => (int) ( $invoice['amount_due'] ?? 0 ),
			'currency' => (string) ( $invoice['currency'] ?? '' ),
		);
		$paid = $this->stripe->request( 'POST', 'invoices/' . rawurlencode( $invoice_id ) . '/pay', array( 'payment_method' => $payment_method ), 'ppaccess-card-pay-' . md5( $key . '|' . $invoice_id ) );
		if ( 'paid' === (string) ( $paid['status'] ?? '' ) ) {
			return $owed + $nothing;
		}
		// Declined, or the bank wants the reader to approve: the invoice's
		// payment tells which.
		$fresh  = $this->stripe->request( 'GET', 'invoices/' . rawurlencode( $invoice_id ), array( 'expand[]' => 'payment_intent' ) );
		$intent = is_array( $fresh['payment_intent'] ?? null ) ? $fresh['payment_intent'] : array();
		if ( 'processing' === (string) ( $intent['status'] ?? '' ) ) {
			// A bank debit: it clears in a few business days. Access carries on
			// meanwhile (BankPaymentGrace).
			BankPaymentGrace::grant( $user_id, $subscription_id );
			return $owed + array(
				'paid'          => false,
				'client_secret' => '',
				'processing'    => true,
			);
		}
		if ( 'requires_action' === (string) ( $intent['status'] ?? '' ) && '' !== (string) ( $intent['client_secret'] ?? '' ) ) {
			return $owed + array(
				'paid'          => false,
				'client_secret' => (string) $intent['client_secret'],
				'processing'    => false,
			);
		}
		throw new OperationException( 'ppaccess_card_declined', (string) ( $paid['error']['message'] ?? __( 'That payment was declined. Please try another payment method.', 'paywallproject' ) ), 402 );
	}
}
