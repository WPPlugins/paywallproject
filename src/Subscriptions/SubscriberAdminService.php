<?php
/**
 * Staff actions on one subscriber, shared by wp-admin and MCP.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Subscriptions;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are escaped at REST/admin output boundaries.

use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Gateways\Stripe\StripeGateway;
use PaywallProjectAccess\Gateways\Stripe\SubscriptionPeriod;
use PaywallProjectAccess\Support\ActorContext;
use PaywallProjectAccess\Support\AuditLog;
use PaywallProjectAccess\Support\AuditUnavailableException;
use PaywallProjectAccess\Support\OperationException;
use Throwable;
use WP_User;

/**
 * Staff writes to one subscriber. Every write that Stripe also holds goes to
 * Stripe first; when Stripe refuses, nothing in that write is saved here.
 *
 * @package PaywallProjectAccess
 */
final class SubscriberAdminService {

	public const META_SHIPPING = '_ppaccess_shipping_address';
	public const META_BILLING  = '_ppaccess_address';
	public const META_PHONE    = '_ppaccess_phone';

	private const META_WELCOME_SENT = '_ppaccess_welcome_email_sent';

	public const ADDRESS_LINES = array( 'line1', 'line2', 'city', 'state', 'postal_code', 'country' );
	public const SHIPPING_KEYS = array( 'name', ...self::ADDRESS_LINES );

	private const ADDRESSES = array(
		'shipping' => self::SHIPPING_KEYS,
		'billing'  => self::ADDRESS_LINES,
	);

	private const MAX_EMAIL_LENGTH = 100;
	private const MAX_LOGIN_LENGTH = 60;

	private const ENDED_STATUSES = array( Subscriber::STATUS_EXPIRED, Subscriber::STATUS_CANCELED, Subscriber::STATUS_PAST_DUE );

	public const REACTIVATE_RESUME = 'resume';
	public const REACTIVATE_NEW    = 'new_subscription';
	public const REACTIVATE_LOCAL  = 'local_only';

	private const ENDED_STRIPE_STATUSES     = array( 'canceled', 'incomplete_expired' );
	private const UNSETTLED_STRIPE_STATUSES = array( 'incomplete', 'unpaid', 'paused' );

	private const DEFER_MARGIN = 5 * MINUTE_IN_SECONDS;

	private const LOCK_PREFIX = 'ppaccess_subscription_lock_';
	private const LOCK_TTL    = 15 * MINUTE_IN_SECONDS;

	private const RETRY_PAUSE = 1;

	private const MAX_LIST_PAGES = 20;

	private const REQUIRES_CUSTOMER_CODES = array( 'subscription_payment_intent_requires_action', 'invoice_payment_intent_requires_action', 'authentication_required' );

	/**
	 * The lock the running commit holds, as name and value.
	 *
	 * @var array{0:string,1:string}|null
	 */
	private ?array $held_lock = null;

	/**
	 * Constructor.
	 *
	 * @param SubscriptionService $subscriptions Subscription service.
	 * @param StripeGateway       $stripe        Stripe gateway.
	 * @param AuditLog            $audit         Audit log.
	 * @param QuoteStore          $quotes        Preview quotes.
	 */
	public function __construct(
		private readonly SubscriptionService $subscriptions,
		private readonly StripeGateway $stripe,
		private readonly AuditLog $audit,
		private readonly QuoteStore $quotes
	) {}

	/**
	 * Add a subscriber by hand, or give a subscription to an existing account
	 * that has none. Nothing is created in Stripe.
	 *
	 * @param array<string,mixed> $fields email, level_id, and optionally first_name, last_name, status, expires (Y-m-d), payment_method, send_welcome_email (the set-password email), and send_site_welcome (the new_subscriber template, default true; false skips only the welcome this create would send).
	 * @param ActorContext        $actor  Who is adding.
	 * @return array{user_id:int,attached:bool} Attached is true when the email already had an account.
	 * @throws OperationException When the email or level is invalid, the email is taken by a subscriber, or the account cannot be created.
	 * @throws AuditUnavailableException When the audit log cannot record the create; no account is left behind.
	 */
	public function create( array $fields, ActorContext $actor ): array {
		$email      = (string) ( $fields['email'] ?? '' );
		$first_name = (string) ( $fields['first_name'] ?? '' );
		$last_name  = (string) ( $fields['last_name'] ?? '' );
		$level_id   = (int) ( $fields['level_id'] ?? 0 );
		$status     = (string) ( $fields['status'] ?? Subscriber::STATUS_ACTIVE );
		$expires    = (string) ( $fields['expires'] ?? '' );
		$gateway    = (string) ( $fields['payment_method'] ?? 'manual' );
		$set_pass   = ! empty( $fields['send_welcome_email'] );
		$welcome    = (bool) ( $fields['send_site_welcome'] ?? true );

		self::assert_email_valid( $email );
		$expires_at = self::parse_expiry( $expires );
		$level      = $this->subscriptions->levels()->find( $level_id );
		if ( null === $level ) {
			throw new OperationException( 'ppaccess_invalid_level', __( 'Please select a valid subscription level.', 'paywallproject' ), 400 );
		}
		AddOns::refuse_as_plan( $level );

		$existing = get_user_by( 'email', $email );
		$attached = $existing instanceof WP_User;
		if ( $attached ) {
			if ( '' !== (string) get_user_meta( $existing->ID, Subscriber::META_STATUS, true ) ) {
				throw new OperationException( 'ppaccess_email_taken', __( 'That email is already taken by a subscriber. Edit that subscriber instead.', 'paywallproject' ), 409 );
			}
			$user_id = (int) $existing->ID;
		} else {
			$user_id = 0;
		}

		$key = $this->begin(
			$actor,
			$user_id,
			array(
				'email'              => $email,
				'level_id'           => $level_id,
				'status'             => $status,
				'expires'            => $expires,
				'payment_method'     => $gateway,
				'send_welcome_email' => $set_pass,
				'send_site_welcome'  => $welcome,
				'attached'           => $attached,
			)
		);
		if ( ! $attached ) {
			$created = wp_create_user( self::login_for( $email ), wp_generate_password( 16, true ), $email );
			if ( is_wp_error( $created ) ) {
				$this->audit->fail( $key, $created->get_error_message() );
				throw new OperationException( 'ppaccess_user_not_created', $created->get_error_message(), 400 );
			}
			$user_id = (int) $created;
			try {
				$this->audit->retarget( $key, (string) $user_id );
			} catch ( AuditUnavailableException $e ) {
				$this->audit->fail( $key, $e->getMessage() );
				if ( ! function_exists( 'wp_delete_user' ) ) {
					require_once ABSPATH . 'wp-admin/includes/user.php';
				}
				wp_delete_user( $user_id );
				throw AuditUnavailableException::for_staff();
			}
		}
		$this->record_local(
			$key,
			function () use ( $user_id, $email, $first_name, $last_name, $level_id, $status, $expires_at, $gateway, $set_pass, $welcome, $attached, $actor ): void {
				$profile = array_filter(
					array(
						'first_name' => $first_name,
						'last_name'  => $last_name,
					),
					static fn( string $name ): bool => '' !== $name
				);
				if ( array() !== $profile ) {
					wp_update_user( array( 'ID' => $user_id ) + $profile );
				}

				PaymentHistory::mark_outside_checkout( $user_id, 'staff_create' );
				update_user_meta( $user_id, Subscriber::META_LEVEL_ID, $level_id );
				update_user_meta( $user_id, Subscriber::META_PAYMENT_GATEWAY, $gateway );
				if ( $expires_at > 0 ) {
					update_user_meta( $user_id, Subscriber::META_EXPIRES, $expires_at );
				}
				// WelcomeEmail skips a marked account. The mark lasts only while this
				// create's hooks run, so a later activation, such as a checkout, still sends the welcome.
				$skip_welcome = ! $welcome && '' === (string) get_user_meta( $user_id, self::META_WELCOME_SENT, true );
				if ( $skip_welcome ) {
					update_user_meta( $user_id, self::META_WELCOME_SENT, time() );
				}
				try {
					Subscriber::for_user( $user_id )?->set_status( $status, $actor->channel );

					do_action(
						'ppaccess_subscriber_created',
						$user_id,
						array(
							'source'   => 'admin_manual',
							'level_id' => $level_id,
						)
					);
				} finally {
					if ( $skip_welcome ) {
						delete_user_meta( $user_id, self::META_WELCOME_SENT );
					}
				}

				if ( $set_pass && ! $attached ) {
					$this->send_set_password_email( $user_id, $email, $first_name );
				}
			}
		);

		return array(
			'user_id'  => $user_id,
			'attached' => $attached,
		);
	}

