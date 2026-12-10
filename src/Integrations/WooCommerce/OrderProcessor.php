<?php
/**
 * WooCommerce order-to-subscriber bridge.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Integrations\WooCommerce;

use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Subscriptions\SubscriptionService;
use PaywallProjectAccess\Subscriptions\TransactionRepository;
use PaywallProjectAccess\Support\Logger;

/**
 * Processes paid WooCommerce orders in an HPOS-safe way.
 */
final class OrderProcessor {

	/** User meta key for the one-time Woo order currently granting access. */
	private const META_ACCESS_ORDER_ID = '_ppaccess_woocommerce_access_order_id';

	/** User meta key for the level granted by the one-time Woo order. */
	private const META_ACCESS_LEVEL_ID = '_ppaccess_woocommerce_access_level_id';

	/** HPOS-safe order meta key for the user granted access by this order. */
	private const ORDER_META_ACCESS_USER_ID = '_ppaccess_woocommerce_access_user_id';

	/** HPOS-safe order meta key for the level granted by this order. */
	private const ORDER_META_ACCESS_LEVEL_ID = '_ppaccess_woocommerce_access_level_id';

	/**
	 * Constructor.
	 *
	 * @param MappingRepository          $mappings     Mapping repository.
	 * @param LevelRepository|null       $levels       Level repository.
	 * @param SubscriptionService|null   $subscriptions Subscription service.
	 * @param TransactionRepository|null $transactions Transaction repository.
	 * @param Logger|null                $logger       Plugin logger.
	 */
	public function __construct(
		private readonly MappingRepository $mappings,
		private readonly ?LevelRepository $levels = null,
		private readonly ?SubscriptionService $subscriptions = null,
		private readonly ?TransactionRepository $transactions = null,
		private readonly ?Logger $logger = null
	) {}

