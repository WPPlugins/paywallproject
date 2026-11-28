<?php
/**
 * Subscriber detail page.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\Pages;

use PaywallProjectAccess\Admin\FormHandlers\SubscriptionActionHandler;
use PaywallProjectAccess\ArticleGifts\ArticleGiftService;
use PaywallProjectAccess\Database\DatabasePruner;
use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Insights\ReadingHistoryRepository;
use PaywallProjectAccess\Rss\FeedAccess;
use PaywallProjectAccess\Rss\SubscriberFeed;
use PaywallProjectAccess\Subscriptions\AddOns;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Subscriptions\SubscriptionService;
use PaywallProjectAccess\Subscriptions\TransactionRepository;
use PaywallProjectAccess\Support\ActorContext;
use PaywallProjectAccess\Support\AuditLog;
use PaywallProjectAccess\Support\Capabilities;
use PaywallProjectAccess\Support\CurrencyFormatter;
use PaywallProjectAccess\Support\Settings;

/**
 * Subscriber detail admin page.
 *
 * @package PaywallProjectAccess
 */
final class SubscriberDetailPage extends BasePage {

	/**
	 * The page slug.
	 *
	 * @var string
	 */
	protected string $slug = 'ppaccess-subscribers';

	/**
	 * The page title.
	 *
	 * @var string
	 */
	protected string $title = 'Subscriber detail';

