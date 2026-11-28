<?php
/**
 * Shipping: what to mail, and the print mailing list.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\Pages;

use PaywallProjectAccess\Domain\Extra;
use PaywallProjectAccess\Domain\ExtraOrder;
use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Extras\ExtraOrders;
use PaywallProjectAccess\Extras\ExtraRepository;
use PaywallProjectAccess\Extras\ExtraService;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Support\CurrencyFormatter;
use PaywallProjectAccess\Support\Settings;

/**
 * Three tabs: Orders to ship (one-time physical extras, marked shipped with an
 * optional tracking number), Shipped, and Print mailing list (pick plans and
 * extras, download names and addresses). Plans never create orders.
 *
 * @package PaywallProjectAccess
 */
final class ShippingPage extends BasePage {

	/** Carriers offered in the Mark shipped form. */
	public const CARRIERS = array( 'USPS', 'UPS', 'FedEx', 'DHL', 'Other' );

	/** Option holding the last mailing-list picks. */
	public const PICKS_OPTION = 'ppaccess_mailing_list_picks';

	/**
	 * The page slug.
	 *
	 * @var string
	 */
	protected string $slug = 'ppaccess-shipping';

	/**
	 * The page title.
	 *
	 * @var string
	 */
	protected string $title = 'Shipping';

	/**
	 * The page intro text.
	 *
	 * @var string
	 */
	protected string $intro = 'Everything that goes in the post: one-time orders to ship, and the mailing list for each print run.';