	/**
	 * Process one WooCommerce order.
	 *
	 * Reached from `handle_status_change()`, which runs on
	 * `woocommerce_order_status_changed` for both the `processing` and
	 * `completed` transitions.
	 *
	 * Safe to run more than once for one order. One-time purchases apply access
	 * exactly once, while subscription orders may refresh access after WCS has
	 * advanced its authoritative dates. A transaction keyed by the Woo order ID
	 * keeps the ledger to a single row across repeat callbacks and retries.
	 *
	 * @param int|object $order_id Woo order ID or an order-like object (useful for tests).
	 * @return bool Whether a mapped order was processed.
	 */
	public function process_order( int|object $order_id ): bool {
		$order = $this->resolve_order( $order_id );
		if ( ! $order ) {
			return false;
		}

		$order_number = $this->order_id( $order, $order_id );

		$matched = $this->match_order_item( $order );
		if ( null === $matched ) {
			return false;
		}

		$level_id = $matched['level_id'];
		$level    = $this->levels ? $this->levels->find( $level_id ) : null;
		if ( ! $level || 'active' !== (string) ( $level->status ?? '' ) ) {
			$this->debug(
				'woocommerce.order_skipped_inactive_level',
				array(
					'order_id' => $this->order_id( $order, $order_id ),
					'level_id' => $level_id,
				)
			);
			return false;
		}

		// Subscription orders may need a second access sync after WCS advances its
		// dates. One-time orders are guarded separately once their ownership is
		// known so an old callback cannot replace a newer purchase.
		$txn_key          = 'order_' . $order_number;
		$already_recorded = $order_number > 0
			&& $this->transactions
			&& (bool) $this->transactions->find_by_gateway_txn( 'woocommerce', $txn_key );

		$user_id = $this->resolve_user_id( $order, $matched['item'] );
		if ( $user_id <= 0 ) {
			$this->debug( 'woocommerce.order_skipped_missing_user', array( 'order_id' => $order_number ) );
			return false;
		}

		$subscription     = $this->subscription_for_order( $order, $order_number );
		$subscription_id  = $subscription ? $this->object_id( $subscription ) : '';
		$is_renewal_order = $this->is_renewal_order( $order_number );
		$is_one_time      = '' === $subscription_id && ! $is_renewal_order;

		// Processing and completed can both fire for the same one-time order. Its
		// first paid transition already established the entitlement; replaying it
		// would either extend that same purchase twice or let an older order replace
		// a newer one. WCS orders are intentionally excluded because their second
		// pass can carry a corrected next-payment date.
		if ( $is_one_time && ( $already_recorded || $this->order_has_access_marker( $order, $user_id, $level_id ) ) ) {
			$this->debug(
				'woocommerce.order_access_already_applied',
				array(
					'order_id' => $order_number,
					'user_id'  => $user_id,
					'level_id' => $level_id,
				)
			);
			return true;
		}

		$expiration_base = time();
		$current         = Subscriber::for_user( $user_id );
		if ( $is_one_time && $current && $level_id === $current->level_id() && $current->expires_at() > $expiration_base ) {
			$expiration_base = $current->expires_at();
		}
		$expires_at  = $this->expiration( $level, $subscription, $expiration_base );
		$customer_id = $this->string_value( $order, 'get_customer_id' );
		if ( '' === $customer_id ) {
			$customer_id = $this->string_value( $subscription, 'get_customer_id' );
		}

		// A lifetime Woo purchase has no expiry to write. Clear an older date so
		// Subscriber::is_active() cannot inherit stale access from a previous plan.
		if ( $level && (int) ( $level->interval_count ?? 0 ) <= 0 && ! $this->has_authoritative_expiry( $subscription ) ) {
			delete_user_meta( $user_id, Subscriber::META_EXPIRES );
		}

		// A one-time Woo purchase supersedes any previous recurring gateway. Keep
		// a tombstone only when that old subscription was Woo-managed, so delayed
		// WCS callbacks cannot adopt or mutate the newly purchased level. Stripe
		// subscription IDs are never copied into the WCS tombstone. Renewal orders
		// retain their resolved subscription and are never treated as one-time
		// purchases.
		if ( $is_one_time ) {
			$old_gateway         = strtolower( (string) get_user_meta( $user_id, Subscriber::META_PAYMENT_GATEWAY, true ) );
			$old_subscription_id = (string) get_user_meta( $user_id, Subscriber::META_SUBSCRIPTION, true );
			if ( 'woocommerce' === $old_gateway && '' !== $old_subscription_id ) {
				update_user_meta( $user_id, SubscriptionLifecycle::META_SUPERSEDED_SUBSCRIPTION, $old_subscription_id );
			}
			if ( '' !== $old_subscription_id ) {
				delete_user_meta( $user_id, Subscriber::META_SUBSCRIPTION );
			}
			$this->mark_one_time_access_source( $order, $order_number, $user_id, $level_id );
		}
		// Woo customer IDs are not Stripe customer IDs. Never persist them in the
		// shared Stripe customer meta, even when this order switches an existing
		// Stripe subscriber to WooCommerce.
		delete_user_meta( $user_id, Subscriber::META_CUSTOMER_ID );

		if ( $this->subscriptions ) {
			$this->subscriptions->activate(
				$user_id,
				$level_id,
				$expires_at,
				'' !== $subscription_id ? $subscription_id : null,
				null,
				'woocommerce'
			);
		}

		if ( $this->transactions && $order_number > 0 && ! $already_recorded ) {
			$this->transactions->record(
				array(
					'user_id'            => $user_id,
					'level_id'           => $level_id,
					'gateway'            => 'woocommerce',
					'gateway_txn_id'     => $txn_key,
					'gateway_session_id' => null,
					'amount'             => $this->line_amount( $matched['item'] ),
					'currency'           => strtoupper( $this->order_currency( $order, $level ) ),
					'status'             => 'succeeded',
					'metadata'           => array(
						'source'          => 'woocommerce',
						'order_id'        => $order_number,
						'product_id'      => $matched['product_id'],
						'variation_id'    => $matched['variation_id'],
						'subscription_id' => $subscription_id,
						'customer_id'     => $customer_id,
						'renewal'         => $is_renewal_order,
					),
				)
			);
		}

		do_action( 'ppaccess_woocommerce_order_processed', $user_id, $level_id, $order_number, $order );
		return true;
	}

