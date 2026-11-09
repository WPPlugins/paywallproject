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
use PaywallProjectAccess\Support\ActorContext;
use PaywallProjectAccess\Support\AuditLog;
use PaywallProjectAccess\Support\OperationException;
use PaywallProjectAccess\Gateways\Stripe\SubscriptionPeriod;
use RuntimeException;

/**
 * Service for managing subscriptions.
 *
 * @package PaywallProjectAccess
 */
final class SubscriptionService {

	public const LOCAL_ONLY_NO_SUBSCRIPTION_ID    = 'no_subscription_id';
	public const LOCAL_ONLY_STRIPE_NOT_CONFIGURED = 'stripe_not_configured';
	public const LOCAL_ONLY_NOT_IN_STRIPE         = 'not_in_stripe';
	public const ALREADY_CANCELED                 = 'already_canceled';

	/**
	 * Plan-change quotes.
	 *
	 * @var QuoteStore
	 */
	private readonly QuoteStore $quotes;

	/**
	 * Constructor.
	 *
	 * @param LevelRepository       $levels       Level repository.
	 * @param StripeGateway         $stripe       Stripe gateway.
	 * @param TransactionRepository $transactions Transaction repository.
	 * @param CouponRepository      $coupons      Coupon repository.
	 * @param AuditLog              $audit        Audit log.
	 * @param QuoteStore|null       $quotes       Plan-change quotes.
	 */
	public function __construct(
		private readonly LevelRepository $levels,
		private readonly StripeGateway $stripe,
		private readonly TransactionRepository $transactions,
		private readonly CouponRepository $coupons,
		private readonly AuditLog $audit,
		?QuoteStore $quotes = null
	) {
		$this->quotes = $quotes ?? new QuoteStore();
	}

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
			return array( 'error' => __( 'Level not found', 'paywallproject' ) );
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
	 * @param int          $user_id       User ID.
	 * @param bool         $at_period_end Cancel at period end.
	 * @param ActorContext $actor         Who is cancelling.
	 * @return string New status.
	 * @throws RuntimeException If subscription not found or Stripe refuses.
	 */
	public function cancel( int $user_id, bool $at_period_end, ActorContext $actor ): string {
		$this->cancel_and_record( $user_id, $at_period_end, $actor, false );
		return $at_period_end ? Subscriber::STATUS_PENDING_CANCEL : Subscriber::STATUS_CANCELED;
	}

	/**
	 * Cancel for staff. When Stripe is not configured or has no such
	 * subscription, the cancel is recorded here only.
	 *
	 * @param int          $user_id       User ID.
	 * @param bool         $at_period_end Cancel at period end.
	 * @param ActorContext $actor         Who is cancelling.
	 * @return string|null Null when Stripe canceled it, ALREADY_CANCELED when a concurrent request did, else the LOCAL_ONLY_* reason.
	 * @throws RuntimeException If subscription not found or Stripe refuses.
	 */
	public function cancel_allowing_local_only( int $user_id, bool $at_period_end, ActorContext $actor ): ?string {
		return $this->cancel_and_record( $user_id, $at_period_end, $actor, true );
	}

