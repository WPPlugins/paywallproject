<?php
/**
 * Email readers on a renewing plan before Stripe charges the renewal.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Subscriptions;

// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value, WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- One reader query per run, limited to a renewal window, as RenewalReminder does.

use PaywallProjectAccess\Domain\Level;
use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Emails\EmailService;
use PaywallProjectAccess\Gateways\Stripe\StripeGateway;
use PaywallProjectAccess\Support\CurrencyFormatter;
use PaywallProjectAccess\Support\Settings;

/**
 * Sends the "Upcoming renewal notice" email a set number of days before a
 * renewing plan is charged, for the levels ticked on that email's settings.
 *
 * The renewal reminder ({@see RenewalReminder}) skips renewing plans on
 * purpose: its "renew to keep your access" wording is wrong for them. This
 * notice is the renewing-plan counterpart. It says when the card will be
 * charged and for how much, and no level gets it until it's ticked, because Stripe can
 * send its own upcoming-renewal emails and a reader should not get both.
 *
 * The amount comes from Stripe's preview of the subscription's next invoice,
 * so coupons, add-ons and tax are already in it. When Stripe can't preview
 * the invoice, nothing is sent and the next run tries again.
 *
 * @package PaywallProjectAccess
 */
final class RenewalNotice {

	public const TEMPLATE = 'renewal_notice';

	/** Days before the renewal, used until a publisher saves their own or leaves it blank. */
	public const DEFAULT_DAYS = array( 7 );

	/** The renewal date the sent-offsets list belongs to. */
	private const META_TRACKED_EXPIRES = '_ppaccess_renewal_notice_expires';

	/** Day-offsets already sent for that renewal date. */
	private const META_SENT_OFFSETS = '_ppaccess_renewal_notices_sent';

	/** Billing period length in days, to drop offsets as long as the period. */
	private const PERIOD_DAYS = array(
		'day'   => 1,
		'week'  => 7,
		'month' => 28,
		'year'  => 365,
	);

	/**
	 * Constructor.
	 *
	 * @param EmailService    $emails   Email service.
	 * @param LevelRepository $levels   Level repository.
	 * @param Settings        $settings Settings.
	 * @param StripeGateway   $stripe   Stripe gateway, for the invoice preview.
	 */
	public function __construct(
		private readonly EmailService $emails,
		private readonly LevelRepository $levels,
		private readonly Settings $settings,
		private readonly StripeGateway $stripe
	) {}

	/**
	 * Register hooks. Runs on the renewal-reminder schedule, which
	 * {@see RenewalReminder::maybe_schedule()} keeps in place.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'ppaccess_cron_renewal_reminders', array( $this, 'run' ) );
		add_action( 'ppaccess_cron_heartbeat', array( $this, 'run' ) );
	}

	/**
	 * Whether a level renews by itself, so it can be picked for the notice.
	 * Add-on levels are left out: a reader's own level is never one.
	 *
	 * @param Level $level Level.
	 */
	public static function level_can_renew( Level $level ): bool {
		return $level->recurring && ! $level->addon;
	}

	/**
	 * Clean a list of day-offsets: unique, positive, largest first.
	 *
	 * @param array<int|string,mixed> $days Raw days.
	 * @return array<int,int>
	 */
	public static function clean_days( array $days ): array {
		$days = array_values( array_unique( array_filter( array_map( 'absint', $days ) ) ) );
		rsort( $days );
		return $days;
	}

	/**
	 * The template's day-offsets, largest first. Blank means the default.
	 *
	 * @param array<string,mixed> $template Stored template.
	 * @return array<int,int>
	 */
	public static function days( array $template ): array {
		$days = self::clean_days( (array) ( $template['days'] ?? array() ) );
		return array() === $days ? self::DEFAULT_DAYS : $days;
	}

	/**
	 * Send the notices that are due.
	 *
	 * @return void
	 */
	public function run(): void {
		$template = $this->emails->template( self::TEMPLATE );
		if ( ! ( $template['enabled'] ?? true ) ) {
			return;
		}
		$ticked = array_filter( array_map( 'intval', (array) ( $template['levels'] ?? array() ) ) );
		$levels = array();
		foreach ( $this->levels->all() as $level ) {
			if ( in_array( $level->id, $ticked, true ) && self::level_can_renew( $level ) ) {
				$levels[ $level->id ] = $level;
			}
		}
		if ( empty( $levels ) ) {
			return; // No level ticked, so no reader query and no Stripe calls.
		}
		$offsets = self::days( $template );

		$now        = time();
		$window_end = $now + ( max( $offsets ) * DAY_IN_SECONDS );
		foreach ( array( Subscriber::STATUS_ACTIVE, Subscriber::STATUS_TRIALING ) as $status ) {
			$users = get_users(
				array(
					'meta_key'   => Subscriber::META_STATUS,
					'meta_value' => $status,
					'meta_query' => array(
						array(
							'key'     => Subscriber::META_EXPIRES,
							'value'   => array( $now, $window_end ),
							'compare' => 'BETWEEN',
							'type'    => 'NUMERIC',
						),
					),
					'fields'     => 'ID',
					'number'     => -1,
				)
			);
			foreach ( $users as $user ) {
				$this->maybe_send( (int) ( is_object( $user ) ? $user->ID : $user ), $levels, $offsets, $now );
			}
		}
	}

