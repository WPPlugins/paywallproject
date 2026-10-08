<?php
/**
 * Gift subscriptions admin page.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\Pages;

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
	protected string $intro = 'Inspect purchased gifts, delivery status, redemption status, and resend recipient emails.';

	/**
	 * Renders the page content.
	 *
	 * @return void
	 */
	protected function render_content(): void {
		$this->maybe_render_settings_notice();
		/** @var Gifts $gifts */
		$gifts = $this->container->get( Gifts::class );
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only display parameters (view, filter, paging); no state change.
		$status = isset( $_GET['ppaccess_gift_status'] ) ? sanitize_key( wp_unslash( (string) $_GET['ppaccess_gift_status'] ) ) : '';
		// phpcs:enable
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
