<?php
/**
 * Gift subscriptions admin page.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\Pages;

use PaywallProjectAccess\Admin\AdminPageRegistry;
use PaywallProjectAccess\ArticleGifts\StaffShareService;
use PaywallProjectAccess\Support\Capabilities;
use PaywallProjectAccess\Subscriptions\Gifts;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Support\CurrencyFormatter;

/**
 * Gift subscriptions admin page.
 *
 * @package PaywallProjectAccess
 */
final class GiftsPage extends BasePage {

	/**
	 * The page slug.
	 *
	 * @var string
	 */
	protected string $slug = 'ppaccess-gifts';

	/**
	 * The page title.
	 *
	 * @var string
	 */
	protected string $title = 'Gift subscriptions';

	/**
	 * The page intro text.
	 *
	 * @var string
	 */
	protected string $intro = 'Inspect purchased gifts, delivery status, redemption status, and resend recipient emails. Staff share links are on their own tab.';

	/**
	 * Renders the page, titled for the tab being shown.
	 *
	 * @return void
	 */
	public function render(): void {
		if ( 'staff' === $this->current_view() ) {
			$this->title = 'Staff share links';
			$this->intro = 'Free links to paywalled articles that editors created with Share free link. Revoke a link here to lock the article again.';
		}
		parent::render();
	}

	/**
	 * The tab being shown: gift subscriptions, or staff share links.
	 *
	 * @return string 'staff' or 'subscriptions'.
	 */
	private function current_view(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view routing.
		return isset( $_GET['view'] ) && 'staff' === sanitize_key( wp_unslash( (string) $_GET['view'] ) ) ? 'staff' : 'subscriptions';
	}

