<?php
/**
 * Stripe webhook handler with signature verification + dedupe.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Gateways\Stripe;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value, WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Custom plugin tables and reporting queries intentionally use wpdb with sanitized values.

use PaywallProjectAccess\Container;
use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Insights\AnalyticsEvents;
use PaywallProjectAccess\Subscriptions\AddOns;
use PaywallProjectAccess\Subscriptions\Gifts;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Subscriptions\SubscriptionCheckoutService;
use PaywallProjectAccess\Subscriptions\SubscriptionService;
use PaywallProjectAccess\Subscriptions\TransactionRepository;
use PaywallProjectAccess\Support\Logger;
use RuntimeException;

/**
 * Stripe webhook handler with signature verification + dedupe.
 *
 * @package PaywallProjectAccess
 */
final class WebhookHandler {

	/**
	 * How far out of step a webhook timestamp may be before it is refused.
	 *
	 * Stripe's own recommendation. Wide enough for ordinary clock drift, narrow
	 * enough that a captured request stops being replayable quickly.
	 */
	private const SIGNATURE_TOLERANCE = 300;

	/**
	 * Signature outcomes.
	 *
	 * STALE is kept apart from INVALID because they mean opposite things about
	 * where to look: INVALID is a wrong secret or a forgery, STALE is a real
	 * Stripe event arriving outside the clock window — nearly always a server
	 * clock that has drifted, occasionally a replay.
	 */
	private const SIGNATURE_OK      = 'ok';
	private const SIGNATURE_STALE   = 'stale';
	private const SIGNATURE_INVALID = 'invalid';

	/**
	 * Constructor.
	 *
	 * @param Container          $container     DI container.
	 * @param StripeGateway|null $event_gateway Gateway for the event's live or test mode.
	 */
	public function __construct(
		private readonly Container $container,
		private readonly ?StripeGateway $event_gateway = null
	) {}

	/** @var AddOns|null */
	private ?AddOns $addons = null;

