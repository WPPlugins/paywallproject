<?php
/**
 * Abandoned-checkout records.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Subscriptions;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.

use PaywallProjectAccess\Database\TableRegistry;

/**
 * Abandoned-checkout records, holding the plan, coupon, checkout path,
 * every Checkout Session the checkout opened, and timestamps. No card or
 * payment data.
 *
 * A reader has at most one open row. open_user_id holds the reader's ID
 * while the row is open and NULL once it closes, under a unique key, so a
 * second insert for the same reader is ignored and capture reuses the row
 * that won.
 *
 * Statuses:
 * - open:         started and not paid.
 * - completed:    paid before a reminder came due (never abandoned).
 * - recovered:    paid after a reminder came due.
 * - unsubscribed: the reader opted out of these reminders.
 * - stale:        the account was deleted or its email changed, so the
 *                 address on the record is no longer the reader's.
 * - unsafe:       recovery couldn't prove that no other way to pay was
 *                 still open, so it stopped without sending.
 *
 * Sending a reminder moves its row through send_state, with send_claim
 * naming the one request that owns the send:
 * - claimed:   a request took the step and is preparing the email; nothing
 *              has gone out. A claim older than the lease is handed back.
 * - sending:   the request committed to sending. Delivery is uncertain until
 *              it settles, so the step is never handed back from here.
 * - sent, skipped, cancelled, failed: settled.
 *
 * Every claim is a conditional UPDATE that changes each row it matches,
 * then a read of send_claim, so it holds with CLIENT_FOUND_ROWS too.
 *
 * Each capture gives the row a new generation. A claim is taken, and
 * committed, only for the generation its caller checked, so a request that
 * read the row before the reader came back can't send for it afterwards.
 * checkout_key stays the same for the row's life: the checkout tags its
 * Stripe payments with it, and only payments with it are the row's to shut.
 * Before shutting anything at Stripe, recovery checks the generation again
 * (is_current()), so a request that read the row before the reader came
 * back can't cancel their new checkout's payment.
 *
 * @package PaywallProjectAccess\Subscriptions
 */
final class AbandonedCheckoutRepository {

	public const STATUS_OPEN         = 'open';
	public const STATUS_COMPLETED    = 'completed';
	public const STATUS_RECOVERED    = 'recovered';
	public const STATUS_UNSUBSCRIBED = 'unsubscribed';
	public const STATUS_STALE        = 'stale';
	public const STATUS_UNSAFE       = 'unsafe';

	public const SEND_CLAIMED   = 'claimed';
	public const SEND_SENDING   = 'sending';
	public const SEND_SENT      = 'sent';
	public const SEND_SKIPPED   = 'skipped';
	public const SEND_CANCELLED = 'cancelled';
	public const SEND_FAILED    = 'failed';

	/**
	 * Table name.
	 *
	 * @return string
	 */
	public function table(): string {
		global $wpdb;
		return $wpdb->prefix . TableRegistry::ABANDONED_CHECKOUTS;
	}

