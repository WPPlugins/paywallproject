<?php
/**
 * Background queue for CRM syncs.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Integrations\Crm;

use PaywallProjectAccess\Support\Logger;

/**
 * Background queue for CRM syncs.
 *
 * Subscriber and payment events fire inside checkout and Stripe webhook
 * requests, so they only schedule a WP-Cron job here; a slow CRM never slows
 * a payment down. A person is keyed on their user ID, so a burst of changes
 * becomes one job that reads where they ended up. A failure that might be
 * temporary is retried with backoff; one that won't get better is logged.
 */
final class CrmQueue {

	public const CONTACT = 'contact';
	public const PAYMENT = 'payment';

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
	 * @param CrmSync $sync   CRM sync.
	 * @param Logger  $logger Plugin logger.
	 */
	public function __construct(
		private readonly CrmSync $sync,
		private readonly Logger $logger
	) {}

	/**
	 * The cron hook for one kind of job.
	 *
	 * @param string $kind CONTACT or PAYMENT.
	 * @return string
	 */
	public function hook( string $kind ): string {
		return 'ppaccess_' . $this->sync->id() . '_sync_' . ( self::PAYMENT === $kind ? 'payment' : 'user' );
	}

	/**
	 * Register the cron handlers.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( $this->hook( self::CONTACT ), array( $this, 'run_contact' ), 10, 2 );
		add_action( $this->hook( self::PAYMENT ), array( $this, 'run_payment' ), 10, 2 );
	}

	/**
	 * Queue a contact sync for a user, unless one is already waiting.
	 *
	 * @param int $user_id User ID.
	 * @return void
	 */
	public function enqueue_contact( int $user_id ): void {
		$this->enqueue( self::CONTACT, $user_id );
	}

	/**
	 * Queue a payment, unless it is already waiting.
	 *
	 * @param int $transaction_id Transaction ID.
	 * @return void
	 */
	public function enqueue_payment( int $transaction_id ): void {
		$this->enqueue( self::PAYMENT, $transaction_id );
	}

	/**
	 * Run one queued contact sync.
	 *
	 * @param int $user_id User ID.
	 * @param int $attempt Zero-based attempt number.
	 * @return void
	 */
	public function run_contact( int $user_id, int $attempt = 0 ): void {
		$this->handle( self::CONTACT, $user_id, $attempt, $this->sync->sync_contact( $user_id ), $user_id );
	}

	/**
	 * Run one queued payment.
	 *
	 * @param int $transaction_id Transaction ID.
	 * @param int $attempt        Zero-based attempt number.
	 * @return void
	 */
	public function run_payment( int $transaction_id, int $attempt = 0 ): void {
		$this->handle( self::PAYMENT, $transaction_id, $attempt, $this->sync->sync_payment( $transaction_id ), null );
	}

	/**
	 * Schedule a retry for a failed job, or log that it has been given up.
	 *
	 * Public so the backfill can hand its failures to the same retry path.
	 *
	 * @param string   $kind    CONTACT or PAYMENT.
	 * @param int      $id      User or transaction ID.
	 * @param int      $attempt Attempt that just failed.
	 * @param bool     $retry   Whether the failure might be temporary.
	 * @param string   $message Failure message.
	 * @param int|null $user_id User the log entry belongs to.
	 * @return void
	 */
	public function retry_or_give_up( string $kind, int $id, int $attempt, bool $retry, string $message, ?int $user_id = null ): void {
		$event = $this->sync->id() . '_' . ( self::PAYMENT === $kind ? 'payment' : 'sync' );
		if ( $retry && isset( self::BACKOFF[ $attempt ] ) ) {
			wp_schedule_single_event( time() + self::BACKOFF[ $attempt ], $this->hook( $kind ), array( $id, $attempt + 1 ) );
			$this->logger->warning(
				$event . '_retry',
				array(
					'id'      => $id,
					'attempt' => $attempt + 1,
					'message' => $message,
				),
				$user_id
			);
			return;
		}

		$this->logger->error(
			$event . '_failed',
			array(
				'id'       => $id,
				'attempts' => $attempt + 1,
				'message'  => $message,
			),
			$user_id
		);
	}

	/**
	 * Queue one job unless the same one is already waiting.
	 *
	 * @param string $kind CONTACT or PAYMENT.
	 * @param int    $id   User or transaction ID.
	 * @return void
	 */
	private function enqueue( string $kind, int $id ): void {
		if ( $id <= 0 ) {
			return;
		}
		$args = array( $id, 0 );
		if ( false === wp_next_scheduled( $this->hook( $kind ), $args ) ) {
			wp_schedule_single_event( time() + self::DELAY, $this->hook( $kind ), $args );
		}
	}

	/**
	 * Log a finished job, or send a failed one to the retry path.
	 *
	 * @param string                                          $kind    CONTACT or PAYMENT.
	 * @param int                                             $id      User or transaction ID.
	 * @param int                                             $attempt Zero-based attempt number.
	 * @param array{outcome:string,message:string,retry:bool} $result  Sync result.
	 * @param int|null                                        $user_id User the log entry belongs to.
	 * @return void
	 */
	private function handle( string $kind, int $id, int $attempt, array $result, ?int $user_id ): void {
		if ( CrmResult::FAILED !== $result['outcome'] ) {
			$this->logger->debug( $this->sync->id() . '_' . ( self::PAYMENT === $kind ? 'payment' : 'sync' ), $result + array( 'id' => $id ), $user_id );
			return;
		}
		$this->retry_or_give_up( $kind, $id, $attempt, $result['retry'], $result['message'], $user_id );
	}
}
