<?php
/**
 * WooCommerce Subscriptions lifecycle bridge.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Integrations\WooCommerce;

use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Subscriptions\SubscriptionService;
use PaywallProjectAccess\Support\Logger;

/**
 * Handles WCS callbacks without allowing stale subscriptions to mutate access.
 */
final class SubscriptionLifecycle {

	/** User meta used to ignore a superseded Woo subscription after a one-time purchase. */
	public const META_SUPERSEDED_SUBSCRIPTION = '_ppaccess_woocommerce_superseded_subscription_id';

	/**
	 * Constructor.
	 *
	 * @param MappingRepository   $mappings      Mapping repository.
	 * @param LevelRepository     $levels        Level repository.
	 * @param SubscriptionService $subscriptions Subscription service.
	 * @param Logger|null         $logger        Optional logger.
	 */
	public function __construct(
		private readonly MappingRepository $mappings,
		private readonly LevelRepository $levels,
		private readonly SubscriptionService $subscriptions,
		private readonly ?Logger $logger = null
	) {}

	/**
	 * Renewal payment complete.
	 *
	 * @param mixed $subscription WCS subscription.
	 * @param mixed $last_order   Renewal order.
	 * @return void
	 */
	public function renewal_complete( mixed $subscription, mixed $last_order = null ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WCS supplies the order for extension hooks.
		$this->update_subscription( $subscription, Subscriber::STATUS_ACTIVE, true );
	}

	/**
	 * Reference-compatible alias for a successful renewal callback.
	 *
	 * @param mixed $subscription WCS subscription.
	 * @param mixed $last_order   Renewal order.
	 * @return void
	 */
	public function process_renewal_payment_complete( mixed $subscription, mixed $last_order = null ): void {
		$this->renewal_complete( $subscription, $last_order );
	}

	/**
	 * Renewal payment failed.
	 *
	 * @param mixed $subscription WCS subscription.
	 * @return void
	 */
	public function renewal_failed( mixed $subscription ): void {
		$this->update_subscription( $subscription, Subscriber::STATUS_PAST_DUE, false );
	}

	/**
	 * Reference-compatible alias for a failed renewal callback.
	 *
	 * @param mixed $subscription WCS subscription.
	 * @return void
	 */
	public function process_renewal_payment_failed( mixed $subscription ): void {
		$this->renewal_failed( $subscription );
	}

	/**
	 * Renewal payment put on hold.
	 *
	 * @param mixed $subscription WCS subscription.
	 * @return void
	 */
	public function renewal_on_hold( mixed $subscription ): void {
		$this->update_subscription( $subscription, Subscriber::STATUS_PAST_DUE, false );
	}

	/**
	 * Subscription became active (including reactivation).
	 *
	 * @param mixed $subscription WCS subscription.
	 * @return void
	 */
	public function status_active( mixed $subscription ): void {
		$this->update_subscription( $subscription, Subscriber::STATUS_ACTIVE, true );
	}

	/**
	 * Subscription is pending cancellation at period end.
	 *
	 * @param mixed $subscription WCS subscription.
	 * @return void
	 */
	public function status_pending_cancel( mixed $subscription ): void {
		$this->update_subscription( $subscription, Subscriber::STATUS_PENDING_CANCEL, false, 'end' );
	}

	/**
	 * Subscription was cancelled immediately or at its prepaid end.
	 *
	 * @param mixed $subscription WCS subscription.
	 * @return void
	 */
	public function status_cancelled( mixed $subscription ): void {
		$this->terminal( $subscription, Subscriber::STATUS_CANCELED );
	}

	/**
	 * Reference-compatible alias for a terminal cancellation callback.
	 *
	 * @param mixed $subscription WCS subscription.
	 * @return void
	 */
	public function process_subscription_status_cancelled( mixed $subscription ): void {
		$this->status_cancelled( $subscription );
	}

	/**
	 * Subscription reached its expiry.
	 *
	 * @param mixed $subscription WCS subscription.
	 * @return void
	 */
	public function status_expired( mixed $subscription ): void {
		$this->terminal( $subscription, Subscriber::STATUS_EXPIRED );
	}

	/**
	 * Alias for WCS's status updated hook; only known states are acted on.
	 *
	 * @param mixed $subscription WCS subscription.
	 * @param mixed $new_status   New WCS status.
	 * @return void
	 */
	public function status_updated( mixed $subscription, mixed $new_status = '' ): void {
		$status = is_string( $new_status ) ? sanitize_key( $new_status ) : '';
		switch ( $status ) {
			case 'active':
				$this->status_active( $subscription );
				break;
			case 'on-hold':
			case 'failed':
				$this->update_subscription( $subscription, Subscriber::STATUS_PAST_DUE, false );
				break;
			case 'pending-cancel':
				$this->status_pending_cancel( $subscription );
				break;
			case 'cancelled':
				$this->status_cancelled( $subscription );
				break;
			case 'expired':
				$this->status_expired( $subscription );
				break;
			default:
				break;
		}
	}