	/**
	 * A record by ID.
	 *
	 * @param int $id Record ID.
	 * @return array<string,mixed>|null
	 */
	public function find( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $this->table(), $id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * The reader's open record, if any.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return array<string,mixed>|null
	 */
	public function open_for_user( int $user_id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE user_id = %d AND status = %s ORDER BY id DESC LIMIT 1', $this->table(), $user_id, self::STATUS_OPEN ),
			ARRAY_A
		);
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Insert an open record, unless the reader already has one. Read the
	 * reader's open record afterwards to see which insert won.
	 *
	 * @param array<string,mixed> $data Column values, user_id among them.
	 * @return void
	 */
	public function insert( array $data ): void {
		global $wpdb;
		$data['open_user_id'] = (int) $data['user_id'];
		$data['session_ids']  = (string) ( $data['session_id'] ?? '' );
		$args                 = array( $this->table() );
		$values               = array();
		foreach ( $data as $column => $value ) {
			$args[]   = $column;
			$values[] = is_int( $value ) ? '%d' : '%s';
		}
		$sql = 'INSERT IGNORE INTO %i ( ' . implode( ', ', array_fill( 0, count( $data ), '%i' ) ) . ' ) VALUES ( ' . implode( ', ', $values ) . ' )';
		// The unique open_user_id turns a second open row for the reader into a no-op.
		$wpdb->query( $wpdb->prepare( $sql, ...array_merge( $args, array_values( $data ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Placeholders only; the column list is built from %i.
	}

	/**
	 * Record the reader's latest checkout on their open row: a new
	 * generation, its Checkout Session added to the ones the row has used,
	 * and a claim not yet committed to sending handed back, since what it
	 * was checked against is gone. A send already committed stays. A row
	 * that closed meanwhile is left alone: check with find() that the
	 * generation took.
	 *
	 * @param int                 $id         Record ID.
	 * @param array<string,mixed> $data       Column values from the checkout.
	 * @param string              $generation The new generation.
	 * @return void
	 */
	public function refresh( int $id, array $data, string $generation ): void {
		global $wpdb;
		$set  = array();
		$args = array( $this->table() );
		foreach ( $data as $column => $value ) {
			$set[]  = '%i = ' . ( is_int( $value ) ? '%d' : '%s' );
			$args[] = $column;
			$args[] = $value;
		}
		$session = (string) ( $data['session_id'] ?? '' );
		// MySQL assigns left to right: send_state is reset last, so the two
		// before it still see the old one.
		$sql = 'UPDATE %i SET ' . implode( ', ', $set ) . ', session_ids = IF( %s = %s OR LOCATE( %s, CONCAT( %s, session_ids, %s ) ) > 0, session_ids, TRIM( CONCAT( session_ids, %s, %s ) ) ), generation = %s, reminders_sent = IF( send_state = %s, reminders_sent - 1, reminders_sent ), send_claim = IF( send_state = %s, %s, send_claim ), send_state = IF( send_state = %s, %s, send_state ) WHERE id = %d AND status = %s AND session_ids IS NOT NULL';
		array_push( $args, $session, '', ' ' . $session . ' ', ' ', ' ', ' ', $session, $generation, self::SEND_CLAIMED, self::SEND_CLAIMED, '', self::SEND_CLAIMED, '', $id, self::STATUS_OPEN );
		$wpdb->query( $wpdb->prepare( $sql, ...$args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Placeholders only; the column list is built from %i.
	}

	/**
	 * Whether the record is still open at this generation: the reader hasn't
	 * checked out again and nothing closed it. Read from the table.
	 *
	 * @param int    $id         Record ID.
	 * @param string $generation Generation the caller checked.
	 * @return bool
	 */
	public function is_current( int $id, string $generation ): bool {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT status, generation FROM %i WHERE id = %d', $this->table(), $id ), ARRAY_A );
		return is_array( $row ) && '' !== $generation && self::STATUS_OPEN === (string) $row['status'] && hash_equals( (string) $row['generation'], $generation );
	}

	/**
	 * Whether the reader has an open record besides this one.
	 *
	 * @param int $id      Record ID.
	 * @param int $user_id WordPress user ID.
	 * @return bool
	 */
	public function has_other_open( int $id, int $user_id ): bool {
		global $wpdb;
		return null !== $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE user_id = %d AND status = %s AND id <> %d LIMIT 1', $this->table(), $user_id, self::STATUS_OPEN, $id ) );
	}

	/**
	 * Close a record recovery can't vouch for, if the reader hasn't checked
	 * out again since $generation.
	 *
	 * @param int    $id         Record ID.
	 * @param string $generation Generation the caller checked.
	 * @param string $now        UTC datetime.
	 * @return bool Whether this call closed it.
	 */
	public function close_unsafe( int $id, string $generation, string $now ): bool {
		global $wpdb;
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET status = %s, closed_at = %s, open_user_id = NULL WHERE id = %d AND generation = %s AND status = %s',
				$this->table(),
				self::STATUS_UNSAFE,
				$now,
				$id,
				$generation,
				self::STATUS_OPEN
			)
		);
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT status, closed_at FROM %i WHERE id = %d AND generation = %s', $this->table(), $id, $generation ), ARRAY_A );
		return is_array( $row ) && self::STATUS_UNSAFE === (string) $row['status'] && $now === (string) $row['closed_at'];
	}

	/**
	 * Close every open record from before recovery kept a list of the
	 * Checkout Sessions each checkout opened (session_ids is NULL on those).
	 * Sessions those checkouts replaced weren't recorded, and their payments
	 * may not be tagged, so no reminder can safely go out for them. Safe to
	 * run again: it only matches rows still open with no list.
	 *
	 * @param string $now UTC datetime.
	 * @return void
	 */
	public function close_legacy( string $now ): void {
		global $wpdb;
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET status = %s, closed_at = %s, open_user_id = NULL WHERE status = %s AND session_ids IS NULL',
				$this->table(),
				self::STATUS_UNSAFE,
				$now,
				self::STATUS_OPEN
			)
		);
	}

	/**
	 * Stamp the moment a record's first reminder came due unpaid.
	 *
	 * @param int    $id         Record ID.
	 * @param string $generation Generation the caller checked.
	 * @param string $now        UTC datetime.
	 * @return void
	 */
	public function mark_abandoned( int $id, string $generation, string $now ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET abandoned_at = %s WHERE id = %d AND generation = %s AND abandoned_at IS NULL', $this->table(), $now, $id, $generation ) );
	}

	/**
	 * Claim reminder $step for sending. Exactly one caller wins, so a
	 * scheduled action, a retry and the heartbeat sweep can't both send it.
	 * None wins once the reader has checked out again since $generation.
	 *
	 * @param int    $id         Record ID.
	 * @param int    $step       Reminder number, from 1.
	 * @param string $generation Generation the caller checked.
	 * @param string $now        UTC datetime.
	 * @return string The claim this caller now owns, or '' when it lost.
	 */
	public function claim_reminder( int $id, int $step, string $generation, string $now ): string {
		global $wpdb;
		$claim = wp_generate_uuid4();
		// reminders_sent changes in every row this matches.
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET reminders_sent = %d, last_reminded_at = %s, send_state = %s, send_claim = %s WHERE id = %d AND generation = %s AND status = %s AND reminders_sent = %d AND send_state <> %s',
				$this->table(),
				$step,
				$now,
				self::SEND_CLAIMED,
				$claim,
				$id,
				$generation,
				self::STATUS_OPEN,
				$step - 1,
				self::SEND_CLAIMED
			)
		);
		return $this->holds( $id, $claim, self::SEND_CLAIMED ) ? $claim : '';
	}

	/**
	 * Commit a claimed reminder to sending, if its record is still open and
	 * the reader hasn't checked out again. A payment, an unsubscribe or a new
	 * checkout that got there first wins.
	 *
	 * @param int    $id         Record ID.
	 * @param string $claim      Claim from claim_reminder().
	 * @param string $generation Generation the claim was taken for.
	 * @return bool Whether the caller may send.
	 */
	public function commit_reminder( int $id, string $claim, string $generation ): bool {
		global $wpdb;
		// send_state changes in every row this matches.
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET send_state = %s WHERE id = %d AND send_claim = %s AND generation = %s AND send_state = %s AND status = %s',
				$this->table(),
				self::SEND_SENDING,
				$id,
				$claim,
				$generation,
				self::SEND_CLAIMED,
				self::STATUS_OPEN
			)
		);
		return $this->holds( $id, $claim, self::SEND_SENDING );
	}

	/**
	 * Record how a claimed reminder ended.
	 *
	 * @param int    $id    Record ID.
	 * @param string $claim Claim from claim_reminder().
	 * @param string $state One of the settled SEND_* states.
	 * @return void
	 */
	public function settle_reminder( int $id, string $claim, string $state ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET send_state = %s WHERE id = %d AND send_claim = %s', $this->table(), $state, $id, $claim ) );
	}

	/**
	 * Hand back a reminder the mailer refused, so it can be tried again,
	 * unless the record has used up its attempts.
	 *
	 * @param int    $id           Record ID.
	 * @param string $claim        Claim from claim_reminder().
	 * @param int    $step         Reminder number the claim is for.
	 * @param int    $max_failures Failed sends allowed per record.
	 * @return bool Whether the step was handed back.
	 */
	public function release_reminder( int $id, string $claim, int $step, int $max_failures ): bool {
		global $wpdb;
		// reminders_sent changes in every row this matches.
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET reminders_sent = %d, send_state = %s, send_claim = %s, send_failures = send_failures + 1 WHERE id = %d AND send_claim = %s AND reminders_sent = %d AND send_failures < %d',
				$this->table(),
				$step - 1,
				'',
				'',
				$id,
				$claim,
				$step,
				$max_failures - 1
			)
		);
		return ! $this->holds( $id, $claim, '' );
	}

	/**
	 * Hand back claims whose request died before committing to send. Nothing
	 * went out for them. A claim that reached `sending` is never handed back:
	 * its email may have gone.
	 *
	 * @param string $before UTC datetime; claims taken at or before it are handed back.
	 * @return void
	 */
	public function release_stale_claims( string $before ): void {
		global $wpdb;
		// reminders_sent changes in every row this matches.
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET reminders_sent = reminders_sent - 1, send_state = %s, send_claim = %s WHERE status = %s AND send_state = %s AND reminders_sent > 0 AND last_reminded_at <= %s',
				$this->table(),
				'',
				'',
				self::STATUS_OPEN,
				self::SEND_CLAIMED,
				$before
			)
		);
	}

	/**
	 * Whether a record's send is held by this claim, in this state, or in
	 * any state when $state is ''. Read from the table, not a cache.
	 *
	 * @param int    $id    Record ID.
	 * @param string $claim Claim.
	 * @param string $state SEND_* state, or '' for any.
	 * @return bool
	 */
	private function holds( int $id, string $claim, string $state ): bool {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT send_claim, send_state FROM %i WHERE id = %d', $this->table(), $id ), ARRAY_A );
		if ( ! is_array( $row ) || '' === $claim || ! hash_equals( (string) $row['send_claim'], $claim ) ) {
			return false;
		}
		return '' === $state || $state === (string) $row['send_state'];
	}

	/**
	 * Close a reader's open record because they paid: recovered when a
	 * reminder had come due, completed when it had not.
	 *
	 * @param int    $user_id WordPress user ID.
	 * @param string $now     UTC datetime.
	 * @return void
	 */
	public function close_paid( int $user_id, string $now ): void {
		global $wpdb;
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET status = IF( abandoned_at IS NULL, %s, %s ), closed_at = %s, open_user_id = NULL WHERE user_id = %d AND status = %s',
				$this->table(),
				self::STATUS_COMPLETED,
				self::STATUS_RECOVERED,
				$now,
				$user_id,
				self::STATUS_OPEN
			)
		);
	}

	/**
	 * Close a reader's open records whose address is no longer theirs: every
	 * one when $current_hash is '' (the account is gone), else those for
	 * another address.
	 *
	 * @param int    $user_id      WordPress user ID.
	 * @param string $current_hash Keyed hash of the account's email now, or ''.
	 * @param string $now          UTC datetime.
	 * @return void
	 */
	public function close_stale( int $user_id, string $current_hash, string $now ): void {
		global $wpdb;
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET status = %s, closed_at = %s, open_user_id = NULL WHERE user_id = %d AND status = %s AND email_hash <> %s',
				$this->table(),
				self::STATUS_STALE,
				$now,
				$user_id,
				self::STATUS_OPEN,
				$current_hash
			)
		);
	}

	/**
	 * Close every open record for an email that opted out.
	 *
	 * @param string $email_hash Keyed email hash.
	 * @param string $now        UTC datetime.
	 * @return void
	 */
	public function close_unsubscribed( string $email_hash, string $now ): void {
		global $wpdb;
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET status = %s, closed_at = %s, open_user_id = NULL WHERE email_hash = %s AND status = %s',
				$this->table(),
				self::STATUS_UNSUBSCRIBED,
				$now,
				$email_hash,
				self::STATUS_OPEN
			)
		);
	}

	/**
	 * Open records whose next reminder was due by now, oldest first: the
	 * first when their last activity is at or before $first_before, the
	 * second when it is at or before $second_before.
	 *
	 * @param string $first_before  UTC datetime.
	 * @param string $second_before UTC datetime.
	 * @param int    $limit         Max rows.
	 * @return array<int,array<string,mixed>>
	 */
	public function owed_reminder( string $first_before, string $second_before, int $limit = 50 ): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE status = %s AND send_state <> %s AND ( ( reminders_sent = 0 AND activity_at <= %s ) OR ( reminders_sent = 1 AND activity_at <= %s ) ) ORDER BY activity_at ASC LIMIT %d',
				$this->table(),
				self::STATUS_OPEN,
				self::SEND_CLAIMED,
				$first_before,
				$second_before,
				$limit
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Abandoned and recovered counts for records abandoned since $since.
	 *
	 * @param string $since UTC datetime.
	 * @return array{abandoned:int,recovered:int,rate:float}
	 */
	public function stats( string $since ): array {
		global $wpdb;
		$row       = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT COUNT(*) AS abandoned, SUM( status = %s ) AS recovered FROM %i WHERE abandoned_at IS NOT NULL AND abandoned_at >= %s',
				self::STATUS_RECOVERED,
				$this->table(),
				$since
			),
			ARRAY_A
		);
		$abandoned = (int) ( $row['abandoned'] ?? 0 );
		$recovered = (int) ( $row['recovered'] ?? 0 );
		return array(
			'abandoned' => $abandoned,
			'recovered' => $recovered,
			'rate'      => $abandoned > 0 ? $recovered / $abandoned : 0.0,
		);
	}

	/**
	 * Delete every record for an email (privacy erasure).
	 *
	 * @param string $email Email address.
	 * @return int Rows removed.
	 */
	public function delete_for_email( string $email ): int {
		global $wpdb;
		return (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE email = %s', $this->table(), $email ) );
	}
}
