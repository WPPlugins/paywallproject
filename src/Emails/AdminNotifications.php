<?php
/**
 * Admin notification emails for payment and subscription lifecycle events.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Emails;

use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Subscriptions\TransactionRepository;
use PaywallProjectAccess\Support\CurrencyFormatter;
use WP_User;

/**
 * Notifies the site admin when a payment succeeds, when a subscription is
 * canceled, and when a subscription expires.
 *
 * Recurring subscriptions are owned by Stripe and are never expired by the
 * expiration cron, so the "expired" notification covers the non-recurring
 * subscribers the issue asks about. Renewal reminders are likewise sent only
 * to non-recurring subscribers (see {@see RenewalReminder}).
 *
 * @package PaywallProjectAccess
 */
final class AdminNotifications {

	/**
	 * User-meta key tracking the last expiry+schedule we emailed admins about,
	 * so the daily sweep never double-sends for the same subscriber.
	 *
	 * @var string
	 */
	private const EXPIRED_SENT_META = '_ppaccess_admin_expired_notified';

	/**
	 * Constructor.
	 *
	 * @param EmailService      $emails   Email service.
	 * @param LevelRepository   $levels   Level repository.
	 * @param CurrencyFormatter $currency Currency formatter.
	 */
	public function __construct(
		private readonly EmailService $emails,
		private readonly LevelRepository $levels,
		private readonly CurrencyFormatter $currency
	) {}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'ppaccess_transaction_recorded', array( $this, 'on_transaction_recorded' ), 10, 2 );
		add_action( 'ppaccess_subscriber_status_changed', array( $this, 'on_status_changed' ), 10, 4 );
		// The "expired" admin notice is time-anchored (configurable N days
		// before/after expiry), so it runs from the daily expiration cron rather
		// than firing on the status change. Dedup meta guards against the
		// heartbeat + scheduled run both firing on the same day.
		add_action( 'ppaccess_cron_expiration_check', array( $this, 'run_expired_notifications' ) );
		add_action( 'ppaccess_cron_heartbeat', array( $this, 'run_expired_notifications' ) );
	}

	/**
	 * Notify admins when a payment succeeds.
	 *
	 * Fires for every recorded transaction; only successful, non-zero payments
	 * generate an email (free / 100%-off checkouts are skipped as no money
	 * changed hands).
	 *
	 * @param int                 $user_id     Subscriber user ID.
	 * @param array<string,mixed> $transaction Recorded transaction row.
	 * @return void
	 */
	public function on_transaction_recorded( int $user_id, array $transaction ): void {
		$status = (string) ( $transaction['status'] ?? '' );
		$amount = (float) ( $transaction['amount'] ?? 0 );
		if ( 'succeeded' !== $status || $amount <= 0 ) {
			return;
		}

		$level_id = (int) ( $transaction['level_id'] ?? 0 );
		// A renewal of a subscription made outside our checkout (an import,
		// for example) carries no level in Stripe, so the row has none. The
		// reader's own level is then the best answer, not the word
		// "Subscription".
		if ( $level_id <= 0 && $user_id > 0 ) {
			$level_id = (int) get_user_meta( $user_id, Subscriber::META_LEVEL_ID, true );
		}
		$level     = $level_id > 0 ? $this->levels->find( $level_id ) : null;
		$currency  = (string) ( $transaction['currency'] ?? 'USD' );
		$reference = (string) ( $transaction['gateway_txn_id'] ?? '' );
		if ( '' === $reference ) {
			$reference = (string) ( $transaction['gateway_session_id'] ?? '' );
		}

		// Customer data (name, email, phone, shipping, billing) is auto-filled by
		// EmailService::send() from the user id; only transaction-specific vars
		// are passed here.
		// A payment with no account behind it (a gift purchase is recorded with
		// user 0) gets no auto-filled customer tags, so fill them here or the
		// email shows a literal {user_email}.
		$customer = array();
		if ( $user_id <= 0 || ! get_user_by( 'id', $user_id ) ) {
			$meta     = is_array( $transaction['metadata'] ?? null ) ? $transaction['metadata'] : array();
			$customer = array(
				'user_email'       => (string) ( $meta['purchaser_email'] ?? $meta['email'] ?? '' ),
				'user_name'        => '',
				'first_name'       => '',
				'last_name'        => '',
				'phone'            => '',
				'shipping_address' => '',
				'billing_address'  => '',
			);
		}

		$subscriber_url = $this->subscriber_admin_url( $user_id );
		$this->dispatch(
			'admin_payment_succeeded',
			$customer + array(
				'level_name'      => $level ? $level->name : __( 'Subscription', 'paywallproject' ),
				'payment_type'    => self::payment_type( $transaction ),
				'amount'          => $this->format_amount( $amount, $currency ),
				'gateway'         => (string) ( $transaction['gateway'] ?? 'stripe' ),
				'payment_date'    => $this->format_date( (string) ( $transaction['created_at'] ?? '' ) ),
				'transaction_ref' => $reference,
				'subscriber_url'  => $subscriber_url,
				'admin_url'       => $subscriber_url, // Legacy alias for the renamed {subscriber_url} tag.
			),
			$user_id,
			$level_id
		);
	}

	/**
	 * What a payment was for, in words an admin reads at a glance: a new
	 * subscription, a renewal or a plan change.
	 *
	 * TransactionRepository::payment_kind() decides which. Add-on payments
	 * say so, so they are not mistaken for the reader's main plan.
	 *
	 * @param array<string,mixed> $transaction Recorded transaction row.
	 * @return string
	 */
	public static function payment_type( array $transaction ): string {
		$metadata = $transaction['metadata'] ?? array();
		if ( is_string( $metadata ) ) {
			$metadata = json_decode( $metadata, true );
		}
		$addon = is_array( $metadata ) && ! empty( $metadata['addon'] );
		$kind  = TransactionRepository::payment_kind( $transaction );

		if ( TransactionRepository::KIND_RENEWAL === $kind ) {
			return $addon ? __( 'Add-on renewal', 'paywallproject' ) : __( 'Renewal', 'paywallproject' );
		}
		if ( TransactionRepository::KIND_PLAN_CHANGE === $kind ) {
			return __( 'Plan change', 'paywallproject' );
		}
		return $addon ? __( 'New add-on', 'paywallproject' ) : __( 'New subscription', 'paywallproject' );
	}

	/**
	 * Notify admins when a subscription is canceled.
	 *
	 * Expiry is handled separately by {@see run_expired_notifications()} so it
	 * can honor the configurable before/after schedule.
	 *
	 * @param int    $user_id    Subscriber user ID.
	 * @param string $new_status New status.
	 * @param string $old_status Previous status.
	 * @param string $source     Change source.
	 * @return void
	 */
	public function on_status_changed( int $user_id, string $new_status, string $old_status, string $source ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Source is part of the action signature.
		// Only act on a real transition so re-setting the same status does not
		// fire a duplicate email.
		if ( $new_status === $old_status || Subscriber::STATUS_CANCELED !== $new_status ) {
			return;
		}

		$user = $user_id > 0 ? get_user_by( 'id', $user_id ) : null;
		if ( ! $user instanceof WP_User ) {
			return;
		}

		$this->dispatch( 'admin_subscription_canceled', $this->lifecycle_vars( $user_id ), $user_id, (int) get_user_meta( $user_id, Subscriber::META_LEVEL_ID, true ) );
	}

	/**
	 * Daily sweep that emails admins about (non-recurring) subscriptions whose
	 * expiry date falls on the configured offset — N days before or after expiry.
	 *
	 * Recurring subscriptions auto-renew through Stripe, so they are skipped (a
	 * "will expire / has expired" notice is misleading for them).
	 *
	 * @return void
	 */
	public function run_expired_notifications(): void {
		$tpl = $this->emails->template( 'admin_subscription_expired' );
		if ( empty( $tpl['enabled'] ) ) {
			return;
		}

		$direction = 'before' === ( $tpl['schedule_direction'] ?? 'after' ) ? 'before' : 'after';
		$days      = max( 0, (int) ( $tpl['schedule_days'] ?? 0 ) );

		// The expiry timestamp we are looking for, expressed as a calendar date
		// in the site timezone: today + N (before) or today - N (after).
		$base       = 'before' === $direction ? ( time() + $days * DAY_IN_SECONDS ) : ( time() - $days * DAY_IN_SECONDS );
		$target_ymd = wp_date( 'Y-m-d', $base );
		$token      = $direction . ':' . $days;

		// Narrow the query to a generous window around the target, then match the
		// exact calendar date in PHP (avoids server-vs-site timezone drift).
		$users = get_users(
			array(
				'fields'     => 'ID',
				'number'     => -1,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Daily cron sweep over plugin-owned subscriber meta.
				'meta_query' => array(
					'relation' => 'AND',
					array(
						'key'     => Subscriber::META_STATUS,
						'compare' => 'EXISTS',
					),
					array(
						'key'     => Subscriber::META_EXPIRES,
						'value'   => array( $base - 2 * DAY_IN_SECONDS, $base + 2 * DAY_IN_SECONDS ),
						'compare' => 'BETWEEN',
						'type'    => 'NUMERIC',
					),
				),
			)
		);

		foreach ( $users as $uid ) {
			$uid     = (int) $uid;
			$expires = (int) get_user_meta( $uid, Subscriber::META_EXPIRES, true );
			if ( $expires <= 0 || wp_date( 'Y-m-d', $expires ) !== $target_ymd ) {
				continue;
			}

			$level_id = (int) get_user_meta( $uid, Subscriber::META_LEVEL_ID, true );
			$level    = $level_id > 0 ? $this->levels->find( $level_id ) : null;
			if ( $level && $level->recurring ) {
				continue;
			}

			// Send once per subscriber per expiry + schedule. Re-sends if the
			// admin later changes the offset or the subscriber's expiry moves.
			$sent_for = (string) get_user_meta( $uid, self::EXPIRED_SENT_META, true );
			if ( $sent_for === $token . ':' . $expires ) {
				continue;
			}

			$user = get_user_by( 'id', $uid );
			if ( ! $user instanceof WP_User ) {
				continue;
			}

			$this->dispatch( 'admin_subscription_expired', $this->lifecycle_vars( $uid ), $uid, $level_id );
			update_user_meta( $uid, self::EXPIRED_SENT_META, $token . ':' . $expires );
		}
	}

	/**
	 * Build the subscription-specific merge vars for a lifecycle email
	 * (canceled/expired). Customer data is auto-filled by EmailService::send().
	 *
	 * @param int $user_id Subscriber user ID.
	 * @return array<string,mixed>
	 */
	private function lifecycle_vars( int $user_id ): array {
		$level_id = (int) get_user_meta( $user_id, Subscriber::META_LEVEL_ID, true );
		$level    = $level_id > 0 ? $this->levels->find( $level_id ) : null;
		$expires  = (int) get_user_meta( $user_id, Subscriber::META_EXPIRES, true );

		$subscriber_url = $this->subscriber_admin_url( $user_id );
		return array(
			'level_name'     => $level ? $level->name : __( 'Subscription', 'paywallproject' ),
			'expires_date'   => $expires > 0 ? wp_date( get_option( 'date_format' ), $expires ) : '',
			'subscriber_url' => $subscriber_url,
			'admin_url'      => $subscriber_url, // Legacy alias for the renamed {subscriber_url} tag.
		);
	}

	/**
	 * Send a template to every configured admin recipient.
	 *
	 * @param string              $template Template key.
	 * @param array<string,mixed> $vars     Template variables.
	 * @param int                 $user_id  Related subscriber ID.
	 * @param int                 $level_id Level the email is about (adds that level's recipients).
	 * @return void
	 */
	private function dispatch( string $template, array $vars, int $user_id, int $level_id = 0 ): void {
		foreach ( $this->emails->admin_recipients( $level_id ) as $to ) {
			$this->emails->send( $template, $to, $vars, $user_id );
		}
	}

	/**
	 * Format a monetary amount with its currency code.
	 *
	 * @param float  $amount   Amount in major units.
	 * @param string $currency ISO currency code.
	 * @return string
	 */
	private function format_amount( float $amount, string $currency ): string {
		return $this->currency->format( $amount, $currency ) . ' ' . strtoupper( $currency );
	}

	/**
	 * Format a stored (GMT) MySQL datetime for display in the site timezone.
	 *
	 * @param string $mysql_gmt MySQL datetime in UTC, or ''.
	 * @return string
	 */
	private function format_date( string $mysql_gmt ): string {
		$ts = '' !== $mysql_gmt ? strtotime( $mysql_gmt . ' UTC' ) : false;
		if ( ! $ts ) {
			$ts = time();
		}
		return wp_date( get_option( 'date_format' ), $ts );
	}

	/**
	 * Build the admin URL for a subscriber's detail page.
	 *
	 * @param int $user_id Subscriber user ID.
	 * @return string
	 */
	private function subscriber_admin_url( int $user_id ): string {
		return admin_url( 'admin.php?page=ppaccess-subscriber-detail&user=' . $user_id );
	}
}
