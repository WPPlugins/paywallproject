<?php
/**
 * Sync every existing subscriber to Mailchimp.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Integrations\Mailchimp;

use PaywallProjectAccess\Domain\GroupAccount;
use PaywallProjectAccess\Domain\Subscriber;

/**
 * Sync every existing subscriber to Mailchimp.
 *
 * The live sync only reacts to changes, so people who subscribed before the
 * integration was switched on would never arrive without this. It walks
 * everyone with a subscription or a group seat in small WP-Cron batches —
 * each person is a Mailchimp round trip, so doing them all in the
 * admin's request would time out on any real site.
 *
 * Progress is kept in an option so the Tools page can show it, and failures
 * go to the live queue's retry path rather than stopping the run.
 */
final class MailchimpBackfill {

	public const HOOK   = 'ppaccess_mailchimp_backfill';
	public const OPTION = 'ppaccess_mailchimp_backfill';

	/**
	 * People synced per cron run. Each is two to four Mailchimp requests,
	 * usually well under a second each, so this keeps a run inside PHP's
	 * time limit even when Mailchimp is slow.
	 *
	 * @var int
	 */
	private const BATCH = 10;

	/**
	 * Constructor.
	 *
	 * @param MailchimpSync  $sync  Subscriber sync.
	 * @param MailchimpQueue $queue Sync queue, for retries.
	 */
	public function __construct(
		private readonly MailchimpSync $sync,
		private readonly MailchimpQueue $queue
	) {}

	/**
	 * Register the cron handler.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( self::HOOK, array( $this, 'run_batch' ) );
	}

	/**
	 * Start a backfill. A run already in progress is left to finish.
	 *
	 * @return bool Whether a new run was started.
	 */
	public function start(): bool {
		if ( 'running' === ( $this->state()['status'] ?? '' ) ) {
			return false;
		}
		update_option(
			self::OPTION,
			array(
				'status'     => 'running',
				'total'      => count( $this->user_ids( -1, 0 ) ),
				'processed'  => 0,
				'added'      => 0,
				'updated'    => 0,
				'skipped'    => 0,
				'failed'     => 0,
				'started_at' => time(),
			),
			false
		);
		wp_schedule_single_event( time(), self::HOOK );
		return true;
	}

	/**
	 * Sync the next batch, then schedule the one after.
	 *
	 * @return void
	 */
	public function run_batch(): void {
		$state = $this->state();
		if ( 'running' !== ( $state['status'] ?? '' ) ) {
			return;
		}

		$ids = $this->user_ids( self::BATCH, (int) $state['processed'] );
		foreach ( $ids as $user_id ) {
			$result = $this->sync->sync( (int) $user_id );
			$key    = $result['outcome'];
			if ( isset( $state[ $key ] ) ) {
				++$state[ $key ];
			}
			if ( MailchimpSync::FAILED === $key ) {
				$this->queue->retry_or_give_up( (int) $user_id, 0, $result['retry'], $result['message'] );
			}
			++$state['processed'];
		}

		if ( count( $ids ) < self::BATCH ) {
			$state['status']      = 'done';
			$state['finished_at'] = time();
		} else {
			wp_schedule_single_event( time() + 5, self::HOOK );
		}
		update_option( self::OPTION, $state, false );
	}

	/**
	 * Current progress, or an empty array if no run has happened.
	 *
	 * @return array<string,int|string>
	 */
	public function state(): array {
		$state = get_option( self::OPTION, array() );
		return is_array( $state ) ? $state : array();
	}

	/**
	 * IDs of everyone with a subscription status or a group seat, oldest first
	 * so paging by offset stays stable while new people subscribe.
	 *
	 * @param int $number Page size, or -1 for all.
	 * @param int $offset Offset.
	 * @return int[]
	 */
	private function user_ids( int $number, int $offset ): array {
		$ids = get_users(
			array(
				'fields'     => 'ID',
				'number'     => $number,
				'offset'     => $offset,
				'orderby'    => 'ID',
				'order'      => 'ASC',
				'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- One admin-triggered backfill, paged.
					'relation' => 'OR',
					array(
						'key'     => Subscriber::META_STATUS,
						'compare' => 'EXISTS',
					),
					array(
						'key'     => GroupAccount::USER_META_ROLE,
						'compare' => 'EXISTS',
					),
				),
			)
		);
		return array_map( 'intval', (array) $ids );
	}
}
