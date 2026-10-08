<?php
/**
 * IpLogPruner — deletes IP blocker rows older than the meter window.
 *
 * Runs daily via WP-Cron / Action Scheduler. Keeps the ppaccess_ip_blocker
 * table bounded to the active meter period so rows outside the window
 * (which are already invisible to ip_view_count) don't accumulate forever.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Restrictions;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

use PaywallProjectAccess\Support\Cron;
use PaywallProjectAccess\Support\Settings;

/**
 * IpLogPruner — deletes IP blocker rows older than the meter window.
 *
 * Runs daily via WP-Cron / Action Scheduler. Keeps the ppaccess_ip_blocker
 * table bounded to the active meter period so rows outside the window
 * (which are already invisible to ip_view_count) don't accumulate forever.
 *
 * @package PaywallProjectAccess
 */
final class IpLogPruner {

	/**
	 * Constructor.
	 *
	 * @param Cron     $cron Cron.
	 * @param Settings $settings Settings.
	 */
	public function __construct(
		private readonly Cron $cron,
		private readonly Settings $settings
	) {}

	/**
	 * Register.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'ppaccess_cron_ip_log_prune', array( $this, 'run' ) );
		add_action( 'ppaccess_cron_heartbeat', array( $this, 'run' ) );
		add_action( 'ppaccess_cron_heartbeat', array( $this, 'maybe_schedule' ) );
		add_action( 'init', array( $this, 'maybe_schedule' ) );
	}

	/**
	 * Maybe schedule.
	 *
	 * @return void
	 */
	public function maybe_schedule(): void {
		if ( ! function_exists( 'as_next_scheduled_action' ) ) {
			if ( ! wp_next_scheduled( 'ppaccess_cron_ip_log_prune' ) ) {
				wp_schedule_event( time() + 300, 'daily', 'ppaccess_cron_ip_log_prune' );
			}
			return;
		}
		if ( false === as_next_scheduled_action( 'ppaccess_cron_ip_log_prune', array(), Cron::GROUP ) ) {
			$this->cron->schedule_recurring( time() + 300, DAY_IN_SECONDS, 'ppaccess_cron_ip_log_prune' );
		}
	}

	/**
	 * Run pruning.
	 *
	 * @return void
	 */
	public function run(): void {
		global $wpdb;
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - $this->window_seconds() );
		$wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE viewed_at < %s',
				$wpdb->prefix . 'ppaccess_ip_blocker',
				$cutoff
			)
		);
	}

	/**
	 * Get window seconds.
	 *
	 * @return int Window seconds.
	 */
	private function window_seconds(): int {
		$value = max( 1, (int) $this->settings->get( 'meter_period_value', 30 ) );
		$unit  = (string) $this->settings->get( 'meter_period_unit', 'days' );
		$map   = array(
			'hours'  => HOUR_IN_SECONDS,
			'days'   => DAY_IN_SECONDS,
			'weeks'  => WEEK_IN_SECONDS,
			'months' => 30 * DAY_IN_SECONDS,
		);
		return $value * ( $map[ $unit ] ?? DAY_IN_SECONDS );
	}
}
