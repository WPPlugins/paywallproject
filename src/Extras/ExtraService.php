<?php
/**
 * Selling extras: what a reader may buy, charging for it, and keeping the
 * orders in step with Stripe.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are escaped where they are shown (REST JSON, admin notices).

namespace PaywallProjectAccess\Extras;

use PaywallProjectAccess\Database\TableRegistry;
use PaywallProjectAccess\Domain\Extra;
use PaywallProjectAccess\Domain\ExtraOrder;
use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Gateways\Stripe\OneOffTax;
use PaywallProjectAccess\Gateways\Stripe\StripeGateway;
use PaywallProjectAccess\Gateways\Stripe\SubscriptionPeriod;
use PaywallProjectAccess\Subscriptions\AddOns;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Subscriptions\TransactionRepository;
use PaywallProjectAccess\Support\Logger;
use PaywallProjectAccess\Support\OperationException;
use PaywallProjectAccess\Support\Settings;

/**
 * How money moves for extras.
 *
 * - One-time extras are one PaymentIntent for everything in the order. A
 *   physical product carries no platform fee (the Connect hub adds none to a
 *   plain PaymentIntent).
 * - Each monthly or yearly extra is its own Stripe subscription on the
 *   reader's customer and card, beside the plan. It renews on the day it
 *   was bought.
 *
 * Every Stripe object carries `ppaccess_extra` metadata, so webhooks for it
 * are handled here and never reach the plan's handlers.
 *
 * @package PaywallProjectAccess
 */
class ExtraService {

	/** Metadata key on every extras Stripe object. */
	public const META_KEY = 'ppaccess_extra';

	/**
	 * Constructor.
	 *
	 * @param ExtraRepository       $extras       Extras.
	 * @param ExtraOrders           $orders       Orders.
	 * @param StripeGateway         $stripe       Stripe gateway.
	 * @param TransactionRepository $transactions Payment ledger.
	 * @param Settings              $settings     Settings.
	 * @param Logger                $logger       Event log.
	 * @param LevelRepository|null  $levels       Levels, for what each one offers at checkout.
	 */
	public function __construct(
		private readonly ExtraRepository $extras,
		private readonly ExtraOrders $orders,
		private readonly StripeGateway $stripe,
		private readonly TransactionRepository $transactions,
		private readonly Settings $settings,
		private readonly Logger $logger,
		private readonly ?LevelRepository $levels = null
	) {}

	/**
	 * Levels.
	 *
	 * @return LevelRepository
	 */
	private function levels(): LevelRepository {
		return $this->levels ?? new LevelRepository();
	}

	/**
	 * One level, for showing a reader's add-on levels next to their products.
	 *
	 * @param int $level_id Level.
	 * @return \PaywallProjectAccess\Domain\Level|null
	 */
	public function level( int $level_id ): ?\PaywallProjectAccess\Domain\Level {
		return $level_id > 0 ? $this->levels()->find( $level_id ) : null;
	}

	// ── Catalogue ──────────────────────────────────────────────────────────

	/**
	 * Products a reader on a plan may buy now: attached to that plan
	 * ("Add-ons at checkout" on the level), on sale, and (for monthly or
	 * yearly ones) not already held.
	 *
	 * @param int $user_id       Reader, 0 for a new buyer.
	 * @param int $plan_level_id The plan they have or are buying.
	 * @return Extra[]
	 */
	public function available_for( int $user_id, int $plan_level_id ): array {
		if ( ! ExtraRepository::any_on_sale() ) {
			return array();
		}
		$plan = $plan_level_id > 0 ? $this->levels()->find( $plan_level_id ) : null;
		if ( null === $plan || array() === $plan->offer_extras ) {
			return array();
		}
		$held = array();
		foreach ( $user_id > 0 ? $this->orders->for_user( $user_id ) : array() as $order ) {
			if ( $order->is_recurring() && $order->is_live() ) {
				$held[] = $order->extra_id;
			}
		}
		return array_values(
			array_filter(
				$this->extras->all( false ),
				static fn( Extra $extra ): bool => $extra->on_sale()
					&& in_array( $extra->id, $plan->offer_extras, true )
					&& ! in_array( $extra->id, $held, true )
			)
		);
	}

	/**
	 * Other levels a reader on a plan may add now, each its own
	 * subscription at its own price: attached to that plan, with a set
	 * price, not the plan itself, and not already held.
	 *
	 * @param int $user_id       Reader, 0 for a new buyer.
	 * @param int $plan_level_id The plan they have or are buying.
	 * @return \PaywallProjectAccess\Domain\Level[]
	 */
	public function available_levels( int $user_id, int $plan_level_id ): array {
		$repo = $this->levels();
		$plan = $plan_level_id > 0 ? $repo->find( $plan_level_id ) : null;
		if ( null === $plan || array() === $plan->offer_levels ) {
			return array();
		}
		$out = array();
		foreach ( $plan->offer_levels as $id ) {
			$level = $id !== $plan->id ? $repo->find( $id ) : null;
			// A tick has no amount box, so pay-what-you-want levels are left out.
			if ( null === $level || 'deleted' === $level->status || (float) $level->price <= 0 || $level->custom_amount_enabled ) {
				continue;
			}
			$held = $user_id > 0 ? AddOns::find( $user_id, $level->id ) : null;
			if ( $held && ( $held->is_active() || ( $held->is_recurring() && in_array( $held->status, AddOns::BILLABLE_STATUSES, true ) ) ) ) {
				continue;
			}
			$out[] = $level;
		}
		return $out;
	}

	/**
	 * Buy another level as an add-on subscription on the reader's card.
	 *
	 * @param int                                $user_id        Reader.
	 * @param \PaywallProjectAccess\Domain\Level $level          Level to add.
	 * @param string                             $payment_method Card.
	 * @return string Client secret when the bank wants the reader to approve, else empty.
	 * @throws OperationException When it cannot be bought.
	 */
	private function buy_level( int $user_id, \PaywallProjectAccess\Domain\Level $level, string $payment_method ): string {
		$result = \PaywallProjectAccess\Plugin::instance()->container()->get( \PaywallProjectAccess\Subscriptions\SubscriptionCheckoutService::class )
			->buy_addon_for( $user_id, $level, $payment_method );
		return 'requires_action' === ( $result['status'] ?? '' ) ? (string) ( $result['client_secret'] ?? '' ) : '';
	}

	/**
	 * The level picks among a request's picks, checked against what the plan
	 * offers.
	 *
	 * @param int                            $user_id       Reader.
	 * @param int                            $plan_level_id Plan.
	 * @param array<int,array<string,mixed>> $picks  Picks; level ones carry "level".
	 * @return \PaywallProjectAccess\Domain\Level[]
	 * @throws OperationException When a picked level is not on offer.
	 */
	private function picked_levels( int $user_id, int $plan_level_id, array $picks ): array {
		$wanted = array();
		foreach ( $picks as $pick ) {
			if ( (int) ( $pick['level'] ?? 0 ) > 0 ) {
				$wanted[] = (int) $pick['level'];
			}
		}
		if ( array() === $wanted ) {
			return array();
		}
		$offered = array();
		foreach ( $this->available_levels( $user_id, $plan_level_id ) as $level ) {
			$offered[ $level->id ] = $level;
		}
		$out = array();
		foreach ( array_unique( $wanted ) as $id ) {
			if ( ! isset( $offered[ $id ] ) ) {
				throw new OperationException( 'ppaccess_extra_unavailable', __( 'One of the add-ons you picked is no longer available.', 'paywallproject' ), 409 );
			}
			$out[] = $offered[ $id ];
		}
		return $out;
	}

	/**
	 * Stripe Tax for one-off charges.
	 *
	 * @return OneOffTax
	 */
	private function tax(): OneOffTax {
		return new OneOffTax( $this->stripe, $this->settings );
	}

	/**
	 * The tax on one-time products, or null when they aren't taxed. Taxed at
	 * the address they ship to, or the card's billing address otherwise.
	 *
	 * @param string                             $currency       Currency.
	 * @param array<int,array{0:Extra,1:string}> $items          Extras and options.
	 * @param array<string,string>               $ship_to        Address.
	 * @param string                             $payment_method Card.
	 * @return array{id:string,amount_total:int,tax:int}|null
	 */
	private function one_off_tax( string $currency, array $items, array $ship_to, string $payment_method ): ?array {
		$tax = $this->tax();
		if ( ! $tax->enabled() ) {
			return null;
		}
		$lines = array();
		foreach ( $items as $i => $item ) {
			$lines[] = array(
				'amount'    => $item[0]->charge_cents(),
				'tax_code'  => $tax->product_code( $item[0]->physical ),
				'reference' => 'extra-' . $item[0]->id . '-' . $i,
			);
		}
		$address = array();
		if ( '' !== trim( (string) ( $ship_to['postal_code'] ?? '' ) ) ) {
			$address             = $ship_to;
			$address['shipping'] = '1';
		} elseif ( '' !== $payment_method ) {
			$pm      = $this->stripe->request( 'GET', 'payment_methods/' . rawurlencode( $payment_method ), array() );
			$address = array_map( 'strval', (array) ( $pm['billing_details']['address'] ?? array() ) );
		}
		if ( '' === trim( (string) ( $address['postal_code'] ?? '' ) ) ) {
			$this->logger->warning( 'extra.tax_skipped', array( 'reason' => 'no address to tax' ) );
			return null;
		}
		return $tax->calculate( $currency, $lines, $address );
	}

	/**
	 * Whether Stripe refused because it can't place the customer for tax.
	 *
	 * @param array<string,mixed> $response Stripe response.
	 * @return bool
	 */
	private static function is_tax_location_error( array $response ): bool {
		$code    = (string) ( $response['error']['code'] ?? '' );
		$message = strtolower( (string) ( $response['error']['message'] ?? '' ) );
		return 'customer_tax_location_invalid' === $code || str_contains( $message, 'tax location' ) || str_contains( $message, 'automatic tax' );
	}

