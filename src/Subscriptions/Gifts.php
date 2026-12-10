<?php
/**
 * Gift subscriptions service.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Subscriptions;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are escaped at REST/admin output boundaries.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value, WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Custom plugin tables and reporting queries intentionally use wpdb with sanitized values.

use PaywallProjectAccess\Domain\Level;
use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Emails\EmailService;
use PaywallProjectAccess\Support\CurrencyFormatter;
use PaywallProjectAccess\Support\Settings;
use RuntimeException;

/**
 * Gift subscriptions service — handles creation, delivery, and redemption of gift subscriptions.
 *
 * @package PaywallProjectAccess\Subscriptions
 */
final class Gifts {

	public const STATUS_PENDING_PAYMENT = 'pending_payment';
	public const STATUS_SCHEDULED       = 'scheduled';
	public const STATUS_DELIVERED       = 'delivered';
	public const STATUS_REDEEMED        = 'redeemed';
	public const STATUS_CANCELED        = 'canceled';

	/**
	 * Last error message from a failed operation.
	 *
	 * @var string
	 */
	private string $last_error = '';

	/**
	 * Constructor.
	 *
	 * @param EmailService           $emails             Email service.
	 * @param LevelRepository        $levels             Level repository.
	 * @param TransactionRepository  $transactions      Transaction repository.
	 * @param CouponRepository       $coupons            Coupon repository.
	 * @param Settings               $settings           Plugin settings.
	 * @param CurrencyFormatter|null $currency_formatter Optional currency formatter.
	 */
	public function __construct(
		private readonly EmailService $emails,
		private readonly LevelRepository $levels,
		private readonly TransactionRepository $transactions,
		private readonly CouponRepository $coupons,
		private readonly Settings $settings,
		private readonly ?CurrencyFormatter $currency_formatter = null
	) {}

	/**
	 * Register WordPress hooks.
	 */
	public function register(): void {
		add_action( 'ppaccess_cron_heartbeat', array( $this, 'deliver_due' ) );
		add_action( 'ppaccess_cron_heartbeat', array( $this, 'send_reminders' ) );
		add_action( 'ppaccess_transaction_refunded', array( $this, 'cancel_refunded' ), 10, 3 );
	}

	/**
	 * Cancel the gift a fully refunded transaction paid for, unless it was
	 * already redeemed. Runs for refunds made here and in the Stripe dashboard,
	 * since both announce `ppaccess_transaction_refunded`. A redeemed gift is
	 * left alone: the recipient's access is the publisher's call.
	 *
	 * @param int   $transaction_id Transaction ID.
	 * @param float $total          Total refunded now, in major units.
	 * @param float $previous       Total refunded before, in major units.
	 * @return void
	 */
	public function cancel_refunded( $transaction_id, $total = 0.0, $previous = 0.0 ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Hook signature.
		global $wpdb;
		$transaction_id = (int) $transaction_id;
		if ( $transaction_id <= 0 ) {
			return;
		}
		$txn = $this->transactions->find( $transaction_id );
		if ( ! $txn ) {
			return;
		}
		$refunded = (int) round( max( (float) $total, (float) ( $txn['amount_refunded'] ?? 0 ) ) * 100 );
		$full     = 'refunded' === (string) ( $txn['status'] ?? '' ) || $refunded >= (int) round( (float) ( $txn['amount'] ?? 0 ) * 100 );
		if ( ! $full ) {
			return;
		}

		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE transaction_id = %d LIMIT 1', $this->table(), $transaction_id ),
			ARRAY_A
		);
		if ( ! is_array( $row ) || in_array( (string) $row['status'], array( self::STATUS_REDEEMED, self::STATUS_CANCELED ), true ) ) {
			return;
		}

