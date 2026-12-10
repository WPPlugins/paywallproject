<?php
/**
 * Add-ons: extras a reader buys on top of their plan.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Subscriptions;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are escaped at REST/admin output boundaries.

use PaywallProjectAccess\Database\TableRegistry;
use PaywallProjectAccess\Domain\AddOn;
use PaywallProjectAccess\Domain\Level;
use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Gateways\Stripe\StripeGateway;
use PaywallProjectAccess\Gateways\Stripe\SubscriptionPeriod;
use PaywallProjectAccess\Support\ActorContext;
use PaywallProjectAccess\Support\Logger;
use PaywallProjectAccess\Support\OperationException;

/**
 * Owner of ppaccess_addons: every query and write on that table.
 *
 * @package PaywallProjectAccess
 */
final class AddOns {

	/**
	 * Stripe metadata key on every add-on subscription, PaymentIntent and
	 * Checkout Session. Its value is the add-on level id.
	 */
	public const META_KEY = 'ppaccess_addon_level';

	public const BILLABLE_STATUSES = array(
		Subscriber::STATUS_ACTIVE,
		Subscriber::STATUS_TRIALING,
		Subscriber::STATUS_PENDING_CANCEL,
		Subscriber::STATUS_PAST_DUE,
	);

	private const ENDED_STATUSES = array( Subscriber::STATUS_CANCELED, Subscriber::STATUS_EXPIRED );

	/**
	 * Refund statuses that mean the money is on its way back. A refund that
	 * failed, was cancelled, or waits on the customer is not one.
	 */
	private const REFUND_DONE = array( 'succeeded', 'pending' );

	/** @var array<int,AddOn[]> Rows per reader, read once per request. */
	private static array $memo = array();

	/** @var array<int,int[]> "Already includes" lists by plan level id, for this request. */
	private static array $includes = array();

	/**
	 * Constructor.
	 *
	 * @param StripeGateway         $stripe       Stripe gateway.
	 * @param LevelRepository       $levels       Levels.
	 * @param TransactionRepository $transactions Payment ledger.
	 * @param Logger                $logger       Event log.
	 */
	public function __construct(
		private readonly StripeGateway $stripe,
		private readonly LevelRepository $levels,
		private readonly TransactionRepository $transactions,
		private readonly Logger $logger
	) {}

	/**
	 * Every add-on row a reader has, any status.
	 *
	 * @param int $user_id Reader.
	 * @return AddOn[]
	 */
	public static function for_user( int $user_id ): array {
		if ( $user_id <= 0 || array() === LevelRepository::addon_level_ids() ) {
			return array();
		}
		return self::load( $user_id );
	}