	/**
	 * Renders the page content.
	 *
	 * @return void
	 */
	protected function render_content(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only display parameters (view, filter, paging); no state change.
		$user_id = isset( $_GET['user'] ) ? absint( wp_unslash( $_GET['user'] ) ) : 0;
		// phpcs:enable
		$subscriber = Subscriber::for_user( $user_id );
		if ( ! $subscriber ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Subscriber not found.', 'paywallproject' ) . '</p></div>';
			return;
		}
		$user = $subscriber->user;

		/** @var LevelRepository $levels */
		$levels = $this->container->get( LevelRepository::class );
		/** @var TransactionRepository $txn */
		$txn              = $this->container->get( TransactionRepository::class );
			$level        = $subscriber->level_id() ? $levels->find( $subscriber->level_id() ) : null;
			$transactions = $txn->recent_for_user( $user_id );
			$history      = $subscriber->status_history();
			/** @var CurrencyFormatter $currency_formatter */
			$currency_formatter = $this->container->get( CurrencyFormatter::class );

		/** @var Settings $settings */
		$settings        = $this->container->get( Settings::class );
		$mode            = (string) $settings->get( 'stripe_mode', 'test' );
		$stripe_root     = 'live' === $mode ? 'https://dashboard.stripe.com' : 'https://dashboard.stripe.com/test';
		$customer_id     = $subscriber->customer_id();
		$subscription_id = $subscriber->subscription_id();

		$avatar = get_avatar( $user->user_email, 56, '', '', array( 'class' => 'ppaccess-subscriber-avatar' ) );

		$this->maybe_render_settings_notice();
		?>
		<div class="ppaccess-detail-toolbar" style="display:flex;justify-content:space-between;align-items:center;gap:16px;margin-bottom:16px">
			<a class="ppaccess-back-link" href="<?php echo esc_url( admin_url( 'admin.php?page=ppaccess-subscribers' ) ); ?>" style="text-decoration:none;color:#50575e;font-size:13px;white-space:nowrap">
				← <?php esc_html_e( 'Back to subscribers', 'paywallproject' ); ?>
			</a>
			<div class="ppaccess-subscriber-jump" style="position:relative;width:320px;max-width:100%">
				<input
					type="search"
					id="ppaccess-subscriber-jump"
					autocomplete="off"
					placeholder="<?php esc_attr_e( 'Jump to subscriber by name, email, or ID…', 'paywallproject' ); ?>"
					aria-label="<?php esc_attr_e( 'Jump to subscriber', 'paywallproject' ); ?>"
					style="width:100%"
				/>
				<div id="ppaccess-subscriber-jump-results" class="ppaccess-jump-results" role="listbox" style="display:none"></div>
			</div>
		</div>

		<?php /* Hero card: avatar + email + status + Stripe IDs */ ?>
		<div class="ppaccess-card ppaccess-subscriber-hero" style="display:grid;grid-template-columns:auto 1fr auto auto;gap:24px;align-items:center;margin-bottom:16px">
			<div class="ppaccess-subscriber-hero-avatar" style="width:56px;height:56px;border-radius:50%;background:#eef2ff;overflow:hidden;display:flex;align-items:center;justify-content:center">
				<?php
				if ( $avatar ) {
					echo wp_kses( $avatar, \PaywallProjectAccess\Support\AllowedHtml::image() );
				} else {
					echo '<svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="#1e2747" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="8" r="4"/><path d="M4 21v-1a8 8 0 0 1 16 0v1"/></svg>';
				}
				?>
			</div>
			<?php
			$first_name = (string) get_user_meta( $user_id, 'first_name', true );
			$last_name  = (string) get_user_meta( $user_id, 'last_name', true );
			$full_name  = trim( $first_name . ' ' . $last_name );
			?>
		<div class="ppaccess-subscriber-hero-meta">
				<h2 style="margin:0 0 4px 0;font-size:20px"><?php echo $full_name ? esc_html( $full_name ) : esc_html( $user->user_email ); ?></h2>
				<?php if ( $full_name ) : ?>
					<div style="font-size:13px;color:#6b7280;margin-bottom:8px"><?php echo esc_html( $user->user_email ); ?></div>
				<?php endif; ?>
				<div style="display:flex;gap:18px;align-items:center;font-size:13px;color:#50575e">
					<span><strong><?php esc_html_e( 'Status', 'paywallproject' ); ?></strong> <span class="ppaccess-status-badge ppaccess-status-<?php echo esc_attr( $subscriber->status() ); ?>" style="margin-left:6px"><?php echo esc_html( $subscriber->status() ); ?></span></span>
					<span><strong><?php esc_html_e( 'Expires', 'paywallproject' ); ?></strong> <span style="margin-left:6px;color:#1f2937"><?php echo $subscriber->expires_at() ? esc_html( wp_date( 'Y-m-d', $subscriber->expires_at() ) ) : esc_html__( 'Never', 'paywallproject' ); ?></span></span>
				</div>
			</div>
			<div class="ppaccess-subscriber-hero-id" style="text-align:left;border-left:1px solid #eef2f7;padding-left:18px<?php echo '' === $customer_id ? ';display:none' : ''; ?>">
				<div style="font-size:11px;font-weight:600;text-transform:uppercase;letter-spacing:.05em;color:#6b7280;margin-bottom:4px"><?php esc_html_e( 'Subscriber ID', 'paywallproject' ); ?></div>
				<code style="font-size:12px"><?php echo esc_html( $customer_id ); ?></code>
				<?php if ( '' !== $customer_id ) : ?>
					<div style="margin-top:4px"><a href="<?php echo esc_url( $stripe_root . '/customers/' . rawurlencode( $customer_id ) ); ?>" target="_blank" rel="noopener" style="font-size:12px"><?php esc_html_e( 'View in Stripe', 'paywallproject' ); ?> ↗</a></div>
				<?php endif; ?>
			</div>
			<div class="ppaccess-subscriber-hero-id" style="text-align:left;border-left:1px solid #eef2f7;padding-left:18px<?php echo '' === $subscription_id ? ';display:none' : ''; ?>">
				<div style="font-size:11px;font-weight:600;text-transform:uppercase;letter-spacing:.05em;color:#6b7280;margin-bottom:4px"><?php esc_html_e( 'Subscription ID', 'paywallproject' ); ?></div>
				<code style="font-size:12px"><?php echo esc_html( $subscription_id ); ?></code>
				<?php if ( '' !== $subscription_id ) : ?>
					<div style="margin-top:4px"><a href="<?php echo esc_url( $stripe_root . '/subscriptions/' . rawurlencode( $subscription_id ) ); ?>" target="_blank" rel="noopener" style="font-size:12px"><?php esc_html_e( 'View in Stripe', 'paywallproject' ); ?> ↗</a></div>
				<?php endif; ?>
			</div>
		</div>

		<?php /* Two-column grid: form left, status history right */ ?>
		<div class="ppaccess-detail-grid" style="display:grid;grid-template-columns:minmax(0, 1fr) 360px;gap:16px;align-items:start">
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ppaccess-card">
				<?php wp_nonce_field( 'ppaccess_save_subscriber' ); ?>
				<input type="hidden" name="action" value="ppaccess_save_subscriber">
				<input type="hidden" name="user_id" value="<?php echo (int) $user_id; ?>">
				<h3 style="margin-top:0"><?php esc_html_e( 'Manual edit', 'paywallproject' ); ?></h3>
				<div class="ppaccess-form-row">
					<label for="ppaccess-subscriber-email"><?php esc_html_e( 'Email', 'paywallproject' ); ?></label>
					<div>
						<input id="ppaccess-subscriber-email" name="email" type="email" class="regular-text" required value="<?php echo esc_attr( $user->user_email ); ?>">
						<p class="description"><?php esc_html_e( 'This is the subscriber’s login and the address used for account notices. Changing it also updates the linked Stripe customer, if one is connected.', 'paywallproject' ); ?></p>
					</div>
				</div>
				<div class="ppaccess-form-row">
					<label><?php esc_html_e( 'First name', 'paywallproject' ); ?></label>
					<div><input name="first_name" type="text" class="regular-text" value="<?php echo esc_attr( (string) get_user_meta( $user_id, 'first_name', true ) ); ?>"></div>
				</div>
				<div class="ppaccess-form-row">
					<label><?php esc_html_e( 'Last name', 'paywallproject' ); ?></label>
					<div><input name="last_name" type="text" class="regular-text" value="<?php echo esc_attr( (string) get_user_meta( $user_id, 'last_name', true ) ); ?>"></div>
				</div>
				<div class="ppaccess-form-row">
					<label><?php esc_html_e( 'Status', 'paywallproject' ); ?></label>
					<div>
						<select name="status">
							<?php
							$current_status   = $subscriber->status();
							$admin_statuses   = array( Subscriber::STATUS_ACTIVE, Subscriber::STATUS_CANCELED );
							$statuses_to_show = in_array( $current_status, $admin_statuses, true )
								? $admin_statuses
								: array_unique( array_merge( array( $current_status ), $admin_statuses ) );
							foreach ( $statuses_to_show as $s ) :
								?>
								<option value="<?php echo esc_attr( $s ); ?>" <?php selected( $current_status, $s ); ?>><?php echo esc_html( ucfirst( str_replace( '_', ' ', $s ) ) ); ?></option>
							<?php endforeach; ?>
						</select>
						<?php if ( ! in_array( $current_status, $admin_statuses, true ) ) : ?>
							<p class="description"><?php echo esc_html( sprintf( /* translators: %s: subscription status. */ __( 'Current status "%s" was set by Stripe. You can switch to Active or Canceled.', 'paywallproject' ), $current_status ) ); ?></p>
						<?php endif; ?>
					</div>
				</div>
				<div class="ppaccess-form-row">
					<label><?php esc_html_e( 'Level', 'paywallproject' ); ?></label>
					<div>
						<select name="level_id">
							<option value="0">—</option>
							<?php foreach ( $levels->all() as $l ) : ?>
								<?php if ( $l->addon ) : ?>
									<?php continue; ?>
								<?php endif; ?>
								<option value="<?php echo (int) $l->id; ?>" <?php selected( $subscriber->level_id(), $l->id ); ?>><?php echo esc_html( $l->name ); ?></option>
							<?php endforeach; ?>
						</select>
					</div>
				</div>
				<div class="ppaccess-form-row">
					<label><?php esc_html_e( 'Expires (date)', 'paywallproject' ); ?></label>
					<div>
						<input name="expires" type="date" value="<?php echo esc_attr( $subscriber->expires_at() ? wp_date( 'Y-m-d', $subscriber->expires_at() ) : '' ); ?>">
						<p class="description"><?php esc_html_e( 'Leave empty for never expires.', 'paywallproject' ); ?></p>
					</div>
				</div>
				<div class="ppaccess-form-row">
					<label for="stripe_customer_id"><?php esc_html_e( 'Subscriber ID', 'paywallproject' ); ?></label>
					<div>
						<input id="stripe_customer_id" name="stripe_customer_id" type="text" class="regular-text" value="<?php echo esc_attr( $customer_id ); ?>" placeholder="cus_…">
						<p class="description"><?php esc_html_e( 'Stripe customer ID. Clear this field to disconnect the subscriber from Stripe locally — the customer record in Stripe is not deleted.', 'paywallproject' ); ?></p>
					</div>
				</div>
				<div class="ppaccess-form-row">
					<label for="stripe_subscription_id"><?php esc_html_e( 'Subscription ID', 'paywallproject' ); ?></label>
					<div>
						<input id="stripe_subscription_id" name="stripe_subscription_id" type="text" class="regular-text" value="<?php echo esc_attr( $subscription_id ); ?>" placeholder="sub_…">
						<p class="description"><?php esc_html_e( 'Leave empty for non-recurring or to detach the subscription locally.', 'paywallproject' ); ?></p>
					</div>
				</div>
				<?php $ship_meta = (array) get_user_meta( $user_id, '_ppaccess_shipping_address', true ); ?>
			<h3 style="margin-top:24px;margin-bottom:8px"><?php esc_html_e( 'Shipping address', 'paywallproject' ); ?></h3>
			<div class="ppaccess-form-row">
				<label><?php esc_html_e( 'Name', 'paywallproject' ); ?></label>
				<div><input name="shipping_name" type="text" class="regular-text" value="<?php echo esc_attr( (string) ( $ship_meta['name'] ?? '' ) ); ?>"></div>
			</div>
			<div class="ppaccess-form-row">
				<label><?php esc_html_e( 'Line 1', 'paywallproject' ); ?></label>
				<div><input name="shipping_line1" type="text" class="regular-text" value="<?php echo esc_attr( (string) ( $ship_meta['line1'] ?? '' ) ); ?>"></div>
			</div>
			<div class="ppaccess-form-row">
				<label><?php esc_html_e( 'Line 2', 'paywallproject' ); ?></label>
				<div><input name="shipping_line2" type="text" class="regular-text" value="<?php echo esc_attr( (string) ( $ship_meta['line2'] ?? '' ) ); ?>"></div>
			</div>
			<div class="ppaccess-form-row">
				<label><?php esc_html_e( 'City', 'paywallproject' ); ?></label>
				<div><input name="shipping_city" type="text" class="regular-text" value="<?php echo esc_attr( (string) ( $ship_meta['city'] ?? '' ) ); ?>"></div>
			</div>
			<div class="ppaccess-form-row">
				<label><?php esc_html_e( 'State / Province', 'paywallproject' ); ?></label>
				<div><input name="shipping_state" type="text" class="regular-text" value="<?php echo esc_attr( (string) ( $ship_meta['state'] ?? '' ) ); ?>"></div>
			</div>
			<div class="ppaccess-form-row">
				<label><?php esc_html_e( 'Postal code', 'paywallproject' ); ?></label>
				<div><input name="shipping_postal_code" type="text" class="regular-text" value="<?php echo esc_attr( (string) ( $ship_meta['postal_code'] ?? '' ) ); ?>"></div>
			</div>
			<div class="ppaccess-form-row">
				<label><?php esc_html_e( 'Country', 'paywallproject' ); ?></label>
				<div><input name="shipping_country" type="text" class="regular-text" maxlength="2" placeholder="US" value="<?php echo esc_attr( (string) ( $ship_meta['country'] ?? '' ) ); ?>"></div>
			</div>
			<?php $bill_meta = (array) get_user_meta( $user_id, '_ppaccess_address', true ); ?>
			<h3 style="margin-top:24px;margin-bottom:8px"><?php esc_html_e( 'Billing address', 'paywallproject' ); ?></h3>
			<div class="ppaccess-form-row">
				<label><?php esc_html_e( 'Line 1', 'paywallproject' ); ?></label>
				<div><input name="billing_line1" type="text" class="regular-text" value="<?php echo esc_attr( (string) ( $bill_meta['line1'] ?? '' ) ); ?>"></div>
			</div>
			<div class="ppaccess-form-row">
				<label><?php esc_html_e( 'Line 2', 'paywallproject' ); ?></label>
				<div><input name="billing_line2" type="text" class="regular-text" value="<?php echo esc_attr( (string) ( $bill_meta['line2'] ?? '' ) ); ?>"></div>
			</div>
			<div class="ppaccess-form-row">
				<label><?php esc_html_e( 'City', 'paywallproject' ); ?></label>
				<div><input name="billing_city" type="text" class="regular-text" value="<?php echo esc_attr( (string) ( $bill_meta['city'] ?? '' ) ); ?>"></div>
			</div>
			<div class="ppaccess-form-row">
				<label><?php esc_html_e( 'State / Province', 'paywallproject' ); ?></label>
				<div><input name="billing_state" type="text" class="regular-text" value="<?php echo esc_attr( (string) ( $bill_meta['state'] ?? '' ) ); ?>"></div>
			</div>
			<div class="ppaccess-form-row">
				<label><?php esc_html_e( 'Postal code', 'paywallproject' ); ?></label>
				<div><input name="billing_postal_code" type="text" class="regular-text" value="<?php echo esc_attr( (string) ( $bill_meta['postal_code'] ?? '' ) ); ?>"></div>
			</div>
			<div class="ppaccess-form-row">
				<label><?php esc_html_e( 'Country', 'paywallproject' ); ?></label>
				<div><input name="billing_country" type="text" class="regular-text" maxlength="2" placeholder="US" value="<?php echo esc_attr( (string) ( $bill_meta['country'] ?? '' ) ); ?>"></div>
			</div>
			<h3 style="margin-top:24px;margin-bottom:8px"><?php esc_html_e( 'Phone', 'paywallproject' ); ?></h3>
			<div class="ppaccess-form-row">
				<label for="subscriber_phone"><?php esc_html_e( 'Phone number', 'paywallproject' ); ?></label>
				<div><input id="subscriber_phone" name="phone" type="tel" class="regular-text" value="<?php echo esc_attr( (string) get_user_meta( $user_id, '_ppaccess_phone', true ) ); ?>"></div>
			</div>
			<button class="ppaccess-button" type="submit"><?php esc_html_e( 'Save changes', 'paywallproject' ); ?></button>
			</form>
		<?php if ( '' !== $subscription_id ) : ?>
			<?php
			\PaywallProjectAccess\Support\InlineAssets::script(
				<<<'PPACCESS_JS'
			(function () {
				var statusSel = document.querySelector( 'select[name="status"]' );
				if ( ! statusSel ) return;
				// Ask only when the status changes to Canceled, not on every save of a canceled subscriber.
				var initial = statusSel.value;
				statusSel.closest( 'form' ).addEventListener( 'submit', function ( e ) {
					if ( statusSel.value === 'canceled' && initial !== 'canceled' && ! window.confirm( __PPACCESS_CANCEL_CONFIRM__ ) ) {
						e.preventDefault();
					}
				} );
			}());
			PPACCESS_JS,
				array(),
				array(
					'__PPACCESS_CANCEL_CONFIRM__' => sprintf(
						/* translators: %s: Stripe subscription ID, such as sub_123. */
						__( "Cancel this subscriber's Stripe subscription (%s) now?\n\nAccess and billing end at once, in Stripe and here. This can't be undone: to come back, the subscriber needs a new subscription.", 'paywallproject' ),
						$subscription_id
					),
				)
			);
			?>
			<?php endif; ?>

			<div class="ppaccess-detail-side" style="display:flex;flex-direction:column;gap:16px">
			<?php $this->render_subscription_actions( $subscriber ); ?>
			<div class="ppaccess-card ppaccess-status-history">
				<h3 style="margin-top:0"><?php esc_html_e( 'Status history', 'paywallproject' ); ?></h3>
				<?php if ( empty( $history ) ) : ?>
					<p class="description"><?php esc_html_e( 'No status changes recorded yet.', 'paywallproject' ); ?></p>
				<?php else : ?>
					<ul class="ppaccess-timeline" style="list-style:none;margin:0;padding:0">
						<?php $reversed = array_reverse( $history ); foreach ( $reversed as $i => $entry ) : ?>
							<?php $is_last = ( ( count( $reversed ) - 1 ) === $i ); ?>
							<li style="position:relative;padding-left:24px;<?php echo $is_last ? '' : 'padding-bottom:18px;'; ?>">
								<span style="position:absolute;left:0;top:4px;width:10px;height:10px;border-radius:50%;background:<?php echo $is_last ? '#9ca3af' : '#10b981'; ?>;border:2px solid #fff;box-shadow:0 0 0 1px <?php echo $is_last ? '#9ca3af' : '#10b981'; ?>"></span>
								<?php if ( ! $is_last ) : ?>
									<span style="position:absolute;left:4px;top:14px;bottom:-4px;width:2px;background:#e5e7eb"></span>
								<?php endif; ?>
								<div style="display:flex;justify-content:space-between;align-items:flex-start;gap:8px">
									<div style="flex:1;min-width:0">
										<div style="font-size:12px;color:#6b7280"><?php echo esc_html( wp_date( 'Y-m-d H:i', (int) $entry['ts'] ) ); ?></div>
										<?php if ( 'renewal' === ( $entry['source'] ?? '' ) ) : ?>
											<div style="font-size:13px;color:#1f2937;margin-top:2px"><strong><?php esc_html_e( 'Renewed', 'paywallproject' ); ?></strong></div>
										<?php else : ?>
											<div style="font-size:13px;color:#1f2937;margin-top:2px"><strong><?php echo esc_html( (string) ( $entry['from'] ? $entry['from'] : '—' ) ); ?></strong> → <strong><?php echo esc_html( (string) $entry['to'] ); ?></strong></div>
										<?php endif; ?>
									</div>
									<span style="font-size:12px;color:#9ca3af"><?php echo esc_html( (string) $entry['source'] ); ?></span>
								</div>
							</li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
			</div>
			</div>
		</div>

		<?php $this->render_audit_history( $user_id ); ?>

		<div class="ppaccess-card" style="margin-top:16px">
			<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px">
				<h3 style="margin:0"><?php esc_html_e( 'Transactions', 'paywallproject' ); ?></h3>
				<a class="button button-secondary button-small" href="<?php echo esc_url( admin_url( 'admin.php?page=ppaccess-transactions&user_id=' . $user_id ) ); ?>"><?php esc_html_e( 'View all transactions', 'paywallproject' ); ?></a>
			</div>
			<?php if ( empty( $transactions ) ) : ?>
				<p class="description"><?php esc_html_e( 'No transactions recorded.', 'paywallproject' ); ?></p>
			<?php else : ?>
				<table class="wp-list-table widefat striped">
					<thead><tr>
						<th><?php esc_html_e( 'Date', 'paywallproject' ); ?></th>
						<th><?php esc_html_e( 'Amount', 'paywallproject' ); ?></th>
						<th><?php esc_html_e( 'Status', 'paywallproject' ); ?></th>
						<th><?php esc_html_e( 'Ref', 'paywallproject' ); ?></th>
					</tr></thead>
					<tbody>
					<?php foreach ( $transactions as $t ) : ?>
						<tr>
							<td><?php echo esc_html( (string) $t['created_at'] ); ?></td>
								<td><?php echo esc_html( $currency_formatter->format( (float) $t['amount'], (string) $t['currency'] ) . ' ' . (string) $t['currency'] ); ?></td>
							<td><span class="ppaccess-status-badge ppaccess-status-<?php echo esc_attr( (string) $t['status'] ); ?>"><?php echo esc_html( 'partially_refunded' === $t['status'] ? __( 'Partially refunded', 'paywallproject' ) : (string) $t['status'] ); ?></span></td>
							<td><code style="font-size:11px"><?php $ref = $t['gateway_txn_id'] ? $t['gateway_txn_id'] : ( $t['gateway_session_id'] ? $t['gateway_session_id'] : '' ); ?>
								<?php echo esc_html( (string) $ref ); ?></code></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>

		<?php $this->render_addons( $user_id, $levels, $stripe_root ); ?>
		<?php $this->render_extras( $user_id, $stripe_root ); ?>
		<?php $this->render_article_gifts( $user_id ); ?>
		<?php $this->render_rss_feed( $user_id ); ?>
		<?php $this->render_reading_history( $user_id ); ?>

		<?php
		$phone = (string) get_user_meta( $user_id, '_ppaccess_phone', true );
		if ( '' !== $phone ) :
			?>
		<div class="ppaccess-card" style="margin-top:16px">
			<h3 style="margin-top:0"><?php esc_html_e( 'Phone', 'paywallproject' ); ?></h3>
			<p style="font-size:13px;color:#1f2937;margin:0"><?php echo esc_html( $phone ); ?></p>
		</div>
		<?php endif; ?>
		<?php
	}

