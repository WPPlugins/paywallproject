<?php
/**
 * Abandoned-checkout recovery: capture, reminders, unsubscribe.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Subscriptions;

use PaywallProjectAccess\Domain\Level;
use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Emails\EmailService;
use PaywallProjectAccess\Emails\EmailUnsubscribes;
use PaywallProjectAccess\Gateways\Stripe\StripeGateway;
use PaywallProjectAccess\Support\Cron;
use PaywallProjectAccess\Support\CurrencyFormatter;
use PaywallProjectAccess\Support\HookArgs;
use PaywallProjectAccess\Support\Logger;
use PaywallProjectAccess\Support\Settings;
use RuntimeException;

/**
 * Abandoned-checkout recovery.
 *
 * A record is captured when checkout learns the reader's email: on the
 * hosted path when the Stripe Checkout Session is created, on the inline
 * path when the form is submitted. Paying closes it. Otherwise up to two
 * reminders go out on Action Scheduler.
 *
 * Before a reminder offers a new way to pay, every old one has to be
 * shut, and Stripe has to say so. Stripe, not this site's tables, is asked
 * what exists: its list of every open Checkout Session on the account must
 * show none for the reader, and every payment the reader's Stripe customer
 * could still make must be one this checkout tagged and recovery then
 * cancelled. Only the checkout's own sessions and tagged payments are shut;
 * any other open session for the reader holds the reminder until Stripe
 * expires it. Anything else recovery can't vouch for (an untagged or another
 * checkout's open payment, a live subscription, another session paid since
 * the checkout began, a record from before tagging, a second open record)
 * closes the record as unsafe without a reminder. While Stripe can't be
 * read in full, or a cancel isn't confirmed, the reminder waits for the
 * hourly sweep to try again, and after RETRY_WINDOW it is dropped rather
 * than sent. That includes a Connect site whose hub refuses a list, and a
 * site with more sessions than MAX_LIST_PAGES pages of the list hold: very
 * large sites may see reminders held, then dropped.
 *
 * The send itself is claimed per record, reminder and generation, then
 * committed only while the record is still open and the reader hasn't
 * checked out again, then checked once more against payments,
 * the opt-out list and the account's current email right before the mail
 * goes. A payment that reaches WordPress after that last check can't stop
 * the email, but the link in it no longer signs in a paid account.
 *
 * Reminders are marketing email, sent opt-out: every one carries a one-click
 * unsubscribe and the publisher's postal address, and none is sent while no
 * address is set.
 *
 * Each reminder can carry a coupon of the publisher's choosing; by default
 * neither does.
 *
 * @package PaywallProjectAccess\Subscriptions
 */
final class AbandonedCheckouts {

	/** Action Scheduler hook that sends one reminder: args [ record_id, step ]. */
	public const HOOK_REMIND = 'ppaccess_abandoned_checkout_remind';

	/** The checkout the reader left was paid. */
	public const CHECKOUT_PAID = 'paid';

	/** The checkout the reader left can no longer be paid. */
	public const CHECKOUT_CLOSED = 'closed';

	/** The checkout the reader left may still be paid, or Stripe can't say. */
	public const CHECKOUT_UNKNOWN = 'unknown';

	/**
	 * Something else the reader could pay with is open at Stripe and isn't
	 * this checkout's to shut, or the record can't say what it opened.
	 */
	public const CHECKOUT_UNSAFE = 'unsafe';

	/**
	 * The reader has paid before, on this site or at Stripe. Reminders go
	 * only to readers who never have: one who has may hold a subscription
	 * Stripe can't tie to them any more.
	 */
	public const CHECKOUT_PAID_BEFORE = 'paid_before';

	/** PaymentIntent states the reader can still pay from in the tab they left. */
	private const PAYABLE_INTENT_STATES = array( 'requires_payment_method', 'requires_confirmation', 'requires_action' );

	/**
	 * Stripe metadata key the inline checkout tags its PaymentIntent or
	 * subscription with: the record's checkout_key. Only payments with it are
	 * the record's to cancel.
	 */
	public const METADATA_KEY = 'ppaccess_checkout';

	/** Subscription states that bill, or will once a trial ends. */
	private const LIVE_SUBSCRIPTION_STATES = array( 'active', 'trialing', 'past_due', 'unpaid', 'paused' );

	/** Pages of a Stripe list read before giving up; 100 objects each. */
	private const MAX_LIST_PAGES = 10;

	/** Checkout Sessions one record may have opened before it is given up as unsafe. */
	private const MAX_SESSIONS = 20;

	/** Stripe customers a reader may have before reminders are held for them. */
	private const MAX_CUSTOMERS = 5;

	/**
	 * How long a Checkout Session can be paid after it is created: Stripe's
	 * default and maximum. The plugin never sets expires_at.
	 */
	private const SESSION_LIFETIME = DAY_IN_SECONDS;

	/** Slack on the session lists' creation windows, for a clock that disagrees with Stripe's. */
	private const CLOCK_MARGIN = 2 * HOUR_IN_SECONDS;

	/**
	 * How far back the account's newest PaymentIntents and subscriptions are
	 * listed, for what Stripe's search hasn't indexed yet. Search usually
	 * lags under a minute, and up to an hour during an outage.
	 */
	private const SEARCH_LAG = 2 * HOUR_IN_SECONDS;

	/**
	 * Transient set when the account's session list ran past MAX_LIST_PAGES.
	 * While it lasts, reminders are held without listing again, and the
	 * warning isn't repeated.
	 */
	private const SESSIONS_CAPPED = 'ppaccess_abandoned_sessions_capped';

	/** Captures that may lose a race for the reader's open record before one gives up. */
	private const CAPTURE_ATTEMPTS = 3;

	/**
	 * Each call that shuts a way to pay: the ID it takes, the status it
	 * answers when it works, and the warning logged when it doesn't.
	 */
	private const SHUT_CALLS = array(
		'expire'              => array( '/^cs_(test|live)_[A-Za-z0-9]+$/', 'expired', 'abandoned_checkout.session_expire_failed' ),
		'cancel_payment'      => array( '/^pi_[A-Za-z0-9]+$/', 'canceled', 'abandoned_checkout.payment_cancel_failed' ),
		'void_invoice'        => array( '/^in_[A-Za-z0-9]+$/', 'void', 'abandoned_checkout.payment_cancel_failed' ),
		'cancel_subscription' => array( '/^sub_[A-Za-z0-9]+$/', 'canceled', 'abandoned_checkout.subscription_cancel_failed' ),
	);

	/** Unsubscribe topic for these reminders. */
	public const TOPIC = 'abandoned_checkout';

	/** Query arg that marks an unsubscribe link. */
	public const UNSUBSCRIBE_ARG = 'ppaccess_unsubscribe';

	/** Lifetime of the resume link in a reminder. */
	public const RESUME_LINK_TTL = 7 * DAY_IN_SECONDS;

	/** Sends the mailer may refuse per record before reminders stop. */
	public const MAX_SEND_ATTEMPTS = 3;

	/** Wait before retrying a send the mailer refused. */
	public const SEND_RETRY_DELAY = 15 * MINUTE_IN_SECONDS;

	/** A claim not committed to sending within this is handed back. */
	public const CLAIM_LEASE = 15 * MINUTE_IN_SECONDS;

	/**
	 * How long past due a reminder waits for the old checkout to be confirmed
	 * shut before it is dropped. Stripe expires a Checkout Session on its own
	 * after 24 hours.
	 */
	public const RETRY_WINDOW = 2 * DAY_IN_SECONDS;

	/** Template key for each reminder step. */
	public const TEMPLATES = array(
		1 => 'abandoned_checkout',
		2 => 'abandoned_checkout_second',
	);

	/** Setting that holds each reminder's coupon ID; 0 for none. */
	public const COUPON_SETTINGS = array(
		1 => 'abandoned_checkout_first_coupon_id',
		2 => 'abandoned_checkout_second_coupon_id',
	);

	/**
	 * The one coupon setting from before each reminder had its own. It went
	 * in the last reminder.
	 */
	public const LEGACY_COUPON_SETTING = 'abandoned_checkout_coupon_id';