	/**
	 * @param int          $user_id          User ID.
	 * @param bool         $at_period_end    Cancel at period end.
	 * @param ActorContext $actor            Who is cancelling.
	 * @param bool         $allow_local_only Cancel locally when Stripe is not configured or has no such subscription.
	 * @return string|null Null when Stripe canceled it, ALREADY_CANCELED when a concurrent request did, else the LOCAL_ONLY_* reason.
	 * @throws RuntimeException If subscription not found or Stripe refuses.
	 */
	private function cancel_and_record( int $user_id, bool $at_period_end, ActorContext $actor, bool $allow_local_only ): ?string {
		$subscriber      = $this->managed_subscriber( $user_id );
		$key             = $this->audit->begin( $actor, 'subscriber', (string) $user_id, array( 'at_period_end' => $at_period_end ), $this->stripe->mode() );
		$subscription_id = $subscriber->subscription_id();
		$local_only      = null;
		if ( '' === $subscription_id ) {
			$local_only = self::LOCAL_ONLY_NO_SUBSCRIPTION_ID;
		} elseif ( $allow_local_only && ! $this->stripe->is_configured() ) {
			$local_only = self::LOCAL_ONLY_STRIPE_NOT_CONFIGURED;
		} else {
			$response = $this->stripe->cancel_subscription( $subscription_id, $at_period_end, $key );
			if ( $allow_local_only && $this->is_missing_subscription( $response ) ) {
				if ( $this->canceled_meanwhile( $user_id ) ) {
					$this->audit->fail( $key, 'Already canceled by a concurrent request.' );
					return self::ALREADY_CANCELED;
				}
				$local_only = self::LOCAL_ONLY_NOT_IN_STRIPE;
			} else {
				$this->assert_stripe_success_or_fail( $key, $response, 'Could not cancel subscription.' );
			}
		}
		$stripe_ids = null === $local_only ? array( $subscription_id ) : array();
		$note       = match ( $local_only ) {
			null                                  => '',
			self::LOCAL_ONLY_NO_SUBSCRIPTION_ID    => 'Canceled here only: there is no Stripe subscription ID.',
			self::LOCAL_ONLY_STRIPE_NOT_CONFIGURED => 'Canceled here only: Stripe is not configured.',
			self::LOCAL_ONLY_NOT_IN_STRIPE         => 'Canceled here only: Stripe has no such subscription.',
		};
		$status = $at_period_end ? Subscriber::STATUS_PENDING_CANCEL : Subscriber::STATUS_CANCELED;
		$this->record_local(
			$key,
			function () use ( $subscriber, $status, $actor, $at_period_end, $user_id ): void {
				$subscriber->set_status( $status, $actor->channel );
				// Clear the subscription ID and expiry on immediate cancel so the
				// account is treated as non-recurring and has no stale access date.
				if ( ! $at_period_end ) {
					delete_user_meta( $user_id, Subscriber::META_SUBSCRIPTION );
					delete_user_meta( $user_id, Subscriber::META_EXPIRES );
				}
			},
			$stripe_ids,
			$note
		);

		return $local_only;
	}

	/**
	 * Resume a subscription.
	 *
	 * @param int          $user_id User ID.
	 * @param ActorContext $actor   Who is resuming.
	 * @return string New status.
	 * @throws RuntimeException If subscription not found or Stripe refuses.
	 */
	public function resume( int $user_id, ActorContext $actor ): string {
		$subscriber      = $this->managed_subscriber( $user_id );
		$key             = $this->audit->begin( $actor, 'subscriber', (string) $user_id, array(), $this->stripe->mode() );
		$subscription_id = $subscriber->subscription_id();

		// Non-recurring plan: extend the expiry by the level's interval and reactivate.
		if ( '' === $subscription_id ) {
			$this->record_local(
				$key,
				function () use ( $subscriber, $actor, $user_id ): void {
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
					$subscriber->set_status( Subscriber::STATUS_ACTIVE, $actor->channel );
				}
			);
			return Subscriber::STATUS_ACTIVE;
		}

		// Recurring plan: un-cancel in Stripe.
		$response = $this->stripe->resume_subscription( $subscription_id, $key );
		$this->assert_stripe_success_or_fail( $key, $response, 'Could not resume subscription.' );
		$this->record_local(
			$key,
			static fn() => $subscriber->set_status( Subscriber::STATUS_ACTIVE, $actor->channel ),
			array( $subscription_id )
		);

		return Subscriber::STATUS_ACTIVE;
	}

	/**
	 * Run the local writes that follow a Stripe success and close the audit
	 * row. Each write fires its listeners after it has written, so a throw in
	 * here means state already changed. The row is then partial, never
	 * failed, so a client does not retry a step that took effect.
	 *
	 * @param string   $key               Audit key.
	 * @param callable $writes            Local writes.
	 * @param string[] $stripe_object_ids Stripe objects the operation touched.
	 * @param string   $note              Why it succeeded without Stripe.
	 * @return void
	 * @throws \Throwable Whatever the writes threw, after the row is closed.
	 */
	private function record_local( string $key, callable $writes, array $stripe_object_ids = array(), string $note = '' ): void {
		try {
			$writes();
		} catch ( \Throwable $e ) {
			$this->audit->partial( $key, $stripe_object_ids, $e->getMessage() );
			throw $e;
		}
		$this->audit->succeed( $key, $stripe_object_ids, $note );
	}

