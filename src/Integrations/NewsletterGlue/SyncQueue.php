<?php
/**
 * Background queue for Newsletter Glue syncs.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Integrations\NewsletterGlue;

use PaywallProjectAccess\Support\Logger;

/**
 * Background queue for Newsletter Glue syncs.
 *
 * Every sync is a round trip to Newsletter Glue's cloud with a 30-second
 * timeout, and subscriber events fire inside checkout and Stripe webhook
 * requests. Doing that inline would make a slow newsletter service slow
 * down payments, so events only schedule a WP-Cron job here.
 *
 * Scheduling is keyed on the user, so several events for one person in the
 * same moment become one job, and the job reads their state when it runs.
 * A failure that might be temporary is retried with backoff; one that will
 * not get better (no list chosen, person not a subscriber) is not.
 */
final class SyncQueue {

	public const HOOK = 'ppaccess_ngesp_sync_user';

	/**
	 * Delay before a freshly queued sync runs, so the burst of meta writes
	 * that make up one subscriber change has finished.
	 *
	 * @var int
	 */
	private const DELAY = 10;

	/**
	 * Seconds to wait before each retry. Its length is the number of retries.
	 *
	 * @var int[]
	 */
	private const BACKOFF = array( 60, 300, 1800, 7200 );

	/**
	 * Constructor.
	 *
	 * @param SubscriberSync $sync   Subscriber sync.
	 * @param Logger         $logger Plugin logger.
	 */
	public function __construct(
		private readonly SubscriberSync $sync,
		private readonly Logger $logger
	) {}

	/**
	 * Register the cron handler.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( self::HOOK, array( $this, 'run' ), 10, 2 );
	}

	/**
	 * Queue a sync for a user, unless one is already waiting.
	 *
	 * @param int $user_id User ID.
	 * @return void
	 */
	public function enqueue( int $user_id ): void {
		if ( $user_id <= 0 ) {
			return;
		}
		$args = array( $user_id, 0 );
		if ( false === wp_next_scheduled( self::HOOK, $args ) ) {
			wp_schedule_single_event( time() + self::DELAY, self::HOOK, $args );
		}
	}

	/**
	 * Run one queued sync.
	 *
	 * @param int $user_id User ID.
	 * @param int $attempt Zero-based attempt number.
	 * @return void
	 */
	public function run( int $user_id, int $attempt = 0 ): void {
		$result = $this->sync->sync( $user_id );
		if ( SubscriberSync::FAILED !== $result['outcome'] ) {
			$this->logger->debug( 'newsletter_glue_sync', $result, $user_id );
			return;
		}

		$this->retry_or_give_up( $user_id, $attempt, $result['retry'], $result['message'] );
	}

	/**
	 * Schedule a retry for a failed sync, or log that it has been given up.
	 *
	 * Public so the backfill can hand its failures to the same retry path.
	 *
	 * @param int    $user_id User ID.
	 * @param int    $attempt Attempt that just failed.
	 * @param bool   $retry   Whether the failure might be temporary.
	 * @param string $message Failure message.
	 * @return void
	 */
	public function retry_or_give_up( int $user_id, int $attempt, bool $retry, string $message ): void {
		if ( $retry && isset( self::BACKOFF[ $attempt ] ) ) {
			wp_schedule_single_event( time() + self::BACKOFF[ $attempt ], self::HOOK, array( $user_id, $attempt + 1 ) );
			$this->logger->warning(
				'newsletter_glue_sync_retry',
				array(
					'attempt' => $attempt + 1,
					'message' => $message,
				),
				$user_id
			);
			return;
		}

		$this->logger->error(
			'newsletter_glue_sync_failed',
			array(
				'attempts' => $attempt + 1,
				'message'  => $message,
			),
			$user_id
		);
	}
}