	/**
	 * Revoke access granted by a paid, one-time WooCommerce order.
	 *
	 * Full refunds and paid-order cancellations are handled here. WCS parent
	 * and renewal orders are deliberately ignored because the subscription
	 * lifecycle bridge is authoritative for recurring access. A transaction and
	 * source marker guard against an old order revoking a newer purchase.
	 *
	 * @param int|object $order_id Woo order ID or an order-like object.
	 * @param string     $reason   Reversal reason (`refunded` or `canceled`).
	 * @return bool Whether access was revoked.
	 */
	public function revoke_order( int|object $order_id, string $reason = 'canceled' ): bool {
		$order = $this->resolve_order( $order_id );
		if ( ! $order ) {
			return false;
		}

		$order_number = $this->order_id( $order, $order_id );
		if ( $order_number <= 0 || $this->is_subscription_order( $order_number ) || ! $this->transactions ) {
			return false;
		}

		$txn_key     = 'order_' . $order_number;
		$transaction = $this->transactions->find_by_gateway_txn( 'woocommerce', $txn_key );
		if ( ! is_array( $transaction ) || 'succeeded' !== strtolower( (string) ( $transaction['status'] ?? '' ) ) ) {
			return false;
		}

		$user_id  = absint( $transaction['user_id'] ?? 0 );
		$level_id = absint( $transaction['level_id'] ?? 0 );
		if ( $user_id <= 0 || $level_id <= 0 ) {
			return false;
		}

		// Only revoke the Woo-managed, one-time subscriber represented by this
		// transaction. A recurring subscription or a different gateway/level is
		// owned by another lifecycle and must remain untouched.
		$current_gateway      = strtolower( (string) get_user_meta( $user_id, Subscriber::META_PAYMENT_GATEWAY, true ) );
		$current_level_id     = absint( get_user_meta( $user_id, Subscriber::META_LEVEL_ID, true ) );
		$current_subscription = (string) get_user_meta( $user_id, Subscriber::META_SUBSCRIPTION, true );
		if ( 'woocommerce' !== $current_gateway || $level_id !== $current_level_id || '' !== $current_subscription ) {
			return false;
		}

		if ( ! $this->source_marker_matches( $order, $order_number, $user_id, $level_id ) ) {
			return false;
		}

		$subscriber = Subscriber::for_user( $user_id );
		if ( ! $subscriber ) {
			return false;
		}
		if ( 'canceled' === sanitize_key( $reason ) && Subscriber::STATUS_CANCELED === $subscriber->status() && 0 === $subscriber->expires_at() ) {
			return false;
		}

		delete_user_meta( $user_id, Subscriber::META_EXPIRES );
		$subscriber->set_status( Subscriber::STATUS_CANCELED, 'woocommerce' );

		// A refund is represented in the transaction ledger. Woo cancellation
		// has no canonical transaction status in this plugin, so leave the
		// succeeded row intact while revoking access (the order remains auditable).
		if ( 'refunded' === sanitize_key( $reason ) ) {
			$transaction_id = absint( $transaction['id'] ?? 0 );
			if ( $transaction_id > 0 ) {
				$this->transactions->update_status( $transaction_id, 'refunded' );
			}
		}

		do_action( 'ppaccess_woocommerce_order_revoked', $user_id, $level_id, $order_number, sanitize_key( $reason ), $order );
		$this->debug(
			'woocommerce.order_access_revoked',
			array(
				'order_id' => $order_number,
				'user_id'  => $user_id,
				'level_id' => $level_id,
				'reason'   => sanitize_key( $reason ),
			)
		);

		return true;
	}

	/**
	 * Alias used by integrations and tests that describe the event as handling.
	 *
	 * @param int|object $order_id Woo order ID or object.
	 * @return bool Whether the order was processed.
	 */
	public function handle_order( int|object $order_id ): bool {
		return $this->process_order( $order_id );
	}

	/**
	 * Reference-compatible alias for the Woo order status callbacks.
	 *
	 * @param int|object $order_id Woo order ID or object.
	 * @return bool Whether the order was processed.
	 */
	public function process_woocommerce_order( int|object $order_id ): bool {
		return $this->process_order( $order_id );
	}

	/**
	 * Match the first mapped item in an order.
	 *
	 * The single-level subscriber model cannot represent multiple levels, so the
	 * first matching line item (in Woo's deterministic item order) wins.
	 *
	 * @param object $order Woo order-like object.
	 * @return array{item:mixed,level_id:int,product_id:int,variation_id:int}|null
	 */
	public function match_order_item( object $order ): ?array {
		$items = $this->items( $order );
		foreach ( $items as $item ) {
			$variation_id = $this->item_int( $item, 'get_variation_id', 'variation_id' );
			$product_id   = $this->item_int( $item, 'get_product_id', 'product_id' );
			$level_id     = $this->mappings->find_level( $variation_id, $product_id );
			if ( null !== $level_id ) {
				return array(
					'item'         => $item,
					'level_id'     => $level_id,
					'product_id'   => $product_id,
					'variation_id' => $variation_id,
				);
			}
		}
		return null;
	}