	/**
	 * Change profile fields. A changed name, email, or shipping address goes to
	 * the Stripe customer first; when Stripe refuses, no field is saved.
	 *
	 * @param int                 $user_id User ID.
	 * @param array<string,mixed> $changes Any of first_name, last_name, email, phone, and the address arrays shipping and billing. A missing key, an empty email, or an empty address keeps the stored value.
	 * @param ActorContext        $actor   Who is editing.
	 * @return SubscriptionActionResult
	 * @throws OperationException When the subscriber is missing, the email is invalid or taken, Stripe refuses, or the audit log cannot record it.
	 */
	public function update_profile( int $user_id, array $changes, ActorContext $actor ): SubscriptionActionResult {
		$subscriber = $this->subscriber( $user_id );
		$current    = $this->profile( $subscriber );
		$next       = $current;
		foreach ( array( 'first_name', 'last_name', 'email', 'phone' ) as $field ) {
			if ( isset( $changes[ $field ] ) ) {
				$next[ $field ] = (string) $changes[ $field ];
			}
		}
		if ( '' === $next['email'] ) {
			$next['email'] = $current['email'];
		}
		foreach ( self::ADDRESSES as $field => $keys ) {
			$address = self::address( (array) ( $changes[ $field ] ?? array() ), $keys );
			if ( array() !== array_filter( $address ) ) {
				$next[ $field ] = $address;
			}
		}

		$diff = array_filter( $next, static fn( mixed $value, string $field ): bool => $value !== $current[ $field ], ARRAY_FILTER_USE_BOTH );
		if ( array() === $diff ) {
			return new SubscriptionActionResult( $subscriber->status(), SubscriptionActionResult::UNCHANGED, __( 'The profile already has these values. Nothing changed.', 'paywallproject' ) );
		}
		if ( isset( $diff['email'] ) ) {
			$this->assert_email_available( $user_id, $next['email'] );
		}

		$synced      = array() !== array_intersect_key( $diff, array_flip( array( 'first_name', 'last_name', 'email', 'shipping' ) ) );
		$params      = $synced ? $this->customer_params( $next, isset( $diff['email'] ) ) : array();
		$customer_id = $subscriber->customer_id();
		$local_only  = match ( true ) {
			array() === $params              => null,
			'' === $customer_id              => __( 'This subscriber has no Stripe customer, so the change was saved here only.', 'paywallproject' ),
			! $this->stripe->is_configured() => __( 'Stripe is not configured, so the change was saved here only.', 'paywallproject' ),
			default                          => null,
		};
		$in_stripe = array() !== $params && null === $local_only;

		$key = $this->begin( $actor, $user_id, $diff );
		if ( $in_stripe ) {
			$this->assert_stripe_accepted(
				$key,
				$this->stripe->update_customer( $customer_id, $params, $key ),
				/* translators: %s: Stripe error message. */
				__( 'Stripe refused the profile change, so no profile field was saved: %s', 'paywallproject' )
			);
		}

		$this->record_local(
			$key,
			static function () use ( $user_id, $diff, $in_stripe ): void {
				if ( isset( $diff['email'] ) ) {
					$updated = wp_update_user(
						array(
							'ID'         => $user_id,
							'user_email' => $diff['email'],
						)
					);
					if ( is_wp_error( $updated ) ) {
						/* translators: %s: error message. */
						$message = sprintf( __( 'This site could not save the new email, so no profile field was saved here: %s', 'paywallproject' ), $updated->get_error_message() );
						throw new OperationException( 'ppaccess_email_not_saved', $in_stripe ? $message . ' ' . __( 'The Stripe customer already has the change.', 'paywallproject' ) : $message, 500 );
					}
				}
				$meta = array(
					'first_name' => 'first_name',
					'last_name'  => 'last_name',
					'shipping'   => self::META_SHIPPING,
					'billing'    => self::META_BILLING,
					'phone'      => self::META_PHONE,
				);
				foreach ( array_intersect_key( $meta, $diff ) as $field => $meta_key ) {
					if ( 'phone' === $field && '' === $diff[ $field ] ) {
						delete_user_meta( $user_id, $meta_key );
					} else {
						update_user_meta( $user_id, $meta_key, $diff[ $field ] );
					}
				}
			},
			$in_stripe ? array( $customer_id ) : array(),
			(string) $local_only
		);

		if ( null !== $local_only ) {
			return new SubscriptionActionResult( $subscriber->status(), SubscriptionActionResult::LOCAL_ONLY, $local_only );
		}
		return new SubscriptionActionResult(
			$subscriber->status(),
			SubscriptionActionResult::CHANGED,
			$in_stripe
				? __( 'The profile is updated here and on the Stripe customer.', 'paywallproject' )
				: __( 'The profile is updated here. Stripe needed no change.', 'paywallproject' )
		);
	}

	/**
	 * Quote a new expiry date: what changes here and in Stripe. set_expiry()
	 * applies exactly this quote.
	 *
	 * @param int          $user_id User ID.
	 * @param string       $expires New expiry as Y-m-d, or an empty string for never.
	 * @param ActorContext $actor   Who will set it.
	 * @return array<string,mixed> quote_id, user_id, expires_at, current_expires_at, updates_stripe, stripe_subscription_id, stripe_mode, message.
	 * @throws OperationException When the subscriber is missing or the date is malformed.
	 * @throws \RuntimeException When the quote cannot be stored.
	 */
	public function preview_expiry( int $user_id, string $expires, ActorContext $actor ): array {
		$subscriber = $this->subscriber( $user_id );
		$expires_at = self::parse_expiry( $expires );
		$plan       = $this->expiry_plan( $subscriber, $expires, $expires_at );
		$quote_id   = $this->quotes->put(
			$user_id,
			array(
				'operation'     => 'set_expiry',
				'actor_user_id' => $actor->user_id,
				'expires'       => $expires,
			),
			array( 'stripe_subscription_id' => $plan['subscription_id'] ),
			$this->stripe->mode(),
			time()
		);
		return array(
			'quote_id'               => $quote_id,
			'user_id'                => $user_id,
			'expires_at'             => $expires_at,
			'current_expires_at'     => $subscriber->expires_at(),
			'updates_stripe'         => '' !== $plan['subscription_id'],
			'stripe_subscription_id' => $plan['subscription_id'],
			'stripe_mode'            => $this->stripe->mode(),
			'message'                => $plan['message'],
		);
	}

	/**
	 * Apply a quote from preview_expiry(): the Stripe period end first, then
	 * the expiry here.
	 *
	 * @param int          $user_id  User ID.
	 * @param string       $quote_id Quote from preview_expiry().
	 * @param ActorContext $actor    Who is setting it.
	 * @return SubscriptionActionResult
	 * @throws OperationException When the subscriber is missing; when the quote is unknown, used, expired, for someone else, or stale; when Stripe refuses; or when the audit log cannot record it.
	 */
	public function set_expiry( int $user_id, string $quote_id, ActorContext $actor ): SubscriptionActionResult {
		$subscriber = $this->subscriber( $user_id );
		$invalid    = new OperationException( 'ppaccess_quote_invalid', __( 'This quote is unknown, expired, already used, or for another subscriber or person. Preview the expiry again.', 'paywallproject' ), 409 );
		$quote      = $this->quotes->peek( $quote_id );
		$inputs     = (array) ( $quote['inputs'] ?? array() );
		if ( null === $quote || (int) $quote['user_id'] !== $user_id || 'set_expiry' !== ( $inputs['operation'] ?? '' ) || (int) ( $inputs['actor_user_id'] ?? -1 ) !== $actor->user_id ) {
			throw $invalid;
		}
		$expires = (string) ( $inputs['expires'] ?? '' );
		$plan    = $this->expiry_plan( $subscriber, $expires, self::parse_expiry( $expires ) );
		if ( $this->stripe->mode() !== $quote['stripe_mode'] || (string) ( $quote['amounts']['stripe_subscription_id'] ?? '' ) !== $plan['subscription_id'] ) {
			throw new OperationException( 'ppaccess_quote_stale', __( 'The subscriber or the Stripe mode changed after the preview. Preview the expiry again.', 'paywallproject' ), 409 );
		}
		if ( null === $this->quotes->take( $quote_id ) ) {
			throw $invalid;
		}
		return $this->commit_expiry( $subscriber, $expires, $plan, $actor );
	}

	/**
	 * Set the expiry from a staff form that shows the date it saves, so it
	 * needs no preview: the Stripe period end first, then the expiry here.
	 *
	 * @param int          $user_id User ID.
	 * @param string       $expires New expiry as Y-m-d, or an empty string for never.
	 * @param ActorContext $actor   Who is setting it.
	 * @return SubscriptionActionResult
	 * @throws OperationException When the subscriber is missing, the date is malformed, Stripe refuses, or the audit log cannot record it.
	 */
	public function apply_expiry( int $user_id, string $expires, ActorContext $actor ): SubscriptionActionResult {
		$subscriber = $this->subscriber( $user_id );
		return $this->commit_expiry( $subscriber, $expires, $this->expiry_plan( $subscriber, $expires, self::parse_expiry( $expires ) ), $actor );
	}

	/**
	 * @param Subscriber                                                                  $subscriber Subscriber.
	 * @param string                                                                      $expires    New expiry as Y-m-d, or empty for never.
	 * @param array{subscription_id:string,local_only:bool,unchanged:bool,message:string} $plan       From expiry_plan().
	 * @param ActorContext                                                                $actor      Who is setting it.
	 * @return SubscriptionActionResult
	 * @throws OperationException When Stripe refuses or the audit log cannot record it.
	 */
	private function commit_expiry( Subscriber $subscriber, string $expires, array $plan, ActorContext $actor ): SubscriptionActionResult {
		if ( $plan['unchanged'] ) {
			return new SubscriptionActionResult( $subscriber->status(), SubscriptionActionResult::UNCHANGED, $plan['message'] );
		}
		$user_id    = $subscriber->id();
		$expires_at = self::parse_expiry( $expires );
		$key        = $this->begin( $actor, $user_id, array( 'expires_at' => $expires_at ) );
		if ( '' !== $plan['subscription_id'] ) {
			$this->assert_stripe_accepted(
				$key,
				$this->stripe->update_subscription_period_end( $plan['subscription_id'], $expires_at, $key ),
				/* translators: %s: Stripe error message. */
				__( 'Stripe refused the new expiry date, so it was not saved: %s', 'paywallproject' )
			);
		}
		$this->record_local(
			$key,
			static function () use ( $user_id, $expires_at ): void {
				PaymentHistory::mark_outside_checkout( $user_id, 'staff_expiry' );
				if ( 0 === $expires_at ) {
					delete_user_meta( $user_id, Subscriber::META_EXPIRES );
				} else {
					update_user_meta( $user_id, Subscriber::META_EXPIRES, $expires_at );
				}
			},
			'' !== $plan['subscription_id'] ? array( $plan['subscription_id'] ) : array(),
			$plan['local_only'] ? $plan['message'] : ''
		);

		return new SubscriptionActionResult(
			$subscriber->status(),
			$plan['local_only'] ? SubscriptionActionResult::LOCAL_ONLY : SubscriptionActionResult::CHANGED,
			$plan['message']
		);
	}