	/**
	 * Return the subscriber's current Woo subscription ID.
	 *
	 * @param int $user_id WP user ID.
	 * @return string
	 */
	public function current_subscription_id( int $user_id ): string {
		return (string) get_user_meta( $user_id, Subscriber::META_SUBSCRIPTION, true );
	}

	/**
	 * Update a non-terminal WCS state.
	 *
	 * @param mixed       $subscription WCS subscription object.
	 * @param string      $status       PP subscriber status.
	 * @param bool        $refresh_expiry Whether to refresh from next payment/end.
	 * @param string|null $date_key     Preferred authoritative date key.
	 * @return void
	 */
	private function update_subscription( mixed $subscription, string $status, bool $refresh_expiry, ?string $date_key = null ): void {
		$context = $this->context( $subscription );
		if ( null === $context ) {
			return;
		}
		[ $user_id, $subscription_id, $subscriber, $adopt_level_id ] = $context;
		if ( $adopt_level_id <= 0 && ! $this->is_current( $subscriber, $subscription_id ) ) {
			return;
		}
		if ( $adopt_level_id > 0 ) {
			update_user_meta( $user_id, Subscriber::META_LEVEL_ID, $adopt_level_id );
			update_user_meta( $user_id, Subscriber::META_PAYMENT_GATEWAY, 'woocommerce' );
			delete_user_meta( $user_id, Subscriber::META_CUSTOMER_ID );
			delete_user_meta( $user_id, self::META_SUPERSEDED_SUBSCRIPTION );
		}
		if ( $adopt_level_id > 0 || '' === $subscriber->subscription_id() ) {
			update_user_meta( $user_id, Subscriber::META_SUBSCRIPTION, $subscription_id );
		}

		if ( $refresh_expiry || 'end' === $date_key ) {
			$expires = $this->subscription_time( $subscription, $date_key ?? 'next_payment' );
			if ( $expires <= 0 && null !== $date_key ) {
				$expires = $this->subscription_time( $subscription, 'next_payment' );
			}
			if ( $expires > 0 ) {
				update_user_meta( $user_id, Subscriber::META_EXPIRES, $expires );
			}
		}
		update_user_meta( $user_id, Subscriber::META_PAYMENT_GATEWAY, 'woocommerce' );
		$subscriber->set_status( $status, 'woocommerce' );
		do_action( 'ppaccess_woocommerce_subscription_status_updated', $user_id, $status, $subscription_id );
	}

	/**
	 * End access for a terminal subscription state.
	 *
	 * @param mixed  $subscription WCS subscription.
	 * @param string $status       PP terminal status.
	 * @return void
	 */
	private function terminal( mixed $subscription, string $status ): void {
		$context = $this->context( $subscription );
		if ( null === $context ) {
			return;
		}
		[ $user_id, $subscription_id, $subscriber, $adopt_level_id ] = $context;
		if ( $adopt_level_id > 0 ) {
			update_user_meta( $user_id, Subscriber::META_LEVEL_ID, $adopt_level_id );
			update_user_meta( $user_id, Subscriber::META_PAYMENT_GATEWAY, 'woocommerce' );
			delete_user_meta( $user_id, Subscriber::META_CUSTOMER_ID );
			delete_user_meta( $user_id, self::META_SUPERSEDED_SUBSCRIPTION );
		} elseif ( ! $this->is_current( $subscriber, $subscription_id ) ) {
			return;
		}
		if ( $adopt_level_id > 0 || '' === $subscriber->subscription_id() ) {
			update_user_meta( $user_id, Subscriber::META_SUBSCRIPTION, $subscription_id );
		}
		// A terminal callback must end access. Do not leave a stale future date
		// that Subscriber::is_active() would treat as a grace period.
		delete_user_meta( $user_id, Subscriber::META_EXPIRES );
		$subscriber->set_status( $status, 'woocommerce' );
		do_action( 'ppaccess_woocommerce_subscription_status_updated', $user_id, $status, $subscription_id );
	}