	/**
	 * Levels of the reader's add-ons that grant access now.
	 *
	 * @param int $user_id Reader.
	 * @return int[]
	 */
	public static function active_level_ids( int $user_id ): array {
		$ids = array();
		foreach ( self::for_user( $user_id ) as $addon ) {
			if ( $addon->is_active() ) {
				$ids[] = $addon->level_id;
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * The reader's row for one add-on level, any status.
	 *
	 * @param int $user_id  Reader.
	 * @param int $level_id Add-on level.
	 * @return AddOn|null
	 */
	public static function find( int $user_id, int $level_id ): ?AddOn {
		foreach ( self::for_user( $user_id ) as $addon ) {
			if ( $addon->level_id === $level_id ) {
				return $addon;
			}
		}
		return null;
	}

	/**
	 * The row a Stripe subscription bills, any status.
	 *
	 * @param string $subscription_id Stripe subscription id.
	 * @return AddOn|null
	 */
	public static function find_by_subscription( string $subscription_id ): ?AddOn {
		if ( '' === $subscription_id || array() === LevelRepository::addon_level_ids() ) {
			return null;
		}
		return self::row_for_subscription( $subscription_id );
	}

	/**
	 * How many rows point at a level, any status.
	 *
	 * @param int $level_id Level.
	 * @return int
	 */
	public static function count_for_level( int $level_id ): int {
		if ( $level_id <= 0 || array() === LevelRepository::addon_level_ids() ) {
			return 0;
		}
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE level_id = %d', self::table(), $level_id ) );
	}

	/**
	 * Drop what this request remembers about a reader's rows, or everyone's.
	 *
	 * @param int $user_id Reader, or 0 for everyone.
	 * @return void
	 */
	public static function forget( int $user_id = 0 ): void {
		if ( $user_id > 0 ) {
			unset( self::$memo[ $user_id ] );
			return;
		}
		self::$memo     = array();
		self::$includes = array();
	}

	/**
	 * The add-on level a Stripe object was created for, or 0 when the object
	 * is not an add-on's. Reads the marker from a subscription, PaymentIntent
	 * or Checkout Session's own metadata, and from an invoice's subscription
	 * metadata in either shape Stripe sends it.
	 *
	 * @param array<string,mixed> $stripe_object Stripe object as decoded JSON.
	 * @return int
	 */
	public static function marker( array $stripe_object ): int {
		$metadata = $stripe_object['metadata'] ?? null;
		if ( ! is_array( $metadata ) || ! isset( $metadata[ self::META_KEY ] ) ) {
			$metadata = $stripe_object['parent']['subscription_details']['metadata']
				?? $stripe_object['subscription_details']['metadata']
				?? null;
		}
		if ( ! is_array( $metadata ) ) {
			return 0;
		}
		return max( 0, (int) ( $metadata[ self::META_KEY ] ?? 0 ) );
	}

	/**
	 * Whether a Stripe object belongs to an add-on.
	 *
	 * @param array<string,mixed> $stripe_object Stripe object as decoded JSON.
	 * @return bool
	 */
	public static function is_addon_object( array $stripe_object ): bool {
		return self::marker( $stripe_object ) > 0;
	}

	/**
	 * The status and expiry a Stripe subscription means for its add-on row.
	 *
	 * Null means there is nothing to write yet: an incomplete subscription is
	 * still waiting for its first payment.
	 *
	 * @param array<string,mixed> $subscription Stripe subscription.
	 * @param int|null            $now          Unix time; null means now.
	 * @return array{status:string,expires_at:int}|null
	 */
	public static function state_from_stripe( array $subscription, ?int $now = null ): ?array {
		$now    = $now ?? time();
		$status = (string) ( $subscription['status'] ?? '' );
		switch ( $status ) {
			case 'active':
			case 'trialing':
				if ( ! empty( $subscription['cancel_at_period_end'] ) ) {
					$local = Subscriber::STATUS_PENDING_CANCEL;
				} else {
					$local = 'trialing' === $status ? Subscriber::STATUS_TRIALING : Subscriber::STATUS_ACTIVE;
				}
				return array(
					'status'     => $local,
					'expires_at' => SubscriptionPeriod::end( $subscription ),
				);
			case 'past_due':
				return array(
					'status'     => Subscriber::STATUS_PAST_DUE,
					'expires_at' => SubscriptionPeriod::start( $subscription ),
				);
			case 'canceled':
			case 'unpaid':
				$ended = (int) ( $subscription['ended_at'] ?? 0 );
				if ( $ended <= 0 ) {
					$ended = (int) ( $subscription['canceled_at'] ?? 0 );
				}
				return array(
					'status'     => Subscriber::STATUS_CANCELED,
					'expires_at' => $ended > 0 ? $ended : $now,
				);
			case 'incomplete_expired':
				$started = SubscriptionPeriod::start( $subscription );
				return array(
					'status'     => Subscriber::STATUS_EXPIRED,
					'expires_at' => $started > 0 ? $started : $now,
				);
			default:
				return null;
		}
	}

	/**
	 * Why a reader cannot buy an add-on now, or null when they can.
	 *
	 * @param int   $user_id Reader, 0 when signed out.
	 * @param Level $level   The add-on level.
	 * @return OperationException|null
	 */
	public static function purchase_refusal( int $user_id, Level $level ): ?OperationException {
		if ( $user_id <= 0 ) {
			/* translators: %s: add-on level name. */
			return new OperationException( 'ppaccess_addon_sign_in', sprintf( __( 'Sign in to add %s to your subscription.', 'paywallproject' ), $level->name ), 401 );
		}
		$subscriber = Subscriber::for_user( $user_id );
		if ( ! $subscriber || ! $subscriber->is_active() ) {
			/* translators: %s: add-on level name. */
			return new OperationException( 'ppaccess_addon_needs_plan', sprintf( __( '%s is an add-on. Subscribe to a plan first, then add it.', 'paywallproject' ), $level->name ), 409 );
		}
		if ( self::plan_includes( $subscriber->level_id(), $level->id ) ) {
			/* translators: %s: add-on level name. */
			return new OperationException( 'ppaccess_addon_included', sprintf( __( 'Your plan already includes %s.', 'paywallproject' ), $level->name ), 409 );
		}
		// An ordinary level is an add-on only where the reader's plan offers
		// it ("Add-ons at checkout" on that plan).
		if ( ! $level->addon ) {
			$plan = ( new LevelRepository() )->find( $subscriber->level_id() );
			if ( ! $plan || ! in_array( $level->id, $plan->offer_levels, true ) || 'deleted' === $level->status ) {
				/* translators: %s: level name. */
				return new OperationException( 'ppaccess_addon_not_offered', sprintf( __( '%s cannot be added to your plan.', 'paywallproject' ), $level->name ), 409 );
			}
		}
		$row = self::row( $user_id, $level->id );
		if ( $row && ( $row->is_active() || ( $row->is_recurring() && in_array( $row->status, self::BILLABLE_STATUSES, true ) ) ) ) {
			/* translators: %s: add-on level name. */
			return new OperationException( 'ppaccess_addon_owned', sprintf( __( 'You already have %s. Manage it from your account.', 'paywallproject' ), $level->name ), 409 );
		}
		return null;
	}

	/**
	 * Whether a plan is a level, or lists it under "Already includes".
	 *
	 * @param int $plan_level_id Plan level.
	 * @param int $level_id      Level that might be included.
	 * @return bool
	 */
	public static function plan_includes( int $plan_level_id, int $level_id ): bool {
		if ( $plan_level_id <= 0 || $level_id <= 0 ) {
			return false;
		}
		return $plan_level_id === $level_id || in_array( $level_id, self::included_in_plan( $plan_level_id ), true );
	}

	/**
	 * The levels a plan lists under "Already includes".
	 *
	 * @param int $plan_level_id Plan level.
	 * @return int[]
	 */
	public static function included_in_plan( int $plan_level_id ): array {
		// Included levels are in the add-on index, so a site that uses none
		// pays one option read here, not a query per access check.
		if ( $plan_level_id <= 0 || array() === LevelRepository::addon_level_ids() ) {
			return array();
		}
		if ( ! array_key_exists( $plan_level_id, self::$includes ) ) {
			$plan                             = ( new LevelRepository() )->find( $plan_level_id );
			self::$includes[ $plan_level_id ] = $plan ? $plan->include_levels : array();
		}
		return self::$includes[ $plan_level_id ];
	}

	/**
	 * Refuse an add-on level wherever a main plan is set.
	 *
	 * @param Level|null $level The level about to become someone's plan.
	 * @return void
	 * @throws OperationException When the level is an add-on.
	 */
	public static function refuse_as_plan( ?Level $level ): void {
		if ( $level && $level->addon ) {
			/* translators: %s: add-on level name. */
			throw new OperationException( 'ppaccess_addon_not_plan', sprintf( __( '%s is an add-on. It is bought on top of a plan and cannot be the plan.', 'paywallproject' ), $level->name ), 409 );
		}
	}

	/**
	 * Make the row mirror a Stripe add-on subscription. A live subscription
	 * for an add-on whose row still bills another one is a duplicate: it is
	 * refunded and cancelled, and the row keeps the first.
	 *
	 * @param array<string,mixed> $subscription Stripe subscription, fresh from Stripe.
	 * @return bool False when the row could not be written, or Stripe could not be read for a duplicate.
	 */
	public function apply_subscription( array $subscription ): bool {
		return $this->settle( fn(): AddOnWrite => $this->write_subscription( $subscription ), (int) ( $subscription['metadata']['user_id'] ?? 0 ) );
	}

	/**
	 * One pass of apply_subscription() against the rows as they are now.
	 *
	 * @param array<string,mixed> $subscription Stripe subscription, fresh from Stripe.
	 * @return AddOnWrite
	 */
	private function write_subscription( array $subscription ): AddOnWrite {
		$subscription_id = (string) ( $subscription['id'] ?? '' );
		$claim           = $this->claim( $subscription, $subscription_id );
		if ( null === $claim ) {
			return AddOnWrite::Done;
		}
		list( $level, $user_id, $customer_id, $row ) = $claim;
		$state                                       = self::state_from_stripe( $subscription );
		if ( null === $state ) {
			return AddOnWrite::Done;
		}
		$live   = in_array( $state['status'], self::BILLABLE_STATUSES, true );
		$values = array(
			'status'          => $state['status'],
			'expires_at'      => $state['expires_at'],
			'subscription_id' => $subscription_id,
			'customer_id'     => $customer_id,
		);
		if ( null === $row ) {
			return $this->insert( $user_id, $level->id, $values );
		}
		if ( $row->subscription_id === $subscription_id ) {
			// Stripe subscriptions never leave canceled, so a live state for
			// an ended row is a stale event, not a revival.
			if ( in_array( $row->status, self::ENDED_STATUSES, true ) && ! in_array( $state['status'], self::ENDED_STATUSES, true ) ) {
				$this->logger->info( 'addon.stale_subscription_event', array( 'subscription_id' => $subscription_id ), $user_id );
				return AddOnWrite::Done;
			}
			return $this->update( $row, $values );
		}
		if ( ! $live ) {
			$this->logger->warning(
				'addon.other_subscription_ignored',
				array(
					'subscription_id'     => $subscription_id,
					'row_subscription_id' => $row->subscription_id,
				),
				$user_id
			);
			return AddOnWrite::Done;
		}
		if ( $row->is_recurring() && ! in_array( $row->status, self::ENDED_STATUSES, true ) ) {
			$ended = $this->ended_state_at_stripe( $row );
			if ( false === $ended ) {
				return AddOnWrite::Failed;
			}
			if ( null === $ended ) {
				return $this->retire_duplicate( $subscription, $row ) ? AddOnWrite::Done : AddOnWrite::Failed;
			}
		}
		return $this->update( $row, $values );
	}

	/**
	 * Make the row track a subscription the reader just paid for.
	 *
	 * @param array<string,mixed> $subscription Live Stripe subscription, fresh from Stripe.
	 * @param Level               $level        The add-on level.
	 * @return void
	 * @throws OperationException When Stripe could not be read, or another subscription already tracks the add-on.
	 */
	public function apply_purchase( array $subscription, Level $level ): void {
		if ( ! $this->apply_subscription( $subscription ) ) {
			throw new OperationException( 'ppaccess_addon_unconfirmed', __( 'Could not confirm the add-on. Please try again.', 'paywallproject' ), 502 );
		}
		if ( null === self::row_for_subscription( (string) ( $subscription['id'] ?? '' ) ) ) {
			/* translators: %s: add-on level name. */
			throw new OperationException( 'ppaccess_addon_owned', sprintf( __( 'You already have %s. Manage it from your account.', 'paywallproject' ), $level->name ), 409 );
		}
	}

	/**
	 * Cancel the reader's add-on subscriptions for a level that still wait
	 * for their first payment, so an abandoned attempt cannot complete later
	 * beside a new one. Cancelling an incomplete subscription voids its
	 * invoice.
	 *
	 * @param int    $user_id     Reader.
	 * @param int    $level_id    Add-on level.
	 * @param string $customer_id The reader's Stripe customer.
	 * @return void
	 */
	public function cancel_incomplete_attempts( int $user_id, int $level_id, string $customer_id ): void {
		$list = $this->stripe->request(
			'GET',
			'subscriptions',
			array(
				'customer' => $customer_id,
				'status'   => 'incomplete',
				'limit'    => 100,
			)
		);
		foreach ( $this->readers_objects( $list, $user_id, $level_id ) as $id ) {
			$response = $this->stripe->cancel_subscription( $id, false, 'ppaccess-addon-void-' . md5( home_url() . '|' . $id ) );
			$this->logger->info(
				'addon.incomplete_attempt_canceled',
				array(
					'subscription_id' => $id,
					'error'           => (string) ( $response['error']['message'] ?? '' ),
				),
				$user_id
			);
		}
	}

	/**
	 * Expire the reader's open Checkout Sessions for an add-on level, so an
	 * earlier session cannot be paid beside a new one.
	 *
	 * @param int    $user_id     Reader.
	 * @param int    $level_id    Add-on level.
	 * @param string $customer_id The reader's Stripe customer.
	 * @return void
	 */
	public function expire_open_sessions( int $user_id, int $level_id, string $customer_id ): void {
		$list = $this->stripe->request(
			'GET',
			'checkout/sessions',
			array(
				'customer' => $customer_id,
				'status'   => 'open',
				'limit'    => 100,
			)
		);
		foreach ( $this->readers_objects( $list, $user_id, $level_id ) as $id ) {
			$response = $this->stripe->request( 'POST', 'checkout/sessions/' . rawurlencode( $id ) . '/expire', array() );
			$this->logger->info(
				'addon.open_session_expired',
				array(
					'session_id' => $id,
					'error'      => (string) ( $response['error']['message'] ?? '' ),
				),
				$user_id
			);
		}
	}

	/**
	 * Reread a subscription from Stripe, then apply it.
	 *
	 * @param string $subscription_id Stripe subscription id.
	 * @return bool False when Stripe could not be read, so the caller can retry.
	 */
	public function sync_subscription( string $subscription_id ): bool {
		$subscription = $this->stripe->retrieve_subscription( $subscription_id );
		if ( 'resource_missing' === ( $subscription['error']['code'] ?? '' ) ) {
			$row = self::row_for_subscription( $subscription_id );
			if ( $row && ! in_array( $row->status, self::ENDED_STATUSES, true ) ) {
				// Lost means the row moved on to another subscription, so
				// there is nothing left to end.
				return AddOnWrite::Failed !== $this->update(
					$row,
					array(
						'status'     => Subscriber::STATUS_CANCELED,
						'expires_at' => time(),
					)
				);
			}
			return true;
		}
		if ( ! empty( $subscription['error'] ) || empty( $subscription['id'] ) ) {
			return false;
		}
		return $this->apply_subscription( $subscription );
	}

	/**
	 * Grant or renew a one-time add-on from a paid PaymentIntent.
	 *
	 * @param array<string,mixed> $payment_intent Stripe PaymentIntent.
	 * @return bool False only when the row could not be written.
	 */
	public function apply_one_time( array $payment_intent ): bool {
		// A bank debit that is still clearing grants too; a failure takes it back.
		if ( ! in_array( (string) ( $payment_intent['status'] ?? '' ), array( 'succeeded', 'processing' ), true ) ) {
			return true;
		}
		return $this->settle( fn(): AddOnWrite => $this->write_one_time( $payment_intent ), (int) ( $payment_intent['metadata']['user_id'] ?? 0 ) );
	}

	/**
	 * One pass of apply_one_time() against the rows as they are now.
	 *
	 * @param array<string,mixed> $payment_intent Succeeded Stripe PaymentIntent.
	 * @return AddOnWrite
	 */
	private function write_one_time( array $payment_intent ): AddOnWrite {
		$claim = $this->claim( $payment_intent, '' );
		if ( null === $claim ) {
			return AddOnWrite::Done;
		}
		list( $level, $user_id, $customer_id, $row ) = $claim;
		$paid_at                                     = (int) ( $payment_intent['created'] ?? 0 );
		if ( $paid_at <= 0 ) {
			$paid_at = time();
		}
		$values = array(
			'status'          => Subscriber::STATUS_ACTIVE,
			'expires_at'      => self::expiry_after( $level, $paid_at ),
			'subscription_id' => '',
			'customer_id'     => $customer_id,
		);
		if ( null === $row ) {
			return $this->insert( $user_id, $level->id, $values );
		}
		if ( $row->is_recurring() && in_array( $row->status, self::BILLABLE_STATUSES, true ) ) {
			$this->logger->warning( 'addon.one_time_over_subscription', array( 'payment_intent' => (string) ( $payment_intent['id'] ?? '' ) ), $user_id );
			return AddOnWrite::Done;
		}
		if ( ! self::moves_forward( $values['expires_at'], $row->expires_at ) ) {
			return AddOnWrite::Done;
		}
		return $this->update( $row, $values );
	}

	/**
	 * Run a write until it lands or fails. A write that lost to another
	 * writer reads the rows again and decides again, a bounded number of
	 * times; past that the caller retries later.
	 *
	 * @param callable(): AddOnWrite $write   One pass of the decision.
	 * @param int                    $user_id Reader, for the log.
	 * @return bool
	 */
	private function settle( callable $write, int $user_id ): bool {
		for ( $attempt = 1; $attempt <= 3; $attempt++ ) {
			$outcome = $write();
			if ( AddOnWrite::Lost !== $outcome ) {
				return AddOnWrite::Done === $outcome;
			}
			self::forget();
		}
		$this->logger->error( 'addon.write_contended', array( 'attempts' => 3 ), $user_id > 0 ? $user_id : null );
		return false;
	}

	/**
	 * Whether a webhook event could be an add-on's at all, without asking
	 * Stripe. False is final; true means claims_event() must decide.
	 *
	 * @param string              $type          Event type.
	 * @param array<string,mixed> $stripe_object The event's object.
	 * @return bool
	 */
	public static function may_claim( string $type, array $stripe_object ): bool {
		if ( 'charge.refunded' === $type ) {
			return false;
		}
		return self::is_addon_object( $stripe_object ) || array() !== LevelRepository::addon_level_ids();
	}

	/**
	 * Whether a webhook event is an add-on's. Null means Stripe could not be
	 * read, so the event must be retried.
	 *
	 * @param string              $type          Event type.
	 * @param array<string,mixed> $stripe_object The event's object.
	 * @return bool|null
	 */
	public function claims_event( string $type, array $stripe_object ): ?bool {
		if ( ! self::may_claim( $type, $stripe_object ) ) {
			return false;
		}
		if ( self::is_addon_object( $stripe_object ) ) {
			return true;
		}
		$is_invoice = str_starts_with( $type, 'invoice.' );
		if ( ! $is_invoice && ! str_starts_with( $type, 'customer.subscription.' ) ) {
			return false;
		}
		$subscription_id = $is_invoice ? self::invoice_subscription_id( $stripe_object ) : (string) ( $stripe_object['id'] ?? '' );
		if ( '' === $subscription_id ) {
			return false;
		}
		if ( null !== self::row_for_subscription( $subscription_id ) ) {
			return true;
		}
		if ( ! $is_invoice || self::invoice_carries_subscription_metadata( $stripe_object ) ) {
			return false;
		}
		$subscription = $this->stripe->retrieve_subscription( $subscription_id );
		if ( 'resource_missing' === ( $subscription['error']['code'] ?? '' ) ) {
			return false;
		}
		if ( ! empty( $subscription['error'] ) || empty( $subscription['id'] ) ) {
			return null;
		}
		return self::is_addon_object( $subscription );
	}

	/**
	 * Apply an add-on's webhook event.
	 *
	 * @param string              $type          Event type.
	 * @param array<string,mixed> $stripe_object The event's object.
	 * @return bool False when Stripe could not be read, so the event is retried.
	 */
	public function handle_event( string $type, array $stripe_object ): bool {
		switch ( $type ) {
			case 'checkout.session.completed':
				return $this->on_session_completed( $stripe_object );
			case 'customer.subscription.created':
			case 'customer.subscription.updated':
			case 'customer.subscription.deleted':
				return $this->sync_subscription( (string) ( $stripe_object['id'] ?? '' ) );
			case 'invoice.payment_succeeded':
				return $this->on_invoice_paid( $stripe_object );
			case 'invoice.payment_failed':
				return $this->on_invoice_failed( $stripe_object );
			case 'payment_intent.succeeded':
				return $this->on_payment_succeeded( $stripe_object );
			case 'payment_intent.payment_failed':
				return $this->on_one_time_failed( $stripe_object );
		}
		return true;
	}

	/**
	 * Stop a reader's own add-on at the end of its paid period.
	 *
	 * @param int          $user_id  Reader.
	 * @param int          $addon_id Row id.
	 * @param ActorContext $actor    Who is cancelling.
	 * @return AddOn The row after the cancel.
	 * @throws OperationException When the row is not the reader's, does not renew, has ended, or Stripe refuses.
	 */
	public function cancel( int $user_id, int $addon_id, ActorContext $actor ): AddOn {
		$row = self::row_by_id( $user_id, $addon_id );
		if ( null === $row ) {
			throw new OperationException( 'ppaccess_addon_not_found', __( 'Add-on not found.', 'paywallproject' ), 404 );
		}
		if ( ! $row->is_recurring() ) {
			throw new OperationException( 'ppaccess_addon_not_recurring', __( 'This add-on does not renew, so there is nothing to cancel.', 'paywallproject' ), 409 );
		}
		if ( Subscriber::STATUS_PENDING_CANCEL === $row->status ) {
			return $row;
		}
		if ( ! $row->can_cancel() ) {
			throw new OperationException( 'ppaccess_addon_ended', __( 'This add-on has already ended.', 'paywallproject' ), 409 );
		}
		if ( '' !== $row->subscription_id && ctype_digit( $row->subscription_id ) ) {
			$anet     = new \PaywallProjectAccess\Gateways\AuthorizeNet\AuthorizeNetGateway( new \PaywallProjectAccess\Support\Settings() );
			$response = $anet->cancel_subscription( $row->subscription_id, true );
			if ( ! empty( $response['error'] ) ) {
				throw new OperationException( 'ppaccess_addon_cancel_failed', (string) ( $response['error']['message'] ?? __( 'Could not cancel the add-on. Please try again.', 'paywallproject' ) ), 502 );
			}
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table update.
			$wpdb->update(
				$wpdb->prefix . \PaywallProjectAccess\Database\TableRegistry::ADDONS,
				array( 'status' => Subscriber::STATUS_PENDING_CANCEL ),
				array( 'id' => $row->id ),
				array( '%s' ),
				array( '%d' )
			);
			return self::row_by_id( $user_id, $addon_id ) ?? $row;
		}
		// A fresh key each time: cancel, resume and cancel again in one
		// period must each reach Stripe, not replay the first answer.
		$response = $this->stripe->cancel_subscription( $row->subscription_id, true, 'ppaccess-addon-cancel-' . md5( home_url() . '|' . $row->id . '|' . $row->subscription_id . '|' . wp_generate_uuid4() ) );
		if ( ! empty( $response['error'] ) || empty( $response['id'] ) ) {
			$this->logger->error(
				'addon.cancel_failed',
				array(
					'addon_id' => $row->id,
					'message'  => (string) ( $response['error']['message'] ?? '' ),
				),
				$user_id
			);
			throw new OperationException( 'ppaccess_addon_cancel_failed', __( 'Could not cancel the add-on. Please try again.', 'paywallproject' ), 502 );
		}
		$this->apply_subscription( $response );
		$this->logger->info(
			'addon.canceled',
			array(
				'addon_id'        => $row->id,
				'subscription_id' => $row->subscription_id,
				'channel'         => $actor->channel,
			),
			$user_id
		);
		return self::row_by_id( $user_id, $addon_id ) ?? $row;
	}

	/**
	 * Start a cancelled-at-period-end add-on renewing again.
	 *
	 * @param int          $user_id  Reader.
	 * @param int          $addon_id Row id.
	 * @param ActorContext $actor    Who is resuming.
	 * @return AddOn The row after the resume.
	 * @throws OperationException When the row is not the reader's, is not waiting to end, or Stripe refuses.
	 */
	public function resume( int $user_id, int $addon_id, ActorContext $actor ): AddOn {
		$row = self::row_by_id( $user_id, $addon_id );
		if ( null === $row ) {
			throw new OperationException( 'ppaccess_addon_not_found', __( 'Add-on not found.', 'paywallproject' ), 404 );
		}
		if ( ! $row->is_recurring() || Subscriber::STATUS_PENDING_CANCEL !== $row->status ) {
			throw new OperationException( 'ppaccess_addon_not_resumable', __( 'Only an add-on set to end at the close of its period can be resumed.', 'paywallproject' ), 409 );
		}
		if ( '' !== $row->subscription_id && ctype_digit( $row->subscription_id ) ) {
			$level       = $this->levels->find( $row->level_id );
			$customer_id = (string) get_user_meta( $user_id, Subscriber::META_CUSTOMER_ID, true );
			$profile_id  = (string) get_user_meta( $user_id, \PaywallProjectAccess\Gateways\AuthorizeNet\AuthorizeNetGateway::META_PAYMENT_PROFILE_ID, true );
			if ( ! $level || '' === $customer_id || '' === $profile_id ) {
				throw new OperationException( 'ppaccess_addon_resume_failed', __( 'Could not resume the add-on. Please try again.', 'paywallproject' ), 409 );
			}
			$anet     = new \PaywallProjectAccess\Gateways\AuthorizeNet\AuthorizeNetGateway( new \PaywallProjectAccess\Support\Settings() );
			$interval = \PaywallProjectAccess\Gateways\AuthorizeNet\AuthorizeNetGateway::arb_interval_for_level( $level );
			$start_ts = max( time() + DAY_IN_SECONDS, (int) $row->expires_at );
			$arb      = $anet->create_subscription(
				$customer_id,
				$profile_id,
				array(
					'name'            => $level->name,
					'amount_cents'    => (int) round( (float) $level->price * 100 ),
					'interval_length' => $interval['length'],
					'interval_unit'   => $interval['unit'],
					'start_date'      => gmdate( 'Y-m-d', $start_ts ),
					'invoice_number'  => 'ADD-' . $user_id . '-' . $level->id,
					'description'     => sprintf( '%s - Add-on: %s', get_bloginfo( 'name' ), $level->name ),
				)
			);
			if ( ! empty( $arb['error'] ) || empty( $arb['id'] ) ) {
				throw new OperationException( 'ppaccess_addon_resume_failed', __( 'Could not resume the add-on. Please try again.', 'paywallproject' ), 502 );
			}
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table update.
			$saved = $wpdb->update(
				$wpdb->prefix . \PaywallProjectAccess\Database\TableRegistry::ADDONS,
				array(
					'subscription_id' => (string) $arb['id'],
					'status'          => Subscriber::STATUS_ACTIVE,
					'updated_at'      => current_time( 'mysql', true ),
				),
				array( 'id' => $row->id ),
				array( '%s', '%s', '%s' ),
				array( '%d' )
			);
			if ( false === $saved || 0 === $saved ) {
				$anet->cancel_subscription( (string) $arb['id'], false );
				throw new OperationException( 'ppaccess_addon_resume_failed', __( 'Could not resume the add-on. Please try again.', 'paywallproject' ), 500 );
			}
			$this->logger->info(
				'addon.resumed',
				array(
					'addon_id' => $row->id,
					'channel'  => $actor->channel,
				),
				$user_id
			);
			return self::row_by_id( $user_id, $addon_id ) ?? $row;
		}
		$response = $this->stripe->resume_subscription( $row->subscription_id, 'ppaccess-addon-resume-' . md5( home_url() . '|' . $row->id . '|' . $row->subscription_id . '|' . wp_generate_uuid4() ) );
		if ( ! empty( $response['error'] ) || empty( $response['id'] ) ) {
			throw new OperationException( 'ppaccess_addon_resume_failed', __( 'Could not resume the add-on. Please try again.', 'paywallproject' ), 502 );
		}
		$this->apply_subscription( $response );
		$this->logger->info(
			'addon.resumed',
			array(
				'addon_id' => $row->id,
				'channel'  => $actor->channel,
			),
			$user_id
		);
		return self::row_by_id( $user_id, $addon_id ) ?? $row;
	}

	/**
	 * Start every add-on that was set to end renewing again, for a reader
	 * who resumed their plan and asked to keep them. One Stripe refuses is
	 * logged and left as it is.
	 *
	 * @param int          $user_id Reader.
	 * @param ActorContext $actor   Who asked.
	 * @return int How many were resumed.
	 */
	public function resume_all( int $user_id, ActorContext $actor ): int {
		$count = 0;
		foreach ( self::for_user( $user_id ) as $row ) {
			if ( ! $row->is_recurring() || Subscriber::STATUS_PENDING_CANCEL !== $row->status ) {
				continue;
			}
			try {
				$this->resume( $user_id, $row->id, $actor );
				++$count;
			} catch ( OperationException $e ) {
				$this->logger->error( 'addon.resume_with_plan_failed', array( 'addon_id' => $row->id ), $user_id );
			}
		}
		return $count;
	}

	/**
	 * Stop every renewing add-on at the end of its paid period, for a reader
	 * who asked to cancel them along with their plan. One that Stripe
	 * refuses is logged and left as it is.
	 *
	 * @param int          $user_id Reader.
	 * @param ActorContext $actor   Who asked.
	 * @return int How many were set to end.
	 */
	public function cancel_all( int $user_id, ActorContext $actor ): int {
		$count = 0;
		foreach ( self::for_user( $user_id ) as $row ) {
			if ( ! $row->can_cancel() ) {
				continue;
			}
			try {
				$this->cancel( $user_id, $row->id, $actor );
				++$count;
			} catch ( OperationException $e ) {
				$this->logger->error( 'addon.cancel_with_plan_failed', array( 'addon_id' => $row->id ), $user_id );
			}
		}
		return $count;
	}

	/**
	 * Stop paying for the add-ons a reader's new plan already includes, or
	 * that are the new plan itself: now with the unused time credited, or at
	 * the end of the period paid for.
	 *
	 * @param int  $user_id       Reader.
	 * @param int  $plan_level_id The plan they are now on.
	 * @param bool $credit        End them now and credit the unused time (a prorated plan change).
	 * @return int How many add-ons were ended or set to end.
	 */
	public function end_included_in( int $user_id, int $plan_level_id, bool $credit = false ): int {
		$count = 0;
		$plan  = $this->levels->find( $plan_level_id );
		foreach ( self::for_user( $user_id ) as $row ) {
			// One already set to end still gets the credit on a prorated move:
			// Stripe's webhook for the same change can set it to end at the
			// period end a moment before this runs.
			$ending = Subscriber::STATUS_PENDING_CANCEL === $row->status;
			if ( ! $row->is_recurring() || ( ! $row->can_cancel() && ! $ending ) || ( $ending && ! $credit ) ) {
				continue;
			}
			// Moving to the add-on's own level, or a plan that includes it.
			if ( $row->level_id !== $plan_level_id && ! in_array( $row->level_id, $plan ? $plan->include_levels : array(), true ) ) {
				continue;
			}
			// A renewal it still owes: end it now and void that invoice, so the
			// reader is not charged for what the plan now covers, nor credited
			// for time they never paid for.
			if ( Subscriber::STATUS_PAST_DUE === $row->status && $this->end_unpaid( $user_id, $row ) ) {
				++$count;
				continue;
			}
			if ( $credit && $this->end_with_credit( $user_id, $row ) ) {
				++$count;
				continue;
			}
			if ( $ending ) {
				continue;
			}
			try {
				$this->cancel( $user_id, $row->id, ActorContext::webhook( 'addon_included_in_plan' ) );
				++$count;
			} catch ( OperationException $e ) {
				$this->logger->error( 'addon.end_included_failed', array( 'addon_id' => $row->id ), $user_id );
			}
		}
		return $count;
	}

	/**
	 * End a past-due add-on now, for a move to a plan that includes it, and
	 * void the renewal it still owes.
	 *
	 * @param int   $user_id Reader.
	 * @param AddOn $row     Add-on.
	 * @return bool False when Stripe refused, so the caller can fall back.
	 */
	private function end_unpaid( int $user_id, AddOn $row ): bool {
		$response = $this->stripe->cancel_subscription( $row->subscription_id, false, 'ppaccess-addon-included-unpaid-' . md5( home_url() . '|' . $row->id . '|' . $row->subscription_id ) );
		if ( ! empty( $response['error'] ) || empty( $response['id'] ) ) {
			$this->logger->error(
				'addon.end_unpaid_failed',
				array(
					'addon_id' => $row->id,
					'message'  => (string) ( $response['error']['message'] ?? '' ),
				),
				$user_id
			);
			return false;
		}
		$invoice = $response['latest_invoice'] ?? '';
		$invoice = is_array( $invoice ) ? (string) ( $invoice['id'] ?? '' ) : (string) $invoice;
		if ( '' !== $invoice ) {
			// Only an open invoice can be voided; Stripe refuses a paid one,
			// which needs nothing anyway.
			$this->stripe->request( 'POST', 'invoices/' . rawurlencode( $invoice ) . '/void', array(), 'ppaccess-addon-unpaid-void-' . md5( home_url() . '|' . $invoice ) );
		}
		$this->apply_subscription( $response );
		$this->logger->info(
			'addon.ended_included_unpaid',
			array(
				'addon_id'        => $row->id,
				'subscription_id' => $row->subscription_id,
				'invoice'         => $invoice,
			),
			$user_id
		);
		return true;
	}

	/**
	 * End an add-on now and credit its unused time, for a prorated move to a
	 * plan that includes it.
	 *
	 * @param int   $user_id Reader.
	 * @param AddOn $row     Add-on.
	 * @return bool False when Stripe refused, so the caller can fall back.
	 */
	private function end_with_credit( int $user_id, AddOn $row ): bool {
		$response = $this->stripe->cancel_subscription_with_credit( $row->subscription_id, 'ppaccess-addon-included-credit-' . md5( home_url() . '|' . $row->id . '|' . $row->subscription_id ) );
		if ( ! empty( $response['error'] ) || empty( $response['id'] ) ) {
			$this->logger->error(
				'addon.end_included_credit_failed',
				array(
					'addon_id' => $row->id,
					'message'  => (string) ( $response['error']['message'] ?? '' ),
				),
				$user_id
			);
			return false;
		}
		$this->apply_subscription( $response );
		// Stripe leaves the credit invoice as a draft for about an hour;
		// finalize it now so the credit is on the reader's balance at once.
		$invoice = $response['latest_invoice'] ?? '';
		$invoice = is_array( $invoice ) ? (string) ( $invoice['id'] ?? '' ) : (string) $invoice;
		if ( '' !== $invoice ) {
			$this->stripe->request( 'POST', 'invoices/' . rawurlencode( $invoice ) . '/finalize', array(), 'ppaccess-addon-credit-finalize-' . md5( home_url() . '|' . $invoice ) );
		}
		$this->logger->info(
			'addon.ended_included_with_credit',
			array(
				'addon_id'        => $row->id,
				'subscription_id' => $row->subscription_id,
			),
			$user_id
		);
		return true;
	}

	/**
	 * A completed Checkout Session.
	 *
	 * @param array<string,mixed> $session Checkout Session.
	 * @return bool False when Stripe could not be read.
	 */
	private function on_session_completed( array $session ): bool {
		$subscription_id = self::id_of( $session['subscription'] ?? '' );
		if ( '' !== $subscription_id ) {
			return $this->sync_subscription( $subscription_id );
		}
		$payment_intent_id = self::id_of( $session['payment_intent'] ?? '' );
		if ( '' === $payment_intent_id ) {
			return true;
		}
		$payment_intent = $this->stripe->request( 'GET', 'payment_intents/' . rawurlencode( $payment_intent_id ), array() );
		if ( ! empty( $payment_intent['error'] ) || empty( $payment_intent['id'] ) ) {
			return false;
		}
		return $this->on_payment_succeeded( $payment_intent );
	}

	/**
	 * A one-time add-on's bank debit failed after it was granted.
	 *
	 * @param array<string,mixed> $payment_intent PaymentIntent.
	 * @return bool
	 */
	private function on_one_time_failed( array $payment_intent ): bool {
		$owner = $this->owner_of( $payment_intent );
		if ( null === $owner || 'one_time' !== (string) ( $payment_intent['metadata']['type'] ?? '' ) ) {
			return true;
		}
		list( $level, $user_id ) = $owner;
		$row                     = self::row( $user_id, $level->id );
		if ( null !== $row && ! $row->is_recurring() && $row->is_active() ) {
			// The bank debit that granted it bounced.
			$this->update(
				$row,
				array(
					'status'     => Subscriber::STATUS_EXPIRED,
					'expires_at' => time(),
				)
			);
			self::forget( $user_id );
		}
		return true;
	}

	/**
	 * A paid PaymentIntent: grant, then write the ledger row once.
	 *
	 * @param array<string,mixed> $payment_intent PaymentIntent.
	 * @return bool False when the row could not be written.
	 */
	private function on_payment_succeeded( array $payment_intent ): bool {
		if ( ! $this->apply_one_time( $payment_intent ) ) {
			return false;
		}
		$owner = $this->owner_of( $payment_intent );
		if ( null === $owner || 'succeeded' !== (string) ( $payment_intent['status'] ?? '' ) ) {
			return true;
		}
		list( $level, $user_id ) = $owner;
		$this->record_payment(
			$user_id,
			$level,
			(string) ( $payment_intent['id'] ?? '' ),
			isset( $payment_intent['amount'] ) ? (float) $payment_intent['amount'] / 100 : (float) $level->price,
			(string) ( $payment_intent['currency'] ?? $level->currency ),
			array(
				'source'         => 'one_time',
				'payment_intent' => (string) ( $payment_intent['id'] ?? '' ),
			),
			(int) ( $payment_intent['metadata']['coupon_id'] ?? 0 )
		);
		return true;
	}

	/**
	 * A paid invoice: refresh the row from Stripe, then write the ledger row
	 * once per PaymentIntent.
	 *
	 * @param array<string,mixed> $invoice Invoice.
	 * @return bool False when Stripe could not be read.
	 */
	private function on_invoice_paid( array $invoice ): bool {
		$subscription_id = self::invoice_subscription_id( $invoice );
		if ( ! $this->sync_subscription( $subscription_id ) ) {
			return false;
		}
		$owner = $this->owner_of_subscription( $subscription_id );
		if ( null === $owner ) {
			return true;
		}
		list( $level, $user_id ) = $owner;
		// A bank payment that kept access while it cleared has cleared.
		BankPaymentGrace::clear( $user_id, $subscription_id );
		$this->record_payment(
			$user_id,
			$level,
			$this->invoice_payment_intent_id( $invoice ),
			isset( $invoice['amount_paid'] ) ? (float) $invoice['amount_paid'] / 100 : 0.0,
			(string) ( $invoice['currency'] ?? $level->currency ),
			array(
				'source'          => 'subscription',
				'subscription_id' => $subscription_id,
				'invoice_id'      => (string) ( $invoice['id'] ?? '' ),
				'billing_reason'  => (string) ( $invoice['billing_reason'] ?? '' ),
			),
			// Only the first invoice redeems the coupon; renewals reuse it.
			'subscription_create' === (string) ( $invoice['billing_reason'] ?? '' ) ? (int) ( $invoice['parent']['subscription_details']['metadata']['coupon_id'] ?? $invoice['subscription_details']['metadata']['coupon_id'] ?? 0 ) : 0
		);
		return true;
	}

	/**
	 * A failed invoice: refresh the row from Stripe, then write one failed
	 * ledger row per attempt.
	 *
	 * @param array<string,mixed> $invoice Invoice.
	 * @return bool False when Stripe could not be read.
	 */
	private function on_invoice_failed( array $invoice ): bool {
		$subscription_id = self::invoice_subscription_id( $invoice );
		if ( ! $this->sync_subscription( $subscription_id ) ) {
			return false;
		}
		$owner = $this->owner_of_subscription( $subscription_id );
		if ( null === $owner ) {
			return true;
		}
		list( $level, $user_id ) = $owner;
		$this->transactions->record(
			array(
				'user_id'            => $user_id,
				'level_id'           => $level->id,
				'gateway'            => 'stripe',
				'gateway_txn_id'     => null,
				'gateway_session_id' => (string) ( $invoice['id'] ?? '' ),
				'amount'             => isset( $invoice['amount_due'] ) ? (float) $invoice['amount_due'] / 100 : 0.0,
				'currency'           => strtoupper( (string) ( $invoice['currency'] ?? $level->currency ) ),
				'status'             => 'failed',
				'metadata'           => array(
					'source'               => 'invoice_payment_failed',
					'invoice_id'           => (string) ( $invoice['id'] ?? '' ),
					'attempt_count'        => (int) ( $invoice['attempt_count'] ?? 0 ),
					'next_payment_attempt' => (int) ( $invoice['next_payment_attempt'] ?? 0 ),
					'billing_reason'       => (string) ( $invoice['billing_reason'] ?? '' ),
					'addon'                => 1,
					'invoice'              => $invoice,
				),
			)
		);
		/** Same notice as a plan's failed renewal, so Slack and other listeners see add-ons too. */
		do_action( 'ppaccess_payment_failed', $user_id, $invoice + array( 'ppaccess_addon_level_id' => $level->id ) );
		return true;
	}

	/**
	 * Write a succeeded ledger row once per PaymentIntent, for what Stripe
	 * charged.
	 *
	 * @param int                 $user_id        Reader.
	 * @param Level               $level          The add-on level.
	 * @param string              $transaction_id PaymentIntent id.
	 * @param float               $amount         Amount paid.
	 * @param string              $currency       Currency code.
	 * @param array<string,mixed> $metadata       Row metadata; 'addon' is added.
	 * @param int                 $coupon_id      Coupon this payment redeemed, counted once with the row.
	 * @return void
	 */
	public function record_payment( int $user_id, Level $level, string $transaction_id, float $amount, string $currency, array $metadata, int $coupon_id = 0 ): void {
		// A $0 invoice (a trial start) charged nothing; the first charged
		// invoice is the first payment.
		if ( $amount <= 0 ) {
			return;
		}
		if ( '' !== $transaction_id && null !== $this->transactions->find_by_gateway_txn( 'stripe', $transaction_id ) ) {
			return;
		}
		// The ledger row is written once per payment, so the coupon that paid
		// for a purchase is counted once, by whichever path records it first.
		if ( $coupon_id > 0 ) {
			$metadata['coupon_id'] = $coupon_id;
			( new CouponRepository() )->increment_redemptions( $coupon_id );
		}
		$this->transactions->record(
			array(
				'user_id'        => $user_id,
				'level_id'       => $level->id,
				'gateway'        => 'stripe',
				'gateway_txn_id' => '' !== $transaction_id ? $transaction_id : null,
				'amount'         => $amount,
				'currency'       => strtoupper( $currency ),
				'status'         => 'succeeded',
				'metadata'       => $metadata + array( 'addon' => 1 ),
			)
		);
	}

	/**
	 * The level and reader a one-time PaymentIntent paid for, once its row
	 * exists on this site's customer; null for anything else.
	 *
	 * @param array<string,mixed> $payment_intent PaymentIntent.
	 * @return array{0:Level,1:int}|null
	 */
	private function owner_of( array $payment_intent ): ?array {
		$level_id = self::marker( $payment_intent );
		$user_id  = (int) ( $payment_intent['metadata']['user_id'] ?? 0 );
		$row      = $level_id > 0 && $user_id > 0 ? self::row( $user_id, $level_id ) : null;
		if ( null === $row || self::customer_of( $payment_intent ) !== $row->customer_id ) {
			return null;
		}
		$level = $this->levels->find( $level_id );
		return $level ? array( $level, $user_id ) : null;
	}

	/**
	 * The level and reader behind an add-on subscription's row.
	 *
	 * @param string $subscription_id Stripe subscription id.
	 * @return array{0:Level,1:int}|null
	 */
	private function owner_of_subscription( string $subscription_id ): ?array {
		$row   = '' !== $subscription_id ? self::row_for_subscription( $subscription_id ) : null;
		$level = $row ? $this->levels->find( $row->level_id ) : null;
		return $row && $level ? array( $level, $row->user_id ) : null;
	}

	/**
	 * The subscription an invoice bills, in either shape Stripe sends it.
	 *
	 * @param array<string,mixed> $invoice Invoice.
	 * @return string
	 */
	private static function invoice_subscription_id( array $invoice ): string {
		return self::id_of( $invoice['parent']['subscription_details']['subscription'] ?? $invoice['subscription'] ?? '' );
	}

	/**
	 * Whether an invoice payload carries its subscription's metadata at all.
	 *
	 * @param array<string,mixed> $invoice Invoice.
	 * @return bool
	 */
	private static function invoice_carries_subscription_metadata( array $invoice ): bool {
		return is_array( $invoice['parent']['subscription_details']['metadata'] ?? $invoice['subscription_details']['metadata'] ?? null );
	}

	/**
	 * The PaymentIntent an invoice was paid with, across Stripe API versions,
	 * falling back to the invoice id so the ledger row still has a key to
	 * dedupe on. The refund path uses charged_payment(), which never falls
	 * back.
	 *
	 * @param array<string,mixed> $invoice Invoice.
	 * @return string
	 */
	private function invoice_payment_intent_id( array $invoice ): string {
		$id = self::embedded_payment( $invoice );
		if ( '' === $id && '' !== (string) ( $invoice['id'] ?? '' ) ) {
			$fresh = $this->stripe->retrieve_invoice( (string) $invoice['id'] );
			$id    = empty( $fresh['error'] ) ? self::embedded_payment( $fresh ) : '';
		}
		return '' !== $id ? $id : (string) ( $invoice['id'] ?? '' );
	}

	/**
	 * The PaymentIntent an invoice payload names, in either shape Stripe
	 * sends it, or '' when it names none.
	 *
	 * @param array<string,mixed> $invoice Invoice.
	 * @return string
	 */
	private static function embedded_payment( array $invoice ): string {
		$id = self::id_of( $invoice['payment_intent'] ?? '' );
		foreach ( '' === $id && is_array( $invoice['payments']['data'] ?? null ) ? $invoice['payments']['data'] : array() as $payment ) {
			$id = self::id_of( $payment['payment']['payment_intent'] ?? '' );
			if ( '' !== $id ) {
				break;
			}
		}
		return $id;
	}

	/**
	 * A Stripe id, whether the field holds the id or the expanded object.
	 *
	 * @param mixed $value Field value.
	 * @return string
	 */
	private static function id_of( mixed $value ): string {
		if ( is_array( $value ) ) {
			$value = $value['id'] ?? '';
		}
		return is_string( $value ) ? $value : '';
	}

	/**
	 * The ids in a Stripe list that carry this reader's marker for a level.
	 *
	 * @param array<string,mixed> $page     Stripe list response.
	 * @param int                 $user_id  Reader.
	 * @param int                 $level_id Add-on level.
	 * @return string[]
	 */
	private static function readers_objects( array $page, int $user_id, int $level_id ): array {
		$ids = array();
		foreach ( (array) ( $page['data'] ?? array() ) as $stripe_object ) {
			if ( is_array( $stripe_object ) && self::marker( $stripe_object ) === $level_id && (int) ( $stripe_object['metadata']['user_id'] ?? 0 ) === $user_id && '' !== (string) ( $stripe_object['id'] ?? '' ) ) {
				$ids[] = (string) $stripe_object['id'];
			}
		}
		return $ids;
	}

	/**
	 * What a row's own subscription has become at Stripe: its ended state
	 * when it is over (canceled, expired, or gone), null while it still
	 * bills, false when Stripe could not be read.
	 *
	 * @param AddOn $row The row.
	 * @return array{status:string,expires_at:int}|null|false
	 */
	private function ended_state_at_stripe( AddOn $row ): array|null|false {
		$own = $this->stripe->retrieve_subscription( $row->subscription_id );
		if ( 'resource_missing' === ( $own['error']['code'] ?? '' ) ) {
			return array(
				'status'     => Subscriber::STATUS_CANCELED,
				'expires_at' => time(),
			);
		}
		if ( ! empty( $own['error'] ) || empty( $own['id'] ) ) {
			return false;
		}
		$state = self::state_from_stripe( $own );
		return null !== $state && in_array( $state['status'], self::ENDED_STATUSES, true ) ? $state : null;
	}

	/**
	 * A second live subscription for an add-on the row already tracks:
	 * refund what it charged, then cancel it now. Both calls carry a key
	 * from its id, so a retry after a failure repeats them without a
	 * second refund. A key another delivery still holds is a failure like
	 * any other: that delivery may yet fail, so only a retry can say the
	 * work is done. The row is not touched.
	 *
	 * @param array<string,mixed> $subscription The duplicate, as Stripe sent it.
	 * @param AddOn               $row          The row it would have doubled.
	 * @return bool False when Stripe could not be read or written, so the caller retries.
	 */
	private function retire_duplicate( array $subscription, AddOn $row ): bool {
		$id      = (string) ( $subscription['id'] ?? '' );
		$key     = md5( home_url() . '|' . $id );
		$payment = $this->charged_payment( $subscription );
		if ( null === $payment ) {
			return false;
		}
		$still = $this->still_duplicate( $id, $row );
		if ( null !== $still ) {
			return $still;
		}
		$refund = '';
		if ( '' !== $payment ) {
			$response = $this->stripe->create_refund( $payment, null, 'duplicate', 'ppaccess-addon-dup-refund-' . $key, array( 'ppaccess_addon_duplicate_of' => $row->subscription_id ) );
			if ( 'charge_already_refunded' === (string) ( $response['error']['code'] ?? '' ) ) {
				// An earlier attempt refunded it and then failed to cancel.
				$this->logger->info( 'addon.duplicate_already_refunded', array( 'subscription_id' => $id ), $row->user_id );
			} elseif ( ! empty( $response['error'] ) || empty( $response['id'] ) || ! in_array( (string) ( $response['status'] ?? '' ), self::REFUND_DONE, true ) ) {
				$this->logger->error(
					'addon.duplicate_refund_failed',
					array(
						'subscription_id' => $id,
						'payment_intent'  => $payment,
						'refund_status'   => (string) ( $response['status'] ?? '' ),
						'message'         => (string) ( $response['error']['message'] ?? '' ),
					),
					$row->user_id
				);
				return false;
			} else {
				$refund = (string) $response['id'];
			}
		}
		$still = $this->still_duplicate( $id, $row );
		if ( null !== $still ) {
			return $still;
		}
		$canceled = $this->stripe->cancel_subscription( $id, false, 'ppaccess-addon-dup-cancel-' . $key );
		if ( 'resource_missing' === (string) ( $canceled['error']['code'] ?? '' ) ) {
			$canceled = array( 'id' => $id );
		}
		if ( ! empty( $canceled['error'] ) || empty( $canceled['id'] ) ) {
			$this->logger->error(
				'addon.duplicate_cancel_failed',
				array(
					'subscription_id' => $id,
					'message'         => (string) ( $canceled['error']['message'] ?? '' ),
				),
				$row->user_id
			);
			return false;
		}
		$this->logger->warning(
			'addon.duplicate_subscription_canceled',
			array(
				'subscription_id'     => $id,
				'row_subscription_id' => $row->subscription_id,
				'payment_intent'      => $payment,
				'refund'              => $refund,
			),
			$row->user_id
		);
		return true;
	}

	/**
	 * Whether a subscription is still a duplicate, read from the row as it
	 * is now. Stripe reads take time, and another delivery may have moved
	 * the row meanwhile. Null means yes: the row still tracks a different
	 * subscription that can bill. True means the row now tracks this one, so
	 * it must be left alone. False means the row changed some other way, and
	 * a retry must decide again.
	 *
	 * @param string $subscription_id The subscription about to be retired.
	 * @param AddOn  $row             The row as it was first read.
	 * @return bool|null
	 */
	private function still_duplicate( string $subscription_id, AddOn $row ): ?bool {
		self::forget( $row->user_id );
		$current = self::row( $row->user_id, $row->level_id );
		if ( $current && $current->subscription_id === $subscription_id ) {
			$this->logger->info( 'addon.duplicate_became_tracked', array( 'subscription_id' => $subscription_id ), $row->user_id );
			return true;
		}
		if ( $current && $current->is_recurring() && in_array( $current->status, self::BILLABLE_STATUSES, true ) ) {
			return null;
		}
		return false;
	}

	/**
	 * The PaymentIntent a subscription's latest invoice was paid with. ''
	 * means Stripe itself says nothing was charged: the invoice is not paid
	 * or paid nothing. Null means that cannot be told, because the invoice
	 * could not be read, is missing, or is paid but names no payment; the
	 * duplicate then waits, since a cancel without its refund cannot be
	 * undone.
	 *
	 * @param array<string,mixed> $subscription Stripe subscription.
	 * @return string|null
	 */
	private function charged_payment( array $subscription ): ?string {
		$invoice = $subscription['latest_invoice'] ?? null;
		if ( is_string( $invoice ) && '' !== $invoice ) {
			$invoice = $this->stripe->retrieve_invoice( $invoice );
		}
		if ( ! is_array( $invoice ) || array() === $invoice || ! empty( $invoice['error'] ) || empty( $invoice['id'] ) ) {
			return null;
		}
		if ( 'paid' !== (string) ( $invoice['status'] ?? '' ) || (int) ( $invoice['amount_paid'] ?? 0 ) <= 0 ) {
			return '';
		}
		$payment = self::embedded_payment( $invoice );
		if ( '' === $payment ) {
			$fresh   = $this->stripe->retrieve_invoice( (string) $invoice['id'] );
			$payment = empty( $fresh['error'] ) ? self::embedded_payment( $fresh ) : '';
		}
		return str_starts_with( $payment, 'pi_' ) ? $payment : null;
	}

	/**
	 * The level, reader, customer and existing row a Stripe object belongs
	 * to, or null when this site should ignore the object. Sites can share a
	 * Stripe account, where user ids collide but customers do not.
	 *
	 * @param array<string,mixed> $stripe_object   Subscription or PaymentIntent.
	 * @param string              $subscription_id Its subscription id, or '' for a PaymentIntent.
	 * @return array{0:Level,1:int,2:string,3:AddOn|null}|null
	 */
	private function claim( array $stripe_object, string $subscription_id ): ?array {
		$level_id = self::marker( $stripe_object );
		$user_id  = (int) ( $stripe_object['metadata']['user_id'] ?? 0 );
		$level    = $level_id > 0 ? $this->levels->find( $level_id ) : null;
		if ( ! $level || $user_id <= 0 || ! get_user_by( 'id', $user_id ) ) {
			$this->logger->info(
				'addon.unknown_object',
				array(
					'object'   => (string) ( $stripe_object['id'] ?? '' ),
					'level_id' => $level_id,
				),
				$user_id > 0 ? $user_id : null
			);
			return null;
		}
		$row = '' !== $subscription_id ? self::row_for_subscription( $subscription_id ) : null;
		if ( $row && ( $row->user_id !== $user_id || $row->level_id !== $level_id ) ) {
			$this->logger->warning( 'addon.subscription_row_mismatch', array( 'subscription_id' => $subscription_id ), $user_id );
			return null;
		}
		$row      = $row ?? self::row( $user_id, $level_id );
		$customer = self::customer_of( $stripe_object );
		$expected = $row ? $row->customer_id : (string) get_user_meta( $user_id, Subscriber::META_CUSTOMER_ID, true );
		if ( '' === $customer || $customer !== $expected ) {
			$this->logger->info(
				'addon.foreign_object',
				array(
					'object'   => (string) ( $stripe_object['id'] ?? '' ),
					'customer' => $customer,
				),
				$user_id
			);
			return null;
		}
		return array( $level, $user_id, $customer, $row );
	}

	/**
	 * When a one-time add-on bought at a given time ends.
	 *
	 * @param Level $level   The add-on level.
	 * @param int   $paid_at Unix time of the payment.
	 * @return int Unix time, or 0 for a level with no end.
	 */
	private static function expiry_after( Level $level, int $paid_at ): int {
		if ( $level->interval_count <= 0 ) {
			return 0;
		}
		$unit = in_array( $level->interval, array( 'day', 'week', 'month', 'year' ), true ) ? $level->interval : 'month';
		return (int) strtotime( '+' . max( 1, $level->interval_count ) . ' ' . $unit, $paid_at );
	}

	/**
	 * Whether a new expiry extends the current one. 0 means no end.
	 *
	 * @param int $next    Candidate expiry.
	 * @param int $current Stored expiry.
	 * @return bool
	 */
	private static function moves_forward( int $next, int $current ): bool {
		if ( 0 === $current ) {
			return false;
		}
		return 0 === $next || $next > $current;
	}

	/**
	 * The customer id on a Stripe object, expanded or not.
	 *
	 * @param array<string,mixed> $stripe_object Stripe object.
	 * @return string
	 */
	private static function customer_of( array $stripe_object ): string {
		$customer = $stripe_object['customer'] ?? '';
		if ( is_array( $customer ) ) {
			$customer = $customer['id'] ?? '';
		}
		return is_string( $customer ) ? $customer : '';
	}

	/**
	 * @return string Table name.
	 */
	private static function table(): string {
		global $wpdb;
		return $wpdb->prefix . TableRegistry::ADDONS;
	}

	/**
	 * A reader's rows, read once per request.
	 *
	 * @param int $user_id Reader.
	 * @return AddOn[]
	 */
	private static function load( int $user_id ): array {
		if ( ! isset( self::$memo[ $user_id ] ) ) {
			global $wpdb;
			$rows                   = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE user_id = %d ORDER BY id ASC', self::table(), $user_id ), ARRAY_A );
			self::$memo[ $user_id ] = array_map( static fn( array $row ): AddOn => AddOn::from_row( $row ), is_array( $rows ) ? $rows : array() );
		}
		return self::$memo[ $user_id ];
	}

	/**
	 * @param int $user_id  Reader.
	 * @param int $level_id Add-on level.
	 * @return AddOn|null
	 */
	private static function row( int $user_id, int $level_id ): ?AddOn {
		foreach ( self::load( $user_id ) as $addon ) {
			if ( $addon->level_id === $level_id ) {
				return $addon;
			}
		}
		return null;
	}

	/**
	 * @param int $user_id  Reader.
	 * @param int $addon_id Row id.
	 * @return AddOn|null The row, only when it is this reader's.
	 */
	private static function row_by_id( int $user_id, int $addon_id ): ?AddOn {
		foreach ( self::load( $user_id ) as $addon ) {
			if ( $addon->id === $addon_id ) {
				return $addon;
			}
		}
		return null;
	}

	/**
	 * @param string $subscription_id Stripe subscription id.
	 * @return AddOn|null
	 */
	private static function row_for_subscription( string $subscription_id ): ?AddOn {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE subscription_id = %s', self::table(), $subscription_id ), ARRAY_A );
		return is_array( $row ) ? AddOn::from_row( $row ) : null;
	}

	/**
	 * Create the row. The (user_id, level_id) unique key decides between
	 * two writers creating it at once: INSERT IGNORE affects one row for
	 * the winner and none for the loser, with no error either way.
	 *
	 * @param int                 $user_id  Reader.
	 * @param int                 $level_id Add-on level.
	 * @param array<string,mixed> $values   status, expires_at, subscription_id, customer_id.
	 * @return AddOnWrite
	 */
	private function insert( int $user_id, int $level_id, array $values ): AddOnWrite {
		global $wpdb;
		$now = current_time( 'mysql', true );
		self::forget( $user_id );
		$rows = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO %i (user_id, level_id, status, expires_at, subscription_id, customer_id, created_at, updated_at) VALUES (%d, %d, %s, %d, NULLIF(%s, ''), %s, %s, %s)",
				self::table(),
				$user_id,
				$level_id,
				(string) $values['status'],
				(int) $values['expires_at'],
				(string) $values['subscription_id'],
				(string) $values['customer_id'],
				$now,
				$now
			)
		);
		if ( false === $rows ) {
			$this->logger->error( 'addon.write_failed', array( 'level_id' => $level_id ), $user_id );
			return AddOnWrite::Failed;
		}
		return $rows > 0 ? AddOnWrite::Done : AddOnWrite::Lost;
	}

	/**
	 * Change a row, but only while it still tracks the subscription it was
	 * read with. Zero rows affected is either a lost race or values that
	 * were already there, and the row says which.
	 *
	 * @param AddOn               $row    The row, as read.
	 * @param array<string,mixed> $values Columns to set.
	 * @return AddOnWrite
	 */
	private function update( AddOn $row, array $values ): AddOnWrite {
		global $wpdb;
		$data = array( 'updated_at' => current_time( 'mysql', true ) );
		foreach ( array( 'status', 'customer_id' ) as $column ) {
			if ( array_key_exists( $column, $values ) ) {
				$data[ $column ] = (string) $values[ $column ];
			}
		}
		if ( array_key_exists( 'expires_at', $values ) ) {
			$data['expires_at'] = (int) $values['expires_at'];
		}
		if ( array_key_exists( 'subscription_id', $values ) ) {
			$data['subscription_id'] = '' === (string) $values['subscription_id'] ? null : (string) $values['subscription_id'];
		}
		self::forget( $row->user_id );
		$changed = $wpdb->update(
			self::table(),
			$data,
			array(
				'id'              => $row->id,
				'subscription_id' => '' === $row->subscription_id ? null : $row->subscription_id,
			)
		);
		if ( false === $changed ) {
			return AddOnWrite::Failed;
		}
		if ( $changed > 0 ) {
			return AddOnWrite::Done;
		}
		self::forget( $row->user_id );
		$now = self::row_by_id( $row->user_id, $row->id );
		return $now && $now->subscription_id === $row->subscription_id ? AddOnWrite::Done : AddOnWrite::Lost;
	}
}
