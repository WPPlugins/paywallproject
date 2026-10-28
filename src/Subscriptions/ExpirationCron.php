<?php
/**
 * Expiration cron — transitions non-Stripe subscribers to expired status
 * when their expiration date has passed.
 *
 * Only targets accounts without Stripe customer_id AND/OR subscription_id
 * (manual imports, check payments, complimentary access).
 *
 * Stripe-connected accounts are handled via webhooks.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Subscriptions;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value, WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Custom plugin tables and reporting queries intentionally use wpdb with sanitized values.

use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Support\Cron;

/**
 * Expiration cron handler.
 *
 * @package PaywallProjectAccess
 */
final class ExpirationCron {

	/**
	 * Constructor.
	 *
	 * @param Cron            $cron   Cron service.
	 * @param LevelRepository $levels Level repository.
	 */
	public function __construct( private readonly Cron $cron, private readonly LevelRepository $levels ) {}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'ppaccess_cron_expiration_check', array( $this, 'run' ) );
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
			if ( ! wp_next_scheduled( 'ppaccess_cron_expiration_check' ) ) {
				wp_schedule_event( time() + 120, 'daily', 'ppaccess_cron_expiration_check' );
			}
			return;
		}
		if ( false === as_next_scheduled_action( 'ppaccess_cron_expiration_check', array(), Cron::GROUP ) ) {
			$this->cron->schedule_recurring( time() + 120, DAY_IN_SECONDS, 'ppaccess_cron_expiration_check' );
		}
	}

	/**
	 * Run the expiration check.
	 * Transitions active/pending_cancel non-recurring subscribers to expired
	 * when their expiration date has passed.
	 *
	 * Does NOT touch:
	 * - Subscribers on a recurring level who have a live Stripe subscription id —
	 *   Stripe webhooks own their lifecycle. Recurring-level subscribers with no
	 *   Stripe subscription (manual/import/comp) ARE expired here, since no
	 *   webhook will ever fire for them.
	 * - Canceled accounts (preserved even with future expiry for access honor).
	 *
	 * A subscriber who previously had a recurring plan (and therefore still has a
	 * Stripe customer_id or subscription_id) but has since switched to a
	 * non-recurring level is correctly handled: their current level's recurring
	 * flag is the authoritative signal, not the presence of legacy Stripe IDs.
	 */
	public function run(): void {
		$now = time();

		$users = get_users(
			array(
				'meta_query' => array(
					'relation' => 'AND',
					array(
						'key'     => Subscriber::META_STATUS,
						'value'   => array( Subscriber::STATUS_ACTIVE, Subscriber::STATUS_PENDING_CANCEL ),
						'compare' => 'IN',
					),
					// Must have a real, positive expiry in the past. An empty
					// _ppaccess_expires (common on migrated "never expire"
					// accounts) casts to 0 in SQL, so without this lower bound
					// 0 < now would wrongly sweep never-expire accounts into the
					// batch. 0 / empty / missing means "never expires".
					array(
						'key'     => Subscriber::META_EXPIRES,
						'value'   => 0,
						'compare' => '>',
						'type'    => 'NUMERIC',
					),
					array(
						'key'     => Subscriber::META_EXPIRES,
						'value'   => $now,
						'compare' => '<',
						'type'    => 'NUMERIC',
					),
				),
				'fields'     => array( 'ID' ),
				'number'     => -1,
			)
		);

		foreach ( $users as $user ) {
			$subscriber = Subscriber::for_user( (int) ( is_object( $user ) ? $user->ID : $user ) );
			if ( ! $subscriber ) {
				continue;
			}

			// Defense in depth against the SQL empty-string-casts-to-0 trap:
			// 0 / empty expiry means "never expires" (see Subscriber::is_active),
			// so never transition those accounts to expired.
			if ( $subscriber->expires_at() <= 0 ) {
				continue;
			}

			// Recurring subscriptions backed by a live Stripe subscription are
			// owned by Stripe (webhooks) — never expire those via cron. But a
			// subscriber on a recurring level with NO Stripe subscription id
			// (manual import, check payment, complimentary) has no webhook to
			// expire them, so the cron must handle it once their expiry passes.
			$level = $this->levels->find( $subscriber->level_id() );
			if ( $level && $level->recurring && '' !== $subscriber->subscription_id() ) {
				continue;
			}

			$subscriber->set_status( Subscriber::STATUS_EXPIRED, 'expiration_cron' );
		}
	}
}
