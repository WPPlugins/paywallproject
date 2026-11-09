<?php
/**
 * ArticleGiftRepository — CRUD for ppaccess_article_gifts.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\ArticleGifts;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table queried through wpdb with prepared, sanitized values.

use PaywallProjectAccess\Database\TableRegistry;

/**
 * Repository for single-article gift links.
 *
 * @package PaywallProjectAccess\ArticleGifts
 */
final class ArticleGiftRepository {

	/** Link is created and has not been opened yet. */
	public const STATUS_ACTIVE = 'active';

	/** Link has been opened; it is spent and bound to the claiming browser. */
	public const STATUS_REDEEMED = 'redeemed';

	/** Sender or an admin invalidated the link before it was opened. */
	public const STATUS_REVOKED = 'revoked';

	/** A subscriber's gift: one link, one reader, counted against their quota. */
	public const KIND_SUBSCRIBER = 'subscriber';

	/** A staff share link: many readers, no quota, up to max_opens. */
	public const KIND_STAFF = 'staff';

	/** Stored expiry for a staff link that never expires. */
	public const NEVER_EXPIRES = '9999-12-31 23:59:59';

	/**
	 * Get the database table name.
	 *
	 * @return string Table name.
	 */
	private function table(): string {
		global $wpdb;
		return $wpdb->prefix . TableRegistry::ARTICLE_GIFTS;
	}

