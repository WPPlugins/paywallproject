<?php
/**
 * SubscriptionService — orchestrates subscribe/cancel/resume/level-change.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Subscriptions;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are escaped at REST/admin output boundaries.

use PaywallProjectAccess\Domain\Level;
use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Gateways\Stripe\StripeGateway;
use PaywallProjectAccess\Support\OperationException;
use RuntimeException;

/**
 * Service for managing subscriptions.
 *
 * @package PaywallProjectAccess
 */
final class SubscriptionService {

	/**
	 * Constructor.
	 *
	 * @param LevelRepository       $levels       Level repository.
	 * @param StripeGateway         $stripe       Stripe gateway.
	 * @param TransactionRepository $transactions Transaction repository.
	 * @param CouponRepository      $coupons      Coupon repository.
	 */
	public function __construct(
		private readonly LevelRepository $levels,
		private readonly StripeGateway $stripe,
		private readonly TransactionRepository $transactions,
		private readonly CouponRepository $coupons
	) {}

	/**
	 * Get the level repository.
	 *
	 * @return LevelRepository Level repository.
	 */
	public function levels(): LevelRepository {
		return $this->levels;
	}

	/**
	 * Start a checkout session.
	 *
	 * @param int   $user_id User ID.
	 * @param int   $level_id Level ID.
	 * @param array $args Additional arguments.
	 * @return array Checkout session data.
	 * @throws OperationException When checkout is blocked for an external subscriber.
	 */
	public function start_checkout( int $user_id, int $level_id, array $args = array() ): array {
		$subscriber = $user_id > 0 ? Subscriber::for_user( $user_id ) : null;
		if ( $subscriber && $this->is_external_subscription( $subscriber ) ) {
			throw new OperationException(
				'ppaccess_external_subscription',
				__( 'This subscription is managed by WooCommerce. Manage it from your WooCommerce account.', 'paywallproject' ),
				409
			);
		}
		$level = $this->levels->find( $level_id );
		if ( ! $level ) {
			return array( 'error' => 'Level not found' );
		}
		try {
			$coupon = $args['coupon'] ?? null;
			if ( ! is_array( $coupon ) && ! empty( $args['coupon_code'] ) ) {
				$coupon = $this->validate_coupon_for_level( (string) $args['coupon_code'], $level );
			}
			if ( is_array( $coupon ) ) {
				$args['coupon_id']        = (int) $coupon['id'];
				$args['coupon_code']      = (string) $coupon['code'];
				$args['stripe_coupon_id'] = $this->stripe_coupon_id_for( $coupon, $level );
			}
		} catch ( RuntimeException $e ) {
			return array( 'error' => array( 'message' => $e->getMessage() ) );
		}
		$session = $this->stripe->create_checkout_session( $user_id, $level, $args );
		if ( $user_id > 0 && $this->customer_is_missing( $session ) ) {
			// Hosted Checkout reads the stored customer directly inside the gateway,
			// so it needs the same deleted-customer recovery as inline checkout.
			// Retry once after clearing both Stripe objects; the gateway then builds
			// the session with customer_email and Stripe creates a fresh customer.
			delete_user_meta( $user_id, Subscriber::META_CUSTOMER_ID );
			delete_user_meta( $user_id, Subscriber::META_SUBSCRIPTION );
			$session = $this->stripe->create_checkout_session( $user_id, $level, $args );
		}
		return $session;
	}

	/**
	 * Whether a Stripe response identifies the customer itself as missing.
	 *
	 * @param array<string,mixed> $response Stripe API response.
	 * @return bool
	 */
	private function customer_is_missing( array $response ): bool {
		$error = $response['error'] ?? null;
		if ( ! is_array( $error ) || 'resource_missing' !== (string) ( $error['code'] ?? '' ) ) {
			return false;
		}
		$param   = (string) ( $error['param'] ?? '' );
		$message = strtolower( (string) ( $error['message'] ?? '' ) );
		return 'customer' === $param
			|| false !== strpos( $message, 'no such customer' )
			|| ( false !== strpos( $message, 'customer' ) && false !== strpos( $message, 'deleted' ) );
	}

