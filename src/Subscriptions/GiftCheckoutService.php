<?php
/**
 * Gift checkout use cases shared by REST adapters.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Subscriptions;

use PaywallProjectAccess\Extras\ExtraService;
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are escaped at REST/admin output boundaries.

use PaywallProjectAccess\Domain\Level;
use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Gateways\AuthorizeNet\AuthorizeNetGateway;
use PaywallProjectAccess\Gateways\GatewayResolver;
use PaywallProjectAccess\Gateways\Stripe\OneOffTax;
use PaywallProjectAccess\Gateways\Stripe\StripeGateway;
use PaywallProjectAccess\Insights\AnalyticsEvents;
use PaywallProjectAccess\Support\CurrencyFormatter;
use PaywallProjectAccess\Support\OperationException;
use PaywallProjectAccess\Support\Settings;
use RuntimeException;
use PaywallProjectAccess\Support\ActorContext;
use PaywallProjectAccess\Support\AuditUnavailableException;

/**
 * Gift checkout use cases — handles pricing, payment intent creation, finalization, and redemption.
 *
 * @package PaywallProjectAccess\Subscriptions
 */
final class GiftCheckoutService {

	/**
	 * Constructor.
	 *
	 * @param Gifts                    $gifts         Gift subscriptions service.
	 * @param LevelRepository          $levels        Level repository.
	 * @param SubscriptionService      $subscriptions Subscription service.
	 * @param StripeGateway            $stripe        Stripe gateway.
	 * @param CurrencyFormatter        $formatter     Currency formatter.
	 * @param AnalyticsEvents          $analytics     Analytics events service.
	 * @param Settings                 $settings      Plugin settings.
	 * @param ExtraService|null        $extras        Products a gift can carry.
	 * @param AuthorizeNetGateway|null $authorizenet  Authorize.net gateway (optional).
	 */
	public function __construct(
		private readonly Gifts $gifts,
		private readonly LevelRepository $levels,
		private readonly SubscriptionService $subscriptions,
		private readonly StripeGateway $stripe,
		private readonly CurrencyFormatter $formatter,
		private readonly AnalyticsEvents $analytics,
		private readonly Settings $settings,
		private readonly ?ExtraService $extras = null,
		private readonly ?AuthorizeNetGateway $authorizenet = null
	) {}

	/**
	 * Resolve Authorize.net gateway lazily.
	 *
	 * @return AuthorizeNetGateway
	 */
	private function authorizenet(): AuthorizeNetGateway {
		return $this->authorizenet ?? new AuthorizeNetGateway( $this->settings );
	}

	/**
	 * The tax on a gift and any products with it, or null when not taxed.
	 * Taxed where the products ship, or at the buyer's card address.
	 *
	 * @param Level                                                                                                          $level          Gifted level.
	 * @param int                                                                                                            $amount_cents   The gift's price.
	 * @param array{items:array<int,array{0:\PaywallProjectAccess\Domain\Extra,1:string}>,ship_to:array<string,string>}|null $products Products.
	 * @param string                                                                                                         $payment_method Card.
	 * @return array{id:string,amount_total:int,tax:int}|null
	 */
	private function gift_tax( Level $level, int $amount_cents, ?array $products, string $payment_method ): ?array {
		$tax = new OneOffTax( $this->stripe, $this->settings );
		if ( ! $tax->enabled() ) {
			return null;
		}
		$lines = array();
		if ( ! $level->custom_amount_active() ) {
			$lines[] = array(
				'amount'    => $amount_cents,
				'tax_code'  => $tax->level_code(),
				'reference' => 'gift-level-' . $level->id,
			);
		}
		foreach ( (array) ( $products['items'] ?? array() ) as $i => $item ) {
			$lines[] = array(
				'amount'    => $item[0]->charge_cents(),
				'tax_code'  => $tax->product_code( $item[0]->physical ),
				'reference' => 'extra-' . $item[0]->id . '-' . $i,
			);
		}
		$ship_to = (array) ( $products['ship_to'] ?? array() );
		if ( '' !== trim( (string) ( $ship_to['postal_code'] ?? '' ) ) ) {
			$address             = array_map( 'strval', $ship_to );
			$address['shipping'] = '1';
		} else {
			$pm      = $this->stripe->request( 'GET', 'payment_methods/' . rawurlencode( $payment_method ), array() );
			$address = array_map( 'strval', (array) ( $pm['billing_details']['address'] ?? array() ) );
		}
		return $tax->calculate( (string) $level->currency, $lines, $address );
	}

