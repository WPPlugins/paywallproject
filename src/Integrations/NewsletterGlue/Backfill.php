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
	 * People every batch finishes before it may stop for time, so a site where
	 * each person is slow still moves at least this far per batch (the old
	 * fixed batch size), however long they take.
	 *
	 * @var int
	 */
	private const MIN_PEOPLE = 20;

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
	 * @param \Closure|null  $ids   People after an ID, for tests: fn( int $after, int $limit ): int[]
	 *                              ($limit -1 for all). Null queries the database.
	 */
	public function __construct(
		private readonly SubscriberSync $sync,
		private readonly SyncQueue $queue,
		private readonly ?\Closure $clock = null,
		private readonly ?\Closure $ids = null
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
				'total'      => $this->count_people(),
				'processed'  => 0,
				'last_id'    => 0,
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
		$count   = 0;
		$after   = $this->resume_point( $state );

		try {
			while ( ! $done && ! $this->out_of_time( $started, $count ) ) {
				$ids  = $this->user_ids_after( $after, self::PAGE );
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
					++$count;
					$after            = (int) $user_id;
					$state['last_id'] = $after;

					// Out of time mid-page: the rest of it is the next batch's.
					if ( $this->out_of_time( $started, $count ) ) {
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
	 * Whether a batch that started at $started and has synced $count people should stop.
	 *
	 * @param float $started Batch start.
	 * @param int   $count   People synced in this batch.
	 * @return bool
	 */
	private function out_of_time( float $started, int $count ): bool {
		return $count >= self::MIN_PEOPLE && $this->now() - $started >= self::TIME_LIMIT;
	}

	/**
	 * The ID the next batch starts after. A run started before runs kept
	 * last_id only counted people, so find who the count reached.
	 *
	 * @param array<string,int|string> $state Progress.
	 * @return int
	 */
	private function resume_point( array $state ): int {
		if ( isset( $state['last_id'] ) ) {
			return (int) $state['last_id'];
		}
		$processed = (int) ( $state['processed'] ?? 0 );
		if ( $processed <= 0 ) {
			return 0;
		}
		$ids = $this->user_ids_after( 0, $processed );
		return array() === $ids ? 0 : (int) end( $ids );
	}

	/**
	 * How many people the run covers.
	 *
	 * @return int
	 */
	private function count_people(): int {
		if ( null !== $this->ids ) {
			return count( ( $this->ids )( 0, -1 ) );
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One count when an admin starts the sync.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(DISTINCT m.user_id) FROM %i m INNER JOIN %i u ON u.ID = m.user_id WHERE m.meta_key IN (%s, %s)', $wpdb->usermeta, $wpdb->users, Subscriber::META_STATUS, GroupAccount::USER_META_ROLE ) );
	}

	/**
	 * IDs of everyone with a subscription status or a group seat after $after,
	 * lowest first. Paged by ID rather than offset, straight from the meta_key
	 * index: get_users() with an OR meta query and an offset counted every
	 * matching user on each page, which on a big site took seconds a page and
	 * slowed the whole site.
	 *
	 * @param int $after Last ID already done.
	 * @param int $limit How many.
	 * @return int[]
	 */
	private function user_ids_after( int $after, int $limit ): array {
		if ( null !== $this->ids ) {
			return array_map( 'intval', ( $this->ids )( $after, $limit ) );
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One admin-triggered backfill, paged by ID.
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT m.user_id FROM %i m INNER JOIN %i u ON u.ID = m.user_id WHERE m.meta_key IN (%s, %s) AND m.user_id > %d ORDER BY m.user_id ASC LIMIT %d', $wpdb->usermeta, $wpdb->users, Subscriber::META_STATUS, GroupAccount::USER_META_ROLE, $after, $limit ) );
		return array_map( 'intval', (array) $ids );
	}
}