	/**
	 * Handle webhook.
	 *
	 * @param string      $payload   Request payload.
	 * @param string      $signature Request signature.
	 * @param string|null $secret    Signing secret to verify against. Null uses
	 *                               the site's own Stripe webhook secret, which
	 *                               is the ordinary case. A connected site is
	 *                               sent its events by the PaywallProject hub
	 *                               instead, signed with the relay secret, and
	 *                               passes that here — the event body is
	 *                               identical either way, so only the key
	 *                               changes and everything after this point is
	 *                               the same code.
	 * @return array
	 */
	public function handle( string $payload, string $signature, ?string $secret = null ): array {
		$logger = $this->container->get( Logger::class );

		$gateway = $this->gateway();
		$secret  = null !== $secret ? $secret : $gateway->webhook_secret();

		// Fail closed: a webhook with no configured secret cannot have its signature
		// verified, so we must refuse to process it. An empty secret means Stripe
		// webhook setup is incomplete; trusting unsigned events would let an attacker
		// forge events (e.g. checkout.session.completed) to grant paid access for free.
		if ( '' === $secret ) {
			$logger->warning( 'stripe.webhook.secret_unconfigured', array() );
			return array(
				'status' => 503,
				'error'  => 'webhook_secret_unconfigured',
			);
		}

		$drift  = null;
		$status = $this->signature_status( $payload, $signature, $secret, $drift );

		if ( self::SIGNATURE_STALE === $status ) {
			// Logged apart from a bad signature, with the drift, because the two
			// are diagnosed in completely different places. A run of these means
			// this server's clock is wrong and every webhook is being refused —
			// which looks exactly like a mis-pasted signing secret unless the
			// log says otherwise.
			$logger->warning(
				'stripe.webhook.signature_stale',
				array(
					'drift_seconds' => $drift,
					'tolerance'     => $this->signature_tolerance(),
				)
			);
			return array(
				'status' => 400,
				'error'  => 'stale_signature',
			);
		}

		if ( self::SIGNATURE_OK !== $status ) {
			$logger->warning( 'stripe.webhook.signature_invalid', array() );
			return array(
				'status' => 400,
				'error'  => 'invalid_signature',
			);
		}

		$event = json_decode( $payload, true );
		if ( ! is_array( $event ) || empty( $event['id'] ) ) {
			return array(
				'status' => 400,
				'error'  => 'invalid_payload',
			);
		}

		if ( $this->is_duplicate( (string) $event['id'] ) ) {
			return array(
				'status'       => 200,
				'status_label' => 'duplicate',
			);
		}

		$type = (string) ( $event['type'] ?? '' );
		$data = (array) ( $event['data']['object'] ?? array() );

		// Scope DB-fault detection to this handler's own queries: clear any error
		// left by earlier code in the request so a benign prior failure can't push
		// every webhook into a retry loop.
		global $wpdb;
		$wpdb->last_error = '';

		// Latch any query error raised while the handlers run. $wpdb->last_error
		// only ever holds the *most recent* query's error — query() flushes it at
		// the start of every query — so a failed lookup followed by any successful
		// query would be invisible after the switch. The 'query' filter fires
		// before that flush, so checking last_error there sees the previous
		// query's error just before it is wiped.
		// Inside the 'query' filter $wpdb->last_query is still the *previous*
		// query — flush() runs after the filter — so it names the query that
		// produced last_error, and the pair can be attributed before it is wiped.
		$db_error = '';
		$latch    = function ( $query ) use ( $wpdb, &$db_error ) {
			if ( '' === $db_error && '' !== (string) $wpdb->last_error && $this->is_own_query( (string) $wpdb->last_query ) ) {
				$db_error = (string) $wpdb->last_error;
			}
			return $query;
		};
		add_filter( 'query', $latch );

		// A one-off charge taxed with a Tax Calculation (OneOffTax) becomes a
		// Tax Transaction once paid, whichever handler settles it below. The
		// browser path records it too; the second call is a no-op.
		if ( 'payment_intent.succeeded' === $type && '' !== (string) ( $data['metadata'][ OneOffTax::META ] ?? '' ) ) {
			( new OneOffTax( $this->event_gateway ?? $this->container->get( StripeGateway::class ), $this->container->get( \PaywallProjectAccess\Support\Settings::class ) ) )->record( $data );
		}

		$stripe_unreadable = false;
		$claimed           = AddOns::may_claim( $type, $data ) ? $this->addons()->claims_event( $type, $data ) : false;
		// Extras bill on their own Stripe objects, marked ppaccess_extra. They
		// are settled here and never reach the plan's handlers, which would
		// otherwise read a second subscription on the customer as the plan.
		if ( false === $claimed && 'charge.refunded' !== $type && \PaywallProjectAccess\Extras\ExtraService::is_extra_object( $data ) ) {
			$stripe_unreadable = ! $this->container->get( \PaywallProjectAccess\Extras\ExtraService::class )->handle_event( $type, $data );
			$claimed           = 'extra';
		}
		if ( 'extra' === $claimed ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedIf -- Handled above.
			// Nothing else to do.
		} elseif ( null === $claimed ) {
			$stripe_unreadable = true;
		} elseif ( $claimed ) {
			if ( 'customer.subscription.deleted' === $type ) {
				$this->void_payable_invoices( (string) ( $data['id'] ?? '' ) );
			}
			$stripe_unreadable = ! $this->addons()->handle_event( $type, $data );
		} else {
			switch ( $type ) {
				case 'checkout.session.completed':
					$this->on_checkout_completed( $data );
					break;
				case 'customer.subscription.created':
				case 'customer.subscription.updated':
					$this->on_subscription_updated( $data );
					break;
				case 'customer.subscription.deleted':
					$this->on_subscription_deleted( $data );
					break;
				case 'invoice.payment_succeeded':
					$this->on_invoice_paid( $data );
					break;
				case 'invoice.payment_failed':
					$this->on_invoice_failed( $data );
					break;
				case 'payment_intent.succeeded':
					$this->on_payment_intent_succeeded( $data );
					break;
				case 'charge.refunded':
					$this->on_charge_refunded( $data );
					// One payment can carry extras: alone, beside a hosted
					// plan checkout, or with a gift.
					if ( $this->container->has( \PaywallProjectAccess\Extras\ExtraService::class ) ) {
						$this->container->get( \PaywallProjectAccess\Extras\ExtraService::class )->apply_refund( $data );
					}
					break;
			}
		}

		remove_filter( 'query', $latch );
		if ( '' === $db_error && '' !== (string) $wpdb->last_error && $this->is_own_query( (string) $wpdb->last_query ) ) {
			// The latch only sees errors superseded by a later query; the final
			// query's error is still sitting in last_error itself.
			$db_error = (string) $wpdb->last_error;
		}

		// Fail loud on a database fault. WordPress's $wpdb fails *silently* — a
		// query during a DB blip returns null/false instead of throwing — so the
		// handlers above can no-op (e.g. user_id_from() resolving nobody) while
		// handle() still hands Stripe a 200. Stripe never retries a 2xx, so a
		// transient blip silently loses the event forever (this is how a batch of
		// renewals froze at their old expiry). Instead, if a query errored during
		// processing, or the final "mark processed" write can't land, return a
		// retryable 5xx and do NOT record the event — Stripe then redelivers once
		// the database recovers, and the dedup check stays accurate on retry.
		if ( '' !== $db_error ) {
			$logger->error(
				'stripe.webhook.db_error',
				array(
					'event_id'   => (string) $event['id'],
					'event_type' => $type,
					'db_error'   => $db_error,
				)
			);
			return array(
				'status' => 500,
				'error'  => 'db_unavailable',
			);
		}

		if ( $stripe_unreadable ) {
			// Not marked processed: Stripe redelivers once it can be read.
			$logger->warning(
				'stripe.webhook.addon_stripe_unreadable',
				array(
					'event_id'   => (string) $event['id'],
					'event_type' => $type,
				)
			);
			return array(
				'status' => 503,
				'error'  => 'stripe_unavailable',
			);
		}

		if ( ! $this->mark_processed( (string) $event['id'], $type ) ) {
			$logger->error(
				'stripe.webhook.persist_failed',
				array(
					'event_id'   => (string) $event['id'],
					'event_type' => $type,
					'db_error'   => (string) $wpdb->last_error,
				)
			);
			return array(
				'status' => 500,
				'error'  => 'persist_failed',
			);
		}

		do_action( 'ppaccess_stripe_webhook', $type, $data, $event );

		return array(
			'status'     => 200,
			'event_type' => $type,
		);
	}