	/**
	 * Price the products picked on the gift form, if any.
	 *
	 * @param array<string,mixed> $command Command with `extras` (parsed picks) and `extras_ship_to`.
	 * @param Level               $level   Gift level.
	 * @return array{items:array<int,array{0:\PaywallProjectAccess\Domain\Extra,1:string}>,amount_cents:int,ship_to:array<string,string>,names:string[]}|null
	 */
	private function gift_products( array $command, Level $level ): ?array {
		$picks = is_array( $command['extras'] ?? null ) ? $command['extras'] : array();
		if ( null === $this->extras || array() === $picks ) {
			return null;
		}
		return $this->extras->price_gift_products( $picks, (array) ( $command['extras_ship_to'] ?? array() ), (string) $level->currency, $level->id );
	}

	/**
	 * Calculate the discounted price for a gift subscription using a coupon.
	 *
	 * @param array<string,mixed> $command Command data with coupon and level info.
	 * @return array<string,mixed> Pricing response with coupon, amount, and formatted price.
	 * @throws OperationException When coupon is missing or invalid.
	 */
	public function price_gift( array $command ): array {
		$level = $this->giftable_level_from_command( $command );
		$code  = sanitize_text_field( (string) ( $command['coupon'] ?? '' ) );
		if ( '' === $code ) {
			throw new OperationException( 'ppaccess_missing_coupon', __( 'Enter a coupon code.', 'paywallproject' ), 400 );
		}

		try {
			$coupon       = $this->subscriptions->validate_coupon_for_level( $code, $level );
			$amount_cents = $this->subscriptions->discounted_amount_cents( $coupon, (int) round( $level->price * 100 ), $level->currency );
		} catch ( RuntimeException $e ) {
			throw new OperationException( 'ppaccess_invalid_coupon', $e->getMessage(), 400, array(), $e );
		}

		return array(
			'coupon'       => array(
				'id'    => (int) ( $coupon['id'] ?? 0 ),
				'code'  => (string) ( $coupon['code'] ?? strtoupper( $code ) ),
				'type'  => (string) ( $coupon['type'] ?? '' ),
				'value' => (float) ( $coupon['value'] ?? 0 ),
			),
			'amount_cents' => $amount_cents,
			'amount'       => (float) $amount_cents / 100,
			'currency'     => strtoupper( $level->currency ),
			'formatted'    => $this->formatter->format( (float) $amount_cents / 100, $level->currency ),
		);
	}