	/**
	 * Create or refresh an extra's Stripe product and price. Prices are
	 * immutable, so a changed amount or schedule gets a new price; the old
	 * one stays for anyone already billed by it.
	 *
	 * @param Extra $extra Extra.
	 * @return Extra The extra with its Stripe ids.
	 * @throws OperationException When Stripe refuses.
	 */
	public function sync_stripe( Extra $extra ): Extra {
		if ( ! $this->stripe->is_configured() ) {
			return $extra;
		}
		$product_body = array(
			'name'                        => $extra->name,
			'metadata[ppaccess_kind]'     => $extra->is_recurring() ? 'extra_recurring' : 'extra_product',
			'metadata[ppaccess_physical]' => $extra->physical ? '1' : '0',
			'metadata[ppaccess_extra_id]' => (string) $extra->id,
		);
		if ( '' !== $extra->description ) {
			$product_body['description'] = wp_strip_all_tags( $extra->description );
		}
		$tax = $this->tax();
		if ( $tax->enabled() ) {
			// A tote bag isn't taxed like a news subscription.
			$product_body['tax_code'] = $tax->product_code( $extra->physical );
		}
		$image = ! empty( $extra->image_ids[0] ) ? (string) wp_get_attachment_image_url( (int) $extra->image_ids[0], 'large' ) : '';
		if ( '' !== $image && str_starts_with( $image, 'https://' ) ) {
			$product_body['images[0]'] = $image;
		}

		$product_id = $extra->stripe_product_id;
		if ( '' !== $product_id ) {
			$updated = $this->stripe->request( 'POST', 'products/' . rawurlencode( $product_id ), $product_body );
			if ( ! empty( $updated['error'] ) ) {
				$product_id = '';
			}
		}
		if ( '' === $product_id ) {
			$created = $this->stripe->request( 'POST', 'products', $product_body, 'ppaccess-extra-product-' . md5( home_url() . '|' . $extra->id ) );
			if ( empty( $created['id'] ) ) {
				throw new OperationException( 'ppaccess_extra_stripe_failed', $this->error_message( $created, __( 'Stripe did not create the product.', 'paywallproject' ) ), 502 );
			}
			$product_id = (string) $created['id'];
		}

		$price_id = $extra->stripe_price_id;
		if ( '' !== $price_id && ! $this->price_matches( $price_id, $extra ) ) {
			$price_id = '';
		}
		if ( '' === $price_id ) {
			$price_body = array(
				'product'     => $product_id,
				'unit_amount' => $extra->amount_cents(),
				'currency'    => strtolower( $extra->currency ),
			);
			if ( $extra->is_recurring() ) {
				$price_body['recurring[interval]'] = $extra->billing;
			}
			$price = $this->stripe->request( 'POST', 'prices', $price_body, 'ppaccess-extra-price-' . md5( home_url() . '|' . $extra->id . '|' . implode( '|', $price_body ) ) );
			if ( empty( $price['id'] ) ) {
				throw new OperationException( 'ppaccess_extra_stripe_failed', $this->error_message( $price, __( 'Stripe did not create the price.', 'paywallproject' ) ), 502 );
			}
			$price_id = (string) $price['id'];
		}

		if ( $product_id !== $extra->stripe_product_id || $price_id !== $extra->stripe_price_id ) {
			$this->extras->set_stripe_ids( $extra->id, $product_id, $price_id );
			$extra->stripe_product_id = $product_id;
			$extra->stripe_price_id   = $price_id;
		}
		return $extra;
	}

	/**
	 * Whether a stored price still bills what the extra says.
	 *
	 * @param string $price_id Stripe price id.
	 * @param Extra  $extra    Extra.
	 * @return bool
	 */
	private function price_matches( string $price_id, Extra $extra ): bool {
		$price = $this->stripe->request( 'GET', 'prices/' . rawurlencode( $price_id ), array() );
		if ( ! empty( $price['error'] ) || empty( $price['active'] ) ) {
			return false;
		}
		$interval = (string) ( $price['recurring']['interval'] ?? '' );
		return (int) ( $price['unit_amount'] ?? -1 ) === $extra->amount_cents()
			&& strtolower( (string) ( $price['currency'] ?? '' ) ) === strtolower( $extra->currency )
			&& ( $extra->is_recurring() ? $extra->billing === $interval && 1 === (int) ( $price['recurring']['interval_count'] ?? 1 ) : '' === $interval );
	}

	// ── Buying ─────────────────────────────────────────────────────────────

	/**
	 * Charge a reader with an active plan for extras.
	 *
	 * @param int                                   $user_id        Reader.
	 * @param array<int,array{id:int,size?:string}> $picks      Extras and the option picked for each.
	 * @param array<string,string>                  $ship_to        Address for physical extras.
	 * @param string                                $payment_method Card to charge; empty uses the card on the reader's plan.
	 * @param bool                                  $new_card       Whether $payment_method is a card the reader just entered, to attach to their customer first.
	 * @param int|null                              $expected_cents What the page showed as today's total, or null to skip the check.
	 * @return array{status:string,orders:int[],client_secrets:string[],message:string}
	 * @throws OperationException When nothing can be bought, the price changed, or Stripe refuses.
	 */
	public function purchase( int $user_id, array $picks, array $ship_to, string $payment_method = '', bool $new_card = false, ?int $expected_cents = null ): array {
		$subscriber = Subscriber::for_user( $user_id );
		if ( ! $subscriber || ! $subscriber->is_active() ) {
			throw new OperationException( 'ppaccess_extra_needs_plan', __( 'Add-ons are added to a subscription. Subscribe to a plan first.', 'paywallproject' ), 409 );
		}
		$customer_id = (string) get_user_meta( $user_id, Subscriber::META_CUSTOMER_ID, true );
		$is_anet_req = \PaywallProjectAccess\Gateways\AuthorizeNet\AuthorizeNetGateway::ID === $subscriber->gateway()
			|| ( '' !== $customer_id && ctype_digit( $customer_id ) && '' !== (string) get_user_meta( $user_id, \PaywallProjectAccess\Gateways\AuthorizeNet\AuthorizeNetGateway::META_PAYMENT_PROFILE_ID, true ) )
			|| ( '' === $customer_id && null !== \PaywallProjectAccess\Gateways\AuthorizeNet\AuthorizeNetGateway::parse_opaque_token( $payment_method ) );
		if ( '' === $customer_id && ! $is_anet_req ) {
			throw new OperationException( 'ppaccess_extra_no_customer', __( 'We could not find your payment details. Please contact us.', 'paywallproject' ), 409 );
		}

		$available = array();
		foreach ( $this->available_for( $user_id, $subscriber->level_id() ) as $extra ) {
			$available[ $extra->id ] = $extra;
		}
		$levels    = $this->picked_levels( $user_id, $subscriber->level_id(), $picks );
		$one_time  = array();
		$recurring = array();
		foreach ( $picks as $pick ) {
			if ( (int) ( $pick['level'] ?? 0 ) > 0 ) {
				continue;
			}
			$extra = $available[ (int) ( $pick['id'] ?? 0 ) ] ?? null;
			if ( null === $extra ) {
				throw new OperationException( 'ppaccess_extra_unavailable', __( 'One of the add-ons you picked is no longer available.', 'paywallproject' ), 409 );
			}
			$size = sanitize_text_field( (string) ( $pick['size'] ?? '' ) );
			if ( array() !== $extra->sizes && ! in_array( $size, $extra->sizes, true ) ) {
				/* translators: %s: extra name. */
				throw new OperationException( 'ppaccess_extra_size', sprintf( __( 'Choose an option for %s.', 'paywallproject' ), $extra->name ), 400 );
			}
			if ( $extra->is_recurring() ) {
				$recurring[ $extra->id ] = array( $extra, $size );
			} else {
				$one_time[] = array( $extra, $size );
			}
		}
		if ( array() === $one_time && array() === $recurring && array() === $levels ) {
			throw new OperationException( 'ppaccess_extra_none', __( 'Pick at least one add-on.', 'paywallproject' ), 400 );
		}
		if ( null !== $expected_cents && self::today_cents( $one_time, $recurring, $levels ) !== $expected_cents ) {
			throw new OperationException( 'ppaccess_extra_price_changed', __( 'A price changed since you opened this page, because a sale started or ended. You were not charged. Check the new total and try again.', 'paywallproject' ), 409 );
		}
		$needs_address = false;
		foreach ( array_merge( $one_time, array_values( $recurring ) ) as $item ) {
			$needs_address = $needs_address || $item[0]->physical;
		}
		$ship_to = $needs_address ? self::clean_address( $ship_to ) : array();
		if ( $needs_address && ( '' === $ship_to['line1'] || '' === $ship_to['postal_code'] ) ) {
			throw new OperationException( 'ppaccess_extra_address', __( 'Enter a shipping address for the items we mail to you.', 'paywallproject' ), 400 );
		}
		// The address goes on the orders only. The reader's saved shipping
		// address belongs to their plan (print delivery, postal-code pricing)
		// and is not changed by where a mug is sent.
		if ( $is_anet_req ) {
			return $this->purchase_authorizenet( $user_id, $customer_id, $one_time, $recurring, $levels, $ship_to, $payment_method );
		}

		if ( $new_card && '' !== $payment_method ) {
			// A card the reader entered in My Account: it pays for what is
			// being added now, and the plan keeps its own card.
			\PaywallProjectAccess\Subscriptions\CardUpdater::make_customers( $this->stripe, $payment_method, $customer_id, 'ppaccess-extra-card-' . md5( home_url() . '|' . $user_id . '|' . $payment_method ) );
			// A reader who had no card on file now has this one, so the next
			// add-on is one click.
			if ( '' === $this->card_on_file( $subscriber, $customer_id ) ) {
				$this->stripe->request( 'POST', 'customers/' . rawurlencode( $customer_id ), array( 'invoice_settings[default_payment_method]' => $payment_method ) );
			}
		}
		$payment_method = '' !== $payment_method ? $payment_method : $this->card_on_file( $subscriber, $customer_id );
		if ( '' === $payment_method ) {
			throw new OperationException( 'ppaccess_extra_no_card', __( 'We could not find a payment method on your account. Update it first.', 'paywallproject' ), 409 );
		}

		$order_ids  = array();
		$secrets    = array();
		$processing = false;
		if ( array() !== $one_time ) {
			$result     = $this->charge_one_time( $user_id, $customer_id, $payment_method, $one_time, $ship_to );
			$order_ids  = array_merge( $order_ids, $result['orders'] );
			$processing = ! empty( $result['processing'] );
			if ( '' !== $result['client_secret'] ) {
				$secrets[] = $result['client_secret'];
			}
		}
		foreach ( $levels as $level ) {
			$secret = $this->buy_level( $user_id, $level, $payment_method );
			if ( '' !== $secret ) {
				$secrets[] = $secret;
			}
		}
		foreach ( $recurring as $item ) {
			$result      = $this->start_recurring( $user_id, $customer_id, $payment_method, $item[0], $item[1], $ship_to );
			$order_ids[] = $result['order'];
			if ( '' !== $result['client_secret'] ) {
				$secrets[] = $result['client_secret'];
			}
		}

		\PaywallProjectAccess\Subscriptions\PaymentMethodLabels::forget( $user_id );
		if ( array() !== $secrets ) {
			$message = __( 'Confirm the payment to finish adding your add-ons.', 'paywallproject' );
		} elseif ( $processing ) {
			$message = __( 'Your add-ons were added. Your bank payment usually clears in 3–5 business days; anything we mail goes out once it has.', 'paywallproject' );
		} else {
			$message = __( 'Your add-ons were added.', 'paywallproject' );
		}
		return array(
			'status'         => array() === $secrets ? 'succeeded' : 'requires_action',
			'orders'         => $order_ids,
			'client_secrets' => $secrets,
			'processing'     => $processing,
			'message'        => $message,
		);
	}