	/**
	 * Resolve the order recipient, creating a Woo customer for guest checkout.
	 *
	 * WCS Gifting can expose a recipient user ID on an item. If that API is not
	 * available, the normal Woo customer ID and billing email are used.
	 *
	 * @param object $order Woo order-like object.
	 * @param mixed  $item  Matched line item.
	 * @return int User ID, or 0 when no valid recipient can be resolved.
	 */
	public function resolve_user_id( object $order, mixed $item = null ): int {
		$gift_user = $this->gift_recipient_user_id( $item );
		if ( $gift_user > 0 && get_user_by( 'id', $gift_user ) ) {
			return $gift_user;
		}

		$customer_id = $this->item_int( $order, 'get_customer_id', 'customer_id' );
		if ( $customer_id > 0 && get_user_by( 'id', $customer_id ) ) {
			return $customer_id;
		}

		$email = $this->string_value( $order, 'get_billing_email' );
		if ( '' === $email ) {
			$billing = $this->value( $order, 'get_address', 'billing' );
			$email   = is_array( $billing ) ? (string) ( $billing['email'] ?? '' ) : '';
		}
		$email = sanitize_email( $email );
		if ( '' !== $email && is_email( $email ) ) {
			$user    = get_user_by( 'email', $email );
			$user_id = $user ? (int) $user->ID : $this->create_woocommerce_customer( $email );
			if ( $user_id > 0 ) {
				$this->link_order_customer( $order, $user_id );
				return $user_id;
			}
		}
		return 0;
	}

	/**
	 * Create a WordPress/WooCommerce customer for a paid guest order.
	 *
	 * @param string $email Valid billing email.
	 * @return int User ID, or zero when creation fails.
	 */
	private function create_woocommerce_customer( string $email ): int {
		if ( ! function_exists( 'wc_create_new_customer' ) ) {
			return 0;
		}
		try {
			$result = wc_create_new_customer( $email );
			if ( is_wp_error( $result ) ) {
				$this->debug(
					'woocommerce.customer_create_failed',
					array(
						'email'   => $email,
						'message' => $result->get_error_message(),
					)
				);
				return 0;
			}
			return absint( $result );
		} catch ( \Throwable $e ) {
			$this->debug(
				'woocommerce.customer_create_failed',
				array(
					'email'   => $email,
					'message' => $e->getMessage(),
				)
			);
			return 0;
		}
	}

	/**
	 * Associate an email-resolved customer with the HPOS order.
	 *
	 * @param object $order   Woo order.
	 * @param int    $user_id WordPress user ID.
	 * @return void
	 */
	private function link_order_customer( object $order, int $user_id ): void {
		if ( ! method_exists( $order, 'set_customer_id' ) ) {
			return;
		}
		try {
			$order->set_customer_id( $user_id );
			if ( method_exists( $order, 'save' ) ) {
				$order->save();
			}
		} catch ( \Throwable $e ) {
			$this->debug(
				'woocommerce.order_customer_link_failed',
				array(
					'order_id' => $this->order_id( $order, 0 ),
					'user_id'  => $user_id,
					'message'  => $e->getMessage(),
				)
			);
		}
	}

	/**
	 * Get one-time or authoritative subscription expiry.
	 *
	 * @param object|null $level        Paywall level object.
	 * @param object|null $subscription WCS subscription object.
	 * @param int         $base          Base timestamp.
	 * @return int|null Expiry timestamp; null means lifetime.
	 */
	public function expiration( ?object $level, ?object $subscription, int $base ): ?int {
		if ( $subscription ) {
			foreach ( array( 'next_payment', 'end' ) as $date_key ) {
				$timestamp = $this->object_time( $subscription, $date_key );
				if ( $timestamp > 0 ) {
					return $timestamp;
				}
			}
		}
		if ( ! $level ) {
			return null;
		}
		$count = (int) ( $level->interval_count ?? 0 );
		if ( $count <= 0 ) {
			return null;
		}
		$unit    = array(
			'day'   => 'day',
			'week'  => 'week',
			'month' => 'month',
			'year'  => 'year',
		)[ sanitize_key( (string) ( $level->interval ?? 'month' ) ) ] ?? 'month';
		$expires = strtotime( '+' . $count . ' ' . $unit, $base );
		return false === $expires ? null : $expires;
	}