	/**
	 * Load a subscriber whose lifecycle this service owns.
	 *
	 * @param int $user_id User ID.
	 * @return Subscriber
	 * @throws OperationException When missing or managed by WooCommerce.
	 */
	private function managed_subscriber( int $user_id ): Subscriber {
		$subscriber = Subscriber::for_user( $user_id );
		if ( ! $subscriber ) {
			throw new OperationException( 'ppaccess_no_subscriber', __( 'Subscription not found.', 'paywallproject' ), 404 );
		}
		if ( $this->is_external_subscription( $subscriber ) ) {
			throw new OperationException( 'ppaccess_external_subscription', __( 'This subscription is managed by WooCommerce. Manage it from your WooCommerce account.', 'paywallproject' ), 409 );
		}
		return $subscriber;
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
			throw new RuntimeException( __( 'Subscription not found.', 'paywallproject' ) );
		}
		if ( $this->is_external_subscription( $subscriber ) ) {
			throw new RuntimeException( __( 'This subscription is managed by WooCommerce. Manage it from your WooCommerce account.', 'paywallproject' ) );
		}

		$customer_id = $subscriber->customer_id();
		if ( '' === $customer_id ) {
			throw new RuntimeException( __( 'Stripe customer not found for this account.', 'paywallproject' ) );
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
	 * @param int          $user_id      User ID.
	 * @param int          $new_level_id New level ID.
	 * @param ActorContext $actor        Who is changing the level.
	 * @return void
	 * @throws RuntimeException When the subscription is externally managed or Stripe refuses the cancel. A listener exception propagates unchanged after the audit row is closed partial.
	 */
	public function change_level( int $user_id, int $new_level_id, ActorContext $actor ): void {
		$new_level = $this->levels->find( $new_level_id );
		$current   = Subscriber::for_user( $user_id );
		if ( $current && $this->is_external_subscription( $current ) ) {
			throw new RuntimeException( __( 'This subscription is managed by WooCommerce. Manage it from your WooCommerce account.', 'paywallproject' ) );
		}
		$key        = $this->audit->begin( $actor, 'subscriber', (string) $user_id, array( 'level_id' => $new_level_id ), $this->stripe->mode() );
		$old_sub_id = ( $current && $new_level && ! $new_level->recurring ) ? $current->subscription_id() : '';
		$this->switch_level( $key, $user_id, $current, $new_level_id, $old_sub_id, $actor->channel );
	}

	/**
	 * Quote a plan change. A recurring target is prorated by Stripe at one
	 * timestamp, with the discounts the commit will set, so the quote is the
	 * invoice the commit creates. A one-time target quotes zero, because the
	 * commit cancels the Stripe subscription and charges nothing.
	 *
	 * Creates no Stripe product or price: a level with no cached price is
	 * previewed with inline price data, and the commit creates the price.
	 *
	 * @param int                 $user_id              Subscriber.
	 * @param Level               $level                Target level.
	 * @param string              $coupon               Coupon code, or empty.
	 * @param ActorContext        $actor                Who is asking.
	 * @param array<string,mixed> $current_subscription The Stripe subscription, when the caller already fetched it.
	 * @return array<string,mixed> The quote: quote_id, amounts, currency, stripe_mode, proration_date, expires_at.
	 * @throws OperationException When nothing can be quoted.
	 */
	public function preview_plan_change( int $user_id, Level $level, string $coupon, ActorContext $actor, array $current_subscription = array() ): array {
		$subscriber = $this->managed_subscriber( $user_id );
		$sub_id     = $subscriber->subscription_id();
		$mode       = $this->stripe->mode();
		$now        = time();
		$inputs     = array(
			'level_id'          => $level->id,
			'price_cents'       => (int) round( $level->price * 100 ),
			'currency'          => strtoupper( $level->currency ),
			'interval'          => $level->interval,
			'interval_count'    => $level->interval_count,
			'recurring'         => $level->recurring,
			'subscription_id'   => $sub_id,
			'same_plan'         => false,
			'item_price_ids'    => array(),
			'period_start'      => 0,
			'coupon_code'       => '',
			'coupon_terms'      => array(),
			'stripe_coupon_id'  => '',
			'existing_discount' => array(),
		);
		$amounts    = array(
			'amount_due'       => 0,
			'proration_total'  => 0,
			'starting_balance' => 0,
			'currency'         => $inputs['currency'],
			'new_price'        => $inputs['price_cents'],
		);

		if ( $level->recurring ) {
			if ( ! UpgradePathResolver::is_upgrade_candidate( $sub_id, $subscriber->status() ) ) {
				throw new OperationException( 'ppaccess_not_recurring', __( 'This subscriber has no active recurring subscription to change.', 'paywallproject' ), 400 );
			}
			if ( UpgradePathResolver::level_has_trial( $level ) || $level->custom_amount_active() ) {
				throw new OperationException( 'ppaccess_not_proratable', __( 'Switching to this level needs a fresh checkout, so it cannot be quoted.', 'paywallproject' ), 400 );
			}
			$current = empty( $current_subscription['items']['data'][0]['id'] ) ? $this->stripe->retrieve_subscription( $sub_id ) : $current_subscription;
			if ( empty( $current['items']['data'][0]['id'] ) ) {
				throw new OperationException( 'ppaccess_preview_failed', $this->stripe_error_message( $current, __( 'Could not load the current subscription.', 'paywallproject' ) ), 502 );
			}
			$trial_end = (int) ( $current['trial_end'] ?? 0 );
			if ( 'trialing' === ( $current['status'] ?? '' ) || Subscriber::STATUS_TRIALING === $subscriber->status() || $trial_end > $now ) {
				throw new OperationException( 'ppaccess_not_proratable', __( 'The current subscription is trialing, so switching needs a fresh checkout.', 'paywallproject' ), 400 );
			}
			$inputs['existing_discount'] = self::discount_snapshot( $current );
			$inputs['item_price_ids']    = self::item_price_ids( $current );
			$inputs['period_start']      = SubscriptionPeriod::start( $current );
			$inputs['same_plan']         = $subscriber->level_id() === $level->id
				|| ( '' !== (string) $level->stripe_price_id && $inputs['item_price_ids'][0] === (string) $level->stripe_price_id );

			$coupon_row = '' !== trim( $coupon ) ? $this->coupons->find_active_by_code( $coupon ) : null;
			if ( $coupon_row ) {
				$this->assert_coupon_applies( $coupon_row, $level );
				$inputs['coupon_code']      = (string) $coupon_row['code'];
				$inputs['coupon_terms']     = self::coupon_terms( $coupon_row );
				$inputs['stripe_coupon_id'] = $this->resolve_stripe_coupon( $coupon_row, $level );
			}

			if ( $inputs['same_plan'] ) {
				if ( ! $coupon_row ) {
					throw new OperationException( 'ppaccess_same_plan', __( 'The subscriber is already on this level.', 'paywallproject' ), 400 );
				}
				// Nothing is prorated. The commit applies the coupon to the
				// subscription, which Stripe discounts from the next renewal.
				return $this->stored_quote( $user_id, $level, $inputs, $amounts, $mode, $now );
			}

			$price_id = (string) $level->stripe_price_id;
			if ( '' === $price_id ) {
				if ( '' === (string) $level->stripe_product_id ) {
					throw new OperationException( 'ppaccess_no_price', __( 'This level has no Stripe product yet. Save the level once, then preview again.', 'paywallproject' ), 502 );
				}
				$price = StripeGateway::price_data_for( $level, (string) $level->stripe_product_id );
			} else {
				$price = $price_id;
			}
			$preview = $this->stripe->preview_proration( $sub_id, $price, '', $inputs['stripe_coupon_id'], $now, $current );
			if ( empty( $preview ) || ! empty( $preview['error'] ) || ! isset( $preview['amount_due'] ) ) {
				throw new OperationException( 'ppaccess_preview_failed', $this->stripe_error_message( $preview, __( 'Could not preview proration. Please try again.', 'paywallproject' ) ), 502 );
			}
			$amount_due = (int) $preview['amount_due'];
			$amounts    = array(
				'amount_due'       => max( 0, $amount_due ),
				'proration_total'  => (int) ( $preview['total'] ?? $amount_due ),
				'starting_balance' => (int) ( $preview['starting_balance'] ?? 0 ),
				'currency'         => strtoupper( (string) ( $preview['currency'] ?? $level->currency ) ),
				'new_price'        => $inputs['price_cents'],
			);
		}

		return $this->stored_quote( $user_id, $level, $inputs, $amounts, $mode, $now );
	}

	/**
	 * Store the quote and shape the response.
	 *
	 * @param int                 $user_id User ID.
	 * @param Level               $level   Target level.
	 * @param array<string,mixed> $inputs  Quote inputs.
	 * @param array<string,mixed> $amounts Quote amounts.
	 * @param string              $mode    Stripe mode.
	 * @param int                 $now     Proration date.
	 * @return array<string,mixed>
	 */
	private function stored_quote( int $user_id, Level $level, array $inputs, array $amounts, string $mode, int $now ): array {
		$quote_id = $this->quotes->put( $user_id, $inputs, $amounts, $mode, $now );
		return $amounts + array(
			'quote_id'       => $quote_id,
			'level_id'       => $level->id,
			'level_slug'     => $level->slug,
			'level_name'     => $level->name,
			'recurring'      => $level->recurring,
			'same_plan'      => (bool) $inputs['same_plan'],
			'interval'       => $level->interval,
			'interval_count' => $level->interval_count,
			'coupon_code'    => $inputs['coupon_code'],
			'stripe_mode'    => $mode,
			'proration_date' => $now,
			'expires_at'     => $now + QuoteStore::TTL,
		);
	}

	/**
	 * Commit a quoted plan change. Stripe first, local writes second.
	 *
	 * @param int          $user_id  Subscriber.
	 * @param string       $quote_id Quote from preview_plan_change().
	 * @param ActorContext $actor    Who is committing.
	 * @return array<string,mixed> What changed: level, status, expiry, Stripe subscription and invoice.
	 * @throws OperationException When the quote is expired, used, for someone else, or stale. A Stripe refusal throws RuntimeException with the row closed failed, and a listener exception propagates with the row closed partial.
	 */
	public function change_plan( int $user_id, string $quote_id, ActorContext $actor ): array {
		$subscriber = $this->managed_subscriber( $user_id );
		$sub_id     = $subscriber->subscription_id();
		$mode       = $this->stripe->mode();
		$quote      = $this->quotes->take( $quote_id );
		if ( null === $quote ) {
			throw new OperationException( 'ppaccess_quote_expired', __( 'This quote has expired or was already used. Preview the plan change again.', 'paywallproject' ), 409 );
		}
		$inputs = (array) $quote['inputs'];
		if ( (int) $quote['user_id'] !== $user_id ) {
			throw new OperationException( 'ppaccess_quote_mismatch', __( 'This quote belongs to a different subscriber.', 'paywallproject' ), 409 );
		}
		if ( (string) $quote['stripe_mode'] !== $mode ) {
			throw new OperationException( 'ppaccess_quote_mismatch', __( 'This quote was made in a different Stripe mode.', 'paywallproject' ), 409 );
		}
		$level = $this->levels->find( (int) $inputs['level_id'] );
		if ( ! $level || ! $this->level_matches_quote( $level, $inputs ) ) {
			throw new OperationException( 'ppaccess_quote_stale', __( 'The level changed since this quote. Preview the plan change again.', 'paywallproject' ), 409 );
		}
		if ( $sub_id !== (string) $inputs['subscription_id'] ) {
			throw new OperationException( 'ppaccess_quote_stale', __( 'The subscription changed since this quote. Preview the plan change again.', 'paywallproject' ), 409 );
		}
		$current = array();
		if ( $level->recurring ) {
			$current = $this->stripe->retrieve_subscription( $sub_id );
			if ( empty( $current['items']['data'][0]['id'] ) ) {
				throw new OperationException( 'ppaccess_update_failed', $this->stripe_error_message( $current, __( 'Could not load the current subscription.', 'paywallproject' ) ), 502 );
			}
			if ( self::discount_snapshot( $current ) !== (array) $inputs['existing_discount'] ) {
				throw new OperationException( 'ppaccess_quote_stale', __( 'The subscription\'s discount changed since this quote. Preview the plan change again.', 'paywallproject' ), 409 );
			}
			if ( self::item_price_ids( $current ) !== (array) $inputs['item_price_ids'] || SubscriptionPeriod::start( $current ) !== (int) $inputs['period_start'] ) {
				throw new OperationException( 'ppaccess_quote_stale', __( 'The subscription\'s plan changed since this quote. Preview the plan change again.', 'paywallproject' ), 409 );
			}
			if ( '' !== (string) $inputs['coupon_code'] ) {
				$coupon_row = $this->coupons->find_active_by_code( (string) $inputs['coupon_code'] );
				if ( ! $coupon_row || self::coupon_terms( $coupon_row ) !== (array) $inputs['coupon_terms'] || (string) ( $coupon_row['stripe_coupon_id'] ?? '' ) !== (string) $inputs['stripe_coupon_id'] ) {
					throw new OperationException( 'ppaccess_quote_stale', __( 'The coupon changed since this quote. Preview the plan change again.', 'paywallproject' ), 409 );
				}
			}
		}

		$key = $this->audit->begin(
			$actor,
			'subscriber',
			(string) $user_id,
			array(
				'level_id'       => $level->id,
				'quote_id'       => $quote_id,
				'coupon_code'    => (string) $inputs['coupon_code'],
				'proration_date' => (int) $quote['proration_date'],
				'amount_due'     => (int) $quote['amounts']['amount_due'],
			),
			$mode
		);

		if ( ! $level->recurring ) {
			$this->switch_level( $key, $user_id, $subscriber, $level->id, $sub_id, $actor->channel );
			return $this->plan_change_result( $subscriber, $level, $quote, array() );
		}

		if ( ! empty( $inputs['same_plan'] ) ) {
			$applied = $this->stripe->apply_coupon_to_subscription( $sub_id, (string) $inputs['stripe_coupon_id'], $key );
			$this->assert_stripe_success_or_fail( $key, $applied, 'Could not apply the coupon.' );
			$this->record_local(
				$key,
				static function () use ( $subscriber, $actor ): void {
					$subscriber->set_status( Subscriber::STATUS_ACTIVE, $actor->channel );
				},
				array( $sub_id )
			);
			return $this->plan_change_result( $subscriber, $level, $quote, array() );
		}

		if ( '' === (string) $level->stripe_price_id ) {
			$ids = $this->stripe->ensure_product_and_price( $level, $key );
			if ( empty( $ids['price'] ) ) {
				$this->audit->fail( $key, 'Could not create the Stripe price.' );
				throw new OperationException( 'ppaccess_no_price', __( 'Could not create the Stripe price for this level.', 'paywallproject' ), 502 );
			}
			$this->levels->set_stripe_ids( $level->id, $ids['product'], $ids['price'] );
			$level->stripe_price_id = $ids['price'];
		}

		$form_coupon_id = '' !== (string) $inputs['coupon_code'] ? (string) $inputs['stripe_coupon_id'] : '';
		$updated        = $this->stripe->update_subscription_price( $sub_id, (string) $level->stripe_price_id, $level->id, $form_coupon_id, false, $key, (int) $quote['proration_date'], $current );
		$this->assert_stripe_success_or_fail( $key, $updated, 'Could not update subscription.' );
		if ( empty( $updated['id'] ) ) {
			$this->audit->fail( $key, 'Stripe returned no subscription.' );
			throw new OperationException( 'ppaccess_update_failed', __( 'Could not update subscription. Please contact support.', 'paywallproject' ), 502 );
		}
		$invoice = $this->stripe->retrieve_invoice( (string) ( $updated['latest_invoice'] ?? '' ) );
		if ( ! empty( $invoice['error'] ) ) {
			$invoice = array();
		}

		$this->record_local(
			$key,
			function () use ( $subscriber, $level, $updated, $user_id, $actor ): void {
				$new_expires = SubscriptionPeriod::end( $updated );
				if ( $new_expires > 0 ) {
					update_user_meta( $user_id, Subscriber::META_EXPIRES, $new_expires );
				}
				$subscriber->set_status( Subscriber::STATUS_ACTIVE, $actor->channel );
				$subscriber->switch_level( $level->id, $actor->channel );
				do_action( 'ppaccess_subscriber_level_changed', $user_id, $level->id );
			},
			array_filter( array( $sub_id, (string) ( $invoice['id'] ?? '' ) ) )
		);

		return $this->plan_change_result( $subscriber, $level, $quote, $invoice );
	}

	/**
	 * The discount a subscription carries, as the quote binds it.
	 *
	 * @param array<string,mixed> $subscription Stripe subscription.
	 * @return array<string,mixed> Empty when it has none.
	 */
	private static function discount_snapshot( array $subscription ): array {
		$coupon = $subscription['discount']['coupon'] ?? $subscription['discounts'][0]['coupon'] ?? null;
		if ( ! is_array( $coupon ) || empty( $coupon['id'] ) ) {
			return array();
		}
		return array(
			'coupon'      => (string) $coupon['id'],
			'percent_off' => isset( $coupon['percent_off'] ) ? (float) $coupon['percent_off'] : null,
			'amount_off'  => isset( $coupon['amount_off'] ) ? (int) $coupon['amount_off'] : null,
			'currency'    => (string) ( $coupon['currency'] ?? '' ),
		);
	}

	/**
	 * Price IDs of every item on a subscription, in order.
	 *
	 * @param array<string,mixed> $subscription Stripe subscription.
	 * @return list<string>
	 */
	private static function item_price_ids( array $subscription ): array {
		return array_values( array_map( static fn( $item ) => (string) ( $item['price']['id'] ?? '' ), (array) ( $subscription['items']['data'] ?? array() ) ) );
	}

	/**
	 * Refuse a coupon that cannot discount this level, before anything is created for it.
	 *
	 * @param array<string,mixed> $coupon Coupon row.
	 * @param Level               $level  Target level.
	 * @return void
	 * @throws OperationException When the coupon does not apply.
	 */
	private function assert_coupon_applies( array $coupon, Level $level ): void {
		try {
			$this->validate_coupon_for_level( (string) $coupon['code'], $level );
		} catch ( RuntimeException $e ) {
			throw new OperationException( 'ppaccess_invalid_coupon', $e->getMessage(), 400, array(), $e );
		}
	}

	/**
	 * The terms of a coupon row that decide what it discounts.
	 *
	 * @param array<string,mixed> $coupon Coupon row.
	 * @return array<string,mixed>
	 */
	private static function coupon_terms( array $coupon ): array {
		return array(
			'type'               => (string) ( $coupon['type'] ?? 'percent' ),
			'value'              => (float) ( $coupon['value'] ?? 0 ),
			'currency'           => strtoupper( (string) ( $coupon['currency'] ?? '' ) ),
			'duration'           => (string) ( $coupon['duration'] ?? '' ),
			'duration_in_months' => (int) ( $coupon['duration_in_months'] ?? 0 ),
		);
	}

	/**
	 * Stripe coupon for a row, as an OperationException when Stripe refuses.
	 *
	 * @param array<string,mixed> $coupon Coupon row.
	 * @param Level               $level  Target level.
	 * @return string
	 * @throws OperationException When the Stripe coupon cannot be created.
	 */
	private function resolve_stripe_coupon( array $coupon, Level $level ): string {
		try {
			return $this->stripe_coupon_id_for( $coupon, $level );
		} catch ( RuntimeException $e ) {
			throw new OperationException( 'ppaccess_coupon_stripe_failed', $e->getMessage(), 502, array(), $e );
		}
	}

	/**
	 * Cancel the Stripe subscription when the target is one-time, then move
	 * the level locally. Nothing local changes when the cancel fails.
	 *
	 * @param string          $key          Audit key.
	 * @param int             $user_id      User ID.
	 * @param Subscriber|null $subscriber   The subscriber, when one exists.
	 * @param int             $new_level_id New level ID.
	 * @param string          $old_sub_id   Stripe subscription to cancel first, or empty.
	 * @param string          $channel      Status-history source.
	 * @return void
	 */
	private function switch_level( string $key, int $user_id, ?Subscriber $subscriber, int $new_level_id, string $old_sub_id, string $channel ): void {
		if ( '' !== $old_sub_id ) {
			$response = $this->stripe->cancel_subscription( $old_sub_id, false, $key );
			$this->assert_stripe_success_or_fail( $key, $response, 'Could not cancel subscription.' );
		}
		$this->record_local(
			$key,
			static function () use ( $user_id, $subscriber, $new_level_id, $old_sub_id, $channel ): void {
				if ( '' !== $old_sub_id ) {
					delete_user_meta( $user_id, Subscriber::META_SUBSCRIPTION );
					do_action( 'ppaccess_subscription_switched_to_non_recurring', $user_id, $new_level_id, $old_sub_id );
				}
				if ( $subscriber ) {
					$subscriber->switch_level( $new_level_id, $channel );
				} else {
					update_user_meta( $user_id, Subscriber::META_LEVEL_ID, $new_level_id );
				}
				do_action( 'ppaccess_subscriber_level_changed', $user_id, $new_level_id );
			},
			array_filter( array( $old_sub_id ) )
		);
	}

	/**
	 * Whether the level still has the price the quote was made from.
	 *
	 * @param Level               $level  Level now.
	 * @param array<string,mixed> $inputs Quote inputs.
	 * @return bool
	 */
	private function level_matches_quote( Level $level, array $inputs ): bool {
		return $level->recurring === (bool) $inputs['recurring']
			&& (int) round( $level->price * 100 ) === (int) $inputs['price_cents']
			&& strtoupper( $level->currency ) === (string) $inputs['currency']
			&& ( ! $level->recurring || ( $level->interval === (string) $inputs['interval'] && $level->interval_count === (int) $inputs['interval_count'] ) );
	}

	/**
	 * @param Subscriber          $subscriber The subscriber after the change.
	 * @param Level               $level      New level.
	 * @param array<string,mixed> $quote      The quote that was committed.
	 * @param array<string,mixed> $invoice    The proration invoice, or empty.
	 * @return array<string,mixed>
	 */
	private function plan_change_result( Subscriber $subscriber, Level $level, array $quote, array $invoice ): array {
		$expires = $subscriber->expires_at();
		return array(
			'user_id'                => $subscriber->id(),
			'level_id'               => $level->id,
			'level_slug'             => $level->slug,
			'level_name'             => $level->name,
			'status'                 => $subscriber->status(),
			'expires_at'             => $expires > 0 ? gmdate( 'c', $expires ) : null,
			'stripe_subscription_id' => $subscriber->subscription_id(),
			'quoted_amount_due'      => (int) $quote['amounts']['amount_due'],
			'currency'               => (string) $quote['amounts']['currency'],
			'invoice_id'             => (string) ( $invoice['id'] ?? '' ),
			'invoice_amount_due'     => isset( $invoice['amount_due'] ) ? (int) $invoice['amount_due'] : null,
			'invoice_amount_paid'    => isset( $invoice['amount_paid'] ) ? (int) $invoice['amount_paid'] : null,
			'invoice_status'         => (string) ( $invoice['status'] ?? '' ),
		);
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
			throw new RuntimeException( __( 'That coupon is not valid.', 'paywallproject' ) );
		}
		if ( ! $this->coupons->applies_to_level( $coupon, $level->id ) ) {
			throw new RuntimeException( __( 'That coupon does not apply to the selected level.', 'paywallproject' ) );
		}
		if ( 'fixed' === (string) ( $coupon['type'] ?? '' ) ) {
			$currency = strtoupper( (string) ( $coupon['currency'] ?? '' ) );
			if ( '' !== $currency && strtoupper( $level->currency ) !== $currency ) {
				throw new RuntimeException( __( 'That coupon is not valid for this currency.', 'paywallproject' ) );
			}
		}

		return $coupon;
	}

