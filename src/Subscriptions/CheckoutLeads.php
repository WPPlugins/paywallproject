<?php
/**
 * Abandoned-checkout reminders for readers who leave before an account exists.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Subscriptions;

use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Emails\EmailService;
use PaywallProjectAccess\Emails\EmailUnsubscribes;
use PaywallProjectAccess\Support\Cron;
use PaywallProjectAccess\Support\RateBucket;
use PaywallProjectAccess\Support\Settings;

/**
 * A lead is an email a signed-out reader typed at checkout: on the stepped
 * layout's Continue, on the other layouts when the email field changes, and
 * at submit. Checkout makes an account only when the reader pays, so a
 * reader who leaves before that is known by the lead alone.
 *
 * Leads get the same reminders as abandoned accounts (AbandonedCheckouts):
 * same templates, timing, coupons, unsubscribe list and footer. The link
 * goes back to the checkout with the email filled in, and signs nobody in.
 *
 * No lead is kept for an address that belongs to staff, a reader with an
 * active plan, or an account that may have paid before, and none while the
 * reader is signed in: the account path covers those. Once the address gets
 * an account record of its own (it submitted payment), its leads go.
 *
 * Before each reminder Stripe is asked what it holds for the address: a
 * payment or live subscription ends the lead, and anything open that could
 * still be paid holds the reminder rather than risk a second charge.
 *
 * @package PaywallProjectAccess\Subscriptions
 */
final class CheckoutLeads {

	/** Action Scheduler hook that sends one lead reminder: args [ lead_id, step ]. */
	public const HOOK_REMIND = 'ppaccess_checkout_lead_remind';

	/** Query arg that carries a lead's prefill token. */
	public const TOKEN_ARG = 'ppaccess_lead';

	/** Option name prefix of the capture rate buckets. */
	public const RATE_PREFIX = 'ppaccess_lead_rl_';

	/** Captures per IP address per hour. */
	public const IP_LIMIT = 30;

	/** Captures per email address per hour. */
	public const EMAIL_LIMIT = 10;

	/** Setting: send only to leads that ticked the reminder checkbox. */
	public const CONSENT_SETTING = 'abandoned_checkout_require_consent';

	/** Checkout field for that checkbox. */
	public const CONSENT_FIELD = 'ppaccess_reminder_consent';

