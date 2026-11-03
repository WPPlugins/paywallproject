<?php
/**
 * Transaction detail admin page.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\Pages;

use PaywallProjectAccess\Admin\FormHandlers\RefundTransactionHandler;
use PaywallProjectAccess\Gateways\Stripe\StripeGateway;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Subscriptions\RefundService;
use PaywallProjectAccess\Subscriptions\TransactionRepository;
use PaywallProjectAccess\Support\Capabilities;
use PaywallProjectAccess\Support\CurrencyFormatter;
use PaywallProjectAccess\Support\Settings;

/**
 * Renders a single transaction with full detail, including the buyer's
 * billing and shipping address.
 *
 * @package PaywallProjectAccess
 */
final class TransactionDetailPage extends BasePage {

	/**
	 * The page slug (shares the Transactions tab so the shell nav highlights it).
	 *
	 * @var string
	 */
	protected string $slug = 'ppaccess-transactions';

	/**
	 * The page title.
	 *
	 * @var string
	 */
	protected string $title = 'Transaction';

	/**
	 * Renders the page content.
	 *
	 * @return void
	 */
	protected function render_content(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only display parameters (view, filter, paging); no state change.
		$id = isset( $_GET['id'] ) ? absint( wp_unslash( $_GET['id'] ) ) : 0;
		// phpcs:enable

		/** @var TransactionRepository $txn_repo */
		$txn_repo = $this->container->get( TransactionRepository::class );
		$txn      = $id > 0 ? $txn_repo->find( $id ) : null;
		if ( ! $txn ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Transaction not found.', 'paywallproject' ) . '</p></div>';
			return;
		}

		/** @var LevelRepository $levels */
		$levels = $this->container->get( LevelRepository::class );
		/** @var CurrencyFormatter $currency_formatter */
		$currency_formatter = $this->container->get( CurrencyFormatter::class );
		/** @var Settings $settings */
		$settings    = $this->container->get( Settings::class );
		$mode        = (string) $settings->get( 'stripe_mode', 'test' );
		$stripe_root = 'live' === $mode ? 'https://dashboard.stripe.com' : 'https://dashboard.stripe.com/test';

		$user_id  = (int) $txn['user_id'];
		$user     = $user_id > 0 ? get_user_by( 'id', $user_id ) : false;
		$level    = (int) $txn['level_id'] ? $levels->find( (int) $txn['level_id'] ) : null;
		$currency = (string) $txn['currency'];
		$amount   = $currency_formatter->format( (float) $txn['amount'], $currency ) . ' ' . $currency;
		$metadata = json_decode( (string) ( $txn['metadata'] ?? '' ), true );
		$metadata = is_array( $metadata ) ? $metadata : array();
		$is_gift  = 'gift_subscription' === (string) ( $metadata['source'] ?? '' );

		$ref = (string) ( $txn['gateway_txn_id'] ?? '' );
		if ( '' === $ref ) {
			$ref = (string) ( $txn['gateway_session_id'] ?? '' );
		}

		$created_ts   = strtotime( (string) $txn['created_at'] );
		$created_disp = $created_ts ? wp_date( 'F j, Y \a\t g:i a', $created_ts ) : (string) $txn['created_at'];

		$billing_address  = $user_id > 0 ? (array) get_user_meta( $user_id, '_ppaccess_address', true ) : array();
		$shipping_address = $user_id > 0 ? (array) get_user_meta( $user_id, '_ppaccess_shipping_address', true ) : array();

		$badge       = $this->status_badge( $txn );
		$stripe_link = ( 'stripe' === (string) $txn['gateway'] ) ? $this->stripe_link( $ref, $stripe_root ) : '';

		$this->maybe_render_settings_notice();
		?>
		<div class="ppaccess-detail-toolbar" style="display:flex;justify-content:space-between;align-items:center;margin-bottom:16px">
			<a class="ppaccess-back-link" href="<?php echo esc_url( admin_url( 'admin.php?page=ppaccess-transactions' ) ); ?>" style="text-decoration:none;color:#50575e;font-size:13px">
				← <?php esc_html_e( 'Back to transactions', 'paywallproject' ); ?>
			</a>
		</div>

		<div class="ppaccess-card ppaccess-txn-hero" style="margin-bottom:16px">
			<div class="ppaccess-txn-hero-icon" aria-hidden="true">
				<svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M5 2v20l2-1.4 2 1.4 2-1.4 2 1.4 2-1.4 2 1.4V2l-2 1.4L17 2l-2 1.4L13 2l-2 1.4L9 2 7 3.4 5 2Z"/><path d="M9 8h6"/><path d="M9 12h6"/><path d="M9 16h4"/></svg>
			</div>
			<div class="ppaccess-txn-hero-main">
				<div class="ppaccess-eyebrow"><?php esc_html_e( 'Transaction reference', 'paywallproject' ); ?></div>
				<code class="ppaccess-code-chip ppaccess-code-chip--lg"><?php echo esc_html( '' !== $ref ? $ref : '—' ); ?></code>
				<?php if ( '' !== $stripe_link ) : ?>
					<a href="<?php echo esc_url( $stripe_link ); ?>" target="_blank" rel="noopener" style="font-size:12px;margin-left:8px"><?php esc_html_e( 'View in Stripe', 'paywallproject' ); ?> ↗</a>
				<?php endif; ?>
				<div class="ppaccess-txn-hero-sub"><?php echo esc_html( $created_disp ); ?></div>
			</div>
			<div class="ppaccess-txn-hero-stat">
				<div class="ppaccess-eyebrow"><?php esc_html_e( 'Amount', 'paywallproject' ); ?></div>
				<div class="ppaccess-txn-amount"><?php echo esc_html( $amount ); ?></div>
			</div>
			<?php if ( (float) ( $txn['amount_refunded'] ?? 0 ) > 0 ) : ?>
				<div class="ppaccess-txn-hero-stat">
					<div class="ppaccess-eyebrow"><?php esc_html_e( 'Refunded', 'paywallproject' ); ?></div>
					<div class="ppaccess-txn-amount"><?php echo esc_html( $currency_formatter->format( (float) $txn['amount_refunded'], $currency ) . ' ' . $currency ); ?></div>
				</div>
			<?php endif; ?>
			<div class="ppaccess-txn-hero-stat">
				<div class="ppaccess-eyebrow"><?php esc_html_e( 'Status', 'paywallproject' ); ?></div>
				<span class="ppaccess-status-badge ppaccess-status-<?php echo esc_attr( $badge['slug'] ); ?>"><?php echo esc_html( $badge['label'] ); ?></span>
			</div>
		</div>

		<div class="ppaccess-card">
			<h3 class="ppaccess-card-title"><?php esc_html_e( 'Details', 'paywallproject' ); ?></h3>
			<div class="ppaccess-spec-grid">
				<div class="ppaccess-spec">
					<div class="ppaccess-spec-label"><?php esc_html_e( 'User', 'paywallproject' ); ?></div>
					<div class="ppaccess-spec-value">
						<?php
						if ( $user ) {
							$detail_url = add_query_arg(
								array(
									'page' => 'ppaccess-subscriber-detail',
									'user' => $user_id,
								),
								admin_url( 'admin.php' )
							);
							echo '<a href="' . esc_url( $detail_url ) . '">' . esc_html( $user->user_email ) . '</a>';
						} elseif ( ! empty( $metadata['email'] ) ) {
							echo esc_html( (string) $metadata['email'] ) . ' <span style="color:#9ca3af">(' . esc_html__( 'no account', 'paywallproject' ) . ')</span>';
						} else {
							echo '—';
						}
						?>
					</div>
				</div>
				<div class="ppaccess-spec">
					<div class="ppaccess-spec-label"><?php esc_html_e( 'Level', 'paywallproject' ); ?></div>
					<div class="ppaccess-spec-value"><?php echo esc_html( $level ? $level->name : '—' ); ?></div>
				</div>
				<div class="ppaccess-spec">
					<div class="ppaccess-spec-label"><?php esc_html_e( 'Type', 'paywallproject' ); ?></div>
					<div class="ppaccess-spec-value"><?php echo esc_html( $is_gift ? __( 'Gift', 'paywallproject' ) : __( 'Subscription', 'paywallproject' ) ); ?></div>
				</div>
				<div class="ppaccess-spec">
					<div class="ppaccess-spec-label"><?php esc_html_e( 'Gateway', 'paywallproject' ); ?></div>
					<div class="ppaccess-spec-value"><?php echo esc_html( ucfirst( (string) $txn['gateway'] ) ); ?></div>
				</div>
				<?php
				$this->render_address_spec( __( 'Billing address', 'paywallproject' ), $billing_address );
				$this->render_address_spec( __( 'Shipping address', 'paywallproject' ), $shipping_address );
				?>
			</div>
		</div>

		<?php $this->render_refund_form( $txn, $currency_formatter ); ?>

		<?php if ( ! empty( $metadata ) ) : ?>
		<div class="ppaccess-card" style="margin-top:16px">
			<h3 class="ppaccess-card-title"><?php esc_html_e( 'Metadata', 'paywallproject' ); ?></h3>
			<div class="ppaccess-spec-grid">
				<?php foreach ( $metadata as $key => $value ) : ?>
				<div class="ppaccess-spec">
					<div class="ppaccess-spec-label"><?php echo esc_html( $this->metadata_label( (string) $key ) ); ?></div>
					<div class="ppaccess-spec-value">
						<?php if ( 'source' === (string) $key && is_scalar( $value ) ) : ?>
							<?php echo esc_html( $this->humanize_source( (string) $value ) ); ?>
						<?php else : ?>
							<code class="ppaccess-code-chip"><?php echo esc_html( is_scalar( $value ) ? (string) $value : (string) wp_json_encode( $value ) ); ?></code>
						<?php endif; ?>
					</div>
				</div>
				<?php endforeach; ?>
			</div>
		</div>
		<?php endif; ?>
		<?php
	}

