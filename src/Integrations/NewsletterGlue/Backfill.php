<?php
/**
 * Sync every existing subscriber to Newsletter Glue.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Integrations\NewsletterGlue;

use PaywallProjectAccess\Domain\GroupAccount;
use PaywallProjectAccess\Domain\Subscriber;

/**
 * Sync every existing subscriber to Newsletter Glue.
 *
 * The live sync only reacts to changes, so people who subscribed before the
 * integration was switched on would never arrive without this. It walks
 * everyone with a subscription or a group seat in batches that each run for
 * up to TIME_LIMIT seconds: with Newsletter Glue on this site a person takes
 * about a millisecond, so a batch covers thousands; through its API each
 * person is a round trip, so a batch covers as many as fit.
 *
 * Batches run back to back: from WP-Cron (the next one is due at once), and,
 * while the Tools page is open, from the page itself (run_step(), through
 * admin-ajax), so a site with little traffic doesn't wait on visitors to
 * trigger WP-Cron. A lock keeps two batches from running at the same time.
 *
 * Progress is kept in an option so the Tools page can show it, and failures
 * go to the live queue's retry path rather than stopping the run.
 */
final class Backfill {

	public const HOOK   = 'ppaccess_ngesp_backfill';
	public const OPTION = 'ppaccess_ngesp_backfill';

	/**
	 * Option that marks a batch as running (its start time).
	 */
	public const LOCK = 'ppaccess_ngesp_backfill_lock';

	/**
	 * Seconds a batch keeps going. Through Newsletter Glue's API one person
	 * can take up to two 30-second requests, so with PHP's usual 30-second
	 * limit the batch is checked person by person and stops in time.
	 *
	 * @var int
	 */
	private const TIME_LIMIT = 20;

	/**
	 * People fetched at a time within a batch.
	 *
	 * @var int
	 */
	private const PAGE = 200;

	/**
	 * A lock older than this belongs to a batch that died: take it over.
	 *
	 * @var int
	 */
	private const LOCK_STALE = 120;

	/**
	 * Constructor.
	 *
	 * @param SubscriberSync $sync  Subscriber sync.
	 * @param SyncQueue      $queue Sync queue, for retries.
	 * @param \Closure|null  $clock Seconds now, for tests. Null uses microtime().
	 */
	public function __construct(
		private readonly SubscriberSync $sync,
		private readonly SyncQueue $queue,
		private readonly ?\Closure $clock = null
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
	 * WP-Cron: sync the next batch, then schedule the one after.
	 *
	 * @return void
	 */
	public function run_batch(): void {
		$this->run_step();
	}

	/**
	 * Sync people for up to TIME_LIMIT seconds, then, if there are more,
	 * schedule the next batch. Does nothing while another batch is running.
	 *
	 * @return array<string,int|string> Progress after the batch.
	 */
	public function run_step(): array {
		$state = $this->state();
		if ( 'running' !== ( $state['status'] ?? '' ) ) {
			return $state;
		}
		$lock = $this->claim_lock();
		if ( null === $lock ) {
			return $state;
		}
		// The batch before this one may have moved on since this request read the state.
		wp_cache_delete( self::OPTION, 'options' );
		$state = $this->state();
		if ( 'running' !== ( $state['status'] ?? '' ) ) {
			$this->release_lock( $lock );
			return $state;
		}

		$started = $this->now();
		$done    = false;

		try {
			while ( ! $done && $this->now() - $started < self::TIME_LIMIT ) {
				$ids  = $this->user_ids( self::PAGE, (int) $state['processed'] );
				$done = count( $ids ) < self::PAGE;

				foreach ( $ids as $user_id ) {
					$result = $this->sync->sync( (int) $user_id );
					$key    = $result['outcome'];
					if ( isset( $state[ $key ] ) ) {
						++$state[ $key ];
					}
					if ( SubscriberSync::FAILED === $key ) {
						$this->queue->retry_or_give_up( (int) $user_id, 0, $result['retry'], $result['message'] );
					}
					++$state['processed'];

					// Out of time mid-page: the rest of it is the next batch's.
					if ( $this->now() - $started >= self::TIME_LIMIT ) {
						$done = false;
						break 2;
					}
				}

				// Saved as it goes, so the Tools page shows progress during a long batch.
				update_option( self::OPTION, $state, false );
			}
		} finally {
			if ( $done ) {
				$state['status']      = 'done';
				$state['finished_at'] = time();
			} else {
				wp_schedule_single_event( time(), self::HOOK );
			}
			update_option( self::OPTION, $state, false );
			$this->release_lock( $lock );
		}

		return $state;
	}

	/**
	 * Take the batch lock: one INSERT IGNORE on the options table, so exactly
	 * one request wins (add_option() reads then writes and can't promise
	 * that). A lock older than LOCK_STALE belongs to a batch that died and is
	 * taken over.
	 *
	 * @return string|null The lock value this request owns, or null when another batch holds it.
	 */
	private function claim_lock(): ?string {
		$value = time() . ':' . wp_generate_uuid4();
		if ( $this->insert_lock( $value ) ) {
			return $value;
		}
		$held = $this->stored_lock();
		if ( '' !== $held && (int) strtok( $held, ':' ) > time() - self::LOCK_STALE ) {
			return null;
		}
		$this->release_lock( $held );
		return $this->insert_lock( $value ) ? $value : null;
	}

	/**
	 * @param string $value Lock value.
	 * @return bool Whether this call created the row.
	 */
	private function insert_lock( string $value ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The row is the lock.
		$rows = $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)', $wpdb->options, self::LOCK, $value, 'off' ) );
		return 1 === (int) $rows;
	}

	/**
	 * The lock's value straight from the table ('' when nobody holds it).
	 *
	 * @return string
	 */
	private function stored_lock(): string {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The cache can hold a stale value.
		return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, self::LOCK ) );
	}

	/**
	 * Delete the lock only when it still holds this value.
	 *
	 * @param string $value Lock value.
	 * @return void
	 */
	private function release_lock( string $value ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Matching on the value keeps one request from deleting another's lock.
		$wpdb->delete(
			$wpdb->options,
			array(
				'option_name'  => self::LOCK,
				'option_value' => $value,
			)
		);
	}

	/**
	 * Seconds now.
	 *
	 * @return float
	 */
	private function now(): float {
		return null !== $this->clock ? (float) ( $this->clock )() : microtime( true );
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