	/**
	 * Renders the page content.
	 *
	 * @return void
	 */
	protected function render_content(): void {
		$this->maybe_render_settings_notice();
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only display parameters (view, filter, paging); no state change.
		$view   = $this->current_view();
		$status = isset( $_GET['ppaccess_gift_status'] ) ? sanitize_key( wp_unslash( (string) $_GET['ppaccess_gift_status'] ) ) : '';
		// phpcs:enable
		$this->render_views( $view );
		if ( 'staff' === $view ) {
			$this->render_staff_links();
			return;
		}
		/** @var Gifts $gifts */
		$gifts = $this->container->get( Gifts::class );
		if ( '' !== $status && ! in_array( $status, Gifts::statuses(), true ) ) {
			$status = '';
		}
		$rows = $gifts->recent( 100, $status );
		?>
		<form method="get" class="ppaccess-card" style="padding:14px 16px;margin-bottom:16px;display:flex;gap:10px;align-items:center;flex-wrap:wrap">
			<input type="hidden" name="page" value="<?php echo esc_attr( $this->slug ); ?>">
			<label style="display:flex;align-items:center;gap:8px">
				<?php esc_html_e( 'Status', 'paywallproject' ); ?>
				<select name="ppaccess_gift_status">
					<option value=""><?php esc_html_e( 'All gifts', 'paywallproject' ); ?></option>
					<?php foreach ( Gifts::statuses() as $s ) : ?>
						<option value="<?php echo esc_attr( $s ); ?>" <?php selected( $status, $s ); ?>><?php echo esc_html( $s ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
			<button class="button button-secondary" type="submit"><?php esc_html_e( 'Filter', 'paywallproject' ); ?></button>
			<a class="button button-secondary" href="<?php echo esc_url( admin_url( 'admin.php?page=ppaccess-settings&tab=gifts' ) ); ?>"><?php esc_html_e( 'Gift settings', 'paywallproject' ); ?></a>
		</form>
		<div class="ppaccess-card" style="padding:0;overflow:auto">
			<table class="wp-list-table widefat striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Created', 'paywallproject' ); ?></th>
						<th><?php esc_html_e( 'Buyer', 'paywallproject' ); ?></th>
						<th><?php esc_html_e( 'Recipient', 'paywallproject' ); ?></th>
						<th><?php esc_html_e( 'Level', 'paywallproject' ); ?></th>
						<th><?php esc_html_e( 'Amount', 'paywallproject' ); ?></th>
						<th><?php esc_html_e( 'Delivery', 'paywallproject' ); ?></th>
						<th><?php esc_html_e( 'Status', 'paywallproject' ); ?></th>
						<th><?php esc_html_e( 'Stripe PI', 'paywallproject' ); ?></th>
						<th><?php esc_html_e( 'Actions', 'paywallproject' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( empty( $rows ) ) : ?>
						<tr><td colspan="9"><?php esc_html_e( 'No gift subscriptions found.', 'paywallproject' ); ?></td></tr>
					<?php else : ?>
						<?php foreach ( $rows as $row ) : ?>
							<tr>
								<td><?php echo esc_html( $this->date_label( $row['created_at'] ?? '' ) ); ?></td>
								<td>
									<?php $purchaser_name = trim( (string) ( $row['purchaser_first_name'] ?? '' ) . ' ' . (string) ( $row['purchaser_last_name'] ?? '' ) ); ?>
									<strong><?php echo esc_html( $purchaser_name ? $purchaser_name : __( '(unknown)', 'paywallproject' ) ); ?></strong><br>
									<a href="mailto:<?php echo esc_attr( (string) $row['purchaser_email'] ); ?>"><?php echo esc_html( (string) $row['purchaser_email'] ); ?></a>
								</td>
								<td>
									<?php $recipient_name = trim( (string) ( $row['recipient_first_name'] ?? '' ) . ' ' . (string) ( $row['recipient_last_name'] ?? '' ) ); ?>
									<strong><?php echo esc_html( $recipient_name ? $recipient_name : __( '(unknown)', 'paywallproject' ) ); ?></strong><br>
									<a href="mailto:<?php echo esc_attr( (string) $row['recipient_email'] ); ?>"><?php echo esc_html( (string) $row['recipient_email'] ); ?></a>
									<?php if ( ! empty( $row['redeem_token'] ) ) : ?>
										<br><code><?php echo esc_html( (string) $row['redeem_token'] ); ?></code>
									<?php endif; ?>
								</td>
								<td><?php echo esc_html( $this->level_name( (int) $row['level_id'] ) ); ?></td>
								<td><?php echo esc_html( $this->amount( (float) $row['amount'], (string) $row['currency'] ) ); ?></td>
								<td>
									<?php $delivery_label = $this->date_label( $row['delivery_at'] ?? '' ); ?>
									<?php echo esc_html( $delivery_label ? $delivery_label : __( 'Immediate', 'paywallproject' ) ); ?>
									<?php if ( ! empty( $row['delivered_at'] ) ) : ?>
										<br><span class="description"><?php echo esc_html( sprintf( /* translators: %s: delivered date/time. */ __( 'Sent %s', 'paywallproject' ), $this->date_label( $row['delivered_at'] ) ) ); ?></span>
									<?php endif; ?>
								</td>
								<td><span class="ppaccess-status-badge ppaccess-status-<?php echo esc_attr( (string) $row['status'] ); ?>"><?php echo esc_html( (string) $row['status'] ); ?></span></td>
								<td><code><?php echo esc_html( (string) ( $row['stripe_payment_intent_id'] ?? '' ) ); ?></code></td>
								<td>
									<?php if ( in_array( (string) $row['status'], array( Gifts::STATUS_DELIVERED, Gifts::STATUS_SCHEDULED ), true ) ) : ?>
										<a class="button button-small" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=ppaccess_resend_gift_email&gift_id=' . (int) $row['id'] ), 'ppaccess_resend_gift_email' ) ); ?>"><?php esc_html_e( 'Resend email', 'paywallproject' ); ?></a>
									<?php else : ?>
										<span class="description">—</span>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/**
	 * Links between gift subscriptions and staff share links.
	 *
	 * @param string $view Current view.
	 * @return void
	 */
	private function render_views( string $view ): void {
		$views = array(
			'subscriptions' => array( __( 'Gift subscriptions', 'paywallproject' ), admin_url( 'admin.php?page=' . $this->slug ) ),
			'staff'         => array( __( 'Staff share links', 'paywallproject' ), admin_url( 'admin.php?page=' . $this->slug . '&view=staff' ) ),
		);
		echo '<ul class="subsubsub" style="float:none;margin:0 0 12px">';
		$last = array_key_last( $views );
		foreach ( $views as $key => $item ) {
			printf(
				'<li><a href="%1$s"%2$s>%3$s</a>%4$s</li>',
				esc_url( $item[1] ),
				$key === $view ? ' class="current" aria-current="page"' : '',
				esc_html( $item[0] ),
				$key === $last ? '' : ' |'
			);
		}
		echo '</ul>';
	}

	/**
	 * The staff share links table.
	 *
	 * @return void
	 */
	private function render_staff_links(): void {
		/** @var StaffShareService $service */
		$service = $this->container->get( StaffShareService::class );
		$rows    = $service->links( 200 );
		$enabled = StaffShareService::enabled();
		$states  = array(
			'active'  => __( 'Active', 'paywallproject' ),
			'expired' => __( 'Expired', 'paywallproject' ),
			'revoked' => __( 'Revoked', 'paywallproject' ),
			'limit'   => __( 'Max opens reached', 'paywallproject' ),
		);
		if ( ! $enabled ) {
			$this->render_staff_share_off_note( ! empty( $rows ) );
			if ( empty( $rows ) ) {
				return;
			}
		}
		?>
		<p class="description" style="margin:0 0 12px"><?php esc_html_e( 'Free links that staff created with “Share free link” in the post editor or the post list. Anyone with a link can read that one article without an account. They do not use subscriber gifts and are not counted as gifts in reports.', 'paywallproject' ); ?></p>
		<div class="ppaccess-card ppaccess-staff-links-wrap" style="padding:0;overflow:auto">
			<table class="widefat striped ppaccess-staff-links" data-ppaccess-staff-links>
				<thead>
					<tr>
						<th style="width:34%"><?php esc_html_e( 'Article', 'paywallproject' ); ?></th>
						<th><?php esc_html_e( 'Type', 'paywallproject' ); ?></th>
						<th><?php esc_html_e( 'Creator', 'paywallproject' ); ?></th>
						<th><?php esc_html_e( 'Created', 'paywallproject' ); ?></th>
						<th><?php esc_html_e( 'Expires', 'paywallproject' ); ?></th>
						<th><?php esc_html_e( 'Opens', 'paywallproject' ); ?></th>
						<th><?php esc_html_e( 'Status', 'paywallproject' ); ?></th>
						<th><?php esc_html_e( 'Actions', 'paywallproject' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( empty( $rows ) ) : ?>
						<tr class="no-items"><td colspan="8"><?php esc_html_e( 'No staff share links yet. Staff can create one with “Share free link” in the editor of any paywalled article, or from its row in the post list.', 'paywallproject' ); ?></td></tr>
					<?php else : ?>
						<?php foreach ( $rows as $row ) : ?>
							<tr data-ppaccess-staff-link="<?php echo esc_attr( (string) $row['id'] ); ?>">
								<td data-colname="<?php esc_attr_e( 'Article', 'paywallproject' ); ?>">
									<?php $title = get_the_title( (int) $row['post_id'] ); ?>
									<strong><a href="<?php echo esc_url( (string) get_permalink( (int) $row['post_id'] ) ); ?>"><?php echo esc_html( '' !== $title ? $title : '#' . (int) $row['post_id'] ); ?></a></strong>
									<input type="text" class="code ppaccess-staff-link-url" size="10" readonly value="<?php echo esc_attr( (string) $row['url'] ); ?>" aria-label="<?php esc_attr_e( 'Share link', 'paywallproject' ); ?>" onfocus="this.select()">
								</td>
								<td data-colname="<?php esc_attr_e( 'Type', 'paywallproject' ); ?>"><span class="ppaccess-status-badge ppaccess-status-staff" style="white-space:nowrap"><?php esc_html_e( 'Staff link', 'paywallproject' ); ?></span></td>
								<td data-colname="<?php esc_attr_e( 'Creator', 'paywallproject' ); ?>"><?php echo esc_html( '' !== (string) $row['creator_name'] ? (string) $row['creator_name'] : __( '(deleted user)', 'paywallproject' ) ); ?></td>
								<td data-colname="<?php esc_attr_e( 'Created', 'paywallproject' ); ?>"><?php echo esc_html( $row['created_at'] > 0 ? wp_date( 'Y-m-d H:i', (int) $row['created_at'] ) : '' ); ?></td>
								<td data-colname="<?php esc_attr_e( 'Expires', 'paywallproject' ); ?>"><?php echo esc_html( $row['expires_at'] > 0 ? wp_date( 'Y-m-d H:i', (int) $row['expires_at'] ) : __( 'Never', 'paywallproject' ) ); ?></td>
								<td data-colname="<?php esc_attr_e( 'Opens', 'paywallproject' ); ?>">
									<?php
									echo esc_html(
										$row['max_opens'] > 0
											/* translators: 1: times opened, 2: max opens allowed */
											? sprintf( __( '%1$s of %2$s', 'paywallproject' ), number_format_i18n( (int) $row['opens'] ), number_format_i18n( (int) $row['max_opens'] ) )
											: number_format_i18n( (int) $row['opens'] )
									);
									?>
								</td>
								<td data-colname="<?php esc_attr_e( 'Status', 'paywallproject' ); ?>"><span class="ppaccess-status-badge ppaccess-status-<?php echo esc_attr( 'active' === $row['state'] ? 'active' : 'expired' ); ?>"><?php echo esc_html( $states[ $row['state'] ] ?? (string) $row['state'] ); ?></span></td>
								<td data-colname="<?php esc_attr_e( 'Actions', 'paywallproject' ); ?>">
									<?php if ( $row['can_revoke'] ) : ?>
										<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin:0">
											<input type="hidden" name="action" value="ppaccess_revoke_staff_share">
											<input type="hidden" name="gift_id" value="<?php echo esc_attr( (string) $row['id'] ); ?>">
											<?php wp_nonce_field( 'ppaccess_revoke_staff_share' ); ?>
											<button type="submit" class="button button-small" data-ppaccess-staff-revoke><?php esc_html_e( 'Revoke', 'paywallproject' ); ?></button>
										</form>
									<?php else : ?>
										<span class="description">—</span>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/**
	 * Note shown on the staff links tab while the setting is off.
	 *
	 * @param bool $has_links Whether links were issued before it was turned off.
	 * @return void
	 */
	private function render_staff_share_off_note( bool $has_links ): void {
		$url = admin_url( 'admin.php?page=' . AdminPageRegistry::ROOT_SLUG . '-settings&tab=advanced#ppaccess-staff-share-setting' );
		?>
		<div class="ppaccess-card" data-ppaccess-staff-share-off style="margin:0 0 16px">
			<p style="margin:0 0 6px"><strong><?php esc_html_e( 'Staff share links are turned off.', 'paywallproject' ); ?></strong></p>
			<p style="margin:0 0 10px"><?php esc_html_e( 'Turn them on to let editors create free links to paywalled articles from the post editor and the post list.', 'paywallproject' ); ?></p>
			<?php if ( $has_links ) : ?>
				<p class="description" style="margin:0 0 10px"><?php esc_html_e( 'Links created before it was turned off still work until they expire. You can revoke them below.', 'paywallproject' ); ?></p>
			<?php endif; ?>
			<?php if ( current_user_can( Capabilities::MANAGE ) ) : ?>
				<a class="button button-primary" href="<?php echo esc_url( $url ); ?>"><?php esc_html_e( 'Turn on in Settings → Advanced', 'paywallproject' ); ?></a>
			<?php else : ?>
				<p class="description" style="margin:0"><?php esc_html_e( 'An administrator can turn them on in PaywallProject → Settings → Advanced.', 'paywallproject' ); ?></p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Returns the level name for a given level ID.
	 *
	 * @param int $level_id Level ID.
	 * @return string
	 */
	private function level_name( int $level_id ): string {
		/** @var LevelRepository $levels */
		$levels = $this->container->get( LevelRepository::class );
		$level  = $levels->find( $level_id );
		return $level ? $level->name : __( '(unknown)', 'paywallproject' );
	}

	/**
	 * Formats an amount with currency.
	 *
	 * @param float  $amount   Amount value.
	 * @param string $currency Currency code.
	 * @return string
	 */
	private function amount( float $amount, string $currency ): string {
		/** @var CurrencyFormatter $formatter */
		$formatter = $this->container->get( CurrencyFormatter::class );
		return $formatter->format( $amount, $currency ) . ' ' . strtoupper( $currency );
	}

	/**
	 * Returns a formatted date label for a value.
	 *
	 * @param mixed $value Date string or empty value.
	 * @return string
	 */
	private function date_label( mixed $value ): string {
		$value = (string) $value;
		if ( '' === $value ) {
			return '';
		}
		$ts = strtotime( $value );
		return $ts ? wp_date( 'Y-m-d H:i', $ts ) : '';
	}
}
