<?php
/**
 * Dashboard page — "right now" snapshot, with deeper analysis on Insights.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\Pages;

use PaywallProjectAccess\ArticleGifts\ArticleGiftService;
use PaywallProjectAccess\Insights\DashboardStats;
use PaywallProjectAccess\Insights\PaywallDisplay;
use PaywallProjectAccess\Insights\ReadingHistoryRepository;
use PaywallProjectAccess\Insights\SubscriberActivity;
use PaywallProjectAccess\Support\CurrencyFormatter;

/**
 * Dashboard admin page.
 *
 * @package PaywallProjectAccess
 */
final class DashboardPage extends BasePage {

	/**
	 * The page slug.
	 *
	 * @var string
	 */
	protected string $slug = 'ppaccess';

	/**
	 * The page title.
	 *
	 * @var string
	 */
	protected string $title = 'Dashboard';

	/**
	 * The page intro text.
	 *
	 * @var string
	 */
	protected string $intro = 'The last 30 days at a glance. Analytics has the same reports over a date range you choose.';

	/**
	 * Renders the page content.
	 *
	 * @return void
	 */
	protected function render_content(): void {
		/** @var DashboardStats $stats */
		$stats = $this->container->get( DashboardStats::class );
		/** @var CurrencyFormatter $currency_formatter */
		$currency_formatter = $this->container->get( CurrencyFormatter::class );

		$this->maybe_render_settings_notice();

		$days             = 30;
		$revenue_series   = $stats->dashboard_revenue_series( $days );
		$signup_series    = $stats->signup_series( $days );
		$paid_conversions = $stats->top_content_by_paid_conversions( 10, $days );
		$free_conversions = $stats->top_content_by_free_conversions( 10, $days );
		$display_types    = $stats->paywall_display_types( $days );
		$display_content  = $stats->top_content_by_paywall_displays( 10, $days );
		$active_levels    = $stats->active_subscriptions_by_level( 10 );
		$recent_subs      = $stats->recent_subscribers( 10 );
		$missed_summary   = $stats->missed_payments_summary();
		$quiet_ready      = SubscriberActivity::days_tracked() >= 30;
		$quiet_subs       = $quiet_ready ? $stats->quiet_subscribers( 30, 10 ) : array();
		$quiet_count      = $quiet_ready ? $stats->quiet_subscribers_count( 30 ) : 0;

		/** @var ReadingHistoryRepository $reading */
		$reading  = $this->container->get( ReadingHistoryRepository::class );
		$activity = $reading->recent_activity( 12 );
		$missed   = $stats->missed_payments( 10 );
		$leads    = $stats->warm_leads(
			gmdate( 'Y-m-d', time() - $days * DAY_IN_SECONDS ),
			gmdate( 'Y-m-d' ),
			10
		);

		// Gift reporting only appears once the feature is switched on somewhere,
		// or where there is history to show.
		/** @var ArticleGiftService $gift_service */
		$gift_service = $this->container->get( ArticleGiftService::class );
		$gift_stats   = $stats->article_gifts_recent( $days );
		$show_gifts   = $gift_stats['sent'] > 0 || $gift_service->any_level_offers_gifts();
		$gift_content = $show_gifts ? $stats->top_gifted_content_recent( 10, $days ) : array();

		// Checkout recovery appears once it is switched on, or while records remain.
		/** @var \PaywallProjectAccess\Subscriptions\AbandonedCheckouts $recovery */
		$recovery       = $this->container->get( \PaywallProjectAccess\Subscriptions\AbandonedCheckouts::class );
		$recovery_stats = $recovery->stats( $days );
		$show_recovery  = $recovery->enabled() || $recovery_stats['abandoned'] > 0;

		$revenue_total    = 0.0;
		$signup_free      = 0;
		$signup_paid      = 0;
		$signup_converted = 0;
		foreach ( $revenue_series as $row ) {
			$revenue_total += (float) ( $row['total'] ?? 0 );
		}
		foreach ( $signup_series as $row ) {
			$signup_free      += (int) ( $row['free'] ?? 0 );
			$signup_paid      += (int) ( $row['paid'] ?? 0 );
			$signup_converted += (int) ( $row['conversions'] ?? 0 );
		}

		?>
		<?php
		// Revenue and signups arrive as separate series but are drawn in one frame,
		// so they are keyed by day and merged here rather than in the browser —
		// either series can be missing a day the other has.
		$combo = array();
		foreach ( $revenue_series as $row ) {
			$day = (string) ( $row['day'] ?? '' );
			if ( '' === $day ) {
				continue;
			}
			$combo[ $day ] = array(
				'day'         => $day,
				'revenue'     => (float) ( $row['total'] ?? 0 ),
				'paid'        => 0,
				'free'        => 0,
				'conversions' => 0,
			);
		}
		foreach ( $signup_series as $row ) {
			$day = (string) ( $row['day'] ?? '' );
			if ( '' === $day ) {
				continue;
			}
			if ( ! isset( $combo[ $day ] ) ) {
				$combo[ $day ] = array(
					'day'     => $day,
					'revenue' => 0.0,
				);
			}
			$combo[ $day ]['paid']        = (int) ( $row['paid'] ?? 0 );
			$combo[ $day ]['free']        = (int) ( $row['free'] ?? 0 );
			$combo[ $day ]['conversions'] = (int) ( $row['conversions'] ?? 0 );
		}
		ksort( $combo );
		$combo = array_values( $combo );
		?>
		<section class="ppaccess-card ppaccess-dashboard-card--chart" style="margin-bottom:24px">
			<h2 style="margin:0 0 4px;font-size:15px"><?php esc_html_e( 'Revenue & new subscribers', 'paywallproject' ); ?></h2>
			<div style="display:flex;justify-content:space-between;align-items:baseline;gap:12px;flex-wrap:wrap;margin:0 0 12px;color:var(--ppaccess-muted);font-size:12px;line-height:1.4">
				<div style="display:flex;gap:14px;align-items:baseline;flex-wrap:wrap">
					<strong style="color:var(--ppaccess-text);font-size:13px"><?php echo esc_html( $currency_formatter->format( $revenue_total ) ); ?></strong>
					<span><span style="color:var(--ppaccess-chart-paid);font-weight:600"><?php echo esc_html( number_format_i18n( $signup_paid ) ); ?></span> <?php esc_html_e( 'paid', 'paywallproject' ); ?></span>
					<span><span style="color:var(--ppaccess-chart-converted);font-weight:600"><?php echo esc_html( number_format_i18n( $signup_converted ) ); ?></span> <?php esc_html_e( 'converted', 'paywallproject' ); ?></span>
					<span><span style="color:var(--ppaccess-chart-free);font-weight:600"><?php echo esc_html( number_format_i18n( $signup_free ) ); ?></span> <?php esc_html_e( 'free', 'paywallproject' ); ?></span>
				</div>
				<span><?php echo esc_html( sprintf( /* translators: %d: number of days. */ __( 'Last %d days', 'paywallproject' ), $days ) ); ?></span>
			</div>
			<div id="ppaccess-combo-chart" data-series='<?php echo esc_attr( (string) wp_json_encode( $combo ) ); ?>'></div>
		</section>

		<div class="ppaccess-dashboard-grid">
			<section class="ppaccess-card ppaccess-dashboard-card">
				<h2><?php esc_html_e( 'Top Content — Paid Conversions', 'paywallproject' ); ?></h2>
				<?php $this->render_content_conversion_table( $paid_conversions, __( 'No tracked paid conversions for this period.', 'paywallproject' ) ); ?>
			</section>

			<section class="ppaccess-card ppaccess-dashboard-card">
				<h2><?php esc_html_e( 'Top Content — Free Conversions', 'paywallproject' ); ?></h2>
				<?php $this->render_content_conversion_table( $free_conversions, __( 'No tracked free conversions for this period.', 'paywallproject' ) ); ?>
			</section>

			<section class="ppaccess-card ppaccess-dashboard-card">
				<h2><?php esc_html_e( 'Paywall Displays by Type', 'paywallproject' ); ?></h2>
				<?php if ( empty( $display_types ) ) : ?>
					<p class="ppaccess-dashboard-empty"><?php esc_html_e( 'No paywall display data for this period.', 'paywallproject' ); ?></p>
				<?php else : ?>
					<table class="ppaccess-dashboard-table">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Type', 'paywallproject' ); ?></th>
								<th><?php esc_html_e( 'Why', 'paywallproject' ); ?></th>
								<th class="is-numeric"><?php esc_html_e( 'Displays', 'paywallproject' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $display_types as $row ) : ?>
								<tr>
									<td><?php echo esc_html( PaywallDisplay::type_label( (string) $row['type'] ) ); ?></td>
									<td><?php echo esc_html( PaywallDisplay::reason_label( (string) ( $row['reason'] ?? '' ) ) ); ?></td>
									<td class="is-numeric"><?php echo esc_html( number_format_i18n( (int) $row['displays'] ) ); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>
			</section>

			<section class="ppaccess-card ppaccess-dashboard-card">
				<h2><?php esc_html_e( 'Top Content by Paywall Displays', 'paywallproject' ); ?></h2>
				<?php
				$display_items = array();
				foreach ( $display_content as $row ) {
					$display_items[] = array(
						'label' => $this->post_link_html( (int) $row['post_id'] ),
						'value' => (int) $row['displays'],
						// Conversions stay visible as a caption rather than their own
						// column: the ranking is by displays, and a second number
						// competing for the same width is what made these unreadable.
						'meta'  => sprintf(
							/* translators: 1: conversions, 2: conversion rate */
							__( '%1$s conv · %2$s', 'paywallproject' ),
							number_format_i18n( (int) $row['conversions'] ),
							sprintf( '%.0f%%', (float) $row['rate'] * 100 )
						),
					);
				}
				$this->render_bar_rows( $display_items, __( 'No paywall display data for this period.', 'paywallproject' ) );
				?>
			</section>

			<section class="ppaccess-card ppaccess-dashboard-card">
				<h2><?php esc_html_e( 'Active Subscriptions by Level', 'paywallproject' ); ?></h2>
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

			<?php if ( $show_gifts ) : ?>
				<section class="ppaccess-card ppaccess-dashboard-card">
					<h2><?php esc_html_e( 'Gift Articles', 'paywallproject' ); ?></h2>
					<div style="display:flex;justify-content:space-between;gap:8px;margin:-8px 0 8px;color:var(--ppaccess-muted);font-size:12px;line-height:1.4">
						<span><?php echo esc_html( sprintf( /* translators: %d: number of days. */ __( 'Last %d days', 'paywallproject' ), $days ) ); ?></span>
					</div>
					<div style="display:flex;gap:16px;margin-bottom:12px;font-size:12px">
						<div><span style="color:var(--ppaccess-chart-free);font-weight:600"><?php echo esc_html( number_format_i18n( (int) $gift_stats['sent'] ) ); ?></span> <span style="color:var(--ppaccess-muted)">sent</span></div>
						<div><span style="color:var(--ppaccess-chart-converted);font-weight:600"><?php echo esc_html( number_format_i18n( (int) $gift_stats['opened'] ) ); ?></span> <span style="color:var(--ppaccess-muted)">opened</span></div>
						<div><span style="color:var(--ppaccess-chart-paid);font-weight:600"><?php echo esc_html( sprintf( '%.0f%%', (float) $gift_stats['open_rate'] * 100 ) ); ?></span> <span style="color:var(--ppaccess-muted)">open rate</span></div>
					</div>
					<?php if ( empty( $gift_content ) ) : ?>
						<p class="ppaccess-dashboard-empty"><?php esc_html_e( 'No articles have been gifted in this period.', 'paywallproject' ); ?></p>
					<?php else : ?>
						<table class="ppaccess-dashboard-table">
							<thead>
								<tr>
									<th><?php esc_html_e( 'Content', 'paywallproject' ); ?></th>
									<th class="is-numeric"><?php esc_html_e( 'Gifted', 'paywallproject' ); ?></th>
									<th class="is-numeric"><?php esc_html_e( 'Opened', 'paywallproject' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $gift_content as $row ) : ?>
									<tr>
										<td><?php echo wp_kses_post( $this->post_link_html( (int) $row['post_id'] ) ); ?></td>
										<td class="is-numeric"><?php echo esc_html( number_format_i18n( (int) $row['sent'] ) ); ?></td>
										<td class="is-numeric"><?php echo esc_html( number_format_i18n( (int) $row['opened'] ) ); ?></td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					<?php endif; ?>
				</section>
			<?php endif; ?>

			<?php if ( $show_recovery ) : ?>
				<section class="ppaccess-card ppaccess-dashboard-card" data-ppaccess-checkout-recovery>
					<h2><?php esc_html_e( 'Checkout Recovery', 'paywallproject' ); ?></h2>
					<div style="display:flex;justify-content:space-between;gap:8px;margin:-8px 0 8px;color:var(--ppaccess-muted);font-size:12px;line-height:1.4">
						<span><?php echo esc_html( sprintf( /* translators: %d: number of days. */ __( 'Last %d days', 'paywallproject' ), $days ) ); ?></span>
					</div>
					<div style="display:flex;gap:16px;margin-bottom:12px;font-size:12px">
						<div><span style="color:#E26B2C;font-weight:600" data-ppaccess-recovery-abandoned><?php echo esc_html( number_format_i18n( (int) $recovery_stats['abandoned'] ) ); ?></span> <span style="color:var(--ppaccess-muted)"><?php esc_html_e( 'abandoned', 'paywallproject' ); ?></span></div>
						<div><span style="color:var(--ppaccess-chart-converted);font-weight:600" data-ppaccess-recovery-recovered><?php echo esc_html( number_format_i18n( (int) $recovery_stats['recovered'] ) ); ?></span> <span style="color:var(--ppaccess-muted)"><?php esc_html_e( 'recovered', 'paywallproject' ); ?></span></div>
						<div><span style="color:var(--ppaccess-chart-paid);font-weight:600" data-ppaccess-recovery-rate><?php echo esc_html( sprintf( '%.0f%%', (float) $recovery_stats['rate'] * 100 ) ); ?></span> <span style="color:var(--ppaccess-muted)"><?php esc_html_e( 'recovery rate', 'paywallproject' ); ?></span></div>
					</div>
					<p class="ppaccess-dashboard-empty" style="margin:0"><?php esc_html_e( 'Abandoned: checkouts still unpaid when the first reminder came due. Recovered: those paid afterwards.', 'paywallproject' ); ?></p>
				</section>
			<?php endif; ?>

			<section class="ppaccess-card ppaccess-dashboard-card">
				<h2><?php esc_html_e( 'Missed Payments', 'paywallproject' ); ?></h2>
				<div style="display:flex;gap:16px;margin:-4px 0 12px;font-size:12px">
					<div><span style="color:#dc2626;font-weight:600"><?php echo esc_html( number_format_i18n( (int) $missed_summary['count'] ) ); ?></span> <span style="color:var(--ppaccess-muted)">past due</span></div>
					<div><span style="color:#dc2626;font-weight:600"><?php echo esc_html( $currency_formatter->format( (float) $missed_summary['amount'] ) ); ?></span> <span style="color:var(--ppaccess-muted)">at risk</span></div>
				</div>
				<?php if ( empty( $missed ) ) : ?>
					<p class="ppaccess-dashboard-empty"><?php esc_html_e( 'No subscribers are currently past due.', 'paywallproject' ); ?></p>
				<?php else : ?>
					<table class="ppaccess-dashboard-table">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Subscriber', 'paywallproject' ); ?></th>
								<th class="is-numeric"><?php esc_html_e( 'Amount', 'paywallproject' ); ?></th>
								<th><?php esc_html_e( 'Retries', 'paywallproject' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $missed as $row ) : ?>
								<tr>
									<td><a href="<?php echo esc_url( $this->subscriber_url( (int) $row['user_id'] ) ); ?>"><?php echo esc_html( (string) $row['user_email'] ); ?></a></td>
									<td class="is-numeric"><?php echo esc_html( $currency_formatter->format( (float) $row['amount'], (string) $row['currency'] ) ); ?></td>
									<td><?php echo $row['next_attempt'] > 0 ? esc_html( wp_date( get_option( 'date_format' ), (int) $row['next_attempt'] ) ) : esc_html__( 'Exhausted', 'paywallproject' ); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>
			</section>

			<?php if ( $quiet_ready ) : ?>
				<section class="ppaccess-card ppaccess-dashboard-card">
					<h2><?php esc_html_e( 'Going Quiet', 'paywallproject' ); ?></h2>
					<div style="display:flex;justify-content:space-between;gap:8px;margin:-8px 0 8px;color:var(--ppaccess-muted);font-size:12px;line-height:1.4">
						<span><?php esc_html_e( 'Paying subscribers with no reading in 30+ days', 'paywallproject' ); ?></span>
					</div>
					<?php if ( empty( $quiet_subs ) ) : ?>
						<p class="ppaccess-dashboard-empty"><?php esc_html_e( 'Every paying subscriber has read something recently.', 'paywallproject' ); ?></p>
					<?php else : ?>
						<div style="display:flex;gap:16px;margin-bottom:12px;font-size:12px">
							<div><span style="color:#E26B2C;font-weight:600"><?php echo esc_html( number_format_i18n( (int) $quiet_count ) ); ?></span> <span style="color:var(--ppaccess-muted)">gone quiet</span></div>
						</div>
						<table class="ppaccess-dashboard-table">
							<thead>
								<tr>
									<th><?php esc_html_e( 'Subscriber', 'paywallproject' ); ?></th>
									<th><?php esc_html_e( 'Last read', 'paywallproject' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $quiet_subs as $row ) : ?>
									<tr>
										<td><a href="<?php echo esc_url( admin_url( 'admin.php?page=ppaccess-subscriber-detail&user=' . (int) $row['user_id'] ) ); ?>"><?php echo esc_html( (string) $row['user_email'] ); ?></a></td>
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
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					<?php endif; ?>
				</section>
			<?php endif; ?>

			<section class="ppaccess-card ppaccess-dashboard-card">
				<h2><?php esc_html_e( 'Warm Leads', 'paywallproject' ); ?></h2>
				<div style="display:flex;justify-content:space-between;gap:8px;margin:-8px 0 8px;color:var(--ppaccess-muted);font-size:12px;line-height:1.4">
					<span><?php esc_html_e( 'Registered readers who never paid. Score weights recent paywall hits highest — today 1.0, a week ago 0.5.', 'paywallproject' ); ?></span>
				</div>
				<?php if ( empty( $leads ) ) : ?>
					<p class="ppaccess-dashboard-empty"><?php esc_html_e( 'No registered non-subscribers hit the paywall in this period.', 'paywallproject' ); ?></p>
				<?php else : ?>
					<table class="ppaccess-dashboard-table">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Reader', 'paywallproject' ); ?></th>
								<th class="is-numeric"><?php esc_html_e( 'Hits', 'paywallproject' ); ?></th>
								<th class="is-numeric" title="<?php esc_attr_e( 'Paywall hits weighted by how recent they are: today 1.0, a week ago 0.5, three weeks ago 0.25.', 'paywallproject' ); ?>"><?php esc_html_e( 'Score', 'paywallproject' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $leads as $row ) : ?>
								<tr>
									<td><a href="<?php echo esc_url( $this->subscriber_url( (int) $row['user_id'] ) ); ?>"><?php echo esc_html( (string) $row['user_email'] ); ?></a></td>
									<td class="is-numeric"><?php echo esc_html( number_format_i18n( (int) $row['hits'] ) ); ?></td>
									<td class="is-numeric"><?php echo esc_html( (string) $row['score'] ); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>
			</section>

			<section class="ppaccess-card ppaccess-dashboard-card">
				<h2><?php esc_html_e( 'Recent Reader Activity', 'paywallproject' ); ?></h2>
				<div style="display:flex;justify-content:space-between;gap:8px;margin:-8px 0 8px;color:var(--ppaccess-muted);font-size:12px;line-height:1.4">
					<span><?php esc_html_e( 'What registered readers have been opening', 'paywallproject' ); ?></span>
				</div>
				<?php if ( empty( $activity ) ) : ?>
					<p class="ppaccess-dashboard-empty"><?php esc_html_e( 'No article views recorded yet. Reading history builds from the point it was switched on.', 'paywallproject' ); ?></p>
				<?php else : ?>
					<table class="ppaccess-dashboard-table">
						<thead>
							<tr>
								<th><?php esc_html_e( 'When', 'paywallproject' ); ?></th>
								<th><?php esc_html_e( 'Reader', 'paywallproject' ); ?></th>
								<th><?php esc_html_e( 'Article', 'paywallproject' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $activity as $row ) : ?>
								<?php $seen_ts = strtotime( (string) $row['viewed_at'] . ' UTC' ); ?>
								<tr>
									<td style="white-space:nowrap"><?php echo is_int( $seen_ts ) ? esc_html( wp_date( get_option( 'date_format' ), $seen_ts ) ) : '&mdash;'; ?></td>
									<td><a href="<?php echo esc_url( $this->subscriber_url( (int) $row['user_id'] ) ); ?>"><?php echo esc_html( (string) $row['user_email'] ); ?></a></td>
									<td><?php echo wp_kses_post( $this->post_link_html( (int) $row['post_id'] ) ); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>
			</section>

			<section class="ppaccess-card ppaccess-dashboard-card">
				<h2><?php esc_html_e( 'Recent Subscribers', 'paywallproject' ); ?></h2>
				<?php if ( empty( $recent_subs ) ) : ?>
					<p class="ppaccess-dashboard-empty"><?php esc_html_e( 'No recent subscribers yet.', 'paywallproject' ); ?></p>
				<?php else : ?>
					<table class="ppaccess-dashboard-table">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Date', 'paywallproject' ); ?></th>
								<th><?php esc_html_e( 'Email', 'paywallproject' ); ?></th>
								<th><?php esc_html_e( 'Level', 'paywallproject' ); ?></th>
							</tr>
						</thead>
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
	}

	/**
	 * Renders a content conversion table.
	 *
	 * @param array<int,array<string,mixed>> $rows          Table rows.
	 * @param string                         $empty_message Message to show when empty.
	 * @return void
	 */
	private function render_content_conversion_table( array $rows, string $empty_message ): void {
		$items = array();
		foreach ( $rows as $row ) {
			$items[] = array(
				'label' => $this->post_link_html( (int) $row['post_id'] ),
				'value' => (int) $row['conversions'],
			);
		}
		$this->render_bar_rows( $items, $empty_message );
	}

	/**
	 * Returns an HTML link for a post.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	private function post_link_html( int $post_id ): string {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return '#' . esc_html( (string) $post_id );
		}
		$title = get_the_title( $post );
		if ( '' === $title ) {
			$title = sprintf(
				/* translators: %d: post ID */
				__( 'Post #%d', 'paywallproject' ),
				$post_id
			);
		}
		return sprintf(
			'<a href="%1$s">%2$s</a>',
			esc_url( get_edit_post_link( $post_id ) ),
			esc_html( $title )
		);
	}
}
