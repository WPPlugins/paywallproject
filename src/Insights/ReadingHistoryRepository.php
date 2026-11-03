<?php
/**
 * ReadingHistoryRepository — what a subscriber has read.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Insights;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table queried through wpdb with prepared values.

use PaywallProjectAccess\Database\TableRegistry;
use PaywallProjectAccess\Support\Settings;

/**
 * Reads and writes the per-subscriber article view log.
 *
 * This exists to answer a question a publisher gets asked by a card issuer:
 * did this person actually use the subscription they are charging back? A
 * last-seen date cannot answer it. A dated list of the articles they opened
 * can.
 *
 * @package PaywallProjectAccess\Insights
 */
final class ReadingHistoryRepository {

	/** Setting that switches the recording on. */
	public const SETTING = 'reading_history_enabled';

	/**
	 * Whether the site has switched this on.
	 *
	 * Reads the option directly rather than taking Settings as a dependency:
	 * this class is constructed for the reports too, and they should be able to
	 * show whatever was already collected even after the recording is turned
	 * back off.
	 *
	 * @return bool
	 */
	public function is_enabled(): bool {
		$settings = (array) get_option( Settings::OPTION_KEY, array() );
		return 1 === (int) ( $settings[ self::SETTING ] ?? 0 );
	}

	/**
	 * Get the database table name.
	 *
	 * @return string Table name.
	 */
	private function table(): string {
		global $wpdb;
		return $wpdb->prefix . TableRegistry::READING_HISTORY;
	}