	/**
	 * Create a Stripe PaymentIntent for a gift subscription.
	 *
	 * @param array<string,mixed> $command Command data with purchaser/recipient info, level, and payment method.
	 * @return array<string,mixed> Response with gift_id, client_secret, and payment details.
	 * @throws OperationException When validation fails or Stripe returns an error.
	 */
	public function create_gift_intent( array $command ): array {
		$level    = $this->giftable_level_from_command( $command );
		$use_anet = AuthorizeNetGateway::ID === GatewayResolver::active_id_from_settings( $this->settings )
			|| null !== AuthorizeNetGateway::parse_opaque_token( (string) ( $command['payment_method'] ?? '' ) );
		if ( $use_anet ) {
			if ( ! $this->authorizenet()->is_configured() ) {
				throw new OperationException( 'ppaccess_authorizenet_unconfigured', __( 'Authorize.net is not configured.', 'paywallproject' ), 503 );
			}
		} elseif ( ! $this->stripe->is_configured() ) {
			throw new OperationException( 'ppaccess_stripe_unconfigured', __( 'Stripe is not configured.', 'paywallproject' ), 503 );
		}

		$purchaser_email = sanitize_email( (string) ( $command['purchaser_email'] ?? '' ) );
		$recipient_email = sanitize_email( (string) ( $command['recipient_email'] ?? '' ) );
		$payment_method  = sanitize_text_field( (string) ( $command['payment_method'] ?? '' ) );
		if ( '' === $purchaser_email || ! is_email( $purchaser_email ) ) {
			throw new OperationException( 'ppaccess_invalid_email', __( 'Enter a valid buyer email address.', 'paywallproject' ), 400 );
		}
		if ( '' === $recipient_email || ! is_email( $recipient_email ) ) {
			throw new OperationException( 'ppaccess_invalid_recipient_email', __( 'Enter a valid recipient email address.', 'paywallproject' ), 400 );
		}

		$names   = $this->required_names_from_command( $command );
		$missing = array_keys( array_filter( $names, static fn( string $value ): bool => '' === trim( $value ) ) );
		if ( ! empty( $missing ) ) {
			throw new OperationException( 'ppaccess_missing_required', __( 'Please fill in all required gift fields.', 'paywallproject' ), 400, array( 'fields' => $missing ) );
		}

		$coupon      = null;
		$coupon_code = sanitize_text_field( (string) ( $command['coupon'] ?? '' ) );
		try {
			if ( '' !== $coupon_code ) {
				$coupon = $this->subscriptions->validate_coupon_for_level( $coupon_code, $level );
			}
			$amount_cents = $this->subscriptions->discounted_amount_cents( $coupon, (int) round( $level->price * 100 ), $level->currency );
		} catch ( RuntimeException $e ) {
			throw new OperationException( 'ppaccess_invalid_coupon', $e->getMessage(), 400, array(), $e );
		}

		// Products ride on the gift's payment: one charge, one card check.
		$products    = $this->gift_products( $command, $level );
		$total_cents = $amount_cents + ( null !== $products ? $products['amount_cents'] : 0 );

		if ( $total_cents > 0 && '' === $payment_method ) {
			throw new OperationException( 'ppaccess_missing_payment_method', __( 'Enter your card details.', 'paywallproject' ), 400 );
		}

		try {
			$gift_id = $this->gifts->create_pending(
				array(
					'sender_user_id'       => get_current_user_id(),
					'purchaser_first_name' => $names['purchaser_first_name'],
					'purchaser_last_name'  => $names['purchaser_last_name'],
					'purchaser_email'      => $purchaser_email,
					'recipient_first_name' => $names['recipient_first_name'],
					'recipient_last_name'  => $names['recipient_last_name'],
					'recipient_email'      => $recipient_email,
					'level_id'             => $level->id,
					'amount'               => (float) $amount_cents / 100,
					'currency'             => $level->currency,
					'coupon_id'            => is_array( $coupon ) ? (int) $coupon['id'] : null,
					'coupon_code'          => is_array( $coupon ) ? (string) $coupon['code'] : null,
					'delivery_at'          => sanitize_text_field( (string) ( $command['delivery_at'] ?? '' ) ),
					'message'              => sanitize_textarea_field( (string) ( $command['message'] ?? '' ) ),
				)
			);
		} catch ( RuntimeException $e ) {
			throw new OperationException( 'ppaccess_gift_create_failed', $e->getMessage(), 400, array(), $e );
		}
		$order_ids = null !== $products && null !== $this->extras
			? $this->extras->create_gift_orders( $gift_id, get_current_user_id(), $products['items'], $products['ship_to'] )
			: array();

		if ( $total_cents <= 0 ) {
			$gift = $this->gifts->mark_paid(
				$gift_id,
				array(
					'id'       => '',
					'amount'   => 0,
					'currency' => strtolower( $level->currency ),
					'metadata' => array(
						'type'    => 'gift_subscription',
						'gift_id' => $gift_id,
					),
				)
			);
			$this->analytics->gift_paid(
				(int) $gift['id'],
				$level->id,
				array(
					'source'   => 'gift_zero_amount',
					'amount'   => 0.0,
					'currency' => strtoupper( $level->currency ),
				)
			);

			return $this->gift_success_payload(
				$gift,
				array(
					'status'       => 'succeeded',
					'amount_cents' => 0,
					'currency'     => strtolower( $level->currency ),
				)
			);
		}

		if ( $use_anet ) {
			$opaque = AuthorizeNetGateway::parse_opaque_token( $payment_method );
			if ( null === $opaque ) {
				throw new OperationException( 'ppaccess_missing_payment_method', __( 'Enter your card details.', 'paywallproject' ), 400 );
			}
			$charge = $this->authorizenet()->charge_opaque_data(
				$total_cents,
				(string) $level->currency,
				$opaque['data_descriptor'],
				$opaque['data_value'],
				array(
					'ref_id'         => 'GIFT-' . $gift_id,
					'invoice_number' => 'GIFT-' . $gift_id,
					'description'    => sprintf( '%s - Gift: %s', get_bloginfo( 'name' ), $level->name ),
					'email'          => $purchaser_email,
					'bill_to'        => array(
						'first_name' => $names['purchaser_first_name'],
						'last_name'  => $names['purchaser_last_name'],
					),
					'user_fields'    => array(
						'gift_id'  => (string) $gift_id,
						'level_id' => (string) $level->id,
					),
				)
			);
			AuthorizeNetGateway::assert_ok( $charge, __( 'Gift payment was declined.', 'paywallproject' ), 402 );

			$tx_id = (string) $charge['id'];
			$this->gifts->set_payment_intent( $gift_id, $tx_id );
			if ( array() !== $order_ids && null !== $this->extras ) {
				$this->extras->attach_gift_payment( $order_ids, $tx_id );
				$this->extras->settle_gift( $gift_id, $tx_id );
			}

			$gift = $this->gifts->mark_paid(
				$gift_id,
				array(
					'id'       => $tx_id,
					'gateway'  => AuthorizeNetGateway::ID,
					'amount'   => $total_cents,
					'currency' => strtolower( (string) $level->currency ),
					'metadata' => array(
						'type'                => 'gift_subscription',
						'gift_id'             => $gift_id,
						'ppaccess_gift_cents' => $amount_cents,
					),
				)
			);
			$this->analytics->gift_paid(
				(int) $gift['id'],
				$level->id,
				array(
					'source'   => 'gift_authorizenet',
					'amount'   => (float) $total_cents / 100,
					'currency' => strtoupper( (string) $level->currency ),
				)
			);

			return $this->gift_success_payload(
				$gift,
				array(
					'status'       => 'succeeded',
					'amount_cents' => $total_cents,
					'currency'     => strtolower( (string) $level->currency ),
					'gateway'      => AuthorizeNetGateway::ID,
				)
			);
		}

		// A signed-in purchaser is named too, so Stripe's search finds this
		// payment with the rest of theirs.
		$purchaser = get_current_user_id() > 0 ? array( 'metadata[user_id]' => get_current_user_id() ) : array();
		$customer  = $this->stripe->request(
			'POST',
			'customers',
			array(
				'email'             => $purchaser_email,
				'name'              => trim( $names['purchaser_first_name'] . ' ' . $names['purchaser_last_name'] ),
				'metadata[gift_id]' => $gift_id,
			) + $purchaser
		);
		if ( ! empty( $customer['error'] ) || empty( $customer['id'] ) ) {
			throw new OperationException( 'ppaccess_customer_failed', $this->stripe_error_message( $customer, __( 'Could not create Stripe customer.', 'paywallproject' ) ), 502 );
		}

		$body = array(
			'amount'                                     => $total_cents,
			'currency'                                   => strtolower( $level->currency ),
			'customer'                                   => (string) $customer['id'],
			'payment_method'                             => $payment_method,
			'confirm'                                    => 'true',
			'off_session'                                => 'false',
			'receipt_email'                              => $purchaser_email,
			'description'                                => sprintf( '%s - Gift: %s', get_bloginfo( 'name' ), $level->name ),
			'automatic_payment_methods[enabled]'         => 'true',
			'automatic_payment_methods[allow_redirects]' => 'never',
			'metadata[type]'                             => 'gift_subscription',
			'metadata[gift_id]'                          => $gift_id,
			'metadata[level_id]'                         => $level->id,
			'metadata[purchaser_email]'                  => $purchaser_email,
			'metadata[recipient_email]'                  => $recipient_email,
		) + $purchaser;
		if ( is_array( $coupon ) ) {
			$body['metadata[coupon_id]']   = (int) $coupon['id'];
			$body['metadata[coupon_code]'] = (string) $coupon['code'];
		}
		if ( array() !== $order_ids ) {
			// The gift's own price, so the gift is recorded without the products.
			$body['metadata[ppaccess_gift_cents]']   = $amount_cents;
			$body['metadata[ppaccess_extra_orders]'] = implode( ',', $order_ids );
			$body['description']                    .= ' + ' . implode( ', ', (array) ( $products['names'] ?? array() ) );
		}

		try {
			$body = OneOffTax::apply( $body, $this->gift_tax( $level, $amount_cents, $products, $payment_method ) );
		} catch ( OperationException $e ) {
			$this->extras?->attach_gift_payment( $order_ids, '' );
			throw $e;
		}
		$intent = $this->stripe->request( 'POST', 'payment_intents', $body );
		if ( ! empty( $intent['error'] ) || empty( $intent['id'] ) ) {
			$this->extras?->attach_gift_payment( $order_ids, '' );
			throw new OperationException( 'ppaccess_payment_intent_failed', $this->stripe_error_message( $intent, __( 'Could not initialize gift payment.', 'paywallproject' ) ), 502 );
		}

		$this->gifts->set_payment_intent( $gift_id, (string) $intent['id'], (string) $customer['id'] );
		$this->extras?->attach_gift_payment( $order_ids, (string) $intent['id'] );
		$status = (string) ( $intent['status'] ?? '' );
		if ( 'succeeded' === $status ) {
			( new OneOffTax( $this->stripe, $this->settings ) )->record( $intent );
			try {
				$gift = $this->gifts->mark_paid( $gift_id, $intent );
			} catch ( RuntimeException $e ) {
				throw new OperationException( 'ppaccess_gift_finalize_failed', $e->getMessage(), 400, array(), $e );
			}
			$this->analytics->gift_paid(
				(int) $gift['id'],
				$level->id,
				array(
					'source'            => 'gift_payment_intent',
					'payment_intent_id' => (string) $intent['id'],
					'amount'            => (float) $amount_cents / 100,
					'currency'          => strtoupper( $level->currency ),
				)
			);

			return $this->gift_success_payload(
				$gift,
				array(
					'status'            => 'succeeded',
					'payment_intent_id' => (string) $intent['id'],
					'amount_cents'      => $amount_cents,
					'currency'          => strtolower( $level->currency ),
				)
			);
		}

		if ( ! in_array( $status, array( 'requires_action', 'requires_confirmation' ), true ) || empty( $intent['client_secret'] ) ) {
			throw new OperationException( 'ppaccess_payment_failed', __( 'Payment did not complete.', 'paywallproject' ), 502 );
		}

		return array(
			'status'            => 'requires_action',
			'gift_id'           => $gift_id,
			'finalize_token'    => FinalizeToken::issue( FinalizeToken::gift_subject( $gift_id ), get_current_user_id() ),
			'client_secret'     => (string) $intent['client_secret'],
			'payment_intent_id' => (string) $intent['id'],
			'amount_cents'      => $amount_cents,
			'currency'          => strtolower( $level->currency ),
		);
	}

