<?php
/**
 * Transaction detail admin page.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\Pages;

use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Subscriptions\TransactionRepository;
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