	/**
	 * Activate a subscription.
	 *
	 * @param int         $user_id User ID.
	 * @param int         $level_id Level ID.
	 * @param int|null    $expires_at Expiration timestamp.
	 * @param string|null $subscription_id Subscription ID.
	 * @param string|null $customer_id Customer ID.
	 * @param string      $gateway Gateway/source name.
	 * @return void
	 */
	public function activate( int $user_id, int $level_id, ?int $expires_at, ?string $subscription_id, ?string $customer_id, string $gateway = 'stripe' ): void {
		$normalized_gateway = '' !== $gateway ? sanitize_key( $gateway ) : 'stripe';
		update_user_meta( $user_id, Subscriber::META_LEVEL_ID, $level_id );
		if ( null !== $subscription_id ) {
			update_user_meta( $user_id, Subscriber::META_SUBSCRIPTION, $subscription_id );
		}
		if ( 'woocommerce' === $normalized_gateway ) {
			// Woo customer IDs belong to WooCommerce and must never be reused as
			// Stripe customer IDs by profile or checkout code.
			delete_user_meta( $user_id, Subscriber::META_CUSTOMER_ID );
		} elseif ( null !== $customer_id ) {
			update_user_meta( $user_id, Subscriber::META_CUSTOMER_ID, $customer_id );
		}
		if ( null !== $expires_at ) {
			update_user_meta( $user_id, Subscriber::META_EXPIRES, $expires_at );
		}
		update_user_meta( $user_id, Subscriber::META_PAYMENT_GATEWAY, $normalized_gateway );

		$subscriber = Subscriber::for_user( $user_id );
		if ( $subscriber ) {
			$subscriber->set_status( Subscriber::STATUS_ACTIVE, 'gateway' );
		}
	}

	/**
	 * Mark subscription as past due.
	 *
	 * @param int $user_id User ID.
	 * @return void
	 */
	public function mark_past_due( int $user_id ): void {
		$subscriber = Subscriber::for_user( $user_id );
		if ( ! $subscriber ) {
			return;
		}
		// Canceled is terminal. Stripe delivers webhooks out of order, so a
		// late invoice.payment_failed can arrive after subscription.deleted —
		// don't let it revert an already-canceled subscriber back to past_due.
		if ( Subscriber::STATUS_CANCELED === $subscriber->status() ) {
			return;
		}
		$subscriber->set_status( Subscriber::STATUS_PAST_DUE, 'gateway' );
	}

	/**
	 * Cancel a subscription.
	 *
	 * @param int  $user_id User ID.
	 * @param bool $at_period_end Cancel at period end.
	 * @return string New status.
	 * @throws RuntimeException If subscription not found.
	 */
	public function cancel( int $user_id, bool $at_period_end = true ): string {
		$subscriber = Subscriber::for_user( $user_id );
		if ( ! $subscriber ) {
			throw new RuntimeException( 'Subscription not found.' );
		}
		if ( $this->is_external_subscription( $subscriber ) ) {
			throw new RuntimeException( 'This subscription is managed by WooCommerce. Manage it from your WooCommerce account.' );
		}
		$subscription_id = $subscriber->subscription_id();
		if ( '' !== $subscription_id ) {
			$response = $this->stripe->cancel_subscription( $subscription_id, $at_period_end );
			$this->assert_stripe_success( $response, 'Could not cancel subscription.' );
		}
		$status = $at_period_end ? Subscriber::STATUS_PENDING_CANCEL : Subscriber::STATUS_CANCELED;
		$subscriber->set_status( $status, 'self_service' );
		// Clear the subscription ID and expiry on immediate cancel so the
		// account is treated as non-recurring and has no stale access date.
		if ( ! $at_period_end ) {
			delete_user_meta( $user_id, Subscriber::META_SUBSCRIPTION );
			delete_user_meta( $user_id, Subscriber::META_EXPIRES );
		}

		return $status;
	}

