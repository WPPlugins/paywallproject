<?php
/**
 * Renewal reminder cron.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Subscriptions;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value, WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Custom plugin tables and reporting queries intentionally use wpdb with sanitized values.

use PaywallProjectAccess\Domain\Level;
use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Emails\EmailService;
use PaywallProjectAccess\Migration\SubscriberImporter;
use PaywallProjectAccess\Support\Cron;
use PaywallProjectAccess\Support\Settings;

/**
 * Renewal reminder handler.
 *
 * @package PaywallProjectAccess
 */
final class RenewalReminder {

	/**
	 * Constructor.
	 *
	 * @param EmailService    $emails   Email service.
	 * @param Cron            $cron     Cron service.
	 * @param LevelRepository $levels   Level repository.
	 * @param Settings        $settings Settings.
	 */
	public function __construct(
		private readonly EmailService $emails,
		private readonly Cron $cron,
		private readonly LevelRepository $levels,
		private readonly Settings $settings
	) {}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'ppaccess_cron_renewal_reminders', array( $this, 'run' ) );
		add_action( 'ppaccess_cron_heartbeat', array( $this, 'run' ) );
		add_action( 'ppaccess_cron_heartbeat', array( $this, 'maybe_schedule' ) );
		add_action( 'init', array( $this, 'maybe_schedule' ) );
	}

	/**
	 * Schedule the cron job if not already scheduled.
	 *
	 * @return void
	 */
	public function maybe_schedule(): void {
		if ( ! function_exists( 'as_next_scheduled_action' ) ) {
			if ( ! wp_next_scheduled( 'ppaccess_cron_renewal_reminders' ) ) {
				wp_schedule_event( time() + 60, 'daily', 'ppaccess_cron_renewal_reminders' );
			}
			return;
		}
		if ( false === as_next_scheduled_action( 'ppaccess_cron_renewal_reminders', array(), Cron::GROUP ) ) {
			$this->cron->schedule_recurring( time() + 60, DAY_IN_SECONDS, 'ppaccess_cron_renewal_reminders' );
		}
	}

	/**
	 * Meta storing the expiry timestamp the sent-offsets list is tracked against.
	 * When the subscriber renews, their expiry advances and no longer matches, so
	 * the sent list resets and the reminder cycle starts fresh for the new date —
	 * which also means a renewed subscriber never gets the remaining reminders in
	 * the old cycle.
	 */
	private const META_TRACKED_EXPIRES = '_ppaccess_renewal_reminder_expires';

	/**
	 * Meta storing the list of day-offsets already sent for the tracked expiry.
	 *
	 * @var string
	 */
	private const META_SENT_OFFSETS = '_ppaccess_renewal_reminders_sent';

	/**
	 * Run the renewal reminder check.
	 *
	 * @return void
	 */
	public function run(): void {
		$offsets = $this->reminder_offsets();
		if ( empty( $offsets ) ) {
			return; // Reminders disabled.
		}

		$now        = time();
		$window_end = $now + ( max( $offsets ) * DAY_IN_SECONDS );
		$users      = get_users(
			array(
				'meta_query' => array(
					array(
						'key'   => Subscriber::META_STATUS,
						'value' => Subscriber::STATUS_ACTIVE,
					),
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
			$user_id = (int) ( is_object( $user ) ? $user->ID : $user );
			$wp_user = get_userdata( $user_id );
			if ( ! $wp_user ) {
				continue;
			}

			// Only remind subscribers who must renew manually. Recurring levels
			// auto-renew through Stripe, so a "your subscription is expiring —
			// renew" email is misleading for them (and would fire every billing
			// cycle, since their expiry advances each renewal).
			$level_id = (int) get_user_meta( $user_id, Subscriber::META_LEVEL_ID, true );
			$level    = $level_id > 0 ? $this->levels->find( $level_id ) : null;
			if ( self::renews_by_itself( $level, $user_id ) ) {
				continue;
			}

			$expires = (int) get_user_meta( $user_id, Subscriber::META_EXPIRES, true );
			if ( $expires <= $now ) {
				continue;
			}

			// Days remaining, rounded up so "0.2 days left" still counts as 1.
			$remaining_days = (int) ceil( ( $expires - $now ) / DAY_IN_SECONDS );

			// Pick the tightest configured offset that still contains the current
			// remaining time — the "bracket" the subscriber is in right now. This
			// sends exactly one email per bracket as the clock ticks down, and
			// correctly skips a larger offset when a subscriber enters late (e.g.
			// created 10 days out never gets the "30 days left" email).
			$bracket = null;
			foreach ( $offsets as $offset ) { // Offsets are descending.
				if ( $remaining_days <= $offset ) {
					$bracket = $offset;
				}
			}

			// Reset the sent-offsets tracking whenever the expiry changes — i.e.
			// the subscriber renewed (or an admin edited the date). This is what
			// stops the cycle after a renewal: the new (far-future) expiry has no
			// offsets sent, and none are due until it re-enters a reminder window.
			$tracked = (int) get_user_meta( $user_id, self::META_TRACKED_EXPIRES, true );
			$sent    = array_map( 'intval', (array) get_user_meta( $user_id, self::META_SENT_OFFSETS, true ) );
			if ( $tracked !== $expires ) {
				$sent = array();
				// Migrate from the single-reminder meta this feature replaced: it
				// stored the expiry a reminder was already sent for. If it matches,
				// the subscriber was already reminded for this expiry — count their
				// current bracket as sent so the upgrade doesn't email them again.
				$legacy = (int) get_user_meta( $user_id, '_ppaccess_renewal_reminder_sent', true );
				if ( $legacy === $expires && null !== $bracket ) {
					$sent[] = $bracket;
				}
				delete_user_meta( $user_id, '_ppaccess_renewal_reminder_sent' );
				update_user_meta( $user_id, self::META_TRACKED_EXPIRES, $expires );
				update_user_meta( $user_id, self::META_SENT_OFFSETS, $sent );
			}
			if ( null === $bracket || in_array( $bracket, $sent, true ) ) {
				continue;
			}

			$account_id = (int) $this->settings->get( 'page_for_account', 0 );
			$manage_url = $account_id ? (string) get_permalink( $account_id ) : home_url( '/' );
			// Fall back to the display name (always set) so the greeting never reads
			// "Hi ," when a subscriber has no first name on file.
			$greeting_name = '' !== $wp_user->first_name ? $wp_user->first_name : $wp_user->display_name;

			$this->emails->send(
				'renewal_reminder',
				$wp_user->user_email,
				array(
					'user_email'     => $wp_user->user_email,
					'first_name'     => $greeting_name,
					'expires_date'   => wp_date( get_option( 'date_format' ), $expires ),
					'days_remaining' => $remaining_days,
					'level_name'     => $level ? $level->name : '',
					'manage_url'     => $manage_url,
				),
				$user_id
			);

			$sent[] = $bracket;
			update_user_meta( $user_id, self::META_SENT_OFFSETS, array_values( array_unique( $sent ) ) );
		}
	}

	/**
	 * Whether a reader's plan renews by itself, so a "renew to keep your
	 * access" reminder would be wrong for them.
	 *
	 * A renewing level normally does. The exception is an imported reader whose
	 * old system keeps the billing (the import marked them) and who has no
	 * subscription here yet: their access ends at the imported end date, so
	 * they get the reminder like a one-time plan.
	 *
	 * @param Level|null $level   The reader's level.
	 * @param int        $user_id Reader.
	 */
	public static function renews_by_itself( ?Level $level, int $user_id ): bool {
		if ( null === $level || ! $level->recurring ) {
			return false;
		}
		$must_resubscribe = '' !== (string) get_user_meta( $user_id, SubscriberImporter::META_RESUBSCRIBE, true )
			&& '' === (string) get_user_meta( $user_id, Subscriber::META_SUBSCRIPTION, true );
		return ! $must_resubscribe;
	}

	/**
	 * The configured reminder day-offsets, cleaned and sorted descending.
	 *
	 * @return array<int,int> Unique positive day offsets, largest first.
	 */
	private function reminder_offsets(): array {
		$raw     = (array) $this->settings->get( 'renewal_reminder_days', array( 30, 14, 1 ) );
		$offsets = array_values( array_unique( array_filter( array_map( 'absint', $raw ) ) ) );
		rsort( $offsets );
		return $offsets;
	}
}
