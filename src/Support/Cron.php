<?php
/**
 * Cron / Action Scheduler wrapper.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Support;

/**
 * Cron / Action Scheduler wrapper.
 *
 * @package PaywallProjectAccess
 */
final class Cron {

	public const GROUP = 'paywall-project';

	/**
	 * Register cron hooks.
	 */
	public function register(): void {
		add_action(
			'init',
			array( $this, 'maybe_load_action_scheduler' ),
			0
		);
	}

	/**
	 * Maybe load Action Scheduler.
	 */
	public function maybe_load_action_scheduler(): void {
		if ( function_exists( 'as_schedule_single_action' ) ) {
			return;
		}
		$packaged = PPACCESS_PLUGIN_DIR . 'vendor/woocommerce/action-scheduler/action-scheduler.php';
		if ( is_readable( $packaged ) ) {
			require_once $packaged;
		}
	}

	/**
	 * Schedule single action.
	 *
	 * @param int    $timestamp Timestamp.
	 * @param string $hook    Hook name.
	 * @param array  $args    Arguments.
	 */
	public function schedule_single( int $timestamp, string $hook, array $args = array() ): void {
		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( $timestamp, $hook, $args, self::GROUP );
			return;
		}
		wp_schedule_single_event( $timestamp, $hook, $args );
	}

	/**
	 * Schedule recurring action.
	 *
	 * @param int    $timestamp        Timestamp.
	 * @param int    $interval_seconds Interval in seconds.
	 * @param string $hook             Hook name.
	 * @param array  $args             Arguments.
	 */
	public function schedule_recurring( int $timestamp, int $interval_seconds, string $hook, array $args = array() ): void {
		if ( function_exists( 'as_schedule_recurring_action' ) ) {
			as_schedule_recurring_action( $timestamp, $interval_seconds, $hook, $args, self::GROUP );
			return;
		}
		wp_schedule_event( $timestamp, 'hourly', $hook, $args );
	}

	/**
	 * Unschedule action.
	 *
	 * @param string $hook Hook name.
	 * @param array  $args Arguments.
	 */
	public function unschedule( string $hook, array $args = array() ): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( $hook, $args, self::GROUP );
			return;
		}
		$timestamp = wp_next_scheduled( $hook, $args );
		if ( $timestamp ) {
			wp_unschedule_event( $timestamp, $hook, $args );
		}
	}
}