	/**
	 * Resume a subscription.
	 *
	 * @param int $user_id User ID.
	 * @return string New status.
	 * @throws RuntimeException If subscription not found.
	 */
	public function resume( int $user_id ): string {
		$subscriber = Subscriber::for_user( $user_id );
		if ( ! $subscriber ) {
			throw new RuntimeException( 'Subscription not found.' );
		}
		if ( $this->is_external_subscription( $subscriber ) ) {
			throw new RuntimeException( 'This subscription is managed by WooCommerce. Manage it from your WooCommerce account.' );
		}

		$subscription_id = $subscriber->subscription_id();

		// Non-recurring plan: extend the expiry by the level's interval and reactivate.
		if ( '' === $subscription_id ) {
			$level_id = $subscriber->level_id();
			$level    = $level_id ? $this->levels->find( $level_id ) : null;
			if ( $level && ! $level->recurring && (int) $level->interval_count > 0 ) {
				$map        = array(
					'day'   => 'day',
					'week'  => 'week',
					'month' => 'month',
					'year'  => 'year',
				);
				$unit       = $map[ $level->interval ] ?? 'month';
				$expires_at = $subscriber->expires_at();
				$base       = max( $expires_at ? $expires_at : time(), time() );
				$new_expiry = strtotime( '+' . max( 1, (int) $level->interval_count ) . ' ' . $unit, $base );
				if ( $new_expiry ) {
					update_user_meta( $user_id, Subscriber::META_EXPIRES, $new_expiry );
				}
			}
			$subscriber->set_status( Subscriber::STATUS_ACTIVE, 'self_service' );
			return Subscriber::STATUS_ACTIVE;
		}

		// Recurring plan: un-cancel in Stripe.
		$response = $this->stripe->resume_subscription( $subscription_id );
		$this->assert_stripe_success( $response, 'Could not resume subscription.' );
		$subscriber->set_status( Subscriber::STATUS_ACTIVE, 'self_service' );

		return Subscriber::STATUS_ACTIVE;
	}

	/**
	 * Get billing portal URL.
	 *
	 * @param int    $user_id User ID.
	 * @param string $return_url Return URL.
	 * @return string Portal URL.
	 * @throws RuntimeException If subscription or customer not found.
	 */
	public function billing_portal_url( int $user_id, string $return_url ): string {
		$subscriber = Subscriber::for_user( $user_id );
		if ( ! $subscriber ) {
			throw new RuntimeException( 'Subscription not found.' );
		}
		if ( $this->is_external_subscription( $subscriber ) ) {
			throw new RuntimeException( 'This subscription is managed by WooCommerce. Manage it from your WooCommerce account.' );
		}

		$customer_id = $subscriber->customer_id();
		if ( '' === $customer_id ) {
			throw new RuntimeException( 'Stripe customer not found for this account.' );
		}

		$response = $this->stripe->create_billing_portal_session_data( $customer_id, $return_url );
		$this->assert_stripe_success( $response, 'Could not create billing portal session.' );

		$url = (string) ( $response['url'] ?? '' );
		if ( '' === $url ) {
			throw new RuntimeException( 'Stripe did not return a billing portal URL.' );
		}

		return $url;
	}

	/**
	 * Change subscription level.
	 *
	 * @param int $user_id User ID.
	 * @param int $new_level_id New level ID.
	 * @return void
	 * @throws RuntimeException When the subscription is externally managed.
	 */
	public function change_level( int $user_id, int $new_level_id ): void {
		$new_level = $this->levels->find( $new_level_id );
		$current   = Subscriber::for_user( $user_id );
		if ( $current && $this->is_external_subscription( $current ) ) {
			throw new RuntimeException( 'This subscription is managed by WooCommerce. Manage it from your WooCommerce account.' );
		}

		// Edge case: switching from recurring → non-recurring.
		// Cancel the old Stripe subscription immediately (at period end) so we
		// don't keep charging the customer, and clear the subscription ID.
		if ( $new_level && ! $new_level->recurring ) {
			$subscriber = Subscriber::for_user( $user_id );
			if ( $subscriber ) {
				$old_sub_id = $subscriber->subscription_id();
				if ( '' !== $old_sub_id ) {
					// Cancel immediately — switching to a one-time plan.
					$this->stripe->cancel_subscription( $old_sub_id, false );
					// Remove the subscription reference locally so the account
					// page no longer treats this as a recurring plan.
					delete_user_meta( $user_id, Subscriber::META_SUBSCRIPTION );
					do_action( 'ppaccess_subscription_switched_to_non_recurring', $user_id, $new_level_id, $old_sub_id );
				}
			}
		}

		if ( $current ) {
			$current->switch_level( $new_level_id );
		} else {
			update_user_meta( $user_id, Subscriber::META_LEVEL_ID, $new_level_id );
		}
		do_action( 'ppaccess_subscriber_level_changed', $user_id, $new_level_id );
	}