	/**
	 * The subscriber's extras and orders, read-only.
	 *
	 * @param int    $user_id     Subscriber.
	 * @param string $stripe_root Stripe dashboard root for the site's mode.
	 * @return void
	 */
	private function render_extras( int $user_id, string $stripe_root ): void {
		if ( ! $this->container->has( \PaywallProjectAccess\Extras\ExtraOrders::class ) ) {
			return;
		}
		$orders = $this->container->get( \PaywallProjectAccess\Extras\ExtraOrders::class )->for_user( $user_id );
		$orders = array_values( array_filter( $orders, static fn( $o ) => \PaywallProjectAccess\Domain\ExtraOrder::INCOMPLETE !== $o->status ) );
		if ( array() === $orders ) {
			return;
		}
		$extras = $this->container->get( \PaywallProjectAccess\Extras\ExtraRepository::class );
		$labels = array(
			'paid'           => __( 'To ship', 'paywallproject' ),
			'shipped'        => __( 'Shipped', 'paywallproject' ),
			'refunded'       => __( 'Refunded', 'paywallproject' ),
			'active'         => __( 'Active', 'paywallproject' ),
			'pending_cancel' => __( 'Ends at period end', 'paywallproject' ),
			'past_due'       => __( 'Past due', 'paywallproject' ),
			'canceled'       => __( 'Canceled', 'paywallproject' ),
		);
		?>
		<div class="ppaccess-card ppaccess-subscriber-extras" style="margin-top:16px">
			<h3 style="margin-top:0"><?php esc_html_e( 'Products and orders', 'paywallproject' ); ?></h3>
			<table class="wp-list-table widefat striped">
				<thead><tr>
					<th><?php esc_html_e( 'Product', 'paywallproject' ); ?></th>
					<th><?php esc_html_e( 'Status', 'paywallproject' ); ?></th>
					<th><?php esc_html_e( 'Renews / shipped', 'paywallproject' ); ?></th>
					<th><?php esc_html_e( 'Stripe', 'paywallproject' ); ?></th>
				</tr></thead>
				<tbody>
				<?php foreach ( $orders as $order ) : ?>
					<?php
					$extra = $extras->find( $order->extra_id );
					$when  = $order->is_recurring() ? $order->expires_at : $order->shipped_at;
					?>
					<tr>
						<td><?php echo esc_html( ( $extra ? $extra->name : '#' . $order->extra_id ) . ( '' !== $order->size ? ' · ' . $order->size : '' ) ); ?></td>
						<td><?php echo esc_html( $labels[ $order->status ] ?? $order->status ); ?></td>
						<td><?php echo $when > 0 ? esc_html( wp_date( 'Y-m-d', $when ) ) : '—'; ?><?php echo '' !== $order->tracking_number ? ' · ' . esc_html( trim( $order->carrier . ' ' . $order->tracking_number ) ) : ''; ?></td>
						<td>
							<?php if ( '' !== $order->subscription_id ) : ?>
								<a href="<?php echo esc_url( $stripe_root . '/subscriptions/' . rawurlencode( $order->subscription_id ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'View in Stripe', 'paywallproject' ); ?> ↗</a>
							<?php elseif ( '' !== $order->payment_intent_id ) : ?>
								<a href="<?php echo esc_url( $stripe_root . '/payments/' . rawurlencode( $order->payment_intent_id ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'View in Stripe', 'paywallproject' ); ?> ↗</a>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/**
	 * The subscriber's add-ons, read-only.
	 *
	 * @param int             $user_id     Subscriber.
	 * @param LevelRepository $levels      Levels.
	 * @param string          $stripe_root Stripe dashboard root for the site's mode.
	 * @return void
	 */
	private function render_addons( int $user_id, LevelRepository $levels, string $stripe_root ): void {
		$addons = AddOns::for_user( $user_id );
		if ( array() === $addons ) {
			return;
		}
		?>
		<div class="ppaccess-card ppaccess-subscriber-addons" style="margin-top:16px">
			<h3 style="margin-top:0"><?php esc_html_e( 'Add-ons', 'paywallproject' ); ?></h3>
			<table class="wp-list-table widefat striped">
				<thead><tr>
					<th><?php esc_html_e( 'Level', 'paywallproject' ); ?></th>
					<th><?php esc_html_e( 'Status', 'paywallproject' ); ?></th>
					<th><?php esc_html_e( 'Renews / ends', 'paywallproject' ); ?></th>
					<th><?php esc_html_e( 'Stripe subscription', 'paywallproject' ); ?></th>
					<th><?php esc_html_e( 'Since', 'paywallproject' ); ?></th>
					<th><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'paywallproject' ); ?></span></th>
				</tr></thead>
				<tbody>
				<?php foreach ( $addons as $addon ) : ?>
					<?php $level = $levels->find( $addon->level_id ); ?>
					<tr data-addon-id="<?php echo esc_attr( (string) $addon->id ); ?>">
						<td><?php echo esc_html( $level ? $level->name : '#' . $addon->level_id ); ?></td>
						<td><span class="ppaccess-status-badge ppaccess-status-<?php echo esc_attr( $addon->status ); ?>"><?php echo esc_html( ucfirst( str_replace( '_', ' ', $addon->status ) ) ); ?></span></td>
						<td><?php echo $addon->expires_at > 0 ? esc_html( wp_date( 'Y-m-d', $addon->expires_at ) ) : esc_html__( 'Never', 'paywallproject' ); ?></td>
						<td>
							<?php if ( $addon->is_recurring() ) : ?>
								<code style="font-size:11px"><?php echo esc_html( $addon->subscription_id ); ?></code>
								<a href="<?php echo esc_url( $stripe_root . '/subscriptions/' . rawurlencode( $addon->subscription_id ) ); ?>" target="_blank" rel="noopener" style="font-size:12px;margin-left:6px"><?php esc_html_e( 'View in Stripe', 'paywallproject' ); ?> ↗</a>
							<?php else : ?>
								<span class="description"><?php esc_html_e( 'One-time payment', 'paywallproject' ); ?></span>
							<?php endif; ?>
						</td>
						<td><?php echo esc_html( $addon->created_at ); ?></td>
						<td style="text-align:right;white-space:nowrap">
							<?php
							$ppaccess_addon_op = null;
							if ( current_user_can( Capabilities::MANAGE_SUBSCRIPTIONS ) ) {
								if ( $addon->can_cancel() ) {
									$ppaccess_addon_op = array( \PaywallProjectAccess\Admin\FormHandlers\AddOnActionHandler::CANCEL, __( 'Cancel at period end', 'paywallproject' ) );
								} elseif ( $addon->is_recurring() && \PaywallProjectAccess\Domain\Subscriber::STATUS_PENDING_CANCEL === $addon->status ) {
									$ppaccess_addon_op = array( \PaywallProjectAccess\Admin\FormHandlers\AddOnActionHandler::RESUME, __( 'Resume', 'paywallproject' ) );
								}
							}
							?>
							<?php if ( null !== $ppaccess_addon_op ) : ?>
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin:0">
									<?php wp_nonce_field( \PaywallProjectAccess\Admin\FormHandlers\AddOnActionHandler::nonce_action( $user_id ) ); ?>
									<input type="hidden" name="action" value="ppaccess_addon_action">
									<input type="hidden" name="user_id" value="<?php echo (int) $user_id; ?>">
									<input type="hidden" name="addon_id" value="<?php echo (int) $addon->id; ?>">
									<input type="hidden" name="op" value="<?php echo esc_attr( $ppaccess_addon_op[0] ); ?>">
									<button type="submit" class="button button-small"><?php echo esc_html( $ppaccess_addon_op[1] ); ?></button>
								</form>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/**
	 * Render the Cancel at period end, Cancel now, and Resume buttons that
	 * apply to the subscriber's status.
	 *
	 * @param Subscriber $subscriber Subscriber.
	 * @return void
	 */
	private function render_subscription_actions( Subscriber $subscriber ): void {
		if ( ! current_user_can( Capabilities::MANAGE_SUBSCRIPTIONS ) ) {
			return;
		}
		if ( $this->container->get( SubscriptionService::class )->is_external_subscription( $subscriber ) ) {
			?>
			<div class="ppaccess-card ppaccess-subscription-actions">
				<h3 style="margin-top:0"><?php esc_html_e( 'Subscription', 'paywallproject' ); ?></h3>
				<p class="description" style="margin:0"><?php esc_html_e( 'This subscription is managed in WooCommerce. Change it in WooCommerce.', 'paywallproject' ); ?></p>
			</div>
			<?php
			return;
		}
		$status  = $subscriber->status();
		$billing = in_array( $status, array( Subscriber::STATUS_ACTIVE, Subscriber::STATUS_TRIALING, Subscriber::STATUS_PAST_DUE ), true );
		$pending = Subscriber::STATUS_PENDING_CANCEL === $status;
		$ops     = array();
		if ( $pending && '' !== $subscriber->subscription_id() ) {
			$ops[ SubscriptionActionHandler::RESUME ] = __( 'Resume', 'paywallproject' );
		}
		if ( $billing ) {
			$ops[ SubscriptionActionHandler::CANCEL_PERIOD_END ] = __( 'Cancel at period end', 'paywallproject' );
		}
		if ( $billing || $pending ) {
			$ops[ SubscriptionActionHandler::CANCEL_NOW ] = __( 'Cancel now', 'paywallproject' );
		}
		if ( array() === $ops ) {
			return;
		}
		?>
		<div class="ppaccess-card ppaccess-subscription-actions">
			<h3 style="margin-top:0"><?php esc_html_e( 'Subscription', 'paywallproject' ); ?></h3>
			<?php if ( $pending ) : ?>
				<p class="description" style="margin-top:0">
					<?php
					echo $subscriber->expires_at()
						/* translators: %s: date the subscription ends. */
						? esc_html( sprintf( __( 'Set to cancel at the end of the paid period, on %s.', 'paywallproject' ), wp_date( 'Y-m-d', $subscriber->expires_at() ) ) )
						: esc_html__( 'Set to cancel at the end of the paid period.', 'paywallproject' );
					?>
				</p>
			<?php endif; ?>
			<div style="display:flex;gap:8px;flex-wrap:wrap">
				<?php foreach ( $ops as $op => $label ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin:0">
						<?php wp_nonce_field( SubscriptionActionHandler::nonce_action( $subscriber->id() ) ); ?>
						<input type="hidden" name="action" value="ppaccess_subscription_action">
						<input type="hidden" name="user_id" value="<?php echo (int) $subscriber->id(); ?>">
						<input type="hidden" name="op" value="<?php echo esc_attr( $op ); ?>">
						<button type="submit" class="button"<?php echo SubscriptionActionHandler::CANCEL_NOW === $op ? ' data-ppaccess-confirm="' . esc_attr__( 'Cancel this subscription now? Access and billing end at once, in Stripe and here.', 'paywallproject' ) . '"' : ''; ?>><?php echo esc_html( $label ); ?></button>
					</form>
				<?php endforeach; ?>
			</div>
			<?php
			\PaywallProjectAccess\Support\InlineAssets::script(
				<<<'PPACCESS_JS'
			document.querySelectorAll( '[data-ppaccess-confirm]' ).forEach( function ( button ) {
				button.closest( 'form' ).addEventListener( 'submit', function ( e ) {
					if ( ! window.confirm( button.getAttribute( 'data-ppaccess-confirm' ) ) ) {
						e.preventDefault();
					}
				} );
			} );
			PPACCESS_JS
			);
			?>
		</div>
		<?php
	}

	/**
	 * Where an action came from, in words: "self_service" is the reader in
	 * My Account, "mcp" an AI assistant.
	 *
	 * @param string $channel ActorContext channel.
	 * @return string
	 */
	private static function channel_label( string $channel ): string {
		$labels = array(
			ActorContext::CHANNEL_ADMIN        => __( 'Admin', 'paywallproject' ),
			ActorContext::CHANNEL_SELF_SERVICE => __( 'My Account', 'paywallproject' ),
			ActorContext::CHANNEL_MCP          => __( 'AI assistant', 'paywallproject' ),
			ActorContext::CHANNEL_CLI          => __( 'WP-CLI', 'paywallproject' ),
			ActorContext::CHANNEL_WEBHOOK      => __( 'Stripe', 'paywallproject' ),
		);
		return $labels[ $channel ] ?? $channel;
	}

	/**
	 * An operation id ("paywallproject/change-plan", "change_plan") as words.
	 *
	 * @param string $operation Audit operation.
	 * @return string
	 */
	private static function operation_label( string $operation ): string {
		$words = trim( str_replace( array( '-', '_' ), ' ', (string) preg_replace( '#^paywallproject/#', '', $operation ) ) );
		return '' !== $words ? ucfirst( $words ) : $operation;
	}

	/**
	 * The result badge's text.
	 *
	 * @param string $result Audit result.
	 * @return string
	 */
	private static function result_label( string $result ): string {
		$labels = array(
			'succeeded' => __( 'Succeeded', 'paywallproject' ),
			'failed'    => __( 'Failed', 'paywallproject' ),
		);
		return $labels[ $result ] ?? $result;
	}

	/**
	 * Render the subscriber's audit rows.
	 *
	 * @param int $user_id Subscriber user id.
	 * @return void
	 */
	private function render_audit_history( int $user_id ): void {
		$rows = $this->container->get( AuditLog::class )->for_target( 'subscriber', (string) $user_id, 20 );
		cache_users( array_unique( array_filter( array_map( static fn( array $row ): int => (int) $row['actor_user_id'], $rows ) ) ) );
		?>
		<div class="ppaccess-card ppaccess-audit-history" style="margin-top:16px">
			<h3 style="margin-top:0"><?php esc_html_e( 'History', 'paywallproject' ); ?></h3>
			<?php if ( array() === $rows ) : ?>
				<p class="description"><?php esc_html_e( 'No staff or account actions recorded yet.', 'paywallproject' ); ?></p>
			<?php else : ?>
				<table class="wp-list-table widefat striped">
					<thead><tr>
						<th><?php esc_html_e( 'Date', 'paywallproject' ); ?></th>
						<th><?php esc_html_e( 'Action', 'paywallproject' ); ?></th>
						<th><?php esc_html_e( 'By', 'paywallproject' ); ?></th>
						<th><?php esc_html_e( 'Via', 'paywallproject' ); ?></th>
						<th><?php esc_html_e( 'Result', 'paywallproject' ); ?></th>
					</tr></thead>
					<tbody>
					<?php foreach ( $rows as $row ) : ?>
						<?php
						$input = json_decode( (string) $row['input_json'], true );
						$actor = (int) $row['actor_user_id'] > 0 ? get_userdata( (int) $row['actor_user_id'] ) : false;
						if ( is_array( $input ) && isset( $input['at_period_end'] ) ) {
							$action = $input['at_period_end'] ? __( 'Cancel at period end', 'paywallproject' ) : __( 'Cancel now', 'paywallproject' );
						} elseif ( str_contains( (string) $row['operation'], 'resume' ) ) {
							$action = __( 'Resume', 'paywallproject' );
						} else {
							$action = self::operation_label( (string) $row['operation'] );
						}
						?>
						<tr>
							<td><?php echo esc_html( (string) wp_date( 'Y-m-d H:i', (int) strtotime( $row['created_at'] . ' UTC' ) ) ); ?></td>
							<td><?php echo esc_html( $action ); ?></td>
							<td><?php echo esc_html( $actor ? $actor->display_name : __( 'System', 'paywallproject' ) ); ?></td>
							<td><?php echo esc_html( self::channel_label( (string) $row['channel'] ) ); ?></td>
							<td>
								<span class="ppaccess-status-badge ppaccess-status-<?php echo esc_attr( (string) $row['result'] ); ?>"><?php echo esc_html( self::result_label( (string) $row['result'] ) ); ?></span>
								<?php if ( ! empty( $row['error'] ) ) : ?>
									<div style="font-size:12px;color:#6b7280;margin-top:4px"><?php echo esc_html( (string) $row['error'] ); ?></div>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Render what this subscriber has been reading.
	 *
	 * Exists for chargebacks. When a card issuer asks a publisher to show the
	 * subscription was actually used, "they logged in sometime" is not evidence
	 * and a bare view count is easy to dismiss; a dated list of the specific
	 * articles the account opened, exportable as a file that can be attached to
	 * the dispute, is.
	 *
	 * @param int $user_id Subscriber user id.
	 * @return void
	 */
	private function render_reading_history( int $user_id ): void {
		/** @var ReadingHistoryRepository $history */
		$history = $this->container->get( ReadingHistoryRepository::class );
		$summary = $history->summary_for_user( $user_id, 90 );
		$recent  = $history->recent_for_user( $user_id, 90, 20 );
		$format  = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		?>
		<div class="ppaccess-card" style="margin-top:16px">
			<div style="display:flex;justify-content:space-between;align-items:center;gap:16px;margin-bottom:12px">
				<h3 style="margin:0"><?php esc_html_e( 'Reading history', 'paywallproject' ); ?></h3>
				<?php if ( $summary['views'] > 0 ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<?php wp_nonce_field( 'ppaccess_export_reading_history' ); ?>
						<input type="hidden" name="action" value="ppaccess_export_reading_history">
						<input type="hidden" name="user_id" value="<?php echo esc_attr( (string) $user_id ); ?>">
						<button type="submit" class="button button-secondary"><?php esc_html_e( 'Download full history (CSV)', 'paywallproject' ); ?></button>
					</form>
				<?php endif; ?>
			</div>
			<?php if ( 0 === $summary['views'] ) : ?>
				<p class="description" style="margin:0">
					<?php esc_html_e( 'No article views recorded in the last 90 days. Reading history is only collected from the point this version of the plugin was installed — it cannot be backfilled.', 'paywallproject' ); ?>
				</p>
			<?php else : ?>
				<p class="description" style="margin-top:0">
					<?php
					printf(
						/* translators: 1: article views, 2: separate days with a view */
						esc_html__( '%1$s articles opened across %2$s separate days in the last 90 days.', 'paywallproject' ),
						esc_html( number_format_i18n( (int) $summary['views'] ) ),
						esc_html( number_format_i18n( (int) $summary['days'] ) )
					);
					?>
					<?php if ( '' !== $summary['first'] ) : ?>
						<?php
						printf(
							/* translators: 1: first view date, 2: most recent view date */
							esc_html__( 'First %1$s, most recent %2$s.', 'paywallproject' ),
							esc_html( mysql2date( get_option( 'date_format' ), (string) $summary['first'] ) ),
							esc_html( mysql2date( get_option( 'date_format' ), (string) $summary['last'] ) )
						);
						?>
					<?php endif; ?>
					<?php
					printf(
						/* translators: %d: number of days article views are kept for */
						esc_html( _n( 'Views are kept for %d day.', 'Views are kept for %d days.', DatabasePruner::view_retention_days(), 'paywallproject' ) ),
						(int) DatabasePruner::view_retention_days()
					);
					?>
				</p>
				<table class="wp-list-table widefat striped">
					<thead><tr>
						<th><?php esc_html_e( 'Date', 'paywallproject' ); ?></th>
						<th><?php esc_html_e( 'Article', 'paywallproject' ); ?></th>
					</tr></thead>
					<tbody>
						<?php foreach ( $recent as $row ) : ?>
							<?php $viewed_ts = strtotime( (string) $row['viewed_at'] . ' UTC' ); ?>
							<tr>
								<td style="white-space:nowrap"><?php echo is_int( $viewed_ts ) ? esc_html( wp_date( $format, $viewed_ts ) ) : esc_html( (string) $row['viewed_at'] ); ?></td>
								<td>
									<?php
									$view_post = get_post( (int) $row['post_id'] );
									if ( $view_post ) :
										?>
										<a href="<?php echo esc_url( (string) get_permalink( $view_post ) ); ?>" target="_blank" rel="noopener"><?php echo esc_html( get_the_title( $view_post ) ); ?></a>
									<?php else : ?>
										<?php echo '#' . esc_html( (string) (int) $row['post_id'] ); ?>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				<?php if ( $summary['views'] > count( $recent ) ) : ?>
					<p class="description" style="margin-bottom:0">
						<?php
						printf(
							/* translators: %s: number of views shown in the table */
							esc_html__( 'Showing the %s most recent. Download the CSV for the full retained history.', 'paywallproject' ),
							esc_html( number_format_i18n( count( $recent ) ) )
						);
						?>
					</p>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Render this subscriber's RSS feed card.
	 *
	 * @param int $user_id Subscriber user id.
	 * @return void
	 */
	private function render_rss_feed( int $user_id ): void {
		/** @var SubscriberFeed $feed */
		$feed   = $this->container->get( SubscriberFeed::class );
		$access = $feed->access_for( $user_id );
		if ( FeedAccess::FeatureOff === $access ) {
			return;
		}
		$status = match ( $access ) {
			FeedAccess::NotActive  => __( 'The feed only works while this subscriber has an active subscription.', 'paywallproject' ),
			FeedAccess::NotGranted => __( 'Only subscribers you choose get the feed, and this subscriber does not have it.', 'paywallproject' ),
			default                => __( 'This subscriber can read full articles in their feed reader with the link below.', 'paywallproject' ),
		};
		$granted = $feed->is_granted( $user_id );
		$can_set = $feed->selected_only();
		?>
		<div class="ppaccess-card" style="margin-top:16px" id="ppaccess-rss-feed-card">
			<h3 style="margin-top:0"><?php esc_html_e( 'RSS feed', 'paywallproject' ); ?></h3>
			<p class="description" style="margin-top:0"><?php echo esc_html( $status ); ?></p>
			<?php if ( $access->allowed() ) : ?>
				<p>
					<label for="ppaccess-admin-rss-feed-url"><?php esc_html_e( 'Feed URL', 'paywallproject' ); ?></label><br>
					<input id="ppaccess-admin-rss-feed-url" type="text" class="large-text" value="<?php echo esc_attr( $feed->feed_url_for_user( $user_id ) ); ?>" readonly onclick="this.select()">
				</p>
			<?php endif; ?>
			<?php if ( $can_set || $access->allowed() ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:flex;flex-wrap:wrap;gap:8px;margin:0">
				<?php wp_nonce_field( 'ppaccess_rss_feed_access' ); ?>
				<input type="hidden" name="action" value="ppaccess_rss_feed_access">
				<input type="hidden" name="user_id" value="<?php echo esc_attr( (string) $user_id ); ?>">
				<?php if ( $can_set && ! $granted ) : ?>
					<button type="submit" class="button button-secondary" name="rss_feed_mode" value="grant"><?php esc_html_e( 'Grant feed access', 'paywallproject' ); ?></button>
				<?php endif; ?>
				<?php if ( $access->allowed() ) : ?>
					<button type="submit" class="button button-secondary" name="rss_feed_mode" value="regenerate"><?php esc_html_e( 'Regenerate link', 'paywallproject' ); ?></button>
				<?php endif; ?>
				<?php if ( $can_set && $granted ) : ?>
					<button type="submit" class="button button-link-delete" name="rss_feed_mode" value="revoke"><?php esc_html_e( 'Remove feed access', 'paywallproject' ); ?></button>
				<?php endif; ?>
			</form>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Render this subscriber's gift-article usage and recent links.
	 *
	 * Only shown for subscribers whose plan actually includes gifting, so the
	 * card doesn't clutter the page for everyone else.
	 *
	 * @param int $user_id Subscriber user id.
	 * @return void
	 */
	private function render_article_gifts( int $user_id ): void {
		/** @var ArticleGiftService $gifts */
		$gifts = $this->container->get( ArticleGiftService::class );
		if ( ! $gifts->can_gift( $user_id ) ) {
			return;
		}
		$quota   = $gifts->quota( $user_id );
		$history = $gifts->history( $user_id );
		?>
		<div class="ppaccess-card" style="margin-top:16px">
			<h3 style="margin-top:0"><?php esc_html_e( 'Gift articles', 'paywallproject' ); ?></h3>
			<p class="description" style="margin-top:0">
				<?php
				printf(
					/* translators: 1: gifts used this month, 2: total allowance this month */
					esc_html__( 'Used %1$d of %2$d gifts this calendar month.', 'paywallproject' ),
					(int) $quota['used'],
					(int) $quota['quota']
				);
				if ( (int) $quota['bonus'] > 0 ) {
					echo ' ';
					printf(
						/* translators: 1: level allowance, 2: extra gifts granted by an admin */
						esc_html__( '(%1$d from their plan plus %2$d granted here.)', 'paywallproject' ),
						(int) $quota['base'],
						(int) $quota['bonus']
					);
				}
				?>
			</p>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:flex;flex-wrap:wrap;align-items:center;gap:8px;margin:0 0 16px">
				<?php wp_nonce_field( 'ppaccess_adjust_article_gifts' ); ?>
				<input type="hidden" name="action" value="ppaccess_adjust_article_gifts">
				<input type="hidden" name="user_id" value="<?php echo esc_attr( (string) $user_id ); ?>">
				<label for="ppaccess-gift-extra"><?php esc_html_e( 'Grant extra gifts:', 'paywallproject' ); ?></label>
				<input id="ppaccess-gift-extra" type="number" name="gift_extra" min="1" step="1" value="1" style="width:70px">
				<button type="submit" class="button button-secondary" name="gift_adjust_mode" value="grant"><?php esc_html_e( 'Grant', 'paywallproject' ); ?></button>
				<button type="submit" class="button button-secondary" name="gift_adjust_mode" value="reset"><?php esc_html_e( 'Reset this month’s usage', 'paywallproject' ); ?></button>
				<?php if ( (int) $quota['bonus'] > 0 ) : ?>
					<button type="submit" class="button button-link-delete" name="gift_adjust_mode" value="clear_bonus"><?php esc_html_e( 'Remove extra gifts', 'paywallproject' ); ?></button>
				<?php endif; ?>
			</form>
			<p class="description" style="margin-top:-8px">
				<?php esc_html_e( 'Extra gifts apply to this calendar month only. A reset restarts the count from now — links already sent keep working.', 'paywallproject' ); ?>
			</p>

			<?php if ( empty( $history ) ) : ?>
				<p class="description"><?php esc_html_e( 'No gifts sent this month.', 'paywallproject' ); ?></p>
			<?php else : ?>
				<table class="wp-list-table widefat striped">
					<thead><tr>
						<th><?php esc_html_e( 'Article', 'paywallproject' ); ?></th>
						<th><?php esc_html_e( 'Sent to', 'paywallproject' ); ?></th>
						<th><?php esc_html_e( 'Status', 'paywallproject' ); ?></th>
					</tr></thead>
					<tbody>
					<?php foreach ( $history as $gift ) : ?>
						<tr>
							<td><a href="<?php echo esc_url( (string) get_permalink( (int) $gift['post_id'] ) ); ?>"><?php echo esc_html( (string) $gift['post_title'] ); ?></a></td>
							<td><?php echo '' !== $gift['recipient_email'] ? esc_html( (string) $gift['recipient_email'] ) : '&mdash;'; ?></td>
							<td><?php echo esc_html( (string) $gift['status'] ); ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
		<?php
	}
}