	/**
	 * Verify a webhook signature, and say what was wrong with it.
	 *
	 * @param string   $payload Request payload, raw — the signature is over bytes.
	 * @param string   $header  Signature header.
	 * @param string   $secret  Signing secret to verify against.
	 * @param int|null $drift   Set, by reference, to how far the timestamp is
	 *                          from this server's clock when the result is
	 *                          stale. Null otherwise. Signed, so the direction
	 *                          says which way the clock is wrong.
	 * @return string One of SIGNATURE_OK, SIGNATURE_STALE, SIGNATURE_INVALID.
	 */
	private function signature_status( string $payload, string $header, string $secret, ?int &$drift = null ): string {
		$drift = null;

		if ( '' === $header || '' === $secret ) {
			return self::SIGNATURE_INVALID;
		}

		$timestamp  = 0;
		$signatures = array();

		foreach ( explode( ',', $header ) as $part ) {
			[ $k, $v ] = array_pad( explode( '=', $part, 2 ), 2, '' );
			$k         = trim( (string) $k );
			$v         = trim( (string) $v );

			if ( 't' === $k ) {
				$timestamp = (int) $v;
				continue;
			}

			// Stripe sends several v1 signatures while a secret is being
			// rotated. Taking only the first would reject perfectly good events
			// for as long as a rotation lasts.
			if ( 'v1' === $k && '' !== $v ) {
				$signatures[] = $v;
			}
		}

		if ( $timestamp <= 0 || empty( $signatures ) ) {
			return self::SIGNATURE_INVALID;
		}

		// The HMAC is checked before the clock, deliberately. Both must pass, so
		// the order does not change what is accepted — but it changes what can
		// be said about a rejection. Failing the clock *after* the HMAC has
		// matched means the event provably came from Stripe and is merely too
		// old, which is the signature of a wrong server clock. Checking the
		// clock first would report that case as a bad secret and send whoever
		// is debugging it hunting for the wrong thing.
		$expected = hash_hmac( 'sha256', $timestamp . '.' . $payload, $secret );

		$matched = false;
		foreach ( $signatures as $signature ) {
			if ( hash_equals( $expected, $signature ) ) {
				$matched = true;
				break;
			}
		}

		if ( ! $matched ) {
			return self::SIGNATURE_INVALID;
		}

		// The timestamp is inside the signed payload, so it cannot be edited,
		// but it has to be checked or it protects nothing: without this a
		// captured webhook stays valid forever and can be replayed to re-grant
		// access at will.
		$difference = abs( time() - $timestamp );
		if ( $difference > $this->signature_tolerance() ) {
			$drift = time() - $timestamp;
			return self::SIGNATURE_STALE;
		}

		return self::SIGNATURE_OK;
	}

	/**
	 * How far out of step a webhook timestamp may be.
	 *
	 * Filterable as an escape hatch for a server whose clock is known to be
	 * wrong and cannot be fixed promptly — widening this is far better than the
	 * alternative someone would otherwise reach for, which is turning signature
	 * verification off. Clamped so the filter cannot disable replay protection
	 * outright or be set to something uselessly tight.
	 *
	 * @return int
	 */
	private function signature_tolerance(): int {
		$tolerance = (int) apply_filters( 'ppaccess_webhook_signature_tolerance', self::SIGNATURE_TOLERANCE );

		return max( MINUTE_IN_SECONDS, min( HOUR_IN_SECONDS, $tolerance ) );
	}

	/**
	 * Check if event is duplicate.
	 *
	 * @param string $event_id Event ID.
	 * @return bool
	 */
	private function is_duplicate( string $event_id ): bool {
		global $wpdb;
		$table = $wpdb->prefix . 'ppaccess_webhook_events';
		$row   = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE gateway = %s AND event_id = %s', $table, 'stripe', $event_id ) );
		return null !== $row;
	}

	/**
	 * Mark event as processed.
	 *
	 * @param string $event_id Event ID.
	 * @param string $event_type Event type.
	 * @return bool True when the dedup row was inserted, false on DB failure.
	 */
	private function mark_processed( string $event_id, string $event_type ): bool {
		global $wpdb;
		$inserted = $wpdb->insert(
			$wpdb->prefix . 'ppaccess_webhook_events',
			array(
				'gateway'      => 'stripe',
				'event_id'     => $event_id,
				'event_type'   => $event_type,
				'processed_at' => current_time( 'mysql', true ),
			)
		);
		return false !== $inserted;
	}

	/**
	 * Add-on records, on the gateway for the event's mode.
	 *
	 * @return AddOns
	 */
	private function addons(): AddOns {
		if ( null === $this->addons ) {
			$this->addons = $this->event_gateway instanceof StripeGateway
				? new AddOns( $this->event_gateway, $this->container->get( LevelRepository::class ), $this->transactions(), $this->container->get( Logger::class ) )
				: $this->container->get( AddOns::class );
		}
		return $this->addons;
	}

	/**
	 * Get subscription service.
	 *
	 * @return SubscriptionService
	 */
	private function service(): SubscriptionService {
		return $this->container->get( SubscriptionService::class );
	}

	/**
	 * Get transaction repository.
	 *
	 * @return TransactionRepository
	 */
	private function transactions(): TransactionRepository {
		return $this->container->get( TransactionRepository::class );
	}

	/**
	 * Get gifts service.
	 *
	 * @return Gifts
	 */
	private function gifts(): Gifts {
		return $this->container->get( Gifts::class );
	}

	/**
	 * Get analytics event writer.
	 *
	 * @return AnalyticsEvents
	 */
	private function analytics(): AnalyticsEvents {
		return $this->container->get( AnalyticsEvents::class );
	}

	/**
	 * Get user ID from data.
	 *
	 * @param array $data Event data.
	 * @return int
	 */
	private function user_id_from( array $data ): int {
		$meta = $data['metadata'] ?? array();
		if ( ! empty( $meta['user_id'] ) ) {
			return (int) $meta['user_id'];
		}
		if ( ! empty( $data['customer'] ) ) {
			$users = get_users(
				array(
					'meta_key'   => Subscriber::META_CUSTOMER_ID,
					'meta_value' => (string) $data['customer'],
					'number'     => 1,
					'fields'     => 'ID',
				)
			);
			if ( ! empty( $users ) ) {
				return (int) $users[0];
			}
		}
		return 0;
	}

