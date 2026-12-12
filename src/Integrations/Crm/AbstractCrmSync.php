<?php
/**
 * The rules every CRM sync shares.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Integrations\Crm;

use PaywallProjectAccess\Domain\Level;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Subscriptions\TransactionRepository;
use PaywallProjectAccess\Support\Settings;
use WP_User;

/**
 * The rules every CRM sync shares, so each CRM only writes the requests.
 *
 * - Someone is added once they are a subscriber (after payment for paid
 *   levels) on one of the chosen levels. Once added, they keep being
 *   updated, even after a lapse or a move to a level that isn't chosen.
 * - Nobody is ever deleted. A lapse changes their tags or groups.
 * - A payment is sent once, after its payer is in the CRM. A payment by
 *   someone who isn't added (a level that isn't chosen) is not sent.
 *
 * Settings and meta are named after the CRM's id: {id}_api_key,
 * {id}_levels, {id}_tags, {id}_payments, and ppaccess_{id}_contact_id etc.
 */
abstract class AbstractCrmSync implements CrmSync {

	/**
	 * Constructor.
	 *
	 * @param Settings              $settings     Plugin settings.
	 * @param CrmContact            $contacts     Person reader.
	 * @param LevelRepository       $levels       Levels, for payment notes.
	 * @param TransactionRepository $transactions Transactions.
	 * @param \Closure|null         $client       Builds the API client from a key; for tests.
	 */
	public function __construct(
		protected readonly Settings $settings,
		protected readonly CrmContact $contacts,
		protected readonly LevelRepository $levels,
		protected readonly TransactionRepository $transactions,
		protected readonly ?\Closure $client = null
	) {}

	/**
	 * Write one person to the CRM.
	 *
	 * @param int                 $user_id   User ID.
	 * @param array<string,mixed> $person    From CrmContact::for_user().
	 * @param string              $remote_id Their CRM ID from an earlier sync, or ''.
	 * @return array{0:array{outcome:string,message:string,retry:bool},1:string} Result, and their CRM ID.
	 */
	abstract protected function write_contact( int $user_id, array $person, string $remote_id ): array;

	/**
	 * Write one payment to the CRM.
	 *
	 * @param string              $remote_id   Payer's CRM ID.
	 * @param array<string,mixed> $transaction Transaction row.
	 * @return array{outcome:string,message:string,retry:bool}
	 */
	abstract protected function write_payment( string $remote_id, array $transaction ): array;

	/**
	 * User meta key for this CRM.
	 *
	 * @param string $name contact_id, email, details or payments.
	 * @return string
	 */
	public function meta_key( string $name ): string {
		return 'ppaccess_' . $this->id() . '_' . $name;
	}

	/**
	 * Saved API key.
	 *
	 * @return string
	 */
	public function api_key(): string {
		return trim( (string) $this->settings->get( $this->id() . '_api_key', '' ) );
	}

	/**
	 * Whether there is enough configured to sync anyone.
	 *
	 * @return bool
	 */
	public function configured(): bool {
		return '' !== $this->api_key();
	}

	/**
	 * Whether payments are sent as well as contacts.
	 *
	 * @return bool
	 */
	public function syncs_payments(): bool {
		return 1 === (int) $this->settings->get( $this->id() . '_payments', 1 );
	}

	/**
	 * Whether level and status tags are kept up to date.
	 *
	 * @return bool
	 */
	protected function syncs_tags(): bool {
		return 1 === (int) $this->settings->get( $this->id() . '_tags', 1 );
	}

	/**
	 * Whether a level is one the publisher chose to sync. None chosen means all.
	 *
	 * @param int $level_id Level ID.
	 * @return bool
	 */
	public function level_is_synced( int $level_id ): bool {
		$chosen = array_map( 'intval', (array) $this->settings->get( $this->id() . '_levels', array() ) );
		return array() === $chosen || in_array( $level_id, $chosen, true );
	}