	/**
	 * Point the subscriber at other Stripe records. Changes IDs here only. When
	 * Stripe is configured, a new ID must exist there.
	 *
	 * @param int          $user_id         User ID.
	 * @param string|null  $customer_id     New customer ID, an empty string to clear it, or null to keep it.
	 * @param string|null  $subscription_id New subscription ID, an empty string to clear it, or null to keep it.
	 * @param ActorContext $actor           Who is relinking.
	 * @return SubscriptionActionResult
	 * @throws OperationException When the subscriber is missing, Stripe has no such record, or the audit log cannot record it.
	 */
	public function relink_stripe_ids( int $user_id, ?string $customer_id, ?string $subscription_id, ActorContext $actor ): SubscriptionActionResult {
		$subscriber = $this->subscriber( $user_id );
		$links      = array(
			'stripe_customer_id'     => array( Subscriber::META_CUSTOMER_ID, $subscriber->customer_id(), $customer_id ),
			'stripe_subscription_id' => array( Subscriber::META_SUBSCRIPTION, $subscriber->subscription_id(), $subscription_id ),
		);
		$changes    = array();
		$writes     = array();
		foreach ( $links as $field => list( $meta_key, $from, $to ) ) {
			$to = null === $to ? $from : trim( $to );
			if ( $to !== $from ) {
				$changes[ $field ]   = array(
					'from' => $from,
					'to'   => $to,
				);
				$writes[ $meta_key ] = $to;
			}
		}
		if ( array() === $changes ) {
			return new SubscriptionActionResult( $subscriber->status(), SubscriptionActionResult::UNCHANGED, __( 'The Stripe IDs already have these values. Nothing changed.', 'paywallproject' ) );
		}

		foreach ( $changes as $field => $change ) {
			$this->assert_not_linked_elsewhere( $user_id, $links[ $field ][0], $change['to'] );
		}
		$checked = $this->stripe->is_configured();
		if ( $checked ) {
			foreach ( $changes as $field => $change ) {
				if ( '' !== $change['to'] ) {
					$this->assert_in_stripe( $field, $change['to'] );
				}
			}
			$this->assert_subscription_belongs(
				$user_id,
				$changes['stripe_customer_id']['to'] ?? $subscriber->customer_id(),
				$changes['stripe_subscription_id']['to'] ?? $subscriber->subscription_id()
			);
			// Another save may have taken an ID during the Stripe calls above.
			foreach ( $changes as $field => $change ) {
				$this->assert_not_linked_elsewhere( $user_id, $links[ $field ][0], $change['to'] );
			}
		}

		$key = $this->begin( $actor, $user_id, $changes );
		$this->record_local(
			$key,
			static function () use ( $user_id, $writes ): void {
				PaymentHistory::mark_outside_checkout( $user_id, 'relink' );
				foreach ( $writes as $meta_key => $to ) {
					if ( '' === $to ) {
						delete_user_meta( $user_id, $meta_key );
					} else {
						update_user_meta( $user_id, $meta_key, $to );
					}
				}
			},
			array_values( array_filter( $writes ) ),
			'Relinked here only. Nothing changed in Stripe.'
		);

		return new SubscriptionActionResult(
			$subscriber->status(),
			SubscriptionActionResult::CHANGED,
			$checked
				? __( 'The Stripe IDs are changed here. Nothing changed in Stripe.', 'paywallproject' )
				: __( 'The Stripe IDs are changed here. Stripe is not configured, so they were not checked.', 'paywallproject' )
		);
	}

	/**
	 * Cancel now or at the end of the paid period.
	 *
	 * @param int          $user_id User ID.
	 * @param CancelWhen   $when    When the cancel takes effect.
	 * @param ActorContext $actor   Who is cancelling.
	 * @return SubscriptionActionResult
	 * @throws AuditUnavailableException When the audit log cannot record it; OperationException when the subscriber is missing or WooCommerce manages it; RuntimeException when Stripe refuses.
	 */
	public function cancel( int $user_id, CancelWhen $when, ActorContext $actor ): SubscriptionActionResult {
		$subscriber    = $this->subscriber( $user_id );
		$at_period_end = CancelWhen::PeriodEnd === $when;
		$target        = $at_period_end ? Subscriber::STATUS_PENDING_CANCEL : Subscriber::STATUS_CANCELED;
		$status        = $subscriber->status();
		if ( $target === $status || Subscriber::STATUS_CANCELED === $status ) {
			return new SubscriptionActionResult(
				$status,
				SubscriptionActionResult::UNCHANGED,
				Subscriber::STATUS_CANCELED === $status
					? __( 'This subscription is already canceled. Nothing changed.', 'paywallproject' )
					: __( 'This subscription is already set to cancel at the end of the period. Nothing changed.', 'paywallproject' )
			);
		}
		$this->refuse_woocommerce( $subscriber );

		$subscription_id = $subscriber->subscription_id();
		try {
			$local_only = $this->subscriptions->cancel_allowing_local_only( $user_id, $at_period_end, $actor );
		} catch ( AuditUnavailableException $e ) {
			throw AuditUnavailableException::for_staff();
		}
		if ( SubscriptionService::ALREADY_CANCELED === $local_only ) {
			return new SubscriptionActionResult( Subscriber::STATUS_CANCELED, SubscriptionActionResult::UNCHANGED, __( 'This subscription is already canceled. Nothing changed.', 'paywallproject' ) );
		}
		if ( null === $local_only ) {
			return new SubscriptionActionResult(
				$target,
				SubscriptionActionResult::CHANGED,
				$at_period_end
					? __( 'The subscription will cancel at the end of the paid period, in Stripe and here.', 'paywallproject' )
					: __( 'The subscription is canceled now, in Stripe and here.', 'paywallproject' )
			);
		}

		$reason = match ( $local_only ) {
			SubscriptionService::LOCAL_ONLY_NO_SUBSCRIPTION_ID    => __( 'There is no Stripe subscription ID, so nothing was canceled in Stripe.', 'paywallproject' ),
			SubscriptionService::LOCAL_ONLY_STRIPE_NOT_CONFIGURED => __( 'Stripe is not configured, so nothing was canceled in Stripe.', 'paywallproject' ),
			/* translators: %s: Stripe subscription ID. */
			default                                               => sprintf( __( 'Stripe has no subscription %s, so nothing was left to cancel there.', 'paywallproject' ), $subscription_id ),
		};
		return new SubscriptionActionResult( $target, SubscriptionActionResult::LOCAL_ONLY, $reason . ' ' . __( 'The cancel was recorded here only.', 'paywallproject' ) );
	}

	/**
	 * Undo a cancel at period end.
	 *
	 * @param int          $user_id User ID.
	 * @param ActorContext $actor   Who is resuming.
	 * @return SubscriptionActionResult
	 * @throws OperationException When the subscriber is missing, WooCommerce manages it, it is not set to cancel at period end, or it has no Stripe subscription.
	 * @throws AuditUnavailableException When the audit log cannot record it.
	 */
	public function resume( int $user_id, ActorContext $actor ): SubscriptionActionResult {
		$subscriber = $this->subscriber( $user_id );
		$status     = $subscriber->status();
		if ( Subscriber::STATUS_ACTIVE === $status || Subscriber::STATUS_TRIALING === $status ) {
			return new SubscriptionActionResult( $status, SubscriptionActionResult::UNCHANGED, __( 'This subscription is already active. Nothing changed.', 'paywallproject' ) );
		}
		$this->refuse_woocommerce( $subscriber );
		if ( Subscriber::STATUS_PENDING_CANCEL !== $status ) {
			throw new OperationException(
				'ppaccess_not_resumable',
				/* translators: %s: subscription status. */
				sprintf( __( 'Only a subscription set to cancel at the end of the period can be resumed. This one is %s.', 'paywallproject' ), $status ),
				409
			);
		}
		if ( '' === $subscriber->subscription_id() ) {
			throw new OperationException( 'ppaccess_no_stripe_subscription', __( 'There is no Stripe subscription to resume. Set the status in the subscriber editor instead.', 'paywallproject' ), 409 );
		}

		try {
			$this->subscriptions->resume( $user_id, $actor );
		} catch ( AuditUnavailableException $e ) {
			throw AuditUnavailableException::for_staff();
		}
		return new SubscriptionActionResult( Subscriber::STATUS_ACTIVE, SubscriptionActionResult::CHANGED, __( 'The subscription is active again and renews as normal, in Stripe and here.', 'paywallproject' ) );
	}

	/**
	 * Quote bringing a subscriber back to active. A subscription set to cancel
	 * at period end resumes, including one that Stripe cancels while this site
	 * shows it active. An ended one gets a new Stripe subscription on its level.
	 *
	 * @param int          $user_id  User ID.
	 * @param int          $level_id Level for a new subscription; 0 keeps the current one. Only a new subscription can change it.
	 * @param string       $expires  First billing date as Y-m-d, or empty to charge now.
	 * @param ActorContext $actor    Who will reactivate.
	 * @return array<string,mixed> The quote; see quote().
	 * @throws OperationException When the subscriber is missing, already active, or has an unpaid invoice; the date is malformed; WooCommerce manages it; the level differs on a resume; Stripe holds a subscription that blocks it; or Stripe does not answer.
	 */
	public function preview_reactivation( int $user_id, int $level_id, string $expires, ActorContext $actor ): array {
		$subscriber = $this->subscriber( $user_id );
		$plan       = $this->reactivation_plan( $subscriber, $level_id, self::parse_expiry( $expires ), true );
		self::refuse_unpaid( $subscriber, $plan );
		if ( self::REACTIVATE_NEW !== $plan['action'] && $level_id > 0 && $level_id !== $subscriber->level_id() ) {
			throw new OperationException( 'ppaccess_level_mismatch', __( 'Reactivating this subscriber keeps its current level. Change the level with preview-plan-change afterwards.', 'paywallproject' ), 409 );
		}
		return $this->quote( 'reactivate', $subscriber, $plan, $expires, $actor );
	}

	/**
	 * Commit a quote from preview_reactivation().
	 *
	 * @param int          $user_id  User ID.
	 * @param string       $quote_id Quote from preview_reactivation().
	 * @param int          $level_id Level the caller expects; must be the quote's.
	 * @param ActorContext $actor    Who is reactivating.
	 * @return array<string,mixed> See commit_result().
	 * @throws OperationException When the quote is unknown, used, expired, for someone or something else, or stale; another change holds the subscriber; or Stripe refuses or does not answer.
	 * @throws \RuntimeException When Stripe refuses a resume.
	 */
	public function reactivate( int $user_id, string $quote_id, int $level_id, ActorContext $actor ): array {
		return $this->locked(
			$user_id,
			function () use ( $user_id, $quote_id, $level_id, $actor ): array {
				list( $subscriber, $plan, $quote ) = $this->take_quote( 'reactivate', $user_id, $quote_id, $level_id, $actor );
				return $this->commit_reactivation( $subscriber, $plan, $actor, self::quoted( $quote ) ) + self::quoted( $quote );
			}
		);
	}

	/**
	 * Reactivate from the subscriber editor.
	 *
	 * @param int          $user_id  User ID.
	 * @param int          $level_id Level for a new subscription; 0 keeps the current one.
	 * @param string       $expires  First billing date as Y-m-d, or empty to charge now.
	 * @param ActorContext $actor    Who is reactivating.
	 * @return array<string,mixed> See commit_result().
	 * @throws OperationException When the subscriber is missing or already active, the date is malformed, another change holds the subscriber, Stripe holds a subscription that blocks it, or Stripe refuses or does not answer.
	 * @throws \RuntimeException When Stripe refuses a resume.
	 */
	public function apply_reactivation( int $user_id, int $level_id, string $expires, ActorContext $actor ): array {
		$subscriber   = $this->subscriber( $user_id );
		$access_until = self::parse_expiry( $expires );
		return $this->locked( $user_id, fn(): array => $this->commit_reactivation( $subscriber, $this->reactivation_plan( $subscriber, $level_id, $access_until ), $actor ) );
	}