	/**
	 * Constructor.
	 *
	 * @param CheckoutLeadRepository      $leads        Leads.
	 * @param AbandonedCheckouts          $recovery     Reminder settings, sending, Stripe.
	 * @param AbandonedCheckoutRepository $records      Account records.
	 * @param EmailUnsubscribes           $unsubscribes Opt-out list.
	 * @param LevelRepository             $levels       Levels.
	 * @param EmailService                $emails       Email log.
	 * @param Settings                    $settings     Settings.
	 * @param Cron                        $cron         Scheduler.
	 * @param PaymentHistory              $history      Whether an account ever paid.
	 */
	public function __construct(
		private readonly CheckoutLeadRepository $leads,
		private readonly AbandonedCheckouts $recovery,
		private readonly AbandonedCheckoutRepository $records,
		private readonly EmailUnsubscribes $unsubscribes,
		private readonly LevelRepository $levels,
		private readonly EmailService $emails,
		private readonly Settings $settings,
		private readonly Cron $cron,
		private readonly PaymentHistory $history
	) {}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( self::HOOK_REMIND, array( $this, 'remind' ), 10, 2 );
		add_action( 'ppaccess_cron_heartbeat', array( $this, 'sweep' ) );
		add_action( 'ppaccess_checkout_email_captured', array( $this, 'on_account_checkout' ), 20, 1 );
		add_action( 'ppaccess_subscriber_status_changed', array( $this, 'on_status_changed' ), 10, 2 );
		add_action( 'ppaccess_transaction_recorded', array( $this, 'on_transaction_recorded' ), 10, 2 );
		add_action( 'ppaccess_abandoned_checkout_unsubscribed', array( $this->leads, 'delete_for_email_hash' ) );
		add_filter( 'ppaccess_checkout_prefill_email', array( $this, 'prefill_email' ) );
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'register_eraser' ) );
	}

	/**
	 * Whether reminders go only to leads that ticked the checkbox.
	 *
	 * @return bool
	 */
	public function consent_required(): bool {
		return 1 === (int) $this->settings->get( self::CONSENT_SETTING, 0 );
	}

	/**
	 * Keep a lead for an email typed at checkout, if the rules allow. Says
	 * nothing about what it did: the endpoint's reply is the same either way.
	 *
	 * @param string $email      Email as typed.
	 * @param int    $level_id   Level being bought.
	 * @param string $return_url Checkout page.
	 * @param bool   $consent    Whether the reminder checkbox was ticked.
	 * @param string $ip         Client IP address, or ''.
	 * @param string $user_agent Client User-Agent.
	 * @return bool Whether a lead is kept now.
	 */
	public function capture( string $email, int $level_id, string $return_url, bool $consent, string $ip, string $user_agent ): bool {
		if ( ! $this->recovery->enabled() || is_user_logged_in() ) {
			return false;
		}
		$email = self::normalise( $email );
		if ( '' === $email || $level_id <= 0 || ! $this->levels->find( $level_id ) ) {
			return false;
		}
		$email_hash = EmailUnsubscribes::hash( $email );
		if ( $this->consent_required() && ! $consent ) {
			// Nothing is kept without the tick, and an untick takes it back.
			// Withdrawal runs before the capture limits, so it always works.
			$existing = $this->leads->find_by( $email_hash, $level_id );
			if ( $existing ) {
				$this->leads->delete( (int) $existing['id'] );
			}
			return false;
		}
		$ip_hash = '' !== $ip ? hash_hmac( 'sha256', $ip, wp_salt( 'auth' ) ) : '';
		RateBucket::sweep( self::RATE_PREFIX, time() - DAY_IN_SECONDS );
		if ( ( '' !== $ip_hash && ! RateBucket::take( self::RATE_PREFIX . 'ip_' . $ip_hash, self::IP_LIMIT, HOUR_IN_SECONDS ) )
			|| ! RateBucket::take( self::RATE_PREFIX . 'em_' . $email_hash, self::EMAIL_LIMIT, HOUR_IN_SECONDS ) ) {
			return false;
		}
		if ( $this->unsubscribes->has( $email_hash, AbandonedCheckouts::TOPIC ) || ! $this->may_remind( $email ) ) {
			return false;
		}
		$lead = $this->leads->upsert(
			array(
				'email'           => $email,
				'email_hash'      => $email_hash,
				'level_id'        => $level_id,
				'return_url'      => self::same_site_url( $return_url ),
				'consent'         => $consent ? 1 : 0,
				'ip_hash'         => $ip_hash,
				'user_agent_hash' => '' !== $user_agent ? hash_hmac( 'sha256', $user_agent, wp_salt( 'auth' ) ) : '',
			),
			current_time( 'mysql', true )
		);
		if ( ! $lead ) {
			return false;
		}
		$this->schedule_next( $lead );
		return true;
	}

	/**
	 * Schedule a lead's next reminder from its last activity, replacing any
	 * scheduled before.
	 *
	 * @param array<string,mixed> $lead Lead row.
	 * @return void
	 */
	private function schedule_next( array $lead ): void {
		$id = (int) $lead['id'];
		foreach ( array_keys( AbandonedCheckouts::TEMPLATES ) as $step ) {
			$this->cron->unschedule( self::HOOK_REMIND, array( $id, $step ) );
		}
		$next = (int) $lead['reminders_sent'] + 1;
		if ( CheckoutLeadRepository::STATUS_OPEN === (string) $lead['status'] && $next <= $this->recovery->reminder_count() ) {
			$this->cron->schedule_single( self::activity( $lead ) + $this->recovery->delay( $next ), self::HOOK_REMIND, array( $id, $next ) );
		}
	}

	/**
	 * Send reminder $step to a lead, if it is still due and wanted.
	 *
	 * @param int $lead_id Lead ID.
	 * @param int $step    Reminder number.
	 * @return void
	 */
	public function remind( int $lead_id, int $step ): void {
		$lead = $this->leads->find( $lead_id );
		if ( ! $lead || CheckoutLeadRepository::STATUS_OPEN !== (string) $lead['status'] || ! $this->recovery->enabled() ) {
			return;
		}
		if ( $step > $this->recovery->reminder_count() || (int) $lead['reminders_sent'] !== $step - 1 ) {
			return;
		}
		$due = self::activity( $lead ) + $this->recovery->delay( $step );
		if ( $due > time() + MINUTE_IN_SECONDS ) {
			return;
		}
		$email    = (string) $lead['email'];
		$template = AbandonedCheckouts::TEMPLATES[ $step ];
		if ( $this->consent_required() && 1 !== (int) $lead['consent'] ) {
			$this->leads->delete( $lead_id );
			return;
		}
		if ( $this->unsubscribes->has( (string) $lead['email_hash'], AbandonedCheckouts::TOPIC ) || ! $this->may_remind( $email ) ) {
			$this->leads->delete( $lead_id );
			return;
		}
		$user = get_user_by( 'email', $email );
		if ( $user && $this->records->open_for_user( (int) $user->ID ) ) {
			// The account's own record sends its reminders.
			$this->leads->delete( $lead_id );
			return;
		}
		$address = $this->recovery->postal_address();
		$level   = $this->levels->find( (int) $lead['level_id'] );
		if ( '' === $address || ! $level ) {
			$this->leads->finish( $lead_id );
			$this->emails->log_skipped(
				$template,
				$email,
				'' === $address
					? __( 'No postal address is set for abandoned-checkout reminders.', 'paywallproject' )
					: __( 'The plan this checkout was for no longer exists.', 'paywallproject' )
			);
			return;
		}

		$verdict = $this->recovery->stripe_verdict_for_email( $email, $user ? (int) $user->ID : 0, (string) $lead['created_at'] );
		if ( AbandonedCheckouts::CHECKOUT_PAID === $verdict ) {
			$this->leads->delete( $lead_id );
			return;
		}
		if ( AbandonedCheckouts::CHECKOUT_UNSAFE === $verdict ) {
			$this->leads->finish( $lead_id );
			$this->emails->log_skipped( $template, $email, __( 'Stopped: Stripe showed a way to pay for this email that the reminder could not vouch for, so no reminder was sent.', 'paywallproject' ) );
			return;
		}
		if ( AbandonedCheckouts::CHECKOUT_UNKNOWN === $verdict ) {
			if ( time() > $due + AbandonedCheckouts::RETRY_WINDOW ) {
				$this->leads->finish( $lead_id );
				$this->emails->log_skipped( $template, $email, __( 'Could not confirm with Stripe that this email has nothing open or paid.', 'paywallproject' ) );
			}
			return;
		}

		// Counted before it goes, so no reminder is ever sent twice.
		if ( ! $this->leads->claim( $lead_id, $step, current_time( 'mysql', true ) ) ) {
			return;
		}
		$this->recovery->send_lead_reminder(
			$lead,
			$level,
			$step,
			fn( string $url ): string => add_query_arg( self::TOKEN_ARG, $this->token( $lead ), $url )
		);
		$lead['reminders_sent'] = $step;
		if ( $step >= $this->recovery->reminder_count() ) {
			$this->leads->finish( $lead_id );
			return;
		}
		$this->cron->schedule_single(
			max( time() + MINUTE_IN_SECONDS, self::activity( $lead ) + $this->recovery->delay( $step + 1 ) ),
			self::HOOK_REMIND,
			array( $lead_id, $step + 1 )
		);
	}

	/**
	 * Hourly safety net for lead reminders whose scheduled action was lost.
	 *
	 * @return void
	 */
	public function sweep(): void {
		if ( ! $this->recovery->enabled() ) {
			return;
		}
		$cutoff = fn( int $step ): string => gmdate( 'Y-m-d H:i:s', time() - $this->recovery->delay( $step ) - HOUR_IN_SECONDS );
		$rows   = $this->leads->owed( $cutoff( 1 ), 2 === $this->recovery->reminder_count() ? $cutoff( 2 ) : '1970-01-01 00:00:00' );
		foreach ( $rows as $lead ) {
			$this->remind( (int) $lead['id'], (int) $lead['reminders_sent'] + 1 );
		}
	}

	/**
	 * The address checkout just made an account record for has its own
	 * reminders now: drop its leads.
	 *
	 * @param int $user_id Reader.
	 * @return void
	 */
	public function on_account_checkout( int $user_id ): void {
		$this->forget_user( $user_id );
	}

	/**
	 * Drop a reader's leads once they subscribe, by any route.
	 *
	 * @param int    $user_id    Reader.
	 * @param string $new_status New status.
	 * @return void
	 */
	public function on_status_changed( int $user_id, string $new_status ): void {
		if ( in_array( $new_status, array( Subscriber::STATUS_ACTIVE, Subscriber::STATUS_TRIALING ), true ) ) {
			$this->forget_user( $user_id );
		}
	}

	/**
	 * Drop a reader's leads once a payment of theirs succeeds.
	 *
	 * @param int                 $user_id     Reader.
	 * @param array<string,mixed> $transaction Recorded transaction.
	 * @return void
	 */
	public function on_transaction_recorded( int $user_id, array $transaction ): void {
		if ( 'succeeded' === (string) ( $transaction['status'] ?? '' ) ) {
			$this->forget_user( $user_id );
		}
	}

	/**
	 * Delete the leads for an account's address.
	 *
	 * @param int $user_id Reader.
	 * @return void
	 */
	private function forget_user( int $user_id ): void {
		$user = $user_id > 0 ? get_user_by( 'id', $user_id ) : null;
		if ( $user && '' !== (string) $user->user_email ) {
			$this->leads->delete_for_email_hash( EmailUnsubscribes::hash( (string) $user->user_email ) );
		}
	}

	/**
	 * Whether an address may have a lead: not staff, not a reader with an
	 * active plan, and not an account that may have paid before (or whose
	 * history can't be read).
	 *
	 * @param string $email Normalised address.
	 * @return bool
	 */
	private function may_remind( string $email ): bool {
		$user = get_user_by( 'email', $email );
		if ( ! $user ) {
			return true;
		}
		if ( user_can( $user, 'edit_posts' ) || user_can( $user, 'manage_options' ) ) {
			return false;
		}
		$subscriber = Subscriber::for_user( (int) $user->ID );
		if ( $subscriber && $subscriber->is_active() ) {
			return false;
		}
		return false === $this->history->paid_before( (int) $user->ID );
	}

	/**
	 * The signed token a reminder link carries: lead, expiry, signature. It
	 * only fills in the email; it signs nobody in.
	 *
	 * @param array<string,mixed> $lead    Lead row.
	 * @param int|null            $expires Unix expiry; default RESUME_LINK_TTL from now.
	 * @return string
	 */
	public function token( array $lead, ?int $expires = null ): string {
		$expires = $expires ?? time() + AbandonedCheckouts::RESUME_LINK_TTL;
		return (int) $lead['id'] . '.' . $expires . '.' . self::signature( (int) $lead['id'], (string) $lead['email_hash'], $expires );
	}

	/**
	 * The lead a token names, while the token is valid and the lead exists.
	 *
	 * @param string $token Token from the link.
	 * @return array<string,mixed>|null
	 */
	public function lead_for_token( string $token ): ?array {
		if ( 1 !== preg_match( '/^(\d+)\.(\d+)\.([a-f0-9]{64})$/', $token, $parts ) || (int) $parts[2] < time() ) {
			return null;
		}
		$lead = $this->leads->find( (int) $parts[1] );
		if ( ! $lead || ! hash_equals( self::signature( (int) $parts[1], (string) $lead['email_hash'], (int) $parts[2] ), $parts[3] ) ) {
			return null;
		}
		return $lead;
	}

	/**
	 * The email to fill in at checkout, from a reminder link's token.
	 *
	 * @param string $email Email so far.
	 * @return string
	 */
	public function prefill_email( string $email ): string {
		// No nonce: opened from an email. The signature is the authorisation, and it only fills a field.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Signed link.
		$token = isset( $_GET[ self::TOKEN_ARG ] ) ? sanitize_text_field( wp_unslash( (string) $_GET[ self::TOKEN_ARG ] ) ) : '';
		$lead  = '' !== $token ? $this->lead_for_token( $token ) : null;
		return $lead ? (string) $lead['email'] : $email;
	}

	/**
	 * Counts and the newest leads, for the settings tab.
	 *
	 * @return array{counts:array{total:int,open:int,reminded:int},recent:array<int,array<string,mixed>>}
	 */
	public function overview(): array {
		return array(
			'counts' => $this->leads->counts(),
			'recent' => $this->leads->recent( 5 ),
		);
	}

	/**
	 * Register the personal-data exporter.
	 *
	 * @param mixed $exporters Registered exporters (core passes an array).
	 * @return array<string,mixed>
	 */
	public function register_exporter( mixed $exporters ): array {
		$exporters = is_array( $exporters ) ? $exporters : array();

		$exporters['ppaccess-checkout-leads'] = array(
			'exporter_friendly_name' => __( 'Unfinished checkouts (no account)', 'paywallproject' ),
			'callback'               => array( $this, 'export' ),
		);
		return $exporters;
	}

	/**
	 * Export an address's leads.
	 *
	 * @param string $email Address.
	 * @return array{data:array<int,array<string,mixed>>,done:bool}
	 */
	public function export( string $email ): array {
		$data = array();
		foreach ( $this->leads->for_email_hash( EmailUnsubscribes::hash( $email ) ) as $lead ) {
			$level  = $this->levels->find( (int) $lead['level_id'] );
			$data[] = array(
				'group_id'    => 'ppaccess-checkout-leads',
				'group_label' => __( 'Unfinished checkouts', 'paywallproject' ),
				'item_id'     => 'ppaccess-lead-' . (int) $lead['id'],
				'data'        => array(
					array(
						'name'  => __( 'Email', 'paywallproject' ),
						'value' => (string) $lead['email'],
					),
					array(
						'name'  => __( 'Plan', 'paywallproject' ),
						'value' => $level ? $level->name : (string) (int) $lead['level_id'],
					),
					array(
						'name'  => __( 'Checkout page', 'paywallproject' ),
						'value' => (string) $lead['return_url'],
					),
					array(
						'name'  => __( 'Agreed to reminders', 'paywallproject' ),
						'value' => 1 === (int) $lead['consent'] ? __( 'Yes', 'paywallproject' ) : __( 'No', 'paywallproject' ),
					),
					array(
						'name'  => __( 'Reminders sent', 'paywallproject' ),
						'value' => (string) (int) $lead['reminders_sent'],
					),
					array(
						'name'  => __( 'Started', 'paywallproject' ),
						'value' => (string) $lead['created_at'],
					),
					array(
						'name'  => __( 'Last activity', 'paywallproject' ),
						'value' => (string) $lead['updated_at'],
					),
				),
			);
		}
		return array(
			'data' => $data,
			'done' => true,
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

		$erasers['ppaccess-checkout-leads'] = array(
			'eraser_friendly_name' => __( 'Unfinished checkouts (no account)', 'paywallproject' ),
			'callback'             => array( $this, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * Erase an address's leads.
	 *
	 * @param string $email Address.
	 * @return array{items_removed:bool,items_retained:bool,messages:array<int,string>,done:bool}
	 */
	public function erase( string $email ): array {
		return array(
			'items_removed'  => $this->leads->delete_for_email_hash( EmailUnsubscribes::hash( $email ) ) > 0,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
	}

	/**
	 * An address trimmed and lower-cased, or '' when it isn't one.
	 *
	 * @param string $email Address as typed.
	 * @return string
	 */
	public static function normalise( string $email ): string {
		$email = strtolower( trim( sanitize_email( $email ) ) );
		return '' !== $email && is_email( $email ) && strlen( $email ) <= 190 ? $email : '';
	}

	/**
	 * When a lead last showed activity, as Unix time.
	 *
	 * @param array<string,mixed> $lead Lead row.
	 * @return int
	 */
	private static function activity( array $lead ): int {
		return (int) strtotime( (string) $lead['updated_at'] . ' UTC' );
	}

	/**
	 * The URL if it is on this site, else ''.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private static function same_site_url( string $url ): string {
		$url = esc_url_raw( $url );
		$url = '' !== $url ? wp_validate_redirect( $url, '' ) : '';
		if ( '' === $url ) {
			return '';
		}
		return substr( remove_query_arg( array( self::TOKEN_ARG, 'ppaccess_login' ), $url ), 0, 2000 );
	}

	/**
	 * Signature for a lead token.
	 *
	 * @param int    $lead_id    Lead ID.
	 * @param string $email_hash Keyed email hash.
	 * @param int    $expires    Unix expiry.
	 * @return string
	 */
	private static function signature( int $lead_id, string $email_hash, int $expires ): string {
		return hash_hmac( 'sha256', 'lead|' . $lead_id . '|' . $email_hash . '|' . $expires, wp_salt( 'nonce' ) );
	}
}