	/**
	 * Add or update one person.
	 *
	 * @param int $user_id User ID.
	 * @return array{outcome:string,message:string,retry:bool}
	 */
	public function sync_contact( int $user_id ): array {
		if ( ! $this->configured() ) {
			return CrmResult::make( CrmResult::SKIPPED, 'not configured' );
		}
		$user = get_user_by( 'id', $user_id );
		if ( ! $user instanceof WP_User || ! is_email( (string) $user->user_email ) ) {
			return CrmResult::make( CrmResult::SKIPPED, 'no user or email' );
		}

		$person    = $this->contacts->for_user( $user );
		$remote_id = (string) get_user_meta( $user_id, $this->meta_key( 'contact_id' ), true );
		if ( '' === $remote_id && ( ! $person['eligible'] || ! $this->level_is_synced( $person['level_id'] ) ) ) {
			return CrmResult::make( CrmResult::SKIPPED, 'not a synced subscriber' );
		}

		[ $result, $new_id ] = $this->write_contact( $user_id, $person, $remote_id );
		if ( CrmResult::FAILED === $result['outcome'] || '' === $new_id ) {
			return $result;
		}
		update_user_meta( $user_id, $this->meta_key( 'contact_id' ), $new_id );
		update_user_meta( $user_id, $this->meta_key( 'email' ), $person['email'] );
		return $result;
	}

	/**
	 * Record one payment, once.
	 *
	 * @param int $transaction_id Transaction ID.
	 * @return array{outcome:string,message:string,retry:bool}
	 */
	public function sync_payment( int $transaction_id ): array {
		if ( ! $this->configured() || ! $this->syncs_payments() ) {
			return CrmResult::make( CrmResult::SKIPPED, 'payments off' );
		}
		$transaction = $this->transactions->find( $transaction_id );
		if ( null === $transaction || 'succeeded' !== (string) ( $transaction['status'] ?? '' ) || (float) ( $transaction['amount'] ?? 0 ) <= 0 ) {
			return CrmResult::make( CrmResult::SKIPPED, 'not a successful payment' );
		}
		$user_id = (int) ( $transaction['user_id'] ?? 0 );
		$sent    = $this->sent_payments( $user_id );
		if ( in_array( $transaction_id, $sent, true ) ) {
			return CrmResult::make( CrmResult::SKIPPED, 'already sent' );
		}

		// The payer has to be in the CRM first. Usually they are, because
		// their contact job ran earlier; if not, add them now.
		$remote_id = (string) get_user_meta( $user_id, $this->meta_key( 'contact_id' ), true );
		if ( '' === $remote_id ) {
			$contact = $this->sync_contact( $user_id );
			if ( CrmResult::FAILED === $contact['outcome'] ) {
				return $contact;
			}
			$remote_id = (string) get_user_meta( $user_id, $this->meta_key( 'contact_id' ), true );
			if ( '' === $remote_id ) {
				return CrmResult::make( CrmResult::SKIPPED, 'payer is not synced' );
			}
		}

		$transaction['id'] = $transaction_id;
		$result            = $this->write_payment( $remote_id, $transaction );
		if ( CrmResult::ADDED === $result['outcome'] || CrmResult::UPDATED === $result['outcome'] ) {
			// Re-read: another job may have sent one of this person's payments meanwhile.
			$sent   = $this->sent_payments( $user_id );
			$sent[] = $transaction_id;
			update_user_meta( $user_id, $this->meta_key( 'payments' ), array_values( array_unique( $sent ) ) );
		}
		return $result;
	}

	/**
	 * IDs of a person's payments already sent.
	 *
	 * @param int $user_id User ID.
	 * @return int[]
	 */
	protected function sent_payments( int $user_id ): array {
		$sent = get_user_meta( $user_id, $this->meta_key( 'payments' ), true );
		return is_array( $sent ) ? array_map( 'intval', $sent ) : array();
	}

	/**
	 * Our reference for a payment, sent as the CRM's external ID so the same
	 * payment is recognised if it is ever sent again.
	 *
	 * @param array<string,mixed> $transaction Transaction row.
	 * @return string
	 */
	protected static function external_payment_id( array $transaction ): string {
		return 'ppaccess-' . (int) $transaction['id'];
	}

	/**
	 * A short note for a payment: the level's name and the gateway's reference.
	 *
	 * @param array<string,mixed> $transaction Transaction row.
	 * @return string
	 */
	protected function payment_note( array $transaction ): string {
		$level = (int) ( $transaction['level_id'] ?? 0 ) > 0 ? $this->levels->find( (int) $transaction['level_id'] ) : null;
		$parts = array_filter(
			array(
				$level instanceof Level ? $level->name : '',
				(string) ( $transaction['gateway_txn_id'] ?? '' ),
			)
		);
		return implode( ' · ', $parts );
	}

	/**
	 * The payment date in UTC.
	 *
	 * @param array<string,mixed> $transaction Transaction row.
	 * @return int Unix time.
	 */
	protected static function paid_at( array $transaction ): int {
		$time = strtotime( (string) ( $transaction['created_at'] ?? '' ) . ' UTC' );
		return false !== $time ? $time : time();
	}
}