	/**
	 * Quote a new Stripe subscription for a subscriber who has none running.
	 *
	 * @param int          $user_id  User ID.
	 * @param int          $level_id Level to subscribe to; 0 keeps the current one.
	 * @param string       $expires  First billing date as Y-m-d, or empty to charge now.
	 * @param ActorContext $actor    Who will add it.
	 * @return array<string,mixed> The quote; see quote().
	 * @throws OperationException When the subscriber is missing, has no Stripe customer, or Stripe holds a subscription for the customer; the date is malformed; the level has no Stripe price; or Stripe does not answer.
	 */
	public function preview_add_subscription( int $user_id, int $level_id, string $expires, ActorContext $actor ): array {
		$subscriber = $this->subscriber( $user_id );
		return $this->quote( 'add_subscription', $subscriber, $this->new_subscription_plan( $subscriber, $level_id, self::parse_expiry( $expires ) ), $expires, $actor );
	}

	/**
	 * Commit a quote from preview_add_subscription().
	 *
	 * @param int          $user_id  User ID.
	 * @param string       $quote_id Quote from preview_add_subscription().
	 * @param int          $level_id Level the caller expects; must be the quote's.
	 * @param ActorContext $actor    Who is adding.
	 * @return array<string,mixed> See commit_result().
	 * @throws OperationException When the quote is unknown, used, expired, for someone or something else, or stale; another change holds the subscriber; or Stripe refuses or does not answer.
	 */
	public function add_subscription( int $user_id, string $quote_id, int $level_id, ActorContext $actor ): array {
		return $this->locked(
			$user_id,
			function () use ( $user_id, $quote_id, $level_id, $actor ): array {
				list( $subscriber, $plan, $quote ) = $this->take_quote( 'add_subscription', $user_id, $quote_id, $level_id, $actor );
				return $this->start_subscription( $subscriber, $plan, $actor, self::quoted( $quote ) ) + self::quoted( $quote );
			}
		);
	}

	/**
	 * Add a subscription from the subscriber editor.
	 *
	 * @param int          $user_id  User ID.
	 * @param int          $level_id Level to subscribe to; 0 keeps the current one.
	 * @param string       $expires  First billing date as Y-m-d, or empty to charge now.
	 * @param ActorContext $actor    Who is adding.
	 * @return array<string,mixed> See commit_result().
	 * @throws OperationException When the subscription cannot start; see preview_add_subscription().
	 */
	public function apply_add_subscription( int $user_id, int $level_id, string $expires, ActorContext $actor ): array {
		$subscriber   = $this->subscriber( $user_id );
		$access_until = self::parse_expiry( $expires );
		return $this->locked( $user_id, fn(): array => $this->start_subscription( $subscriber, $this->new_subscription_plan( $subscriber, $level_id, $access_until ), $actor ) );
	}

	/**
	 * What reactivating does.
	 *
	 * @param Subscriber $subscriber   Subscriber.
	 * @param int        $level_id     Level for a new subscription; 0 keeps the current one.
	 * @param int        $access_until First billing time, or 0 to charge now.
	 * @param bool       $read_pending Read Stripe for a pending cancel too, as the tools do, so an unpaid or ended subscription is not resumed blind. The editor skips it to keep its save to one Stripe call.
	 * @return array<string,mixed> See plan().
	 * @throws OperationException When WooCommerce manages it, it is already active, Stripe holds a subscription that blocks it, or Stripe does not answer.
	 */
	private function reactivation_plan( Subscriber $subscriber, int $level_id, int $access_until, bool $read_pending = false ): array {
		$this->refuse_woocommerce( $subscriber );
		$active         = in_array( $subscriber->status(), array( Subscriber::STATUS_ACTIVE, Subscriber::STATUS_TRIALING ), true );
		$plan           = $this->plan( $subscriber, $level_id, $access_until );
		$already_active = new OperationException( 'ppaccess_already_active', __( 'This subscription is already active, in Stripe and here. Nothing to reactivate.', 'paywallproject' ), 409 );

		if ( ! $this->stripe->is_configured() ) {
			if ( $active ) {
				throw $already_active;
			}
			return array( 'note' => __( 'Stripe is not configured, so nothing changes in Stripe and nothing is charged.', 'paywallproject' ) ) + $plan;
		}
		$subscription_id = $subscriber->subscription_id();
		if ( Subscriber::STATUS_PENDING_CANCEL === $subscriber->status() && '' !== $subscription_id && ! $read_pending ) {
			return array(
				'action'          => self::REACTIVATE_RESUME,
				'subscription_id' => $subscription_id,
			) + $plan;
		}
		list( $stored, $others ) = $this->open_subscriptions( $subscriber );
		if ( array() !== $stored ) {
			self::refuse_unsettled( $stored );
			$found = array(
				'subscription_id' => $subscription_id,
				'stripe_status'   => (string) $stored['status'],
			) + $plan;
			if ( ! empty( $stored['cancel_at_period_end'] ) ) {
				return array(
					'action' => self::REACTIVATE_RESUME,
					'drift'  => $active,
				) + $found;
			}
			if ( $active ) {
				throw $already_active;
			}
			return array(
				'period_end' => SubscriptionPeriod::end( $stored ),
				/* translators: 1: Stripe subscription ID, 2: its Stripe status. */
				'note'       => sprintf( __( 'Stripe subscription %1$s is already running (%2$s), so nothing changes in Stripe and nothing is charged.', 'paywallproject' ), $subscription_id, $stored['status'] ),
			) + $found;
		}
		self::refuse_unlinked( $others );
		if ( $active ) {
			throw new OperationException( 'ppaccess_active_without_stripe', __( 'This site shows the subscriber active, but Stripe has no running subscription for it. Start one with preview-add-subscription.', 'paywallproject' ), 409 );
		}
		if ( '' === $plan['customer_id'] ) {
			return array( 'note' => __( 'There is no Stripe customer, so nothing changes in Stripe and nothing is charged.', 'paywallproject' ) ) + $plan;
		}
		$level = $plan['level_id'] > 0 ? $this->subscriptions->levels()->find( $plan['level_id'] ) : null;
		if ( null === $level || '' === (string) $level->stripe_price_id ) {
			return array( 'note' => __( 'The level has no Stripe price, so nothing changes in Stripe and nothing is charged.', 'paywallproject' ) ) + $plan;
		}
		return array(
			'action'   => self::REACTIVATE_NEW,
			'price_id' => (string) $level->stripe_price_id,
		) + $plan;
	}

	/**
	 * A new Stripe subscription, refused while Stripe holds an open one for the customer.
	 *
	 * @param Subscriber $subscriber   Subscriber.
	 * @param int        $level_id     Level; 0 keeps the current one.
	 * @param int        $access_until First billing time, or 0 to charge now.
	 * @return array<string,mixed> See plan().
	 * @throws OperationException When it cannot start.
	 */
	private function new_subscription_plan( Subscriber $subscriber, int $level_id, int $access_until ): array {
		$this->refuse_woocommerce( $subscriber );
		$plan = $this->plan( $subscriber, $level_id, $access_until );
		if ( '' === $plan['customer_id'] ) {
			throw new OperationException( 'ppaccess_no_stripe_customer', __( 'No Stripe customer ID on this subscriber.', 'paywallproject' ), 409 );
		}
		$level = $plan['level_id'] > 0 ? $this->subscriptions->levels()->find( $plan['level_id'] ) : null;
		if ( null === $level || '' === (string) $level->stripe_price_id ) {
			throw new OperationException( 'ppaccess_no_stripe_price', __( 'The selected level has no Stripe price ID configured.', 'paywallproject' ), 400 );
		}
		if ( ! $this->stripe->is_configured() ) {
			throw new OperationException( 'ppaccess_stripe_not_configured', __( 'Stripe is not configured.', 'paywallproject' ), 409 );
		}
		list( $stored, $others ) = $this->open_subscriptions( $subscriber );
		if ( array() !== $stored ) {
			self::refuse_unsettled( $stored );
			throw new OperationException(
				'ppaccess_subscription_active',
				/* translators: %s: Stripe subscription ID. */
				sprintf( __( 'This subscriber already has an active Stripe subscription, %s, so no new one was started. Cancel it first, or use reactivate-subscription.', 'paywallproject' ), $subscriber->subscription_id() ),
				409
			);
		}
		self::refuse_unlinked( $others );
		return array(
			'action'   => self::REACTIVATE_NEW,
			'price_id' => (string) $level->stripe_price_id,
		) + $plan;
	}

	/**
	 * A plan that changes nothing in Stripe, for the plan builders to refine.
	 *
	 * @param Subscriber $subscriber   Subscriber.
	 * @param int        $level_id     Level; 0 keeps the current one.
	 * @param int        $access_until First billing time, or 0 to charge now.
	 * @return array{action:string,subscription_id:string,customer_id:string,level_id:int,price_id:string,access_until:int,deferred:bool,drift:bool,stripe_status:string,period_end:int,note:string}
	 */
	private function plan( Subscriber $subscriber, int $level_id, int $access_until ): array {
		if ( $level_id > 0 ) {
			AddOns::refuse_as_plan( $this->subscriptions->levels()->find( $level_id ) );
		}
		return array(
			'action'          => self::REACTIVATE_LOCAL,
			'subscription_id' => '',
			'customer_id'     => $subscriber->customer_id(),
			'level_id'        => $level_id > 0 ? $level_id : $subscriber->level_id(),
			'price_id'        => '',
			'access_until'    => $access_until,
			// A first billing date this close is charged now, so the quote, the commit, and the gateway agree.
			'deferred'        => $access_until > time() + self::DEFER_MARGIN,
			'drift'           => false,
			'stripe_status'   => '',
			'period_end'      => 0,
			'note'            => '',
		);
	}

