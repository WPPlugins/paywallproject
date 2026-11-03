<?php
/**
 * DatabasePruner — deletes old rows from log/event tables to prevent bloat.
 *
 * Runs daily and removes rows older than 120 days from:
 *   - ppaccess_meter_events
 *   - ppaccess_paywall_displays
 *   - ppaccess_event_log
 *   - ppaccess_email_log
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Database;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

use PaywallProjectAccess\Support\Cron;

/**
 * DatabasePruner — deletes old rows from log/event tables to prevent bloat.
 *
 * @package PaywallProjectAccess\Database
 */
final class DatabasePruner {

	private const HOOK           = 'ppaccess_cron_db_prune';
	private const RETENTION_DAYS = 120;

	/**
	 * Article views are kept longer than the other logs because they are
	 * evidence, not telemetry. Card networks allow a cardholder up to 120 days
	 * from the transaction to open a dispute, and the merchant then has weeks to
	 * respond — so the 120-day window used for the logs would delete the proof a
	 * publisher needs at exactly the point they are asked for it.
	 *
	 * 180 days covers that with room to spare while keeping this, the
	 * fastest-growing table in the plugin, to a size a shared host can carry.
	 * Sites that want a longer paper trail can raise it through the filter in
	 * run(), at roughly a third more rows per extra 60 days.
	 */
	private const VIEW_RETENTION_DAYS = 180;

	/**
	 * Days an abandoned-checkout record is kept.
	 */
	public const ABANDONED_RETENTION_DAYS = 30;

	/**
	 * Constructor.
	 *
	 * @param Cron $cron Cron wrapper.
	 */
	public function __construct( private readonly Cron $cron ) {}

	/**
	 * Register hooks.
	 */
	public function register(): void {
		add_action( self::HOOK, array( $this, 'run' ) );
		add_action( 'ppaccess_cron_heartbeat', array( $this, 'run' ) );
		add_action( 'ppaccess_cron_heartbeat', array( $this, 'maybe_schedule' ) );
		add_action( 'init', array( $this, 'maybe_schedule' ) );
	}

	/**
	 * Schedule the daily pruning action if not already scheduled.
	 */
	public function maybe_schedule(): void {
		if ( ! function_exists( 'as_next_scheduled_action' ) ) {
			if ( ! wp_next_scheduled( self::HOOK ) ) {
				wp_schedule_event( time() + 300, 'daily', self::HOOK );
			}
			return;
		}
		if ( false === as_next_scheduled_action( self::HOOK, array(), Cron::GROUP ) ) {
			$this->cron->schedule_recurring( time() + 300, DAY_IN_SECONDS, self::HOOK );
		}
	}

	/**
	 * How long subscriber article views are kept, in days.
	 *
	 * Public so the reports can state the window instead of leaving an admin to
	 * guess how far back the evidence goes — and so the number they read is the
	 * one the pruner actually applies, filter included.
	 *
	 * @return int Days.
	 */
	public static function view_retention_days(): int {
		/** This filter is documented in run(). */
		$days = (int) apply_filters( 'ppaccess_reading_history_retention_days', self::VIEW_RETENTION_DAYS );
		return $days > 0 ? $days : self::VIEW_RETENTION_DAYS;
	}

	/**
	 * Delete rows older than the retention window from all log/event tables.
	 */
	public function run(): void {
		global $wpdb;

		$cutoff = gmdate( 'Y-m-d H:i:s', time() - self::RETENTION_DAYS * DAY_IN_SECONDS );
		/**
		 * Filters how long subscriber article views are kept, in days.
		 *
		 * @param int $days Retention window for reading history.
		 */
		$view_cutoff = gmdate( 'Y-m-d H:i:s', time() - self::view_retention_days() * DAY_IN_SECONDS );

		$tables = array(
			$wpdb->prefix . TableRegistry::METER_EVENTS    => array( 'viewed_at', $cutoff ),
			$wpdb->prefix . TableRegistry::READING_HISTORY => array( 'viewed_at', $view_cutoff ),
			$wpdb->prefix . TableRegistry::PAYWALL_DISPLAYS => array( 'created_at', $cutoff ),
			$wpdb->prefix . TableRegistry::EVENT_LOG       => array( 'created_at', $cutoff ),
			$wpdb->prefix . TableRegistry::EMAIL_LOG       => array( 'created_at', $cutoff ),
			// Abandoned checkouts hold a reader's email and plan for reminders
			// only; they go after 30 days. The unsubscribe list is kept.
			$wpdb->prefix . TableRegistry::ABANDONED_CHECKOUTS => array( 'started_at', gmdate( 'Y-m-d H:i:s', time() - self::ABANDONED_RETENTION_DAYS * DAY_IN_SECONDS ) ),
			// Leads (an email typed at checkout, no account) follow the same rule.
			$wpdb->prefix . TableRegistry::CHECKOUT_LEADS  => array( 'created_at', gmdate( 'Y-m-d H:i:s', time() - self::ABANDONED_RETENTION_DAYS * DAY_IN_SECONDS ) ),
		);

		foreach ( $tables as $table => $rule ) {
			[ $column, $table_cutoff ] = $rule;
			$wpdb->query(
				$wpdb->prepare(
					'DELETE FROM %i WHERE %i < %s',
					$table,
					$column,
					$table_cutoff
				)
			);
		}
	}
}