	/**
	 * Constructor.
	 *
	 * @param AbandonedCheckoutRepository $records       Records.
	 * @param EmailUnsubscribes           $unsubscribes  Opt-out list.
	 * @param EmailService                $emails        Email service.
	 * @param CheckoutResume              $resume        Resume links.
	 * @param LevelRepository             $levels        Levels.
	 * @param CouponRepository            $coupons       Coupons.
	 * @param SubscriptionService         $subscriptions Coupon validation.
	 * @param TransactionRepository       $transactions  Payments.
	 * @param StripeGateway               $stripe        Stripe.
	 * @param Settings                    $settings      Settings.
	 * @param Cron                        $cron          Scheduler.
	 * @param CurrencyFormatter           $currency      Price formatting.
	 * @param Logger                      $logger        Logger.
	 * @param PaymentHistory              $history       Whether the reader ever paid.
	 */
	public function __construct(
		private readonly AbandonedCheckoutRepository $records,
		private readonly EmailUnsubscribes $unsubscribes,
		private readonly EmailService $emails,
		private readonly CheckoutResume $resume,
		private readonly LevelRepository $levels,
		private readonly CouponRepository $coupons,
		private readonly SubscriptionService $subscriptions,
		private readonly TransactionRepository $transactions,
		private readonly StripeGateway $stripe,
		private readonly Settings $settings,
		private readonly Cron $cron,
		private readonly CurrencyFormatter $currency,
		private readonly Logger $logger,
		private readonly PaymentHistory $history
	) {}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'ppaccess_checkout_email_captured', array( $this, 'capture' ), 10, 3 );
		add_filter( 'ppaccess_checkout_payment_metadata', array( $this, 'payment_metadata' ), 10, 2 );
		add_action( 'ppaccess_subscriber_status_changed', array( $this, 'on_status_changed' ), 10, 2 );
		add_action( 'ppaccess_transaction_recorded', array( $this, 'on_transaction_recorded' ), 10, 2 );
		add_action( self::HOOK_REMIND, array( $this, 'remind' ), 10, 2 );
		add_action( 'ppaccess_cron_heartbeat', array( $this, 'sweep' ) );
		add_action( 'profile_update', array( $this, 'on_profile_update' ), 10, 1 );
		add_action( 'deleted_user', array( $this, 'on_user_deleted' ), 10, 1 );
		add_action( 'init', array( $this, 'maybe_unsubscribe' ), 1 );
		add_action( 'init', array( $this, 'migrate_legacy_coupon' ), 2 );
		add_action( 'admin_init', array( $this, 'add_privacy_policy_content' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'register_eraser' ) );
	}

	/**
	 * Suggest privacy-policy wording for the reminders.
	 *
	 * @return void
	 */
	public function add_privacy_policy_content(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		wp_add_privacy_policy_content(
			__( 'PaywallProject: unfinished checkouts', 'paywallproject' ),
			wp_kses_post(
				'<p>' . __( 'If you start subscribing and leave before paying, we keep your email address, the plan you chose, any coupon you entered and when you started, so we can send up to two reminders with a link back to checkout. We never keep card details. Every reminder has a one-click unsubscribe link; after you use it we keep a scrambled (hashed) copy of your email address so we don’t remind you again. Records of unfinished checkouts are deleted after 30 days.', 'paywallproject' ) . '</p>'
			)
		);
	}

	/**
	 * Register the personal-data eraser.
	 *
	 * @param mixed $erasers Registered erasers (core passes an array).
	 * @return array<string,mixed>
	 */
	public function register_eraser( mixed $erasers ): array {
		$erasers = is_array( $erasers ) ? $erasers : array();

		$erasers['ppaccess-abandoned-checkouts'] = array(
			'eraser_friendly_name' => __( 'Unfinished checkouts', 'paywallproject' ),
			'callback'             => function ( string $email ): array {
				$removed = $this->records->delete_for_email( $email );
				return array(
					'items_removed'  => $removed > 0,
					'items_retained' => false,
					'messages'       => array(),
					'done'           => true,
				);
			},
		);
		return $erasers;
	}

	/**
	 * Whether the feature is switched on.
	 *
	 * @return bool
	 */
	public function enabled(): bool {
		return 1 === (int) $this->settings->get( 'abandoned_checkout_enabled', 0 );
	}

	/**
	 * Reminders to send: 1 or 2.
	 *
	 * @return int
	 */
	public function reminder_count(): int {
		return 1 === (int) $this->settings->get( 'abandoned_checkout_reminders', 2 ) ? 1 : 2;
	}

	/**
	 * The coupon ID chosen for a reminder, or 0. A reminder that isn't sent
	 * carries none.
	 *
	 * @param int $step Reminder number.
	 * @return int
	 */
	public function coupon_id( int $step ): int {
		if ( ! isset( self::COUPON_SETTINGS[ $step ] ) || $step > $this->reminder_count() ) {
			return 0;
		}
		return max( 0, (int) $this->settings->get( self::COUPON_SETTINGS[ $step ], 0 ) );
	}

	/**
	 * Move the coupon from the old single setting onto the reminder it went
	 * in, the last one, and drop the old setting.
	 *
	 * @return void
	 */
	public function migrate_legacy_coupon(): void {
		$stored = get_option( Settings::OPTION_KEY, array() );
		if ( ! is_array( $stored ) || ! array_key_exists( self::LEGACY_COUPON_SETTING, $stored ) ) {
			return;
		}
		$coupon_id = absint( $stored[ self::LEGACY_COUPON_SETTING ] );
		$values    = array();
		if ( $coupon_id > 0 && ! array_key_exists( self::COUPON_SETTINGS[1], $stored ) && ! array_key_exists( self::COUPON_SETTINGS[2], $stored ) ) {
			$values[ self::COUPON_SETTINGS[ $this->reminder_count() ] ] = $coupon_id;
		}
		// Saving drops the retired key, whatever is changed.
		$this->settings->update( $values );
	}

	/**
	 * Seconds after the reader's last checkout activity that a reminder is due.
	 *
	 * @param int $step Reminder number.
	 * @return int
	 */
	public function delay( int $step ): int {
		$first = max( 1, (int) $this->settings->get( 'abandoned_checkout_first_delay_hours', 1 ) );
		if ( 1 === $step ) {
			return $first * HOUR_IN_SECONDS;
		}
		$second = max( $first + 1, (int) $this->settings->get( 'abandoned_checkout_second_delay_hours', 24 ) );
		return $second * HOUR_IN_SECONDS;
	}

	/**
	 * The publisher's postal address for the reminder footer: the setting,
	 * else the WooCommerce store address, else ''.
	 *
	 * @return string
	 */
	public function postal_address(): string {
		// A textarea posts \r\n. wpautop() turns the merged copy into \n, so the
		// footer check would miss it and print the address a second time.
		$address = trim( str_replace( array( "\r\n", "\r" ), "\n", (string) $this->settings->get( 'abandoned_checkout_postal_address', '' ) ) );
		return '' !== $address ? $address : $this->postal_address_fallback();
	}

	/**
	 * The WooCommerce store address, on one line, or ''.
	 *
	 * @return string
	 */
	public function postal_address_fallback(): string {
		$store = trim( (string) get_option( 'woocommerce_store_address', '' ) );
		if ( '' === $store ) {
			return '';
		}
		return implode(
			', ',
			array_filter(
				array(
					$store,
					trim( (string) get_option( 'woocommerce_store_address_2', '' ) ),
					trim( (string) get_option( 'woocommerce_store_city', '' ) ),
					trim( (string) get_option( 'woocommerce_store_postcode', '' ) ),
					trim( (string) get_option( 'woocommerce_default_country', '' ) ),
				)
			)
		);
	}

	/**
	 * Record a checkout whose reader's email is now known.
	 *
	 * @param int                 $user_id  Reader.
	 * @param int                 $level_id Level being bought.
	 * @param array<string,mixed> $context  path, coupon, session_id, return_url.
	 * @return void
	 */
	public function capture( int $user_id, int $level_id, array $context = array() ): void {
		if ( ! $this->enabled() || $user_id <= 0 || $level_id <= 0 ) {
			return;
		}
		$user = get_user_by( 'id', $user_id );
		if ( ! $user || '' === (string) $user->user_email ) {
			return;
		}
		// A current subscriber switching plans isn't an abandoned signup.
		$subscriber = Subscriber::for_user( $user_id );
		if ( $subscriber && $subscriber->is_active() ) {
			return;
		}
		$email_hash = EmailUnsubscribes::hash( (string) $user->user_email );
		if ( $this->unsubscribes->has( $email_hash, self::TOPIC ) ) {
			return;
		}

		$now        = current_time( 'mysql', true );
		$generation = wp_generate_uuid4();
		$fields     = array(
			'level_id'    => $level_id,
			'coupon_code' => substr( sanitize_text_field( (string) ( $context['coupon'] ?? '' ) ), 0, 64 ),
			'path'        => 'hosted' === ( $context['path'] ?? '' ) ? 'hosted' : 'inline',
			'session_id'  => self::session_id( (string) ( $context['session_id'] ?? '' ) ),
			'return_url'  => $this->same_site_url( (string) ( $context['return_url'] ?? '' ) ),
			'activity_at' => $now,
		);

		// One open record per reader. Another capture can win the insert, or
		// something can close the row, between the read and the write: read
		// again and retry.
		$id   = 0;
		$sent = 0;
		for ( $attempt = 0; $attempt < self::CAPTURE_ATTEMPTS && 0 === $id; $attempt++ ) {
			$open = $this->records->open_for_user( $user_id );
			if ( $open && ! hash_equals( (string) $open['email_hash'], $email_hash ) ) {
				// The account has another address now. Start over for it rather
				// than carry the old address's reminders across.
				$this->records->close_stale( $user_id, $email_hash, $now );
				$open = null;
			}
			if ( $open && null === ( $open['session_ids'] ?? null ) ) {
				// From before sessions were recorded: it can't vouch for them.
				$this->records->close_unsafe( (int) $open['id'], (string) $open['generation'], $now );
				$open = null;
			}
			if ( $open ) {
				// A reminder being prepared for the old checkout loses its claim.
				$this->records->refresh( (int) $open['id'], $fields, $generation );
				$row = $this->records->find( (int) $open['id'] );
			} else {
				$this->records->insert(
					array_merge(
						$fields,
						array(
							'user_id'      => $user_id,
							'email'        => (string) $user->user_email,
							'email_hash'   => $email_hash,
							'status'       => AbandonedCheckoutRepository::STATUS_OPEN,
							'checkout_key' => wp_generate_uuid4(),
							'generation'   => $generation,
							'started_at'   => $now,
						)
					)
				);
				$row = $this->records->open_for_user( $user_id );
			}
			// The row is this capture's only if it carries this generation.
			if ( $row && AbandonedCheckoutRepository::STATUS_OPEN === (string) $row['status'] && hash_equals( (string) $row['generation'], $generation ) ) {
				$id   = (int) $row['id'];
				$sent = (int) $row['reminders_sent'];
			}
		}
		if ( 0 === $id ) {
			$this->logger->warning( 'abandoned_checkout.capture_failed', array( 'user_id' => $user_id ) );
			return;
		}

		foreach ( array_keys( self::TEMPLATES ) as $step ) {
			$this->cron->unschedule( self::HOOK_REMIND, array( $id, $step ) );
		}
		$next = $sent + 1;
		if ( $next <= $this->reminder_count() ) {
			$this->cron->schedule_single( time() + $this->delay( $next ), self::HOOK_REMIND, array( $id, $next ) );
		}
	}

	/**
	 * Tag the Stripe payment an inline checkout is about to create with the
	 * reader's open record, so a reminder later shuts that payment and no
	 * other.
	 *
	 * @param array<string,string> $metadata Metadata so far.
	 * @param int                  $user_id  Reader.
	 * @return array<string,string>
	 */
	public function payment_metadata( array $metadata, int $user_id ): array {
		$open = $user_id > 0 ? $this->records->open_for_user( $user_id ) : null;
		$key  = $open ? (string) ( $open['checkout_key'] ?? '' ) : '';
		if ( '' !== $key ) {
			$metadata[ self::METADATA_KEY ] = $key;
		}
		return $metadata;
	}

	/**
	 * Close the reader's open record when they become a paying subscriber.
	 *
	 * @param int    $user_id    Reader.
	 * @param string $new_status New status.
	 * @return void
	 */
	public function on_status_changed( int $user_id, string $new_status ): void {
		if ( in_array( $new_status, array( Subscriber::STATUS_ACTIVE, Subscriber::STATUS_TRIALING ), true ) ) {
			$this->records->close_paid( $user_id, current_time( 'mysql', true ) );
		}
	}

	/**
	 * Close the reader's open record when a payment of theirs succeeds.
	 *
	 * @param int                 $user_id     Reader.
	 * @param array<string,mixed> $transaction Recorded transaction.
	 * @return void
	 */
	public function on_transaction_recorded( int $user_id, array $transaction ): void {
		$metadata = is_array( $transaction['metadata'] ?? null ) ? $transaction['metadata'] : array();
		if ( ! empty( $metadata['addon'] ) ) {
			return;
		}
		if ( $user_id > 0 && 'succeeded' === (string) ( $transaction['status'] ?? '' ) ) {
			$this->records->close_paid( $user_id, current_time( 'mysql', true ) );
		}
	}

	/**
	 * Close the reader's open records when their email changes.
	 *
	 * @param mixed $user_id Reader (core passes an int).
	 * @return void
	 */
	public function on_profile_update( mixed $user_id ): void {
		$user_id = HookArgs::id( $user_id );
		if ( $user_id <= 0 ) {
			return;
		}
		$current = $this->current_email_hash( $user_id );
		if ( '' !== $current ) {
			$this->records->close_stale( $user_id, $current, current_time( 'mysql', true ) );
		}
	}

	/**
	 * Close a deleted reader's open records.
	 *
	 * @param mixed $user_id Reader (core passes an int).
	 * @return void
	 */
	public function on_user_deleted( mixed $user_id ): void {
		$user_id = HookArgs::id( $user_id );
		if ( $user_id <= 0 ) {
			return;
		}
		$this->records->close_stale( $user_id, '', current_time( 'mysql', true ) );
	}

	/**
	 * Send reminder $step for a record, if it is still due and wanted.
	 *
	 * @param int $record_id Record ID.
	 * @param int $step      Reminder number.
	 * @return void
	 */
	public function remind( int $record_id, int $step ): void {
		$record = $this->records->find( $record_id );
		if ( ! $record || AbandonedCheckoutRepository::STATUS_OPEN !== (string) $record['status'] || ! $this->enabled() ) {
			return;
		}
		if ( $step > $this->reminder_count() || (int) $record['reminders_sent'] !== $step - 1 ) {
			return;
		}
		// The reader came back since this was scheduled; capture() has
		// scheduled a fresh one. A sweep-found record just waits.
		$due = (int) strtotime( (string) $record['activity_at'] . ' UTC' ) + $this->delay( $step );
		if ( $due > time() + MINUTE_IN_SECONDS ) {
			return;
		}

		$user_id = (int) $record['user_id'];
		$now     = current_time( 'mysql', true );
		// Every claim below holds only while the reader hasn't checked out again.
		$generation = (string) ( $record['generation'] ?? '' );
		if ( ! $this->recipient_is_current( $record ) ) {
			$this->records->close_stale( $user_id, $this->current_email_hash( $user_id ), $now );
			return;
		}
		if ( $this->has_paid( $record ) ) {
			$this->records->close_paid( $user_id, $now );
			return;
		}
		$template = self::TEMPLATES[ $step ];
		$to       = (string) $record['email'];
		// Nothing is shut at Stripe for a reminder that won't be sent.
		if ( $this->unsubscribes->has( (string) $record['email_hash'], self::TOPIC ) ) {
			$this->records->close_unsubscribed( (string) $record['email_hash'], $now );
			return;
		}
		$address = $this->postal_address();
		$level   = $this->levels->find( (int) $record['level_id'] );
		if ( '' === $address || ! $level ) {
			// Use up the step, so the skip is logged once rather than by every sweep.
			$claim = $this->records->claim_reminder( $record_id, $step, $generation, $now );
			if ( '' !== $claim ) {
				$this->records->settle_reminder( $record_id, $claim, AbandonedCheckoutRepository::SEND_SKIPPED );
				$this->emails->log_skipped(
					$template,
					$to,
					'' === $address
						? __( 'No postal address is set for abandoned-checkout reminders.', 'paywallproject' )
						: __( 'The plan this checkout was for no longer exists.', 'paywallproject' ),
					$user_id
				);
			}
			return;
		}
		$checkout = $this->previous_checkout( $record );
		if ( self::CHECKOUT_PAID === $checkout ) {
			$this->records->close_paid( $user_id, $now );
			return;
		}
		if ( self::CHECKOUT_PAID_BEFORE === $checkout ) {
			if ( $this->records->close_unsafe( $record_id, $generation, $now ) ) {
				$this->emails->log_skipped( $template, $to, __( 'Not sent: this reader has paid before, and reminders go only to readers who never have.', 'paywallproject' ), $user_id );
			}
			return;
		}
		if ( self::CHECKOUT_UNSAFE === $checkout ) {
			if ( $this->records->close_unsafe( $record_id, $generation, $now ) ) {
				$this->emails->log_skipped( $template, $to, __( 'Stopped: Stripe showed another way to pay that this checkout could not vouch for, so no reminder was sent.', 'paywallproject' ), $user_id );
			}
			return;
		}
		if ( self::CHECKOUT_UNKNOWN === $checkout ) {
			$this->logger->warning(
				'abandoned_checkout.reminder_deferred',
				array(
					'record_id' => $record_id,
					'step'      => $step,
				)
			);
			// Stop retrying once the old checkout would long since have expired.
			if ( time() > $due + self::RETRY_WINDOW ) {
				$claim = $this->records->claim_reminder( $record_id, $step, $generation, $now );
				if ( '' !== $claim ) {
					$this->records->settle_reminder( $record_id, $claim, AbandonedCheckoutRepository::SEND_SKIPPED );
					$this->emails->log_skipped( $template, $to, __( 'Could not confirm with Stripe that the earlier checkout was closed and unpaid.', 'paywallproject' ), $user_id );
				}
			}
			return;
		}

		$this->records->mark_abandoned( $record_id, $generation, $now );

		$claim = $this->records->claim_reminder( $record_id, $step, $generation, $now );
		if ( '' === $claim ) {
			return;
		}

		$sent = $this->send( $record, $level, $step, $address, $claim );
		if ( null === $sent ) {
			$this->records->settle_reminder( $record_id, $claim, AbandonedCheckoutRepository::SEND_CANCELLED );
			return;
		}
		if ( ! $sent ) {
			// The mailer refused it, so nothing went out: try again later, a
			// few times at most.
			if ( $this->records->release_reminder( $record_id, $claim, $step, self::MAX_SEND_ATTEMPTS ) ) {
				$this->cron->schedule_single( time() + self::SEND_RETRY_DELAY, self::HOOK_REMIND, array( $record_id, $step ) );
			} else {
				$this->records->settle_reminder( $record_id, $claim, AbandonedCheckoutRepository::SEND_FAILED );
				$this->logger->warning(
					'abandoned_checkout.reminder_failed',
					array(
						'record_id' => $record_id,
						'step'      => $step,
					)
				);
			}
			return;
		}
		$this->records->settle_reminder( $record_id, $claim, AbandonedCheckoutRepository::SEND_SENT );

		if ( $step < $this->reminder_count() ) {
			$this->cron->schedule_single(
				max( time() + MINUTE_IN_SECONDS, (int) strtotime( (string) $record['activity_at'] . ' UTC' ) + $this->delay( $step + 1 ) ),
				self::HOOK_REMIND,
				array( $record_id, $step + 1 )
			);
		}
	}

	/**
	 * Hourly safety net for reminders whose scheduled action was lost.
	 *
	 * @return void
	 */
	public function sweep(): void {
		if ( ! $this->enabled() ) {
			return;
		}
		$this->records->release_stale_claims( gmdate( 'Y-m-d H:i:s', time() - self::CLAIM_LEASE ) );
		// An hour of grace so this never races the scheduled action itself.
		$cutoff = static fn( int $delay ): string => gmdate( 'Y-m-d H:i:s', time() - $delay - HOUR_IN_SECONDS );
		$rows   = $this->records->owed_reminder(
			$cutoff( $this->delay( 1 ) ),
			// With one reminder nothing is owed a second: no record is that old.
			2 === $this->reminder_count() ? $cutoff( $this->delay( 2 ) ) : '1970-01-01 00:00:00'
		);
		foreach ( $rows as $record ) {
			$this->remind( (int) $record['id'], (int) $record['reminders_sent'] + 1 );
		}
	}

	/**
	 * A Checkout Session's status from Stripe, or '' when it can't be read.
	 *
	 * @param string $session_id Checkout Session ID.
	 * @return string
	 */
	private function session_status( string $session_id ): string {
		$session = $this->stripe->request( 'GET', 'checkout/sessions/' . $session_id, array() );
		$status  = (string) ( $session['status'] ?? '' );
		if ( ! in_array( $status, array( 'open', 'complete', 'expired' ), true ) ) {
			$this->logger->warning( 'abandoned_checkout.session_unreadable', array( 'session_id' => $session_id ) );
			return '';
		}
		return $status;
	}

	/**
	 * One-click unsubscribe, from the link in a reminder (GET) or a mail
	 * client's List-Unsubscribe-Post (POST).
	 *
	 * @return void
	 */
	public function maybe_unsubscribe(): void {
		// No nonce: opened from an email. The HMAC signature is the authorisation.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Authorised by the signed unsubscribe link.
		if ( self::TOPIC !== ( isset( $_GET[ self::UNSUBSCRIBE_ARG ] ) ? sanitize_key( wp_unslash( (string) $_GET[ self::UNSUBSCRIBE_ARG ] ) ) : '' ) ) {
			return;
		}
		$hash = isset( $_GET['h'] ) ? sanitize_key( wp_unslash( (string) $_GET['h'] ) ) : '';
		$sig  = isset( $_GET['sig'] ) ? sanitize_key( wp_unslash( (string) $_GET['sig'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$valid = $this->unsubscribe( $hash, $sig );

		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( (string) $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		if ( 'POST' === $method ) {
			status_header( $valid ? 200 : 400 );
			exit;
		}
		$site = (string) get_bloginfo( 'name' );
		wp_die(
			esc_html(
				$valid
					/* translators: %s: site name. */
					? sprintf( __( 'You’re unsubscribed. %s won’t send you any more reminders about unfinished checkouts.', 'paywallproject' ), $site )
					: __( 'This unsubscribe link isn’t valid. Use the link from the most recent email.', 'paywallproject' )
			),
			esc_html__( 'Unsubscribe', 'paywallproject' ),
			array( 'response' => $valid ? 200 : 400 )
		);
	}

	/**
	 * Opt an address out, given the hash and signature from its link.
	 *
	 * @param string $email_hash Keyed email hash.
	 * @param string $signature  Link signature.
	 * @return bool Whether the link was valid.
	 */
	public function unsubscribe( string $email_hash, string $signature ): bool {
		if ( 64 !== strlen( $email_hash ) || ! hash_equals( self::signature( $email_hash ), $signature ) ) {
			return false;
		}
		$this->unsubscribes->add( $email_hash, self::TOPIC );
		$this->records->close_unsubscribed( $email_hash, current_time( 'mysql', true ) );
		/**
		 * Fires when an address opts out of abandoned-checkout reminders.
		 *
		 * @param string $email_hash Keyed email hash.
		 */
		do_action( 'ppaccess_abandoned_checkout_unsubscribed', $email_hash );
		return true;
	}

	/**
	 * The one-click unsubscribe URL for an address. It never expires.
	 *
	 * @param string $email_hash Keyed email hash.
	 * @return string
	 */
	public static function unsubscribe_url( string $email_hash ): string {
		return add_query_arg(
			array(
				self::UNSUBSCRIBE_ARG => self::TOPIC,
				'h'                   => $email_hash,
				'sig'                 => self::signature( $email_hash ),
			),
			home_url( '/' )
		);
	}

	/**
	 * Abandoned, recovered and recovery rate over the last $days days.
	 *
	 * @param int $days Window.
	 * @return array{abandoned:int,recovered:int,rate:float}
	 */
	public function stats( int $days = 30 ): array {
		return $this->records->stats( gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) );
	}

	/**
	 * Email the publisher a sample of each reminder that is turned on, with
	 * the coupon chosen for it. Nothing goes to a reader and nothing is
	 * recorded against one.
	 *
	 * @param string $to The publisher's address.
	 * @return int Reminders handed to the mailer.
	 */
	public function send_test( string $to ): int {
		$levels  = $this->levels->all();
		$address = $this->postal_address();
		$sent    = 0;
		$count   = $this->reminder_count();
		for ( $step = 1; $step <= $count; $step++ ) {
			$level = $this->sample_level( $levels, $this->coupon_id( $step ) );
			$offer = $this->offered_coupon( $level, $step );
			$sent += (int) $this->deliver(
				$step,
				$to,
				$level,
				$offer,
				$this->checkout_url( '', $level, $offer ),
				__( 'there', 'paywallproject' ),
				home_url( '/' ),
				'' !== $address ? $address : __( 'Your postal address goes here. Add it on the Abandoned checkout settings tab: no reminder is sent without one.', 'paywallproject' ),
				null,
				array()
			);
		}
		return $sent;
	}

	/**
	 * Send one reminder, unless something changed while it was prepared.
	 *
	 * @param array<string,mixed> $record  Record.
	 * @param Level               $level   Level.
	 * @param int                 $step    Reminder number.
	 * @param string              $address Postal address.
	 * @param string              $claim   Claim on this record's send.
	 * @return bool|null Whether the mailer took it; null when it was called off.
	 */
	private function send( array $record, Level $level, int $step, string $address, string $claim ): ?bool {
		$user_id     = (int) $record['user_id'];
		$user        = get_user_by( 'id', $user_id );
		$offer       = $this->offered_coupon( $level, $step );
		$unsubscribe = self::unsubscribe_url( (string) $record['email_hash'] );
		// Without an offer, the link keeps the code the reader had entered.
		$prefill     = '' !== $offer ? $offer : (string) $record['coupon_code'];
		$first_name  = $user && '' !== (string) $user->first_name ? (string) $user->first_name : __( 'there', 'paywallproject' );
		$resume_link = $this->resume->link( $user_id, $this->checkout_url( (string) ( $record['return_url'] ?? '' ), $level, $prefill ), self::RESUME_LINK_TTL );

		// Last word: commit only while the record is open and the reader hasn't
		// checked out again, then check what a webhook or the reader may have
		// changed while this was prepared.
		if ( ! $this->records->commit_reminder( (int) $record['id'], $claim, (string) ( $record['generation'] ?? '' ) ) ) {
			return null;
		}
		$now = current_time( 'mysql', true );
		if ( $this->has_paid( $record ) ) {
			$this->records->close_paid( $user_id, $now );
			return null;
		}
		if ( false !== $this->history->paid_before( $user_id ) ) {
			return null;
		}
		if ( $this->unsubscribes->has( (string) $record['email_hash'], self::TOPIC ) ) {
			$this->records->close_unsubscribed( (string) $record['email_hash'], $now );
			return null;
		}
		if ( ! $this->recipient_is_current( $record ) ) {
			$this->records->close_stale( $user_id, $this->current_email_hash( $user_id ), $now );
			return null;
		}

		return $this->deliver(
			$step,
			(string) $record['email'],
			$level,
			$offer,
			$resume_link,
			$first_name,
			$unsubscribe,
			$address,
			$user_id,
			array(
				'List-Unsubscribe: <' . $unsubscribe . '>',
				'List-Unsubscribe-Post: List-Unsubscribe=One-Click',
			)
		);
	}

	/**
	 * Send reminder $step to a lead: a reader who typed their email at
	 * checkout and left before an account was made. Same template, coupon,
	 * unsubscribe link and footer as an account's reminder. The link goes
	 * back to the checkout and signs nobody in.
	 *
	 * @param array<string,mixed>     $lead    Lead row.
	 * @param Level                   $level   Level.
	 * @param int                     $step    Reminder number.
	 * @param callable(string):string $sign    Adds the lead's prefill token to a checkout URL.
	 * @return bool Whether the mailer took it.
	 */
	public function send_lead_reminder( array $lead, Level $level, int $step, callable $sign ): bool {
		$offer       = $this->offered_coupon( $level, $step );
		$unsubscribe = self::unsubscribe_url( (string) $lead['email_hash'] );
		return $this->deliver(
			$step,
			(string) $lead['email'],
			$level,
			$offer,
			$sign( $this->checkout_url( (string) ( $lead['return_url'] ?? '' ), $level, $offer ) ),
			__( 'there', 'paywallproject' ),
			$unsubscribe,
			$this->postal_address(),
			null,
			array(
				'List-Unsubscribe: <' . $unsubscribe . '>',
				'List-Unsubscribe-Post: List-Unsubscribe=One-Click',
			)
		);
	}

	/**
	 * What Stripe holds for an address that has no checkout of its own to
	 * shut: a lead's. Nothing is changed at Stripe. A lead never opened a
	 * way to pay, so anything open for the address is someone else's, and
	 * holds the reminder; anything paid means the reader paid.
	 *
	 * @param string $email   The lead's address.
	 * @param int    $user_id Account with that address, or 0.
	 * @param string $since   When the lead was made, UTC MySQL time.
	 * @return string CHECKOUT_CLOSED when nothing is open or paid,
	 *                CHECKOUT_PAID, CHECKOUT_UNSAFE, or CHECKOUT_UNKNOWN when
	 *                Stripe can't say.
	 */
	public function stripe_verdict_for_email( string $email, int $user_id, string $since ): string {
		$record = array(
			'id'           => 0,
			'user_id'      => $user_id,
			'checkout_key' => '',
		);
		$emails = array( trim( $email ) );
		$found  = $this->discover( $record, $emails );
		if ( null === $found ) {
			return self::CHECKOUT_UNKNOWN;
		}
		list( $discovered, $loose ) = $found;
		$stored                     = $user_id > 0 ? (string) get_user_meta( $user_id, Subscriber::META_CUSTOMER_ID, true ) : '';
		$customers                  = $this->reader_customers( 0, $stored, $emails, $discovered );
		if ( null === $customers ) {
			return self::CHECKOUT_UNKNOWN;
		}
		$intents = array_values( $loose );
		foreach ( $customers as $customer_id ) {
			$found = $this->list_all(
				'payment_intents',
				array(
					'customer' => $customer_id,
					'limit'    => 100,
				),
				0
			);
			$live  = null === $found ? null : $this->list_all(
				'subscriptions',
				array(
					'customer' => $customer_id,
					'limit'    => 100,
				),
				0
			);
			if ( null === $found || null === $live ) {
				return self::CHECKOUT_UNKNOWN;
			}
			foreach ( $live as $subscription ) {
				$status = is_array( $subscription ) ? (string) ( $subscription['status'] ?? '' ) : 'unreadable';
				if ( 'unreadable' === $status || in_array( $status, self::LIVE_SUBSCRIPTION_STATES, true ) ) {
					return self::CHECKOUT_PAID;
				}
			}
			$intents = array_merge( $intents, $found );
		}
		$unsafe = false;
		foreach ( $intents as $intent ) {
			$status = is_array( $intent ) ? (string) ( $intent['status'] ?? '' ) : 'unreadable';
			if ( 'succeeded' === $status ) {
				return self::CHECKOUT_PAID;
			}
			if ( 'canceled' !== $status ) {
				$unsafe = true;
			}
		}

		$created = (int) strtotime( $since . ' UTC' );
		$open    = $this->list_sessions( 'open', time() - self::SESSION_LIFETIME - self::CLOCK_MARGIN, 0 );
		$paid    = null === $open ? null : $this->list_sessions( 'complete', $created - self::SESSION_LIFETIME - self::CLOCK_MARGIN, 0 );
		if ( null === $open || null === $paid ) {
			return self::CHECKOUT_UNKNOWN;
		}
		$keys = array( self::email_key( $email ) );
		foreach ( array( $paid, $open ) as $index => $sessions ) {
			foreach ( $sessions as $session ) {
				if ( ! is_array( $session ) ) {
					return self::CHECKOUT_UNKNOWN;
				}
				// A guest is matched by email and customer only, never by
				// user_id metadata.
				if ( self::is_readers( $session, $record, $customers, $keys ) ) {
					if ( 0 === $index ) {
						return self::CHECKOUT_PAID;
					}
					$unsafe = true;
				}
			}
		}
		return $unsafe ? self::CHECKOUT_UNSAFE : self::CHECKOUT_CLOSED;
	}

	/**
	 * Merge and send reminder $step, making sure the unsubscribe link and the
	 * postal address are in it.
	 *
	 * @param int      $step        Reminder number.
	 * @param string   $to          Recipient.
	 * @param Level    $level       Level.
	 * @param string   $coupon_code Coupon this reminder offers, or ''.
	 * @param string   $resume_link Link back to checkout.
	 * @param string   $first_name  Greeting name.
	 * @param string   $unsubscribe Unsubscribe URL.
	 * @param string   $address     Postal address.
	 * @param int|null $user_id     Reader, or null for a test.
	 * @param string[] $headers     Extra mail headers.
	 * @return bool Whether the mail was handed off.
	 */
	private function deliver( int $step, string $to, Level $level, string $coupon_code, string $resume_link, string $first_name, string $unsubscribe, string $address, ?int $user_id, array $headers ): bool {
		$price = $this->currency->format( (float) $level->price, $level->currency );
		if ( $level->recurring ) {
			$price .= ' / ' . \PaywallProjectAccess\Support\IntervalLabels::unit( $level->interval );
		}
		$coupon_line = '';
		if ( '' !== $coupon_code ) {
			/* translators: %s: coupon code. */
			$coupon_line = sprintf( __( 'Use code %s for a discount. It’s already applied when you use the link above.', 'paywallproject' ), $coupon_code );
		}

		// The footer is the law, not decoration: if an edited template dropped
		// the unsubscribe link or the address, put them back.
		$footer = static function ( string $body, string $template ) use ( $step, $unsubscribe, $address ): string {
			if ( self::TEMPLATES[ $step ] !== $template ) {
				return $body;
			}
			$missing = array();
			if ( ! str_contains( $body, esc_url( $unsubscribe ) ) && ! str_contains( $body, $unsubscribe ) ) {
				$missing[] = sprintf( '<a href="%s">%s</a>', esc_url( $unsubscribe ), esc_html__( 'Unsubscribe from these reminders', 'paywallproject' ) );
			}
			if ( ! str_contains( $body, nl2br( esc_html( $address ) ) ) && ! str_contains( $body, $address ) ) {
				$missing[] = nl2br( esc_html( $address ) );
			}
			if ( array() === $missing ) {
				return $body;
			}
			$block = '<p style="font-size:12px;color:#666">' . implode( '<br>', $missing ) . '</p>';
			return false !== stripos( $body, '</body>' ) ? (string) preg_replace( '#</body>#i', $block . '</body>', $body, 1 ) : $body . $block;
		};
		add_filter( 'ppaccess_email_body', $footer, 99, 2 );
		try {
			return $this->emails->send(
				self::TEMPLATES[ $step ],
				$to,
				array(
					'first_name'       => $first_name,
					'level_name'       => $level->name,
					'level_price'      => $price,
					'resume_link'      => $resume_link,
					'coupon_code'      => $coupon_code,
					'coupon_line'      => $coupon_line,
					'unsubscribe_link' => $unsubscribe,
					'business_address' => nl2br( esc_html( $address ) ),
				),
				$user_id,
				$level->id > 0 ? $level->id : null,
				$headers
			);
		} finally {
			remove_filter( 'ppaccess_email_body', $footer, 99 );
		}
	}

	/**
	 * The coupon reminder $step offers: the one chosen for it, if it is still
	 * valid for the plan. '' when it carries none.
	 *
	 * @param Level $level Level.
	 * @param int   $step  Reminder number.
	 * @return string Coupon code, or ''.
	 */
	private function offered_coupon( Level $level, int $step ): string {
		$coupon_id = $this->coupon_id( $step );
		$coupon    = $coupon_id > 0 ? $this->coupons->find( $coupon_id ) : null;
		if ( ! $coupon ) {
			return '';
		}
		try {
			if ( $this->subscriptions->validate_coupon_for_level( (string) $coupon['code'], $level ) ) {
				return strtoupper( (string) $coupon['code'] );
			}
		} catch ( RuntimeException $e ) {
			unset( $e ); // Expired, used up or not for this plan: offer none.
		}
		return '';
	}

	/**
	 * A plan to show in a test reminder: the first one the coupon applies to,
	 * else the first plan, else a made-up one.
	 *
	 * @param Level[] $levels    Plans.
	 * @param int     $coupon_id Coupon chosen for the reminder.
	 * @return Level
	 */
	private function sample_level( array $levels, int $coupon_id ): Level {
		$coupon = $coupon_id > 0 ? $this->coupons->find( $coupon_id ) : null;
		foreach ( $levels as $level ) {
			if ( $coupon && $this->coupons->applies_to_level( $coupon, $level->id ) ) {
				return $level;
			}
		}
		return $levels[0] ?? new Level( id: 0, slug: '', name: __( 'Monthly', 'paywallproject' ), price: 5.0 );
	}

	/**
	 * Where the resume link lands: the page the reader checked out on (or the
	 * subscribe page), with the level and coupon pre-filled.
	 *
	 * @param string $return_url  Page the reader checked out on, or ''.
	 * @param Level  $level       Level.
	 * @param string $coupon_code Coupon to pre-fill.
	 * @return string
	 */
	private function checkout_url( string $return_url, Level $level, string $coupon_code ): string {
		$base = $return_url;
		if ( '' === $base ) {
			$page_id = (int) $this->settings->get( 'page_for_subscribe', 0 );
			$base    = $page_id > 0 ? (string) get_permalink( $page_id ) : '';
		}
		$base = remove_query_arg( array( 'ppaccess_level', 'ppaccess_coupon', 'ppaccess_login', 'ppaccess_subscribed' ), '' !== $base ? $base : home_url( '/' ) );
		// A level hidden from direct signup can't be opened by URL; its page
		// already shows it.
		$args = $level->disable_direct_signup || '' === $level->slug ? array() : array( 'ppaccess_level' => $level->slug );
		if ( '' !== $coupon_code ) {
			$args['ppaccess_coupon'] = rawurlencode( $coupon_code );
		}
		return array() === $args ? $base : add_query_arg( $args, $base );
	}

	/**
	 * Whether the reader paid or subscribed since the checkout started.
	 *
	 * @param array<string,mixed> $record Record.
	 * @return bool
	 */
	private function has_paid( array $record ): bool {
		$user_id    = (int) $record['user_id'];
		$subscriber = Subscriber::for_user( $user_id );
		if ( $subscriber && $subscriber->is_active() ) {
			return true;
		}
		return $this->transactions->has_completed_for_user( $user_id, (string) $record['started_at'] );
	}

	/**
	 * Whether the record's address is still its account's address. False
	 * once the account is deleted or its email changes.
	 *
	 * @param array<string,mixed> $record Record.
	 * @return bool
	 */
	private function recipient_is_current( array $record ): bool {
		$current = $this->current_email_hash( (int) $record['user_id'] );
		return '' !== $current && hash_equals( (string) $record['email_hash'], $current );
	}

	/**
	 * Keyed hash of an account's email now, or '' when there is no account.
	 *
	 * The address the users table holds, as the resume link is bound to, not
	 * the cached user: the two must agree on who the link is for.
	 *
	 * @param int $user_id Reader.
	 * @return string
	 */
	private function current_email_hash( int $user_id ): string {
		$email = (string) CheckoutResume::current_email( $user_id );
		return '' !== $email ? EmailUnsubscribes::hash( $email ) : '';
	}

	/**
	 * Whether every way to pay for the checkout the reader left is shut.
	 *
	 * Only for a reader who never paid: any sign on this site that they have
	 * gives up the reminder before Stripe is asked anything, and a site that
	 * can't say holds it. Then reads Stripe first and changes nothing while anything there can't be
	 * vouched for. Then shuts what is this checkout's and still payable:
	 * open Checkout Sessions it opened are expired, its tagged payments
	 * cancelled. Right before each of those calls the record's generation is
	 * checked again, so a request that read the record before the reader came
	 * back never touches their new checkout. Then Stripe is read again: only
	 * its word that everything is shut lets the reminder go, never the
	 * calls' own answers.
	 *
	 * @param array<string,mixed> $record Record.
	 * @return string CHECKOUT_PAID, CHECKOUT_CLOSED, CHECKOUT_UNSAFE,
	 *                CHECKOUT_PAID_BEFORE, or CHECKOUT_UNKNOWN while it may
	 *                still be paid or Stripe can't say.
	 */
	private function previous_checkout( array $record ): string {
		$paid_before = $this->history->paid_before( (int) $record['user_id'] );
		if ( null === $paid_before ) {
			$this->logger->warning( 'abandoned_checkout.history_unreadable', array( 'record_id' => (int) $record['id'] ) );
			return self::CHECKOUT_UNKNOWN;
		}
		if ( $paid_before ) {
			return $this->paid_before( (int) $record['id'] );
		}
		$steps = $this->scan( $record );
		if ( ! is_array( $steps ) ) {
			return $steps;
		}
		if ( array() === $steps ) {
			return self::CHECKOUT_CLOSED;
		}
		foreach ( $steps as $step ) {
			if ( ! $this->still_current( $record ) ) {
				return self::CHECKOUT_UNKNOWN;
			}
			$this->shut( $step[0], $step[1] );
		}
		if ( ! $this->still_current( $record ) ) {
			return self::CHECKOUT_UNKNOWN;
		}
		$again = $this->scan( $record );
		if ( ! is_array( $again ) ) {
			return $again;
		}
		return array() === $again ? self::CHECKOUT_CLOSED : self::CHECKOUT_UNKNOWN;
	}

	/**
	 * Read, without changing anything, every way the reader could still pay
	 * at Stripe.
	 *
	 * The Stripe customer is the reader, not this checkout. A payment with
	 * the record's key is the checkout's to cancel; anything else open, or
	 * paid since the checkout started, belongs to something recovery can't
	 * see into (another checkout, a payment from before tagging, another
	 * purchase), so it is left alone and the reminder is given up.
	 *
	 * @param array<string,mixed> $record Record.
	 * @return string|array<int,array{0:string,1:string}> A verdict, or the
	 *                     calls that would shut what is still payable
	 *                     ([] when nothing is).
	 */
	private function scan( array $record ): string|array {
		$id  = (int) $record['id'];
		$key = (string) ( $record['checkout_key'] ?? '' );
		if ( '' === $key || null === ( $record['session_ids'] ?? null ) ) {
			// From before payments were tagged and sessions recorded.
			return $this->unsafe( $id, 'untracked_checkout' );
		}
		if ( $this->records->has_other_open( $id, (int) $record['user_id'] ) ) {
			return $this->unsafe( $id, 'another_open_checkout' );
		}
		$sessions = self::sessions_of( $record );
		if ( count( $sessions ) > self::MAX_SESSIONS ) {
			return $this->unsafe( $id, 'too_many_sessions' );
		}

		$steps = array();
		foreach ( $sessions as $session_id ) {
			$status = $this->session_status( $session_id );
			if ( 'complete' === $status ) {
				return self::CHECKOUT_PAID;
			}
			// Open, or unreadable: expire it (again). Only reading it expired counts.
			if ( 'expired' !== $status ) {
				$steps[] = array( 'expire', $session_id );
			}
		}

		// The reader's Stripe customers: the one this site stored, every one
		// Stripe holds under the reader's address, and every one Stripe's
		// search ties to the reader's account, so a customer whose ID this
		// site lost, under an address the reader no longer uses, is still read.
		$emails = array_values( array_unique( array_filter( array( trim( (string) $record['email'] ), trim( (string) CheckoutResume::current_email( (int) $record['user_id'] ) ) ) ) ) );
		$found  = $this->discover( $record, $emails );
		if ( null === $found ) {
			return self::CHECKOUT_UNKNOWN;
		}
		list( $discovered, $loose ) = $found;
		$customers                  = $this->reader_customers( $id, (string) get_user_meta( (int) $record['user_id'], Subscriber::META_CUSTOMER_ID, true ), $emails, $discovered );
		if ( null === $customers ) {
			return self::CHECKOUT_UNKNOWN;
		}

		// Every Checkout Session for the reader, from Stripe's own list of
		// the account's sessions. Nothing on this site is asked which sessions
		// exist: one opened by address alone has no customer to list by, an
		// older record's is on no record now, and this site's tables can be
		// erased, lost or restored from a backup. Only the record's own open
		// ones come back, to be expired.
		$own = $this->account_sessions( $record, $sessions, $customers, $emails );
		if ( ! is_array( $own ) ) {
			return $own;
		}
		foreach ( $own as $session_id ) {
			if ( ! in_array( array( 'expire', $session_id ), $steps, true ) ) {
				$steps[] = array( 'expire', $session_id );
			}
		}

		if ( array() === $customers && 'inline' === (string) $record['path'] ) {
			// Inline checkout always makes a customer first. Without one, only
			// hosted Checkout ran, and the account's sessions are read above.
			return $this->unsafe( $id, 'no_customer' );
		}
		// Payments the search found with no customer are judged as they are.
		$intents       = array_values( $loose );
		$subscriptions = array();
		foreach ( $customers as $customer_id ) {
			$found = $this->list_all(
				'payment_intents',
				array(
					'customer'  => $customer_id,
					'limit'     => 100,
					'expand[0]' => 'data.invoice.subscription',
				),
				$id
			);
			$live  = null === $found ? null : $this->list_all(
				'subscriptions',
				array(
					'customer' => $customer_id,
					'limit'    => 100,
				),
				$id
			);
			if ( null === $found || null === $live ) {
				return self::CHECKOUT_UNKNOWN;
			}
			$intents       = array_merge( $intents, $found );
			$subscriptions = array_merge( $subscriptions, $live );
		}

		$unsafe  = '';
		$paid    = false;
		$before  = false;
		$hold    = false;
		$trials  = array();
		$started = (int) strtotime( (string) $record['started_at'] . ' UTC' ) - MINUTE_IN_SECONDS;
		foreach ( $intents as $intent ) {
			$status = is_array( $intent ) ? (string) ( $intent['status'] ?? '' ) : '';
			if ( ! is_array( $intent ) || ! self::belongs_to( $intent, $key ) ) {
				// A payment that went through before this checkout started: the
				// reader has paid before.
				if ( 'succeeded' === $status && (int) ( $intent['created'] ?? PHP_INT_MAX ) < $started ) {
					$before = true;
				} elseif ( 'canceled' !== $status ) {
					$unsafe = 'untracked_payment';
				}
				continue;
			}
			$trial = self::trial_running( $intent ) ? (string) ( self::subscription_of( $intent )['id'] ?? '' ) : '';
			if ( 'succeeded' === $status ) {
				$paid = true;
			} elseif ( in_array( $status, self::PAYABLE_INTENT_STATES, true ) ) {
				$invoice = is_array( $intent['invoice'] ?? null ) ? $intent['invoice'] : null;
				// Stripe won't cancel an invoice's payment: voiding the invoice does.
				$steps[] = null === $invoice ? array( 'cancel_payment', (string) ( $intent['id'] ?? '' ) ) : array( 'void_invoice', (string) ( $invoice['id'] ?? '' ) );
			} elseif ( 'canceled' !== $status ) {
				// Processing (a bank debit, say) or authorised: the money may yet arrive.
				$hold = true;
			}
			// A trial behind an unpaid fee would bill when it ends. A cancelled
			// fee with its trial still running is what an earlier pass left.
			if ( '' !== $trial && 'succeeded' !== $status ) {
				$steps[]  = array( 'cancel_subscription', $trial );
				$trials[] = $trial;
			}
		}
		foreach ( $subscriptions as $subscription ) {
			$status = is_array( $subscription ) ? (string) ( $subscription['status'] ?? '' ) : 'unreadable';
			if ( ( 'unreadable' === $status || in_array( $status, self::LIVE_SUBSCRIPTION_STATES, true ) ) && ! in_array( (string) ( $subscription['id'] ?? '' ), $trials, true ) ) {
				$unsafe = 'live_subscription';
			}
			// Another checkout's first payment, still owed. This checkout's own
			// is shut through its PaymentIntent above.
			if ( 'incomplete' === $status && ! hash_equals( $key, (string) ( $subscription['metadata'][ self::METADATA_KEY ] ?? '' ) ) ) {
				$unsafe = 'live_subscription';
			}
		}

		if ( $paid ) {
			return self::CHECKOUT_PAID;
		}
		if ( '' !== $unsafe ) {
			return $this->unsafe( $id, $unsafe );
		}
		if ( $before ) {
			return $this->paid_before( $id );
		}
		return $hold ? self::CHECKOUT_UNKNOWN : $steps;
	}

	/**
	 * Read Stripe's list of the account's Checkout Sessions for any that are
	 * the reader's, without changing anything.
	 *
	 * Two lists: every session open now (none is older than
	 * SESSION_LIFETIME), and every session completed that was created late
	 * enough to have been paid since the checkout started. Both are read in
	 * full, or not at all. A session is the reader's when the record opened
	 * it, or its customer, either email it carries, or the plugin's metadata
	 * says so. Customer and email are what Stripe holds, so sessions from
	 * older versions of the plugin, or made with no customer, match too.
	 *
	 * @param array<string,mixed> $record    Record.
	 * @param string[]            $sessions  The record's own session IDs.
	 * @param string[]            $customers The reader's Stripe customers.
	 * @param string[]            $emails    The reader's addresses.
	 * @return string|string[] A verdict: CHECKOUT_PAID when one of the
	 *                         record's own sessions was paid, CHECKOUT_UNSAFE
	 *                         when another of the reader's was, and
	 *                         CHECKOUT_UNKNOWN while one is open that isn't
	 *                         the record's or a list can't be read in full.
	 *                         Otherwise the record's own sessions still open.
	 */
	private function account_sessions( array $record, array $sessions, array $customers, array $emails ): string|array {
		$id      = (int) $record['id'];
		$started = (int) strtotime( (string) $record['started_at'] . ' UTC' );
		$open    = $this->list_sessions( 'open', time() - self::SESSION_LIFETIME - self::CLOCK_MARGIN, $id );
		$paid    = null === $open ? null : $this->list_sessions( 'complete', $started - self::SESSION_LIFETIME - self::CLOCK_MARGIN, $id );
		if ( null === $open || null === $paid ) {
			return self::CHECKOUT_UNKNOWN;
		}

		foreach ( array_merge( $open, $paid ) as $session ) {
			if ( ! is_array( $session ) ) {
				// Can't tell whose it is.
				$this->logger->warning( 'abandoned_checkout.sessions_unreadable', array( 'record_id' => $id ) );
				return self::CHECKOUT_UNKNOWN;
			}
		}

		$emails = array_map( array( self::class, 'email_key' ), $emails );
		$mine   = static fn( array $session ): bool => in_array( (string) ( $session['id'] ?? '' ), $sessions, true ) || self::is_readers( $session, $record, $customers, $emails );
		foreach ( array_filter( $paid, $mine ) as $session ) {
			if ( in_array( (string) ( $session['id'] ?? '' ), $sessions, true ) ) {
				return self::CHECKOUT_PAID;
			}
			// Paid, but not for this record: recovery can't tell what for.
			return $this->unsafe( $id, 'untracked_session' );
		}
		$own = array();
		foreach ( array_filter( $open, $mine ) as $session ) {
			$session_id = (string) ( $session['id'] ?? '' );
			if ( ! in_array( $session_id, $sessions, true ) ) {
				// Not this record's to expire: hold until Stripe expires it, within a day.
				$this->logger->warning(
					'abandoned_checkout.session_open_elsewhere',
					array(
						'record_id'  => $id,
						'session_id' => $session_id,
					)
				);
				return self::CHECKOUT_UNKNOWN;
			}
			$own[] = $session_id;
		}
		return $own;
	}

	/**
	 * Find the reader at Stripe by what Stripe holds, not what this site
	 * kept: the plugin's metadata[user_id] on customers, PaymentIntents and
	 * subscriptions (every release sets it on all three), and the reader's
	 * address on customers, in any case. Search can lag behind, so the
	 * account's PaymentIntents and subscriptions from the last SEARCH_LAG are
	 * listed too and matched here by user_id, receipt_email, or the
	 * customer's address or user_id. Changes nothing.
	 *
	 * @param array<string,mixed> $record Record.
	 * @param string[]            $emails The reader's addresses.
	 * @return array{0:string[],1:array<string,array<string,mixed>>}|null The
	 *         customers found, and PaymentIntents found with no customer, by
	 *         ID. Null when a search or list can't be read in full: Stripe's
	 *         search is unavailable in some regions, and a hub may refuse it.
	 */
	private function discover( array $record, array $emails ): ?array {
		$id      = (int) $record['id'];
		$user_id = (string) (int) $record['user_id'];
		$emails  = array_values( array_unique( array_map( array( self::class, 'email_key' ), $emails ) ) );
		// A guest (user_id 0) has no account to search by: another
		// integration's objects may carry user_id "0" too.
		$by_user = (int) $user_id > 0 ? array( 'metadata["user_id"]:"' . $user_id . '"' ) : array();
		$queries = array_filter(
			array(
				'customers'       => implode( ' OR ', array_merge( $by_user, array_map( static fn( string $email ): string => 'email:"' . addcslashes( $email, '"\\' ) . '"', $emails ) ) ),
				'payment_intents' => implode( '', $by_user ),
				'subscriptions'   => implode( '', $by_user ),
			)
		);
		$found   = array();
		foreach ( $queries as $endpoint => $query ) {
			$hits = $this->list_all(
				$endpoint . '/search',
				array(
					'query' => $query,
					'limit' => 100,
				),
				$id
			);
			if ( null === $hits ) {
				return null;
			}
			foreach ( $hits as $hit ) {
				// A customer found is itself the customer to read.
				$found[] = 'customers' === $endpoint && is_array( $hit ) ? array( 'customer' => $hit['id'] ?? '' ) : $hit;
			}
		}
		// A subscription's first payment has no user_id of its own; the
		// subscription, on its list, does.
		foreach ( array( 'payment_intents', 'subscriptions' ) as $endpoint ) {
			$recent = $this->list_all(
				$endpoint,
				array(
					'created[gte]' => time() - self::SEARCH_LAG,
					'limit'        => 100,
					'expand[0]'    => 'data.customer',
				),
				$id
			);
			if ( null === $recent ) {
				return null;
			}
			foreach ( $recent as $object ) {
				if ( ! is_array( $object ) || self::names_reader( $object, $user_id, $emails ) ) {
					$found[] = $object;
				}
			}
		}

		$customers = array();
		$loose     = array();
		foreach ( $found as $object ) {
			$customer  = is_array( $object ) ? ( $object['customer'] ?? '' ) : '';
			$customer  = is_array( $customer ) ? (string) ( $customer['id'] ?? '' ) : (string) $customer;
			$intent_id = is_array( $object ) && 'payment_intent' === ( $object['object'] ?? '' ) ? (string) ( $object['id'] ?? '' ) : '';
			if ( '' !== $customer ) {
				$customers[] = $customer;
			} elseif ( '' !== $intent_id ) {
				$loose[ $intent_id ] = $object;
			} else {
				// Can't tell whose it is, or where to look for the rest.
				$this->logger->warning( 'abandoned_checkout.payments_unreadable', array( 'record_id' => $id ) );
				return null;
			}
		}
		return array( array_values( array_unique( $customers ) ), $loose );
	}

	/**
	 * Whether an object from the account's newest names the reader: the
	 * plugin's user_id on it or its customer, or the reader's address as its
	 * receipt_email or its customer's email.
	 *
	 * @param array<string,mixed> $item    PaymentIntent or subscription, customer expanded.
	 * @param string              $user_id The reader's account.
	 * @param string[]            $emails  The reader's addresses, as email_key() gives them.
	 * @return bool
	 */
	private static function names_reader( array $item, string $user_id, array $emails ): bool {
		$customer = is_array( $item['customer'] ?? null ) ? $item['customer'] : array();
		foreach ( array( $item, $customer ) as $holder ) {
			$metadata = is_array( $holder['metadata'] ?? null ) ? $holder['metadata'] : array();
			if ( (int) $user_id > 0 && (string) ( $metadata['user_id'] ?? '' ) === $user_id ) {
				return true;
			}
		}
		foreach ( array( $item['receipt_email'] ?? '', $customer['email'] ?? '' ) as $email ) {
			$email = self::email_key( (string) $email );
			if ( '' !== $email && in_array( $email, $emails, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The reader's Stripe customers: the one stored on the account, every
	 * one Stripe lists under the reader's addresses, and those discover()
	 * found. Stripe's list matches an address exactly, case included, so
	 * each is asked for as written and in lower case. Null when Stripe can't
	 * say, or names more customers than MAX_CUSTOMERS.
	 *
	 * @param int      $record_id  Record, for the log.
	 * @param string   $stored     The customer stored on the account, or ''.
	 * @param string[] $emails     The reader's addresses.
	 * @param string[] $discovered Customers discover() found.
	 * @return string[]|null
	 */
	private function reader_customers( int $record_id, string $stored, array $emails, array $discovered ): ?array {
		$ids = array_merge( '' !== $stored ? array( $stored ) : array(), $discovered );
		foreach ( array_unique( array_merge( $emails, array_map( 'strtolower', $emails ) ) ) as $email ) {
			$found = $this->list_all(
				'customers',
				array(
					'email' => $email,
					'limit' => 100,
				),
				$record_id
			);
			if ( null === $found ) {
				return null;
			}
			foreach ( $found as $customer ) {
				$customer_id = is_array( $customer ) ? (string) ( $customer['id'] ?? '' ) : '';
				if ( '' === $customer_id ) {
					$this->logger->warning( 'abandoned_checkout.payments_unreadable', array( 'record_id' => $record_id ) );
					return null;
				}
				$ids[] = $customer_id;
			}
		}
		$ids = array_values( array_unique( $ids ) );
		if ( count( $ids ) > self::MAX_CUSTOMERS ) {
			$this->logger->warning( 'abandoned_checkout.customers_too_many', array( 'record_id' => $record_id ) );
			return null;
		}
		return $ids;
	}

	/**
	 * Every Checkout Session on the account with a status, created since a
	 * time. Null when the list can't be read in full. Past MAX_LIST_PAGES,
	 * the warning is logged once and lists are held for an hour without
	 * asking Stripe again: the site has more sessions than a reminder may
	 * read through.
	 *
	 * @param string $status    open or complete.
	 * @param int    $since     Unix time.
	 * @param int    $record_id Record, for the log.
	 * @return array<int,mixed>|null
	 */
	private function list_sessions( string $status, int $since, int $record_id ): ?array {
		if ( false !== get_transient( self::SESSIONS_CAPPED ) ) {
			return null;
		}
		$sessions = $this->list_all(
			'checkout/sessions',
			array(
				'status'       => $status,
				'created[gte]' => $since,
				'limit'        => 100,
			),
			$record_id,
			'sessions'
		);
		if ( false === $sessions ) {
			set_transient( self::SESSIONS_CAPPED, 1, HOUR_IN_SECONDS );
			$this->logger->warning(
				'abandoned_checkout.sessions_too_many',
				array(
					'record_id' => $record_id,
					'status'    => $status,
				)
			);
			return null;
		}
		return $sessions;
	}

	/**
	 * Whether a Checkout Session is the reader's: one of their Stripe
	 * customers, their address in customer_email or customer_details (any
	 * case, trimmed), or the plugin's metadata naming their account or this
	 * checkout.
	 *
	 * @param array<string,mixed> $session   Session from a Stripe list.
	 * @param array<string,mixed> $record    Record.
	 * @param string[]            $customers The reader's Stripe customers.
	 * @param string[]            $emails    The reader's addresses, as email_key() gives them.
	 * @return bool
	 */
	private static function is_readers( array $session, array $record, array $customers, array $emails ): bool {
		$customer = $session['customer'] ?? '';
		$customer = is_array( $customer ) ? (string) ( $customer['id'] ?? '' ) : (string) $customer;
		if ( '' !== $customer && in_array( $customer, $customers, true ) ) {
			return true;
		}
		$details = is_array( $session['customer_details'] ?? null ) ? $session['customer_details'] : array();
		foreach ( array( $session['customer_email'] ?? '', $details['email'] ?? '' ) as $email ) {
			$email = self::email_key( (string) $email );
			if ( '' !== $email && in_array( $email, $emails, true ) ) {
				return true;
			}
		}
		$metadata = is_array( $session['metadata'] ?? null ) ? $session['metadata'] : array();
		$key      = (string) ( $record['checkout_key'] ?? '' );
		return ( (int) $record['user_id'] > 0 && (string) ( $metadata['user_id'] ?? '' ) === (string) $record['user_id'] )
			|| ( '' !== $key && (string) ( $metadata[ self::METADATA_KEY ] ?? '' ) === $key );
	}

	/**
	 * An address as sessions are matched by: trimmed, lower case.
	 *
	 * @param string $email Address.
	 * @return string
	 */
	private static function email_key( string $email ): string {
		return strtolower( trim( $email ) );
	}

	/**
	 * Make one call that shuts a way to pay. Its answer is only logged: the
	 * caller reads Stripe again to see what happened.
	 *
	 * @param string $action expire, cancel_payment, void_invoice or cancel_subscription.
	 * @param string $target The session, PaymentIntent, invoice or subscription ID.
	 * @return void
	 */
	private function shut( string $action, string $target ): void {
		list( $pattern, $done, $warning ) = self::SHUT_CALLS[ $action ];
		if ( 1 !== preg_match( $pattern, $target ) ) {
			$this->logger->warning( $warning, array( 'id' => $target ) );
			return;
		}
		// Each call is safe to repeat, so a later pass can finish one that failed.
		$idempotency = 'ppaccess-abandoned-' . $target . '-' . ( 'void_invoice' === $action ? 'void' : 'cancel' );
		$answer      = match ( $action ) {
			'expire'              => $this->stripe->request( 'POST', 'checkout/sessions/' . $target . '/expire', array() ),
			'cancel_payment'      => $this->stripe->request( 'POST', 'payment_intents/' . $target . '/cancel', array(), $idempotency ),
			'void_invoice'        => $this->stripe->void_invoice( $target, $idempotency ),
			'cancel_subscription' => $this->stripe->cancel_subscription( $target, false, $idempotency ),
		};
		if ( (string) ( $answer['status'] ?? '' ) !== $done ) {
			$this->logger->warning( $warning, array( 'id' => $target ) );
		}
	}

	/**
	 * Whether the record is still open at the generation it was read at.
	 * False once the reader has checked out again: what was read belongs to
	 * the old checkout, and the new one is not this request's to touch.
	 *
	 * @param array<string,mixed> $record Record.
	 * @return bool
	 */
	private function still_current( array $record ): bool {
		if ( $this->records->is_current( (int) $record['id'], (string) ( $record['generation'] ?? '' ) ) ) {
			return true;
		}
		$this->logger->warning( 'abandoned_checkout.superseded', array( 'record_id' => (int) $record['id'] ) );
		return false;
	}

	/**
	 * Log why a record can't be vouched for.
	 *
	 * @param int    $record_id Record ID.
	 * @param string $reason    Why.
	 * @return string CHECKOUT_UNSAFE.
	 */
	private function unsafe( int $record_id, string $reason ): string {
		$this->logger->warning(
			'abandoned_checkout.unsafe',
			array(
				'record_id' => $record_id,
				'reason'    => $reason,
			)
		);
		return self::CHECKOUT_UNSAFE;
	}

	/**
	 * Log that the reader has paid before.
	 *
	 * @param int $record_id Record ID.
	 * @return string CHECKOUT_PAID_BEFORE.
	 */
	private function paid_before( int $record_id ): string {
		$this->logger->warning(
			'abandoned_checkout.unsafe',
			array(
				'record_id' => $record_id,
				'reason'    => 'paid_before',
			)
		);
		return self::CHECKOUT_PAID_BEFORE;
	}

	/**
	 * Every Checkout Session the record has opened.
	 *
	 * @param array<string,mixed> $record Record.
	 * @return string[]
	 */
	private static function sessions_of( array $record ): array {
		$ids = (array) preg_split( '/\s+/', trim( (string) ( $record['session_ids'] ?? '' ) . ' ' . (string) ( $record['session_id'] ?? '' ) ) );
		return array_values( array_unique( array_filter( array_map( static fn( $id ): string => self::session_id( (string) $id ), $ids ) ) ) );
	}

	/**
	 * Every object a Stripe list or search returns, page by page. Null when
	 * a page can't be read, and for payments also when there are more than
	 * MAX_LIST_PAGES of them: the part not read could hold the payment that
	 * matters. For sessions that is false instead, and the caller logs it.
	 *
	 * @param string              $endpoint  List or search endpoint.
	 * @param array<string,mixed> $params    Filters or query, page size and expansions.
	 * @param int                 $record_id Record, for the log.
	 * @param string              $what      payments or sessions, for the log.
	 * @return array<int,mixed>|null|false
	 */
	private function list_all( string $endpoint, array $params, int $record_id, string $what = 'payments' ): array|null|false {
		$objects = array();
		for ( $page = 1; $page <= self::MAX_LIST_PAGES; $page++ ) {
			// A read: a blip at Stripe or the hub is tried again before it holds.
			$answer = $this->stripe->request_idempotent( 'GET', $endpoint, $params );
			if ( ! isset( $answer['data'] ) || ! is_array( $answer['data'] ) ) {
				$this->logger->warning( 'abandoned_checkout.' . $what . '_unreadable', array( 'record_id' => $record_id ) );
				return null;
			}
			$objects = array_merge( $objects, $answer['data'] );
			if ( empty( $answer['has_more'] ) ) {
				return $objects;
			}
			// A search pages by its own cursor, a list by the last ID.
			$search = isset( $params['query'] );
			$last   = end( $answer['data'] );
			$after  = $search ? (string) ( $answer['next_page'] ?? '' ) : ( is_array( $last ) ? (string) ( $last['id'] ?? '' ) : '' );
			if ( '' === $after ) {
				$this->logger->warning( 'abandoned_checkout.' . $what . '_unreadable', array( 'record_id' => $record_id ) );
				return null;
			}
			$params[ $search ? 'page' : 'starting_after' ] = $after;
		}
		if ( 'sessions' === $what ) {
			return false;
		}
		$this->logger->warning( 'abandoned_checkout.payments_too_many', array( 'record_id' => $record_id ) );
		return null;
	}

	/**
	 * Whether the inline checkout tagged this PaymentIntent with the record's
	 * key: on the intent itself for a one-off payment, on the subscription
	 * for its first invoice's payment. A later invoice of that subscription
	 * isn't the checkout's.
	 *
	 * @param array<string,mixed> $intent PaymentIntent, its invoice and subscription expanded.
	 * @param string              $key    The record's checkout key.
	 * @return bool
	 */
	private static function belongs_to( array $intent, string $key ): bool {
		$invoice = $intent['invoice'] ?? null;
		if ( null === $invoice || '' === $invoice ) {
			$tag = (string) ( $intent['metadata'][ self::METADATA_KEY ] ?? '' );
		} elseif ( is_array( $invoice ) && 'subscription_create' === (string) ( $invoice['billing_reason'] ?? '' ) ) {
			$tag = (string) ( self::subscription_of( $intent )['metadata'][ self::METADATA_KEY ] ?? '' );
		} else {
			return false;
		}
		return '' !== $tag && hash_equals( $key, $tag );
	}

	/**
	 * The subscription behind an invoice's PaymentIntent, expanded, or [].
	 *
	 * @param array<string,mixed> $intent PaymentIntent.
	 * @return array<string,mixed>
	 */
	private static function subscription_of( array $intent ): array {
		$invoice = is_array( $intent['invoice'] ?? null ) ? $intent['invoice'] : array();
		return is_array( $invoice['subscription'] ?? null ) ? $invoice['subscription'] : array();
	}

	/**
	 * Whether the intent's subscription is a trial still running.
	 *
	 * @param array<string,mixed> $intent PaymentIntent.
	 * @return bool
	 */
	private static function trial_running( array $intent ): bool {
		return 'trialing' === (string) ( self::subscription_of( $intent )['status'] ?? '' );
	}

	/**
	 * The URL if it is on this site, else ''.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private function same_site_url( string $url ): string {
		$url = esc_url_raw( $url );
		return '' !== $url ? substr( wp_validate_redirect( $url, '' ), 0, 2000 ) : '';
	}

	/**
	 * A Checkout Session ID, or '' if the value isn't one.
	 *
	 * @param string $id Candidate.
	 * @return string
	 */
	private static function session_id( string $id ): string {
		return 1 === preg_match( '/^cs_(test|live)_[A-Za-z0-9]{10,240}$/', $id ) ? $id : '';
	}

	/**
	 * Signature for an unsubscribe link.
	 *
	 * @param string $email_hash Keyed email hash.
	 * @return string
	 */
	private static function signature( string $email_hash ): string {
		return hash_hmac( 'sha256', self::TOPIC . '|' . $email_hash, wp_salt( 'nonce' ) );
	}
}
