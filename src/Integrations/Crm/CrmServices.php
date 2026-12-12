<?php
/**
 * The queue, backfill and hooks for one CRM, built together.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Integrations\Crm;

use PaywallProjectAccess\Subscriptions\TransactionRepository;
use PaywallProjectAccess\Support\Logger;

/**
 * The queue, backfill and hooks for one CRM, built together.
 *
 * The container holds one per CRM under key(), so the Tools page and the
 * backfill handler can find a CRM by its id.
 */
final class CrmServices {

	/**
	 * Sync queue.
	 *
	 * @var CrmQueue
	 */
	public readonly CrmQueue $queue;

	/**
	 * Backfill runner.
	 *
	 * @var CrmBackfill
	 */
	public readonly CrmBackfill $backfill;

	/**
	 * Hook registration.
	 *
	 * @var CrmIntegration
	 */
	public readonly CrmIntegration $integration;

	/**
	 * Constructor.
	 *
	 * @param AbstractCrmSync       $sync         CRM sync.
	 * @param Logger                $logger       Plugin logger.
	 * @param TransactionRepository $transactions Transactions.
	 */
	public function __construct(
		public readonly AbstractCrmSync $sync,
		Logger $logger,
		TransactionRepository $transactions
	) {
		$this->queue       = new CrmQueue( $sync, $logger );
		$this->backfill    = new CrmBackfill( $sync, $this->queue, $transactions );
		$this->integration = new CrmIntegration( $sync, $this->queue, $this->backfill, $sync->meta_key( 'contact_id' ) );
	}

	/**
	 * Container key for a CRM's services.
	 *
	 * @param string $id CRM id.
	 * @return string
	 */
	public static function key( string $id ): string {
		return 'crm.' . $id;
	}

	/**
	 * CRM ids that have services, in the order the Tools page shows them.
	 *
	 * @return string[]
	 */
	public static function ids(): array {
		return array( 'givebutter', 'lgl' );
	}
}
