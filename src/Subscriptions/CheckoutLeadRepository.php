<?php
/**
 * Checkout leads table.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Subscriptions;

use PaywallProjectAccess\Database\TableRegistry;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A custom table; every write must be seen by the next read.

/**
 * One row per email and level: a reader who typed their email at checkout
 * and has no account from it yet. Rows are deleted, not closed, when the
 * reader pays, unsubscribes or is erased, and after the abandoned-checkout
 * retention window.
 *
 * @package PaywallProjectAccess\Subscriptions
 */
final class CheckoutLeadRepository {

	/** Reminders may still go. */
	public const STATUS_OPEN = 'open';

	/** No more reminders: all sent, or one was skipped for good. */
	public const STATUS_DONE = 'done';

	/**
	 * Table name.
	 *
	 * @return string
	 */
	private function table(): string {
		global $wpdb;
		return $wpdb->prefix . TableRegistry::CHECKOUT_LEADS;
	}

	/**
	 * Insert a lead, or bring the email and level's lead up to date. A lead
	 * that had finished starts over from the new activity; reminders already
	 * sent stay counted.
	 *
	 * @param array<string,mixed> $lead email, email_hash, level_id, return_url, consent, ip_hash, user_agent_hash.
	 * @param string              $now  UTC MySQL time.
	 * @return array<string,mixed>|null The row afterwards.
	 */
	public function upsert( array $lead, string $now ): ?array {
		global $wpdb;
		$wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i ( email, email_hash, level_id, return_url, consent, ip_hash, user_agent_hash, status, reminders_sent, created_at, updated_at )
				VALUES ( %s, %s, %d, %s, %d, %s, %s, %s, 0, %s, %s )
				ON DUPLICATE KEY UPDATE email = VALUES(email), return_url = VALUES(return_url), consent = VALUES(consent),
				ip_hash = VALUES(ip_hash), user_agent_hash = VALUES(user_agent_hash), updated_at = VALUES(updated_at)',
				$this->table(),
				(string) $lead['email'],
				(string) $lead['email_hash'],
				(int) $lead['level_id'],
				(string) $lead['return_url'],
				(int) $lead['consent'],
				(string) $lead['ip_hash'],
				(string) $lead['user_agent_hash'],
				self::STATUS_OPEN,
				$now,
				$now
			)
		);
		return $this->find_by( (string) $lead['email_hash'], (int) $lead['level_id'] );
	}

	/**
	 * A lead by ID.
	 *
	 * @param int $id Lead ID.
	 * @return array<string,mixed>|null
	 */
	public function find( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $this->table(), $id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * The lead for an email and level.
	 *
	 * @param string $email_hash Keyed email hash.
	 * @param int    $level_id   Level.
	 * @return array<string,mixed>|null
	 */
	public function find_by( string $email_hash, int $level_id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE email_hash = %s AND level_id = %d', $this->table(), $email_hash, $level_id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Every lead for an address.
	 *
	 * @param string $email_hash Keyed email hash.
	 * @return array<int,array<string,mixed>>
	 */
	public function for_email_hash( string $email_hash ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE email_hash = %s ORDER BY id', $this->table(), $email_hash ), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Take reminder $step: counts it as sent, once. Only one caller wins.
	 *
	 * @param int    $id   Lead ID.
	 * @param int    $step Reminder number.
	 * @param string $now  UTC MySQL time.
	 * @return bool Whether this call took it.
	 */
	public function claim( int $id, int $step, string $now ): bool {
		global $wpdb;
		$rows = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET reminders_sent = %d, last_reminded_at = %s WHERE id = %d AND status = %s AND reminders_sent = %d',
				$this->table(),
				$step,
				$now,
				$id,
				self::STATUS_OPEN,
				$step - 1
			)
		);
		return 1 === (int) $rows;
	}

	/**
	 * Stop reminders for a lead, keeping the row until retention removes it.
	 *
	 * @param int $id Lead ID.
	 * @return void
	 */
	public function finish( int $id ): void {
		global $wpdb;
		$wpdb->update( $this->table(), array( 'status' => self::STATUS_DONE ), array( 'id' => $id ) );
	}

	/**
	 * Delete one lead.
	 *
	 * @param int $id Lead ID.
	 * @return void
	 */
	public function delete( int $id ): void {
		global $wpdb;
		$wpdb->delete( $this->table(), array( 'id' => $id ) );
	}

	/**
	 * Delete every lead for an address.
	 *
	 * @param string $email_hash Keyed email hash.
	 * @return int Rows deleted.
	 */
	public function delete_for_email_hash( string $email_hash ): int {
		global $wpdb;
		return (int) $wpdb->delete( $this->table(), array( 'email_hash' => $email_hash ) );
	}

	/**
	 * Open leads whose next reminder is overdue: the first after $first, the
	 * second after $second, both measured from the last activity.
	 *
	 * @param string $first  UTC MySQL time.
	 * @param string $second UTC MySQL time.
	 * @return array<int,array<string,mixed>>
	 */
	public function owed( string $first, string $second ): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE status = %s AND ( ( reminders_sent = 0 AND updated_at <= %s ) OR ( reminders_sent = 1 AND updated_at <= %s ) ) ORDER BY id LIMIT 50',
				$this->table(),
				self::STATUS_OPEN,
				$first,
				$second
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Counts for the admin: leads now, those still open, reminders sent.
	 *
	 * @return array{total:int,open:int,reminded:int}
	 */
	public function counts(): array {
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT COUNT(*) AS total, SUM( status = %s ) AS open, SUM( reminders_sent > 0 ) AS reminded FROM %i', self::STATUS_OPEN, $this->table() ),
			ARRAY_A
		);
		return array(
			'total'    => (int) ( $row['total'] ?? 0 ),
			'open'     => (int) ( $row['open'] ?? 0 ),
			'reminded' => (int) ( $row['reminded'] ?? 0 ),
		);
	}

	/**
	 * The newest leads.
	 *
	 * @param int $limit How many.
	 * @return array<int,array<string,mixed>>
	 */
	public function recent( int $limit = 5 ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY updated_at DESC, id DESC LIMIT %d', $this->table(), $limit ), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}
}