	/**
	 * Record that a subscriber opened an article today.
	 *
	 * Relies on the (user_id, post_id, view_date) unique key: a repeat view the
	 * same day is dropped by the database rather than checked for first, which
	 * keeps this to a single write on the hot path and stays correct when two
	 * requests race.
	 *
	 * @param int    $user_id      Subscriber user id.
	 * @param int    $post_id      Post viewed.
	 * @param string $session_hash Coarse session identifier.
	 * @return void
	 */
	public function record_view( int $user_id, int $post_id, string $session_hash = '' ): void {
		global $wpdb;
		if ( $user_id <= 0 || $post_id <= 0 ) {
			return;
		}
		$now = current_time( 'mysql', true );
		$wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO %i ( user_id, session_hash, post_id, viewed_at, view_date, source )
				 VALUES ( %d, %s, %d, %s, %s, %s )',
				$this->table(),
				$user_id,
				$session_hash,
				$post_id,
				$now,
				substr( $now, 0, 10 ),
				'web'
			)
		);
	}

	/**
	 * A subscriber's recent reading, newest first.
	 *
	 * @param int $user_id Subscriber user id.
	 * @param int $days    How far back to look.
	 * @param int $limit   Maximum rows.
	 * @return array<int,array<string,mixed>>
	 */
	public function recent_for_user( int $user_id, int $days = 90, int $limit = 20 ): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT post_id, viewed_at, view_date
				 FROM %i
				 WHERE user_id = %d AND viewed_at >= %s
				 ORDER BY viewed_at DESC
				 LIMIT %d',
				$this->table(),
				$user_id,
				gmdate( 'Y-m-d H:i:s', time() - max( 1, $days ) * DAY_IN_SECONDS ),
				max( 1, $limit )
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * How many articles a subscriber opened, and on how many separate days.
	 *
	 * The day count is the number that matters in a dispute: reading on twelve
	 * separate days is harder to wave away than twelve views in one sitting.
	 *
	 * @param int $user_id Subscriber user id.
	 * @param int $days    How far back to look.
	 * @return array{views:int,days:int,first:string,last:string}
	 */
	public function summary_for_user( int $user_id, int $days = 90 ): array {
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT COUNT(*) AS views, COUNT(DISTINCT view_date) AS active_days,
				        MIN(viewed_at) AS first_view, MAX(viewed_at) AS last_view
				 FROM %i
				 WHERE user_id = %d AND viewed_at >= %s',
				$this->table(),
				$user_id,
				gmdate( 'Y-m-d H:i:s', time() - max( 1, $days ) * DAY_IN_SECONDS )
			),
			ARRAY_A
		);
		return array(
			'views' => (int) ( $row['views'] ?? 0 ),
			'days'  => (int) ( $row['active_days'] ?? 0 ),
			'first' => (string) ( $row['first_view'] ?? '' ),
			'last'  => (string) ( $row['last_view'] ?? '' ),
		);
	}

	/**
	 * Everything retained for a subscriber, for export.
	 *
	 * @param int $user_id Subscriber user id.
	 * @param int $limit   Safety ceiling on rows.
	 * @return array<int,array<string,mixed>>
	 */
	public function all_for_user( int $user_id, int $limit = 5000 ): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT post_id, viewed_at, view_date
				 FROM %i
				 WHERE user_id = %d
				 ORDER BY viewed_at DESC
				 LIMIT %d',
				$this->table(),
				$user_id,
				max( 1, $limit )
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * One page of a subscriber's history, oldest first, for the privacy
	 * exporter — which walks the whole set in batches and needs a stable order
	 * across calls.
	 *
	 * @param int $user_id Subscriber user id.
	 * @param int $limit   Rows per page.
	 * @param int $offset  Rows to skip.
	 * @return array<int,array<string,mixed>>
	 */
	public function page_for_user( int $user_id, int $limit, int $offset ): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT post_id, viewed_at, view_date
				 FROM %i
				 WHERE user_id = %d
				 ORDER BY id ASC
				 LIMIT %d OFFSET %d',
				$this->table(),
				$user_id,
				max( 1, $limit ),
				max( 0, $offset )
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Delete up to $limit of a subscriber's rows, for the privacy eraser.
	 *
	 * @param int $user_id Subscriber user id.
	 * @param int $limit   Maximum rows to remove in this batch.
	 * @return int Rows removed.
	 */
	public function delete_for_user( int $user_id, int $limit ): int {
		global $wpdb;
		if ( $user_id <= 0 ) {
			return 0;
		}
		return (int) $wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE user_id = %d LIMIT %d',
				$this->table(),
				$user_id,
				max( 1, $limit )
			)
		);
	}

	/**
	 * The most recent article views across all subscribers.
	 *
	 * The site-wide counterpart to a single subscriber's history: it answers
	 * "is anyone actually reading this?" at a glance, which is the question the
	 * aggregate numbers elsewhere on the page never quite settle.
	 *
	 * @param int         $limit Maximum rows.
	 * @param string|null $from  Optional inclusive start date (Y-m-d).
	 * @param string|null $to    Optional inclusive end date (Y-m-d).
	 * @return array<int,array<string,mixed>> Newest first.
	 */
	public function recent_activity( int $limit = 20, ?string $from = null, ?string $to = null ): array {
		global $wpdb;
		if ( null !== $from && null !== $to ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT e.user_id, e.post_id, e.viewed_at, u.user_email
					 FROM %i e
					 INNER JOIN %i u ON u.ID = e.user_id
					 WHERE e.user_id IS NOT NULL AND e.user_id > 0
					   AND e.viewed_at BETWEEN %s AND %s
					 ORDER BY e.viewed_at DESC
					 LIMIT %d',
					$this->table(),
					$wpdb->users,
					$from . ' 00:00:00',
					$to . ' 23:59:59',
					max( 1, $limit )
				),
				ARRAY_A
			);
		} else {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT e.user_id, e.post_id, e.viewed_at, u.user_email
					 FROM %i e
					 INNER JOIN %i u ON u.ID = e.user_id
					 WHERE e.user_id IS NOT NULL AND e.user_id > 0
					 ORDER BY e.viewed_at DESC
					 LIMIT %d',
					$this->table(),
					$wpdb->users,
					max( 1, $limit )
				),
				ARRAY_A
			);
		}
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Headline reading numbers for a period.
	 *
	 * @param string $from Start date (Y-m-d).
	 * @param string $to   End date (Y-m-d).
	 * @return array{views:int,readers:int,posts:int}
	 */
	public function activity_summary( string $from, string $to ): array {
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT COUNT(*) AS views,
				        COUNT(DISTINCT user_id) AS readers,
				        COUNT(DISTINCT post_id) AS posts
				 FROM %i
				 WHERE user_id IS NOT NULL AND user_id > 0 AND viewed_at BETWEEN %s AND %s',
				$this->table(),
				$from . ' 00:00:00',
				$to . ' 23:59:59'
			),
			ARRAY_A
		);
		return array(
			'views'   => (int) ( $row['views'] ?? 0 ),
			'readers' => (int) ( $row['readers'] ?? 0 ),
			'posts'   => (int) ( $row['posts'] ?? 0 ),
		);
	}

	/**
	 * The readers who opened the most articles in a period.
	 *
	 * Ranked by distinct days first, then volume. Someone who came back on
	 * fifteen separate days is more engaged than someone who binged thirty
	 * articles one afternoon and never returned, and the day count is also the
	 * harder number to inflate — either by a script or by one long session.
	 *
	 * @param string $from  Start date (Y-m-d).
	 * @param string $to    End date (Y-m-d).
	 * @param int    $limit Maximum rows.
	 * @return array<int,array<string,mixed>>
	 */
	public function top_readers( string $from, string $to, int $limit = 10 ): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT e.user_id, u.user_email,
				        COUNT(*) AS views,
				        COUNT(DISTINCT e.view_date) AS active_days,
				        MAX(e.viewed_at) AS last_seen
				 FROM %i e
				 INNER JOIN %i u ON u.ID = e.user_id
				 WHERE e.user_id IS NOT NULL AND e.user_id > 0
				   AND e.viewed_at BETWEEN %s AND %s
				 GROUP BY e.user_id, u.user_email
				 ORDER BY active_days DESC, views DESC, e.user_id ASC
				 LIMIT %d',
				$this->table(),
				$wpdb->users,
				$from . ' 00:00:00',
				$to . ' 23:59:59',
				max( 1, $limit )
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * One page of recorded views in a period, newest first.
	 *
	 * @param string $from             Start date (Y-m-d).
	 * @param string $to               End date (Y-m-d).
	 * @param int    $limit            Rows per page.
	 * @param int    $offset           Rows to skip.
	 * @param int[]  $exclude_user_ids Readers to leave out.
	 * @return array<int,array<string,mixed>>
	 */
	public function activity_page( string $from, string $to, int $limit, int $offset, array $exclude_user_ids = array() ): array {
		global $wpdb;
		$exclude = array_merge( array( 0 ), array_map( 'intval', $exclude_user_ids ) );
		$rows    = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT e.user_id, e.post_id, e.viewed_at, u.user_email
				 FROM %i e
				 INNER JOIN %i u ON u.ID = e.user_id
				 WHERE e.viewed_at BETWEEN %s AND %s
				   AND e.user_id NOT IN (' . implode( ',', array_fill( 0, count( $exclude ), '%d' ) ) . ')
				 ORDER BY e.viewed_at DESC, e.id DESC
				 LIMIT %d OFFSET %d',
				...array_merge(
					array( $this->table(), $wpdb->users, $from . ' 00:00:00', $to . ' 23:59:59' ),
					$exclude,
					array( max( 1, $limit ), max( 0, $offset ) )
				)
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Every recorded view in a period, for export.
	 *
	 * @param string $from  Start date (Y-m-d).
	 * @param string $to    End date (Y-m-d).
	 * @param int    $limit Safety ceiling on rows.
	 * @return array<int,array<string,mixed>>
	 */
	public function activity_between( string $from, string $to, int $limit = 20000 ): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT e.user_id, e.post_id, e.viewed_at, u.user_email
				 FROM %i e
				 INNER JOIN %i u ON u.ID = e.user_id
				 WHERE e.user_id IS NOT NULL AND e.user_id > 0
				   AND e.viewed_at BETWEEN %s AND %s
				 ORDER BY e.viewed_at DESC
				 LIMIT %d',
				$this->table(),
				$wpdb->users,
				$from . ' 00:00:00',
				$to . ' 23:59:59',
				max( 1, $limit )
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}
}