	/**
	 * Finalize a gift payment after Stripe confirms the PaymentIntent.
	 *
	 * The response carries the gift's redeem code, so the caller must present
	 * the FinalizeToken issued to the browser that started the purchase.
	 *
	 * @param string $payment_intent_id Stripe PaymentIntent ID.
	 * @param int    $gift_id           Gift subscription ID (0 to look up by payment intent).
	 * @param string $finalize_token    Token issued by create_gift_intent().
	 * @return array<string,mixed> Success payload or pending status response.
	 * @throws OperationException When the gift or payment intent cannot be found/verified.
	 */
	public function finalize_gift_payment( string $payment_intent_id, int $gift_id, string $finalize_token ): array {
		$payment_intent_id = sanitize_text_field( $payment_intent_id );
		if ( '' === $payment_intent_id && $gift_id <= 0 ) {
			throw new OperationException( 'ppaccess_missing_payment', __( 'Missing gift payment reference.', 'paywallproject' ), 400 );
		}

		$gift = $gift_id > 0 ? $this->gifts->find( $gift_id ) : $this->gifts->find_by_payment_intent( $payment_intent_id );
		if ( ! $gift || ! FinalizeToken::matches( $finalize_token, FinalizeToken::gift_subject( (int) $gift['id'] ) ) ) {
			// Same answer whether the gift is missing or the token is wrong, so
			// gift IDs cannot be probed.
			throw new OperationException( 'ppaccess_gift_not_found', __( 'Gift subscription not found.', 'paywallproject' ), 404 );
		}
		if ( '' === $payment_intent_id ) {
			$payment_intent_id = (string) $gift['stripe_payment_intent_id'];
		}

		$intent = $this->stripe->request( 'GET', 'payment_intents/' . rawurlencode( $payment_intent_id ), array() );
		if ( ! empty( $intent['error'] ) || empty( $intent['id'] ) ) {
			throw new OperationException( 'ppaccess_payment_not_found', $this->stripe_error_message( $intent, __( 'PaymentIntent not found at Stripe.', 'paywallproject' ) ), 404 );
		}

		$status = (string) ( $intent['status'] ?? '' );
		if ( 'succeeded' !== $status ) {
			return array(
				'status'  => '' !== $status ? $status : 'pending',
				'gift_id' => (int) $gift['id'],
			);
		}

		$already_paid = $this->gift_already_paid( $gift );
		try {
			$paid = $this->gifts->mark_paid( (int) $gift['id'], $intent );
		} catch ( RuntimeException $e ) {
			throw new OperationException( 'ppaccess_gift_finalize_failed', $e->getMessage(), 400, array(), $e );
		}
		if ( ! $already_paid ) {
			$this->analytics->gift_paid(
				(int) $paid['id'],
				(int) $paid['level_id'],
				array(
					'source'            => 'gift_payment_finalized',
					'payment_intent_id' => (string) ( $paid['stripe_payment_intent_id'] ?? $payment_intent_id ),
					'amount'            => (float) ( $paid['amount'] ?? 0 ),
					'currency'          => strtoupper( (string) ( $paid['currency'] ?? 'USD' ) ),
				)
			);
		}
		FinalizeToken::consume( $finalize_token );

		return $this->gift_success_payload(
			$paid,
			array(
				'status'            => 'succeeded',
				'payment_intent_id' => (string) ( $paid['stripe_payment_intent_id'] ?? $payment_intent_id ),
			)
		);
	}

