<?php
/**
 * Dashboard stats — KPIs and chart series.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Insights;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value, WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Custom plugin tables and reporting queries intentionally use wpdb with sanitized values.

use PaywallProjectAccess\ArticleGifts\ArticleGiftRepository;
use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Subscriptions\TransactionRepository;

/**
 * Dashboard stats — KPIs and chart series.
 *
 * @package PaywallProjectAccess
 */
final class DashboardStats {

	/**
	 * Gift repository, resolved lazily so existing callers that construct this
	 * class with only a transaction repository keep working.
	 *
	 * @var ArticleGiftRepository
	 */
	private readonly ArticleGiftRepository $article_gifts;

	/**
	 * Constructor.
	 *
	 * @param TransactionRepository      $transactions  Transaction repository.
	 * @param ArticleGiftRepository|null $article_gifts Gift repository.
	 */
	public function __construct(
		private readonly TransactionRepository $transactions,
		?ArticleGiftRepository $article_gifts = null
	) {
		$this->article_gifts = $article_gifts ?? new ArticleGiftRepository();
	}

	/**
	 * Gift-article activity for a date range, as a cohort of links sent in it.
	 *
	 * @param string $from Start date (Y-m-d).
	 * @param string $to   End date (Y-m-d).
	 * @param int[]  $exclude_sender_ids Senders to leave out.
	 * @return array{sent:int,opened:int,revoked:int,senders:int,posts:int,open_rate:float}
	 */
	public function article_gifts( string $from, string $to, array $exclude_sender_ids = array() ): array {
		return $this->with_open_rate(
			$this->article_gifts->stats_between( $from . ' 00:00:00', $to . ' 23:59:59', $exclude_sender_ids )
		);
	}

	/**
	 * Staff share link activity for a date range: links created in it, and how
	 * many readers those links let in.
	 *
	 * @param string $from Start date (Y-m-d).
	 * @param string $to   End date (Y-m-d).
	 * @return array{created:int,opens:int}
	 */
	public function staff_shares( string $from, string $to ): array {
		return $this->article_gifts->staff_stats_between( $from . ' 00:00:00', $to . ' 23:59:59' );
	}

	/**
	 * Gift-article activity over a trailing window, for the dashboard snapshot.
	 *
	 * @param int $days Days to look back.
	 * @return array{sent:int,opened:int,revoked:int,senders:int,posts:int,open_rate:float}
	 */
	public function article_gifts_recent( int $days = 30 ): array {
		return $this->with_open_rate(
			$this->article_gifts->stats_between(
				$this->range_start_datetime( $days ),
				gmdate( 'Y-m-d H:i:s' )
			)
		);
	}

	/**
	 * Most-gifted content for a date range.
	 *
	 * @param string $from  Start date (Y-m-d).
	 * @param string $to    End date (Y-m-d).
	 * @param int    $limit Maximum rows.
	 * @param int[]  $exclude_sender_ids Senders to leave out.
	 * @return array<int,array{post_id:int,sent:int,opened:int}>
	 */
	public function top_gifted_content( string $from, string $to, int $limit = 10, array $exclude_sender_ids = array() ): array {
		return $this->article_gifts->top_posts_between( $from . ' 00:00:00', $to . ' 23:59:59', $limit, $exclude_sender_ids );
	}

	/**
	 * Who sent gifts in a date range, most active first.
	 *
	 * @param string $from  Start date (Y-m-d).
	 * @param string $to    End date (Y-m-d).
	 * @param int    $limit Maximum rows.
	 * @param int[]  $exclude_sender_ids Senders to leave out.
	 * @return array<int,array<string,mixed>>
	 */
	public function top_gift_senders( string $from, string $to, int $limit = 10, array $exclude_sender_ids = array() ): array {
		return $this->article_gifts->top_senders_between( $from . ' 00:00:00', $to . ' 23:59:59', $limit, $exclude_sender_ids );
	}

	/**
	 * Every gift in a date range, one row each.
	 *
	 * @param string $from  Start date (Y-m-d).
	 * @param string $to    End date (Y-m-d).
	 * @param int    $limit Safety ceiling on rows.
	 * @return array<int,array<string,mixed>>
	 */
	public function gift_details( string $from, string $to, int $limit = 5000 ): array {
		return $this->article_gifts->details_between( $from . ' 00:00:00', $to . ' 23:59:59', $limit );
	}

	/**
	 * Most-gifted content over a trailing window.
	 *
	 * @param int $limit Maximum rows.
	 * @param int $days  Days to look back.
	 * @return array<int,array{post_id:int,sent:int,opened:int}>
	 */
	public function top_gifted_content_recent( int $limit = 10, int $days = 30 ): array {
		return $this->article_gifts->top_posts_between(
			$this->range_start_datetime( $days ),
			gmdate( 'Y-m-d H:i:s' ),
			$limit
		);
	}

	/**
	 * Add the share of a gift cohort that was opened.
	 *
	 * @param array<string,int> $stats Raw counts.
	 * @return array<string,mixed> Counts plus open_rate.
	 */
	private function with_open_rate( array $stats ): array {
		$sent               = (int) ( $stats['sent'] ?? 0 );
		$stats['open_rate'] = $sent > 0 ? round( (int) ( $stats['opened'] ?? 0 ) / $sent, 4 ) : 0.0;
		return $stats;
	}