	/**
	 * Today's total as the add-on list adds it up: each item's first charge.
	 *
	 * @param array<int,array{0:Extra,1:string}>   $one_time  One-time extras.
	 * @param array<int,array{0:Extra,1:string}>   $recurring Monthly or yearly extras.
	 * @param \PaywallProjectAccess\Domain\Level[] $levels    Add-on levels.
	 * @return int Cents.
	 */
	public static function today_cents( array $one_time, array $recurring, array $levels ): int {
		$total = 0;
		foreach ( array_merge( $one_time, array_values( $recurring ) ) as $item ) {
			$total += $item[0]->charge_cents();
		}
		foreach ( $levels as $level ) {
			$total += $level->addon_sale()->cents();
		}
		return $total;
	}

	/**
	 * One PaymentIntent for every one-time extra in the order.
	 *
	 * @param int                                $user_id        Reader.
	 * @param string                             $customer_id    Stripe customer.
	 * @param string                             $payment_method Card.
	 * @param array<int,array{0:Extra,1:string}> $items          Extras and options.
	 * @param array<string,string>               $ship_to        Address.
	 * @return array{orders:int[],client_secret:string}
	 * @throws OperationException When Stripe refuses.
	 */
	private function charge_one_time( int $user_id, string $customer_id, string $payment_method, array $items, array $ship_to ): array {
		$total    = 0;
		$currency = strtolower( $items[0][0]->currency );
		$names    = array();
		foreach ( $items as $item ) {
			$total  += $item[0]->charge_cents();
			$names[] = $item[0]->name . ( '' !== $item[1] ? ' (' . $item[1] . ')' : '' );
		}
		$order_ids = array();
		foreach ( $items as $item ) {
			$order_ids[] = $this->orders->insert(
				array(
					'user_id'      => $user_id,
					'extra_id'     => $item[0]->id,
					'status'       => ExtraOrder::INCOMPLETE,
					'size'         => $item[1],
					'amount_cents' => $item[0]->charge_cents(),
					'currency'     => $item[0]->currency,
					'ship_to'      => $item[0]->physical ? $ship_to : array(),
				)
			);
		}
		$body = array(
			'amount'                                     => $total,
			'currency'                                   => $currency,
			'customer'                                   => $customer_id,
			'payment_method'                             => $payment_method,
			'confirm'                                    => 'true',
			'description'                                => sprintf( '%s - %s', get_bloginfo( 'name' ), implode( ', ', $names ) ),
			'automatic_payment_methods[enabled]'         => 'true',
			'automatic_payment_methods[allow_redirects]' => 'never',
			'metadata[' . self::META_KEY . ']'           => '1',
			'metadata[user_id]'                          => $user_id,
			'metadata[order_ids]'                        => implode( ',', $order_ids ),
		);
		if ( array() !== $ship_to ) {
			$body['shipping[name]']                 = $ship_to['name'];
			$body['shipping[address][line1]']       = $ship_to['line1'];
			$body['shipping[address][line2]']       = $ship_to['line2'];
			$body['shipping[address][city]']        = $ship_to['city'];
			$body['shipping[address][state]']       = $ship_to['state'];
			$body['shipping[address][postal_code]'] = $ship_to['postal_code'];
			$body['shipping[address][country]']     = $ship_to['country'];
		}
		$body   = OneOffTax::apply( $body, $this->one_off_tax( $currency, $items, $ship_to, $payment_method ) );
		$intent = $this->stripe->request( 'POST', 'payment_intents', $body, 'ppaccess-extras-' . md5( home_url() . '|' . implode( ',', $order_ids ) ) );
		if ( empty( $intent['id'] ) ) {
			foreach ( $order_ids as $id ) {
				$this->orders->update( $id, array( 'status' => ExtraOrder::CANCELED ) );
			}
			throw new OperationException( 'ppaccess_extra_payment_failed', $this->error_message( $intent, __( 'You were not charged for the add-ons.', 'paywallproject' ) ), 402 );
		}
		foreach ( $order_ids as $id ) {
			$this->orders->update( $id, array( 'payment_intent_id' => (string) $intent['id'] ) );
		}
		if ( 'succeeded' === ( $intent['status'] ?? '' ) ) {
			$this->tax()->record( $intent );
			$this->settle_payment( $intent );
			return array(
				'orders'        => $order_ids,
				'client_secret' => '',
			);
		}
		if ( in_array( (string) ( $intent['status'] ?? '' ), array( 'requires_action', 'requires_confirmation' ), true ) && ! empty( $intent['client_secret'] ) ) {
			return array(
				'orders'        => $order_ids,
				'client_secret' => (string) $intent['client_secret'],
			);
		}
		if ( 'processing' === (string) ( $intent['status'] ?? '' ) ) {
			// A bank debit: it clears in a few business days, and the webhook
			// settles or cancels the orders then. Nothing ships before.
			foreach ( $order_ids as $id ) {
				$this->orders->update( $id, array( 'status' => ExtraOrder::PROCESSING ) );
			}
			return array(
				'orders'        => $order_ids,
				'client_secret' => '',
				'processing'    => true,
			);
		}
		foreach ( $order_ids as $id ) {
			$this->orders->update( $id, array( 'status' => ExtraOrder::CANCELED ) );
		}
		throw new OperationException( 'ppaccess_extra_payment_failed', __( 'You were not charged for the add-ons.', 'paywallproject' ), 402 );
	}

	/**
	 * Start one monthly or yearly extra as its own subscription.
	 *
	 * @param int                  $user_id        Reader.
	 * @param string               $customer_id    Stripe customer.
	 * @param string               $payment_method Card.
	 * @param Extra                $extra          Extra.
	 * @param string               $size           Option picked.
	 * @param array<string,string> $ship_to        Address.
	 * @param int                  $order_id       An order made earlier (hosted checkout), or 0 to make one.
	 * @return array{order:int,client_secret:string,approve_url:string}
	 * @throws OperationException When Stripe refuses.
	 */
	private function start_recurring( int $user_id, string $customer_id, string $payment_method, Extra $extra, string $size, array $ship_to, int $order_id = 0 ): array {
		$extra = $this->sync_stripe( $extra );
		if ( $order_id <= 0 ) {
			$order_id = $this->orders->insert(
				array(
					'user_id'      => $user_id,
					'extra_id'     => $extra->id,
					'status'       => ExtraOrder::INCOMPLETE,
					'size'         => $size,
					'amount_cents' => $extra->amount_cents(),
					'currency'     => $extra->currency,
					'ship_to'      => $extra->physical ? $ship_to : array(),
				)
			);
		}
		$body = array(
			'customer'                         => $customer_id,
			'default_payment_method'           => $payment_method,
			'items[0][price]'                  => $extra->stripe_price_id,
			// Charge the saved payment method now. A card the bank wants to
			// approve comes back incomplete with a payment to confirm; a bank
			// debit comes back active while it clears.
			'payment_behavior'                 => 'allow_incomplete',
			'payment_settings[save_default_payment_method]' => 'on_subscription',
			'expand[0]'                        => 'latest_invoice.payment_intent',
			'metadata[' . self::META_KEY . ']' => (string) $extra->id,
			'metadata[user_id]'                => $user_id,
			'metadata[order_id]'               => $order_id,
		);
		// It renews on the day it was bought, like an add-on level: the
		// first charge is the full price the reader was shown.
		if ( $this->tax()->enabled() ) {
			$body['automatic_tax[enabled]'] = 'true';
		}
		$subscription = $this->stripe->request( 'POST', 'subscriptions', $body, 'ppaccess-extra-sub-' . md5( home_url() . '|' . $order_id ) );
		if ( empty( $subscription['id'] ) && isset( $body['automatic_tax[enabled]'] ) && self::is_tax_location_error( $subscription ) ) {
			// Stripe can't place a customer with no address on file. Sell it
			// untaxed rather than refuse it, and say so in the log.
			unset( $body['automatic_tax[enabled]'] );
			$this->logger->warning(
				'extra.tax_skipped',
				array(
					'order_id' => $order_id,
					'reason'   => (string) ( $subscription['error']['message'] ?? '' ),
				)
			);
			$subscription = $this->stripe->request( 'POST', 'subscriptions', $body, 'ppaccess-extra-sub-notax-' . md5( home_url() . '|' . $order_id ) );
		}
		if ( empty( $subscription['id'] ) ) {
			$this->orders->update( $order_id, array( 'status' => ExtraOrder::CANCELED ) );
			throw new OperationException( 'ppaccess_extra_payment_failed', $this->error_message( $subscription, __( 'You were not charged for the add-ons.', 'paywallproject' ) ), 402 );
		}
		$this->orders->update( $order_id, array( 'subscription_id' => (string) $subscription['id'] ) );
		$this->apply_subscription( $subscription );
		$payment = $subscription['latest_invoice']['payment_intent'] ?? null;
		if ( 'incomplete' === ( $subscription['status'] ?? '' ) && is_array( $payment ) && ! empty( $payment['client_secret'] ) ) {
			// Stripe's page for the first invoice, where the reader can approve
			// the charge later (My Account links to it until Stripe ends the
			// subscription, 23 hours on).
			$approve_url = (string) ( $subscription['latest_invoice']['hosted_invoice_url'] ?? '' );
			if ( '' !== $approve_url ) {
				$this->orders->update( $order_id, array( 'approve_url' => esc_url_raw( $approve_url ) ) );
			}
			return array(
				'order'         => $order_id,
				'client_secret' => (string) $payment['client_secret'],
				'approve_url'   => $approve_url,
			);
		}
		return array(
			'order'         => $order_id,
			'client_secret' => '',
			'approve_url'   => '',
		);
	}