	/**
	 * Resolve a subscription attached to an order when WCS is installed.
	 *
	 * @param object $order     Woo order.
	 * @param int    $order_id  Order ID.
	 * @return object|null Subscription object.
	 */
	private function subscription_for_order( object $order, int $order_id ): ?object {
		if ( $order_id > 0 && function_exists( 'wcs_order_contains_renewal' ) && wcs_order_contains_renewal( $order_id ) && function_exists( 'wcs_get_subscriptions_for_renewal_order' ) ) {
			$subscriptions = wcs_get_subscriptions_for_renewal_order( $order_id );
			if ( is_array( $subscriptions ) ) {
				foreach ( $subscriptions as $subscription ) {
					if ( is_object( $subscription ) ) {
						return $subscription;
					}
				}
			}
		}
		if ( $order_id > 0 && function_exists( 'wcs_order_contains_subscription' ) && wcs_order_contains_subscription( $order_id ) && function_exists( 'wcs_get_subscriptions_for_order' ) ) {
			$subscriptions = wcs_get_subscriptions_for_order( $order_id );
			if ( is_array( $subscriptions ) ) {
				foreach ( $subscriptions as $subscription ) {
					if ( is_object( $subscription ) ) {
						return $subscription;
					}
				}
			}
		}
		return null;
	}

	/**
	 * Whether WooCommerce Subscriptions owns this order.
	 *
	 * @param int $order_id Woo order ID.
	 * @return bool
	 */
	private function is_subscription_order( int $order_id ): bool {
		if ( $order_id <= 0 ) {
			return false;
		}
		foreach ( array( 'wcs_order_contains_renewal', 'wcs_order_contains_subscription' ) as $detector ) {
			if ( ! function_exists( $detector ) ) {
				continue;
			}
			try {
				if ( (bool) $detector( $order_id ) ) {
					return true;
				}
			} catch ( \Throwable $e ) {
				// Optional WCS APIs can reject an order object during teardown.
				continue;
			}
		}
		return false;
	}