	/**
	 * The stored subscription when Stripe has not ended it, and the IDs of the
	 * customer's other subscriptions that Stripe has not ended.
	 *
	 * @param Subscriber $subscriber Subscriber.
	 * @return array{0:array<string,mixed>,1:list<string>}
	 * @throws OperationException When Stripe does not answer, so an open subscription is not mistaken for none.
	 */
	private function open_subscriptions( Subscriber $subscriber ): array {
		$customer_id     = $subscriber->customer_id();
		$subscription_id = $subscriber->subscription_id();
		if ( '' === $customer_id ) {
			if ( '' === $subscription_id ) {
				return array( array(), array() );
			}
			$subscription = $this->stripe->retrieve_subscription( $subscription_id );
			if ( 'resource_missing' === ( $subscription['error']['code'] ?? '' ) ) {
				return array( array(), array() );
			}
			if ( ! empty( $subscription['error'] ) || array() === $subscription ) {
				throw self::unavailable( $subscription );
			}
			return array( in_array( $subscription['status'] ?? '', self::ENDED_STRIPE_STATUSES, true ) ? array() : $subscription, array() );
		}

		$stored = array();
		$others = array();
		$query  = array(
			'customer' => $customer_id,
			'status'   => 'all',
			'limit'    => 100,
		);
		for ( $page = 0; $page < self::MAX_LIST_PAGES; $page++ ) {
			$list = $this->stripe->request_idempotent( 'GET', 'subscriptions', $query );
			if ( ! empty( $list['error'] ) || ! is_array( $list['data'] ?? null ) ) {
				throw self::unavailable( $list );
			}
			foreach ( $list['data'] as $subscription ) {
				if ( in_array( $subscription['status'] ?? '', self::ENDED_STRIPE_STATUSES, true ) || AddOns::is_addon_object( (array) $subscription ) ) {
					continue;
				}
				if ( '' !== $subscription_id && ( $subscription['id'] ?? '' ) === $subscription_id ) {
					$stored = $subscription;
				} else {
					$others[] = (string) ( $subscription['id'] ?? '' );
				}
			}
			$last = end( $list['data'] );
			if ( empty( $list['has_more'] ) ) {
				return array( $stored, $others );
			}
			if ( ! is_array( $last ) || '' === (string) ( $last['id'] ?? '' ) ) {
				break;
			}
			$query['starting_after'] = (string) $last['id'];
		}
		throw self::unavailable( array( 'error' => array( 'message' => 'too many subscriptions to list' ) ) );
	}

	/**
	 * @param array<string,mixed> $response What Stripe answered.
	 * @return OperationException
	 */
	private static function unavailable( array $response ): OperationException {
		/* translators: %s: Stripe error message. */
		return new OperationException( 'ppaccess_stripe_unavailable', sprintf( __( 'Stripe did not say which subscriptions this customer has (%s), so nothing was changed.', 'paywallproject' ), self::stripe_error( $response ) ), 502 );
	}

	/**
	 * @param array<string,mixed> $subscription An open Stripe subscription.
	 * @return void
	 * @throws OperationException When it waits on a payment or is paused, so a second subscription could bill alongside it.
	 */
	private static function refuse_unsettled( array $subscription ): void {
		$status = (string) ( $subscription['status'] ?? '' );
		if ( ! in_array( $status, self::UNSETTLED_STRIPE_STATUSES, true ) ) {
			return;
		}
		throw new OperationException(
			'ppaccess_subscription_unsettled',
			/* translators: 1: Stripe subscription ID, 2: its Stripe status. */
			sprintf( __( 'Stripe subscription %1$s is %2$s, so no new subscription was started and nothing changed. Settle or cancel it in Stripe first.', 'paywallproject' ), (string) ( $subscription['id'] ?? '' ), $status ),
			409
		);
	}

	/**
	 * @param string[] $others Open Stripe subscriptions this site does not link.
	 * @return void
	 * @throws OperationException When there is one, so a new subscription would bill alongside it.
	 */
	private static function refuse_unlinked( array $others ): void {
		if ( array() === $others ) {
			return;
		}
		throw new OperationException(
			'ppaccess_unlinked_subscription',
			/* translators: %s: Stripe subscription IDs. */
			sprintf( __( 'This customer already has a Stripe subscription that this site does not link: %s. No new subscription was started. Link it with relink-stripe-ids, or cancel it in Stripe first.', 'paywallproject' ), implode( ', ', $others ) ),
			409
		);
	}

	/**
	 * A resume or a status change here gives access without a payment, so the
	 * tools refuse it while an invoice is unpaid.
	 *
	 * @param Subscriber          $subscriber Subscriber.
	 * @param array<string,mixed> $plan       The plan.
	 * @return void
	 * @throws OperationException When the subscriber or its Stripe subscription is past_due.
	 */
	private static function refuse_unpaid( Subscriber $subscriber, array $plan ): void {
		if ( self::REACTIVATE_NEW === $plan['action'] || ( Subscriber::STATUS_PAST_DUE !== $subscriber->status() && 'past_due' !== $plan['stripe_status'] ) ) {
			return;
		}
		throw new OperationException( 'ppaccess_payment_due', __( 'This subscriber has an unpaid invoice (past_due). Reactivating would give access with no payment, so nothing changed. Send billing-portal-link so they can pay, or retry the invoice in Stripe.', 'paywallproject' ), 409 );
	}

	/**
	 * What Stripe charges now for a new subscription.
	 *
	 * @param array<string,mixed> $plan The plan.
	 * @return array{amount_due:int,currency:string}
	 * @throws OperationException When Stripe cannot price the first invoice.
	 */
	private function first_charge( array $plan ): array {
		$level    = $plan['level_id'] > 0 ? $this->subscriptions->levels()->find( $plan['level_id'] ) : null;
		$currency = strtolower( null === $level ? '' : $level->currency );
		if ( self::REACTIVATE_NEW !== $plan['action'] || $plan['deferred'] ) {
			return array(
				'amount_due' => 0,
				'currency'   => $currency,
			);
		}
		$invoice = $this->stripe->request_idempotent(
			'POST',
			'invoices/create_preview',
			array(
				'customer'                              => $plan['customer_id'],
				'subscription_details[items][0][price]' => $plan['price_id'],
			)
		);
		if ( ! empty( $invoice['error'] ) || ! isset( $invoice['amount_due'] ) ) {
			/* translators: %s: Stripe error message. */
			throw new OperationException( 'ppaccess_stripe_unavailable', sprintf( __( 'Stripe could not price the first invoice, so nothing was quoted: %s', 'paywallproject' ), self::stripe_error( $invoice ) ), 502 );
		}
		return array(
			'amount_due' => (int) $invoice['amount_due'],
			'currency'   => (string) ( $invoice['currency'] ?? $currency ),
		);
	}

	/**
	 * Store a plan as a quote with what it charges now.
	 *
	 * @param string              $operation  `reactivate` or `add_subscription`.
	 * @param Subscriber          $subscriber Subscriber.
	 * @param array<string,mixed> $plan       The plan.
	 * @param string              $expires    First billing date as given.
	 * @param ActorContext        $actor      Who previewed.
	 * @return array<string,mixed> quote_id, user_id, action, level_id, level_slug, amount_due, currency, first_bill_at, stripe_subscription_id, drift, stripe_mode, message.
	 * @throws OperationException When Stripe cannot price the first invoice.
	 */
	private function quote( string $operation, Subscriber $subscriber, array $plan, string $expires, ActorContext $actor ): array {
		$level    = $plan['level_id'] > 0 ? $this->subscriptions->levels()->find( $plan['level_id'] ) : null;
		$charge   = $this->first_charge( $plan );
		$quote_id = $this->quotes->put(
			$subscriber->id(),
			array(
				'operation'     => $operation,
				'actor_user_id' => $actor->user_id,
				'expires'       => $expires,
			),
			self::fingerprint( $plan ) + $charge,
			$this->stripe->mode(),
			time()
		);

		$level_name = null === $level ? '' : $level->name;
		$message    = match ( true ) {
			self::REACTIVATE_RESUME === $plan['action'] && $plan['drift'] => sprintf(
				/* translators: %s: Stripe subscription ID. */
				__( 'Stripe is set to cancel subscription %s at the end of the period, but this site shows it active. Reactivating clears the cancel in Stripe, so it renews as normal. Nothing is charged now.', 'paywallproject' ),
				$plan['subscription_id']
			),
			self::REACTIVATE_RESUME === $plan['action'] => sprintf(
				/* translators: %s: Stripe subscription ID. */
				__( 'Stripe subscription %s is set to cancel at the end of the period. Reactivating clears the cancel, so it renews as normal. Nothing is charged now.', 'paywallproject' ),
				$plan['subscription_id']
			),
			self::REACTIVATE_LOCAL === $plan['action'] => $plan['note'] . ' ' . __( 'The subscriber becomes active here only.', 'paywallproject' ),
			$plan['deferred'] => sprintf(
				/* translators: 1: level name, 2: date. */
				__( 'A new Stripe subscription on %1$s starts now with no charge, and first bills on %2$s.', 'paywallproject' ),
				$level_name,
				(string) wp_date( 'Y-m-d', $plan['access_until'] )
			),
			default => sprintf(
				/* translators: 1: level name, 2: amount in the smallest currency unit, 3: currency code. */
				__( 'A new Stripe subscription on %1$s starts now, and Stripe charges the first invoice of %2$d %3$s (smallest currency unit) now.', 'paywallproject' ),
				$level_name,
				$charge['amount_due'],
				strtoupper( $charge['currency'] )
			),
		};

		return array(
			'quote_id'               => $quote_id,
			'user_id'                => $subscriber->id(),
			'action'                 => $plan['action'],
			'level_id'               => $plan['level_id'],
			'level_slug'             => null === $level ? '' : $level->slug,
			'amount_due'             => $charge['amount_due'],
			'currency'               => $charge['currency'],
			'first_bill_at'          => self::REACTIVATE_NEW === $plan['action'] && $plan['deferred'] ? $plan['access_until'] : 0,
			'stripe_subscription_id' => $plan['subscription_id'],
			'drift'                  => $plan['drift'],
			'stripe_mode'            => $this->stripe->mode(),
			'message'                => $message,
		);
	}