	/**
	 * Resolve subscription context and an existing WP user.
	 *
	 * @param mixed $subscription WCS subscription object.
	 * @return array{0:int,1:string,2:Subscriber,3:int}|null
	 */
	private function context( mixed $subscription ): ?array {
		if ( ! is_object( $subscription ) ) {
			return null;
		}
		$subscription_id = $this->object_string( $subscription, 'get_id' );
		if ( '' === $subscription_id ) {
			return null;
		}
		$customer_id = $this->object_string( $subscription, 'get_customer_id' );
		$user        = '' !== $customer_id ? get_user_by( 'id', (int) $customer_id ) : false;
		if ( ! $user ) {
			$email = $this->object_string( $subscription, 'get_billing_email' );
			$user  = '' !== $email ? get_user_by( 'email', sanitize_email( $email ) ) : false;
		}
		if ( ! $user ) {
			return null;
		}
		$subscriber = Subscriber::for_user( (int) $user->ID );
		if ( ! $subscriber ) {
			return null;
		}
		$current_id = $subscriber->subscription_id();
		if ( '' !== $current_id ) {
			// A Stripe-managed subscriber is not a Woo subscriber just because a
			// numeric subscription ID happens to match a WCS callback.
			if ( 'stripe' === strtolower( $subscriber->gateway() ) ) {
				return null;
			}
			return array( (int) $user->ID, $subscription_id, $subscriber, 0 );
		}
		$superseded_id = (string) get_user_meta( (int) $user->ID, self::META_SUPERSEDED_SUBSCRIPTION, true );
		if ( '' !== $superseded_id && hash_equals( $superseded_id, $subscription_id ) ) {
			return null;
		}
		$level_id = $this->mapped_level_for_subscription( $subscription );
		if ( $level_id <= 0 ) {
			return null;
		}
		return array( (int) $user->ID, $subscription_id, $subscriber, $level_id );
	}

	/**
	 * Check the callback belongs to the current subscription.
	 *
	 * @param Subscriber $subscriber      Subscriber record.
	 * @param string     $subscription_id Callback subscription ID.
	 * @return bool
	 */
	private function is_current( Subscriber $subscriber, string $subscription_id ): bool {
		$current = $subscriber->subscription_id();
		// A subscriber without a stored subscription ID can be adopted by the
		// first WCS callback. Once one exists, older subscriptions are ignored.
		return '' !== $current && '' !== $subscription_id && hash_equals( $current, $subscription_id );
	}

	/**
	 * Find a valid Paywall level mapped to one of the subscription's items.
	 *
	 * @param object $subscription WCS subscription.
	 * @return int Level ID, or zero when no mapped item is present.
	 */
	private function mapped_level_for_subscription( object $subscription ): int {
		$items = method_exists( $subscription, 'get_items' ) ? $subscription->get_items() : array();
		if ( $items instanceof \Traversable ) {
			$items = iterator_to_array( $items );
		}
		if ( ! is_array( $items ) ) {
			return 0;
		}
		foreach ( $items as $item ) {
			$variation_id = $this->item_int( $item, 'get_variation_id', 'variation_id' );
			$product_id   = $this->item_int( $item, 'get_product_id', 'product_id' );
			$level_id     = $this->mappings->find_level( $variation_id, $product_id );
			if ( null === $level_id ) {
				continue;
			}
			$level = $this->levels->find( $level_id );
			return $level && 'active' === (string) ( $level->status ?? '' ) ? $level_id : 0;
		}
		return 0;
	}

	/**
	 * Read an integer item getter or array key.
	 *
	 * @param mixed  $item      Subscription item.
	 * @param string $method    Getter method.
	 * @param string $array_key Array key fallback.
	 * @return int
	 */
	private function item_int( mixed $item, string $method, string $array_key ): int {
		$value = null;
		if ( is_object( $item ) && method_exists( $item, $method ) ) {
			try {
				$value = $item->{$method}();
			} catch ( \Throwable $e ) {
				$value = null;
			}
		} elseif ( is_array( $item ) ) {
			$value = $item[ $array_key ] ?? 0;
		}
		return absint( $value );
	}

	/**
	 * Resolve an authoritative WCS date to a timestamp.
	 *
	 * @param object $subscription WCS subscription.
	 * @param string $key          Date field.
	 * @return int Timestamp or zero.
	 */
	private function subscription_time( object $subscription, string $key ): int {
		if ( method_exists( $subscription, 'get_time' ) ) {
			try {
				$time = absint( $subscription->get_time( $key ) );
				if ( $time > 0 ) {
					return $time;
				}
			} catch ( \Throwable $e ) {
				// Continue to get_date fallback when WCS rejects a field.
				unset( $e );
			}
		}
		if ( method_exists( $subscription, 'get_date' ) ) {
			try {
				$date = $subscription->get_date( $key );
				if ( is_object( $date ) && method_exists( $date, 'getTimestamp' ) ) {
					return (int) $date->getTimestamp();
				}
				return is_string( $date ) ? absint( strtotime( $date ) ) : 0;
			} catch ( \Throwable $e ) {
				return 0;
			}
		}
		return 0;
	}

	/**
	 * Read a scalar subscription getter safely.
	 *
	 * @param object $value_object WCS subscription.
	 * @param string $method        Getter method.
	 * @return string Getter value.
	 */
	private function object_string( object $value_object, string $method ): string {
		if ( ! method_exists( $value_object, $method ) ) {
			return '';
		}
		try {
			$value = $value_object->{$method}();
			return is_scalar( $value ) ? trim( (string) $value ) : '';
		} catch ( \Throwable $e ) {
			return '';
		}
	}
}