	/**
	 * Validate coupon for level.
	 *
	 * @param string $code Coupon code.
	 * @param Level  $level Level.
	 * @return array|null Coupon data or null.
	 * @throws RuntimeException If coupon is invalid.
	 */
	public function validate_coupon_for_level( string $code, Level $level ): ?array {
		$code = strtoupper( trim( $code ) );
		if ( '' === $code ) {
			return null;
		}

		$coupon = $this->coupons->find_active_by_code( $code );
		if ( ! $coupon ) {
			throw new RuntimeException( 'That coupon is not valid.' );
		}
		if ( ! $this->coupons->applies_to_level( $coupon, $level->id ) ) {
			throw new RuntimeException( 'That coupon does not apply to the selected level.' );
		}
		if ( 'fixed' === (string) ( $coupon['type'] ?? '' ) ) {
			$currency = strtoupper( (string) ( $coupon['currency'] ?? '' ) );
			if ( '' !== $currency && strtoupper( $level->currency ) !== $currency ) {
				throw new RuntimeException( 'That coupon is not valid for this currency.' );
			}
		}

		return $coupon;
	}

	/**
	 * Get or create Stripe coupon ID for coupon.
	 *
	 * @param array $coupon Coupon data.
	 * @param Level $level Level.
	 * @return string Stripe coupon ID.
	 * @throws RuntimeException If Stripe coupon creation fails.
	 */
	public function stripe_coupon_id_for( array $coupon, Level $level ): string {
		$stripe_coupon_id = (string) ( $coupon['stripe_coupon_id'] ?? '' );
		if ( '' !== $stripe_coupon_id ) {
			return $stripe_coupon_id;
		}

		$response = $this->stripe->create_coupon( $coupon, $level->currency );
		$this->assert_stripe_success( $response, 'Could not create Stripe coupon.' );

		$stripe_coupon_id = (string) ( $response['id'] ?? '' );
		if ( '' === $stripe_coupon_id ) {
			throw new RuntimeException( 'Stripe did not return a coupon ID.' );
		}
		$this->coupons->set_stripe_coupon_id( (int) $coupon['id'], $stripe_coupon_id );

		return $stripe_coupon_id;
	}

	/**
	 * Calculate discounted amount in cents.
	 *
	 * @param array|null $coupon Coupon data.
	 * @param int        $amount_cents Amount in cents.
	 * @param string     $currency Currency.
	 * @return int Discounted amount.
	 * @throws RuntimeException If coupon currency mismatch.
	 */
	public function discounted_amount_cents( ?array $coupon, int $amount_cents, string $currency ): int {
		if ( ! is_array( $coupon ) ) {
			return max( 0, $amount_cents );
		}

		$type  = (string) ( $coupon['type'] ?? 'percent' );
		$value = (float) ( $coupon['value'] ?? 0 );
		if ( 'fixed' === $type ) {
			$coupon_currency = strtoupper( (string) ( $coupon['currency'] ?? '' ) );
			if ( '' !== $coupon_currency && strtoupper( $currency ) !== $coupon_currency ) {
				throw new RuntimeException( 'That coupon is not valid for this currency.' );
			}
			$discount = (int) round( max( 0, $value ) * 100 );
		} else {
			$discount = (int) round( $amount_cents * ( min( 100, max( 0, $value ) ) / 100 ) );
		}

		return max( 0, $amount_cents - $discount );
	}

	/**
	 * Increment coupon redemption from metadata.
	 *
	 * @param array $metadata Metadata.
	 * @return void
	 */
	public function increment_coupon_redemption_from_metadata( array $metadata ): void {
		$coupon_id = (int) ( $metadata['coupon_id'] ?? 0 );
		if ( $coupon_id <= 0 ) {
			return;
		}
		$this->coupons->increment_redemptions( $coupon_id );
	}

	/**
	 * Assert Stripe response is successful.
	 *
	 * @param array  $response Stripe response.
	 * @param string $fallback_message Fallback error message.
	 * @return void
	 * @throws RuntimeException If Stripe response has error.
	 */
	private function assert_stripe_success( array $response, string $fallback_message ): void {
		if ( ! isset( $response['error'] ) ) {
			return;
		}

		$error   = $response['error'];
		$message = is_array( $error ) ? (string) ( $error['message'] ?? '' ) : (string) $error;
		throw new RuntimeException( '' !== $message ? $message : $fallback_message );
	}

	/**
	 * Whether this subscriber's lifecycle is owned by an external gateway.
	 *
	 * @param Subscriber $subscriber Subscriber record.
	 * @return bool
	 */
	public function is_external_subscription( Subscriber $subscriber ): bool {
		return 'woocommerce' === strtolower( $subscriber->gateway() );
	}
}