	/**
	 * Redeem a gift subscription by token for the current (or newly-created) user.
	 *
	 * @param array<string,mixed> $command Command data with token and optional registration fields.
	 * @return array<string,mixed> Redeem response with status and redirect URL.
	 * @throws OperationException When the token is missing, gift not found, or redemption fails.
	 * @throws AuditUnavailableException When the paid subscription's cancel could not be recorded.
	 */
	public function redeem_gift( array $command ): array {
		$token = sanitize_text_field( (string) ( $command['token'] ?? '' ) );
		if ( '' === $token ) {
			throw new OperationException( 'ppaccess_missing_gift_code', __( 'Enter a gift code.', 'paywallproject' ), 400 );
		}

		$gift = $this->gifts->find_by_token( $token );
		if ( ! $gift ) {
			throw new OperationException( 'ppaccess_gift_not_found', __( 'Gift code not found.', 'paywallproject' ), 404 );
		}

		// Gifts for levels that collect shipping need the recipient's address.
		// Validate before creating any account so a missing required address does
		// not leave behind a half-created recipient user.
		$level = $this->levels->find( (int) $gift['level_id'] );
		if ( $level instanceof Level && $level->addon ) {
			throw new OperationException( 'ppaccess_gift_level_addon', __( 'This gift is for an add-on, so it cannot be redeemed as a subscription. Ask the publisher to change it to a plan.', 'paywallproject' ), 409 );
		}
		$collect_shipping = $level instanceof Level && FormFields::is_visible( (array) $level->form_fields, 'shipping' );
		$shipping         = array();
		if ( $collect_shipping ) {
			$shipping = $this->gift_shipping_from_command( $command, (array) $level->form_fields );
			if ( FormFields::is_required( (array) $level->form_fields, 'shipping' ) && ! $this->gift_shipping_complete( $shipping ) ) {
				throw new OperationException( 'ppaccess_gift_shipping_required', __( 'Please enter your shipping address to activate this gift.', 'paywallproject' ), 400 );
			}
		}

		// Refuse a gift that is used up, canceled, or for someone else before
		// anything is written: the steps below replace the reader's shipping
		// address and cancel their paid subscription, and must not run for a
		// redemption that redeem_to_user() would then refuse. redeem_to_user()
		// checks again, so the order below stays as it was: the address is on
		// the account before activation, and the old plan is cancelled before
		// the gift's level and status are written.
		$user_id = get_current_user_id();
		$current = $user_id > 0 ? get_user_by( 'id', $user_id ) : false;
		$refusal = Gifts::redeem_refusal( $gift, $current ? (string) $current->user_email : null );
		if ( '' !== $refusal ) {
			throw new OperationException( 'ppaccess_gift_redeem_failed', $refusal, 400 );
		}

		if ( $user_id <= 0 ) {
			$user_id = $this->create_recipient_user( $gift, $command );
		}

		// Persist the recipient's shipping address before activation, so it is on
		// the account when redeem_to_user flips status to active — that fires the
		// admin new-subscriber notification, which merges {shipping_address} live.
		// Uses the same meta key the normal checkout writes.
		if ( $collect_shipping ) {
			$filtered = array_filter( $shipping );
			if ( ! empty( $filtered ) ) {
				update_user_meta( $user_id, '_ppaccess_shipping_address', $filtered );
			}
		}

		// Cancel any active Stripe subscription so the gift access takes over.
		$subscriber = Subscriber::for_user( $user_id );
		if ( $subscriber && '' !== $subscriber->subscription_id() && $subscriber->is_active() ) {
			try {
				$this->subscriptions->cancel( $user_id, false, ActorContext::self_service( $user_id, 'redeem_gift' ) );
			} catch ( AuditUnavailableException $e ) {
				// Nothing was cancelled, so the paid plan would keep billing beside the gift.
				throw $e;
			} catch ( \RuntimeException $e ) {
				// Log but do not block redemption if cancel fails.
				error_log( 'ppaccess: failed to cancel subscription before gift redemption — ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
		}

		try {
			$redeemed = $this->gifts->redeem_to_user( $token, $user_id );
		} catch ( RuntimeException $e ) {
			throw new OperationException( 'ppaccess_gift_redeem_failed', $e->getMessage(), 400, array(), $e );
		}

		$this->analytics->gift_redeemed(
			(int) $redeemed['id'],
			$user_id,
			(int) $redeemed['level_id'],
			array( 'source' => 'gift_redeem_form' )
		);

		return array(
			'status'       => 'redeemed',
			'gift_id'      => (int) $redeemed['id'],
			'redirect_url' => $this->account_url(),
		);
	}

	/**
	 * Build the recipient shipping address from a redeem command, applying the
	 * level's default state/country when the field is left blank.
	 *
	 * @param array<string,mixed>  $command           Redeem command payload.
	 * @param array<string,string> $level_form_fields Level form field configuration.
	 * @return array<string,string> Sanitized shipping address parts.
	 */
	private function gift_shipping_from_command( array $command, array $level_form_fields ): array {
		$default_state   = (string) ( $level_form_fields['shipping_default_state'] ?? '' );
		$default_country = (string) ( $level_form_fields['shipping_default_country'] ?? '' );

		return array(
			'line1'       => sanitize_text_field( (string) ( $command['shipping_line1'] ?? '' ) ),
			'line2'       => sanitize_text_field( (string) ( $command['shipping_line2'] ?? '' ) ),
			'city'        => sanitize_text_field( (string) ( $command['shipping_city'] ?? '' ) ),
			'state'       => sanitize_text_field( (string) ( $command['shipping_state'] ?? $default_state ) ),
			'postal_code' => sanitize_text_field( (string) ( $command['shipping_postal_code'] ?? '' ) ),
			'country'     => sanitize_text_field( (string) ( $command['shipping_country'] ?? $default_country ) ),
		);
	}

	/**
	 * Whether a shipping address has the parts required to fulfil a physical item.
	 *
	 * @param array<string,string> $shipping Shipping address parts.
	 * @return bool
	 */
	private function gift_shipping_complete( array $shipping ): bool {
		foreach ( array( 'line1', 'city', 'state', 'postal_code', 'country' ) as $part ) {
			if ( '' === trim( (string) ( $shipping[ $part ] ?? '' ) ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Resolve and validate a giftable Level from command data.
	 *
	 * @param array<string,mixed> $command Command data with level_id or level slug.
	 * @return Level Validated giftable subscription level.
	 * @throws OperationException When the level is not found or not giftable.
	 */
	private function giftable_level_from_command( array $command ): Level {
		$level_id = absint( $command['level_id'] ?? 0 );
		$level    = $level_id > 0 ? $this->levels->find( $level_id ) : null;
		if ( ! $level ) {
			$slug  = sanitize_key( (string) ( $command['level'] ?? '' ) );
			$level = '' !== $slug ? $this->levels->find_by_slug( $slug ) : null;
		}
		if ( ! $level ) {
			throw new OperationException( 'ppaccess_invalid_level', __( 'Subscription level not found.', 'paywallproject' ), 404 );
		}
		if ( ! $this->gifts->is_giftable_level( $level ) ) {
			throw new OperationException( 'ppaccess_invalid_level', __( 'This subscription level cannot be gifted.', 'paywallproject' ), 400 );
		}

		return $level;
	}

	/**
	 * Extract purchaser and recipient name fields from command data.
	 *
	 * @param array<string,mixed> $command Command data.
	 * @return array<string,string> Map of first/last name fields.
	 */
	private function required_names_from_command( array $command ): array {
		return array(
			'purchaser_first_name' => sanitize_text_field( (string) ( $command['purchaser_first_name'] ?? '' ) ),
			'purchaser_last_name'  => sanitize_text_field( (string) ( $command['purchaser_last_name'] ?? '' ) ),
			'recipient_first_name' => sanitize_text_field( (string) ( $command['recipient_first_name'] ?? '' ) ),
			'recipient_last_name'  => sanitize_text_field( (string) ( $command['recipient_last_name'] ?? '' ) ),
		);
	}

	/**
	 * Create a new WordPress user for the gift recipient and log them in.
	 *
	 * @param array<string,mixed> $gift    Gift subscription row.
	 * @param array<string,mixed> $command Command data with email, password, and name fields.
	 * @return int New user ID.
	 * @throws OperationException When email mismatches, account exists, passwords don't match, or creation fails.
	 */
	private function create_recipient_user( array $gift, array $command ): int {
		$email = sanitize_email( (string) ( $command['email'] ?? '' ) );
		if ( strtolower( $email ) !== strtolower( (string) $gift['recipient_email'] ) ) {
			throw new OperationException( 'ppaccess_recipient_mismatch', __( 'Use the recipient email address to redeem this gift.', 'paywallproject' ), 400 );
		}

		$existing = get_user_by( 'email', $email );
		if ( $existing ) {
			throw new OperationException(
				'ppaccess_login_required',
				__( 'An account already exists for this recipient. Sign in first, then redeem the gift.', 'paywallproject' ),
				409,
				array( 'login_url' => wp_login_url( $this->gifts->redemption_url( $gift ) ) )
			);
		}

		$password = (string) ( $command['password'] ?? '' );
		$confirm  = (string) ( $command['password_confirm'] ?? '' );
		if ( '' === $password || $password !== $confirm ) {
			throw new OperationException( 'ppaccess_password_mismatch', __( 'Enter matching passwords.', 'paywallproject' ), 400 );
		}

		$new_user_id = wp_create_user( $email, $password, $email );
		if ( is_wp_error( $new_user_id ) ) {
			throw new OperationException( 'ppaccess_user_create_failed', $new_user_id->get_error_message(), 502 );
		}
		$user_id = (int) $new_user_id;
		$first   = sanitize_text_field( (string) ( $command['first_name'] ?? '' ) );
		$last    = sanitize_text_field( (string) ( $command['last_name'] ?? '' ) );
		if ( '' !== $first || '' !== $last ) {
			wp_update_user(
				array(
					'ID'           => $user_id,
					'first_name'   => $first,
					'last_name'    => $last,
					'display_name' => '' !== trim( $first . ' ' . $last ) ? trim( $first . ' ' . $last ) : $email,
				)
			);
		}
		\PaywallProjectAccess\Rest\RestController::log_in_user( $user_id );

		return $user_id;
	}

	/**
	 * Get the account/dashboard URL for redirecting after gift redemption.
	 *
	 * @return string Account page URL.
	 */
	private function account_url(): string {
		$page_id = (int) $this->settings->get( 'page_for_account', 0 );
		$url     = $page_id > 0 ? (string) get_permalink( $page_id ) : '';
		return '' !== $url ? $url : home_url( '/' );
	}

	/**
	 * Check whether a gift subscription has already been paid/scheduled.
	 *
	 * @param array<string,mixed> $gift Gift subscription row.
	 * @return bool True if already paid.
	 */
	private function gift_already_paid( array $gift ): bool {
		return in_array(
			(string) ( $gift['status'] ?? '' ),
			array( Gifts::STATUS_SCHEDULED, Gifts::STATUS_DELIVERED, Gifts::STATUS_REDEEMED ),
			true
		);
	}

	/**
	 * Extract a human-readable error message from a Stripe API response.
	 *
	 * @param array<string,mixed> $response Stripe API response.
	 * @param string              $fallback Fallback message if none found.
	 * @return string Error message.
	 */
	private function stripe_error_message( array $response, string $fallback ): string {
		$error = $response['error'] ?? null;
		if ( is_array( $error ) && ! empty( $error['message'] ) ) {
			return (string) $error['message'];
		}
		if ( is_string( $error ) && '' !== $error ) {
			return $error;
		}
		return $fallback;
	}

	/**
	 * Build the success response payload for a completed gift subscription.
	 *
	 * @param array<string,mixed> $gift    Gift subscription row.
	 * @param array<string,mixed> $payload Additional payload fields to merge.
	 * @return array<string,mixed> Merged success payload.
	 */
	private function gift_success_payload( array $gift, array $payload = array() ): array {
		$status = (string) ( $gift['status'] ?? '' );

		return array_merge(
			$payload,
			array(
				'gift_id'             => (int) ( $gift['id'] ?? 0 ),
				'gift_status'         => $status,
				'recipient_email'     => (string) ( $gift['recipient_email'] ?? '' ),
				'redeem_code'         => (string) ( $gift['redeem_token'] ?? '' ),
				'redeem_link'         => $this->gifts->redemption_url( $gift ),
				'delivery_email_sent' => in_array( $status, array( Gifts::STATUS_DELIVERED, Gifts::STATUS_REDEEMED ), true ) && ! empty( $gift['last_email_sent_at'] ),
				'delivery_error'      => $this->gifts->last_error(),
			)
		);
	}
}