	/**
	 * Get or create Stripe coupon ID for coupon.
	 *
	 * @param array       $coupon          Coupon data.
	 * @param Level       $level           Level.
	 * @param string|null $idempotency_key Stripe idempotency key for the create.
	 * @return string Stripe coupon ID.
	 * @throws RuntimeException If Stripe coupon creation fails.
	 */
	public function stripe_coupon_id_for( array $coupon, Level $level, ?string $idempotency_key = null ): string {
		$stripe_coupon_id = (string) ( $coupon['stripe_coupon_id'] ?? '' );
		if ( '' !== $stripe_coupon_id ) {
			return $stripe_coupon_id;
		}

		$response = $this->stripe->create_coupon( $coupon, $level->currency, $idempotency_key );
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
				throw new RuntimeException( __( 'That coupon is not valid for this currency.', 'paywallproject' ) );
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
		if ( isset( $response['error'] ) ) {
			throw new RuntimeException( $this->stripe_error_message( $response, $fallback_message ) );
		}
	}

	/**
	 * Like assert_stripe_success(), and closes the audit row as failed first.
	 *
	 * @param string $key              Audit key.
	 * @param array  $response         Stripe response.
	 * @param string $fallback_message Fallback error message.
	 * @return void
	 * @throws RuntimeException If Stripe response has error.
	 */
	private function assert_stripe_success_or_fail( string $key, array $response, string $fallback_message ): void {
		if ( isset( $response['error'] ) ) {
			$message = $this->stripe_error_message( $response, $fallback_message );
			$this->audit->fail( $key, $message );
			throw new RuntimeException( $message );
		}
	}