	/**
	 * Send one reader's notice when it's due.
	 *
	 * @param int              $user_id Reader.
	 * @param array<int,Level> $levels  Levels with the notice on, by ID.
	 * @param array<int,int>   $offsets Day-offsets, largest first.
	 * @param int              $now     Current time.
	 * @return void
	 */
	private function maybe_send( int $user_id, array $levels, array $offsets, int $now ): void {
		$wp_user = get_userdata( $user_id );
		if ( ! $wp_user || '' === (string) $wp_user->user_email ) {
			return;
		}
		$level = $levels[ (int) get_user_meta( $user_id, Subscriber::META_LEVEL_ID, true ) ] ?? null;
		if ( null === $level || ! RenewalReminder::renews_by_itself( $level, $user_id ) ) {
			return;
		}
		// Only a Stripe subscription renews by charging a card we can preview.
		// WooCommerce, gifts and admin-granted access do not.
		$subscription_id = (string) get_user_meta( $user_id, Subscriber::META_SUBSCRIPTION, true );
		$gateway         = strtolower( (string) get_user_meta( $user_id, Subscriber::META_PAYMENT_GATEWAY, true ) );
		if ( ! str_starts_with( $subscription_id, 'sub_' ) || ! in_array( $gateway, array( '', 'stripe' ), true ) ) {
			return;
		}
		$expires = (int) get_user_meta( $user_id, Subscriber::META_EXPIRES, true );
		if ( $expires <= $now ) {
			return;
		}

		// Days left, rounded up so 0.2 days still counts as 1. The bracket is the
		// tightest offset that still holds the time left: one email per bracket.
		$remaining_days = (int) ceil( ( $expires - $now ) / DAY_IN_SECONDS );
		$bracket        = null;
		foreach ( self::offsets_for_level( $offsets, $level ) as $offset ) {
			if ( $remaining_days <= $offset ) {
				$bracket = $offset;
			}
		}

		// A new renewal date (the plan renewed, or an admin moved it) starts a
		// fresh list of sent offsets.
		$tracked = (int) get_user_meta( $user_id, self::META_TRACKED_EXPIRES, true );
		$sent    = array_map( 'intval', (array) get_user_meta( $user_id, self::META_SENT_OFFSETS, true ) );
		if ( $tracked !== $expires ) {
			$sent = array();
			update_user_meta( $user_id, self::META_TRACKED_EXPIRES, $expires );
			update_user_meta( $user_id, self::META_SENT_OFFSETS, $sent );
		}
		if ( null === $bracket || in_array( $bracket, $sent, true ) ) {
			return;
		}

		$invoice = $this->stripe->request_idempotent( 'POST', 'invoices/create_preview', array( 'subscription' => $subscription_id ) );
		if ( ! empty( $invoice['error'] ) || ! isset( $invoice['amount_due'] ) ) {
			return; // Stripe couldn't say what it will charge. Try again next run.
		}
		$sent[] = $bracket;
		update_user_meta( $user_id, self::META_SENT_OFFSETS, array_values( array_unique( $sent ) ) );
		if ( (int) $invoice['amount_due'] <= 0 ) {
			return; // Nothing will be charged, so there is nothing to warn about.
		}

		$account_id = (int) $this->settings->get( 'page_for_account', 0 );
		$currency   = strtoupper( (string) ( $invoice['currency'] ?? $level->currency ) );
		$this->emails->send(
			self::TEMPLATE,
			(string) $wp_user->user_email,
			array(
				'first_name'     => '' !== (string) $wp_user->first_name ? (string) $wp_user->first_name : (string) $wp_user->display_name,
				'level_name'     => $level->name,
				'renewal_date'   => wp_date( (string) get_option( 'date_format' ), $expires ),
				'expires_date'   => wp_date( (string) get_option( 'date_format' ), $expires ),
				'renewal_amount' => ( new CurrencyFormatter( $this->settings ) )->format( (int) $invoice['amount_due'] / 100, $currency ),
				'days_remaining' => (string) $remaining_days,
				'manage_url'     => $account_id > 0 ? (string) get_permalink( $account_id ) : home_url( '/' ),
			),
			$user_id,
			$level->id
		);
	}

	/**
	 * Drop offsets as long as the level's billing period. On a monthly plan a
	 * "30 days before" notice would go out the day after each payment.
	 *
	 * @param array<int,int> $offsets Day-offsets, largest first.
	 * @param Level          $level   Level.
	 * @return array<int,int>
	 */
	public static function offsets_for_level( array $offsets, Level $level ): array {
		$period = ( self::PERIOD_DAYS[ $level->interval ] ?? 28 ) * max( 1, $level->interval_count );
		return array_values( array_filter( $offsets, static fn( int $days ): bool => $days < $period ) );
	}
}