	/**
	 * Check a quote, then claim it.
	 *
	 * @param string       $operation `reactivate` or `add_subscription`.
	 * @param int          $user_id   User ID.
	 * @param string       $quote_id  Quote ID.
	 * @param int          $level_id  Level the caller expects.
	 * @param ActorContext $actor     Who is committing.
	 * @return array{0:Subscriber,1:array<string,mixed>,2:array<string,mixed>}
	 * @throws OperationException When the quote does not hold.
	 */
	private function take_quote( string $operation, int $user_id, string $quote_id, int $level_id, ActorContext $actor ): array {
		$subscriber = $this->subscriber( $user_id );
		$invalid    = new OperationException( 'ppaccess_quote_invalid', __( 'This quote is unknown, expired, already used, or for another subscriber, action, or person. Preview again.', 'paywallproject' ), 409 );
		$quote      = $this->quotes->peek( $quote_id );
		$inputs     = (array) ( $quote['inputs'] ?? array() );
		if ( null === $quote || (int) $quote['user_id'] !== $user_id || ( $inputs['operation'] ?? '' ) !== $operation || (int) ( $inputs['actor_user_id'] ?? -1 ) !== $actor->user_id ) {
			throw $invalid;
		}
		$amounts = (array) $quote['amounts'];
		if ( (int) ( $amounts['level_id'] ?? 0 ) !== $level_id ) {
			throw new OperationException( 'ppaccess_quote_mismatch', __( 'This quote was made for another level. Preview again for the level you want.', 'paywallproject' ), 409 );
		}
		$access_until = self::parse_expiry( (string) ( $inputs['expires'] ?? '' ) );
		$plan         = 'reactivate' === $operation
			? $this->reactivation_plan( $subscriber, $level_id, $access_until, true )
			: $this->new_subscription_plan( $subscriber, $level_id, $access_until );
		if ( 'reactivate' === $operation ) {
			self::refuse_unpaid( $subscriber, $plan );
		}
		$stale = new OperationException( 'ppaccess_quote_stale', __( 'The subscriber, the level\'s Stripe price, the first billing date, the first charge, or the Stripe mode changed after the preview. Make a new preview.', 'paywallproject' ), 409 );
		if ( $this->stripe->mode() !== $quote['stripe_mode'] || self::fingerprint( $plan ) !== array_intersect_key( $amounts, self::fingerprint( $plan ) ) ) {
			throw $stale;
		}
		$charge = $this->first_charge( $plan );
		if ( (int) ( $amounts['amount_due'] ?? -1 ) !== $charge['amount_due'] || (string) ( $amounts['currency'] ?? '' ) !== $charge['currency'] ) {
			throw $stale;
		}
		$taken = $this->quotes->take( $quote_id );
		if ( null === $taken ) {
			throw $invalid;
		}
		return array( $subscriber, $plan, $taken );
	}

	/**
	 * @param array<string,mixed> $plan The plan.
	 * @return array<string,mixed> The parts a commit must find unchanged.
	 */
	private static function fingerprint( array $plan ): array {
		return array_intersect_key( $plan, array_flip( array( 'action', 'subscription_id', 'customer_id', 'level_id', 'price_id', 'access_until', 'deferred' ) ) );
	}

	/**
	 * @param array<string,mixed> $quote A taken quote.
	 * @return array{quoted_amount_due:int,currency:string}
	 */
	private static function quoted( array $quote ): array {
		return array(
			'quoted_amount_due' => (int) ( $quote['amounts']['amount_due'] ?? 0 ),
			'currency'          => (string) ( $quote['amounts']['currency'] ?? '' ),
		);
	}

	/**
	 * Run a commit while holding the subscriber's lock, so two commits cannot
	 * both see no subscription and each start one.
	 *
	 * @param int      $user_id User ID.
	 * @param callable $commit  The commit.
	 * @return array<string,mixed> What the commit returned.
	 * @throws OperationException When another commit holds the lock.
	 */
	private function locked( int $user_id, callable $commit ): array {
		$name  = self::LOCK_PREFIX . $user_id;
		$value = time() . ':' . wp_generate_uuid4();
		if ( ! $this->insert_lock( $name, $value ) ) {
			$held = $this->stored_lock( $name );
			if ( '' === $held || (int) strtok( $held, ':' ) > time() - self::LOCK_TTL ) {
				throw new OperationException( 'ppaccess_subscription_busy', self::busy(), 409 );
			}
			$this->release_lock( $name, $held );
			if ( ! $this->insert_lock( $name, $value ) ) {
				throw new OperationException( 'ppaccess_subscription_busy', self::busy(), 409 );
			}
		}
		$this->held_lock = array( $name, $value );
		try {
			return $commit();
		} finally {
			$this->held_lock = null;
			$this->release_lock( $name, $value );
		}
	}

	/**
	 * @return string Why a commit was refused while another holds the subscriber.
	 */
	private static function busy(): string {
		return __( 'Another change to this subscriber\'s subscription is running. Wait for it to finish, then try again.', 'paywallproject' );
	}

