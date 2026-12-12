<?php
/**
 * Sync every existing subscriber, and their past payments, to a CRM.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Integrations\Crm;

use PaywallProjectAccess\Domain\GroupAccount;
use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Subscriptions\TransactionRepository;

/**
 * Sync every existing subscriber, and their past payments, to a CRM.
 *
 * The live sync only reacts to changes, so people who subscribed before the
 * integration was switched on would never arrive without this. It walks
 * everyone with a subscription or a group seat in small WP-Cron batches,
 * because each person is a few CRM round trips. Payments are only ever sent
 * once, so running it again adds nothing twice.
 *
 * Progress is kept in an option so the Tools page can show it, and failures
 * go to the live queue's retry path rather than stopping the run.
 */
final class CrmBackfill {

	/**
	 * People synced per cron run. Each is a contact plus their past payments,
	 * so this stays small enough to finish inside PHP's time limit.
	 *
	 * @var int
	 */
	private const BATCH = 5;

	/**
	 * Most past payments sent per person.
	 *
	 * @var int
	 */
	private const PAYMENTS_PER_PERSON = 200;

	/**
	 * Constructor.
	 *
	 * @param CrmSync               $sync         CRM sync.
	 * @param CrmQueue              $queue        Sync queue, for retries.
	 * @param TransactionRepository $transactions Transactions, for past payments.
	 */
	public function __construct(
		private readonly CrmSync $sync,
		private readonly CrmQueue $queue,
		private readonly TransactionRepository $transactions
	) {}

	/**
	 * The cron hook, which is also the progress option's name.
	 *
	 * @return string
	 */
	public function hook(): string {
		return 'ppaccess_' . $this->sync->id() . '_backfill';
	}

	/**
	 * Register the cron handler.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( $this->hook(), array( $this, 'run_batch' ) );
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
			$this->hook(),
			array(
				'status'     => 'running',
				'total'      => count( $this->user_ids( -1, 0 ) ),
				'processed'  => 0,
				'added'      => 0,
				'updated'    => 0,
				'skipped'    => 0,
				'failed'     => 0,
				'payments'   => 0,
				'started_at' => time(),
			),
			false
		);
		wp_schedule_single_event( time(), $this->hook() );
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
			$result = $this->sync->sync_contact( $user_id );
			$key    = $result['outcome'];
			if ( isset( $state[ $key ] ) ) {
				++$state[ $key ];
			}
			if ( CrmResult::FAILED === $key ) {
				$this->queue->retry_or_give_up( CrmQueue::CONTACT, $user_id, 0, $result['retry'], $result['message'], $user_id );
			} elseif ( CrmResult::SKIPPED !== $key && $this->sync->syncs_payments() ) {
				$state['payments'] = (int) ( $state['payments'] ?? 0 ) + $this->send_payments( $user_id );
			}
			++$state['processed'];
		}

		if ( count( $ids ) < self::BATCH ) {
			$state['status']      = 'done';
			$state['finished_at'] = time();
		} else {
			wp_schedule_single_event( time() + 5, $this->hook() );
		}
		update_option( $this->hook(), $state, false );
	}

	/**
	 * Current progress, or an empty array if no run has happened.
	 *
	 * @return array<string,int|string>
	 */
	public function state(): array {
		$state = get_option( $this->hook(), array() );
		return is_array( $state ) ? $state : array();
	}

	/**
	 * Send a person's past successful payments, oldest first.
	 *
	 * @param int $user_id User ID.
	 * @return int Payments newly recorded.
	 */
	private function send_payments( int $user_id ): int {
		$rows = array_reverse( $this->transactions->recent_for_user( $user_id, self::PAYMENTS_PER_PERSON ) );
		$sent = 0;
		foreach ( $rows as $row ) {
			if ( 'succeeded' !== (string) ( $row['status'] ?? '' ) ) {
				continue;
			}
			$id     = (int) $row['id'];
			$result = $this->sync->sync_payment( $id );
			if ( CrmResult::ADDED === $result['outcome'] ) {
				++$sent;
			} elseif ( CrmResult::FAILED === $result['outcome'] ) {
				$this->queue->retry_or_give_up( CrmQueue::PAYMENT, $id, 0, $result['retry'], $result['message'], $user_id );
			}
		}
		return $sent;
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