	/**
	 * Whether Paywall access for a user is owned by WooCommerce.
	 *
	 * Stripe may still deliver delayed events after a subscriber switches
	 * gateways. Those events may be recorded for financial reporting, but they
	 * must not take ownership of the subscriber's access metadata or lifecycle.
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	private function is_woocommerce_managed_user( int $user_id ): bool {
		$subscriber = Subscriber::for_user( $user_id );
		return $subscriber && 'woocommerce' === strtolower( trim( $subscriber->gateway() ) );
	}

	/**
	 * Get level ID from data.
	 *
	 * @param array $data Event data.
	 * @return int
	 */
	private function level_id_from( array $data ): int {
		$meta = $data['metadata'] ?? array();
		return (int) ( $meta['level_id'] ?? 0 );
	}

	/**
	 * Whether a failed query is one this plugin could have issued.
	 *
	 * The DB-fault latch reads $wpdb->last_error, which is global: activating a
	 * subscriber fires the welcome email, and anything else hooked on wp_mail —
	 * a mail-logging plugin, say — runs its own INSERTs inside our handler. One
	 * of those failing (an emoji subject into a utf8 rather than utf8mb4 column
	 * is the common one) is not our database being unavailable, but it used to
	 * be read as exactly that: every hosted-checkout signup on such a site
	 * returned a retryable 500 to Stripe and was redelivered forever, because
	 * the retry hit the same foreign failure.
	 *
	 * Restricting attribution to our own tables does not weaken the outage
	 * protection this latch exists for. A real fault takes down the queries the
	 * handlers themselves depend on — the dedup insert, the user lookup, the
	 * subscriber meta writes — all of which live in the tables below.
	 *
	 * @param string $sql Query that raised the error.
	 * @return bool
	 */
	private function is_own_query( string $sql ): bool {
		if ( '' === $sql ) {
			return false;
		}
		global $wpdb;
		$ours = array(
			$wpdb->prefix . 'ppaccess_',
			$wpdb->usermeta,
			$wpdb->users,
		);
		foreach ( $ours as $table ) {
			if ( '' !== $table && false !== stripos( $sql, $table ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Handle checkout completed event.
	 *
	 * @param array $data Event data.
	 */
	private function on_checkout_completed( array $data ): void {
		$user_id  = $this->user_id_from( $data );
		$level_id = $this->level_id_from( $data );
		if ( ! $user_id ) {
			return;
		}
		$customer_id     = (string) ( $data['customer'] ?? '' );
		$subscription_id = (string) ( $data['subscription'] ?? '' );
		if ( ! $this->is_woocommerce_managed_user( $user_id ) ) {
			// Never read $data['expires_at'] here. On a checkout.session that is
			// when the *payment link* stops working — Stripe sets it to created
			// + 24h on every session, one-time or subscription — not when access
			// should end. Using it gave hosted-checkout subscribers an expiry of
			// tomorrow instead of their real period end, and because it is always
			// present the one-time branch below could never run either.
			$expires = null;

			// A subscription carries its own authoritative current_period_end, and
			// customer.subscription.created/updated writes it. Leave the expiry
			// alone here (activate() skips a null) so the two events can't race:
			// both are emitted in the same second and Stripe gives no ordering
			// guarantee, so whichever landed second used to win.
			if ( '' === $subscription_id && $level_id > 0 ) {
				/** @var \PaywallProjectAccess\Subscriptions\LevelRepository $levels */
				$levels = $this->container->get( \PaywallProjectAccess\Subscriptions\LevelRepository::class );
				$level  = $levels->find( $level_id );
				// Compute the new expiry from the level's interval, extending from
				// the subscriber's current expiry when renewing so time is added,
				// not reset.
				if ( $level && (int) $level->interval_count > 0 ) {
					$map        = array(
						'day'   => 'day',
						'week'  => 'week',
						'month' => 'month',
						'year'  => 'year',
					);
					$unit       = $map[ $level->interval ] ?? 'month';
					$subscriber = Subscriber::for_user( $user_id );
					$base       = ( $subscriber && $subscriber->expires_at() > time() ) ? $subscriber->expires_at() : time();
					$computed   = strtotime( '+' . max( 1, (int) $level->interval_count ) . ' ' . $unit, $base );
					if ( $computed ) {
						$expires = $computed;
					}
				}
			}

			$this->service()->activate( $user_id, $level_id, $expires, $subscription_id ? $subscription_id : null, $customer_id ? $customer_id : null );
		}

		// Record clean, structured metadata that mirrors the inline checkout flow
		// (source + key references) instead of dumping the whole Stripe session, so
		// hosted-checkout transactions read consistently with the inline flow. A
		// subscription means a recurring "subscription"; none means a one-time payment.
		$session_meta      = is_array( $data['metadata'] ?? null ) ? $data['metadata'] : array();
		$payment_intent_id = (string) ( $data['payment_intent'] ?? '' );
		$txn_metadata      = array( 'source' => '' !== $subscription_id ? 'subscription' : 'one_time' );
		if ( '' !== $subscription_id ) {
			$txn_metadata['subscription_id'] = $subscription_id;
		}
		if ( '' !== $payment_intent_id ) {
			$txn_metadata['payment_intent'] = $payment_intent_id;
		}
		if ( ! empty( $session_meta['source_post_id'] ) ) {
			$txn_metadata['source_post_id'] = (int) $session_meta['source_post_id'];
		}

		$this->transactions()->record(
			array(
				'user_id'            => $user_id,
				'level_id'           => $level_id,
				'gateway'            => 'stripe',
				'gateway_session_id' => (string) ( $data['id'] ?? '' ),
				'amount'             => isset( $data['amount_total'] ) ? (float) $data['amount_total'] / 100 : 0,
				'currency'           => strtoupper( (string) ( $data['currency'] ?? 'usd' ) ),
				'status'             => 'succeeded',
				'metadata'           => $txn_metadata,
			)
		);
		$this->service()->increment_coupon_redemption_from_metadata( (array) ( $data['metadata'] ?? array() ) );

		if ( ! empty( $session_meta['ppaccess_extra_orders'] ) || ! empty( $session_meta['ppaccess_addon_levels'] ) ) {
			$this->container->get( \PaywallProjectAccess\Extras\ExtraService::class )->complete_hosted( $data, $user_id );
		}
	}

	/**
	 * Handle subscription updated event.
	 *
	 * @param array $data Event data.
	 */
	private function on_subscription_updated( array $data ): void {
		$user_id = $this->user_id_from( $data );
		if ( ! $user_id ) {
			return;
		}
		if ( $this->is_woocommerce_managed_user( $user_id ) ) {
			return;
		}
		$status       = (string) ( $data['status'] ?? '' );
		$expires      = SubscriptionPeriod::end( $data );
		$period_start = SubscriptionPeriod::start( $data );
		$cancel_at    = (bool) ( $data['cancel_at_period_end'] ?? false );

		// If this subscription ID no longer matches the user's current
		// subscription (e.g. they switched to a non-recurring plan and the
		// old sub is now being cancelled by Stripe), skip the update so we
		// don't overwrite the new active status.
		$event_sub_id = (string) ( $data['id'] ?? '' );
		if ( '' !== $event_sub_id && in_array( $status, array( 'active', 'trialing' ), true ) ) {
			// A checkout that replaces the reader's plan ends the old plan only
			// now that the new one is live. This event can come before
			// checkout.session.completed, and would otherwise be skipped below
			// as belonging to someone else's subscription.
			$this->service()->finish_replacement( $user_id, $this->level_id_from( $data ), $event_sub_id );
		}
		$subscriber_now = Subscriber::for_user( $user_id );
		$current_sub_id = $subscriber_now ? $subscriber_now->subscription_id() : '';
		if ( '' !== $event_sub_id && '' !== $current_sub_id && $event_sub_id !== $current_sub_id ) {
			// Stripe can deliver updates for an older subscription after a new one
			// has already become authoritative locally. Never let that stale event
			// replace the new ID or mutate its status/expiry.
			return;
		}
		if ( '' !== $event_sub_id && '' === $current_sub_id && $subscriber_now && $subscriber_now->is_active() ) {
			// User is active on a non-recurring plan; ignore updates for the old sub.
			return;
		}

		update_user_meta( $user_id, Subscriber::META_SUBSCRIPTION, (string) ( $data['id'] ?? '' ) );

		// Sync level_id from subscription metadata so plan changes are reflected locally.
		$level_id = $this->level_id_from( $data );

		$subscriber = Subscriber::for_user( $user_id );
		if ( ! $subscriber ) {
			if ( $level_id > 0 ) {
				update_user_meta( $user_id, Subscriber::META_LEVEL_ID, $level_id );
			}
			return;
		}
		if ( 'past_due' === $status ) {
			// Canceled is terminal. Stripe delivers webhooks out of order, so a
			// late customer.subscription.updated(past_due) can arrive after
			// customer.subscription.deleted — don't let it revert an
			// already-canceled subscriber back to past_due (and don't rewrite
			// their expiry meta). The legitimate pending_cancel -> past_due
			// transition is still allowed.
			if ( Subscriber::STATUS_CANCELED === $subscriber->status() ) {
				$subscriber->switch_level( $level_id, 'stripe' );
				return;
			}
			// Set expiry to current_period_start (already in the past) so
			// is_active() returns false immediately and access is revoked.
			if ( $period_start > 0 ) {
				update_user_meta( $user_id, Subscriber::META_EXPIRES, $period_start );
			}
			$subscriber->set_status( Subscriber::STATUS_PAST_DUE, 'webhook' );
		} elseif ( in_array( $status, array( 'active', 'trialing' ), true ) ) {
			if ( $expires ) {
				update_user_meta( $user_id, Subscriber::META_EXPIRES, $expires );
			}
			$local_status = $subscriber->status();
			if ( $cancel_at ) {
				$subscriber->set_status( Subscriber::STATUS_PENDING_CANCEL, 'webhook' );
			} elseif ( 'trialing' === $status && Subscriber::STATUS_ACTIVE === $local_status ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedElseif -- Never downgrade a locally-active subscriber to trialing via webhook.
				// Never downgrade a locally-active subscriber to trialing via webhook.
			} elseif ( 'trialing' === $status ) {
				$subscriber->set_status( Subscriber::STATUS_TRIALING, 'webhook' );
			} else {
				$subscriber->set_status( Subscriber::STATUS_ACTIVE, 'webhook' );
			}
		} elseif ( in_array( $status, array( 'canceled', 'unpaid' ), true ) ) {
			$subscriber->set_status( Subscriber::STATUS_CANCELED, 'webhook' );
		} elseif ( 'incomplete_expired' === $status ) {
			// Stripe has given up on the first invoice and canceled its
			// PaymentIntent. The subscription is dead and can never be revived or
			// retried, which is why Stripe shows it as Expired.
			//
			// This was unhandled, so the event fell through every branch and did
			// nothing: a subscriber left past_due by the earlier
			// invoice.payment_failed stayed past_due permanently, and the account
			// page told them to update a payment method that Stripe would never
			// charge again.
			//
			// Only the terminal state is matched. 'incomplete' is where a
			// subscription paid by ACH sits for the days its debit takes to
			// settle, and acting on it would revoke access from readers who are
			// mid-payment.
			//
			// Guarded on is_active() so this can never take access from someone
			// who currently has it — a canceled subscriber still inside paid time
			// who starts a new subscription keeps the time they paid for.
			if ( ! $subscriber->is_active() ) {
				// Same treatment past_due already gets: stamp the expiry with the
				// period Stripe opened when the subscription was created. Without
				// it the subscriber has no expiry at all and every screen reports
				// "Never", which alongside a terminal status reads as a bug —
				// there is nothing to renew and no date to show. current_period_start
				// is the honest answer: the day access would have begun had the
				// payment cleared, and it is already in the past.
				if ( $period_start > 0 ) {
					update_user_meta( $user_id, Subscriber::META_EXPIRES, $period_start );
				}
				$subscriber->set_status( Subscriber::STATUS_EXPIRED, 'webhook' );
			}
		}

		// Last, so plan-changed listeners see the period and status this same
		// event just wrote.
		$subscriber->switch_level( $level_id, 'stripe' );
	}

	/**
	 * Handle subscription deleted event.
	 *
	 * @param array $data Event data.
	 */
	private function on_subscription_deleted( array $data ): void {
		// Void any leftover payable invoices unconditionally on the deleted
		// subscription's own id — independent of whether a local subscriber can
		// be resolved below. An open or uncollectible invoice stays payable via
		// its hosted link (that's the whole point of "uncollectible": still
		// collectible if the customer comes back), so once the subscription is
		// gone and access has already been revoked, a customer paying it later
		// would get nothing for their money. Voiding is permanent and closes
		// that off.
		$this->void_payable_invoices( (string) ( $data['id'] ?? '' ) );

		$user_id = $this->user_id_from( $data );
		if ( ! $user_id ) {
			return;
		}
		SubscriptionEnded::apply( $user_id, (string) ( $data['id'] ?? '' ), 'webhook' );
	}

	/**
	 * Void every open/uncollectible invoice tied to a subscription that no
	 * longer exists. Never throws into the webhook — a failed void is logged
	 * rather than surfaced, and must not block the rest of on_subscription_deleted.
	 *
	 * @param string $subscription_id Deleted Stripe subscription ID.
	 */
	private function void_payable_invoices( string $subscription_id ): void {
		if ( '' === $subscription_id ) {
			return;
		}
		$logger = $this->container->get( Logger::class );
		try {
			$gateway  = $this->gateway();
			$invoices = $gateway->payable_invoices_for_subscription( $subscription_id );
			foreach ( $invoices as $invoice ) {
				$invoice_id = (string) ( $invoice['id'] ?? '' );
				if ( '' === $invoice_id ) {
					continue;
				}
				$result = $gateway->void_invoice( $invoice_id );
				if ( ! empty( $result['error'] ) ) {
					$logger->warning(
						'stripe.invoice.void_on_subscription_deleted_failed',
						array(
							'subscription_id' => $subscription_id,
							'invoice_id'      => $invoice_id,
							'message'         => (string) ( $result['error']['message'] ?? '' ),
						)
					);
					continue;
				}
				$logger->info(
					'stripe.invoice.voided_on_subscription_deleted',
					array(
						'subscription_id' => $subscription_id,
						'invoice_id'      => $invoice_id,
					)
				);
			}
		} catch ( \Throwable $e ) {
			$logger->warning(
				'stripe.invoice.void_on_subscription_deleted_exception',
				array(
					'subscription_id' => $subscription_id,
					'message'         => $e->getMessage(),
				)
			);
		}
	}

	/**
	 * Handle invoice paid event.
	 *
	 * @param array $data Event data.
	 */
	private function on_invoice_paid( array $data ): void {
		$user_id = $this->user_id_from( $data );
		if ( ! $user_id ) {
			return;
		}
		$is_woocommerce_managed = $this->is_woocommerce_managed_user( $user_id );
		$invoice_id             = (string) ( $data['id'] ?? '' );
		if ( 'subscription_cycle' === ( $data['billing_reason'] ?? '' ) && '' !== $invoice_id && ! $is_woocommerce_managed ) {
			\PaywallProjectAccess\Domain\Subscriber::for_user( $user_id )?->record_renewal( $invoice_id );
		}
		// Prefer the invoice's payment intent so this matches the row already
		// recorded by the inline subscription finalize (which keys on the PI).
		// Stripe removed the top-level invoice.payment_intent field in the
		// 2025+ API, so fall back to the new invoice.payments location before
		// resorting to the invoice id (which would miss the dedup → duplicate).
		$txn_id = $this->invoice_payment_intent_id( $data );
		if ( '' !== $txn_id && null !== $this->transactions()->find_by_gateway_txn( 'stripe', $txn_id ) ) {
			return; // Already recorded (e.g. from inline subscription finalize).
		}
		// Also update the subscriber's level from invoice metadata when present
		// (covers subscription_update billing_reason — plan changes).
		$meta     = (array) ( $data['parent']['subscription_details']['metadata'] ?? $data['subscription_details']['metadata'] ?? array() );
		$level_id = (int) ( $meta['level_id'] ?? 0 );
		if ( $level_id > 0 && ! $is_woocommerce_managed ) {
			$invoice_subscriber = \PaywallProjectAccess\Domain\Subscriber::for_user( $user_id );
			if ( $invoice_subscriber ) {
				$invoice_subscriber->switch_level( $level_id, 'stripe' );
			} else {
				update_user_meta( $user_id, \PaywallProjectAccess\Domain\Subscriber::META_LEVEL_ID, $level_id );
			}
		}
		// A subscription made outside our checkout (an import, for example)
		// has no level_id in Stripe. When the invoice is for the reader's own
		// subscription, its level is theirs, so the payment is not left
		// without a plan in the ledger and the admin email.
		$record_level = $level_id;
		if ( $record_level <= 0 && ! $is_woocommerce_managed ) {
			$record_level = $this->own_subscription_level( $user_id, $data );
		}
		$this->transactions()->record(
			array(
				'user_id'        => $user_id,
				'level_id'       => $record_level > 0 ? $record_level : 0,
				'gateway'        => 'stripe',
				'gateway_txn_id' => $txn_id,
				'amount'         => isset( $data['amount_paid'] ) ? (float) $data['amount_paid'] / 100 : 0,
				'currency'       => strtoupper( (string) ( $data['currency'] ?? 'usd' ) ),
				'status'         => 'succeeded',
				'metadata'       => $data,
			)
		);
	}

	/**
	 * The reader's current level, when an invoice is for the subscription
	 * stored on their account; 0 otherwise.
	 *
	 * @param int                 $user_id Reader.
	 * @param array<string,mixed> $data    Invoice event object.
	 * @return int
	 */
	private function own_subscription_level( int $user_id, array $data ): int {
		$subscription = $data['parent']['subscription_details']['subscription'] ?? $data['subscription'] ?? '';
		$subscription = is_array( $subscription ) ? (string) ( $subscription['id'] ?? '' ) : (string) $subscription;
		$stored       = (string) get_user_meta( $user_id, \PaywallProjectAccess\Domain\Subscriber::META_SUBSCRIPTION, true );
		if ( '' === $subscription || $subscription !== $stored ) {
			return 0;
		}
		return (int) get_user_meta( $user_id, \PaywallProjectAccess\Domain\Subscriber::META_LEVEL_ID, true );
	}

	/**
	 * Resolve the payment-intent id for an invoice across Stripe API versions.
	 *
	 * Older API versions expose it as the top-level `payment_intent` string.
	 * Since API 2025-03-31 that field was removed and the payment intent now
	 * lives under `payments.data[].payment.payment_intent`. We fall back to the
	 * invoice id only as a last resort so the dedup against the inline-finalize
	 * transaction (which keys on the PI) keeps working.
	 *
	 * @param array $data Invoice event object.
	 * @return string Payment-intent id, or the invoice id, or empty string.
	 */
	private function invoice_payment_intent_id( array $data ): string {
		$pi = (string) ( $data['payment_intent'] ?? '' );
		if ( '' === $pi && ! empty( $data['payments']['data'] ) && is_array( $data['payments']['data'] ) ) {
			foreach ( $data['payments']['data'] as $payment ) {
				$candidate = (string) ( $payment['payment']['payment_intent'] ?? '' );
				if ( '' !== $candidate ) {
					$pi = $candidate;
					break;
				}
			}
		}
		// The webhook event is serialized with the endpoint's configured API
		// version, which on 2025+ omits the payment intent from the invoice
		// payload entirely. Retrieve the invoice through our own client (pinned
		// to an API version that still exposes payment_intent) so we resolve the
		// same PI the inline finalize keyed on — otherwise we fall back to the
		// invoice id and record a duplicate row.
		if ( '' === $pi ) {
			$pi = $this->retrieve_invoice_payment_intent_id( (string) ( $data['id'] ?? '' ) );
		}
		return '' !== $pi ? $pi : (string) ( $data['id'] ?? '' );
	}

	/**
	 * Retrieve an invoice's payment-intent id directly from Stripe.
	 *
	 * Used as a fallback when the webhook payload does not include the payment
	 * intent (newer API versions removed it from the invoice object). Our own
	 * client is pinned to an API version that still returns the top-level
	 * `payment_intent`, so this reliably resolves it.
	 *
	 * @param string $invoice_id Stripe invoice id.
	 * @return string Payment-intent id, or empty string when unavailable.
	 */
	private function retrieve_invoice_payment_intent_id( string $invoice_id ): string {
		if ( '' === $invoice_id ) {
			return '';
		}
		$gateway = $this->gateway();
		$invoice = $gateway->request_idempotent( 'GET', 'invoices/' . rawurlencode( $invoice_id ), array() );
		if ( ! empty( $invoice['error'] ) ) {
			return '';
		}
		$pi = $invoice['payment_intent'] ?? '';
		return is_array( $pi ) ? (string) ( $pi['id'] ?? '' ) : (string) $pi;
	}

	/**
	 * Gateway scoped to the event's mode.
	 *
	 * @return StripeGateway
	 */
	private function gateway(): StripeGateway {
		if ( $this->event_gateway instanceof StripeGateway ) {
			return $this->event_gateway;
		}

		if ( $this->container->has( StripeGateway::class ) ) {
			return $this->container->get( StripeGateway::class );
		}

		return new StripeGateway( $this->container->get( \PaywallProjectAccess\Support\Settings::class ) );
	}

	/**
	 * Handle invoice failed event.
	 *
	 * @param array $data Event data.
	 */
	private function on_invoice_failed( array $data ): void {
		$user_id = $this->user_id_from( $data );
		if ( ! $user_id ) {
			return;
		}
		$is_woocommerce_managed = $this->is_woocommerce_managed_user( $user_id );
		if ( ! $is_woocommerce_managed ) {
			$this->service()->mark_past_due( $user_id );
		}
		$this->record_failed_payment( $user_id, $data );
		if ( ! $is_woocommerce_managed ) {
			do_action( 'ppaccess_payment_failed', $user_id, $data );
		}
	}

	/**
	 * Write a failed invoice into the transactions table.
	 *
	 * Until now a failed payment left no trace beyond the subscriber's live
	 * past_due status, which is overwritten the moment they recover or lapse —
	 * so there was no way to report on missed payments, or to see what was owed.
	 *
	 * One row per failed attempt. Stripe retries a declined invoice several
	 * times and each retry is a distinct webhook event, deduplicated upstream by
	 * event id, so retries record honestly rather than overwriting each other.
	 *
	 * gateway_txn_id is deliberately left null and the invoice id goes in
	 * gateway_session_id instead. on_invoice_paid() dedupes on the payment
	 * intent, and a failed row carrying that same id would make it treat the
	 * eventual successful payment as already recorded and drop the revenue.
	 *
	 * @param int   $user_id Subscriber user ID.
	 * @param array $data    Invoice event object.
	 */
	private function record_failed_payment( int $user_id, array $data ): void {
		$meta     = (array) ( $data['parent']['subscription_details']['metadata'] ?? $data['subscription_details']['metadata'] ?? array() );
		$level_id = (int) ( $meta['level_id'] ?? 0 );
		$amount   = isset( $data['amount_due'] ) ? (float) $data['amount_due'] / 100 : 0.0;
		$context  = array(
			'source'               => 'invoice_payment_failed',
			'invoice_id'           => (string) ( $data['id'] ?? '' ),
			'attempt_count'        => (int) ( $data['attempt_count'] ?? 0 ),
			'next_payment_attempt' => (int) ( $data['next_payment_attempt'] ?? 0 ),
			'failure_message'      => $this->invoice_failure_message( $data ),
			'billing_reason'       => (string) ( $data['billing_reason'] ?? '' ),
		);

		$this->transactions()->record(
			array(
				'user_id'            => $user_id,
				'level_id'           => $level_id,
				'gateway'            => 'stripe',
				'gateway_txn_id'     => null,
				'gateway_session_id' => (string) ( $data['id'] ?? '' ),
				'amount'             => $amount,
				'currency'           => strtoupper( (string) ( $data['currency'] ?? 'usd' ) ),
				'status'             => 'failed',
				'metadata'           => array_merge( $context, array( 'invoice' => $data ) ),
			)
		);

		$this->analytics()->payment_failed( $user_id, $context );
	}

	/**
	 * Best available human-readable reason an invoice failed.
	 *
	 * @param array $data Invoice event object.
	 * @return string Failure message, or an empty string.
	 */
	private function invoice_failure_message( array $data ): string {
		$candidates = array(
			$data['last_finalization_error']['message'] ?? null,
			$data['charge']['failure_message'] ?? null,
			$data['payments']['data'][0]['payment']['payment_intent']['last_payment_error']['message'] ?? null,
		);
		foreach ( $candidates as $message ) {
			if ( is_string( $message ) && '' !== $message ) {
				return $message;
			}
		}
		return '';
	}

	/**
	 * Handle payment intent succeeded event.
	 *
	 * @param array $data Event data.
	 */
	private function on_payment_intent_succeeded( array $data ): void {
		$metadata = (array) ( $data['metadata'] ?? array() );
		if ( 'one_time' === (string) ( $metadata['type'] ?? '' ) ) {
			// A one-time level paid after 3-D Secure, when the reader closed
			// the page before the browser could finish it.
			if ( $this->container->has( SubscriptionCheckoutService::class ) ) {
				$this->container->get( SubscriptionCheckoutService::class )->complete_one_time_payment( $data );
			}
			return;
		}
		if ( 'gift_subscription' !== (string) ( $metadata['type'] ?? '' ) && empty( $metadata['gift_id'] ) ) {
			return;
		}

		$gift_id = (int) ( $metadata['gift_id'] ?? 0 );
		$gift    = $gift_id > 0 ? $this->gifts()->find( $gift_id ) : $this->gifts()->find_by_payment_intent( (string) ( $data['id'] ?? '' ) );
		if ( ! $gift ) {
			return;
		}

		try {
			$this->gifts()->mark_paid( (int) $gift['id'], $data );
		} catch ( RuntimeException ) {
			return;
		}
	}

	/**
	 * Handle charge refunded event.
	 *
	 * @param array $data Event data.
	 */
	private function on_charge_refunded( array $data ): void {
		$txn_id = (string) ( $data['payment_intent'] ?? $data['id'] ?? '' );
		$txn    = $this->transactions()->find_by_gateway_txn( 'stripe', $txn_id );
		if ( ! $txn ) {
			return;
		}

		// Stripe reports the running total in minor units, so a late event
		// carries a smaller figure than one already stored. Keep the larger.
		$charged  = (int) ( $data['amount'] ?? 0 );
		$refunded = max( (int) round( (float) ( $txn['amount_refunded'] ?? 0 ) * 100 ), (int) ( $data['amount_refunded'] ?? 0 ) );
		$is_full  = $refunded >= $charged || 'refunded' === (string) $txn['status'];

		$status = $is_full ? 'refunded' : 'partially_refunded';
		$total  = $is_full ? max( $refunded, $charged ) : $refunded;

		$this->transactions()->update_refund( (int) $txn['id'], $status, $total / 100 );
	}
}