	/**
	 * Purchase extras (and/or add-on levels) through Authorize.net CIM/ARB.
	 *
	 * @param int                                           $user_id        Buyer ID.
	 * @param string                                        $customer_id    Authorize.net CIM customer profile ID.
	 * @param array<int,array{0:Extra,1:string}>            $one_time       One-time extras.
	 * @param array<int,array{0:Extra,1:string}>            $recurring      Recurring extras.
	 * @param array<int,\PaywallProjectAccess\Domain\Level> $levels         Add-on levels.
	 * @param array<string,string>                          $ship_to        Shipping address.
	 * @param string                                        $payment_method Optional Accept.js token or saved payment profile ID.
	 * @return array<string,mixed>
	 * @throws OperationException When no card is on file or Authorize.net declines.
	 */
	private function purchase_authorizenet( int $user_id, string $customer_id, array $one_time, array $recurring, array $levels, array $ship_to, string $payment_method ): array {
		$anet               = new \PaywallProjectAccess\Gateways\AuthorizeNet\AuthorizeNetGateway( $this->settings );
		$payment_profile_id = (string) get_user_meta( $user_id, \PaywallProjectAccess\Gateways\AuthorizeNet\AuthorizeNetGateway::META_PAYMENT_PROFILE_ID, true );

		$opaque = \PaywallProjectAccess\Gateways\AuthorizeNet\AuthorizeNetGateway::parse_opaque_token( $payment_method );
		if ( null !== $opaque ) {
			$user  = get_userdata( $user_id );
			$email = $user ? (string) $user->user_email : '';
			if ( '' !== $customer_id && ctype_digit( $customer_id ) ) {
				$added = $anet->create_customer_payment_profile( $customer_id, $opaque['data_descriptor'], $opaque['data_value'], array(), '' === $payment_profile_id );
				\PaywallProjectAccess\Gateways\AuthorizeNet\AuthorizeNetGateway::assert_ok( $added, __( 'Could not save your card.', 'paywallproject' ), 402 );
				$payment_profile_id = (string) ( $added['payment_profile_id'] ?? $payment_profile_id );
			} else {
				$created = $anet->create_customer_profile( $email, 'user_' . $user_id, $opaque['data_descriptor'], $opaque['data_value'] );
				\PaywallProjectAccess\Gateways\AuthorizeNet\AuthorizeNetGateway::assert_ok( $created, __( 'Could not save your card.', 'paywallproject' ), 402 );
				$customer_id        = (string) $created['customer_profile_id'];
				$payment_profile_id = (string) $created['payment_profile_id'];
				update_user_meta( $user_id, Subscriber::META_CUSTOMER_ID, $customer_id );
				update_user_meta( $user_id, Subscriber::META_PAYMENT_GATEWAY, \PaywallProjectAccess\Gateways\AuthorizeNet\AuthorizeNetGateway::ID );
			}
			update_user_meta( $user_id, \PaywallProjectAccess\Gateways\AuthorizeNet\AuthorizeNetGateway::META_PAYMENT_PROFILE_ID, $payment_profile_id );
		}

		if ( '' === $customer_id || '' === $payment_profile_id ) {
			throw new OperationException( 'ppaccess_extra_no_card', __( 'We could not find a payment method on your account. Update it first.', 'paywallproject' ), 409 );
		}

		$user     = get_userdata( $user_id );
		$email    = $user ? (string) $user->user_email : '';
		$currency = strtoupper( (string) $this->settings->get( 'currency', 'USD' ) );
		$created  = array();

		if ( array() !== $one_time ) {
			$total_cents    = 0;
			$names          = array();
			$pending_orders = array();
			foreach ( $one_time as $item ) {
				list( $extra, $size ) = $item;
				$total_cents         += $extra->charge_cents();
				$names[]              = $extra->name;
				$order_id             = $this->orders->insert(
					array(
						'user_id'      => $user_id,
						'extra_id'     => $extra->id,
						'size'         => $size,
						'amount_cents' => $extra->charge_cents(),
						'currency'     => $currency,
						'status'       => ExtraOrder::INCOMPLETE,
						'ship_to'      => $extra->physical ? $ship_to : array(),
					)
				);
				if ( $order_id <= 0 ) {
					foreach ( $pending_orders as $prev ) {
						$this->orders->update( $prev['id'], array( 'status' => ExtraOrder::CANCELED ) );
					}
					throw new OperationException( 'ppaccess_extra_save_failed', __( 'Could not save your add-on order. Please contact support.', 'paywallproject' ), 500 );
				}
				$pending_orders[] = array(
					'id'    => $order_id,
					'extra' => $extra,
				);
			}

			$tx_id = '';
			if ( $total_cents > 0 ) {
				$charge = $anet->charge_profile(
					$total_cents,
					$currency,
					$customer_id,
					$payment_profile_id,
					array(
						'ref_id'         => 'EXT-U' . $user_id,
						'invoice_number' => 'EXT-' . $user_id . '-' . time(),
						'description'    => implode( ', ', $names ),
						'customer_id'    => (string) $user_id,
						'email'          => $email,
						'ship_to'        => $ship_to,
					)
				);
				if ( ! empty( $charge['error'] ) ) {
					foreach ( $pending_orders as $prev ) {
						$this->orders->update( $prev['id'], array( 'status' => ExtraOrder::CANCELED ) );
					}
				}
				\PaywallProjectAccess\Gateways\AuthorizeNet\AuthorizeNetGateway::assert_ok( $charge, __( 'Your card was declined.', 'paywallproject' ), 402 );
				$tx_id = (string) $charge['id'];
			}

			$paid_orders = array();
			foreach ( $pending_orders as $entry ) {
				$this->orders->update(
					$entry['id'],
					array(
						'status'            => ExtraOrder::PAID,
						'payment_intent_id' => $tx_id,
					)
				);
				$this->extras->take_stock( $entry['extra']->id, 1 );
				$created[] = $entry['id'];
				$saved     = $this->orders->find( $entry['id'] );
				if ( $saved ) {
					$paid_orders[] = $saved;
				}
			}

			$this->transactions->record(
				array(
					'user_id'        => $user_id,
					'level_id'       => 0,
					'gateway'        => \PaywallProjectAccess\Gateways\AuthorizeNet\AuthorizeNetGateway::ID,
					'gateway_txn_id' => '' !== $tx_id ? $tx_id : null,
					'amount'         => (float) $total_cents / 100,
					'currency'       => $currency,
					'status'         => 'succeeded',
					'metadata'       => array(
						'source'    => 'extras',
						'gateway'   => \PaywallProjectAccess\Gateways\AuthorizeNet\AuthorizeNetGateway::ID,
						'order_ids' => $created,
					),
				)
			);
			if ( array() !== $paid_orders ) {
				do_action( 'ppaccess_extra_orders_paid', $user_id, $paid_orders );
			}
		}

		foreach ( $recurring as $item ) {
			list( $extra, $size ) = $item;
			$cents                = $extra->charge_cents();
			$tx_id                = '';
			if ( $cents > 0 ) {
				$charge = $anet->charge_profile(
					$cents,
					$currency,
					$customer_id,
					$payment_profile_id,
					array(
						'ref_id'         => 'EXTR-U' . $user_id . '-' . $extra->id,
						'invoice_number' => 'EXR-' . $user_id . '-' . time(),
						'description'    => $extra->name,
						'customer_id'    => (string) $user_id,
						'email'          => $email,
						'ship_to'        => $extra->physical ? $ship_to : array(),
					)
				);
				\PaywallProjectAccess\Gateways\AuthorizeNet\AuthorizeNetGateway::assert_ok( $charge, __( 'Your card was declined.', 'paywallproject' ), 402 );
				$tx_id = (string) $charge['id'];
			}

			$is_year = 'year' === $extra->billing;
			$next_ts = strtotime( $is_year ? '+1 year' : '+1 month' );
			$next_ts = false !== $next_ts ? $next_ts : ( time() + 30 * DAY_IN_SECONDS );
			$arb     = $anet->create_subscription(
				$customer_id,
				$payment_profile_id,
				array(
					'name'            => $extra->name,
					'amount_cents'    => $cents,
					'interval_length' => $is_year ? 12 : 1,
					'interval_unit'   => 'months',
					'start_date'      => gmdate( 'Y-m-d', $next_ts ),
					'invoice_number'  => 'EXR-' . $user_id . '-' . $extra->id,
					'description'     => $extra->name,
				)
			);
			if ( ! empty( $arb['error'] ) || empty( $arb['id'] ) ) {
				if ( '' !== $tx_id ) {
					$rev = $anet->void_transaction( $tx_id );
					if ( ! empty( $rev['error'] ) ) {
						$rev = $anet->refund_transaction( $tx_id, $cents, '', true );
					}
					if ( ! empty( $rev['error'] ) ) {
						$this->transactions->record(
							array(
								'user_id'        => $user_id,
								'level_id'       => 0,
								'gateway'        => \PaywallProjectAccess\Gateways\AuthorizeNet\AuthorizeNetGateway::ID,
								'gateway_txn_id' => $tx_id,
								'amount'         => (float) $cents / 100,
								'currency'       => $currency,
								'status'         => 'succeeded',
								'metadata'       => array(
									'source'          => 'extra_arb_failed',
									'reversal_failed' => true,
								),
							)
						);
					}
				}
				\PaywallProjectAccess\Gateways\AuthorizeNet\AuthorizeNetGateway::assert_ok( $arb, __( 'Could not start recurring extra billing.', 'paywallproject' ), 502 );
			}
			$sub_id   = (string) $arb['id'];
			$order_id = $this->orders->insert(
				array(
					'user_id'           => $user_id,
					'extra_id'          => $extra->id,
					'size'              => $size,
					'amount_cents'      => $cents,
					'currency'          => $currency,
					'status'            => ExtraOrder::ACTIVE,
					'subscription_id'   => $sub_id,
					'payment_intent_id' => $tx_id,
					'expires_at'        => $next_ts,
					'ship_to'           => $extra->physical ? $ship_to : array(),
				)
			);
			if ( $order_id <= 0 ) {
				$anet->cancel_subscription( $sub_id, false );
				if ( '' !== $tx_id ) {
					$rev = $anet->void_transaction( $tx_id );
					if ( ! empty( $rev['error'] ) ) {
						$anet->refund_transaction( $tx_id, $cents, '', true );
					}
				}
				throw new OperationException( 'ppaccess_extra_save_failed', __( 'Could not save your add-on order. Please contact support.', 'paywallproject' ), 500 );
			}
			$created[] = $order_id;
			$this->transactions->record(
				array(
					'user_id'        => $user_id,
					'level_id'       => 0,
					'gateway'        => \PaywallProjectAccess\Gateways\AuthorizeNet\AuthorizeNetGateway::ID,
					'gateway_txn_id' => '' !== $tx_id ? $tx_id : null,
					'amount'         => (float) $cents / 100,
					'currency'       => $currency,
					'status'         => 'succeeded',
					'metadata'       => array(
						'extra'           => 1,
						'order_id'        => $order_id,
						'subscription_id' => $sub_id,
						'gateway'         => \PaywallProjectAccess\Gateways\AuthorizeNet\AuthorizeNetGateway::ID,
					),
				)
			);
			$saved = $this->orders->find( $order_id );
			if ( $saved ) {
				do_action( 'ppaccess_extra_orders_paid', $user_id, array( $saved ) );
			}
		}

		if ( array() !== $levels && class_exists( \PaywallProjectAccess\Plugin::class ) ) {
			$checkout = \PaywallProjectAccess\Plugin::instance()->container()->get( \PaywallProjectAccess\Subscriptions\SubscriptionCheckoutService::class );
			foreach ( $levels as $level ) {
				$checkout->buy_addon_for( $user_id, $level, $payment_profile_id );
			}
		}

		return array(
			'status'  => 'succeeded',
			'gateway' => \PaywallProjectAccess\Gateways\AuthorizeNet\AuthorizeNetGateway::ID,
			'orders'  => $created,
		);
	}