	/**
	 * Insert a gift link.
	 *
	 * @param int    $sender_user_id  Subscriber creating the gift.
	 * @param int    $post_id         Post being gifted.
	 * @param string $token           Opaque link token.
	 * @param string $recipient_email Optional recipient address.
	 * @param string $expires_at      GMT expiry datetime (Y-m-d H:i:s).
	 * @param string $kind            KIND_SUBSCRIBER or KIND_STAFF.
	 * @param int    $max_opens       Staff links: readers allowed, 0 for no limit.
	 * @return int Inserted row id, or 0 on failure.
	 */
	public function create( int $sender_user_id, int $post_id, string $token, string $recipient_email, string $expires_at, string $kind = self::KIND_SUBSCRIBER, int $max_opens = 0 ): int {
		global $wpdb;
		$ok = $wpdb->insert(
			$this->table(),
			array(
				'sender_user_id'  => $sender_user_id,
				'post_id'         => $post_id,
				'token'           => $token,
				'recipient_email' => $recipient_email,
				'status'          => self::STATUS_ACTIVE,
				'kind'            => self::KIND_STAFF === $kind ? self::KIND_STAFF : self::KIND_SUBSCRIBER,
				'max_opens'       => max( 0, $max_opens ),
				'opens'           => 0,
				'expires_at'      => $expires_at,
				'created_at'      => current_time( 'mysql', true ),
			)
		);
		return $ok ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Count one more reader on a staff link.
	 *
	 * One guarded UPDATE, so two readers opening the last free slot at once
	 * cannot both get in: the second one matches no row.
	 *
	 * @param int $id Gift id.
	 * @return bool True when this call took a slot.
	 */
	public function add_staff_open( int $id ): bool {
		global $wpdb;
		$updated = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET opens = opens + 1, redeemed_at = COALESCE( redeemed_at, %s )
				WHERE id = %d AND kind = %s AND status = %s AND ( max_opens = 0 OR opens < max_opens )',
				$this->table(),
				current_time( 'mysql', true ),
				$id,
				self::KIND_STAFF,
				self::STATUS_ACTIVE
			)
		);
		return is_int( $updated ) && $updated > 0;
	}

	/**
	 * Revoke a staff link, whoever created it.
	 *
	 * @param int $id Gift id.
	 * @return bool True when a row was revoked.
	 */
	public function revoke_staff( int $id ): bool {
		global $wpdb;
		$updated = $wpdb->update(
			$this->table(),
			array( 'status' => self::STATUS_REVOKED ),
			array(
				'id'     => $id,
				'kind'   => self::KIND_STAFF,
				'status' => self::STATUS_ACTIVE,
			)
		);
		return is_int( $updated ) && $updated > 0;
	}

	/**
	 * Staff links, newest first, with the creator's name.
	 *
	 * @param int $limit Maximum rows.
	 * @return array<int,array<string,mixed>>
	 */
	public function staff_links( int $limit = 100 ): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT g.*, u.display_name AS creator_name, u.user_email AS creator_email
				FROM %i g
				LEFT JOIN %i u ON u.ID = g.sender_user_id
				WHERE g.kind = %s
				ORDER BY g.created_at DESC, g.id DESC
				LIMIT %d',
				$this->table(),
				$wpdb->users,
				self::KIND_STAFF,
				max( 1, $limit )
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Staff link activity for a period, as a cohort of links created in it.
	 *
	 * @param string $from_gmt Inclusive start (Y-m-d H:i:s, GMT).
	 * @param string $to_gmt   Inclusive end (Y-m-d H:i:s, GMT).
	 * @return array{created:int,opens:int}
	 */
	public function staff_stats_between( string $from_gmt, string $to_gmt ): array {
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT COUNT(*) AS created, COALESCE( SUM( opens ), 0 ) AS opens
				FROM %i
				WHERE kind = %s AND created_at BETWEEN %s AND %s',
				$this->table(),
				self::KIND_STAFF,
				$from_gmt,
				$to_gmt
			),
			ARRAY_A
		);
		return array(
			'created' => (int) ( $row['created'] ?? 0 ),
			'opens'   => (int) ( $row['opens'] ?? 0 ),
		);
	}

	/**
	 * Find a gift by its link token.
	 *
	 * @param string $token Link token.
	 * @return array<string,mixed>|null Row or null.
	 */
	public function find_by_token( string $token ): ?array {
		global $wpdb;
		if ( '' === $token ) {
			return null;
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE token = %s', $this->table(), $token ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Find a gift by id.
	 *
	 * @param int $id Gift id.
	 * @return array<string,mixed>|null Row or null.
	 */
	public function find( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $this->table(), $id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Claim an unopened gift for the browser identified by $claim_hash.
	 *
	 * Guarded on status = active so two simultaneous first-opens cannot both
	 * claim the same link — the second UPDATE matches no rows and the caller
	 * treats the gift as already spent.
	 *
	 * @param int    $id         Gift id.
	 * @param string $claim_hash Hash of the claiming browser's cookie secret.
	 * @return bool True when this call is the one that claimed the gift.
	 */
	public function claim( int $id, string $claim_hash ): bool {
		global $wpdb;
		$updated = $wpdb->update(
			$this->table(),
			array(
				'status'      => self::STATUS_REDEEMED,
				'claim_hash'  => $claim_hash,
				'redeemed_at' => current_time( 'mysql', true ),
			),
			array(
				'id'     => $id,
				'kind'   => self::KIND_SUBSCRIBER,
				'status' => self::STATUS_ACTIVE,
			)
		);
		return is_int( $updated ) && $updated > 0;
	}

	/**
	 * Revoke an unopened gift belonging to a sender.
	 *
	 * Scoped to the owner and to status = active, so a subscriber can only
	 * invalidate their own links and an already-read gift cannot be "unread".
	 *
	 * @param int $id             Gift id.
	 * @param int $sender_user_id Owner user id.
	 * @return bool True when a row was revoked.
	 */
	public function revoke( int $id, int $sender_user_id ): bool {
		global $wpdb;
		$updated = $wpdb->update(
			$this->table(),
			array( 'status' => self::STATUS_REVOKED ),
			array(
				'id'             => $id,
				'sender_user_id' => $sender_user_id,
				'kind'           => self::KIND_SUBSCRIBER,
				'status'         => self::STATUS_ACTIVE,
			)
		);
		return is_int( $updated ) && $updated > 0;
	}

	/**
	 * Count gifts a sender created on or after a GMT datetime.
	 *
	 * Revoked gifts still count: the quota limits how many links a subscriber
	 * mints per month, otherwise create/revoke in a loop is an unlimited supply.
	 * Staff links never count.
	 *
	 * @param int    $sender_user_id Owner user id.
	 * @param string $since_gmt      Inclusive lower bound (Y-m-d H:i:s, GMT).
	 * @return int Number of gifts created.
	 */
	public function count_since( int $sender_user_id, string $since_gmt ): int {
		global $wpdb;
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE sender_user_id = %d AND kind = %s AND created_at >= %s',
				$this->table(),
				$sender_user_id,
				self::KIND_SUBSCRIBER,
				$since_gmt
			)
		);
	}

	/**
	 * Aggregate gift activity for a period, as a cohort of links *created* in it.
	 *
	 * Anchoring on created_at rather than redeemed_at means "opened" is the share
	 * of that period's gifts that found a reader, which is the number a publisher
	 * actually wants — an open-rate mixing this month's opens with last month's
	 * sends would be meaningless.
	 *
	 * @param string $from_gmt Inclusive start (Y-m-d H:i:s, GMT).
	 * @param string $to_gmt   Inclusive end (Y-m-d H:i:s, GMT).
	 * @param int[]  $exclude_sender_ids Senders to leave out.
	 * @return array{sent:int,opened:int,revoked:int,senders:int,posts:int}
	 */
	public function stats_between( string $from_gmt, string $to_gmt, array $exclude_sender_ids = array() ): array {
		global $wpdb;
		$exclude = array_merge( array( -1 ), array_map( 'intval', $exclude_sender_ids ) );
		$row     = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT
					COUNT(*) AS sent,
					SUM( CASE WHEN redeemed_at IS NOT NULL THEN 1 ELSE 0 END ) AS opened,
					SUM( CASE WHEN status = %s THEN 1 ELSE 0 END ) AS revoked,
					COUNT( DISTINCT sender_user_id ) AS senders,
					COUNT( DISTINCT post_id ) AS posts
				FROM %i
				WHERE kind = %s AND created_at BETWEEN %s AND %s
				  AND sender_user_id NOT IN (' . implode( ',', array_fill( 0, count( $exclude ), '%d' ) ) . ')',
				...array_merge( array( self::STATUS_REVOKED, $this->table(), self::KIND_SUBSCRIBER, $from_gmt, $to_gmt ), $exclude )
			),
			ARRAY_A
		);
		return array(
			'sent'    => (int) ( $row['sent'] ?? 0 ),
			'opened'  => (int) ( $row['opened'] ?? 0 ),
			'revoked' => (int) ( $row['revoked'] ?? 0 ),
			'senders' => (int) ( $row['senders'] ?? 0 ),
			'posts'   => (int) ( $row['posts'] ?? 0 ),
		);
	}

	/**
	 * The most-gifted posts in a period, with how many of those gifts were read.
	 *
	 * @param string $from_gmt Inclusive start (Y-m-d H:i:s, GMT).
	 * @param string $to_gmt   Inclusive end (Y-m-d H:i:s, GMT).
	 * @param int    $limit    Maximum rows.
	 * @param int[]  $exclude_sender_ids Senders to leave out.
	 * @return array<int,array{post_id:int,sent:int,opened:int}>
	 */
	public function top_posts_between( string $from_gmt, string $to_gmt, int $limit = 10, array $exclude_sender_ids = array() ): array {
		global $wpdb;
		$exclude = array_merge( array( -1 ), array_map( 'intval', $exclude_sender_ids ) );
		$rows    = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT
					post_id,
					COUNT(*) AS sent,
					SUM( CASE WHEN redeemed_at IS NOT NULL THEN 1 ELSE 0 END ) AS opened
				FROM %i
				WHERE kind = %s AND created_at BETWEEN %s AND %s
				  AND sender_user_id NOT IN (' . implode( ',', array_fill( 0, count( $exclude ), '%d' ) ) . ')
				GROUP BY post_id
				ORDER BY sent DESC, opened DESC, post_id ASC
				LIMIT %d',
				...array_merge( array( $this->table(), self::KIND_SUBSCRIBER, $from_gmt, $to_gmt ), $exclude, array( max( 1, $limit ) ) )
			),
			ARRAY_A
		);
		return array_map(
			static fn( array $row ): array => array(
				'post_id' => (int) $row['post_id'],
				'sent'    => (int) $row['sent'],
				'opened'  => (int) $row['opened'],
			),
			is_array( $rows ) ? $rows : array()
		);
	}

	/**
	 * Gifts a sender created on or after a GMT datetime, newest first.
	 *
	 * Callers pass the same lower bound the quota counts from, so the list a
	 * subscriber sees always accounts for exactly the allowance shown above it.
	 *
	 * @param int    $sender_user_id Owner user id.
	 * @param string $since_gmt      Inclusive lower bound (Y-m-d H:i:s, GMT).
	 * @param int    $limit          Maximum rows.
	 * @return array<int,array<string,mixed>> Gift rows.
	 */
	public function recent_for_sender( int $sender_user_id, string $since_gmt, int $limit = 20 ): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE sender_user_id = %d AND kind = %s AND created_at >= %s ORDER BY created_at DESC, id DESC LIMIT %d',
				$this->table(),
				$sender_user_id,
				self::KIND_SUBSCRIBER,
				$since_gmt,
				max( 1, $limit )
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Who is sending gifts, ranked by how many they sent.
	 *
	 * Ranked by sends rather than opens because this answers "who is promoting
	 * us" — whether the recipient followed through is the recipient's decision,
	 * not a measure of the sender. Opens ride along so a sender whose links
	 * nobody ever opens is still visible as such.
	 *
	 * @param string $from_gmt Inclusive lower bound (Y-m-d H:i:s, GMT).
	 * @param string $to_gmt   Inclusive upper bound (Y-m-d H:i:s, GMT).
	 * @param int    $limit    Maximum rows.
	 * @param int[]  $exclude_sender_ids Senders to leave out.
	 * @return array<int,array<string,mixed>>
	 */
	public function top_senders_between( string $from_gmt, string $to_gmt, int $limit = 10, array $exclude_sender_ids = array() ): array {
		global $wpdb;
		$exclude = array_merge( array( -1 ), array_map( 'intval', $exclude_sender_ids ) );
		$rows    = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT
					g.sender_user_id,
					u.user_email,
					COUNT(*) AS sent,
					SUM( CASE WHEN g.redeemed_at IS NOT NULL THEN 1 ELSE 0 END ) AS opened,
					SUM( CASE WHEN g.recipient_email <> '' THEN 1 ELSE 0 END ) AS addressed,
					COUNT( DISTINCT g.post_id ) AS posts
				FROM %i g
				INNER JOIN %i u ON u.ID = g.sender_user_id
				WHERE g.kind = %s AND g.created_at BETWEEN %s AND %s
				  AND g.sender_user_id NOT IN (" . implode( ',', array_fill( 0, count( $exclude ), '%d' ) ) . ')
				GROUP BY g.sender_user_id, u.user_email
				ORDER BY sent DESC, opened DESC, g.sender_user_id ASC
				LIMIT %d',
				...array_merge( array( $this->table(), $wpdb->users, self::KIND_SUBSCRIBER, $from_gmt, $to_gmt ), $exclude, array( max( 1, $limit ) ) )
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Every gift in a range, one row each, for export.
	 *
	 * Joined to the sender rather than returning a bare user id, because the
	 * file is meant to be opened in a spreadsheet by someone who has no way to
	 * look an id up.
	 *
	 * @param string $from_gmt Inclusive lower bound (Y-m-d H:i:s, GMT).
	 * @param string $to_gmt   Inclusive upper bound (Y-m-d H:i:s, GMT).
	 * @param int    $limit    Safety ceiling on rows.
	 * @return array<int,array<string,mixed>>
	 */
	public function details_between( string $from_gmt, string $to_gmt, int $limit = 5000 ): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT
					g.created_at,
					g.sender_user_id,
					u.user_email AS sender_email,
					u.display_name AS sender_name,
					g.recipient_email,
					g.post_id,
					g.status,
					g.redeemed_at
				FROM %i g
				LEFT JOIN %i u ON u.ID = g.sender_user_id
				WHERE g.kind = %s AND g.created_at BETWEEN %s AND %s
				ORDER BY g.created_at DESC, g.id DESC
				LIMIT %d',
				$this->table(),
				$wpdb->users,
				self::KIND_SUBSCRIBER,
				$from_gmt,
				$to_gmt,
				max( 1, $limit )
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}
}