	/**
	 * Whether an order is a WCS renewal order.
	 *
	 * @param int $order_id Woo order ID.
	 * @return bool
	 */
	private function is_renewal_order( int $order_id ): bool {
		if ( $order_id <= 0 || ! function_exists( 'wcs_order_contains_renewal' ) ) {
			return false;
		}
		try {
			return (bool) wcs_order_contains_renewal( $order_id );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Get line items from a Woo order.
	 *
	 * @param object $order Woo order.
	 * @return array<int,mixed> Line items.
	 */
	private function items( object $order ): array {
		$items = $this->value( $order, 'get_items' );
		return is_array( $items ) ? $items : ( $items instanceof \Traversable ? iterator_to_array( $items ) : array() );
	}

	/**
	 * Resolve an order ID through Woo's CRUD API.
	 *
	 * @param int|object $order_id ID or order object.
	 * @return object|null Woo order.
	 */
	private function resolve_order( int|object $order_id ): ?object {
		if ( is_object( $order_id ) ) {
			return $order_id;
		}
		if ( $order_id <= 0 || ! function_exists( 'wc_get_order' ) ) {
			return null;
		}
		$order = wc_get_order( $order_id );
		return is_object( $order ) ? $order : null;
	}

	/**
	 * Get an order ID.
	 *
	 * @param object     $order    Woo order.
	 * @param int|object $fallback Fallback callback value.
	 * @return int Order ID.
	 */
	private function order_id( object $order, int|object $fallback ): int {
		$id = $this->item_int( $order, 'get_id', 'id' );
		return $id > 0 ? $id : ( is_int( $fallback ) ? $fallback : 0 );
	}

	/**
	 * Get a subscription object ID.
	 *
	 * @param object|null $value_object Subscription object.
	 * @return string Subscription ID.
	 */
	private function object_id( ?object $value_object ): string {
		if ( ! $value_object ) {
			return '';
		}
		$id = $this->item_int( $value_object, 'get_id', 'id' );
		return $id > 0 ? (string) $id : $this->string_value( $value_object, 'get_order_number' );
	}

	/**
	 * Resolve the order currency.
	 *
	 * @param object      $order Woo order.
	 * @param object|null $level Paywall level.
	 * @return string Currency code.
	 */
	private function order_currency( object $order, ?object $level ): string {
		$currency = $this->string_value( $order, 'get_currency' );
		return '' !== $currency ? $currency : (string) ( $level->currency ?? 'USD' );
	}

	/**
	 * Resolve the matched line amount.
	 *
	 * @param mixed $item Woo order item.
	 * @return float Amount.
	 */
	private function line_amount( mixed $item ): float {
		$total = $this->value( $item, 'get_total' );
		if ( null === $total || '' === $total ) {
			$total = is_array( $item ) ? ( $item['total'] ?? $item['subtotal'] ?? 0 ) : 0;
		}
		return (float) $total;
	}

	/**
	 * Resolve an optional WCS Gifting recipient.
	 *
	 * @param mixed $item Woo order item.
	 * @return int Existing WP user ID.
	 */
	private function gift_recipient_user_id( mixed $item ): int {
		if ( ! $item || ! class_exists( 'WCS_Gifting' ) || ! is_callable( array( 'WCS_Gifting', 'get_order_item_recipient_user_id' ) ) ) {
			return 0;
		}
		try {
			$id = WCS_Gifting::get_order_item_recipient_user_id( $item );
			return absint( $id );
		} catch ( \Throwable $e ) {
			// The optional gifting API is not required for normal orders.
			return 0;
		}
	}

	/**
	 * Read an integer field from an object or array item.
	 *
	 * @param mixed  $item      Source item.
	 * @param string $method    Getter method.
	 * @param string $array_key Fallback array key.
	 * @return int Integer value.
	 */
	private function item_int( mixed $item, string $method, string $array_key ): int {
		$value = $this->value( $item, $method );
		if ( null === $value && is_array( $item ) ) {
			$value = $item[ $array_key ] ?? 0;
		}
		return absint( $value );
	}

	/**
	 * Read a scalar string field.
	 *
	 * @param mixed  $value_object Source object.
	 * @param string $method        Getter method.
	 * @return string String value.
	 */
	private function string_value( mixed $value_object, string $method ): string {
		$value = $this->value( $value_object, $method );
		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}

	/**
	 * Invoke a getter safely.
	 *
	 * @param mixed  $value_object Source object or array.
	 * @param string $method        Getter method or array key.
	 * @param mixed  ...$args       Getter arguments.
	 * @return mixed Getter result.
	 */
	private function value( mixed $value_object, string $method, mixed ...$args ): mixed {
		if ( is_object( $value_object ) && method_exists( $value_object, $method ) ) {
			try {
				return $value_object->{$method}( ...$args );
			} catch ( \Throwable $e ) {
				return null;
			}
		}
		if ( is_array( $value_object ) && empty( $args ) ) {
			return $value_object[ $method ] ?? null;
		}
		return null;
	}

	/**
	 * Resolve a WCS date field to a timestamp.
	 *
	 * @param object $value_object Subscription object.
	 * @param string $key          Date field.
	 * @return int Timestamp or zero.
	 */
	private function object_time( object $value_object, string $key ): int {
		if ( method_exists( $value_object, 'get_time' ) ) {
			try {
				return absint( $value_object->get_time( $key ) );
			} catch ( \Throwable $e ) {
				// Fall through to date getter.
				unset( $e );
			}
		}
		if ( method_exists( $value_object, 'get_date' ) ) {
			try {
				$date = $value_object->get_date( $key );
				return is_object( $date ) && method_exists( $date, 'getTimestamp' ) ? (int) $date->getTimestamp() : ( is_string( $date ) ? absint( strtotime( $date ) ) : 0 );
			} catch ( \Throwable $e ) {
				return 0;
			}
		}
		return 0;
	}

	/**
	 * Whether WCS supplied a usable authoritative expiry.
	 *
	 * @param object|null $subscription Subscription object.
	 * @return bool
	 */
	private function has_authoritative_expiry( ?object $subscription ): bool {
		if ( ! $subscription ) {
			return false;
		}
		foreach ( array( 'next_payment', 'end' ) as $date_key ) {
			if ( $this->object_time( $subscription, $date_key ) > 0 ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Store a source marker for a one-time purchase.
	 *
	 * User meta provides a fallback for older/custom order objects; order meta
	 * keeps the marker HPOS-safe and scoped to the originating order.
	 *
	 * @param object $order       Woo order.
	 * @param int    $order_id    Order ID.
	 * @param int    $user_id     Granted user ID.
	 * @param int    $level_id    Granted level ID.
	 * @return void
	 */
	private function mark_one_time_access_source( object $order, int $order_id, int $user_id, int $level_id ): void {
		if ( $order_id <= 0 ) {
			return;
		}
		update_user_meta( $user_id, self::META_ACCESS_ORDER_ID, $order_id );
		update_user_meta( $user_id, self::META_ACCESS_LEVEL_ID, $level_id );

		if ( method_exists( $order, 'update_meta_data' ) ) {
			try {
				$order->update_meta_data( self::ORDER_META_ACCESS_USER_ID, $user_id );
				$order->update_meta_data( self::ORDER_META_ACCESS_LEVEL_ID, $level_id );
				if ( method_exists( $order, 'save' ) ) {
					$order->save();
				}
			} catch ( \Throwable $e ) {
				// Access is already marked in user meta; order metadata is an
				// additional guard and must not block a successful purchase.
				unset( $e );
			}
		}
	}

	/**
	 * Whether this order already persisted its one-time access ownership marker.
	 *
	 * @param object $order    Woo order.
	 * @param int    $user_id  Granted user ID.
	 * @param int    $level_id Granted level ID.
	 * @return bool
	 */
	private function order_has_access_marker( object $order, int $user_id, int $level_id ): bool {
		return $user_id === $this->order_meta_int( $order, self::ORDER_META_ACCESS_USER_ID )
			&& $level_id === $this->order_meta_int( $order, self::ORDER_META_ACCESS_LEVEL_ID );
	}

	/**
	 * Verify the originating order marker, with a conservative legacy fallback.
	 *
	 * @param object $order       Woo order.
	 * @param int    $order_id    Order ID.
	 * @param int    $user_id     Transaction user ID.
	 * @param int    $level_id    Transaction level ID.
	 * @return bool
	 */
	private function source_marker_matches( object $order, int $order_id, int $user_id, int $level_id ): bool {
		$user_marker  = absint( get_user_meta( $user_id, self::META_ACCESS_ORDER_ID, true ) );
		$level_marker = absint( get_user_meta( $user_id, self::META_ACCESS_LEVEL_ID, true ) );
		$order_user   = $this->order_meta_int( $order, self::ORDER_META_ACCESS_USER_ID );
		$order_level  = $this->order_meta_int( $order, self::ORDER_META_ACCESS_LEVEL_ID );

		if ( $order_user > 0 || $order_level > 0 ) {
			if ( $order_user !== $user_id || $order_level !== $level_id ) {
				return false;
			}
		}

		// Any marker that exists must identify this exact order/user/level. This
		// prevents a stale same-level order from revoking a newer purchase.
		if ( $user_marker > 0 || $level_marker > 0 ) {
			return $user_marker === $order_id && $level_marker === $level_id;
		}
		if ( $order_user > 0 || $order_level > 0 ) {
			return true;
		}

		// Legacy transactions predate source markers. The gateway/level/subscription
		// checks in revoke_order make this fallback safe for recurring and cross-
		// gateway access; a subsequent processed order writes a marker.
		return true;
	}

	/**
	 * Read integer order metadata through Woo's CRUD API.
	 *
	 * @param object $order Woo order.
	 * @param string $key   Meta key.
	 * @return int
	 */
	private function order_meta_int( object $order, string $key ): int {
		if ( ! method_exists( $order, 'get_meta' ) ) {
			return 0;
		}
		try {
			return absint( $order->get_meta( $key, true ) );
		} catch ( \Throwable $e ) {
			return 0;
		}
	}

	/**
	 * Write a debug event when the logger is available.
	 *
	 * @param string              $event   Event name.
	 * @param array<string,mixed> $context Event context.
	 * @return void
	 */
	private function debug( string $event, array $context ): void {
		if ( $this->logger ) {
			$this->logger->debug( $event, $context );
		}
	}
}