	/**
	 * The card a reader's add-ons would be charged to from My Account, or ''
	 * when they have none on file (a subscriber added by hand, an import, a
	 * free level), so My Account asks for one.
	 *
	 * @param int $user_id Reader.
	 * @return string Payment method id, or ''.
	 */
	public function saved_card( int $user_id ): string {
		$subscriber  = Subscriber::for_user( $user_id );
		$customer_id = (string) get_user_meta( $user_id, Subscriber::META_CUSTOMER_ID, true );
		if ( ! $subscriber || '' === $customer_id ) {
			return '';
		}
		if ( \PaywallProjectAccess\Gateways\AuthorizeNet\AuthorizeNetGateway::ID === $subscriber->gateway() ) {
			return (string) get_user_meta( $user_id, \PaywallProjectAccess\Gateways\AuthorizeNet\AuthorizeNetGateway::META_PAYMENT_PROFILE_ID, true );
		}
		return $this->card_on_file( $subscriber, $customer_id );
	}

	/**
	 * The reader's Stripe customer, made now when they have none.
	 *
	 * @param int $user_id Reader.
	 * @return string Customer id.
	 * @throws OperationException When Stripe will not make one.
	 */
	public function ensure_customer( int $user_id ): string {
		$customer_id = (string) get_user_meta( $user_id, Subscriber::META_CUSTOMER_ID, true );
		if ( '' !== $customer_id ) {
			return $customer_id;
		}
		$user = get_user_by( 'id', $user_id );
		if ( ! $user ) {
			throw new OperationException( 'ppaccess_extra_no_customer', __( 'We could not find your payment details. Please contact us.', 'paywallproject' ), 409 );
		}
		$payload = array(
			'email'             => (string) $user->user_email,
			'metadata[user_id]' => (string) $user_id,
		);
		$name    = trim( (string) $user->first_name . ' ' . (string) $user->last_name );
		if ( '' !== $name ) {
			$payload['name'] = $name;
		}
		$customer = $this->stripe->request( 'POST', 'customers', $payload, 'ppaccess-extra-customer-' . md5( home_url() . '|' . $user_id ) );
		$id       = (string) ( $customer['id'] ?? '' );
		if ( ! empty( $customer['error'] ) || 1 !== preg_match( '/^cus_[A-Za-z0-9]+$/', $id ) ) {
			throw new OperationException( 'ppaccess_extra_no_customer', __( 'We could not set up your payment details. Please try again.', 'paywallproject' ), 502 );
		}
		update_user_meta( $user_id, Subscriber::META_CUSTOMER_ID, $id );
		return $id;
	}

	/**
	 * The card the reader's plan bills.
	 *
	 * @param Subscriber $subscriber  Reader's plan.
	 * @param string     $customer_id Stripe customer.
	 * @return string Payment method id, or empty.
	 */
	private function card_on_file( Subscriber $subscriber, string $customer_id ): string {
		$sub_id = $subscriber->subscription_id();
		if ( '' !== $sub_id ) {
			$plan = $this->stripe->retrieve_subscription( $sub_id );
			$pm   = $plan['default_payment_method'] ?? '';
			$pm   = is_array( $pm ) ? (string) ( $pm['id'] ?? '' ) : (string) $pm;
			if ( '' !== $pm ) {
				return $pm;
			}
		}
		$customer = $this->stripe->request( 'GET', 'customers/' . rawurlencode( $customer_id ), array() );
		$pm       = $customer['invoice_settings']['default_payment_method'] ?? '';
		return is_array( $pm ) ? (string) ( $pm['id'] ?? '' ) : (string) $pm;
	}

	// ── Gifts ──────────────────────────────────────────────────────────────

	/**
	 * One-time products a gift can carry: those the gifted level offers at
	 * checkout, or with no level, those any level offers (the gift form
	 * shows each one only beside the levels that offer it).
	 *
	 * @param int $level_id Gifted level, or 0 for any.
	 * @return Extra[]
	 */
	public function gift_products( int $level_id = 0 ): array {
		if ( ! ExtraRepository::any_on_sale() ) {
			return array();
		}
		$offers   = $this->gift_offers();
		$attached = array();
		foreach ( $offers as $extra_id => $level_ids ) {
			if ( 0 === $level_id || in_array( $level_id, $level_ids, true ) ) {
				$attached[] = $extra_id;
			}
		}
		return array_values(
			array_filter(
				$this->extras->all( false ),
				static fn( Extra $e ): bool => $e->on_sale() && ! $e->is_recurring() && in_array( $e->id, $attached, true )
			)
		);
	}

	/**
	 * Which levels offer each product at checkout. A level that offers its
	 * add-ons in My Account only offers none here.
	 *
	 * @return array<int,int[]> Level ids by product id.
	 */
	public function gift_offers(): array {
		$offers = array();
		foreach ( $this->levels()->all() as $level ) {
			if ( $level->addons_account_only ) {
				continue;
			}
			foreach ( $level->offer_extras as $extra_id ) {
				$offers[ (int) $extra_id ][] = $level->id;
			}
		}
		return $offers;
	}


	/**
	 * Check the products picked on the gift form and price them.
	 *
	 * @param array<int,array{id:int,size?:string}> $picks    Products picked.
	 * @param array<string,mixed>                   $ship_to  Where to mail them.
	 * @param string                                $currency The gift's currency.
	 * @param int                                   $level_id The gifted level; only what it offers can be picked.
	 * @return array{items:array<int,array{0:Extra,1:string}>,amount_cents:int,ship_to:array<string,string>,names:string[]}
	 * @throws OperationException When a pick is unavailable, needs an option or an address, or is priced in another currency.
	 */
	public function price_gift_products( array $picks, array $ship_to, string $currency, int $level_id = 0 ): array {
		$available = array();
		foreach ( $this->gift_products( $level_id ) as $extra ) {
			$available[ $extra->id ] = $extra;
		}
		$items = array();
		$total = 0;
		$names = array();
		$ships = false;
		foreach ( $picks as $pick ) {
			$extra = $available[ (int) ( $pick['id'] ?? 0 ) ] ?? null;
			if ( null === $extra ) {
				throw new OperationException( 'ppaccess_extra_unavailable', __( 'One of the add-ons you picked is no longer available.', 'paywallproject' ), 409 );
			}
			if ( strtoupper( $extra->currency ) !== strtoupper( $currency ) ) {
				/* translators: %s: extra name. */
				throw new OperationException( 'ppaccess_extra_currency', sprintf( __( '%s cannot be added to this gift.', 'paywallproject' ), $extra->name ), 409 );
			}
			$size = sanitize_text_field( (string) ( $pick['size'] ?? '' ) );
			if ( array() !== $extra->sizes && ! in_array( $size, $extra->sizes, true ) ) {
				/* translators: %s: extra name. */
				throw new OperationException( 'ppaccess_extra_size', sprintf( __( 'Choose an option for %s.', 'paywallproject' ), $extra->name ), 400 );
			}
			$items[] = array( $extra, $size );
			$total  += $extra->charge_cents();
			$names[] = $extra->name . ( '' !== $size ? ' (' . $size . ')' : '' );
			$ships   = $ships || $extra->physical;
		}
		$ship_to = $ships ? self::clean_address( $ship_to ) : array();
		if ( $ships && ( '' === $ship_to['line1'] || '' === $ship_to['postal_code'] ) ) {
			throw new OperationException( 'ppaccess_extra_address', __( 'Enter the address to mail the gift to.', 'paywallproject' ), 400 );
		}
		return array(
			'items'        => $items,
			'amount_cents' => $total,
			'ship_to'      => $ship_to,
			'names'        => $names,
		);
	}

	/**
	 * Record the priced gift products as orders waiting for the gift's payment.
	 *
	 * @param int                                $gift_id  Gift.
	 * @param int                                $buyer_id Signed-in buyer, or 0 for a guest.
	 * @param array<int,array{0:Extra,1:string}> $items    From price_gift_products().
	 * @param array<string,string>               $ship_to  Address.
	 * @return int[] Order ids.
	 */
	public function create_gift_orders( int $gift_id, int $buyer_id, array $items, array $ship_to ): array {
		$ids = array();
		foreach ( $items as $item ) {
			$ids[] = $this->orders->insert(
				array(
					'user_id'      => $buyer_id,
					'extra_id'     => $item[0]->id,
					'status'       => ExtraOrder::INCOMPLETE,
					'size'         => $item[1],
					'amount_cents' => $item[0]->charge_cents(),
					'currency'     => $item[0]->currency,
					'ship_to'      => $item[0]->physical ? $ship_to : array(),
					'gift_id'      => $gift_id,
				)
			);
		}
		return array_values( array_filter( $ids ) );
	}

	/**
	 * Note the gift's payment on its product orders, or drop them when the
	 * payment could not be made.
	 *
	 * @param int[]  $order_ids         Orders.
	 * @param string $payment_intent_id Gift PaymentIntent, or empty when it failed.
	 * @return void
	 */
	public function attach_gift_payment( array $order_ids, string $payment_intent_id ): void {
		foreach ( $order_ids as $id ) {
			$this->orders->update(
				(int) $id,
				'' !== $payment_intent_id
					? array( 'payment_intent_id' => $payment_intent_id )
					: array( 'status' => ExtraOrder::CANCELED )
			);
		}
	}

	/**
	 * A gift was paid: its products are paid too, and go on the list to ship.
	 *
	 * @param int $gift_id Gift.
	 * @return int How many orders were settled.
	 */
	public function settle_gift( int $gift_id ): int {
		$fresh = array();
		foreach ( $this->orders->for_gift( $gift_id ) as $order ) {
			if ( ExtraOrder::INCOMPLETE !== $order->status ) {
				continue;
			}
			$this->orders->update( $order->id, array( 'status' => ExtraOrder::PAID ) );
			$this->extras->take_stock( $order->extra_id, $order->quantity );
			$order->status = ExtraOrder::PAID;
			$fresh[]       = $order;
		}
		if ( array() !== $fresh ) {
			do_action( 'ppaccess_extra_orders_paid', $fresh[0]->user_id, $fresh );
		}
		return count( $fresh );
	}