	/**
	 * The Refund card. The maximum comes from the local row so rendering never
	 * calls Stripe; the handler reads the charge on submit.
	 *
	 * @param array<string,mixed> $txn       Transaction row.
	 * @param CurrencyFormatter   $formatter Currency formatter.
	 * @return void
	 */
	private function render_refund_form( array $txn, CurrencyFormatter $formatter ): void {
		if ( ! current_user_can( Capabilities::ISSUE_REFUNDS ) || '' === RefundService::refundable_reference( $txn ) ) {
			return;
		}
		/** @var StripeGateway $stripe */
		$stripe = $this->container->get( StripeGateway::class );
		if ( ! $stripe->is_configured() ) {
			?>
			<div class="ppaccess-card ppaccess-refund-unavailable" style="margin-top:16px">
				<h3 class="ppaccess-card-title"><?php esc_html_e( 'Refund', 'paywallproject' ); ?></h3>
				<p class="description" style="margin:0">
					<?php
					printf(
						/* translators: %s: Stripe mode, test or live. */
						esc_html__( 'Stripe is not configured for %s mode, so refunds cannot be issued from here. Add the keys under Settings, or refund in the Stripe dashboard.', 'paywallproject' ),
						esc_html( $stripe->mode() )
					);
					?>
				</p>
			</div>
			<?php
			return;
		}
		$currency  = strtoupper( (string) $txn['currency'] );
		$remaining = RefundService::local_remaining( $txn ) / 100;
		$max_input = number_format( $remaining, 2, '.', '' );
		$max_label = $formatter->format( $remaining, $currency ) . ' ' . $currency;
		$labels    = array(
			'requested_by_customer' => __( 'Requested by customer', 'paywallproject' ),
			'duplicate'             => __( 'Duplicate', 'paywallproject' ),
			'fraudulent'            => __( 'Fraudulent', 'paywallproject' ),
		);
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ppaccess-card ppaccess-refund-form" style="margin-top:16px" onsubmit="return window.confirm( this.dataset.confirm.replace( '%s', this.elements.amount.value + ' <?php echo esc_js( $currency ); ?>' ) );" data-confirm="<?php /* translators: %s: amount with currency. */ esc_attr_e( 'Refund %s in Stripe? This cannot be undone. Access and the subscription are not changed.', 'paywallproject' ); ?>">
			<?php wp_nonce_field( RefundTransactionHandler::ACTION ); ?>
			<input type="hidden" name="action" value="<?php echo esc_attr( RefundTransactionHandler::ACTION ); ?>">
			<input type="hidden" name="transaction_id" value="<?php echo (int) $txn['id']; ?>">
			<input type="hidden" name="refunded_before" value="<?php echo (int) round( (float) ( $txn['amount_refunded'] ?? 0 ) * 100 ); ?>">
			<h3 class="ppaccess-card-title"><?php esc_html_e( 'Refund', 'paywallproject' ); ?></h3>
			<p class="description" style="margin-top:0">
				<?php
				printf(
					/* translators: %s: maximum refundable amount with currency. */
					esc_html__( 'Up to %s can still be refunded. The refund is issued in Stripe only; the subscriber keeps their access and subscription.', 'paywallproject' ),
					esc_html( $max_label )
				);
				?>
			</p>
			<div style="display:flex;flex-wrap:wrap;align-items:flex-end;gap:12px">
				<div>
					<label for="ppaccess-refund-amount"><?php esc_html_e( 'Amount', 'paywallproject' ); ?> (<?php echo esc_html( $currency ); ?>)</label><br>
					<input id="ppaccess-refund-amount" name="amount" type="number" inputmode="decimal" required min="0.01" max="<?php echo esc_attr( $max_input ); ?>" step="0.01" value="<?php echo esc_attr( $max_input ); ?>" style="width:120px">
				</div>
				<div>
					<label for="ppaccess-refund-reason"><?php esc_html_e( 'Reason', 'paywallproject' ); ?></label><br>
					<select id="ppaccess-refund-reason" name="reason" required>
						<option value=""><?php esc_html_e( 'Choose a reason', 'paywallproject' ); ?></option>
						<?php foreach ( RefundService::REASONS as $value ) : ?>
							<option value="<?php echo esc_attr( $value ); ?>"><?php echo esc_html( $labels[ $value ] ?? $value ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>
				<button type="submit" class="button button-primary"><?php esc_html_e( 'Refund', 'paywallproject' ); ?></button>
			</div>
		</form>
		<?php
	}

	/**
	 * Resolve the display badge (slug + label) for a transaction's status,
	 * splitting "succeeded" into Paid/Free on amount (mirrors the list table).
	 *
	 * @param array<string,mixed> $txn Transaction row.
	 * @return array{slug:string,label:string}
	 */
	private function status_badge( array $txn ): array {
		$status = (string) $txn['status'];
		if ( 'succeeded' === $status ) {
			$is_paid = (float) $txn['amount'] > 0;
			return array(
				'slug'  => $is_paid ? 'paid' : 'free',
				'label' => $is_paid ? __( 'Paid', 'paywallproject' ) : __( 'Free', 'paywallproject' ),
			);
		}
		if ( 'partially_refunded' === $status ) {
			return array(
				'slug'  => 'partially_refunded',
				'label' => __( 'Partially refunded', 'paywallproject' ),
			);
		}
		return array(
			'slug'  => $status,
			'label' => $status,
		);
	}

	/**
	 * Build a Stripe dashboard URL for a gateway reference, or '' if unknown.
	 *
	 * @param string $ref         Gateway transaction ID (e.g. pi_… or in_…).
	 * @param string $stripe_root Stripe dashboard root (test or live).
	 * @return string
	 */
	private function stripe_link( string $ref, string $stripe_root ): string {
		if ( str_starts_with( $ref, 'pi_' ) || str_starts_with( $ref, 'ch_' ) ) {
			return $stripe_root . '/payments/' . rawurlencode( $ref );
		}
		if ( str_starts_with( $ref, 'in_' ) ) {
			return $stripe_root . '/invoices/' . rawurlencode( $ref );
		}
		return '';
	}

	/**
	 * Render one address as a full-width spec field inside the Details grid,
	 * or nothing when empty.
	 *
	 * @param string              $label Field label.
	 * @param array<string,mixed> $addr  Address parts.
	 * @return void
	 */
	private function render_address_spec( string $label, array $addr ): void {
		if ( empty( array_filter( $addr ) ) ) {
			return;
		}
		$region = trim(
			implode(
				' ',
				array_filter(
					array(
						trim( (string) ( $addr['city'] ?? '' ) . ( ! empty( $addr['state'] ) ? ', ' . (string) $addr['state'] : '' ) ),
						(string) ( $addr['postal_code'] ?? '' ),
					)
				)
			)
		);
		?>
		<div class="ppaccess-spec ppaccess-spec--full">
			<div class="ppaccess-spec-label"><?php echo esc_html( $label ); ?></div>
			<div class="ppaccess-spec-value ppaccess-addr">
				<?php if ( ! empty( $addr['name'] ) ) : ?>
					<?php echo esc_html( (string) $addr['name'] ); ?><br>
				<?php endif; ?>
				<?php if ( ! empty( $addr['line1'] ) ) : ?>
					<?php echo esc_html( (string) $addr['line1'] ); ?><br>
				<?php endif; ?>
				<?php if ( ! empty( $addr['line2'] ) ) : ?>
					<?php echo esc_html( (string) $addr['line2'] ); ?><br>
				<?php endif; ?>
				<?php if ( '' !== $region ) : ?>
					<?php echo esc_html( $region ); ?><br>
				<?php endif; ?>
				<?php if ( ! empty( $addr['country'] ) ) : ?>
					<?php echo esc_html( (string) $addr['country'] ); ?>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Humanize a metadata key into a readable label
	 * (e.g. "subscription_id" → "Subscription ID").
	 *
	 * @param string $key Metadata key.
	 * @return string
	 */
	private function metadata_label( string $key ): string {
		$label = ucfirst( trim( str_replace( '_', ' ', $key ) ) );
		return (string) preg_replace( '/\bid\b/i', 'ID', $label );
	}

	/**
	 * Humanize a transaction "source" metadata value into a friendly label.
	 *
	 * @param string $source Raw source value.
	 * @return string
	 */
	private function humanize_source( string $source ): string {
		$map = array(
			// 'subscription' is the unified source; the *_subscribe values are legacy
			// rows written before inline/hosted were merged.
			'subscription'      => __( 'Subscription checkout', 'paywallproject' ),
			'inline_subscribe'  => __( 'Subscription checkout', 'paywallproject' ),
			'hosted_subscribe'  => __( 'Subscription checkout', 'paywallproject' ),
			'one_time'          => __( 'One-time payment', 'paywallproject' ),
			'gift_subscription' => __( 'Gift', 'paywallproject' ),
			'free'              => __( 'Free claim', 'paywallproject' ),
		);
		if ( isset( $map[ $source ] ) ) {
			return $map[ $source ];
		}
		return ucfirst( str_replace( '_', ' ', $source ) );
	}
}