	/**
	 * Renders the page content.
	 *
	 * @return void
	 */
	protected function render_content(): void {
		$this->maybe_render_settings_notice();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab choice.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( (string) $_GET['tab'] ) ) : 'to-ship';
		/** @var ExtraOrders $orders */
		$orders = $this->container->get( ExtraOrders::class );
		$tabs   = array(
			/* translators: %d: number of orders waiting. */
			'to-ship' => sprintf( __( 'Orders to ship (%d)', 'paywallproject' ), $orders->to_ship_count() ),
			'shipped' => __( 'Shipped', 'paywallproject' ),
			'mailing' => __( 'Print mailing list', 'paywallproject' ),
		);
		if ( ! isset( $tabs[ $tab ] ) ) {
			$tab = 'to-ship';
		}
		echo '<nav class="ppaccess-pill-tabs" aria-label="' . esc_attr__( 'Shipping', 'paywallproject' ) . '">';
		foreach ( $tabs as $key => $label ) {
			printf(
				'<a href="%1$s"%2$s>%3$s</a>',
				esc_url(
					add_query_arg(
						array(
							'page' => $this->slug,
							'tab'  => $key,
						),
						admin_url( 'admin.php' )
					)
				),
				$key === $tab ? ' class="is-active" aria-current="page"' : '',
				esc_html( $label )
			);
		}
		echo '</nav>';
		match ( $tab ) {
			'shipped' => $this->render_shipped( $orders ),
			'mailing' => $this->render_mailing(),
			default   => $this->render_to_ship( $orders ),
		};
	}

	/**
	 * Orders waiting to be mailed.
	 *
	 * @param ExtraOrders $orders Orders.
	 * @return void
	 */
	private function render_to_ship( ExtraOrders $orders ): void {
		$rows = $orders->to_ship();
		echo '<p class="description" style="margin-top:0">' . esc_html__( 'One-time items readers bought, like a mug or a shirt. Plans never show up here. You get an email for each new order.', 'paywallproject' ) . '</p>';
		if ( array() === $rows ) {
			echo '<div class="ppaccess-card" style="padding:32px;text-align:center"><p style="margin:0;font-size:15px">' . esc_html__( 'All caught up — nothing to ship.', 'paywallproject' ) . '</p></div>';
			return;
		}
		echo '<div class="ppaccess-card ppaccess-shipping-list" style="padding:0">';
		foreach ( $rows as $order ) {
			$this->render_order_row( $order, true );
		}
		echo '</div>';
		printf(
			'<p><a class="button" href="%s">%s</a></p>',
			esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=ppaccess_export_orders' ), 'ppaccess_export_orders' ) ),
			esc_html__( 'Download orders CSV', 'paywallproject' )
		);
	}

	/**
	 * Orders already mailed.
	 *
	 * @param ExtraOrders $orders Orders.
	 * @return void
	 */
	private function render_shipped( ExtraOrders $orders ): void {
		$rows = $orders->shipped();
		if ( array() === $rows ) {
			echo '<div class="ppaccess-card" style="padding:32px;text-align:center"><p style="margin:0">' . esc_html__( 'Nothing shipped yet.', 'paywallproject' ) . '</p></div>';
			return;
		}
		echo '<div class="ppaccess-card ppaccess-shipping-list" style="padding:0">';
		foreach ( $rows as $order ) {
			$this->render_order_row( $order, false );
		}
		echo '</div>';
	}

	/**
	 * One order.
	 *
	 * @param ExtraOrder $order    Order.
	 * @param bool       $can_ship Whether to show Mark shipped.
	 * @return void
	 */
	private function render_order_row( ExtraOrder $order, bool $can_ship ): void {
		$extra = $this->container->get( ExtraRepository::class )->find( $order->extra_id );
		$user  = get_userdata( $order->user_id );
		$date  = (string) get_option( 'date_format', 'F j, Y' );
		$ts    = strtotime( $order->created_at . ' UTC' );
		?>
		<div class="ppaccess-shipping-row" data-ppaccess-order="<?php echo (int) $order->id; ?>" style="padding:16px 20px;border-bottom:1px solid #f0f0f1">
			<div style="display:flex;flex-wrap:wrap;gap:12px 24px;align-items:center">
				<div style="flex:1 1 240px;min-width:0;display:flex;gap:12px;align-items:center">
					<?php echo $this->photo( $extra ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in photo(). ?>
					<div>
						<div style="font-size:15px;font-weight:600"><?php echo esc_html( ( $extra ? $extra->name : '#' . $order->extra_id ) . ( '' !== $order->size ? ' · ' . $order->size : '' ) . ( $order->quantity > 1 ? ' × ' . $order->quantity : '' ) ); ?></div>
						<div class="description">
							<?php
							/* translators: %s: date ordered. */
							echo esc_html( sprintf( __( 'Ordered %s', 'paywallproject' ), $ts ? wp_date( $date, $ts ) : '' ) );
							?>
						</div>
					</div>
				</div>
				<div style="flex:2 1 260px;min-width:0">
					<?php $buyer = ExtraService::buyer_contact( $order ); ?>
					<div style="font-weight:600"><?php echo esc_html( (string) ( $order->ship_to['name'] ?? ( $user ? $user->display_name : '' ) ) ); ?>
						<?php if ( $user ) : ?>
							<a href="<?php echo esc_url( $this->subscriber_url( $order->user_id ) ); ?>" style="font-weight:400;font-size:12px;margin-left:6px"><?php echo esc_html( $user->user_email ); ?></a>
						<?php elseif ( '' !== $buyer['email'] ) : ?>
							<span style="font-weight:400;font-size:12px;margin-left:6px"><?php echo esc_html( $buyer['email'] ); ?></span>
						<?php endif; ?>
						<?php if ( $order->gift_id > 0 ) : ?>
							<?php /* translators: %s: name of the person who bought the gift. */ ?>
							<span class="ppaccess-tag" style="margin-left:6px"><?php echo esc_html( sprintf( __( 'Gift from %s', 'paywallproject' ), $buyer['name'] ) ); ?></span>
						<?php endif; ?>
					</div>
					<div class="description"><?php echo esc_html( $order->address_line() ); ?></div>
				</div>
				<?php if ( $can_ship ) : ?>
					<button type="button" class="ppaccess-button" data-ppaccess-ship-open="<?php echo (int) $order->id; ?>"><?php esc_html_e( 'Mark shipped', 'paywallproject' ); ?></button>
				<?php else : ?>
					<div style="text-align:right">
						<div><?php echo esc_html( sprintf( /* translators: %s: date shipped. */ __( 'Shipped %s', 'paywallproject' ), $order->shipped_at ? wp_date( $date, $order->shipped_at ) : '' ) ); ?></div>
						<?php if ( '' !== $order->tracking_number ) : ?>
							<div class="description"><?php echo esc_html( trim( $order->carrier . ' ' . $order->tracking_number ) ); ?></div>
						<?php endif; ?>
					</div>
				<?php endif; ?>
			</div>
			<?php if ( $can_ship ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-ppaccess-ship-form="<?php echo (int) $order->id; ?>" hidden style="margin-top:14px;padding:14px;background:#f6f7f7;border-radius:8px;display:flex;flex-wrap:wrap;gap:12px;align-items:flex-end">
					<?php wp_nonce_field( 'ppaccess_mark_shipped_' . $order->id ); ?>
					<input type="hidden" name="action" value="ppaccess_mark_shipped">
					<input type="hidden" name="order_id" value="<?php echo (int) $order->id; ?>">
					<label style="display:flex;flex-direction:column;gap:4px"><strong><?php esc_html_e( 'Carrier', 'paywallproject' ); ?></strong>
						<select name="carrier">
							<?php foreach ( self::CARRIERS as $carrier ) : ?>
								<option value="<?php echo esc_attr( $carrier ); ?>"><?php echo esc_html( $carrier ); ?></option>
							<?php endforeach; ?>
						</select>
					</label>
					<label style="display:flex;flex-direction:column;gap:4px;flex:1 1 220px"><strong><?php esc_html_e( 'Tracking number', 'paywallproject' ); ?> <span style="font-weight:400" class="description"><?php esc_html_e( '(optional)', 'paywallproject' ); ?></span></strong>
						<input type="text" name="tracking" class="regular-text">
					</label>
					<label style="display:flex;gap:8px;align-items:center;height:32px"><input type="checkbox" name="notify" value="1" checked> <?php echo esc_html( $order->gift_id > 0 && ! $user ? __( 'Email the gift buyer', 'paywallproject' ) : __( 'Email the reader', 'paywallproject' ) ); ?></label>
					<button type="submit" class="ppaccess-button"><?php esc_html_e( 'Save & send', 'paywallproject' ); ?></button>
					<button type="button" class="button" data-ppaccess-ship-close="<?php echo (int) $order->id; ?>"><?php esc_html_e( 'Cancel', 'paywallproject' ); ?></button>
				</form>
			<?php endif; ?>
		</div>
		<?php
		static $script_done = false;
		if ( $can_ship && ! $script_done ) {
			$script_done = true;
			\PaywallProjectAccess\Support\InlineAssets::script(
				<<<'PPACCESS_JS'
			document.addEventListener('click', function (e) {
				var open = e.target.closest('[data-ppaccess-ship-open]');
				var close = e.target.closest('[data-ppaccess-ship-close]');
				if (open) {
					var form = document.querySelector('[data-ppaccess-ship-form="' + open.getAttribute('data-ppaccess-ship-open') + '"]');
					if (form) { form.hidden = false; open.hidden = true; var t = form.querySelector('[name="tracking"]'); if (t) { t.focus(); } }
				}
				if (close) {
					var id = close.getAttribute('data-ppaccess-ship-close');
					document.querySelector('[data-ppaccess-ship-form="' + id + '"]').hidden = true;
					document.querySelector('[data-ppaccess-ship-open="' + id + '"]').hidden = false;
				}
			});
			PPACCESS_JS
			);
		}
	}

	/**
	 * Pick plans, extras and statuses; download the list.
	 *
	 * @return void
	 */
	private function render_mailing(): void {
		$levels   = array_filter( $this->container->get( LevelRepository::class )->all(), static fn( $level ) => ! $level->addon && ! $level->is_free() );
		$extras   = array_filter(
			$this->container->get( ExtraRepository::class )->all(),
			fn( Extra $extra ) => $extra->is_recurring() && $extra->physical
			// An archived extra stays on the list only while someone still gets it.
			&& ( Extra::ACTIVE === $extra->status || array() !== $this->container->get( ExtraOrders::class )->recurring_for( array( $extra->id ), array( ExtraOrder::ACTIVE, ExtraOrder::PENDING_CANCEL, ExtraOrder::PAST_DUE ) ) )
		);
		$saved    = get_option( self::PICKS_OPTION, array() );
		$saved    = is_array( $saved ) ? $saved : array();
		$picked   = array(
			'levels'   => array_map( 'absint', (array) ( $saved['levels'] ?? array() ) ),
			'extras'   => array_map( 'absint', (array) ( $saved['extras'] ?? array() ) ),
			'statuses' => (array) ( $saved['statuses'] ?? array( Subscriber::STATUS_ACTIVE, Subscriber::STATUS_TRIALING, Subscriber::STATUS_PENDING_CANCEL ) ),
		);
		$statuses = array(
			Subscriber::STATUS_ACTIVE         => __( 'Active', 'paywallproject' ),
			Subscriber::STATUS_TRIALING       => __( 'Trial', 'paywallproject' ),
			Subscriber::STATUS_PENDING_CANCEL => __( 'Canceling (paid through period end)', 'paywallproject' ),
			Subscriber::STATUS_PAST_DUE       => __( 'Past due', 'paywallproject' ),
			Subscriber::STATUS_CANCELED       => __( 'Canceled (ended)', 'paywallproject' ),
		);
		?>
		<p class="description" style="margin-top:0"><?php esc_html_e( 'Pick who gets this print run and download their names and shipping addresses. Nothing to mark here: plans don’t create orders. Your picks are remembered for next time.', 'paywallproject' ); ?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ppaccess-card" style="padding:18px 22px;max-width:760px">
			<?php wp_nonce_field( 'ppaccess_mailing_list' ); ?>
			<input type="hidden" name="action" value="ppaccess_mailing_list">
			<fieldset style="margin-bottom:18px">
				<legend style="font-weight:600;font-size:14px;margin-bottom:8px"><?php esc_html_e( '1. Who’s in this print run?', 'paywallproject' ); ?></legend>
				<div style="display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:6px 20px">
					<?php foreach ( $levels as $level ) : ?>
						<label><input type="checkbox" name="levels[]" value="<?php echo (int) $level->id; ?>" <?php checked( in_array( $level->id, $picked['levels'], true ) ); ?>> <span class="ppaccess-tag ppaccess-tag--plan"><?php esc_html_e( 'Plan', 'paywallproject' ); ?></span> <?php echo esc_html( $level->name ); ?></label>
					<?php endforeach; ?>
					<?php foreach ( $extras as $extra ) : ?>
						<label><input type="checkbox" name="extras[]" value="<?php echo (int) $extra->id; ?>" <?php checked( in_array( $extra->id, $picked['extras'], true ) ); ?>> <span class="ppaccess-tag ppaccess-tag--extra"><?php esc_html_e( 'Product', 'paywallproject' ); ?></span> <?php echo esc_html( $extra->name ); ?></label>
					<?php endforeach; ?>
				</div>
				<p class="description" style="margin:8px 0 0"><?php esc_html_e( 'Products appear here when they are mailed and renew monthly or yearly, like a print edition. One-time items, like a mug, are under Orders to ship.', 'paywallproject' ); ?></p>
			</fieldset>
			<fieldset style="margin-bottom:18px">
				<legend style="font-weight:600;font-size:14px;margin-bottom:8px"><?php esc_html_e( '2. Which statuses?', 'paywallproject' ); ?></legend>
				<div style="display:flex;flex-wrap:wrap;gap:6px 20px">
					<?php foreach ( $statuses as $key => $label ) : ?>
						<label><input type="checkbox" name="statuses[]" value="<?php echo esc_attr( $key ); ?>" <?php checked( in_array( $key, $picked['statuses'], true ) ); ?>> <?php echo esc_html( $label ); ?></label>
					<?php endforeach; ?>
				</div>
			</fieldset>
			<p style="margin:0;display:flex;gap:12px;align-items:center;flex-wrap:wrap">
				<button type="submit" class="ppaccess-button"><?php esc_html_e( 'Download mailing list (CSV)', 'paywallproject' ); ?></button>
				<span class="description"><?php esc_html_e( 'One row per reader, with their shipping address and what they get.', 'paywallproject' ); ?></span>
			</p>
		</form>
		<?php
	}

	/**
	 * The extra's main photo, or a package icon.
	 *
	 * @param Extra|null $extra Extra.
	 * @return string HTML.
	 */
	private function photo( ?Extra $extra ): string {
		$id = $extra ? (int) ( $extra->image_ids[0] ?? 0 ) : 0;
		if ( $id > 0 ) {
			$img = wp_get_attachment_image( $id, array( 52, 52 ), false, array( 'style' => 'width:52px;height:52px;object-fit:cover;border-radius:8px;flex:0 0 auto' ) );
			if ( is_string( $img ) && '' !== $img ) {
				return $img;
			}
		}
		return '<span aria-hidden="true" style="flex:0 0 auto;width:52px;height:52px;border-radius:8px;border:1px solid #dcdcde;background:#f6f7f7;display:flex;align-items:center;justify-content:center;color:#8c8f94"><span class="dashicons dashicons-archive"></span></span>';
	}
}