	/**
	 * Message from a Stripe error response, or the fallback when it has none.
	 *
	 * @param array  $response         Stripe response, usually with an `error` key.
	 * @param string $fallback_message Fallback error message.
	 * @return string
	 */
	private function stripe_error_message( array $response, string $fallback_message ): string {
		$error   = $response['error'] ?? '';
		$message = is_array( $error ) ? (string) ( $error['message'] ?? '' ) : (string) $error;
		return '' !== $message ? $message : $fallback_message;
	}

	/**
	 * Whether another request canceled the subscriber after this one read it.
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	private function canceled_meanwhile( int $user_id ): bool {
		wp_cache_delete( $user_id, 'user_meta' );
		return Subscriber::STATUS_CANCELED === (string) get_user_meta( $user_id, Subscriber::META_STATUS, true );
	}

	/**
	 * Stripe also answers this way for a subscription it has already deleted.
	 *
	 * @param array $response Stripe response.
	 * @return bool
	 */
	private function is_missing_subscription( array $response ): bool {
		if ( ! isset( $response['error'] ) ) {
			return false;
		}
		return ( is_array( $response['error'] ) && 'resource_missing' === ( $response['error']['code'] ?? '' ) ) || false !== stripos( $this->stripe_error_message( $response, '' ), 'No such subscription' );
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