	/**
	 * @param string $name  Option name.
	 * @param string $value Lock value.
	 * @return bool Whether this call created the row.
	 */
	private function insert_lock( string $name, string $value ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The row is the lock; add_option() reads then writes and cannot be exclusive.
		$rows = $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)', $wpdb->options, $name, $value, 'off' ) );
		wp_cache_delete( $name, 'options' );
		return 1 === (int) $rows;
	}

	/**
	 * @param string $name Option name.
	 * @return string The lock row's value, or '' when there is none.
	 */
	private function stored_lock( string $name ): string {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The options cache can hold a stale value; the row is the truth.
		return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $name ) );
	}

	/**
	 * Delete the lock only when it still holds this value.
	 *
	 * @param string $name  Option name.
	 * @param string $value Lock value.
	 * @return void
	 */
	private function release_lock( string $name, string $value ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Matching on the value keeps one request from deleting another's lock.
		$wpdb->delete(
			$wpdb->options,
			array(
				'option_name'  => $name,
				'option_value' => $value,
			)
		);
		wp_cache_delete( $name, 'options' );
	}

	/**
	 * @param Subscriber                        $subscriber Subscriber.
	 * @param array<string,mixed>               $plan       From reactivation_plan().
	 * @param ActorContext                      $actor      Who is reactivating.
	 * @param array{quoted_amount_due:int}|null $quoted     What the preview quoted, for a tool commit.
	 * @return array<string,mixed> See commit_result().
	 * @throws AuditUnavailableException When the audit log cannot record it; OperationException when Stripe refuses or does not answer about a new subscription; RuntimeException when Stripe refuses a resume.
	 */
	private function commit_reactivation( Subscriber $subscriber, array $plan, ActorContext $actor, ?array $quoted = null ): array {
		$user_id = $subscriber->id();
		// Before Stripe is asked: once it bills, abandoned-checkout recovery must never treat the reader as new.
		PaymentHistory::mark_outside_checkout( $user_id, 'staff_reactivate' );
		if ( self::REACTIVATE_NEW === $plan['action'] ) {
			return $this->start_subscription( $subscriber, $plan, $actor, $quoted );
		}
		if ( self::REACTIVATE_RESUME === $plan['action'] ) {
			try {
				$this->subscriptions->resume( $user_id, $actor );
			} catch ( AuditUnavailableException $e ) {
				throw AuditUnavailableException::for_staff();
			}
			return self::commit_result(
				$subscriber,
				SubscriptionActionResult::CHANGED,
				$plan,
				__( 'The subscription is active again and renews as normal, in Stripe and here.', 'paywallproject' )
			);
		}

		$key        = $this->begin(
			$actor,
			$user_id,
			array(
				'action'   => $plan['action'],
				'level_id' => $plan['level_id'],
			)
		);
		$period_end = (int) $plan['period_end'];
		$this->record_local(
			$key,
			static function () use ( $subscriber, $user_id, $period_end, $actor ): void {
				if ( $period_end > 0 ) {
					update_user_meta( $user_id, Subscriber::META_EXPIRES, $period_end );
				}
				$subscriber->set_status( Subscriber::STATUS_ACTIVE, $actor->channel );
			},
			array_filter( array( $plan['subscription_id'] ) ),
			$plan['note']
		);
		return self::commit_result( $subscriber, SubscriptionActionResult::LOCAL_ONLY, $plan, $plan['note'] . ' ' . __( 'The subscriber is active here.', 'paywallproject' ) );
	}

	/**
	 * Create the Stripe subscription, then write it here.
	 *
	 * @param Subscriber                        $subscriber Subscriber.
	 * @param array<string,mixed>               $plan       A new-subscription plan.
	 * @param ActorContext                      $actor      Who is starting it.
	 * @param array{quoted_amount_due:int}|null $quoted     What the preview quoted, for a tool commit.
	 * @return array<string,mixed> See commit_result(), plus amount_paid, invoice_id, and for a tool commit charged_as_quoted.
	 * @throws OperationException When another commit took over the subscriber's lock, Stripe refuses or does not answer, the audit log cannot record it, or saving here fails after Stripe charged.
	 */
	private function start_subscription( Subscriber $subscriber, array $plan, ActorContext $actor, ?array $quoted = null ): array {
		$user_id      = $subscriber->id();
		$access_until = $plan['deferred'] ? $plan['access_until'] : 0;
		$key          = $this->begin(
			$actor,
			$user_id,
			array(
				'action'       => self::REACTIVATE_NEW,
				'level_id'     => $plan['level_id'],
				'price_id'     => $plan['price_id'],
				'access_until' => $access_until,
			)
		);
		PaymentHistory::mark_outside_checkout( $user_id, 'staff_subscription' );
		if ( null !== $this->held_lock && $this->stored_lock( $this->held_lock[0] ) !== $this->held_lock[1] ) {
			$this->audit->fail( $key, 'Another commit took over the subscriber lock before the create.' );
			throw new OperationException( 'ppaccess_subscription_busy', self::busy(), 409 );
		}
		$created = $this->stripe->create_subscription( $plan['customer_id'], $plan['price_id'], $access_until, $key, $user_id );
		if ( self::outcome_unknown( $created ) ) {
			// Stripe replays the first request's result for the same key, so a retry cannot start a second subscription.
			// The pause lets a first request that is still running at Stripe finish, so the retry replays it.
			sleep( self::RETRY_PAUSE );
			$created = $this->stripe->create_subscription( $plan['customer_id'], $plan['price_id'], $access_until, $key, $user_id );
		}
		if ( self::outcome_unknown( $created ) ) {
			$this->audit->partial( $key, array(), 'Outcome unknown: Stripe could not confirm whether the subscription started: ' . self::stripe_error( $created ) );
			throw new OperationException(
				'ppaccess_stripe_unknown',
				/* translators: 1: Stripe error message, 2: Stripe customer ID. */
				sprintf( __( 'Stripe could not confirm the result (%1$s), so this site cannot tell whether the subscription started, and saved nothing here. Check customer %2$s in Stripe before you try again. A new preview refuses while Stripe holds a subscription that this site does not link.', 'paywallproject' ), self::stripe_error( $created ), $plan['customer_id'] ),
				504
			);
		}
		$error = is_array( $created['error'] ?? null ) ? $created['error'] : array();
		if ( in_array( $error['code'] ?? '', self::REQUIRES_CUSTOMER_CODES, true ) || 'authentication_required' === ( $error['decline_code'] ?? '' ) ) {
			$this->audit->fail( $key, self::stripe_error( $created ) );
			throw new OperationException( 'ppaccess_stripe_refused', __( 'Stripe refused the new subscription, so nothing was saved: the card needs the customer to confirm the payment. Send them billing-portal-link so they can confirm or replace the card.', 'paywallproject' ), 402 );
		}
		$this->assert_stripe_accepted(
			$key,
			$created,
			/* translators: %s: Stripe error message. */
			__( 'Stripe refused the new subscription, so nothing was saved: %s', 'paywallproject' )
		);
		$subscription_id = (string) ( $created['id'] ?? '' );
		if ( '' === $subscription_id ) {
			$this->audit->fail( $key, 'Stripe returned no subscription ID.' );
			throw new OperationException( 'ppaccess_stripe_refused', __( 'Stripe answered without a subscription ID, so nothing was saved here. Check the customer in Stripe.', 'paywallproject' ), 502 );
		}
		$period_end = SubscriptionPeriod::end( $created );
		$expires_at = $period_end > 0 ? $period_end : $access_until;
		$invoice    = is_array( $created['latest_invoice'] ?? null ) ? $created['latest_invoice'] : array();
		$paid       = (int) ( $invoice['amount_paid'] ?? 0 );
		$mismatch   = null !== $quoted && $paid !== $quoted['quoted_amount_due']
			/* translators: 1: amount Stripe charged, 2: amount the preview quoted, both in the smallest currency unit. */
			? sprintf( __( 'Stripe charged %1$d, not the quoted %2$d.', 'paywallproject' ), $paid, $quoted['quoted_amount_due'] )
			: '';
		try {
			$this->record_local(
				$key,
				static function () use ( $subscriber, $user_id, $subscription_id, $plan, $expires_at, $actor ): void {
					update_user_meta( $user_id, Subscriber::META_SUBSCRIPTION, $subscription_id );
					$subscriber->switch_level( $plan['level_id'], $actor->channel );
					if ( $expires_at > 0 ) {
						update_user_meta( $user_id, Subscriber::META_EXPIRES, $expires_at );
					}
					$subscriber->set_status( Subscriber::STATUS_ACTIVE, $actor->channel );
				},
				array_values( array_filter( array( $subscription_id, (string) ( $invoice['id'] ?? '' ) ) ) ),
				$mismatch
			);
		} catch ( Throwable $e ) {
			throw new OperationException(
				'ppaccess_saved_partly',
				/* translators: 1: Stripe subscription ID, 2: amount charged in the smallest currency unit, 3: error message. */
				sprintf( __( 'Stripe started subscription %1$s and charged %2$d, but saving it here failed: %3$s. Do not start another one. Check this subscriber\'s Stripe IDs and status, then fix them with relink-stripe-ids or reconcile-subscriber.', 'paywallproject' ), $subscription_id, $paid, $e->getMessage() ),
				500
			);
		}
		return self::commit_result(
			$subscriber,
			SubscriptionActionResult::CHANGED,
			array( 'subscription_id' => $subscription_id ) + $plan,
			trim(
				sprintf(
					/* translators: %s: Stripe subscription ID. */
					__( 'New Stripe subscription %s started. The subscriber is active here.', 'paywallproject' ),
					$subscription_id
				) . ' ' . $mismatch
			)
		) + array(
			'amount_paid' => $paid,
			'invoice_id'  => (string) ( $invoice['id'] ?? '' ),
		) + ( null === $quoted ? array() : array( 'charged_as_quoted' => '' === $mismatch ) );
	}

	/**
	 * Whether Stripe may have acted although no answer says so: the request
	 * timed out or failed in transit, or Stripe itself failed. A Stripe refusal
	 * has an error type and is a known outcome.
	 *
	 * @param array<string,mixed> $response What the gateway returned.
	 * @return bool
	 */
	private static function outcome_unknown( array $response ): bool {
		if ( array() === $response ) {
			return true;
		}
		if ( empty( $response['error'] ) ) {
			return false;
		}
		$type = is_array( $response['error'] ) ? (string) ( $response['error']['type'] ?? '' ) : '';
		return '' === $type || in_array( $type, array( 'api_error', 'idempotency_error' ), true );
	}

	/**
	 * @param Subscriber          $subscriber Subscriber after the commit.
	 * @param string              $outcome    A SubscriptionActionResult outcome.
	 * @param array<string,mixed> $plan       The committed plan.
	 * @param string              $message    What happened.
	 * @return array{user_id:int,status:string,outcome:string,action:string,stripe_subscription_id:string,expires_at:int,message:string}
	 */
	private static function commit_result( Subscriber $subscriber, string $outcome, array $plan, string $message ): array {
		return array(
			'user_id'                => $subscriber->id(),
			'status'                 => $subscriber->status(),
			'outcome'                => $outcome,
			'action'                 => (string) $plan['action'],
			'stripe_subscription_id' => (string) $plan['subscription_id'],
			'expires_at'             => $subscriber->expires_at(),
			'message'                => $message,
		);
	}

	/**
	 * @param int $user_id User ID.
	 * @return Subscriber
	 * @throws OperationException When missing.
	 */
	private function subscriber( int $user_id ): Subscriber {
		$subscriber = Subscriber::for_user( $user_id );
		if ( ! $subscriber ) {
			throw new OperationException( 'ppaccess_subscriber_not_found', __( 'Subscriber not found.', 'paywallproject' ), 404 );
		}
		return $subscriber;
	}

	/**
	 * @param Subscriber $subscriber Subscriber.
	 * @return void
	 * @throws OperationException When WooCommerce manages the subscription.
	 */
	private function refuse_woocommerce( Subscriber $subscriber ): void {
		if ( $this->subscriptions->is_external_subscription( $subscriber ) ) {
			throw new OperationException( 'ppaccess_managed_by_woocommerce', __( 'This subscription is managed in WooCommerce. Change it in WooCommerce.', 'paywallproject' ), 409 );
		}
	}

	/**
	 * @param ActorContext        $actor   Who is acting.
	 * @param int                 $user_id Target subscriber.
	 * @param array<string,mixed> $input   What the write changes.
	 * @return string Audit key, also the Stripe idempotency key.
	 * @throws AuditUnavailableException When the row cannot be written.
	 */
	private function begin( ActorContext $actor, int $user_id, array $input ): string {
		try {
			return $this->audit->begin( $actor, 'subscriber', (string) $user_id, $input, $this->stripe->mode() );
		} catch ( AuditUnavailableException $e ) {
			throw AuditUnavailableException::for_staff();
		}
	}

	/**
	 * @param string   $key               Audit key.
	 * @param callable $writes            Local writes.
	 * @param string[] $stripe_object_ids Stripe objects the write touched.
	 * @param string   $note              Why Stripe was not touched.
	 * @return void
	 * @throws Throwable Whatever the writes threw, after the row is closed.
	 */
	private function record_local( string $key, callable $writes, array $stripe_object_ids = array(), string $note = '' ): void {
		try {
			$writes();
		} catch ( Throwable $e ) {
			$this->audit->partial( $key, $stripe_object_ids, $e->getMessage() );
			throw $e;
		}
		$this->audit->succeed( $key, $stripe_object_ids, $note );
	}

	/**
	 * @param Subscriber $subscriber Subscriber.
	 * @return array{first_name:string,last_name:string,email:string,phone:string,shipping:array<string,string>,billing:array<string,string>}
	 */
	private function profile( Subscriber $subscriber ): array {
		$id = $subscriber->id();
		return array(
			'first_name' => (string) get_user_meta( $id, 'first_name', true ),
			'last_name'  => (string) get_user_meta( $id, 'last_name', true ),
			'email'      => (string) $subscriber->user->user_email,
			'phone'      => (string) get_user_meta( $id, self::META_PHONE, true ),
			'shipping'   => self::address( (array) get_user_meta( $id, self::META_SHIPPING, true ), self::SHIPPING_KEYS ),
			'billing'    => self::address( (array) get_user_meta( $id, self::META_BILLING, true ), self::ADDRESS_LINES ),
		);
	}

	/**
	 * @param array<string,mixed> $address Address lines.
	 * @param string[]            $keys    Lines to keep, in order.
	 * @return array<string,string>
	 */
	private static function address( array $address, array $keys ): array {
		$out = array();
		foreach ( $keys as $line ) {
			$out[ $line ] = (string) ( $address[ $line ] ?? '' );
		}
		$out['country'] = strtoupper( $out['country'] );
		return $out;
	}

	/**
	 * @param array<string,mixed> $profile       Profile after the change.
	 * @param bool                $email_changed Whether the email changed.
	 * @return array<string,string>
	 */
	private function customer_params( array $profile, bool $email_changed ): array {
		$params = array();
		$name   = trim( $profile['first_name'] . ' ' . $profile['last_name'] );
		if ( '' !== $name ) {
			$params['name'] = $name;
		}
		if ( $email_changed ) {
			$params['email'] = $profile['email'];
		}
		$shipping = $profile['shipping'];
		if ( array() !== array_filter( $shipping ) ) {
			$params['shipping[name]'] = '' !== $shipping['name'] ? $shipping['name'] : $name;
			foreach ( self::ADDRESS_LINES as $line ) {
				$params[ "shipping[address][{$line}]" ] = $shipping[ $line ];
			}
		}
		return $params;
	}

	/**
	 * @param int    $user_id User ID.
	 * @param string $email   New email.
	 * @return void
	 * @throws OperationException When the email is malformed or another account has it.
	 */
	public function assert_email_available( int $user_id, string $email ): void {
		self::assert_email_valid( $email );
		$owner = get_user_by( 'email', $email );
		if ( $owner && (int) $owner->ID !== $user_id ) {
			throw new OperationException( 'ppaccess_email_taken', __( 'That email address is already in use by another account.', 'paywallproject' ), 409 );
		}
	}

	/**
	 * @param string $email Email.
	 * @return void
	 * @throws OperationException When the email is malformed or longer than WordPress stores.
	 */
	private static function assert_email_valid( string $email ): void {
		if ( ! is_email( $email ) ) {
			throw new OperationException( 'ppaccess_invalid_email', __( 'Please enter a valid email address.', 'paywallproject' ), 400 );
		}
		if ( strlen( $email ) > self::MAX_EMAIL_LENGTH ) {
			/* translators: %d: maximum length. */
			throw new OperationException( 'ppaccess_email_too_long', sprintf( __( 'An email address can have at most %d characters.', 'paywallproject' ), self::MAX_EMAIL_LENGTH ), 400 );
		}
	}

	/**
	 * A login for a new account: the email, as everywhere else in the plugin,
	 * unless it is longer than a login can be.
	 *
	 * @param string $email Email.
	 * @return string
	 */
	public static function login_for( string $email ): string {
		if ( strlen( $email ) <= self::MAX_LOGIN_LENGTH ) {
			return $email;
		}
		$base = substr( sanitize_user( strstr( $email, '@', true ), true ), 0, self::MAX_LOGIN_LENGTH - 9 );
		return ( '' !== $base ? $base : 'subscriber' ) . '-' . strtolower( wp_generate_password( 8, false ) );
	}

	/**
	 * The one reading of an expiry date, for every form and tool that stores
	 * one or sends it to Stripe.
	 *
	 * @param string $expires Y-m-d, or an empty string for never.
	 * @return int End of that day in the site timezone, or 0 for never.
	 * @throws OperationException When the date is malformed.
	 */
	public static function parse_expiry( string $expires ): int {
		if ( '' === $expires ) {
			return 0;
		}
		$parts = array_map( 'intval', explode( '-', $expires ) );
		if ( 1 !== preg_match( '/\A\d{4}-\d{2}-\d{2}\z/', $expires ) || ! checkdate( $parts[1], $parts[2], $parts[0] ) ) {
			throw new OperationException( 'ppaccess_invalid_date', __( 'Give the expiry as YYYY-MM-DD, or an empty string for never.', 'paywallproject' ), 400 );
		}
		return ( new \DateTimeImmutable( $expires . ' 23:59:59', wp_timezone() ) )->getTimestamp();
	}

	/**
	 * @param Subscriber $subscriber Subscriber.
	 * @param string     $expires    New expiry as Y-m-d, or empty for never.
	 * @param int        $expires_at That date's end, 0 for never.
	 * @return array{subscription_id:string,local_only:bool,unchanged:bool,message:string} subscription_id is empty when Stripe is left alone.
	 */
	private function expiry_plan( Subscriber $subscriber, string $expires, int $expires_at ): array {
		$current = $subscriber->expires_at();
		// The editor shows wp_date() of the stored expiry, so posting that date back is no change.
		if ( ( $current ? (string) wp_date( 'Y-m-d', $current ) : '' ) === $expires ) {
			return array(
				'subscription_id' => '',
				'local_only'      => false,
				'unchanged'       => true,
				'message'         => __( 'The subscriber already has this expiry. Nothing changes.', 'paywallproject' ),
			);
		}
		$subscription_id = $subscriber->subscription_id();
		$date            = $expires_at > 0 ? (string) wp_date( 'Y-m-d', $expires_at ) : '';
		$here            = 0 === $expires_at
			? __( 'The subscriber will never expire here.', 'paywallproject' )
			/* translators: %s: date. */
			: sprintf( __( 'The subscriber will expire here on %s.', 'paywallproject' ), $date );
		$skip = static fn( string $why, bool $local_only = false ): array => array(
			'subscription_id' => '',
			'local_only'      => $local_only,
			'unchanged'       => false,
			'message'         => $here . ' ' . $why,
		);

		if ( $this->subscriptions->is_external_subscription( $subscriber ) ) {
			return $skip( __( 'WooCommerce manages this subscription, so Stripe is not changed.', 'paywallproject' ), true );
		}
		if ( '' === $subscription_id ) {
			return $skip( __( 'There is no Stripe subscription, so Stripe is not changed.', 'paywallproject' ), true );
		}
		if ( $expires_at <= time() ) {
			return $skip( __( 'Stripe is not changed, because only a future date moves the Stripe billing date.', 'paywallproject' ) );
		}
		if ( in_array( $subscriber->status(), self::ENDED_STATUSES, true ) ) {
			/* translators: %s: subscription status. */
			return $skip( sprintf( __( 'Stripe is not changed, because the subscription is %s and a new period end would restart billing.', 'paywallproject' ), $subscriber->status() ) );
		}
		if ( ! $this->stripe->is_configured() ) {
			return $skip( __( 'Stripe is not configured, so Stripe is not changed.', 'paywallproject' ), true );
		}
		return array(
			'subscription_id' => $subscription_id,
			'local_only'      => false,
			'unchanged'       => false,
			'message'         => sprintf(
				/* translators: 1: Stripe subscription ID, 2: date. */
				__( 'Stripe subscription %1$s will next bill on %2$s, with no charge now. Stripe shows it as trialing until then.', 'paywallproject' ),
				$subscription_id,
				$date
			) . ' ' . $here,
		);
	}

	/**
	 * @param int    $user_id  Subscriber being relinked.
	 * @param string $meta_key Meta key that holds the ID.
	 * @param string $id       New Stripe ID.
	 * @return void
	 * @throws OperationException When another user already holds this ID.
	 */
	private function assert_not_linked_elsewhere( int $user_id, string $meta_key, string $id ): void {
		if ( '' === $id ) {
			return;
		}
		$owners = array_diff(
			array_map(
				'intval',
				get_users(
					array(
						'meta_key'   => $meta_key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
						'meta_value' => $id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
						'fields'     => 'ID',
						'number'     => 2,
					)
				)
			),
			array( $user_id )
		);
		if ( array() !== $owners ) {
			throw new OperationException(
				'ppaccess_stripe_id_in_use',
				/* translators: 1: Stripe ID, 2: user ID. */
				sprintf( __( '%1$s is already linked to user %2$d, so the Stripe IDs were not changed. Unlink it there first.', 'paywallproject' ), $id, reset( $owners ) ),
				409
			);
		}
	}

	/**
	 * The subscription a subscriber points at must bill their customer and,
	 * when Stripe records a user, this user.
	 *
	 * @param int    $user_id         Subscriber.
	 * @param string $customer_id     Customer after the relink.
	 * @param string $subscription_id Subscription after the relink.
	 * @return void
	 * @throws OperationException When Stripe does not return the subscription, or it belongs to another customer or user.
	 */
	private function assert_subscription_belongs( int $user_id, string $customer_id, string $subscription_id ): void {
		if ( '' === $subscription_id ) {
			return;
		}
		$subscription = $this->stripe->retrieve_subscription( $subscription_id );
		if ( ! empty( $subscription['error'] ) ) {
			throw new OperationException(
				'ppaccess_stripe_unavailable',
				/* translators: 1: subscription ID, 2: Stripe error message. */
				sprintf( __( 'Stripe did not return subscription %1$s (%2$s), so its customer could not be checked and the Stripe IDs were not changed.', 'paywallproject' ), $subscription_id, self::stripe_error( $subscription ) ),
				502
			);
		}
		if ( AddOns::is_addon_object( $subscription ) ) {
			throw new OperationException(
				'ppaccess_addon_subscription',
				/* translators: %s: subscription ID. */
				sprintf( __( 'Stripe subscription %s bills an add-on, not a plan, so it cannot be the subscriber\'s subscription. The Stripe IDs were not changed.', 'paywallproject' ), $subscription_id ),
				409
			);
		}
		$owner = (string) ( is_array( $subscription['customer'] ?? null ) ? ( $subscription['customer']['id'] ?? '' ) : ( $subscription['customer'] ?? '' ) );
		if ( '' !== $customer_id && '' !== $owner && $owner !== $customer_id ) {
			throw new OperationException(
				'ppaccess_stripe_id_mismatch',
				/* translators: 1: subscription ID, 2: its customer ID, 3: the subscriber's customer ID. */
				sprintf( __( 'Stripe subscription %1$s bills customer %2$s, not %3$s, so the Stripe IDs were not changed.', 'paywallproject' ), $subscription_id, $owner, $customer_id ),
				409
			);
		}
		$recorded = (string) ( $subscription['metadata']['user_id'] ?? '' );
		if ( '' !== $recorded && (int) $recorded !== $user_id ) {
			throw new OperationException(
				'ppaccess_stripe_id_mismatch',
				/* translators: 1: subscription ID, 2: user ID in Stripe metadata. */
				sprintf( __( 'Stripe subscription %1$s belongs to user %2$s in its metadata, so the Stripe IDs were not changed.', 'paywallproject' ), $subscription_id, $recorded ),
				409
			);
		}
	}

	/**
	 * @param string $field `stripe_customer_id` or `stripe_subscription_id`.
	 * @param string $id    Stripe ID.
	 * @return void
	 * @throws OperationException When Stripe has no live record with this ID.
	 */
	private function assert_in_stripe( string $field, string $id ): void {
		$is_customer = 'stripe_customer_id' === $field;
		$record      = $is_customer ? $this->stripe->retrieve_customer( $id ) : $this->stripe->retrieve_subscription( $id );
		if ( array() !== $record && empty( $record['error'] ) && empty( $record['deleted'] ) ) {
			return;
		}
		throw new OperationException(
			'ppaccess_stripe_id_not_found',
			sprintf(
				/* translators: 1: "customer" or "subscription", 2: Stripe ID, 3: test or live, 4: Stripe error message, or "deleted". */
				__( 'Stripe in %3$s mode has no %1$s %2$s (%4$s), so the Stripe IDs were not changed.', 'paywallproject' ),
				$is_customer ? 'customer' : 'subscription',
				$id,
				$this->stripe->mode(),
				! empty( $record['deleted'] ) ? 'deleted' : self::stripe_error( $record )
			),
			422
		);
	}

	/**
	 * @param string              $key      Audit key.
	 * @param array<string,mixed> $response Stripe response.
	 * @param string              $refusal  Message with %s for Stripe's reason.
	 * @return void
	 * @throws OperationException When Stripe refused, after the row is closed as failed.
	 */
	private function assert_stripe_accepted( string $key, array $response, string $refusal ): void {
		if ( empty( $response['error'] ) && array() !== $response ) {
			return;
		}
		$message = self::stripe_error( $response );
		$this->audit->fail( $key, $message );
		throw new OperationException( 'ppaccess_stripe_refused', sprintf( $refusal, $message ), 502 );
	}

	/**
	 * @param array<string,mixed> $response Stripe response.
	 * @return string
	 */
	private static function stripe_error( array $response ): string {
		$error = $response['error'] ?? null;
		if ( is_array( $error ) ) {
			return (string) ( $error['message'] ?? wp_json_encode( $error ) );
		}
		return null === $error || '' === $error ? __( 'Stripe did not answer.', 'paywallproject' ) : (string) $error;
	}

	/**
	 * @param int    $user_id    The user ID.
	 * @param string $email      The email address.
	 * @param string $first_name The first name.
	 * @return void
	 */
	private function send_set_password_email( int $user_id, string $email, string $first_name ): void {
		$user = get_user_by( 'id', $user_id );
		if ( ! $user ) {
			return;
		}

		$key = get_password_reset_key( $user );
		if ( is_wp_error( $key ) ) {
			return;
		}

		$reset_url = network_site_url( "wp-login.php?action=rp&key=$key&login=" . rawurlencode( $user->user_login ), 'login' );

		$subject  = __( 'Your subscription account has been created', 'paywallproject' );
		$greeting = $first_name ? ', ' . $first_name : '';
		$message  = sprintf(
			"Hello%s\n\nYour subscription account has been created. You can set your password by clicking the link below:\n\n%s\n\nOnce you've set your password, you can log in at:\n\n%s\n\nThank you!",
			$greeting,
			$reset_url,
			wp_login_url()
		);

		wp_mail( $email, $subject, $message );
	}
}
