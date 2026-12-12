<?php
/**
 * One donor CRM a site can sync subscribers and payments to.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Integrations\Crm;

/**
 * One donor CRM a site can sync subscribers and payments to.
 *
 * The queue, backfill and hooks are shared (see CrmQueue, CrmBackfill and
 * CrmIntegration); each CRM only says how one person and one payment are
 * written. Results are built with CrmResult.
 */
interface CrmSync {

	/**
	 * Short identifier, used in hook, option and meta names. Never changes.
	 *
	 * @return string
	 */
	public function id(): string;

	/**
	 * Name shown to administrators.
	 *
	 * @return string
	 */
	public function label(): string;

	/**
	 * Whether there is enough configured to sync anyone.
	 *
	 * @return bool
	 */
	public function configured(): bool;

	/**
	 * Whether payments are sent as well as contacts.
	 *
	 * @return bool
	 */
	public function syncs_payments(): bool;

	/**
	 * Add or update one person.
	 *
	 * @param int $user_id User ID.
	 * @return array{outcome:string,message:string,retry:bool}
	 */
	public function sync_contact( int $user_id ): array;

	/**
	 * Record one payment, once.
	 *
	 * @param int $transaction_id PaywallProject transaction ID.
	 * @return array{outcome:string,message:string,retry:bool}
	 */
	public function sync_payment( int $transaction_id ): array;
}
