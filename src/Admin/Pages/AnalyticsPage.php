<?php
/**
 * Analytics page — date range, funnel, churn, plan mix, worklists, top content.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\Pages;

use PaywallProjectAccess\ArticleGifts\ArticleGiftService;
use PaywallProjectAccess\Insights\DashboardStats;
use PaywallProjectAccess\Database\DatabasePruner;
use PaywallProjectAccess\Insights\ReadingHistoryRepository;
use PaywallProjectAccess\Insights\SubscriberActivity;
use PaywallProjectAccess\Support\CurrencyFormatter;

/**
 * Analytics admin page.
 *
 * @package PaywallProjectAccess
 */
final class AnalyticsPage extends BasePage {

	/**
	 * The page slug.
	 *
	 * @var string
	 */
	protected string $slug = 'ppaccess-analytics';

	/**
	 * The page title.
	 *
	 * @var string
	 */
	protected string $title = 'Analytics';

	/**
	 * The page intro text.
	 *
	 * @var string
	 */
	protected string $intro = 'Revenue, funnel, churn, plan mix, paywall displays, and top content over a date range.';

	private const PRESETS = array(
		'7'  => 'Last 7 days',
		'30' => 'Last 30 days',
		'90' => 'Last 90 days',
	);

	/** Selectable silence thresholds for the quiet-subscriber report, in days. */
	private const QUIET_PRESETS = array( 14, 30, 60, 90 );