	/**
	 * Get key performance indicators.
	 *
	 * @return array KPI data.
	 */
	public function kpis(): array {
		global $wpdb;

		$active       = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(DISTINCT user_id) FROM %i WHERE meta_key = %s AND meta_value = %s',
				$wpdb->usermeta,
				Subscriber::META_STATUS,
				Subscriber::STATUS_ACTIVE
			)
		);
		$past_due     = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(DISTINCT user_id) FROM %i WHERE meta_key = %s AND meta_value = %s',
				$wpdb->usermeta,
				Subscriber::META_STATUS,
				Subscriber::STATUS_PAST_DUE
			)
		);
		$canceled_30d = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE type = %s AND payload LIKE %s AND created_at >= %s',
				$wpdb->prefix . 'ppaccess_event_log',
				AnalyticsEventTypes::SUBSCRIBER_STATUS_CHANGED,
				// Match the destination status only. A bare %canceled% also
				// matched the "from" side, counting every reactivation of a
				// cancelled subscriber as a fresh cancellation.
				'%"to":"canceled"%',
				gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS )
			)
		);
		$mrr = (float) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COALESCE(SUM(amount - amount_refunded), 0) FROM %i WHERE status IN (%s, %s) AND gateway = %s AND gateway_txn_id IS NOT NULL AND gateway_txn_id != '' AND created_at >= %s AND status != 'refunded'",
				$wpdb->prefix . 'ppaccess_transactions',
				'succeeded',
				'partially_refunded',
				'stripe',
				gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS )
			)
		);
		return array(
			'mrr'          => $mrr,
			'active'       => $active,
			'past_due'     => $past_due,
			'canceled_30d' => $canceled_30d,
			'churn_rate'   => $active > 0 ? round( $canceled_30d / max( 1, $active ), 4 ) : 0,
		);
	}

	/**
	 * Today vs yesterday revenue + new subscriber deltas, plus a 7-day spark series.
	 * Drives the Dashboard "right now" view.
	 */
	public function today_snapshot(): array {
		global $wpdb;

		$today_start     = gmdate( 'Y-m-d 00:00:00', time() );
		$yesterday_start = gmdate( 'Y-m-d 00:00:00', time() - DAY_IN_SECONDS );
		$yesterday_end   = gmdate( 'Y-m-d 23:59:59', time() - DAY_IN_SECONDS );

		$revenue_today     = (float) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COALESCE(SUM(amount - amount_refunded), 0) FROM %i WHERE status IN (%s, %s) AND gateway = %s AND gateway_txn_id IS NOT NULL AND gateway_txn_id != '' AND created_at >= %s AND status != 'refunded'",
				$wpdb->prefix . 'ppaccess_transactions',
				'succeeded',
				'partially_refunded',
				'stripe',
				$today_start
			)
		);
		$revenue_yesterday = (float) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COALESCE(SUM(amount - amount_refunded), 0) FROM %i WHERE status IN (%s, %s) AND gateway = %s AND gateway_txn_id IS NOT NULL AND gateway_txn_id != '' AND created_at BETWEEN %s AND %s AND status != 'refunded'",
				$wpdb->prefix . 'ppaccess_transactions',
				'succeeded',
				'partially_refunded',
				'stripe',
				$yesterday_start,
				$yesterday_end
			)
		);

		$new_today     = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE user_registered >= %s',
				$wpdb->users,
				$today_start
			)
		);
		$new_yesterday = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE user_registered BETWEEN %s AND %s',
				$wpdb->users,
				$yesterday_start,
				$yesterday_end
			)
		);

		return array(
			'revenue_today'     => $revenue_today,
			'revenue_yesterday' => $revenue_yesterday,
			'new_today'         => $new_today,
			'new_yesterday'     => $new_yesterday,
			'spark'             => $this->revenue_series( 7 ),
		);
	}

	/**
	 * Get revenue series data.
	 *
	 * @param int $days Number of days to include.
	 * @return array Revenue series data.
	 */
	public function revenue_series( int $days = 90 ): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DATE(created_at) AS day, SUM(amount - amount_refunded) AS total FROM %i WHERE status IN (%s, %s) AND gateway = %s AND gateway_txn_id IS NOT NULL AND gateway_txn_id != '' AND created_at >= %s AND status != 'refunded' GROUP BY DATE(created_at) ORDER BY day ASC",
				$wpdb->prefix . 'ppaccess_transactions',
				'succeeded',
				'partially_refunded',
				'stripe',
				gmdate( 'Y-m-d', time() - $days * DAY_IN_SECONDS )
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Get dashboard revenue series data.
	 *
	 * @param int $days Number of days to include.
	 * @return array Dashboard revenue series data.
	 */
	public function dashboard_revenue_series( int $days = 30 ): array {
		global $wpdb;
		$from = $this->range_start_datetime( $days );
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DATE(created_at) AS day, COALESCE(SUM(amount - amount_refunded), 0) AS total
				 FROM %i
				 WHERE status IN (%s, %s) AND gateway = %s AND gateway_txn_id IS NOT NULL AND gateway_txn_id != '' AND created_at >= %s AND status != 'refunded'
				 GROUP BY DATE(created_at)",
				$wpdb->prefix . 'ppaccess_transactions',
				'succeeded',
				'partially_refunded',
				'stripe',
				$from
			),
			ARRAY_A
		);
		return $this->zero_fill_series( $rows, $days, 'total' );
	}

	/**
	 * Get signup series data.
	 *
	 * @param int $days Number of days to include.
	 * @return array Signup series data with free, paid, and conversions.
	 */
	public function signup_series( int $days = 30 ): array {
		global $wpdb;
		$from = $this->range_start_datetime( $days );

		// Free signups: registered this period, never had a successful payment (regardless of gateway_txn_id).
		$free_rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT DATE(u.user_registered) AS day, COUNT(DISTINCT u.ID) AS total
				 FROM %i u
				 INNER JOIN %i sm ON sm.user_id = u.ID AND sm.meta_key = %s AND sm.meta_value IN (%s, %s, %s)
				 WHERE u.user_registered >= %s
				 AND u.ID NOT IN (
				     SELECT DISTINCT user_id
				     FROM %i
				     WHERE status IN (%s, %s) AND amount > 0 AND user_id > 0
				 )
				 GROUP BY DATE(u.user_registered)',
				$wpdb->users,
				$wpdb->usermeta,
				Subscriber::META_STATUS,
				Subscriber::STATUS_ACTIVE,
				Subscriber::STATUS_TRIALING,
				Subscriber::STATUS_PENDING_CANCEL,
				$from,
				$wpdb->prefix . 'ppaccess_transactions',
				'succeeded',
				'partially_refunded'
			),
			ARRAY_A
		);

		// Paid signups: first transaction was in this period AND never had free payment type.
		$paid_rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DATE(first_txn.created_at) AS day, COUNT(DISTINCT first_txn.user_id) AS total
				 FROM (
				     SELECT user_id, MIN(created_at) AS created_at
				     FROM %i
				     WHERE status IN (%s, %s) AND amount > 0 AND gateway_txn_id IS NOT NULL AND gateway_txn_id != '' AND user_id > 0
				     GROUP BY user_id
				 ) AS first_txn
				 INNER JOIN %i u ON u.ID = first_txn.user_id
				 INNER JOIN %i sm ON sm.user_id = u.ID AND sm.meta_key = %s AND sm.meta_value IN (%s, %s, %s)
				 WHERE first_txn.created_at >= %s
				 AND u.ID NOT IN (
				     SELECT user_id FROM %i WHERE meta_key = %s AND meta_value = %s
				 )
				 GROUP BY DATE(first_txn.created_at)",
				$wpdb->prefix . 'ppaccess_transactions',
				'succeeded',
				'partially_refunded',
				$wpdb->users,
				$wpdb->usermeta,
				Subscriber::META_STATUS,
				Subscriber::STATUS_ACTIVE,
				Subscriber::STATUS_TRIALING,
				Subscriber::STATUS_PENDING_CANCEL,
				$from,
				$wpdb->usermeta,
				'_ppaccess_payment_type',
				'free'
			),
			ARRAY_A
		);

		// Conversions: first payment in this period, and they were previously free (payment_type = 'free').
		$conversion_rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DATE(first_txn.created_at) AS day, COUNT(DISTINCT first_txn.user_id) AS total
				 FROM (
				     SELECT user_id, MIN(created_at) AS created_at
				     FROM %i
				     WHERE status IN (%s, %s) AND amount > 0 AND gateway_txn_id IS NOT NULL AND gateway_txn_id != '' AND user_id > 0
				     GROUP BY user_id
				 ) AS first_txn
				 INNER JOIN %i u ON u.ID = first_txn.user_id
				 INNER JOIN %i sm ON sm.user_id = u.ID AND sm.meta_key = %s AND sm.meta_value IN (%s, %s, %s)
				 INNER JOIN %i pm ON pm.user_id = u.ID AND pm.meta_key = %s AND pm.meta_value = %s
				 WHERE first_txn.created_at >= %s
				 GROUP BY DATE(first_txn.created_at)",
				$wpdb->prefix . 'ppaccess_transactions',
				'succeeded',
				'partially_refunded',
				$wpdb->users,
				$wpdb->usermeta,
				Subscriber::META_STATUS,
				Subscriber::STATUS_ACTIVE,
				Subscriber::STATUS_TRIALING,
				Subscriber::STATUS_PENDING_CANCEL,
				$wpdb->usermeta,
				'_ppaccess_payment_type',
				'free',
				$from
			),
			ARRAY_A
		);

		$free        = $this->rows_by_day( $free_rows, 'total', 'int' );
		$paid        = $this->rows_by_day( $paid_rows, 'total', 'int' );
		$conversions = $this->rows_by_day( $conversion_rows, 'total', 'int' );

		$out = array();
		foreach ( $this->day_keys( $days ) as $day ) {
			$out[] = array(
				'day'         => $day,
				'free'        => (int) ( $free[ $day ] ?? 0 ),
				'paid'        => (int) ( $paid[ $day ] ?? 0 ),
				'conversions' => (int) ( $conversions[ $day ] ?? 0 ),
			);
		}
		return $out;
	}

	/**
	 * Get paywall display types data.
	 *
	 * @param int $days Number of days to include.
	 * @return array Paywall display types data.
	 */
	public function paywall_display_types( int $days = 30 ): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT display_type AS type, location AS reason, COUNT(*) AS displays
					 FROM %i
					 WHERE created_at >= %s
					 GROUP BY display_type, location
					 ORDER BY displays DESC, display_type ASC, location ASC',
				$wpdb->prefix . 'ppaccess_paywall_displays',
				$this->range_start_datetime( $days )
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Get top content by paywall displays.
	 *
	 * @param int $limit Maximum number of results.
	 * @param int $days Number of days to include.
	 * @return array Top content data.
	 */
	public function top_content_by_paywall_displays( int $limit = 10, int $days = 30 ): array {
		global $wpdb;
		$conversions = $this->content_conversion_counts( $days, 'all' );
		$rows        = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT post_id, COUNT(*) AS displays
					 FROM %i
				 WHERE post_id IS NOT NULL AND post_id > 0 AND created_at >= %s
				 GROUP BY post_id
				 ORDER BY displays DESC, post_id DESC
				 LIMIT %d',
				$wpdb->prefix . 'ppaccess_paywall_displays',
				$this->range_start_datetime( $days ),
				$limit
			),
			ARRAY_A
		);
		if ( ! is_array( $rows ) ) {
			return array();
		}
		foreach ( $rows as &$row ) {
			$display_count      = max( 0, (int) $row['displays'] );
			$conversion_count   = (int) ( $conversions[ (int) $row['post_id'] ] ?? 0 );
			$row['conversions'] = $conversion_count;
			$row['rate']        = $display_count > 0 ? round( $conversion_count / $display_count, 4 ) : 0.0;
		}
		unset( $row );
		return $rows;
	}

	/**
	 * Paywall displays grouped by type for a date range.
	 *
	 * @param string $from Start date (Y-m-d).
	 * @param string $to   End date (Y-m-d).
	 * @return array<int,array<string,mixed>>
	 */
	public function paywall_display_types_range( string $from, string $to ): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT display_type AS type, COUNT(*) AS displays
					 FROM %i
					 WHERE created_at BETWEEN %s AND %s
					 GROUP BY display_type
					 ORDER BY displays DESC, display_type ASC',
				$wpdb->prefix . 'ppaccess_paywall_displays',
				$from . ' 00:00:00',
				$to . ' 23:59:59'
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Content ranked by paywall displays for a date range, with the conversions
	 * and conversion rate attributed to each post.
	 *
	 * @param string $from  Start date (Y-m-d).
	 * @param string $to    End date (Y-m-d).
	 * @param int    $limit Maximum rows.
	 * @return array<int,array<string,mixed>>
	 */
	public function top_content_by_paywall_displays_range( string $from, string $to, int $limit = 10 ): array {
		global $wpdb;
		$conversions = $this->content_conversion_counts_range( $from, $to, 'all' );
		$rows        = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT post_id, COUNT(*) AS displays
					 FROM %i
				 WHERE post_id IS NOT NULL AND post_id > 0 AND created_at BETWEEN %s AND %s
				 GROUP BY post_id
				 ORDER BY displays DESC, post_id DESC
				 LIMIT %d',
				$wpdb->prefix . 'ppaccess_paywall_displays',
				$from . ' 00:00:00',
				$to . ' 23:59:59',
				max( 1, $limit )
			),
			ARRAY_A
		);
		if ( ! is_array( $rows ) ) {
			return array();
		}
		foreach ( $rows as &$row ) {
			$display_count      = max( 0, (int) $row['displays'] );
			$conversion_count   = (int) ( $conversions[ (int) $row['post_id'] ] ?? 0 );
			$row['conversions'] = $conversion_count;
			$row['rate']        = $display_count > 0 ? round( $conversion_count / $display_count, 4 ) : 0.0;
		}
		unset( $row );
		return $rows;
	}

	/**
	 * Content ranked by paid conversions over a trailing window.
	 *
	 * @param int $limit Maximum rows.
	 * @param int $days Days to look back.
	 * @return array Top content data.
	 */
	public function top_content_by_paid_conversions( int $limit = 10, int $days = 30 ): array {
		return $this->conversion_rows_from_counts( $this->content_conversion_counts( $days, 'paid' ), $limit );
	}

	/**
	 * Get top content by free conversions.
	 *
	 * @param int $limit Maximum number of results.
	 * @param int $days Number of days to include.
	 * @return array Top content data.
	 */
	public function top_content_by_free_conversions( int $limit = 10, int $days = 30 ): array {
		return $this->conversion_rows_from_counts( $this->content_conversion_counts( $days, 'free' ), $limit );
	}

	/**
	 * Get active subscriptions by level.
	 *
	 * @param int $limit Maximum number of results.
	 * @return array Active subscriptions data.
	 */
	public function active_subscriptions_by_level( int $limit = 10 ): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT l.id, l.name, COUNT(DISTINCT sm.user_id) AS active
				 FROM %i l
				 LEFT JOIN %i lm ON lm.meta_key = %s AND CAST(lm.meta_value AS UNSIGNED) = l.id
				 LEFT JOIN %i sm ON sm.user_id = lm.user_id AND sm.meta_key = %s AND sm.meta_value IN (%s, %s)
				 WHERE l.status = %s
				 GROUP BY l.id, l.name, l.position
				 ORDER BY l.position ASC, l.name ASC
				 LIMIT %d',
				$wpdb->prefix . 'ppaccess_levels',
				$wpdb->usermeta,
				Subscriber::META_LEVEL_ID,
				$wpdb->usermeta,
				Subscriber::META_STATUS,
				Subscriber::STATUS_ACTIVE,
				Subscriber::STATUS_PENDING_CANCEL,
				'active',
				$limit
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Readers worth chasing: registered, never paid, and repeatedly hitting the
	 * paywall.
	 *
	 * "Never paid" uses the same test the free/paid signup split already uses —
	 * no succeeded transaction above zero — so a warm lead here means the same
	 * thing as a free signup elsewhere on the page.
	 *
	 * Ranked by a recency-weighted count of paywall hits: each hit is worth
	 * 7 / (7 + days_ago), so today's hit scores 1.0, one from a week ago 0.5,
	 * and one from three weeks ago 0.25. Someone who read three articles
	 * yesterday outranks someone who read five a month ago and has not been
	 * back — which is the difference between a lead and a lapsed browser.
	 *
	 * @param string $from  Start date (Y-m-d).
	 * @param string $to    End date (Y-m-d).
	 * @param int    $limit  Maximum rows.
	 * @param int    $offset Rows to skip.
	 * @param int[]  $exclude_user_ids Readers to leave out.
	 * @return array<int,array<string,mixed>> Leads, strongest first.
	 */
	public function warm_leads( string $from, string $to, int $limit = 25, int $offset = 0, array $exclude_user_ids = array() ): array {
		global $wpdb;
		$exclude = array_merge( array( 0 ), array_map( 'intval', $exclude_user_ids ) );
		$rows    = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT
					d.user_id,
					u.user_email,
					u.user_registered,
					COUNT(*) AS hits,
					COUNT(DISTINCT DATE(d.created_at)) AS active_days,
					MAX(d.created_at) AS last_seen,
					ROUND( SUM( 7 / ( 7 + DATEDIFF( UTC_TIMESTAMP(), d.created_at ) ) ), 2 ) AS score
				 FROM %i d
				 INNER JOIN %i u ON u.ID = d.user_id
				 WHERE d.user_id IS NOT NULL AND d.user_id > 0
				   AND d.created_at BETWEEN %s AND %s
				   AND u.ID NOT IN (
				       SELECT user_id FROM %i
				       WHERE status IN (%s, %s) AND amount > 0 AND user_id > 0
				   )
				   AND d.user_id NOT IN (' . implode( ',', array_fill( 0, count( $exclude ), '%d' ) ) . ')
				 GROUP BY d.user_id, u.user_email, u.user_registered
				 ORDER BY score DESC, hits DESC, d.user_id ASC
				 LIMIT %d OFFSET %d',
				...array_merge(
					array( $wpdb->prefix . 'ppaccess_paywall_displays', $wpdb->users, $from . ' 00:00:00', $to . ' 23:59:59', $wpdb->prefix . 'ppaccess_transactions', 'succeeded', 'partially_refunded' ),
					$exclude,
					array( max( 1, $limit ), max( 0, $offset ) )
				)
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Paying subscribers who have stopped showing up.
	 *
	 * The counterpart to warm leads: someone already paying who has not read
	 * anything for a while is the cheapest churn to prevent, because they have
	 * not cancelled yet. Restricted to levels that cost money — a quiet
	 * free-tier account is not churn, it is a warm lead.
	 *
	 * A subscriber with no stamp at all has not been seen since activity
	 * tracking started. That is a real signal once tracking has outlived the
	 * threshold, and noise before then, which is why callers should check
	 * SubscriberActivity::days_tracked() before showing the result.
	 *
	 * @param int $days  Days of silence before someone counts as quiet.
	 * @param int $limit Maximum rows.
	 * @return array<int,array<string,mixed>> Quietest first.
	 */
	public function quiet_subscribers( int $days = 30, int $limit = 25 ): array {
		global $wpdb;
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - max( 1, $days ) * DAY_IN_SECONDS );
		$rows   = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT
					u.ID AS user_id,
					u.user_email,
					l.name AS level_name,
					seen.meta_value AS last_seen,
					expiry.meta_value AS expires_at
				 FROM %i u
				 INNER JOIN %i st
				     ON st.user_id = u.ID AND st.meta_key = %s AND st.meta_value IN (%s, %s, %s)
				 INNER JOIN %i lv ON lv.user_id = u.ID AND lv.meta_key = %s
				 INNER JOIN %i l ON l.id = lv.meta_value AND l.price > 0
				 LEFT JOIN %i seen ON seen.user_id = u.ID AND seen.meta_key = %s
				 LEFT JOIN %i expiry ON expiry.user_id = u.ID AND expiry.meta_key = %s
				 WHERE seen.meta_value IS NULL OR seen.meta_value < %s
				 ORDER BY ( seen.meta_value IS NULL ) DESC, seen.meta_value ASC, u.ID ASC
				 LIMIT %d',
				$wpdb->users,
				$wpdb->usermeta,
				Subscriber::META_STATUS,
				Subscriber::STATUS_ACTIVE,
				Subscriber::STATUS_TRIALING,
				Subscriber::STATUS_PENDING_CANCEL,
				$wpdb->usermeta,
				Subscriber::META_LEVEL_ID,
				$wpdb->prefix . 'ppaccess_levels',
				$wpdb->usermeta,
				SubscriberActivity::META_LAST_SEEN,
				$wpdb->usermeta,
				Subscriber::META_EXPIRES,
				$cutoff,
				max( 1, $limit )
			),
			ARRAY_A
		);
		if ( ! is_array( $rows ) ) {
			return array();
		}
		foreach ( $rows as &$row ) {
			$seen              = (string) ( $row['last_seen'] ?? '' );
			$seen_ts           = '' !== $seen ? strtotime( $seen . ' UTC' ) : false;
			$row['last_seen']  = $seen;
			$row['days_quiet'] = is_int( $seen_ts ) ? (int) floor( ( time() - $seen_ts ) / DAY_IN_SECONDS ) : null;
			$row['never_seen'] = ! is_int( $seen_ts );
			$row['expires_at'] = (int) ( $row['expires_at'] ?? 0 );
		}
		unset( $row );
		return $rows;
	}

	/**
	 * How many paying subscribers have gone quiet.
	 *
	 * @param int $days Days of silence before someone counts as quiet.
	 * @return int
	 */
	public function quiet_subscribers_count( int $days = 30 ): int {
		global $wpdb;
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - max( 1, $days ) * DAY_IN_SECONDS );
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(DISTINCT u.ID)
				 FROM %i u
				 INNER JOIN %i st
				     ON st.user_id = u.ID AND st.meta_key = %s AND st.meta_value IN (%s, %s, %s)
				 INNER JOIN %i lv ON lv.user_id = u.ID AND lv.meta_key = %s
				 INNER JOIN %i l ON l.id = lv.meta_value AND l.price > 0
				 LEFT JOIN %i seen ON seen.user_id = u.ID AND seen.meta_key = %s
				 WHERE seen.meta_value IS NULL OR seen.meta_value < %s',
				$wpdb->users,
				$wpdb->usermeta,
				Subscriber::META_STATUS,
				Subscriber::STATUS_ACTIVE,
				Subscriber::STATUS_TRIALING,
				Subscriber::STATUS_PENDING_CANCEL,
				$wpdb->usermeta,
				Subscriber::META_LEVEL_ID,
				$wpdb->prefix . 'ppaccess_levels',
				$wpdb->usermeta,
				SubscriberActivity::META_LAST_SEEN,
				$cutoff
			)
		);
	}

	/**
	 * Subscribers whose payment is currently failing, with their latest attempt.
	 *
	 * Scoped to people still sitting at past_due, so anyone whose retry has since
	 * gone through drops off the list on its own — this is a worklist, not a
	 * history. Ordered by most recent failure.
	 *
	 * @param int $limit Maximum rows.
	 * @return array<int,array<string,mixed>> Failures, most recent first.
	 */
	public function missed_payments( int $limit = 25 ): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT t.user_id, t.amount, t.currency, t.created_at, t.metadata, t.gateway_session_id, u.user_email
				 FROM %i t
				 INNER JOIN (
				     SELECT user_id, MAX(id) AS id
				     FROM %i
				     WHERE status = %s AND user_id > 0
				     GROUP BY user_id
				 ) latest ON latest.id = t.id
				 INNER JOIN %i u ON u.ID = t.user_id
				 INNER JOIN %i sm
				     ON sm.user_id = t.user_id AND sm.meta_key = %s AND sm.meta_value = %s
				 ORDER BY t.created_at DESC
				 LIMIT %d',
				$wpdb->prefix . 'ppaccess_transactions',
				$wpdb->prefix . 'ppaccess_transactions',
				'failed',
				$wpdb->users,
				$wpdb->usermeta,
				Subscriber::META_STATUS,
				Subscriber::STATUS_PAST_DUE,
				max( 1, $limit )
			),
			ARRAY_A
		);
		if ( ! is_array( $rows ) ) {
			return array();
		}
		foreach ( $rows as &$row ) {
			$meta                   = json_decode( (string) ( $row['metadata'] ?? '' ), true );
			$meta                   = is_array( $meta ) ? $meta : array();
			$row['attempt_count']   = (int) ( $meta['attempt_count'] ?? 0 );
			$row['next_attempt']    = (int) ( $meta['next_payment_attempt'] ?? 0 );
			$row['failure_message'] = (string) ( $meta['failure_message'] ?? '' );
			$row['invoice_id']      = (string) ( $meta['invoice_id'] ?? $row['gateway_session_id'] ?? '' );
			unset( $row['metadata'] );
		}
		unset( $row );
		return $rows;
	}

	/**
	 * Headline totals for the missed-payment worklist.
	 *
	 * @return array{count:int,amount:float}
	 */
	public function missed_payments_summary(): array {
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT COUNT(*) AS failures, COALESCE(SUM(t.amount), 0) AS amount
				 FROM %i t
				 INNER JOIN (
				     SELECT user_id, MAX(id) AS id
				     FROM %i
				     WHERE status = %s AND user_id > 0
				     GROUP BY user_id
				 ) latest ON latest.id = t.id
				 INNER JOIN %i sm
				     ON sm.user_id = t.user_id AND sm.meta_key = %s AND sm.meta_value = %s',
				$wpdb->prefix . 'ppaccess_transactions',
				$wpdb->prefix . 'ppaccess_transactions',
				'failed',
				$wpdb->usermeta,
				Subscriber::META_STATUS,
				Subscriber::STATUS_PAST_DUE
			),
			ARRAY_A
		);
		return array(
			'count'  => (int) ( $row['failures'] ?? 0 ),
			'amount' => (float) ( $row['amount'] ?? 0 ),
		);
	}

	/**
	 * Get recent subscribers.
	 *
	 * @param int $limit Maximum number of results.
	 * @return array Recent subscribers data.
	 */
	public function recent_subscribers( int $limit = 10 ): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT u.ID, u.user_email, u.user_registered, l.name AS level_name
				 FROM %i u
				 INNER JOIN %i sm ON sm.user_id = u.ID AND sm.meta_key = %s AND sm.meta_value IN (%s, %s)
				 LEFT JOIN %i lm ON lm.user_id = u.ID AND lm.meta_key = %s
				 LEFT JOIN %i l ON l.id = CAST(lm.meta_value AS UNSIGNED)
				 ORDER BY u.user_registered DESC
				 LIMIT %d',
				$wpdb->users,
				$wpdb->usermeta,
				Subscriber::META_STATUS,
				Subscriber::STATUS_ACTIVE,
				Subscriber::STATUS_PENDING_CANCEL,
				$wpdb->usermeta,
				Subscriber::META_LEVEL_ID,
				$wpdb->prefix . 'ppaccess_levels',
				$limit
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * KPI block scoped to a date range. Used by Insights so every tile responds
	 * to the page's date picker.
	 *
	 * @param string $from Start date.
	 * @param string $to End date.
	 * @return array KPI data.
	 */
	public function range_kpis( string $from, string $to ): array {
		global $wpdb;
		$from_datetime = $from . ' 00:00:00';
		$to_datetime   = $to . ' 23:59:59';

		$revenue           = (float) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COALESCE(SUM(amount - amount_refunded), 0) FROM %i WHERE status IN (%s, %s) AND gateway = %s AND gateway_txn_id IS NOT NULL AND gateway_txn_id != '' AND created_at BETWEEN %s AND %s AND status != 'refunded'",
				$wpdb->prefix . 'ppaccess_transactions',
				'succeeded',
				'partially_refunded',
				'stripe',
				$from_datetime,
				$to_datetime
			)
		);
		$transactions      = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i WHERE status IN (%s, %s) AND gateway = %s AND gateway_txn_id IS NOT NULL AND gateway_txn_id != '' AND created_at BETWEEN %s AND %s AND status != 'refunded'",
				$wpdb->prefix . 'ppaccess_transactions',
				'succeeded',
				'partially_refunded',
				'stripe',
				$from_datetime,
				$to_datetime
			)
		);
		$gift_revenue      = $this->transactions->sum_succeeded_by_metadata_source( 'gift_subscription', $from_datetime, $to_datetime );
		$gift_transactions = $this->transactions->count_succeeded_by_metadata_source( 'gift_subscription', $from_datetime, $to_datetime );
		$new_subscribers   = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(DISTINCT u.ID)
				 FROM %i u
				 INNER JOIN %i sm ON sm.user_id = u.ID AND sm.meta_key = %s AND sm.meta_value IN (%s, %s, %s)
				 WHERE u.user_registered BETWEEN %s AND %s',
				$wpdb->users,
				$wpdb->usermeta,
				Subscriber::META_STATUS,
				Subscriber::STATUS_ACTIVE,
				Subscriber::STATUS_TRIALING,
				Subscriber::STATUS_PENDING_CANCEL,
				$from_datetime,
				$to_datetime
			)
		);
		$canceled          = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE type = %s AND payload LIKE %s AND created_at BETWEEN %s AND %s',
				$wpdb->prefix . 'ppaccess_event_log',
				AnalyticsEventTypes::SUBSCRIBER_STATUS_CHANGED,
				// Match the destination status only. A bare %canceled% also
				// matched the "from" side, counting every reactivation of a
				// cancelled subscriber as a fresh cancellation.
				'%"to":"canceled"%',
				$from_datetime,
				$to_datetime
			)
		);
		$active = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(DISTINCT user_id) FROM %i WHERE meta_key = %s AND meta_value = %s',
				$wpdb->usermeta,
				Subscriber::META_STATUS,
				Subscriber::STATUS_ACTIVE
			)
		);

		$arpu = $transactions > 0 ? $revenue / $transactions : 0.0;

		return array(
			'revenue'           => $revenue,
			'transactions'      => $transactions,
			'gift_revenue'      => $gift_revenue,
			'gift_transactions' => $gift_transactions,
			'new_subscribers'   => $new_subscribers,
			'canceled'          => $canceled,
			'active'            => $active,
			'arpu'              => $arpu,
			'churn_rate'        => $active > 0 ? round( $canceled / max( 1, $active ), 4 ) : 0,
		);
	}

	/**
	 * Funnel: paywall views → subscribe attempts → successful transactions.
	 * Subscribe attempts come from the event log; successful conversions from
	 * the transactions table. We deduplicate views by session+post.
	 *
	 * @param string $from Start date.
	 * @param string $to End date.
	 * @return array Funnel data.
	 */
	public function funnel( string $from, string $to ): array {
		global $wpdb;

		$views         = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(DISTINCT session_hash, post_id) FROM %i WHERE created_at BETWEEN %s AND %s',
				$wpdb->prefix . 'ppaccess_paywall_displays',
				$from . ' 00:00:00',
				$to . ' 23:59:59'
			)
		);
		$attempt_types = AnalyticsEventTypes::funnel_attempt_events();
		$attempts      = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE type IN (' . implode( ',', array_fill( 0, count( $attempt_types ), '%s' ) ) . ') AND created_at BETWEEN %s AND %s',
				...array_merge( array( $wpdb->prefix . 'ppaccess_event_log' ), $attempt_types, array( $from . ' 00:00:00', $to . ' 23:59:59' ) )
			)
		);
		$conversions   = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE status IN (%s, %s) AND created_at BETWEEN %s AND %s',
				$wpdb->prefix . 'ppaccess_transactions',
				'succeeded',
				'partially_refunded',
				$from . ' 00:00:00',
				$to . ' 23:59:59'
			)
		);

		return array(
			'views'                => $views,
			'attempts'             => $attempts,
			'conversions'          => $conversions,
			'view_to_attempt_rate' => $views > 0 ? round( $attempts / $views, 4 ) : 0,
			'attempt_to_conv_rate' => $attempts > 0 ? round( $conversions / $attempts, 4 ) : 0,
			'view_to_conv_rate'    => $views > 0 ? round( $conversions / $views, 4 ) : 0,
		);
	}

	/**
	 * Combined revenue + signup daily series for a range.
	 * Returns rows of [day, revenue, free, paid, conversions] with zero-fill for empty days.
	 *
	 * @param string $from Start date.
	 * @param string $to End date.
	 * @return array Range series data.
	 */
	public function range_series( string $from, string $to ): array {
		global $wpdb;
		$from_datetime = $from . ' 00:00:00';
		$to_datetime   = $to . ' 23:59:59';

		// Revenue by day.
		$revenue_rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DATE(created_at) AS day, COALESCE(SUM(amount - amount_refunded), 0) AS total FROM %i WHERE status IN (%s, %s) AND gateway = %s AND gateway_txn_id IS NOT NULL AND gateway_txn_id != '' AND created_at BETWEEN %s AND %s AND status != 'refunded' GROUP BY DATE(created_at)",
				$wpdb->prefix . 'ppaccess_transactions',
				'succeeded',
				'partially_refunded',
				'stripe',
				$from_datetime,
				$to_datetime
			),
			ARRAY_A
		);

		// Free signups: registered this period, never had a payment.
		$free_rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT DATE(u.user_registered) AS day, COUNT(DISTINCT u.ID) AS total
				 FROM %i u
				 INNER JOIN %i sm ON sm.user_id = u.ID AND sm.meta_key = %s AND sm.meta_value IN (%s, %s, %s)
				 WHERE u.user_registered BETWEEN %s AND %s
				 AND u.ID NOT IN (
				     SELECT DISTINCT user_id
				     FROM %i
				     WHERE status IN (%s, %s) AND amount > 0 AND user_id > 0
				 )
				 GROUP BY DATE(u.user_registered)',
				$wpdb->users,
				$wpdb->usermeta,
				Subscriber::META_STATUS,
				Subscriber::STATUS_ACTIVE,
				Subscriber::STATUS_TRIALING,
				Subscriber::STATUS_PENDING_CANCEL,
				$from_datetime,
				$to_datetime,
				$wpdb->prefix . 'ppaccess_transactions',
				'succeeded',
				'partially_refunded'
			),
			ARRAY_A
		);

		// Paid signups: first transaction in period, never had free payment type.
		$paid_rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DATE(first_txn.created_at) AS day, COUNT(DISTINCT first_txn.user_id) AS total
				 FROM (
				     SELECT user_id, MIN(created_at) AS created_at
				     FROM %i
				     WHERE status IN (%s, %s) AND amount > 0 AND gateway_txn_id IS NOT NULL AND gateway_txn_id != '' AND user_id > 0
				     GROUP BY user_id
				 ) AS first_txn
				 INNER JOIN %i u ON u.ID = first_txn.user_id
				 INNER JOIN %i sm ON sm.user_id = u.ID AND sm.meta_key = %s AND sm.meta_value IN (%s, %s, %s)
				 WHERE first_txn.created_at BETWEEN %s AND %s
				 AND u.ID NOT IN (
				     SELECT user_id FROM %i WHERE meta_key = %s AND meta_value = %s
				 )
				 GROUP BY DATE(first_txn.created_at)",
				$wpdb->prefix . 'ppaccess_transactions',
				'succeeded',
				'partially_refunded',
				$wpdb->users,
				$wpdb->usermeta,
				Subscriber::META_STATUS,
				Subscriber::STATUS_ACTIVE,
				Subscriber::STATUS_TRIALING,
				Subscriber::STATUS_PENDING_CANCEL,
				$from_datetime,
				$to_datetime,
				$wpdb->usermeta,
				'_ppaccess_payment_type',
				'free'
			),
			ARRAY_A
		);

		// Conversions: first payment in period, and they were previously free.
		$conversion_rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DATE(first_txn.created_at) AS day, COUNT(DISTINCT first_txn.user_id) AS total
				 FROM (
				     SELECT user_id, MIN(created_at) AS created_at
				     FROM %i
				     WHERE status IN (%s, %s) AND amount > 0 AND gateway_txn_id IS NOT NULL AND gateway_txn_id != '' AND user_id > 0
				     GROUP BY user_id
				 ) AS first_txn
				 INNER JOIN %i u ON u.ID = first_txn.user_id
				 INNER JOIN %i sm ON sm.user_id = u.ID AND sm.meta_key = %s AND sm.meta_value IN (%s, %s, %s)
				 INNER JOIN %i pm ON pm.user_id = u.ID AND pm.meta_key = %s AND pm.meta_value = %s
				 WHERE first_txn.created_at BETWEEN %s AND %s
				 GROUP BY DATE(first_txn.created_at)",
				$wpdb->prefix . 'ppaccess_transactions',
				'succeeded',
				'partially_refunded',
				$wpdb->users,
				$wpdb->usermeta,
				Subscriber::META_STATUS,
				Subscriber::STATUS_ACTIVE,
				Subscriber::STATUS_TRIALING,
				Subscriber::STATUS_PENDING_CANCEL,
				$wpdb->usermeta,
				'_ppaccess_payment_type',
				'free',
				$from_datetime,
				$to_datetime
			),
			ARRAY_A
		);

		$revenue_map = array();
		foreach ( $revenue_rows as $row ) {
			$revenue_map[ $row['day'] ] = (float) $row['total'];
		}
		$free_map       = array();
		$paid_map       = array();
		$conversion_map = array();
		foreach ( $free_rows as $row ) {
			$free_map[ $row['day'] ] = (int) $row['total'];
		}
		foreach ( $paid_rows as $row ) {
			$paid_map[ $row['day'] ] = (int) $row['total'];
		}
		foreach ( $conversion_rows as $row ) {
			$conversion_map[ $row['day'] ] = (int) $row['total'];
		}

		$out     = array();
		$cursor  = strtotime( $from );
		$last_ts = strtotime( $to );
		while ( $cursor && $last_ts && $cursor <= $last_ts ) {
			$key     = gmdate( 'Y-m-d', $cursor );
			$out[]   = array(
				'day'         => $key,
				'revenue'     => (float) ( $revenue_map[ $key ] ?? 0 ),
				'free'        => (int) ( $free_map[ $key ] ?? 0 ),
				'paid'        => (int) ( $paid_map[ $key ] ?? 0 ),
				'conversions' => (int) ( $conversion_map[ $key ] ?? 0 ),
			);
			$cursor += DAY_IN_SECONDS;
		}

		return $out;
	}

	/**
	 * Plan mix for the range: number of successful transactions per level.
	 *
	 * @param string $from Start date.
	 * @param string $to End date.
	 * @return array Plan mix data.
	 */
	public function plan_mix( string $from, string $to ): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT t.level_id, l.name, COUNT(*) AS conversions, COALESCE(SUM(t.amount - t.amount_refunded), 0) AS revenue
				 FROM %i t
				 LEFT JOIN %i l ON l.id = t.level_id
				 WHERE t.status IN (%s, %s) AND t.level_id > 0 AND t.created_at BETWEEN %s AND %s
				 GROUP BY t.level_id
				 ORDER BY conversions DESC',
				$wpdb->prefix . 'ppaccess_transactions',
				$wpdb->prefix . 'ppaccess_levels',
				'succeeded',
				'partially_refunded',
				$from . ' 00:00:00',
				$to . ' 23:59:59'
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Top converting content: per-post free signups and paid conversions in range.
	 *
	 * @param string $from Start date.
	 * @param string $to End date.
	 * @param int    $limit Maximum number of results.
	 * @return array Top converting content data.
	 */
	public function top_converting( string $from, string $to, int $limit = 10 ): array {
		$paid_counts = $this->content_conversion_counts_range( $from, $to, 'paid' );
		$free_counts = $this->content_conversion_counts_range( $from, $to, 'free' );

		$all_ids = array_unique( array_merge( array_keys( $paid_counts ), array_keys( $free_counts ) ) );
		if ( empty( $all_ids ) ) {
			return array();
		}

		$rows = array();
		foreach ( $all_ids as $post_id ) {
			$rows[] = array(
				'post_id'           => (int) $post_id,
				'free_conversions'  => (int) ( $free_counts[ $post_id ] ?? 0 ),
				'paid_conversions'  => (int) ( $paid_counts[ $post_id ] ?? 0 ),
				'total_conversions' => (int) ( $free_counts[ $post_id ] ?? 0 ) + (int) ( $paid_counts[ $post_id ] ?? 0 ),
			);
		}

		usort( $rows, static fn( array $a, array $b ) => $b['total_conversions'] <=> $a['total_conversions'] );
		return array_slice( $rows, 0, $limit );
	}

	/**
	 * Get range start datetime.
	 *
	 * @param int $days Number of days.
	 * @return string Start datetime.
	 */
	private function range_start_datetime( int $days ): string {
		$days = max( 1, $days );
		return gmdate( 'Y-m-d 00:00:00', time() - $days * DAY_IN_SECONDS );
	}

	/**
	 * Get day keys for range.
	 *
	 * @param int $days Number of days.
	 * @return array Day keys.
	 */
	private function day_keys( int $days ): array {
		$days = max( 1, $days );
		$out  = array();
		for ( $i = $days; $i >= 0; $i-- ) {
			$out[] = gmdate( 'Y-m-d', time() - $i * DAY_IN_SECONDS );
		}
		return $out;
	}

	/**
	 * Group rows by day.
	 *
	 * @param array  $rows Data rows.
	 * @param string $value_key Value key.
	 * @param string $type Value type.
	 * @return array Grouped rows.
	 */
	private function rows_by_day( array $rows, string $value_key, string $type = 'float' ): array {
		$map = array();
		foreach ( $rows as $row ) {
			$day = (string) ( $row['day'] ?? '' );
			if ( '' === $day ) {
				continue;
			}
			$value       = $row[ $value_key ] ?? 0;
			$map[ $day ] = 'int' === $type ? (int) $value : (float) $value;
		}
		return $map;
	}

	/**
	 * Zero fill series data.
	 *
	 * @param array  $rows Data rows.
	 * @param int    $days Number of days.
	 * @param string $value_key Value key.
	 * @return array Zero-filled series.
	 */
	private function zero_fill_series( array $rows, int $days, string $value_key ): array {
		$map = $this->rows_by_day( $rows, $value_key );
		$out = array();
		foreach ( $this->day_keys( $days ) as $day ) {
			$out[] = array(
				'day'      => $day,
				$value_key => (float) ( $map[ $day ] ?? 0 ),
			);
		}
		return $out;
	}

	/**
	 * Get content conversion counts in date range.
	 *
	 * @param string $from Start date.
	 * @param string $to End date.
	 * @param string $kind Type of conversions.
	 * @return array Content conversion counts.
	 */
	private function content_conversion_counts_range( string $from, string $to, string $kind ): array {
		global $wpdb;
		$from_dt = $from . ' 00:00:00';
		$to_dt   = $to . ' 23:59:59';
		$counts  = array();

		if ( 'all' === $kind || 'paid' === $kind ) {
			$rows = (array) $wpdb->get_results(
				$wpdb->prepare(
					'SELECT metadata
					 FROM %i
					 WHERE status IN (%s, %s) AND amount > 0 AND created_at BETWEEN %s AND %s',
					$wpdb->prefix . 'ppaccess_transactions',
					'succeeded',
					'partially_refunded',
					$from_dt,
					$to_dt
				),
				ARRAY_A
			);
			foreach ( $rows as $row ) {
				$post_id = $this->source_post_id_from_payload( $row['metadata'] ?? null, 'paid' );
				if ( $post_id > 0 ) {
					$counts[ $post_id ] = (int) ( $counts[ $post_id ] ?? 0 ) + 1;
				}
			}
		}

		if ( 'all' === $kind || 'free' === $kind ) {
			$rows = (array) $wpdb->get_results(
				$wpdb->prepare(
					'SELECT payload
					 FROM %i
					 WHERE type = %s AND created_at BETWEEN %s AND %s',
					$wpdb->prefix . 'ppaccess_event_log',
					AnalyticsEventTypes::FREE_CONVERSION,
					$from_dt,
					$to_dt
				),
				ARRAY_A
			);
			foreach ( $rows as $row ) {
				$post_id = $this->source_post_id_from_payload( $row['payload'] ?? null, 'free' );
				if ( $post_id > 0 ) {
					$counts[ $post_id ] = (int) ( $counts[ $post_id ] ?? 0 ) + 1;
				}
			}
		}

		return $counts;
	}

	/**
	 * Get content conversion counts.
	 *
	 * @param int    $days Number of days.
	 * @param string $kind Type of conversions.
	 * @return array Content conversion counts.
	 */
	private function content_conversion_counts( int $days, string $kind ): array {
		global $wpdb;
		$from   = $this->range_start_datetime( $days );
		$counts = array();

		if ( 'all' === $kind || 'paid' === $kind ) {
			$rows = (array) $wpdb->get_results(
				$wpdb->prepare(
					'SELECT metadata
					 FROM %i
					 WHERE status IN (%s, %s) AND amount > 0 AND created_at >= %s',
					$wpdb->prefix . 'ppaccess_transactions',
					'succeeded',
					'partially_refunded',
					$from
				),
				ARRAY_A
			);
			foreach ( $rows as $row ) {
				$post_id = $this->source_post_id_from_payload( $row['metadata'] ?? null, 'paid' );
				if ( $post_id > 0 ) {
					$counts[ $post_id ] = (int) ( $counts[ $post_id ] ?? 0 ) + 1;
				}
			}
		}

		if ( 'all' === $kind || 'free' === $kind ) {
			$rows = (array) $wpdb->get_results(
				$wpdb->prepare(
					'SELECT payload
					 FROM %i
					 WHERE type = %s AND created_at >= %s',
					$wpdb->prefix . 'ppaccess_event_log',
					AnalyticsEventTypes::FREE_CONVERSION,
					$from
				),
				ARRAY_A
			);
			foreach ( $rows as $row ) {
				$post_id = $this->source_post_id_from_payload( $row['payload'] ?? null, 'free' );
				if ( $post_id > 0 ) {
					$counts[ $post_id ] = (int) ( $counts[ $post_id ] ?? 0 ) + 1;
				}
			}
		}

		return $counts;
	}

	/**
	 * Convert counts to conversion rows.
	 *
	 * @param array $counts Conversion counts.
	 * @param int   $limit Maximum number of results.
	 * @return array Conversion rows.
	 */
	private function conversion_rows_from_counts( array $counts, int $limit ): array {
		arsort( $counts );
		$out = array();
		foreach ( $counts as $post_id => $conversions ) {
			$out[] = array(
				'post_id'     => (int) $post_id,
				'conversions' => (int) $conversions,
			);
			if ( count( $out ) >= $limit ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Extract source post ID from payload.
	 *
	 * @param mixed  $payload Event payload.
	 * @param string $kind Type of conversion.
	 * @return int Source post ID.
	 */
	private function source_post_id_from_payload( $payload, string $kind ): int {
		if ( is_string( $payload ) ) {
			$decoded = json_decode( $payload, true );
			if ( ! is_array( $decoded ) ) {
				return 0;
			}
			$payload = $decoded;
		}
		if ( ! is_array( $payload ) ) {
			return 0;
		}

		if ( 'paid' === $kind && ! $this->payload_is_paid_conversion( $payload ) ) {
			return 0;
		}

		$candidates = array(
			$payload['source_post_id'] ?? null,
			$payload['metadata']['source_post_id'] ?? null,
			$payload['data']['object']['metadata']['source_post_id'] ?? null,
		);
		foreach ( $candidates as $candidate ) {
			$post_id = absint( $candidate );
			if ( $post_id > 0 ) {
				return $post_id;
			}
		}
		return 0;
	}

	/**
	 * Check if payload represents a paid conversion.
	 *
	 * @param array $payload Event payload.
	 * @return bool True if paid conversion.
	 */
	private function payload_is_paid_conversion( array $payload ): bool {
		$source = (string) ( $payload['source'] ?? '' );
		// 'subscription' is the source recorded for both inline and hosted subscription
		// checkouts. 'inline_subscribe'/'hosted_subscribe' are accepted for older rows
		// written before the sources were unified; even older hosted rows carry the raw
		// Stripe session, matched by the 'checkout.session' object fallback below.
		if ( in_array( $source, array( 'subscription', 'inline_subscribe', 'hosted_subscribe', 'one_time' ), true ) ) {
			return true;
		}
		return 'checkout.session' === (string) ( $payload['object'] ?? '' );
	}
}