	/**
	 * Who to contact about an order: the reader, or for a gift bought by a
	 * guest, the gift's buyer.
	 *
	 * @param ExtraOrder $order Order.
	 * @return array{name:string,email:string,gift:bool}
	 */
	public static function buyer_contact( ExtraOrder $order ): array {
		$user = $order->user_id > 0 ? get_userdata( $order->user_id ) : false;
		if ( $user ) {
			return array(
				'name'  => '' !== (string) $user->display_name ? (string) $user->display_name : (string) $user->user_email,
				'email' => (string) $user->user_email,
				'gift'  => $order->gift_id > 0,
			);
		}
		if ( $order->gift_id > 0 ) {
			global $wpdb;
			$gift = $wpdb->get_row( $wpdb->prepare( 'SELECT purchaser_first_name, purchaser_last_name, purchaser_email FROM %i WHERE id = %d', $wpdb->prefix . TableRegistry::GIFT_SUBSCRIPTIONS, $order->gift_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One row per order shown.
			if ( is_array( $gift ) ) {
				$name = trim( (string) $gift['purchaser_first_name'] . ' ' . (string) $gift['purchaser_last_name'] );
				return array(
					'name'  => '' !== $name ? $name : (string) $gift['purchaser_email'],
					'email' => (string) $gift['purchaser_email'],
					'gift'  => true,
				);
			}
		}
		return array(
			'name'  => '',
			'email' => '',
			'gift'  => $order->gift_id > 0,
		);
	}

	// ── Hosted checkout ────────────────────────────────────────────────────

	/**
	 * Prepare extras for a Stripe-hosted plan checkout. One-time extras become
	 * extra lines on Stripe's page; monthly or yearly ones are started once
	 * the checkout completes, on the card the reader just used. Every pick
	 * gets an order now so the completion can find it.
	 *
	 * @param int                                   $user_id       Buyer.
	 * @param int                                   $plan_level_id Plan being bought.
	 * @param array<int,array{id:int,size?:string}> $picks         Extras picked.
	 * @param array<string,mixed>                   $ship_to       Address.
	 * @return array{line_items:array<int,string|array{product:string,unit_amount:int,currency:string}>,order_ids:int[],level_ids:int[]}
	 * @throws OperationException When a pick is unavailable or Stripe refuses.
	 */
	public function prepare_hosted( int $user_id, int $plan_level_id, array $picks, array $ship_to ): array {
		// Levels start on the saved card once Stripe's page is paid.
		$level_ids = array_map( static fn( $level ): int => $level->id, $this->picked_levels( $user_id, $plan_level_id, $picks ) );
		$picks     = array_values( array_filter( $picks, static fn( $pick ): bool => (int) ( $pick['level'] ?? 0 ) <= 0 ) );
		$available = array();
		foreach ( $this->available_for( $user_id, $plan_level_id ) as $extra ) {
			$available[ $extra->id ] = $extra;
		}
		$lines     = array();
		$order_ids = array();
		$ship_to   = self::clean_address( $ship_to );
		foreach ( $picks as $pick ) {
			$extra = $available[ (int) ( $pick['id'] ?? 0 ) ] ?? null;
			if ( null === $extra ) {
				throw new OperationException( 'ppaccess_extra_unavailable', __( 'One of the add-ons you picked is no longer available.', 'paywallproject' ), 409 );
			}
			$size = sanitize_text_field( (string) ( $pick['size'] ?? '' ) );
			if ( array() !== $extra->sizes && ! in_array( $size, $extra->sizes, true ) ) {
				/* translators: %s: extra name. */
				throw new OperationException( 'ppaccess_extra_size', sprintf( __( 'Choose an option for %s.', 'paywallproject' ), $extra->name ), 400 );
			}
			if ( $extra->physical && ( '' === $ship_to['line1'] || '' === $ship_to['postal_code'] ) ) {
				throw new OperationException( 'ppaccess_extra_address', __( 'Enter a shipping address for the items we mail to you.', 'paywallproject' ), 400 );
			}
			$extra       = $this->sync_stripe( $extra );
			$order_ids[] = $this->orders->insert(
				array(
					'user_id'      => $user_id,
					'extra_id'     => $extra->id,
					'status'       => ExtraOrder::INCOMPLETE,
					'size'         => $size,
					'amount_cents' => $extra->is_recurring() ? $extra->amount_cents() : $extra->charge_cents(),
					'currency'     => $extra->currency,
					'ship_to'      => $extra->physical ? $ship_to : array(),
				)
			);
			if ( ! $extra->is_recurring() ) {
				// On sale: the same Stripe product at the sale price, so
				// Stripe's page shows the price the reader saw here.
				$lines[] = $extra->sale()->running()
					? array(
						'product'     => $extra->stripe_product_id,
						'unit_amount' => $extra->charge_cents(),
						'currency'    => strtolower( $extra->currency ),
					)
					: $extra->stripe_price_id;
			}
		}
		return array(
			'line_items' => $lines,
			'order_ids'  => $order_ids,
			'level_ids'  => $level_ids,
		);
	}

	/**
	 * Settle the extras of a completed hosted checkout: one-time ones were paid
	 * on Stripe's page; monthly or yearly ones start now on the saved card.
	 *
	 * @param array<string,mixed> $session Stripe Checkout Session.
	 * @param int                 $user_id Buyer.
	 * @return void
	 */
	public function complete_hosted( array $session, int $user_id ): void {
		if ( $user_id <= 0 ) {
			return;
		}
		$this->start_hosted_levels( $session, $user_id );
		$ids = array_filter( array_map( 'absint', explode( ',', (string) ( $session['metadata']['ppaccess_extra_orders'] ?? '' ) ) ) );
		if ( array() === $ids ) {
			return;
		}
		$paid_by = (string) ( $session['payment_intent'] ?? '' );
		if ( '' === $paid_by && ! empty( $session['invoice'] ) ) {
			$invoice = $this->stripe->request( 'GET', 'invoices/' . rawurlencode( (string) $session['invoice'] ), array() );
			$paid_by = (string) ( $invoice['payment_intent'] ?? $invoice['payments']['data'][0]['payment']['payment_intent'] ?? $session['invoice'] );
		}
		$fresh      = array();
		$subscriber = Subscriber::for_user( $user_id );
		foreach ( $ids as $id ) {
			$order = $this->orders->find( $id );
			if ( null === $order || $order->user_id !== $user_id || ExtraOrder::INCOMPLETE !== $order->status ) {
				continue;
			}
			$extra = $this->extras->find( $order->extra_id );
			if ( null === $extra ) {
				continue;
			}
			if ( ! $extra->is_recurring() ) {
				$this->orders->update(
					$order->id,
					array(
						'status'            => ExtraOrder::PAID,
						'payment_intent_id' => $paid_by,
					)
				);
				$this->extras->take_stock( $extra->id, $order->quantity );
				$fresh[] = $this->orders->find( $order->id ) ?? $order;
				continue;
			}
			$customer = (string) ( $session['customer'] ?? '' );
			$card     = $subscriber ? $this->card_on_file( $subscriber, $customer ) : '';
			if ( null === $subscriber || '' === $customer || '' === $card ) {
				$this->orders->update( $order->id, array( 'status' => ExtraOrder::CANCELED ) );
				continue;
			}
			try {
				$result = $this->start_recurring( $user_id, $customer, $card, $extra, $order->size, $order->ship_to, $order->id );
				if ( '' !== $result['client_secret'] ) {
					$started = $this->orders->find( $order->id );
					if ( $started && '' !== $started->approve_url ) {
						// The bank wants the reader to approve this charge, which
						// cannot happen off the page. It waits; the reader is
						// emailed Stripe's page to approve it.
						/**
						 * A recurring extra is waiting for the reader to approve its first charge.
						 *
						 * @param ExtraOrder $order The order, with approve_url set.
						 */
						do_action( 'ppaccess_extra_needs_approval', $started );
					} else {
						// No page to send them to: stop it so nothing is left
						// half-paid. The extra stays on offer in My Account.
						if ( $started && '' !== $started->subscription_id ) {
							$this->stripe->cancel_subscription( $started->subscription_id, false );
						}
						$this->orders->update( $order->id, array( 'status' => ExtraOrder::CANCELED ) );
						$this->logger->error( 'extra.hosted_recurring_needs_approval', array( 'order_id' => $order->id ), $user_id );
					}
				}
			} catch ( OperationException $e ) {
				$this->orders->update( $order->id, array( 'status' => ExtraOrder::CANCELED ) );
				$this->logger->error( 'extra.hosted_recurring_failed', array( 'order_id' => $order->id ), $user_id );
			}
		}
		if ( array() !== $fresh ) {
			do_action( 'ppaccess_extra_orders_paid', $user_id, $fresh );
		}
	}

	/**
	 * Start the levels ticked on a hosted checkout, on the card just saved.
	 * The bank cannot ask the reader to approve a charge off the page, so a
	 * level it holds is logged and stays on offer in My Account.
	 *
	 * @param array<string,mixed> $session Stripe Checkout Session.
	 * @param int                 $user_id Buyer.
	 * @return void
	 */
	private function start_hosted_levels( array $session, int $user_id ): void {
		$ids = array_filter( array_map( 'absint', explode( ',', (string) ( $session['metadata']['ppaccess_addon_levels'] ?? '' ) ) ) );
		if ( array() === $ids ) {
			return;
		}
		$subscriber = Subscriber::for_user( $user_id );
		$card       = $subscriber ? $this->card_on_file( $subscriber, (string) ( $session['customer'] ?? '' ) ) : '';
		$repo       = $this->levels();
		foreach ( $ids as $id ) {
			$level = $repo->find( $id );
			if ( null === $level || '' === $card ) {
				$this->logger->error( 'extra.hosted_level_failed', array( 'level_id' => $id ), $user_id );
				continue;
			}
			try {
				if ( '' !== $this->buy_level( $user_id, $level, $card ) ) {
					$this->logger->error( 'extra.hosted_level_needs_approval', array( 'level_id' => $id ), $user_id );
				}
			} catch ( OperationException $e ) {
				$this->logger->error( 'extra.hosted_level_failed', array( 'level_id' => $id ), $user_id );
			}
		}
	}

	// ── Keeping orders in step ─────────────────────────────────────────────

	/**
	 * Whether a Stripe object belongs to an extra.
	 *
	 * @param array<string,mixed> $stripe_object Stripe object.
	 * @return bool
	 */
	public static function is_extra_object( array $stripe_object ): bool {
		$metadata = $stripe_object['metadata'] ?? null;
		if ( ! is_array( $metadata ) || ! isset( $metadata[ self::META_KEY ] ) ) {
			$metadata = $stripe_object['parent']['subscription_details']['metadata'] ?? $stripe_object['subscription_details']['metadata'] ?? null;
		}
		return is_array( $metadata ) && '' !== (string) ( $metadata[ self::META_KEY ] ?? '' );
	}

	/**
	 * Handle a webhook for an extra. Called before the plan's handlers, which
	 * never see these objects.
	 *
	 * @param string              $type   Event type.
	 * @param array<string,mixed> $stripe_object Event object.
	 * @return bool False when Stripe could not be read, so the event is retried.
	 */
	public function handle_event( string $type, array $stripe_object ): bool {
		switch ( $type ) {
			case 'payment_intent.succeeded':
				$this->settle_payment( $stripe_object );
				return true;
			case 'payment_intent.payment_failed':
			case 'payment_intent.canceled':
				foreach ( $this->orders->by_payment_intent( (string) ( $stripe_object['id'] ?? '' ) ) as $order ) {
					if ( in_array( $order->status, array( ExtraOrder::INCOMPLETE, ExtraOrder::PROCESSING ), true ) ) {
						$this->orders->update( $order->id, array( 'status' => ExtraOrder::CANCELED ) );
					}
				}
				return true;
			case 'customer.subscription.created':
			case 'customer.subscription.updated':
			case 'customer.subscription.deleted':
				return $this->sync_subscription( (string) ( $stripe_object['id'] ?? '' ) );
			case 'invoice.payment_succeeded':
			case 'invoice.paid':
			case 'invoice.payment_failed':
				$sub_id = (string) ( $stripe_object['parent']['subscription_details']['subscription'] ?? $stripe_object['subscription'] ?? '' );
				if ( '' === $sub_id ) {
					return true;
				}
				if ( 'invoice.payment_failed' !== $type ) {
					$this->record_invoice( $stripe_object, $sub_id );
				}
				$synced = $this->sync_subscription( $sub_id );
				if ( 'invoice.payment_failed' === $type ) {
					$order = $this->orders->by_subscription( $sub_id );
					$extra = $order ? $this->extras->find( $order->extra_id ) : null;
					if ( $order && $extra && $order->user_id > 0 ) {
						/** Same notice as a plan's failed renewal: the reader's email and Slack. */
						do_action( 'ppaccess_payment_failed', $order->user_id, $stripe_object + array( 'ppaccess_extra_name' => $extra->name ) );
					}
				}
				return $synced;
			default:
				return true;
		}
	}

	/**
	 * Mark a paid one-time order: paid, stock taken, ledger row, publisher told.
	 *
	 * @param array<string,mixed> $intent Stripe PaymentIntent.
	 * @return void
	 */
	public function settle_payment( array $intent ): void {
		if ( 'succeeded' !== ( $intent['status'] ?? '' ) ) {
			return;
		}
		$orders = $this->orders->by_payment_intent( (string) ( $intent['id'] ?? '' ) );
		$fresh  = array();
		foreach ( $orders as $order ) {
			if ( ! in_array( $order->status, array( ExtraOrder::INCOMPLETE, ExtraOrder::PROCESSING ), true ) ) {
				continue;
			}
			$this->orders->update( $order->id, array( 'status' => ExtraOrder::PAID ) );
			$this->extras->take_stock( $order->extra_id, $order->quantity );
			$fresh[] = $order;
		}
		if ( array() === $fresh ) {
			return;
		}
		$user_id = (int) ( $intent['metadata']['user_id'] ?? $fresh[0]->user_id );
		if ( null === $this->transactions->find_by_gateway_txn( 'stripe', (string) $intent['id'] ) ) {
			$this->transactions->record(
				array(
					'user_id'        => $user_id,
					'level_id'       => 0,
					'gateway'        => 'stripe',
					'gateway_txn_id' => (string) $intent['id'],
					'amount'         => (float) ( $intent['amount_received'] ?? $intent['amount'] ?? 0 ) / 100,
					'currency'       => strtoupper( (string) ( $intent['currency'] ?? 'USD' ) ),
					'status'         => 'succeeded',
					'metadata'       => array(
						'extra'     => 1,
						'order_ids' => array_map( static fn( ExtraOrder $o ): int => $o->id, $fresh ),
					),
				)
			);
		}
		/**
		 * A reader bought extras. Emails the publisher about anything to ship.
		 *
		 * @param int          $user_id Reader.
		 * @param ExtraOrder[] $orders  The new orders.
		 */
		do_action( 'ppaccess_extra_orders_paid', $user_id, $fresh );
	}

	/**
	 * Mark one-time orders refunded after a refund made in Stripe (or from
	 * the transaction screen).
	 *
	 * A full refund covers every order the payment carried. A partial refund
	 * of a payment that held only extras covers whole orders, oldest first,
	 * as far as the amount reaches. A partial refund of a payment shared with
	 * a plan or a gift cannot be told apart from a refund of the plan, so it
	 * changes nothing.
	 *
	 * @param array<string,mixed> $charge Stripe Charge from charge.refunded.
	 * @return int How many orders were marked refunded.
	 */
	public function apply_refund( array $charge ): int {
		$intent_id = $charge['payment_intent'] ?? '';
		$intent_id = is_array( $intent_id ) ? (string) ( $intent_id['id'] ?? '' ) : (string) $intent_id;
		if ( '' === $intent_id ) {
			return 0;
		}
		$orders = array_values(
			array_filter(
				$this->orders->by_payment_intent( $intent_id ),
				static fn( ExtraOrder $o ): bool => ! $o->is_recurring() && in_array( $o->status, array( ExtraOrder::PAID, ExtraOrder::SHIPPED ), true )
			)
		);
		if ( array() === $orders ) {
			return 0;
		}
		$charged  = (int) ( $charge['amount'] ?? 0 );
		$refunded = (int) ( $charge['amount_refunded'] ?? 0 );
		$full     = ! empty( $charge['refunded'] ) || ( $charged > 0 && $refunded >= $charged );
		if ( ! $full && ! self::is_extra_object( $charge ) ) {
			$total = 0;
			foreach ( $this->orders->by_payment_intent( $intent_id ) as $order ) {
				$total += $order->amount_cents * $order->quantity;
			}
			if ( $total < $charged ) {
				return 0;
			}
		}
		usort( $orders, static fn( ExtraOrder $a, ExtraOrder $b ): int => $a->id <=> $b->id );
		// Orders an earlier refund already covered count against the total.
		$covered = 0;
		foreach ( $this->orders->by_payment_intent( $intent_id ) as $order ) {
			if ( ExtraOrder::REFUNDED === $order->status ) {
				$covered += $order->amount_cents * $order->quantity;
			}
		}
		$marked = 0;
		foreach ( $orders as $order ) {
			$covered += $order->amount_cents * $order->quantity;
			if ( ! $full && $covered > $refunded ) {
				break;
			}
			$this->orders->update( $order->id, array( 'status' => ExtraOrder::REFUNDED ) );
			++$marked;
		}
		return $marked;
	}

	/**
	 * Reread an extra's subscription from Stripe and mirror it on its order.
	 *
	 * @param string $subscription_id Stripe subscription id.
	 * @return bool False when Stripe could not be read.
	 */
	public function sync_subscription( string $subscription_id ): bool {
		if ( '' === $subscription_id ) {
			return true;
		}
		$subscription = $this->stripe->retrieve_subscription( $subscription_id );
		if ( 'resource_missing' === ( $subscription['error']['code'] ?? '' ) ) {
			$order = $this->orders->by_subscription( $subscription_id );
			if ( $order && $order->is_live() ) {
				$this->orders->update( $order->id, array( 'status' => ExtraOrder::CANCELED ) );
			}
			return true;
		}
		if ( empty( $subscription['id'] ) ) {
			return false;
		}
		$this->apply_subscription( $subscription );
		return true;
	}

	/**
	 * Mirror a Stripe subscription on its order.
	 *
	 * @param array<string,mixed> $subscription Stripe subscription.
	 * @return void
	 */
	private function apply_subscription( array $subscription ): void {
		$order = $this->orders->by_subscription( (string) ( $subscription['id'] ?? '' ) );
		if ( null === $order ) {
			$order_id = (int) ( $subscription['metadata']['order_id'] ?? 0 );
			$order    = $order_id > 0 ? $this->orders->find( $order_id ) : null;
			if ( null === $order || ( '' !== $order->subscription_id && $order->subscription_id !== (string) $subscription['id'] ) ) {
				return;
			}
			$this->orders->update( $order->id, array( 'subscription_id' => (string) $subscription['id'] ) );
		}
		$status = match ( (string) ( $subscription['status'] ?? '' ) ) {
			'active', 'trialing' => ! empty( $subscription['cancel_at_period_end'] ) ? ExtraOrder::PENDING_CANCEL : ExtraOrder::ACTIVE,
			'past_due'           => ExtraOrder::PAST_DUE,
			'incomplete'         => ExtraOrder::INCOMPLETE,
			default              => ExtraOrder::CANCELED,
		};
		$was_new = ExtraOrder::INCOMPLETE === $order->status && ExtraOrder::ACTIVE === $status;
		$values  = array(
			'status'     => $status,
			'expires_at' => SubscriptionPeriod::end( $subscription ),
		);
		if ( ExtraOrder::INCOMPLETE !== $status ) {
			// The approval link only means something while Stripe waits.
			$values['approve_url'] = '';
		}
		$this->orders->update( $order->id, $values );
		if ( $was_new ) {
			$fresh        = $this->orders->find( $order->id );
			$fresh_orders = $fresh ? array( $fresh ) : array();
			if ( array() !== $fresh_orders ) {
				do_action( 'ppaccess_extra_orders_paid', $order->user_id, $fresh_orders );
			}
		}
	}

	/**
	 * Write a ledger row for a paid extras invoice, once.
	 *
	 * @param array<string,mixed> $invoice         Stripe invoice.
	 * @param string              $subscription_id Its subscription.
	 * @return void
	 */
	private function record_invoice( array $invoice, string $subscription_id ): void {
		$paid  = (int) ( $invoice['amount_paid'] ?? 0 );
		$order = $this->orders->by_subscription( $subscription_id );
		$txn   = (string) ( $invoice['payment_intent'] ?? $invoice['id'] ?? '' );
		if ( $paid <= 0 || null === $order || '' === $txn || null !== $this->transactions->find_by_gateway_txn( 'stripe', $txn ) ) {
			return;
		}
		$this->transactions->record(
			array(
				'user_id'        => $order->user_id,
				'level_id'       => 0,
				'gateway'        => 'stripe',
				'gateway_txn_id' => $txn,
				'amount'         => $paid / 100,
				'currency'       => strtoupper( (string) ( $invoice['currency'] ?? $order->currency ) ),
				'status'         => 'succeeded',
				'metadata'       => array(
					'extra'           => 1,
					'order_id'        => $order->id,
					'subscription_id' => $subscription_id,
				),
			)
		);
	}

	// ── Reader and staff actions ───────────────────────────────────────────

	/**
	 * Stop a recurring extra at the end of its paid period.
	 *
	 * @param int $user_id  Reader.
	 * @param int $order_id Order.
	 * @return ExtraOrder
	 * @throws OperationException When it is not the reader's, does not renew, or Stripe refuses.
	 */
	public function cancel( int $user_id, int $order_id ): ExtraOrder {
		$order = $this->own_recurring( $user_id, $order_id );
		if ( ExtraOrder::PENDING_CANCEL === $order->status ) {
			return $order;
		}
		if ( '' !== $order->subscription_id && ctype_digit( $order->subscription_id ) ) {
			$anet     = new \PaywallProjectAccess\Gateways\AuthorizeNet\AuthorizeNetGateway( $this->settings );
			$response = $anet->cancel_subscription( $order->subscription_id, true );
			if ( ! empty( $response['error'] ) ) {
				throw new OperationException( 'ppaccess_extra_cancel_failed', (string) ( $response['error']['message'] ?? __( 'Could not cancel the add-on. Please try again.', 'paywallproject' ) ), 502 );
			}
			$updated = $this->orders->update( $order->id, array( 'status' => ExtraOrder::PENDING_CANCEL ) );
			if ( ! $updated ) {
				throw new OperationException( 'ppaccess_extra_cancel_failed', __( 'Could not cancel the add-on. Please try again.', 'paywallproject' ), 500 );
			}
			return $this->orders->find( $order->id ) ?? $order;
		}
		// A fresh key each time: cancel, resume and cancel again in one
		// period must each reach Stripe, not replay the first answer.
		$response = $this->stripe->cancel_subscription( $order->subscription_id, true, 'ppaccess-extra-cancel-' . md5( home_url() . '|' . $order->id . '|' . wp_generate_uuid4() ) );
		if ( empty( $response['id'] ) ) {
			throw new OperationException( 'ppaccess_extra_cancel_failed', __( 'Could not cancel the add-on. Please try again.', 'paywallproject' ), 502 );
		}
		$this->apply_subscription( $response );
		return $this->orders->find( $order->id ) ?? $order;
	}

	/**
	 * The reader's recurring extras that will renew unless cancelled.
	 *
	 * @param int $user_id Reader.
	 * @return ExtraOrder[]
	 */
	public function renewing( int $user_id ): array {
		return array_values(
			array_filter(
				$this->orders->for_user( $user_id ),
				static fn( ExtraOrder $o ): bool => $o->is_recurring() && in_array( $o->status, array( ExtraOrder::ACTIVE, ExtraOrder::PAST_DUE ), true ) && '' !== $o->subscription_id
			)
		);
	}

	/**
	 * The reader's recurring extras that are still running (renewing, set to
	 * end, or with a payment due).
	 *
	 * @param int $user_id Reader.
	 * @return ExtraOrder[]
	 */
	public function live_recurring( int $user_id ): array {
		return array_values(
			array_filter(
				$this->orders->for_user( $user_id ),
				static fn( ExtraOrder $o ): bool => $o->is_recurring() && $o->is_live() && '' !== $o->subscription_id
			)
		);
	}

	/**
	 * Stop every recurring extra at the end of its paid period, for a reader
	 * who asked to cancel them along with their plan. One that Stripe
	 * refuses is logged and left as it is.
	 *
	 * @param int $user_id Reader.
	 * @return int How many were set to end.
	 */
	public function cancel_all( int $user_id ): int {
		$count = 0;
		foreach ( $this->renewing( $user_id ) as $order ) {
			try {
				$this->cancel( $user_id, $order->id );
				++$count;
			} catch ( OperationException $e ) {
				$this->logger->error( 'extra.cancel_with_plan_failed', array( 'order_id' => $order->id ), $user_id );
			}
		}
		return $count;
	}

	/**
	 * Start every recurring product that was set to end renewing again, for
	 * a reader who resumed their plan and asked to keep them.
	 *
	 * @param int $user_id Reader.
	 * @return int How many were resumed.
	 */
	public function resume_all( int $user_id ): int {
		$count = 0;
		foreach ( $this->orders->for_user( $user_id ) as $order ) {
			if ( ! $order->is_recurring() || ExtraOrder::PENDING_CANCEL !== $order->status ) {
				continue;
			}
			try {
				$this->resume( $user_id, $order->id );
				++$count;
			} catch ( OperationException $e ) {
				$this->logger->error( 'extra.resume_with_plan_failed', array( 'order_id' => $order->id ), $user_id );
			}
		}
		return $count;
	}

	/**
	 * Start a recurring extra that was set to end renewing again.
	 *
	 * @param int $user_id  Reader.
	 * @param int $order_id Order.
	 * @return ExtraOrder
	 * @throws OperationException When it is not waiting to end or Stripe refuses.
	 */
	public function resume( int $user_id, int $order_id ): ExtraOrder {
		$order = $this->own_recurring( $user_id, $order_id );
		if ( ExtraOrder::PENDING_CANCEL !== $order->status ) {
			throw new OperationException( 'ppaccess_extra_not_resumable', __( 'Only an add-on set to end can be resumed.', 'paywallproject' ), 409 );
		}
		if ( '' !== $order->subscription_id && ctype_digit( $order->subscription_id ) ) {
			$extra       = $this->extras->find( $order->extra_id );
			$customer_id = (string) get_user_meta( $user_id, Subscriber::META_CUSTOMER_ID, true );
			$profile_id  = (string) get_user_meta( $user_id, \PaywallProjectAccess\Gateways\AuthorizeNet\AuthorizeNetGateway::META_PAYMENT_PROFILE_ID, true );
			if ( ! $extra || '' === $customer_id || '' === $profile_id ) {
				throw new OperationException( 'ppaccess_extra_resume_failed', __( 'Could not resume the add-on. Please try again.', 'paywallproject' ), 409 );
			}
			$anet     = new \PaywallProjectAccess\Gateways\AuthorizeNet\AuthorizeNetGateway( $this->settings );
			$is_year  = 'year' === $extra->billing;
			$start_ts = max( time() + DAY_IN_SECONDS, (int) $order->expires_at );
			$arb      = $anet->create_subscription(
				$customer_id,
				$profile_id,
				array(
					'name'            => $extra->name,
					'amount_cents'    => $order->amount_cents > 0 ? $order->amount_cents : $extra->charge_cents(),
					'interval_length' => $is_year ? 12 : 1,
					'interval_unit'   => 'months',
					'start_date'      => gmdate( 'Y-m-d', $start_ts ),
					'invoice_number'  => 'EXR-' . $user_id . '-' . $extra->id,
					'description'     => $extra->name,
				)
			);
			if ( ! empty( $arb['error'] ) || empty( $arb['id'] ) ) {
				throw new OperationException( 'ppaccess_extra_resume_failed', __( 'Could not resume the add-on. Please try again.', 'paywallproject' ), 502 );
			}
			$saved = $this->orders->update(
				$order->id,
				array(
					'subscription_id' => (string) $arb['id'],
					'status'          => ExtraOrder::ACTIVE,
				)
			);
			if ( ! $saved ) {
				$anet->cancel_subscription( (string) $arb['id'], false );
				throw new OperationException( 'ppaccess_extra_resume_failed', __( 'Could not resume the add-on. Please try again.', 'paywallproject' ), 500 );
			}
			return $this->orders->find( $order->id ) ?? $order;
		}
		$response = $this->stripe->resume_subscription( $order->subscription_id, 'ppaccess-extra-resume-' . md5( home_url() . '|' . $order->id . '|' . wp_generate_uuid4() ) );
		if ( empty( $response['id'] ) ) {
			throw new OperationException( 'ppaccess_extra_resume_failed', __( 'Could not resume the add-on. Please try again.', 'paywallproject' ), 502 );
		}
		$this->apply_subscription( $response );
		return $this->orders->find( $order->id ) ?? $order;
	}

	/**
	 * The reader's own recurring order.
	 *
	 * @param int $user_id  Reader.
	 * @param int $order_id Order.
	 * @return ExtraOrder
	 * @throws OperationException When it is not theirs or does not renew.
	 */
	private function own_recurring( int $user_id, int $order_id ): ExtraOrder {
		$order = $this->orders->find( $order_id );
		if ( null === $order || $order->user_id !== $user_id ) {
			throw new OperationException( 'ppaccess_extra_not_found', __( 'Add-on not found.', 'paywallproject' ), 404 );
		}
		if ( ! $order->is_recurring() || ! $order->is_live() ) {
			throw new OperationException( 'ppaccess_extra_not_recurring', __( 'This add-on does not renew.', 'paywallproject' ), 409 );
		}
		return $order;
	}

	/**
	 * Mark a one-time order shipped, with an optional tracking number.
	 *
	 * @param int    $order_id Order.
	 * @param string $carrier  Carrier.
	 * @param string $tracking Tracking number.
	 * @param bool   $notify   Whether to email the reader.
	 * @return ExtraOrder
	 * @throws OperationException When the order is not waiting to ship.
	 */
	public function mark_shipped( int $order_id, string $carrier, string $tracking, bool $notify ): ExtraOrder {
		$order = $this->orders->find( $order_id );
		if ( null === $order || ! $order->to_ship() ) {
			throw new OperationException( 'ppaccess_extra_not_to_ship', __( 'This order is not waiting to be shipped.', 'paywallproject' ), 409 );
		}
		$this->orders->update(
			$order->id,
			array(
				'status'          => ExtraOrder::SHIPPED,
				'carrier'         => sanitize_text_field( $carrier ),
				'tracking_number' => sanitize_text_field( $tracking ),
				'shipped_at'      => time(),
			)
		);
		$shipped = $this->orders->find( $order->id ) ?? $order;
		if ( $notify ) {
			/**
			 * An extra was shipped; emails the reader.
			 *
			 * @param ExtraOrder $order The order.
			 */
			do_action( 'ppaccess_extra_order_shipped', $shipped );
		}
		return $shipped;
	}

	/**
	 * A tracking link for a carrier and number, or empty.
	 *
	 * @param string $carrier  Carrier.
	 * @param string $tracking Tracking number.
	 * @return string
	 */
	public static function tracking_url( string $carrier, string $tracking ): string {
		$number = rawurlencode( preg_replace( '/\s+/', '', $tracking ) ?? '' );
		if ( '' === $number ) {
			return '';
		}
		return match ( strtolower( $carrier ) ) {
			'usps'  => 'https://tools.usps.com/go/TrackConfirmAction?tLabels=' . $number,
			'ups'   => 'https://www.ups.com/track?tracknum=' . $number,
			'fedex' => 'https://www.fedex.com/fedextrack/?trknbr=' . $number,
			'dhl'   => 'https://www.dhl.com/global-en/home/tracking/tracking-express.html?tracking-id=' . $number,
			default => '',
		};
	}

	/**
	 * A shipping address with every key present and trimmed.
	 *
	 * @param array<string,mixed> $raw Address fields.
	 * @return array<string,string>
	 */
	public static function clean_address( array $raw ): array {
		$out = array();
		foreach ( array( 'name', 'line1', 'line2', 'city', 'state', 'postal_code', 'country' ) as $key ) {
			$out[ $key ] = sanitize_text_field( (string) ( $raw[ $key ] ?? '' ) );
		}
		$out['country'] = strtoupper( '' !== $out['country'] ? $out['country'] : 'US' );
		return $out;
	}

	/**
	 * Stripe's message, or a fallback.
	 *
	 * @param array<string,mixed> $response Stripe response.
	 * @param string              $fallback Message.
	 * @return string
	 */
	private function error_message( array $response, string $fallback ): string {
		$message = (string) ( $response['error']['message'] ?? '' );
		return '' !== $message ? $message : $fallback;
	}
}