		// Conditional on status, so a redemption that lands first is never undone.
		$changed = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET status = %s, updated_at = %s WHERE id = %d AND status NOT IN (%s, %s)',
				$this->table(),
				self::STATUS_CANCELED,
				current_time( 'mysql', true ),
				(int) $row['id'],
				self::STATUS_REDEEMED,
				self::STATUS_CANCELED
			)
		);
		if ( $changed ) {
			do_action( 'ppaccess_gift_canceled', (int) $row['id'], $row, 'refunded' );
		}
	}

	/**
	 * Why a gift cannot be redeemed by the given email address, or '' when it can.
	 *
	 * Every redeem path checks this before it writes anything, so a refused
	 * redemption never touches the reader's account.
	 *
	 * @param array<string,mixed> $row   Gift row.
	 * @param string|null         $email Email of the account redeeming, or null to check the status only.
	 * @return string Reason shown to the reader, or ''.
	 */
	public static function redeem_refusal( array $row, ?string $email ): string {
		$status = (string) ( $row['status'] ?? '' );
		if ( self::STATUS_REDEEMED === $status ) {
			return __( 'This gift has already been redeemed.', 'paywallproject' );
		}
		if ( self::STATUS_CANCELED === $status ) {
			return __( 'This gift subscription has been canceled.', 'paywallproject' );
		}
		if ( ! in_array( $status, array( self::STATUS_SCHEDULED, self::STATUS_DELIVERED ), true ) ) {
			return __( 'This gift is not ready to redeem yet.', 'paywallproject' );
		}
		if ( null !== $email && strtolower( trim( $email ) ) !== strtolower( trim( (string) ( $row['recipient_email'] ?? '' ) ) ) ) {
			return __( 'Please sign in with the recipient email address to redeem this gift.', 'paywallproject' );
		}
		return '';
	}

	/**
	 * Get the gifts database table name.
	 *
	 * @return string Table name including prefix.
	 */
	public function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'ppaccess_gift_subscriptions';
	}

	/**
	 * Get the last error message from a failed deliver or redeem operation.
	 *
	 * @return string Error message, or empty string if last operation succeeded.
	 */
	public function last_error(): string {
		return $this->last_error;
	}

	/**
	 * Get all valid gift subscription status values.
	 *
	 * @return string[] List of status constants.
	 */
	public static function statuses(): array {
		return array(
			self::STATUS_PENDING_PAYMENT,
			self::STATUS_SCHEDULED,
			self::STATUS_DELIVERED,
			self::STATUS_REDEEMED,
			self::STATUS_CANCELED,
		);
	}

	/**
	 * Calculate the expiry timestamp for a gift subscription based on the level's interval.
	 *
	 * @param Level    $level Subscription level.
	 * @param int|null $from  Optional base timestamp (defaults to now).
	 * @return int|null Expiry timestamp or null if level has no interval.
	 */
	public static function expiry_timestamp_for_level( Level $level, ?int $from = null ): ?int {
		if ( (int) $level->interval_count <= 0 ) {
			return null;
		}

		$unit = match ( $level->interval ) {
			'day', 'week', 'month', 'year' => $level->interval,
			default => 'month',
		};
		$base = $from ?? time();
		$ts   = strtotime( '+' . max( 1, (int) $level->interval_count ) . ' ' . $unit, $base );

		return $ts ? (int) $ts : null;
	}

	/**
	 * Create a pending gift subscription from a logged-in sender.
	 *
	 * @param int         $sender_user_id  Sender's WordPress user ID (0 for anonymous).
	 * @param string      $recipient_email Recipient email address.
	 * @param int         $level_id        Subscription level ID.
	 * @param string|null $delivery_at     Optional scheduled delivery datetime string.
	 * @param string      $message         Optional gift message.
	 * @return int New gift subscription ID.
	 * @throws RuntimeException When the gift cannot be created.
	 */
	public function purchase( int $sender_user_id, string $recipient_email, int $level_id, ?string $delivery_at, string $message ): int {
		$sender = $sender_user_id > 0 ? get_user_by( 'id', $sender_user_id ) : false;

		return $this->create_pending(
			array(
				'sender_user_id'       => $sender_user_id,
				'purchaser_first_name' => $sender ? (string) get_user_meta( $sender_user_id, 'first_name', true ) : '',
				'purchaser_last_name'  => $sender ? (string) get_user_meta( $sender_user_id, 'last_name', true ) : '',
				'purchaser_email'      => $sender ? (string) $sender->user_email : '',
				'recipient_email'      => $recipient_email,
				'level_id'             => $level_id,
				'delivery_at'          => $delivery_at,
				'message'              => $message,
			)
		);
	}

	/**
	 * Insert a new pending-payment gift subscription row.
	 *
	 * @param array<string,mixed> $data Gift subscription data.
	 * @return int New gift subscription ID.
	 * @throws RuntimeException When validation fails or the row cannot be inserted.
	 */
	public function create_pending( array $data ): int {
		global $wpdb;

		$level = $this->level_from_data( $data );
		if ( ! $this->is_giftable_level( $level ) ) {
			throw new RuntimeException( __( 'This subscription level cannot be gifted.', 'paywallproject' ) );
		}

		$purchaser_email = sanitize_email( (string) ( $data['purchaser_email'] ?? '' ) );
		$recipient_email = sanitize_email( (string) ( $data['recipient_email'] ?? '' ) );
		if ( '' === $purchaser_email || ! is_email( $purchaser_email ) ) {
			throw new RuntimeException( __( 'Please enter a valid buyer email address.', 'paywallproject' ) );
		}
		if ( '' === $recipient_email || ! is_email( $recipient_email ) ) {
			throw new RuntimeException( __( 'Please enter a valid recipient email address.', 'paywallproject' ) );
		}

		$now    = current_time( 'mysql', true );
		$amount = array_key_exists( 'amount', $data ) ? (float) $data['amount'] : (float) $level->price;
		$row    = array(
			'sender_user_id'           => (int) ( $data['sender_user_id'] ?? 0 ),
			'purchaser_first_name'     => sanitize_text_field( (string) ( $data['purchaser_first_name'] ?? '' ) ),
			'purchaser_last_name'      => sanitize_text_field( (string) ( $data['purchaser_last_name'] ?? '' ) ),
			'purchaser_email'          => $purchaser_email,
			'recipient_first_name'     => sanitize_text_field( (string) ( $data['recipient_first_name'] ?? '' ) ),
			'recipient_last_name'      => sanitize_text_field( (string) ( $data['recipient_last_name'] ?? '' ) ),
			'recipient_email'          => $recipient_email,
			'recipient_user_id'        => null,
			'level_id'                 => $level->id,
			'amount'                   => max( 0, $amount ),
			'currency'                 => strtoupper( (string) ( $data['currency'] ?? $level->currency ) ),
			'coupon_id'                => ! empty( $data['coupon_id'] ) ? (int) $data['coupon_id'] : null,
			'coupon_code'              => ! empty( $data['coupon_code'] ) ? strtoupper( sanitize_text_field( (string) $data['coupon_code'] ) ) : null,
			'stripe_payment_intent_id' => ! empty( $data['stripe_payment_intent_id'] ) ? sanitize_text_field( (string) $data['stripe_payment_intent_id'] ) : null,
			'stripe_customer_id'       => ! empty( $data['stripe_customer_id'] ) ? sanitize_text_field( (string) $data['stripe_customer_id'] ) : null,
			'delivery_at'              => $this->normalize_delivery_at( $data['delivery_at'] ?? null ),
			'delivered_at'             => null,
			'redeemed_at'              => null,
			'paid_at'                  => null,
			'reminder_sent_at'         => null,
			'last_email_sent_at'       => null,
			'transaction_id'           => null,
			'status'                   => self::STATUS_PENDING_PAYMENT,
			'message'                  => sanitize_textarea_field( (string) ( $data['message'] ?? '' ) ),
			'redeem_token'             => $this->generate_token(),
			'created_at'               => $now,
			'updated_at'               => $now,
		);

		$wpdb->insert( $this->table(), $row );
		$id = (int) $wpdb->insert_id;
		if ( $id <= 0 ) {
			throw new RuntimeException( __( 'Could not create the gift subscription.', 'paywallproject' ) );
		}

		do_action( 'ppaccess_gift_created', $id, $row );
		return $id;
	}

	/**
	 * Store the Stripe PaymentIntent and optional customer ID on the gift row.
	 *
	 * @param int    $gift_id           Gift subscription ID.
	 * @param string $payment_intent_id Stripe PaymentIntent ID.
	 * @param string $customer_id       Optional Stripe customer ID.
	 */
	public function set_payment_intent( int $gift_id, string $payment_intent_id, string $customer_id = '' ): void {
		global $wpdb;

		$data = array(
			'stripe_payment_intent_id' => sanitize_text_field( $payment_intent_id ),
			'updated_at'               => current_time( 'mysql', true ),
		);
		if ( '' !== $customer_id ) {
			$data['stripe_customer_id'] = sanitize_text_field( $customer_id );
		}

		$wpdb->update( $this->table(), $data, array( 'id' => $gift_id ) );
	}

	/**
	 * Find a gift subscription by ID.
	 *
	 * @param int $gift_id Gift subscription ID.
	 * @return array<string,mixed>|null Gift row or null if not found.
	 */
	public function find( int $gift_id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $this->table(), $gift_id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Find a gift subscription by its redeem token.
	 *
	 * @param string $token Redeem token.
	 * @return array<string,mixed>|null Gift row or null if not found.
	 */
	public function find_by_token( string $token ): ?array {
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE redeem_token = %s LIMIT 1', $this->table(), sanitize_text_field( $token ) ),
			ARRAY_A
		);
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Find a gift subscription by its Stripe PaymentIntent ID.
	 *
	 * @param string $payment_intent_id Stripe PaymentIntent ID.
	 * @return array<string,mixed>|null Gift row or null if not found.
	 */
	public function find_by_payment_intent( string $payment_intent_id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE stripe_payment_intent_id = %s LIMIT 1', $this->table(), sanitize_text_field( $payment_intent_id ) ),
			ARRAY_A
		);
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Mark a gift as paid, record a transaction, and deliver if due.
	 *
	 * @param int                 $gift_id        Gift subscription ID.
	 * @param array<string,mixed> $payment_intent Optional Stripe PaymentIntent object.
	 * @return array<string,mixed> Updated gift row.
	 * @throws RuntimeException When the gift is not found or is canceled.
	 */
	public function mark_paid( int $gift_id, array $payment_intent = array() ): array {
		global $wpdb;
		$this->last_error = '';

		$row = $this->find( $gift_id );
		if ( ! $row ) {
			throw new RuntimeException( __( 'Gift subscription not found.', 'paywallproject' ) );
		}

		if ( in_array( (string) $row['status'], array( self::STATUS_SCHEDULED, self::STATUS_DELIVERED, self::STATUS_REDEEMED ), true ) ) {
			return $row;
		}
		if ( self::STATUS_CANCELED === (string) $row['status'] ) {
			throw new RuntimeException( __( 'This gift subscription has been canceled.', 'paywallproject' ) );
		}

		$payment_intent_id = (string) ( $payment_intent['id'] ?? $row['stripe_payment_intent_id'] ?? '' );
		$charged           = $this->amount_from_payment_intent( $payment_intent, (float) $row['amount'] );
		// Products bought with the gift share its payment. The ledger records
		// the whole charge; the gift keeps its own price.
		$gift_cents     = $payment_intent['metadata']['ppaccess_gift_cents'] ?? null;
		$amount         = is_numeric( $gift_cents ) ? max( 0, (float) $gift_cents / 100 ) : $charged;
		$currency       = strtoupper( (string) ( $payment_intent['currency'] ?? $row['currency'] ?? 'USD' ) );
		$transaction_id = (int) ( $row['transaction_id'] ?? 0 );
		$metadata       = array(
			'source'                   => 'gift_subscription',
			'gift_id'                  => (int) $row['id'],
			'gift_token'               => (string) $row['redeem_token'],
			'purchaser_email'          => (string) $row['purchaser_email'],
			'recipient_email'          => (string) $row['recipient_email'],
			'stripe_payment_intent_id' => $payment_intent_id,
		);
		if ( ! empty( $row['coupon_id'] ) ) {
			$metadata['coupon_id']   = (int) $row['coupon_id'];
			$metadata['coupon_code'] = (string) $row['coupon_code'];
		}

		$gateway = (string) ( $payment_intent['gateway'] ?? 'stripe' );
		if ( $transaction_id <= 0 ) {
			$existing = '' !== $payment_intent_id ? $this->transactions->find_by_gateway_txn( $gateway, $payment_intent_id ) : null;
			if ( $existing ) {
				$transaction_id = (int) $existing['id'];
			} else {
				$transaction_id = $this->transactions->record(
					array(
						'user_id'        => 0,
						'level_id'       => (int) $row['level_id'],
						'gateway'        => $gateway,
						'gateway_txn_id' => '' !== $payment_intent_id ? $payment_intent_id : null,
						'amount'         => $charged,
						'currency'       => $currency,
						'status'         => 'succeeded',
						'metadata'       => $metadata,
					)
				);
			}
		}

		$now = current_time( 'mysql', true );
		$wpdb->update(
			$this->table(),
			array(
				'status'                   => self::STATUS_SCHEDULED,
				'amount'                   => $amount,
				'currency'                 => $currency,
				'stripe_payment_intent_id' => '' !== $payment_intent_id ? $payment_intent_id : $row['stripe_payment_intent_id'],
				'stripe_customer_id'       => ! empty( $payment_intent['customer'] ) ? (string) $payment_intent['customer'] : $row['stripe_customer_id'],
				'transaction_id'           => $transaction_id > 0 ? $transaction_id : null,
				'paid_at'                  => $now,
				'updated_at'               => $now,
			),
			array( 'id' => (int) $row['id'] )
		);

		if ( ! empty( $row['coupon_id'] ) ) {
			$this->coupons->increment_redemptions( (int) $row['coupon_id'] );
		}

		$refreshed = $this->find( (int) $row['id'] );
		$paid      = is_array( $refreshed ) ? $refreshed : $row;
		$this->send_purchaser_email( $paid );
		$this->send_admin_email( $paid );

		if ( $this->is_due_for_delivery( $paid ) ) {
			$this->deliver( (int) $paid['id'] );
			$refreshed_after = $this->find( (int) $paid['id'] );
			$paid            = is_array( $refreshed_after ) ? $refreshed_after : $paid;
		}

		do_action( 'ppaccess_gift_paid', (int) $row['id'], $paid, $payment_intent );
		return $paid;
	}

	/**
	 * Deliver all scheduled gift subscriptions that are due.
	 */
	public function deliver_due(): void {
		global $wpdb;

		$now  = current_time( 'mysql', true );
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE status = %s AND (delivery_at IS NULL OR delivery_at = '' OR delivery_at <= %s) ORDER BY created_at ASC LIMIT 50",
				$this->table(),
				self::STATUS_SCHEDULED,
				$now
			),
			ARRAY_A
		);

		foreach ( $rows as $row ) {
			$this->deliver( (int) $row['id'] );
		}
	}

	/**
	 * Send the gift email to the recipient and mark it as delivered.
	 *
	 * @param int  $gift_id Gift subscription ID.
	 * @param bool $force   Whether to skip the status check and force delivery.
	 * @return bool True on success, false on failure (check last_error()).
	 */
	public function deliver( int $gift_id, bool $force = false ): bool {
		global $wpdb;
		$this->last_error = '';

		$row = $this->find( $gift_id );
		if ( ! $row ) {
			$this->last_error = __( 'Gift subscription not found.', 'paywallproject' );
			return false;
		}
		if ( self::STATUS_REDEEMED === (string) $row['status'] || self::STATUS_CANCELED === (string) $row['status'] ) {
			$this->last_error = __( 'This gift cannot be emailed because it is already redeemed or canceled.', 'paywallproject' );
			return false;
		}
		if ( ! $force && self::STATUS_SCHEDULED !== (string) $row['status'] ) {
			$this->last_error = __( 'This gift is not ready for delivery yet.', 'paywallproject' );
			return false;
		}

		$sent = $this->emails->send( 'gift_recipient', (string) $row['recipient_email'], $this->email_vars( $row ) );
		if ( ! $sent ) {
			$email_error      = $this->emails->last_error();
			$this->last_error = '' !== $email_error ? $email_error : __( 'The mail provider returned a failure.', 'paywallproject' );
			return false;
		}

		$now    = current_time( 'mysql', true );
		$update = array(
			'last_email_sent_at' => $now,
			'updated_at'         => $now,
		);
		if ( self::STATUS_DELIVERED !== (string) $row['status'] ) {
			$update['status']       = self::STATUS_DELIVERED;
			$update['delivered_at'] = $now;
		}
		$wpdb->update( $this->table(), $update, array( 'id' => $gift_id ) );

		do_action( 'ppaccess_gift_delivered', $gift_id, $row );
		$this->last_error = '';
		return true;
	}

	/**
	 * Resend the gift email to the recipient (forces delivery regardless of status).
	 *
	 * @param int $gift_id Gift subscription ID.
	 * @return bool True on success, false on failure.
	 */
	public function resend( int $gift_id ): bool {
		return $this->deliver( $gift_id, true );
	}

	/**
	 * Send reminder emails for delivered but unredeemed gifts past the reminder threshold.
	 */
	public function send_reminders(): void {
		if ( 1 !== (int) $this->settings->get( 'gift_reminder_enabled', 1 ) ) {
			return;
		}

		global $wpdb;
		$days   = max( 1, (int) $this->settings->get( 'gift_reminder_days', 7 ) );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		$rows   = (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE status = %s AND redeemed_at IS NULL AND reminder_sent_at IS NULL AND delivered_at <= %s ORDER BY delivered_at ASC LIMIT 50',
				$this->table(),
				self::STATUS_DELIVERED,
				$cutoff
			),
			ARRAY_A
		);

		foreach ( $rows as $row ) {
			if ( $this->deliver( (int) $row['id'], true ) ) {
				$wpdb->update(
					$this->table(),
					array(
						'reminder_sent_at' => current_time( 'mysql', true ),
						'updated_at'       => current_time( 'mysql', true ),
					),
					array( 'id' => (int) $row['id'] )
				);
				do_action( 'ppaccess_gift_reminder_sent', (int) $row['id'], $row );
			}
		}
	}

	/**
	 * Redeem a gift subscription by token for a user (returns bool for convenience).
	 *
	 * @param string $token   Redeem token.
	 * @param int    $user_id WordPress user ID of the recipient.
	 * @return bool True on success, false on failure.
	 */
	public function redeem( string $token, int $user_id ): bool {
		try {
			$this->redeem_to_user( $token, $user_id );
			return true;
		} catch ( RuntimeException ) {
			return false;
		}
	}

	/**
	 * Redeem a gift subscription by token and activate it for the given user.
	 *
	 * @param string $token   Redeem token.
	 * @param int    $user_id WordPress user ID of the recipient.
	 * @return array<string,mixed> Updated gift row after redemption.
	 * @throws RuntimeException When the gift is invalid, already redeemed, or email mismatch, or its level became an add-on.
	 */
	public function redeem_to_user( string $token, int $user_id ): array {
		global $wpdb;

		$row = $this->find_by_token( $token );
		if ( ! $row ) {
			throw new RuntimeException( __( 'Gift code not found.', 'paywallproject' ) );
		}
		$refusal = self::redeem_refusal( $row, null );
		if ( '' !== $refusal ) {
			throw new RuntimeException( $refusal );
		}

		$user = get_user_by( 'id', $user_id );
		if ( ! $user ) {
			throw new RuntimeException( __( 'User account not found.', 'paywallproject' ) );
		}
		$refusal = self::redeem_refusal( $row, (string) $user->user_email );
		if ( '' !== $refusal ) {
			throw new RuntimeException( $refusal );
		}

		$level = $this->levels->find( (int) $row['level_id'] );
		if ( ! $level ) {
			throw new RuntimeException( __( 'Subscription level not found.', 'paywallproject' ) );
		}
		AddOns::refuse_as_plan( $level );

		$expires = self::expiry_timestamp_for_level( $level );
		update_user_meta( $user_id, Subscriber::META_LEVEL_ID, $level->id );
		update_user_meta( $user_id, Subscriber::META_PAYMENT_GATEWAY, 'gift' );
		update_user_meta( $user_id, '_ppaccess_payment_type', 'gift' );
		update_user_meta( $user_id, '_ppaccess_gift_id', (int) $row['id'] );
		if ( null !== $expires ) {
			update_user_meta( $user_id, Subscriber::META_EXPIRES, $expires );
		} else {
			update_user_meta( $user_id, Subscriber::META_EXPIRES, 0 );
		}

		$subscriber = Subscriber::for_user( $user_id );
		if ( $subscriber ) {
			$subscriber->set_status( Subscriber::STATUS_ACTIVE, 'gift_redemption' );
		} else {
			update_user_meta( $user_id, Subscriber::META_STATUS, Subscriber::STATUS_ACTIVE );
		}

		$wpdb->update(
			$this->table(),
			array(
				'status'            => self::STATUS_REDEEMED,
				'redeemed_at'       => current_time( 'mysql', true ),
				'recipient_user_id' => $user_id,
				'updated_at'        => current_time( 'mysql', true ),
			),
			array( 'id' => (int) $row['id'] )
		);

		if ( ! empty( $row['transaction_id'] ) ) {
			$wpdb->update(
				$wpdb->prefix . 'ppaccess_transactions',
				array( 'user_id' => $user_id ),
				array( 'id' => (int) $row['transaction_id'] )
			);
		}

		$refreshed_redeemed = $this->find( (int) $row['id'] );
		$redeemed           = is_array( $refreshed_redeemed ) ? $refreshed_redeemed : $row;
		do_action( 'ppaccess_gift_redeemed', (int) $row['id'], $user_id, $redeemed );
		return $redeemed;
	}

	/**
	 * Build the redemption URL for a gift subscription.
	 *
	 * @param array<string,mixed> $gift Gift subscription row.
	 * @return string Redemption URL.
	 */
	public function redemption_url( array $gift ): string {
		$page_id = (int) $this->settings->get( 'page_for_gift_redemptions', 0 );
		$base    = $page_id > 0 ? (string) get_permalink( $page_id ) : home_url( '/' );
		if ( '' === $base ) {
			$base = home_url( '/' );
		}

		return add_query_arg( 'ppaccess_gift', rawurlencode( (string) $gift['redeem_token'] ), $base );
	}

	/**
	 * Get a recent list of gift subscriptions, optionally filtered by status.
	 *
	 * @param int    $limit  Maximum number of results.
	 * @param string $status Optional status filter.
	 * @param int    $offset Rows to skip.
	 * @param int[]  $exclude_sender_ids Purchaser accounts to leave out.
	 * @return array<int,array<string,mixed>> List of gift subscription rows.
	 */
	public function recent( int $limit = 50, string $status = '', int $offset = 0, array $exclude_sender_ids = array() ): array {
		global $wpdb;

		$limit   = max( 1, min( 200, $limit ) );
		$offset  = max( 0, $offset );
		$exclude = array_merge( array( -1 ), array_map( 'intval', $exclude_sender_ids ) );
		if ( '' !== $status && in_array( $status, self::statuses(), true ) ) {
			return (array) $wpdb->get_results(
				$wpdb->prepare(
					'SELECT * FROM %i WHERE status = %s AND sender_user_id NOT IN (' . implode( ',', array_fill( 0, count( $exclude ), '%d' ) ) . ') ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d',
					...array_merge( array( $this->table(), $status ), $exclude, array( $limit, $offset ) )
				),
				ARRAY_A
			);
		}

		return (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE sender_user_id NOT IN (' . implode( ',', array_fill( 0, count( $exclude ), '%d' ) ) . ') ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d',
				...array_merge( array( $this->table() ), $exclude, array( $limit, $offset ) )
			),
			ARRAY_A
		);
	}

	/**
	 * Get gift revenue and count stats for a date range.
	 *
	 * @param string $from Start date (Y-m-d format).
	 * @param string $to   End date (Y-m-d format).
	 * @return array{gifts: int, revenue: float} Aggregate stats.
	 */
	public function range_stats( string $from, string $to ): array {
		global $wpdb;

		$from_mysql = sanitize_text_field( $from ) . ' 00:00:00';
		$to_mysql   = sanitize_text_field( $to ) . ' 23:59:59';
		$row        = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT COUNT(*) AS gifts, COALESCE(SUM(amount), 0) AS revenue FROM %i WHERE status IN (%s,%s,%s) AND paid_at BETWEEN %s AND %s',
				$this->table(),
				self::STATUS_SCHEDULED,
				self::STATUS_DELIVERED,
				self::STATUS_REDEEMED,
				$from_mysql,
				$to_mysql
			),
			ARRAY_A
		);

		return array(
			'gifts'   => (int) ( $row['gifts'] ?? 0 ),
			'revenue' => (float) ( $row['revenue'] ?? 0 ),
		);
	}

	/**
	 * Build the email template variables for a gift subscription.
	 *
	 * @param array<string,mixed> $gift Gift subscription row.
	 * @return array<string,mixed> Template variable map.
	 */
	public function email_vars( array $gift ): array {
		$level          = $this->levels->find( (int) $gift['level_id'] );
		$sender_name    = trim( (string) ( $gift['purchaser_first_name'] ?? '' ) . ' ' . (string) ( $gift['purchaser_last_name'] ?? '' ) );
		$recipient_name = trim( (string) ( $gift['recipient_first_name'] ?? '' ) . ' ' . (string) ( $gift['recipient_last_name'] ?? '' ) );
		if ( '' === $sender_name ) {
			$sender_name = (string) $gift['purchaser_email'];
		}
		if ( '' === $recipient_name ) {
			$recipient_name = (string) $gift['recipient_email'];
		}

		return array(
			'gift_id'                  => (int) $gift['id'],
			'sender_name'              => $sender_name,
			'sender_email'             => (string) $gift['purchaser_email'],
			'recipient_name'           => $recipient_name,
			'recipient_email'          => (string) $gift['recipient_email'],
			'level_name'               => $level ? $level->name : '',
			'amount'                   => $this->format_amount( (float) $gift['amount'], (string) $gift['currency'] ),
			'currency'                 => (string) $gift['currency'],
			'gift_message'             => (string) ( $gift['message'] ?? '' ),
			'redeem_code'              => (string) $gift['redeem_token'],
			'redeem_link'              => $this->redemption_url( $gift ),
			'delivery_date'            => $this->delivery_label( $gift ),
			'stripe_payment_intent_id' => (string) ( $gift['stripe_payment_intent_id'] ?? '' ),
			'coupon_code'              => (string) ( $gift['coupon_code'] ?? '' ),
		);
	}

	/**
	 * Check whether a level can be gifted (active and has a price).
	 *
	 * @param Level|null $level Subscription level to check.
	 * @return bool True if the level is giftable.
	 */
	public function is_giftable_level( ?Level $level ): bool {
		return $level instanceof Level && 'active' === $level->status && (float) $level->price > 0 && ! $level->addon;
	}

	/**
	 * Resolve a Level from gift data (by level_id or level slug).
	 *
	 * @param array<string,mixed> $data Gift data containing level_id or level slug.
	 * @return Level Resolved subscription level.
	 * @throws RuntimeException When no matching level is found.
	 */
	private function level_from_data( array $data ): Level {
		$level = null;
		if ( ! empty( $data['level_id'] ) ) {
			$level = $this->levels->find( (int) $data['level_id'] );
		} elseif ( ! empty( $data['level'] ) ) {
			$level = $this->levels->find_by_slug( sanitize_key( (string) $data['level'] ) );
		}
		if ( ! $level ) {
			throw new RuntimeException( __( 'Subscription level not found.', 'paywallproject' ) );
		}
		return $level;
	}

	/**
	 * Generate a unique redeem token.
	 *
	 * @return string Unique uppercase hex token.
	 */
	private function generate_token(): string {
		global $wpdb;

		do {
			$token = strtoupper( bin2hex( random_bytes( 16 ) ) );
			$found = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE redeem_token = %s LIMIT 1', $this->table(), $token ) );
		} while ( null !== $found );

		return $token;
	}

	/**
	 * Normalize a delivery_at value to a MySQL UTC datetime string.
	 *
	 * @param mixed $value Raw delivery date value.
	 * @return string|null Normalized datetime string or null.
	 */
	private function normalize_delivery_at( mixed $value ): ?string {
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return null;
		}
		$ts = strtotime( $value );
		if ( ! $ts ) {
			return null;
		}
		return gmdate( 'Y-m-d H:i:s', $ts );
	}

	/**
	 * Extract the paid amount in currency units from a Stripe PaymentIntent.
	 *
	 * @param array<string,mixed> $payment_intent Stripe PaymentIntent object.
	 * @param float               $fallback       Fallback amount if not found.
	 * @return float Amount in currency units.
	 */
	private function amount_from_payment_intent( array $payment_intent, float $fallback ): float {
		foreach ( array( 'amount_received', 'amount' ) as $key ) {
			if ( isset( $payment_intent[ $key ] ) && is_numeric( $payment_intent[ $key ] ) ) {
				return max( 0, (float) $payment_intent[ $key ] / 100 );
			}
		}
		return max( 0, $fallback );
	}

	/**
	 * Check whether a gift subscription is due for delivery now.
	 *
	 * @param array<string,mixed> $gift Gift subscription row.
	 * @return bool True if delivery is due.
	 */
	private function is_due_for_delivery( array $gift ): bool {
		if ( empty( $gift['delivery_at'] ) ) {
			return true;
		}
		$ts = strtotime( (string) $gift['delivery_at'] );
		return ! $ts || $ts <= time();
	}

	/**
	 * Send the purchase confirmation email to the gift purchaser.
	 *
	 * @param array<string,mixed> $gift Gift subscription row.
	 */
	private function send_purchaser_email( array $gift ): void {
		if ( ! empty( $gift['purchaser_email'] ) ) {
			$this->emails->send( 'gift_purchaser', (string) $gift['purchaser_email'], $this->email_vars( $gift ) );
		}
	}

	/**
	 * Send the admin notification email for a new gift subscription.
	 *
	 * @param array<string,mixed> $gift Gift subscription row.
	 */
	private function send_admin_email( array $gift ): void {
		$setting = (string) $this->settings->get( 'admin_notification_email', '' );
		$raw     = '' !== $setting ? $setting : (string) get_option( 'admin_email', '' );
		$emails  = array_filter( array_map( 'sanitize_email', array_map( 'trim', explode( ',', $raw ) ) ) );
		$vars    = $this->email_vars( $gift );
		foreach ( $emails as $to ) {
			$this->emails->send( 'admin_gift_subscription', $to, $vars );
		}
	}

	/**
	 * Format a monetary amount for display.
	 *
	 * @param float  $amount   Amount to format.
	 * @param string $currency ISO currency code.
	 * @return string Formatted amount string with currency code.
	 */
	private function format_amount( float $amount, string $currency ): string {
		$formatter = $this->currency_formatter ?? new CurrencyFormatter( $this->settings );
		return $formatter->format( $amount, $currency ) . ' ' . strtoupper( $currency );
	}

	/**
	 * Get a human-readable delivery date label for a gift.
	 *
	 * @param array<string,mixed> $gift Gift subscription row.
	 * @return string Formatted delivery date or "Immediately".
	 */
	private function delivery_label( array $gift ): string {
		if ( empty( $gift['delivery_at'] ) ) {
			return __( 'Immediately', 'paywallproject' );
		}
		$ts = strtotime( (string) $gift['delivery_at'] );
		if ( ! $ts ) {
			return __( 'Immediately', 'paywallproject' );
		}
		return wp_date( get_option( 'date_format' ), $ts );
	}
}