	/**
	 * Renders the page content.
	 *
	 * @return void
	 */
	protected function render_content(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only display parameters (view, filter, paging); no state change.
		$preset = isset( $_GET['range'] ) ? sanitize_key( wp_unslash( (string) $_GET['range'] ) ) : '90';
		$from   = isset( $_GET['from'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['from'] ) ) : '';
		$to     = isset( $_GET['to'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['to'] ) ) : '';
		// phpcs:enable

		if ( '' === $from || '' === $to ) {
			$days = isset( self::PRESETS[ $preset ] ) ? (int) $preset : 90;
			$from = gmdate( 'Y-m-d', time() - $days * DAY_IN_SECONDS );
			$to   = gmdate( 'Y-m-d', time() );
		}

		/** @var DashboardStats $stats */
		$stats = $this->container->get( DashboardStats::class );
		/** @var CurrencyFormatter $currency_formatter */
		$currency_formatter = $this->container->get( CurrencyFormatter::class );

		$kpis   = $stats->range_kpis( $from, $to );
		$funnel = $stats->funnel( $from, $to );
		$series = $stats->range_series( $from, $to );
		$plans  = $stats->plan_mix( $from, $to );
		$top    = $stats->top_converting( $from, $to, 20 );

		// Two worklists rather than measurements: who to chase before they
		// churn, and who to chase before they subscribe.
		$missed         = $stats->missed_payments( 25 );
		$missed_summary = $stats->missed_payments_summary();
		$leads          = $stats->warm_leads( $from, $to, 25 );

		// Silence threshold is a property of the question, not of the date range,
		// so it gets its own control rather than following the range picker.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only report control.
		$quiet_days   = isset( $_GET['quiet_days'] ) ? absint( wp_unslash( $_GET['quiet_days'] ) ) : 30;
		$quiet_days   = in_array( $quiet_days, self::QUIET_PRESETS, true ) ? $quiet_days : 30;
		$days_tracked = SubscriberActivity::days_tracked();
		$quiet_ready  = $days_tracked >= $quiet_days;
		$quiet_subs   = $quiet_ready ? $stats->quiet_subscribers( $quiet_days, 25 ) : array();
		$quiet_count  = $quiet_ready ? $stats->quiet_subscribers_count( $quiet_days ) : 0;

		// Gift reporting only appears once the feature is switched on somewhere,
		// or where there is history to show — otherwise it is a row of zeroes on
		// every site that never uses it.
		/** @var ArticleGiftService $gift_service */
		$gift_service = $this->container->get( ArticleGiftService::class );
		$gift_stats   = $stats->article_gifts( $from, $to );
		$show_gifts   = $gift_stats['sent'] > 0 || $gift_service->any_level_offers_gifts();
		$top_gifted   = $show_gifts ? $stats->top_gifted_content( $from, $to, 20 ) : array();
		$gift_senders = $show_gifts ? $stats->top_gift_senders( $from, $to, 20 ) : array();
		// Staff share links are counted on their own, never as subscriber gifts.
		$staff_shares = $stats->staff_shares( $from, $to );

		// Brought over from the Dashboard, which shows the same things on a fixed
		// 30-day window. Here they follow the selected range. The last two are not
		// time-based, so they read the same on both pages by definition.
		$display_types   = $stats->paywall_display_types_range( $from, $to );
		$display_content = $stats->top_content_by_paywall_displays_range( $from, $to, 20 );
		$active_levels   = $stats->active_subscriptions_by_level( 20 );
		$recent_subs     = $stats->recent_subscribers( 10 );

		/** @var ReadingHistoryRepository $reading */
		$reading          = $this->container->get( ReadingHistoryRepository::class );
		$activity         = $reading->recent_activity( 25, $from, $to );
		$activity_summary = $reading->activity_summary( $from, $to );
		$top_readers      = $reading->top_readers( $from, $to, 10 );
		$view_retention   = DatabasePruner::view_retention_days();
		?>
		<form method="get" class="ppaccess-card" style="padding:14px 16px;display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-bottom:16px">
			<input type="hidden" name="page" value="<?php echo esc_attr( $this->slug ); ?>">
			<label style="display:flex;align-items:center;gap:6px;font-weight:500"><?php esc_html_e( 'Range', 'paywallproject' ); ?>
				<select name="range" data-ppaccess-analytics-preset>
					<?php foreach ( self::PRESETS as $val => $label ) : ?>
						<option value="<?php echo esc_attr( $val ); ?>" <?php selected( $preset, $val ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
			<label style="display:flex;align-items:center;gap:6px"><?php esc_html_e( 'From', 'paywallproject' ); ?>
				<input type="date" name="from" value="<?php echo esc_attr( $from ); ?>">
			</label>
			<label style="display:flex;align-items:center;gap:6px"><?php esc_html_e( 'To', 'paywallproject' ); ?>
				<input type="date" name="to" value="<?php echo esc_attr( $to ); ?>">
			</label>
			<button type="submit" class="button button-secondary"><?php esc_html_e( 'Apply', 'paywallproject' ); ?></button>
			<span class="ppaccess-muted" style="margin-left:auto;font-size:12px">
			<?php
				printf(
					/* translators: 1: from date, 2: to date */
					esc_html__( 'Showing %1$s — %2$s', 'paywallproject' ),
					esc_html( $from ),
					esc_html( $to )
				);
			?>
			</span>
		</form>

		<section class="ppaccess-kpi-strip">
			<div class="ppaccess-kpi-card">
				<div class="label"><?php esc_html_e( 'Revenue', 'paywallproject' ); ?></div>
					<div class="value"><?php echo esc_html( $currency_formatter->format( (float) $kpis['revenue'] ) ); ?></div>
				<div class="delta"><?php echo esc_html( (string) (int) $kpis['transactions'] ); ?> <?php esc_html_e( 'transactions', 'paywallproject' ); ?></div>
			</div>
			<div class="ppaccess-kpi-card">
				<div class="label"><?php esc_html_e( 'New subscribers', 'paywallproject' ); ?></div>
				<div class="value"><?php echo esc_html( (string) (int) $kpis['new_subscribers'] ); ?></div>
				<div class="delta"><?php echo esc_html( (string) (int) $kpis['active'] ); ?> <?php esc_html_e( 'active total', 'paywallproject' ); ?></div>
			</div>
			<div class="ppaccess-kpi-card">
				<div class="label"><?php esc_html_e( 'ARPU', 'paywallproject' ); ?></div>
					<div class="value"><?php echo esc_html( $currency_formatter->format( (float) $kpis['arpu'] ) ); ?></div>
				<div class="delta"><?php esc_html_e( 'per transaction', 'paywallproject' ); ?></div>
			</div>
			<div class="ppaccess-kpi-card">
				<div class="label"><?php esc_html_e( 'Gift subscriptions', 'paywallproject' ); ?></div>
				<div class="value"><?php echo esc_html( $currency_formatter->format( (float) ( $kpis['gift_revenue'] ?? 0 ) ) ); ?></div>
				<div class="delta"><?php echo esc_html( (string) (int) ( $kpis['gift_transactions'] ?? 0 ) ); ?> <?php esc_html_e( 'gift purchases', 'paywallproject' ); ?></div>
			</div>
			<?php if ( $show_gifts ) : ?>
				<div class="ppaccess-kpi-card">
					<div class="label"><?php esc_html_e( 'Gift articles', 'paywallproject' ); ?></div>
					<div class="value"><?php echo esc_html( number_format_i18n( (int) $gift_stats['sent'] ) ); ?></div>
					<div class="delta">
						<?php
						printf(
							/* translators: 1: gift links opened, 2: share of gifts opened */
							esc_html__( '%1$s opened · %2$s', 'paywallproject' ),
							esc_html( number_format_i18n( (int) $gift_stats['opened'] ) ),
							esc_html( sprintf( '%.0f%%', (float) $gift_stats['open_rate'] * 100 ) )
						);
						?>
					</div>
				</div>
			<?php endif; ?>
			<?php if ( $staff_shares['created'] > 0 ) : ?>
				<div class="ppaccess-kpi-card" data-ppaccess-kpi="staff-shares">
					<div class="label"><?php esc_html_e( 'Staff share links', 'paywallproject' ); ?></div>
					<div class="value"><?php echo esc_html( number_format_i18n( (int) $staff_shares['created'] ) ); ?></div>
					<div class="delta">
						<?php
						printf(
							/* translators: %s: times readers opened staff share links */
							esc_html__( '%s reader opens', 'paywallproject' ),
							esc_html( number_format_i18n( (int) $staff_shares['opens'] ) )
						);
						?>
					</div>
				</div>
			<?php endif; ?>
			<div class="ppaccess-kpi-card">
				<div class="label"><?php esc_html_e( 'Missed payments', 'paywallproject' ); ?></div>
				<div class="value"><?php echo esc_html( (string) (int) $missed_summary['count'] ); ?></div>
				<div class="delta">
					<?php
					printf(
						/* translators: %s: total value of the failing payments */
						esc_html__( '%s at risk', 'paywallproject' ),
						esc_html( $currency_formatter->format( (float) $missed_summary['amount'] ) )
					);
					?>
				</div>
			</div>
			<div class="ppaccess-kpi-card">
				<div class="label"><?php esc_html_e( 'Cancellations', 'paywallproject' ); ?></div>
				<div class="value"><?php echo esc_html( (string) (int) $kpis['canceled'] ); ?></div>
				<div class="delta"><?php echo esc_html( sprintf( '%.2f%%', (float) $kpis['churn_rate'] * 100 ) ); ?> <?php esc_html_e( 'churn', 'paywallproject' ); ?></div>
			</div>
		</section>

		<section class="ppaccess-card" style="margin-bottom:16px">
			<h2 style="margin-top:0"><?php esc_html_e( 'Conversion funnel', 'paywallproject' ); ?></h2>
			<?php
			$max = max( 1, (int) $funnel['views'], (int) $funnel['conversions'] );
			// The funnel is the widest block of colour on the page, so it takes the
			// muted palette like everything else — at this width full chroma reads
			// as a warning rather than a measurement.
			$bar_colors   = array( 'var(--ppaccess-chart-accent)', 'var(--ppaccess-chart-converted)' );
			$rows_funnel  = array(
				array(
					'label' => __( 'Paywall views', 'paywallproject' ),
					'count' => (int) $funnel['views'],
					'rate'  => null,
				),
				array(
					'label' => __( 'Successful conversions', 'paywallproject' ),
					'count' => (int) $funnel['conversions'],
					'rate'  => $funnel['view_to_conv_rate'],
				),
			);
			$funnel_total = (int) $funnel['views'] + (int) $funnel['conversions'];
			?>
			<?php if ( 0 === $funnel_total ) : ?>
				<div class="ppaccess-empty-chart" style="display:flex;flex-direction:column;align-items:center;justify-content:center;gap:8px;padding:32px 16px;border:1px dashed var(--ppaccess-border);border-radius:6px;background:#fafafa;text-align:center;color:#64748b">
					<span class="dashicons dashicons-chart-bar" style="font-size:28px;width:28px;height:28px;color:#94a3b8"></span>
					<strong style="color:#334155;font-size:13px"><?php esc_html_e( 'No funnel activity yet', 'paywallproject' ); ?></strong>
					<span style="font-size:12px;max-width:420px"><?php esc_html_e( 'Once visitors hit the paywall and start subscribing, the view → attempt → conversion funnel will populate here.', 'paywallproject' ); ?></span>
				</div>
			<?php else : ?>
				<div style="display:flex;flex-direction:column;gap:14px">
					<?php
					foreach ( $rows_funnel as $i => $row ) :
						$pct = $max > 0 ? max( 6, ( $row['count'] / $max ) * 100 ) : 6;
						?>
						<div>
							<div style="display:flex;justify-content:space-between;align-items:baseline;margin-bottom:6px">
								<span style="font-weight:500"><?php echo esc_html( (string) $row['label'] ); ?></span>
								<span class="ppaccess-muted" style="font-size:12px">
									<strong style="color:#1f2937;font-size:14px"><?php echo esc_html( number_format_i18n( $row['count'] ) ); ?></strong>
									<?php if ( null !== $row['rate'] ) : ?>
										· <?php echo esc_html( sprintf( '%.2f%%', (float) $row['rate'] * 100 ) ); ?> <?php esc_html_e( 'of views', 'paywallproject' ); ?>
									<?php endif; ?>
								</span>
							</div>
							<div style="height:10px;border-radius:6px;background:#f1f5f9;overflow:hidden">
								<div style="height:100%;width:<?php echo esc_attr( (string) $pct ); ?>%;background:<?php echo esc_html( $bar_colors[ $i ] ?? 'var(--ppaccess-primary)' ); ?>;border-radius:6px;transition:width .3s"></div>
							</div>
						</div>
					<?php endforeach; ?>
				</div>
				<p class="description" style="margin-top:14px;font-size:12px">
					<?php
					printf(
						/* translators: 1: view->conversion rate */
						esc_html__( 'View → Conversion: %1$s', 'paywallproject' ),
						esc_html( sprintf( '%.2f%%', (float) $funnel['view_to_conv_rate'] * 100 ) )
					);
					?>
				</p>
			<?php endif; ?>
		</section>

		<section class="ppaccess-card" style="margin-bottom:16px">
			<h2 style="margin-top:0"><?php esc_html_e( 'Revenue & new subscribers', 'paywallproject' ); ?></h2>
			<?php
			$series_revenue_total = 0.0;
			$series_free_total    = 0;
			$series_paid_total    = 0;
			$series_conv_total    = 0;
			foreach ( $series as $row ) {
				$series_revenue_total += (float) ( $row['revenue'] ?? 0 );
				$series_free_total    += (int) ( $row['free'] ?? 0 );
				$series_paid_total    += (int) ( $row['paid'] ?? 0 );
				$series_conv_total    += (int) ( $row['conversions'] ?? 0 );
			}
			$series_subs_total = $series_free_total + $series_paid_total + $series_conv_total;
			$series_has_data   = ( $series_revenue_total > 0 || (int) $series_subs_total > 0 );
			if ( ! $series_has_data ) :
				?>
				<div class="ppaccess-empty-chart" style="display:flex;flex-direction:column;align-items:center;justify-content:center;gap:8px;padding:48px 16px;border:1px dashed var(--ppaccess-border);border-radius:6px;background:#fafafa;text-align:center;color:#64748b">
					<span class="dashicons dashicons-chart-area" style="font-size:32px;width:32px;height:32px;color:#94a3b8"></span>
					<strong style="color:#334155;font-size:14px"><?php esc_html_e( 'No revenue or signups in this range', 'paywallproject' ); ?></strong>
					<span style="font-size:12px;max-width:380px">
						<?php
						printf(
							/* translators: 1: from date, 2: to date */
							esc_html__( 'Between %1$s and %2$s, no successful transactions or new subscriber registrations were recorded. Try widening the range or check back once data starts coming in.', 'paywallproject' ),
							esc_html( $from ),
							esc_html( $to )
						);
						?>
					</span>
				</div>
			<?php else : ?>
				<div id="ppaccess-analytics-dual-chart" data-series='<?php echo esc_attr( wp_json_encode( $series ) ); ?>'></div>
				<p class="description" style="margin-top:8px;font-size:12px">
					<?php
					printf(
						/* translators: 1: revenue total, 2: new subscriber count, 3: data points */
						esc_html__( '%1$d data points · %2$s revenue · %3$d new subscribers in range', 'paywallproject' ),
						count( $series ),
						esc_html( $currency_formatter->format( $series_revenue_total ) ),
						(int) $series_subs_total
					);
					?>
				</p>
			<?php endif; ?>
		</section>

		<section class="ppaccess-card" style="margin-bottom:16px">
			<h2 style="margin-top:0"><?php esc_html_e( 'Missed payments', 'paywallproject' ); ?></h2>
			<p class="ppaccess-muted" style="font-size:11px;margin-top:-8px;margin-bottom:12px"><?php esc_html_e( 'Subscribers whose payment is failing right now. They drop off this list on their own once a retry succeeds. Not affected by the date range.', 'paywallproject' ); ?></p>
			<?php if ( empty( $missed ) ) : ?>
				<p class="ppaccess-muted"><?php esc_html_e( 'No subscribers are currently past due.', 'paywallproject' ); ?></p>
			<?php else : ?>
				<table class="wp-list-table widefat striped">
					<thead><tr>
						<th><?php esc_html_e( 'Subscriber', 'paywallproject' ); ?></th>
						<th><?php esc_html_e( 'Amount', 'paywallproject' ); ?></th>
						<th><?php esc_html_e( 'Last failed', 'paywallproject' ); ?></th>
						<th><?php esc_html_e( 'Attempt', 'paywallproject' ); ?></th>
						<th><?php esc_html_e( 'Stripe retries', 'paywallproject' ); ?></th>
						<th><?php esc_html_e( 'Reason', 'paywallproject' ); ?></th>
					</tr></thead>
					<tbody>
						<?php foreach ( $missed as $row ) : ?>
							<tr>
								<td><a href="<?php echo esc_url( $this->subscriber_url( (int) $row['user_id'] ) ); ?>"><?php echo esc_html( (string) $row['user_email'] ); ?></a></td>
								<td><?php echo esc_html( $currency_formatter->format( (float) $row['amount'], (string) $row['currency'] ) ); ?></td>
								<td><?php echo esc_html( mysql2date( get_option( 'date_format' ), (string) $row['created_at'] ) ); ?></td>
								<td><?php echo $row['attempt_count'] > 0 ? esc_html( '#' . (int) $row['attempt_count'] ) : '&mdash;'; ?></td>
								<td>
									<?php
									// The one column worth acting on: it says how long
									// there is before Stripe stops trying.
									if ( $row['next_attempt'] > 0 ) {
										echo esc_html( wp_date( get_option( 'date_format' ), (int) $row['next_attempt'] ) );
									} else {
										echo '<strong>' . esc_html__( 'No more retries', 'paywallproject' ) . '</strong>';
									}
									?>
								</td>
								<td class="ppaccess-muted" style="font-size:12px"><?php echo '' !== $row['failure_message'] ? esc_html( (string) $row['failure_message'] ) : '&mdash;'; ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</section>

		<section class="ppaccess-card" style="margin-bottom:16px">
			<div style="display:flex;justify-content:space-between;align-items:flex-start;gap:16px">
				<div>
					<h2 style="margin-top:0"><?php esc_html_e( 'Recent subscriber activity', 'paywallproject' ); ?></h2>
					<p class="ppaccess-muted" style="font-size:11px;margin-top:-8px;margin-bottom:12px;max-width:70ch">
						<?php esc_html_e( 'What registered readers have actually been opening. Recorded from the point reading history was switched on — it cannot be backfilled.', 'paywallproject' ); ?>
						<?php
						printf(
							/* translators: %d: number of days article views are kept for */
							esc_html( _n( 'Views are kept for %d day.', 'Views are kept for %d days.', (int) $view_retention, 'paywallproject' ) ),
							(int) $view_retention
						);
						?>
					</p>
				</div>
				<?php if ( ! empty( $activity ) ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<?php wp_nonce_field( 'ppaccess_export_reader_activity' ); ?>
						<input type="hidden" name="action" value="ppaccess_export_reader_activity">
						<input type="hidden" name="from" value="<?php echo esc_attr( $from ); ?>">
						<input type="hidden" name="to" value="<?php echo esc_attr( $to ); ?>">
						<button type="submit" class="button button-secondary"><?php esc_html_e( 'Export CSV', 'paywallproject' ); ?></button>
					</form>
				<?php endif; ?>
			</div>
			<?php if ( empty( $activity ) ) : ?>
				<p class="ppaccess-muted"><?php esc_html_e( 'No article views recorded in this range yet.', 'paywallproject' ); ?></p>
			<?php else : ?>
				<p class="ppaccess-muted" style="font-size:12px;margin-top:0">
					<?php
					printf(
						/* translators: 1: article views, 2: distinct readers, 3: distinct articles */
						esc_html__( '%1$s views by %2$s readers across %3$s articles in this range.', 'paywallproject' ),
						esc_html( number_format_i18n( (int) $activity_summary['views'] ) ),
						esc_html( number_format_i18n( (int) $activity_summary['readers'] ) ),
						esc_html( number_format_i18n( (int) $activity_summary['posts'] ) )
					);
					?>
				</p>
				<table class="wp-list-table widefat striped">
					<thead><tr>
						<th><?php esc_html_e( 'When', 'paywallproject' ); ?></th>
						<th><?php esc_html_e( 'Reader', 'paywallproject' ); ?></th>
						<th><?php esc_html_e( 'Article', 'paywallproject' ); ?></th>
					</tr></thead>
					<tbody>
						<?php foreach ( $activity as $row ) : ?>
							<?php
							$seen_ts     = strtotime( (string) $row['viewed_at'] . ' UTC' );
							$seen_post   = get_post( (int) $row['post_id'] );
							$date_format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
							?>
							<tr>
								<td style="white-space:nowrap"><?php echo is_int( $seen_ts ) ? esc_html( wp_date( $date_format, $seen_ts ) ) : esc_html( (string) $row['viewed_at'] ); ?></td>
								<td><a href="<?php echo esc_url( $this->subscriber_url( (int) $row['user_id'] ) ); ?>"><?php echo esc_html( (string) $row['user_email'] ); ?></a></td>
								<td>
									<?php if ( $seen_post ) : ?>
										<a href="<?php echo esc_url( (string) get_permalink( $seen_post ) ); ?>" target="_blank" rel="noopener"><?php echo esc_html( get_the_title( $seen_post ) ); ?></a>
									<?php else : ?>
										<?php echo '#' . esc_html( (string) (int) $row['post_id'] ); ?>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				<?php if ( (int) $activity_summary['views'] > count( $activity ) ) : ?>
					<p class="description" style="margin-bottom:0">
						<?php
						printf(
							/* translators: 1: rows shown, 2: total views in range */
							esc_html__( 'Showing the %1$s most recent of %2$s. Export the CSV for the whole range.', 'paywallproject' ),
							esc_html( number_format_i18n( count( $activity ) ) ),
							esc_html( number_format_i18n( (int) $activity_summary['views'] ) )
						);
						?>
					</p>
				<?php endif; ?>
			<?php endif; ?>
		</section>

		<section class="ppaccess-card" style="margin-bottom:16px">
			<div style="display:flex;justify-content:space-between;align-items:flex-start;gap:16px">
				<div>
					<h2 style="margin-top:0"><?php esc_html_e( 'Going quiet', 'paywallproject' ); ?></h2>
					<p class="ppaccess-muted" style="font-size:11px;margin-top:-8px;margin-bottom:12px;max-width:64ch"><?php esc_html_e( 'Paying subscribers who have not read anything lately. They have not cancelled, which is what makes them worth a message — this is the cheapest churn to prevent.', 'paywallproject' ); ?></p>
				</div>
				<form method="get" style="display:flex;align-items:center;gap:6px">
					<input type="hidden" name="page" value="<?php echo esc_attr( $this->slug ); ?>">
					<input type="hidden" name="from" value="<?php echo esc_attr( $from ); ?>">
					<input type="hidden" name="to" value="<?php echo esc_attr( $to ); ?>">
					<label for="ppaccess-quiet-days" style="font-size:12px"><?php esc_html_e( 'Silent for', 'paywallproject' ); ?></label>
					<select id="ppaccess-quiet-days" name="quiet_days" onchange="this.form.submit()">
						<?php foreach ( self::QUIET_PRESETS as $preset_days ) : ?>
							<option value="<?php echo esc_attr( (string) $preset_days ); ?>" <?php selected( $quiet_days, $preset_days ); ?>>
								<?php
								printf(
									/* translators: %d: number of days without activity */
									esc_html( _n( '%d+ days', '%d+ days', $preset_days, 'paywallproject' ) ),
									(int) $preset_days
								);
								?>
							</option>
						<?php endforeach; ?>
					</select>
				</form>
			</div>
			<?php if ( ! $quiet_ready ) : ?>
				<p class="ppaccess-muted">
					<?php
					printf(
						/* translators: 1: days of tracking so far, 2: days of silence being asked about */
						esc_html__( 'Reading activity has only been tracked for %1$d days, so nobody can yet be %2$d days silent. This report fills in as tracking catches up — it cannot be backfilled, because before now nothing recorded when a subscriber last read something.', 'paywallproject' ),
						(int) $days_tracked,
						(int) $quiet_days
					);
					?>
				</p>
			<?php elseif ( empty( $quiet_subs ) ) : ?>
				<p class="ppaccess-muted"><?php esc_html_e( 'Every paying subscriber has read something recently.', 'paywallproject' ); ?></p>
			<?php else : ?>
				<p class="ppaccess-muted" style="font-size:12px;margin-top:0">
					<?php
					printf(
						/* translators: %d: number of quiet paying subscribers */
						esc_html( _n( '%d paying subscriber has gone quiet.', '%d paying subscribers have gone quiet.', (int) $quiet_count, 'paywallproject' ) ),
						(int) $quiet_count
					);
					?>
				</p>
				<table class="wp-list-table widefat striped">
					<thead><tr>
						<th><?php esc_html_e( 'Subscriber', 'paywallproject' ); ?></th>
						<th><?php esc_html_e( 'Plan', 'paywallproject' ); ?></th>
						<th><?php esc_html_e( 'Last read', 'paywallproject' ); ?></th>
						<th><?php esc_html_e( 'Renews', 'paywallproject' ); ?></th>
					</tr></thead>
					<tbody>
						<?php foreach ( $quiet_subs as $row ) : ?>
							<tr>
								<td><a href="<?php echo esc_url( admin_url( 'admin.php?page=ppaccess-subscriber-detail&user=' . (int) $row['user_id'] ) ); ?>"><?php echo esc_html( (string) $row['user_email'] ); ?></a></td>
								<td><?php echo esc_html( (string) $row['level_name'] ); ?></td>
								<td>
									<?php
									if ( $row['never_seen'] ) {
										esc_html_e( 'Not since tracking began', 'paywallproject' );
									} else {
										printf(
											/* translators: %d: days since the subscriber last read something */
											esc_html( _n( '%d day ago', '%d days ago', (int) $row['days_quiet'], 'paywallproject' ) ),
											(int) $row['days_quiet']
										);
									}
									?>
								</td>
								<td>
									<?php
									// Renewal date is the deadline: past it they are gone
									// whether or not anyone noticed they stopped reading.
									echo $row['expires_at'] > 0
										? esc_html( wp_date( get_option( 'date_format' ), (int) $row['expires_at'] ) )
										: esc_html__( 'Never', 'paywallproject' );
									?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</section>

		<section class="ppaccess-card" style="margin-bottom:16px">
			<div style="display:flex;justify-content:space-between;align-items:flex-start;gap:16px">
				<div>
					<h2 style="margin-top:0"><?php esc_html_e( 'Warm leads', 'paywallproject' ); ?></h2>
					<p class="ppaccess-muted" style="font-size:11px;margin-top:-8px;margin-bottom:4px"><?php esc_html_e( 'Registered readers who have never paid and keep hitting the paywall.', 'paywallproject' ); ?></p>
					<p class="ppaccess-muted" style="font-size:11px;margin:0 0 12px;max-width:64ch">
						<?php
						esc_html_e( 'Score adds up their paywall hits, counting recent ones for more: a hit today is worth 1.0, one from a week ago 0.5, one from three weeks ago 0.25. So a reader with 3 hits this week scores higher than one with 8 hits last month — the first is deciding, the second has moved on.', 'paywallproject' );
						?>
					</p>
				</div>
				<?php if ( ! empty( $leads ) ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<?php wp_nonce_field( 'ppaccess_export_warm_leads' ); ?>
						<input type="hidden" name="action" value="ppaccess_export_warm_leads">
						<input type="hidden" name="from" value="<?php echo esc_attr( $from ); ?>">
						<input type="hidden" name="to" value="<?php echo esc_attr( $to ); ?>">
						<button type="submit" class="button button-secondary"><?php esc_html_e( 'Export CSV', 'paywallproject' ); ?></button>
					</form>
				<?php endif; ?>
			</div>
			<?php if ( empty( $leads ) ) : ?>
				<p class="ppaccess-muted"><?php esc_html_e( 'No registered non-subscribers hit the paywall in this range.', 'paywallproject' ); ?></p>
			<?php else : ?>
				<table class="wp-list-table widefat striped">
					<thead><tr>
						<th><?php esc_html_e( 'Reader', 'paywallproject' ); ?></th>
						<th><?php esc_html_e( 'Paywall hits', 'paywallproject' ); ?></th>
						<th><?php esc_html_e( 'Days active', 'paywallproject' ); ?></th>
						<th><?php esc_html_e( 'Last seen', 'paywallproject' ); ?></th>
						<th title="<?php esc_attr_e( 'Paywall hits weighted by how recent they are: today 1.0, a week ago 0.5, three weeks ago 0.25.', 'paywallproject' ); ?>"><?php esc_html_e( 'Score', 'paywallproject' ); ?></th>
					</tr></thead>
					<tbody>
						<?php foreach ( $leads as $row ) : ?>
							<tr>
								<td><a href="<?php echo esc_url( $this->subscriber_url( (int) $row['user_id'] ) ); ?>"><?php echo esc_html( (string) $row['user_email'] ); ?></a></td>
								<td><?php echo esc_html( number_format_i18n( (int) $row['hits'] ) ); ?></td>
								<td><?php echo esc_html( number_format_i18n( (int) $row['active_days'] ) ); ?></td>
								<td><?php echo esc_html( mysql2date( get_option( 'date_format' ), (string) $row['last_seen'] ) ); ?></td>
								<td><strong><?php echo esc_html( (string) $row['score'] ); ?></strong></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</section>

		<div class="ppaccess-report-grid">
			<section class="ppaccess-card">
				<h2 style="margin-top:0"><?php esc_html_e( 'Most active readers', 'paywallproject' ); ?></h2>
				<p class="ppaccess-muted" style="font-size:11px;margin-top:-8px;margin-bottom:12px"><?php esc_html_e( 'Ranked by days they came back, then by articles opened — returning on ten days beats bingeing thirty articles once.', 'paywallproject' ); ?></p>
				<?php if ( empty( $top_readers ) ) : ?>
					<p class="ppaccess-muted"><?php esc_html_e( 'No reading recorded in this range.', 'paywallproject' ); ?></p>
				<?php else : ?>
					<table class="wp-list-table widefat striped">
						<thead><tr>
							<th><?php esc_html_e( 'Reader', 'paywallproject' ); ?></th>
							<th><?php esc_html_e( 'Days', 'paywallproject' ); ?></th>
							<th><?php esc_html_e( 'Articles', 'paywallproject' ); ?></th>
							<th><?php esc_html_e( 'Last seen', 'paywallproject' ); ?></th>
						</tr></thead>
						<tbody>
							<?php foreach ( $top_readers as $row ) : ?>
								<tr>
									<td><a href="<?php echo esc_url( $this->subscriber_url( (int) $row['user_id'] ) ); ?>"><?php echo esc_html( (string) $row['user_email'] ); ?></a></td>
									<td><strong><?php echo esc_html( number_format_i18n( (int) $row['active_days'] ) ); ?></strong></td>
									<td><?php echo esc_html( number_format_i18n( (int) $row['views'] ) ); ?></td>
									<td><?php echo esc_html( mysql2date( get_option( 'date_format' ), (string) $row['last_seen'] ) ); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>
			</section>

			<section class="ppaccess-card">
				<h2 style="margin-top:0"><?php esc_html_e( 'Plan mix', 'paywallproject' ); ?></h2>
				<p class="ppaccess-muted" style="font-size:11px;margin-top:-8px;margin-bottom:12px"><?php esc_html_e( 'Subscriptions by plan level (may include upgrades/downgrades)', 'paywallproject' ); ?></p>
				<?php if ( empty( $plans ) ) : ?>
					<p class="ppaccess-muted"><?php esc_html_e( 'No conversions in this range yet.', 'paywallproject' ); ?></p>
					<?php
				else :
					$plan_total = 0;
					foreach ( $plans as $p ) {
						$plan_total += (int) $p['conversions'];
					}
					?>
					<table class="wp-list-table widefat striped">
						<thead><tr>
							<th><?php esc_html_e( 'Level', 'paywallproject' ); ?></th>
							<th><?php esc_html_e( 'Conversions', 'paywallproject' ); ?></th>
							<th><?php esc_html_e( 'Share', 'paywallproject' ); ?></th>
							<th><?php esc_html_e( 'Revenue', 'paywallproject' ); ?></th>
						</tr></thead>
						<tbody>
							<?php
							foreach ( $plans as $p ) :
								$share = $plan_total > 0 ? ( (int) $p['conversions'] / $plan_total ) : 0;
								?>
								<tr>
									<td><?php echo esc_html( (string) ( $p['name'] ?? __( '(unknown)', 'paywallproject' ) ) ); ?></td>
									<td><?php echo esc_html( (string) (int) $p['conversions'] ); ?></td>
									<td>
										<div style="display:flex;align-items:center;gap:8px">
											<div style="height:6px;flex:1;background:#f1f5f9;border-radius:4px;overflow:hidden">
												<div style="height:100%;width:<?php echo esc_attr( (string) ( $share * 100 ) ); ?>%;background:#1e2747"></div>
											</div>
											<span style="font-size:12px;color:#64748b;min-width:40px;text-align:right"><?php echo esc_html( sprintf( '%.1f%%', $share * 100 ) ); ?></span>
										</div>
									</td>
										<td><?php echo esc_html( $currency_formatter->format( (float) $p['revenue'] ) ); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>
			</section>

			<section class="ppaccess-card">
				<h2 style="margin-top:0"><?php esc_html_e( 'Top content', 'paywallproject' ); ?></h2>
				<p class="ppaccess-muted" style="font-size:11px;margin-top:-8px;margin-bottom:12px"><?php esc_html_e( 'Which articles drove signups (free or paid)', 'paywallproject' ); ?></p>
				<?php if ( empty( $top ) ) : ?>
					<p class="ppaccess-muted"><?php esc_html_e( 'No conversions attributed to content in this range.', 'paywallproject' ); ?></p>
				<?php else : ?>
					<table class="wp-list-table widefat striped">
						<thead><tr>
							<th><?php esc_html_e( 'Post', 'paywallproject' ); ?></th>
							<th><?php esc_html_e( 'Free signups', 'paywallproject' ); ?></th>
							<th><?php esc_html_e( 'Paid conversions', 'paywallproject' ); ?></th>
							<th><?php esc_html_e( 'Total', 'paywallproject' ); ?></th>
						</tr></thead>
						<tbody>
							<?php
							foreach ( $top as $row ) :
								$post = get_post( (int) $row['post_id'] );
								?>
								<tr>
									<td>
										<?php if ( $post ) : ?>
											<a href="<?php echo esc_url( get_edit_post_link( $post->ID ) ); ?>"><?php echo esc_html( get_the_title( $post ) ); ?></a>
										<?php else : ?>
											<?php echo '#' . esc_html( (string) (int) $row['post_id'] ); ?>
										<?php endif; ?>
									</td>
									<td><?php echo esc_html( number_format_i18n( (int) $row['free_conversions'] ) ); ?></td>
									<td><?php echo esc_html( number_format_i18n( (int) $row['paid_conversions'] ) ); ?></td>
									<td><strong><?php echo esc_html( number_format_i18n( (int) $row['total_conversions'] ) ); ?></strong></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>
			</section>
			<?php if ( $show_gifts ) : ?>
				<section class="ppaccess-card">
					<div style="display:flex;justify-content:space-between;align-items:flex-start;gap:16px">
						<div>
							<h2 style="margin-top:0"><?php esc_html_e( 'Most-gifted content', 'paywallproject' ); ?></h2>
							<p class="ppaccess-muted" style="font-size:11px;margin-top:-8px;margin-bottom:12px">
								<?php
								printf(
									/* translators: 1: subscribers who sent gifts (already formatted), 2: articles gifted (already formatted) */
									esc_html__( 'Which articles subscribers shared. %1$s gifted %2$s in this range.', 'paywallproject' ),
									esc_html(
										sprintf(
											/* translators: %s: number of subscribers who sent gifts */
											_n( '%s subscriber', '%s subscribers', (int) $gift_stats['senders'], 'paywallproject' ),
											number_format_i18n( (int) $gift_stats['senders'] )
										)
									),
									esc_html(
										sprintf(
											/* translators: %s: number of articles gifted */
											_n( '%s article', '%s articles', (int) $gift_stats['posts'], 'paywallproject' ),
											number_format_i18n( (int) $gift_stats['posts'] )
										)
									)
								);
								?>
							</p>
						</div>
						<?php if ( ! empty( $top_gifted ) ) : ?>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
								<?php wp_nonce_field( 'ppaccess_export_article_gifts' ); ?>
								<input type="hidden" name="action" value="ppaccess_export_article_gifts">
								<input type="hidden" name="from" value="<?php echo esc_attr( $from ); ?>">
								<input type="hidden" name="to" value="<?php echo esc_attr( $to ); ?>">
								<button type="submit" class="button button-secondary"><?php esc_html_e( 'Export gifts CSV', 'paywallproject' ); ?></button>
							</form>
						<?php endif; ?>
					</div>
					<?php if ( empty( $top_gifted ) ) : ?>
						<p class="ppaccess-muted"><?php esc_html_e( 'No articles were gifted in this range.', 'paywallproject' ); ?></p>
					<?php else : ?>
						<table class="wp-list-table widefat striped">
							<thead><tr>
								<th><?php esc_html_e( 'Post', 'paywallproject' ); ?></th>
								<th><?php esc_html_e( 'Gifted', 'paywallproject' ); ?></th>
								<th><?php esc_html_e( 'Opened', 'paywallproject' ); ?></th>
								<th><?php esc_html_e( 'Open rate', 'paywallproject' ); ?></th>
							</tr></thead>
							<tbody>
								<?php
								foreach ( $top_gifted as $row ) :
									$gift_post = get_post( (int) $row['post_id'] );
									$rate      = $row['sent'] > 0 ? ( $row['opened'] / $row['sent'] ) : 0;
									?>
									<tr>
										<td>
											<?php if ( $gift_post ) : ?>
												<a href="<?php echo esc_url( get_edit_post_link( $gift_post->ID ) ); ?>"><?php echo esc_html( get_the_title( $gift_post ) ); ?></a>
											<?php else : ?>
												<?php echo '#' . esc_html( (string) (int) $row['post_id'] ); ?>
											<?php endif; ?>
										</td>
										<td><strong><?php echo esc_html( number_format_i18n( (int) $row['sent'] ) ); ?></strong></td>
										<td><?php echo esc_html( number_format_i18n( (int) $row['opened'] ) ); ?></td>
										<td><?php echo esc_html( sprintf( '%.0f%%', $rate * 100 ) ); ?></td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
						<?php if ( (int) $gift_stats['revoked'] > 0 ) : ?>
							<p class="description" style="margin-top:10px;font-size:12px">
								<?php
								printf(
									/* translators: %d: number of gift links revoked */
									esc_html( _n( '%d link was revoked before it was opened.', '%d links were revoked before they were opened.', (int) $gift_stats['revoked'], 'paywallproject' ) ),
									(int) $gift_stats['revoked']
								);
								?>
							</p>
						<?php endif; ?>
					<?php endif; ?>
				</section>

				<section class="ppaccess-card">
					<h2 style="margin-top:0"><?php esc_html_e( 'Who is gifting', 'paywallproject' ); ?></h2>
					<p class="ppaccess-muted" style="font-size:11px;margin-top:-8px;margin-bottom:12px;max-width:70ch">
						<?php esc_html_e( 'Subscribers who shared articles in this range. These are the readers already recommending the publication to someone else — the export has the individual links, including any address the sender typed in.', 'paywallproject' ); ?>
					</p>
					<?php if ( empty( $gift_senders ) ) : ?>
						<p class="ppaccess-muted"><?php esc_html_e( 'Nobody sent a gift in this range.', 'paywallproject' ); ?></p>
					<?php else : ?>
						<table class="wp-list-table widefat striped">
							<thead><tr>
								<th><?php esc_html_e( 'Subscriber', 'paywallproject' ); ?></th>
								<th><?php esc_html_e( 'Sent', 'paywallproject' ); ?></th>
								<th><?php esc_html_e( 'Opened', 'paywallproject' ); ?></th>
								<th><?php esc_html_e( 'Articles', 'paywallproject' ); ?></th>
								<th title="<?php esc_attr_e( 'Gifts where the sender typed a recipient address rather than just copying the link.', 'paywallproject' ); ?>"><?php esc_html_e( 'Emailed', 'paywallproject' ); ?></th>
							</tr></thead>
							<tbody>
								<?php foreach ( $gift_senders as $row ) : ?>
									<tr>
										<td><a href="<?php echo esc_url( $this->subscriber_url( (int) $row['sender_user_id'] ) ); ?>"><?php echo esc_html( (string) $row['user_email'] ); ?></a></td>
										<td><strong><?php echo esc_html( number_format_i18n( (int) $row['sent'] ) ); ?></strong></td>
										<td><?php echo esc_html( number_format_i18n( (int) $row['opened'] ) ); ?></td>
										<td><?php echo esc_html( number_format_i18n( (int) $row['posts'] ) ); ?></td>
										<td>
											<?php
											// Blank means the link was copied rather than emailed, so
											// there is no address to follow up — worth showing so the
											// export's empty cells are not read as missing data.
											echo (int) $row['addressed'] > 0
												? esc_html( number_format_i18n( (int) $row['addressed'] ) )
												: '&mdash;';
											?>
										</td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					<?php endif; ?>
				</section>
			<?php endif; ?>

			<section class="ppaccess-card">
				<h2 style="margin-top:0"><?php esc_html_e( 'Paywall displays', 'paywallproject' ); ?></h2>
				<p class="ppaccess-muted" style="font-size:11px;margin-top:-8px;margin-bottom:12px"><?php esc_html_e( 'How often each kind of prompt was shown', 'paywallproject' ); ?></p>
				<?php if ( empty( $display_types ) ) : ?>
					<p class="ppaccess-muted"><?php esc_html_e( 'No paywall displays in this range.', 'paywallproject' ); ?></p>
				<?php else : ?>
					<table class="wp-list-table widefat striped">
						<thead><tr>
							<th><?php esc_html_e( 'Type', 'paywallproject' ); ?></th>
							<th><?php esc_html_e( 'Displays', 'paywallproject' ); ?></th>
						</tr></thead>
						<tbody>
							<?php foreach ( $display_types as $row ) : ?>
								<tr>
									<td><?php echo esc_html( ucwords( str_replace( array( '_', '-' ), ' ', (string) $row['type'] ) ) ); ?></td>
									<td><?php echo esc_html( number_format_i18n( (int) $row['displays'] ) ); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>
			</section>

			<section class="ppaccess-card">
				<h2 style="margin-top:0"><?php esc_html_e( 'Top content by paywall displays', 'paywallproject' ); ?></h2>
				<p class="ppaccess-muted" style="font-size:11px;margin-top:-8px;margin-bottom:12px"><?php esc_html_e( 'Which articles put readers in front of the paywall, and how often that converted', 'paywallproject' ); ?></p>
				<?php
				$display_items = array();
				foreach ( $display_content as $row ) {
					$display_post    = get_post( (int) $row['post_id'] );
					$display_items[] = array(
						'label' => $display_post
							? '<a href="' . esc_url( (string) get_edit_post_link( $display_post->ID ) ) . '">' . esc_html( get_the_title( $display_post ) ) . '</a>'
							: '#' . esc_html( (string) (int) $row['post_id'] ),
						'value' => (int) $row['displays'],
						'meta'  => sprintf(
							/* translators: 1: conversions, 2: conversion rate */
							__( '%1$s conv · %2$s', 'paywallproject' ),
							number_format_i18n( (int) $row['conversions'] ),
							sprintf( '%.0f%%', (float) $row['rate'] * 100 )
						),
					);
				}
				$this->render_bar_rows( $display_items, __( 'No paywall displays attributed to content in this range.', 'paywallproject' ) );
				?>
			</section>

			<section class="ppaccess-card">
				<h2 style="margin-top:0"><?php esc_html_e( 'Active subscriptions by level', 'paywallproject' ); ?></h2>
				<p class="ppaccess-muted" style="font-size:11px;margin-top:-8px;margin-bottom:12px"><?php esc_html_e( 'Current totals — not affected by the date range', 'paywallproject' ); ?></p>
				<?php
				$level_items = array();
				foreach ( $active_levels as $row ) {
					$level_items[] = array(
						'label' => esc_html( (string) $row['name'] ),
						'value' => (int) $row['active'],
					);
				}
				$this->render_bar_rows( $level_items, __( 'No subscription levels are configured yet.', 'paywallproject' ) );
				?>
			</section>

			<section class="ppaccess-card">
				<h2 style="margin-top:0"><?php esc_html_e( 'Recent subscribers', 'paywallproject' ); ?></h2>
				<p class="ppaccess-muted" style="font-size:11px;margin-top:-8px;margin-bottom:12px"><?php esc_html_e( 'Most recent signups — not affected by the date range', 'paywallproject' ); ?></p>
				<?php if ( empty( $recent_subs ) ) : ?>
					<p class="ppaccess-muted"><?php esc_html_e( 'No recent subscribers yet.', 'paywallproject' ); ?></p>
				<?php else : ?>
					<table class="wp-list-table widefat striped">
						<thead><tr>
							<th><?php esc_html_e( 'Date', 'paywallproject' ); ?></th>
							<th><?php esc_html_e( 'Email', 'paywallproject' ); ?></th>
							<th><?php esc_html_e( 'Level', 'paywallproject' ); ?></th>
						</tr></thead>
						<tbody>
							<?php foreach ( $recent_subs as $row ) : ?>
								<tr>
									<td><?php echo esc_html( mysql2date( get_option( 'date_format' ), (string) $row['user_registered'] ) ); ?></td>
									<td><a href="<?php echo esc_url( $this->subscriber_url( (int) $row['ID'] ) ); ?>"><?php echo esc_html( (string) $row['user_email'] ); ?></a></td>
									<td><?php echo esc_html( (string) ( $row['level_name'] ? $row['level_name'] : __( '(unknown)', 'paywallproject' ) ) ); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>
			</section>
		</div>

		<?php
		\PaywallProjectAccess\Support\InlineAssets::script(
			<<<'PPACCESS_JS'
		(function () {
			var presetEl = document.querySelector('[data-ppaccess-analytics-preset]');
			if (!presetEl) { return; }
			presetEl.addEventListener('change', function () {
				var days = parseInt(presetEl.value, 10);
				if (isNaN(days)) { return; }
				var to   = new Date();
				var from = new Date(); from.setDate(from.getDate() - days);
				var fmt = function (d) {
					var m = String(d.getMonth() + 1).padStart(2, '0');
					var day = String(d.getDate()).padStart(2, '0');
					return d.getFullYear() + '-' + m + '-' + day;
				};
				var fromInput = document.querySelector('input[name="from"]');
				var toInput   = document.querySelector('input[name="to"]');
				if (fromInput) { fromInput.value = fmt(from); }
				if (toInput)   { toInput.value   = fmt(to); }
			});
		})();
		PPACCESS_JS
		);
		?>
		<?php
	}
}
