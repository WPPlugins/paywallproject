<?php
/**
 * Extras on the checkout form and in My Account.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Frontend;

use PaywallProjectAccess\Domain\Extra;
use PaywallProjectAccess\Domain\ExtraOrder;
use PaywallProjectAccess\Extras\ExtraOrders;
use PaywallProjectAccess\Extras\ExtraRepository;
use PaywallProjectAccess\Extras\ExtraService;
use PaywallProjectAccess\Domain\AddOn;
use PaywallProjectAccess\Domain\Level;
use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Subscriptions\AddOns;
use PaywallProjectAccess\Support\CurrencyFormatter;
use PaywallProjectAccess\Support\IntervalLabels;
use PaywallProjectAccess\Support\Settings;

/**
 * Renders the extras list a reader ticks at checkout, and the extras and
 * orders cards in My Account. Prints nothing on a site that sells no extras.
 *
 * @package PaywallProjectAccess
 */
final class ExtrasView {

	/**
	 * Constructor.
	 *
	 * @param ExtraService                                                 $service  Extras.
	 * @param ExtraRepository                                              $extras   Extras storage.
	 * @param ExtraOrders                                                  $orders   Orders.
	 * @param Settings                                                     $settings Settings.
	 * @param \PaywallProjectAccess\Subscriptions\PaymentMethodLabels|null $payment_labels "Paid with …" lookups (optional).
	 */
	public function __construct(
		private readonly ExtraService $service,
		private readonly ExtraRepository $extras,
		private readonly ExtraOrders $orders,
		private readonly Settings $settings,
		private readonly ?\PaywallProjectAccess\Subscriptions\PaymentMethodLabels $payment_labels = null
	) {}

	/**
	 * The reader's payment methods by subscription, for "Paid with …".
	 *
	 * @param int $user_id Reader.
	 * @return array<string,string>
	 */
	private function labels( int $user_id ): array {
		if ( null === $this->payment_labels ) {
			return array();
		}
		try {
			return $this->payment_labels->for_customer( $user_id, (string) get_user_meta( $user_id, Subscriber::META_CUSTOMER_ID, true ) );
		} catch ( \Throwable $e ) {
			return array();
		}
	}

	/**
	 * "Visa •••• 4242" for one of the reader's subscriptions, or ''.
	 *
	 * @param int    $user_id         Reader.
	 * @param string $subscription_id Subscription.
	 * @return string
	 */
	public function payment_label( int $user_id, string $subscription_id ): string {
		return \PaywallProjectAccess\Subscriptions\PaymentMethodLabels::pick( $this->labels( $user_id ), $subscription_id );
	}


	/**
	 * The "Add to your order" section for a checkout form: the other levels
	 * and the products the level being bought offers.
	 *
	 * @param int $user_id       Reader, or 0.
	 * @param int $plan_level_id Level being bought.
	 * @return string HTML, or empty when nothing is on offer.
	 */
	public function checkout_section( int $user_id, int $plan_level_id ): string {
		$levels = $this->service->available_levels( $user_id, $plan_level_id );
		$extras = $this->service->available_for( $user_id, $plan_level_id );
		if ( array() === $extras && array() === $levels ) {
			return '';
		}
		$address = $this->saved_address( $user_id );
		ob_start();
		?>
		<fieldset class="ppaccess-extras" data-ppaccess-extras>
			<legend class="ppaccess-extras-title"><?php esc_html_e( 'Add to your order', 'paywallproject' ); ?> <span class="ppaccess-extras-optional"><?php esc_html_e( '(optional)', 'paywallproject' ); ?></span></legend>
			<div class="ppaccess-extras-list">
				<?php foreach ( $levels as $level ) : ?>
					<?php echo $this->level_row( $level, false ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in level_row(). ?>
				<?php endforeach; ?>
				<?php foreach ( $extras as $extra ) : ?>
					<?php echo $this->checkout_row( $extra ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in checkout_row(). ?>
				<?php endforeach; ?>
			</div>
			<div class="ppaccess-extras-address" data-ppaccess-extras-address hidden>
				<p class="ppaccess-extras-address-title"><?php esc_html_e( 'Shipping address', 'paywallproject' ); ?></p>
				<p class="ppaccess-extras-hint"><?php esc_html_e( 'For the items we mail to you.', 'paywallproject' ); ?></p>
				<?php echo $this->address_fields( $address ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in address_fields(). ?>
			</div>
			<p class="ppaccess-extras-total" data-ppaccess-extras-total hidden></p>
			<p class="ppaccess-extras-hint"><?php esc_html_e( 'Charged to the same payment method, separately from your plan.', 'paywallproject' ); ?> <span data-ppaccess-extras-renews hidden><?php esc_html_e( 'Each one that renews does so on its own until you cancel it in your account.', 'paywallproject' ); ?></span></p>
		</fieldset>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Products to add to a gift, shipped to the recipient. Printed inside the
	 * gift form; the picks ride on the gift's payment.
	 *
	 * @return string HTML, or empty when nothing is on offer.
	 */
	public function gift_section(): string {
		$extras = $this->service->gift_products();
		if ( array() === $extras ) {
			return '';
		}
		$offers = $this->service->gift_offers();
		$slugs  = array();
		ob_start();
		?>
		<fieldset class="ppaccess-extras ppaccess-extras--gift" data-ppaccess-extras data-ppaccess-extras-gift hidden>
			<legend class="ppaccess-extras-title"><?php esc_html_e( 'Add to the gift', 'paywallproject' ); ?> <span class="ppaccess-extras-optional"><?php esc_html_e( '(optional)', 'paywallproject' ); ?></span></legend>
			<p class="ppaccess-extras-hint" style="margin:0 0 10px"><?php esc_html_e( 'These go to the recipient with the gift. Anything we mail goes to the address you enter below.', 'paywallproject' ); ?></p>
			<div class="ppaccess-extras-list">
				<?php foreach ( $extras as $extra ) : ?>
					<?php
					$for = array();
					foreach ( $offers[ $extra->id ] ?? array() as $level_id ) {
						$slugs[ $level_id ] = $slugs[ $level_id ] ?? (string) ( $this->service->level( $level_id )->slug ?? '' );
						$for[]              = $slugs[ $level_id ];
					}
					?>
					<div data-ppaccess-gift-for="<?php echo esc_attr( ' ' . implode( ' ', array_filter( $for ) ) . ' ' ); ?>">
						<?php echo $this->checkout_row( $extra ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in checkout_row(). ?>
					</div>
				<?php endforeach; ?>
			</div>
			<div class="ppaccess-extras-address" data-ppaccess-extras-address hidden>
				<p class="ppaccess-extras-address-title"><?php esc_html_e( 'The recipient’s address', 'paywallproject' ); ?></p>
				<p class="ppaccess-extras-hint"><?php esc_html_e( 'Where we mail it. To hand it over yourself, enter your own address.', 'paywallproject' ); ?></p>
				<?php echo $this->address_fields( array() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in address_fields(). ?>
			</div>
			<p class="ppaccess-extras-total" data-ppaccess-extras-total hidden></p>
			<p class="ppaccess-extras-hint"><?php esc_html_e( 'Charged with the gift, in one payment.', 'paywallproject' ); ?></p>
		</fieldset>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * One tickable level, sold as its own subscription beside the plan.
	 *
	 * @param \PaywallProjectAccess\Domain\Level $level   Level.
	 * @param bool                               $checked Whether it starts ticked.
	 * @return string HTML.
	 */
	private function level_row( \PaywallProjectAccess\Domain\Level $level, bool $checked ): string {
		$count   = max( 1, (int) $level->interval_count );
		$billing = ! $level->recurring ? Extra::ONCE : ( 1 === $count && in_array( $level->interval, array( 'month', 'year' ), true ) ? $level->interval : 'other' );
		$sale    = $level->addon_sale();
		$cents   = $sale->regular_cents();
		$price   = $this->level_price_label( $level );
		$about   = trim( wp_strip_all_tags( (string) $level->description ) );
		ob_start();
		?>
		<div class="ppaccess-extra" data-ppaccess-extra-level="<?php echo (int) $level->id; ?>" data-amount="<?php echo (int) $sale->cents(); ?>" data-renews="<?php echo (int) $cents; ?>" data-billing="<?php echo esc_attr( $billing ); ?>" data-physical="0" data-currency="<?php echo esc_attr( (string) $level->currency ); ?>">
			<label class="ppaccess-extra-main">
				<input type="checkbox" name="ppaccess_addon_levels[]" value="<?php echo (int) $level->id; ?>"<?php checked( $checked ); ?>>
				<span class="ppaccess-extra-text">
					<span class="ppaccess-extra-name"><?php echo esc_html( $level->name ); ?></span>
					<?php if ( '' !== $about ) : ?>
						<span class="ppaccess-extra-desc"><?php echo esc_html( wp_trim_words( $about, 20 ) ); ?></span>
					<?php endif; ?>
				</span>
				<?php if ( $sale->running() ) : ?>
					<span class="ppaccess-extra-price is-sale"><span class="ppaccess-sale-tag"><?php esc_html_e( 'Sale', 'paywallproject' ); ?></span> <del><?php echo esc_html( $this->money( $cents, (string) $level->currency ) ); ?></del> <ins><?php echo esc_html( $this->money( $sale->cents(), (string) $level->currency ) ); ?></ins>
						<?php if ( $level->recurring ) : ?>
							<?php /* translators: %s: the level's regular price and schedule, such as "$8.00 / month". */ ?>
							<span class="ppaccess-sale-then"><?php echo esc_html( sprintf( __( 'first payment, then %s', 'paywallproject' ), $price ) ); ?></span>
						<?php endif; ?>
					</span>
				<?php else : ?>
					<span class="ppaccess-extra-price"><?php echo esc_html( $price ); ?></span>
				<?php endif; ?>
			</label>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * A level's price and schedule, such as "$5.00 / month".
	 *
	 * @param Level $level Level.
	 * @return string
	 */
	private function level_price_label( Level $level ): string {
		$count = max( 1, (int) $level->interval_count );
		$price = $this->money( (int) round( (float) $level->price * 100 ), (string) $level->currency );
		if ( ! $level->recurring ) {
			return $price;
		}
		return 1 === $count
			/* translators: 1: price, 2: billing unit such as "month". */
			? sprintf( __( '%1$s / %2$s', 'paywallproject' ), $price, IntervalLabels::unit( (string) $level->interval ) )
			/* translators: 1: price, 2: number of units, 3: billing unit such as "months". */
			: sprintf( __( '%1$s every %2$d %3$s', 'paywallproject' ), $price, $count, IntervalLabels::unit( (string) $level->interval, $count ) );
	}

	/**
	 * One tickable extra.
	 *
	 * @param Extra $extra   Extra.
	 * @param bool  $checked Whether it starts ticked.
	 * @return string HTML.
	 */
	private function checkout_row( Extra $extra, bool $checked = false ): string {
		ob_start();
		?>
		<div class="ppaccess-extra" data-ppaccess-extra="<?php echo (int) $extra->id; ?>" data-amount="<?php echo (int) $extra->charge_cents(); ?>" data-renews="<?php echo (int) $extra->amount_cents(); ?>" data-billing="<?php echo esc_attr( $extra->billing ); ?>" data-physical="<?php echo $extra->physical ? '1' : '0'; ?>" data-currency="<?php echo esc_attr( $extra->currency ); ?>">
			<label class="ppaccess-extra-main">
				<input type="checkbox" name="ppaccess_extras[]" value="<?php echo (int) $extra->id; ?>"<?php checked( $checked ); ?>>
				<?php echo $this->thumb( $extra, 'ppaccess-extra-thumb' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in thumb(). ?>
				<span class="ppaccess-extra-text">
					<span class="ppaccess-extra-name"><?php echo esc_html( $extra->name ); ?>
						<?php if ( $extra->physical ) : ?>
							<span class="ppaccess-extra-badge"><?php esc_html_e( 'Ships', 'paywallproject' ); ?></span>
						<?php endif; ?>
					</span>
					<?php if ( '' !== $extra->description ) : ?>
						<span class="ppaccess-extra-desc"><?php echo esc_html( $extra->description ); ?></span>
					<?php endif; ?>
				</span>
				<span class="ppaccess-extra-price<?php echo $extra->sale()->running() ? ' is-sale' : ''; ?>"><?php echo $this->price_html( $extra ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in price_html(). ?></span>
			</label>
			<?php if ( array() !== $extra->sizes ) : ?>
				<label class="ppaccess-extra-size" hidden>
					<span><?php esc_html_e( 'Option', 'paywallproject' ); ?></span>
					<select name="ppaccess_extra_size[<?php echo (int) $extra->id; ?>]">
						<option value=""><?php esc_html_e( 'Choose…', 'paywallproject' ); ?></option>
						<?php foreach ( $extra->sizes as $size ) : ?>
							<option value="<?php echo esc_attr( $size ); ?>"><?php echo esc_html( $size ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
			<?php endif; ?>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * The reader's subscriptions besides their plan (add-on levels and
	 * recurring products), each as its own box with its own buttons, then
	 * "Add a subscription", which opens the list in a dialog. Placed under
	 * the plan in My Account → Your subscriptions.
	 *
	 * @param int  $user_id       Reader.
	 * @param int  $plan_level_id Their plan.
	 * @param bool $plan_active  Whether their plan is active.
	 * @return string HTML.
	 */
	public function account_cards( int $user_id, int $plan_level_id, bool $plan_active ): string {
		$orders    = $this->orders->for_user( $user_id );
		$recurring = array_values(
			array_filter(
				$orders,
				static fn( ExtraOrder $o ): bool => $o->is_recurring() && (
					in_array( $o->status, array( ExtraOrder::ACTIVE, ExtraOrder::PENDING_CANCEL, ExtraOrder::PAST_DUE ), true )
					|| ( ExtraOrder::INCOMPLETE === $o->status && '' !== $o->approve_url )
				)
			)
		);
		$addons    = self::shown_addons( $user_id );
		$to_add    = $plan_active ? $this->service->available_for( $user_id, $plan_level_id ) : array();
		$levels    = $plan_active ? $this->service->available_levels( $user_id, $plan_level_id ) : array();
		$held      = array() !== $recurring || array() !== $addons;
		// From the paywall's "Add …" button: open the list with that level ticked.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only preselection.
		$preselect = isset( $_GET['ppaccess_add'] ) ? absint( wp_unslash( (string) $_GET['ppaccess_add'] ) ) : 0;
		// From the promo bar: open the list, with its one product ticked.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only preselection.
		$preselect_extra = isset( $_GET['ppaccess_add_extra'] ) ? absint( wp_unslash( (string) $_GET['ppaccess_add_extra'] ) ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only flag.
		$from_promo = isset( $_GET[ PromoBar::QUERY_ARG ] );
		// From checkout for the plan they already have (OwnPlanCheckout).
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only flag.
		$open_now = $from_promo || isset( $_GET['ppaccess_open_add'] );
		if ( ! $held && array() === $to_add && array() === $levels ) {
			return '';
		}
		$date       = (string) get_option( 'date_format', 'F j, Y' );
		$cancelable = false;
		ob_start();
		?>
		<div class="ppaccess-subboxes ppaccess-addons-card" id="ppaccess-add-ons" data-ppaccess-extras-account data-ppaccess-addons>
			<?php if ( array() !== $addons || array() !== $recurring ) : ?>
				<h3 class="ppaccess-subboxes-label"><?php esc_html_e( 'Add-ons', 'paywallproject' ); ?></h3>
			<?php endif; ?>
			<?php foreach ( $addons as $addon ) : ?>
				<?php
				$cancelable = $cancelable || $addon->can_cancel();
				echo $this->addon_level_row( $addon, $date ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in addon_level_row().
				?>
			<?php endforeach; ?>
			<?php foreach ( $recurring as $order ) : ?>
				<?php
				$extra = $this->extras->find( $order->extra_id );
				$when  = $order->expires_at > 0 ? wp_date( $date, $order->expires_at ) : '';
				$badge = array( __( 'Active', 'paywallproject' ), 'ok' );
				if ( ExtraOrder::INCOMPLETE === $order->status ) {
					$meta  = __( 'Waiting for your bank’s approval', 'paywallproject' );
					$badge = array( __( 'Needs approval', 'paywallproject' ), 'warn' );
				} elseif ( ExtraOrder::PENDING_CANCEL === $order->status ) {
					/* translators: %s: date. */
					$meta  = sprintf( __( 'Ends %s. You won’t be charged again.', 'paywallproject' ), $when );
					$badge = array( __( 'Ending', 'paywallproject' ), 'warn' );
				} elseif ( ExtraOrder::PAST_DUE === $order->status ) {
					$meta  = __( 'Payment due', 'paywallproject' );
					$badge = array( __( 'Past due', 'paywallproject' ), 'bad' );
				} else {
					/* translators: %s: date. */
					$meta = sprintf( __( 'Renews %s', 'paywallproject' ), $when );
				}
				?>
				<?php
				$buttons = '';
				$menu    = '';
				if ( ExtraOrder::INCOMPLETE === $order->status ) {
					$buttons = '<a class="ppaccess-button" href="' . esc_url( $order->approve_url ) . '" data-ppaccess-extra-approve>' . esc_html__( 'Approve payment', 'paywallproject' ) . '</a>';
				} elseif ( ExtraOrder::PENDING_CANCEL === $order->status ) {
					$buttons = '<button type="button" class="ppaccess-button ppaccess-button--secondary" data-ppaccess-extra-action="resume" data-order-id="' . (int) $order->id . '">' . esc_html__( 'Resume', 'paywallproject' ) . '</button>';
				} else {
					$cancelable = true;
					if ( ExtraOrder::PAST_DUE === $order->status ) {
						$buttons = '<button type="button" class="ppaccess-button" data-ppaccess-fix-card>' . esc_html__( 'Update card', 'paywallproject' ) . '</button>';
					}
					$menu = '<button type="button" class="ppaccess-button ppaccess-button--secondary" data-ppaccess-account-action="cancel-addon" data-extra-order-id="' . (int) $order->id . '">' . esc_html__( 'Cancel', 'paywallproject' ) . '</button>';
				}
				// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in box().
				echo self::box(
					array(
						'class'       => 'ppaccess-extras-row',
						'attrs'       => 'data-ppaccess-extra-order="' . (int) $order->id . '"',
						'title'       => ( $extra ? $extra->name : '' ) . ( '' !== $order->size ? ' · ' . $order->size : '' ),
						'title_class' => 'ppaccess-extras-row-name',
						'badge'       => $badge,
						'meta'        => $meta,
						'meta_strong' => $when,
						'meta_class'  => 'ppaccess-extras-row-meta' . ( ExtraOrder::PAST_DUE === $order->status ? ' is-due' : '' ),
						'price'       => $extra ? $this->money( $extra->amount_cents(), $extra->currency ) : '',
						'per'         => $extra && Extra::YEAR === $extra->billing ? self::per_label( 'year' ) : self::per_label( 'month' ),
						'buttons'     => $buttons,
						'menu'        => $menu,
					)
				);
				// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
				?>
			<?php endforeach; ?>
			<?php if ( array() !== $to_add || array() !== $levels ) : ?>
				<p class="ppaccess-subboxes-add"><button type="button" class="ppaccess-add-row" data-ppaccess-open-add<?php echo $preselect > 0 || $preselect_extra > 0 || $open_now ? ' data-ppaccess-open-now' : ''; ?><?php echo $from_promo ? ' data-ppaccess-from-promo' : ''; ?>><span aria-hidden="true">+</span> <?php esc_html_e( 'Add a subscription', 'paywallproject' ); ?></button></p>
				<div class="ppaccess-modal" data-ppaccess-modal="add-subscription" hidden>
					<div class="ppaccess-modal__backdrop" data-ppaccess-modal-close></div>
					<div class="ppaccess-modal__dialog ppaccess-modal__dialog--wide" role="dialog" aria-modal="true" aria-labelledby="ppaccess-add-subscription-title">
						<h3 class="ppaccess-modal__title" id="ppaccess-add-subscription-title"><?php esc_html_e( 'Add to your subscription', 'paywallproject' ); ?></h3>
						<form class="ppaccess-extras-add-form" data-ppaccess-extras-add>
							<div class="ppaccess-extras-list">
								<?php foreach ( $levels as $level ) : ?>
									<?php echo $this->level_row( $level, $level->id === $preselect ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in level_row(). ?>
								<?php endforeach; ?>
								<?php foreach ( $to_add as $extra ) : ?>
									<?php echo $this->checkout_row( $extra, $extra->id === $preselect_extra ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in checkout_row(). ?>
								<?php endforeach; ?>
							</div>
							<div class="ppaccess-extras-address" data-ppaccess-extras-address hidden>
								<p class="ppaccess-extras-address-title"><?php esc_html_e( 'Shipping address', 'paywallproject' ); ?></p>
								<?php echo $this->address_fields( $this->saved_address( $user_id ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in address_fields(). ?>
							</div>
							<p class="ppaccess-extras-total" data-ppaccess-extras-total hidden></p>
							<?php
							$plan       = Subscriber::for_user( $user_id );
							$pay        = $this->payment_label( $user_id, $plan ? $plan->subscription_id() : '' );
							$needs_card = '' === $this->service->saved_card( $user_id );
							?>
							<?php if ( $needs_card ) : ?>
								<?php
								// No card on file (a subscriber added by hand, an
								// import, a free level): they enter one here.
								$level = $plan && $plan->level_id() ? \PaywallProjectAccess\Plugin::instance()->container()->get( \PaywallProjectAccess\Subscriptions\LevelRepository::class )->find( $plan->level_id() ) : null;
								?>
								<div class="ppaccess-extras-card" data-ppaccess-add-card data-currency="<?php echo esc_attr( $level ? (string) $level->currency : (string) $this->settings->get( 'currency', 'USD' ) ); ?>">
									<p class="ppaccess-extras-address-title"><?php esc_html_e( 'Card', 'paywallproject' ); ?></p>
									<div class="ppaccess-card-field" data-ppaccess-add-card-element></div>
									<p class="ppaccess-extras-hint"><?php esc_html_e( 'We don’t have a card on file for you yet. It’s saved for these add-ons and their renewals.', 'paywallproject' ); ?></p>
								</div>
							<?php else : ?>
								<p class="ppaccess-extras-hint">
									<?php
									echo esc_html(
										'' !== $pay
											/* translators: %s: payment method, such as "Visa ending in 4242". */
											? sprintf( __( 'Charged to %s, the payment method on your subscription.', 'paywallproject' ), $pay )
											: __( 'Charged to the payment method on your subscription.', 'paywallproject' )
									);
									?>
								</p>
							<?php endif; ?>
							<?php if ( (bool) $this->settings->get( 'stripe_tax_enabled' ) ) : ?>
								<p class="ppaccess-extras-hint"><?php esc_html_e( 'Plus sales tax, worked out when you pay.', 'paywallproject' ); ?></p>
							<?php endif; ?>
							<div class="ppaccess-modal__actions">
								<button type="button" class="ppaccess-button ppaccess-button--secondary" data-ppaccess-modal-close><?php esc_html_e( 'Not now', 'paywallproject' ); ?></button>
								<button type="submit" class="ppaccess-button"><?php esc_html_e( 'Add to my subscription', 'paywallproject' ); ?></button>
							</div>
							<div class="ppaccess-form-result" role="status" aria-live="polite"></div>
						</form>
					</div>
				</div>
			<?php endif; ?>
		</div>
		<?php
		$html = (string) ob_get_clean();
		return $cancelable ? $html . $this->cancel_modal() : $html;
	}

	/**
	 * "Mug, Weekly print edition" for a payment's orders, for billing history.
	 *
	 * @param int[] $order_ids Orders.
	 * @return string
	 */
	public function order_names( array $order_ids ): string {
		$names = array();
		foreach ( $order_ids as $id ) {
			$order = $this->orders->find( (int) $id );
			$extra = $order ? $this->extras->find( $order->extra_id ) : null;
			if ( $extra ) {
				$names[] = $extra->name;
			}
		}
		return implode( ', ', array_unique( $names ) );
	}

	/**
	 * My Account → Orders & delivery: one-time products, with shipping and
	 * tracking. Empty when the reader has none.
	 *
	 * @param int $user_id Reader.
	 * @return string HTML.
	 */
	public function orders_section( int $user_id ): string {
		$one_time = array_values( array_filter( $this->orders->for_user( $user_id ), static fn( ExtraOrder $o ): bool => ! $o->is_recurring() && in_array( $o->status, array( ExtraOrder::PROCESSING, ExtraOrder::PAID, ExtraOrder::SHIPPED, ExtraOrder::REFUNDED ), true ) ) );
		$date     = (string) get_option( 'date_format', 'F j, Y' );
		ob_start();
		?>
		<?php if ( array() !== $one_time ) : ?>
		<section class="ppaccess-account-card ppaccess-account-section ppaccess-orders-card" id="ppaccess-orders" data-ppaccess-orders>
			<h2 class="ppaccess-account-card-title"><?php esc_html_e( 'Orders & delivery', 'paywallproject' ); ?></h2>
			<?php foreach ( $one_time as $order ) : ?>
				<?php $extra = $this->extras->find( $order->extra_id ); ?>
				<div class="ppaccess-extras-row" data-ppaccess-order="<?php echo (int) $order->id; ?>">
					<?php echo $extra ? $this->thumb( $extra, 'ppaccess-extra-thumb ppaccess-extra-thumb--small' ) : ''; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in thumb(). ?>
					<div class="ppaccess-extras-row-text">
						<div class="ppaccess-extras-row-name"><?php echo esc_html( $extra ? $extra->name : '' ); ?><?php echo '' !== $order->size ? ' · ' . esc_html( $order->size ) : ''; ?></div>
						<div class="ppaccess-extras-row-meta">
							<?php
							$ordered = strtotime( $order->created_at . ' UTC' );
							/* translators: 1: price, 2: date. */
							echo esc_html( sprintf( __( '%1$s · ordered %2$s', 'paywallproject' ), $this->money( $order->amount_cents, $order->currency ), $ordered ? wp_date( $date, $ordered ) : '' ) );
							?>
						</div>
					</div>
					<div class="ppaccess-orders-status">
						<?php if ( ExtraOrder::SHIPPED === $order->status ) : ?>
							<span class="ppaccess-orders-shipped">
								<?php
								/* translators: %s: date shipped. */
								echo esc_html( sprintf( __( 'Shipped %s', 'paywallproject' ), $order->shipped_at ? wp_date( $date, $order->shipped_at ) : '' ) );
								echo '' !== $order->carrier ? ' · ' . esc_html( $order->carrier ) : '';
								?>
							</span>
							<?php $track = ExtraService::tracking_url( $order->carrier, $order->tracking_number ); ?>
							<?php if ( '' !== $order->tracking_number ) : ?>
								<?php if ( '' !== $track ) : ?>
									<a href="<?php echo esc_url( $track ); ?>" target="_blank" rel="noopener"><?php echo esc_html( sprintf( /* translators: %s: tracking number. */ __( 'Track %s', 'paywallproject' ), $order->tracking_number ) ); ?></a>
								<?php else : ?>
									<span><?php echo esc_html( sprintf( /* translators: %s: tracking number. */ __( 'Tracking: %s', 'paywallproject' ), $order->tracking_number ) ); ?></span>
								<?php endif; ?>
							<?php endif; ?>
						<?php elseif ( ExtraOrder::REFUNDED === $order->status ) : ?>
							<span><?php esc_html_e( 'Refunded', 'paywallproject' ); ?></span>
						<?php elseif ( ExtraOrder::PROCESSING === $order->status ) : ?>
							<span><?php esc_html_e( 'Payment processing', 'paywallproject' ); ?></span>
						<?php elseif ( array() !== $order->ship_to ) : ?>
							<span><?php esc_html_e( 'Preparing to ship', 'paywallproject' ); ?></span>
						<?php else : ?>
							<span><?php esc_html_e( 'Paid', 'paywallproject' ); ?></span>
						<?php endif; ?>
					</div>
				</div>
			<?php endforeach; ?>
		</section>
		<?php endif; ?>
		<?php
		return (string) ob_get_clean();
	}


	/**
	 * Names of everything the reader has that renews besides their plan, for
	 * the "also cancel my add-ons" choice when they cancel the plan.
	 *
	 * @param int $user_id Reader.
	 * @return string[]
	 */
	public function renewing_names( int $user_id ): array {
		$names = array();
		foreach ( AddOns::for_user( $user_id ) as $addon ) {
			$level = $addon->can_cancel() ? $this->service->level( $addon->level_id ) : null;
			if ( $level ) {
				$names[] = $level->name;
			}
		}
		foreach ( $this->service->renewing( $user_id ) as $order ) {
			$extra = $this->extras->find( $order->extra_id );
			if ( $extra ) {
				$names[] = $extra->name;
			}
		}
		return $names;
	}

	/**
	 * Names of the add-ons and products set to end, which "Resume" can
	 * start again along with the plan.
	 *
	 * @param int $user_id Reader.
	 * @return string[]
	 */
	public function ending_names( int $user_id ): array {
		$names = array();
		foreach ( AddOns::for_user( $user_id ) as $addon ) {
			$level = $addon->is_recurring() && Subscriber::STATUS_PENDING_CANCEL === $addon->status && $addon->is_active() ? $this->service->level( $addon->level_id ) : null;
			if ( $level ) {
				$names[] = $level->name;
			}
		}
		foreach ( $this->orders->for_user( $user_id ) as $order ) {
			$extra = $order->is_recurring() && ExtraOrder::PENDING_CANCEL === $order->status ? $this->extras->find( $order->extra_id ) : null;
			if ( $extra ) {
				$names[] = $extra->name;
			}
		}
		return $names;
	}

	/**
	 * What the reader has besides their plan, for the plan card's wording:
	 * how many are live, how many will renew, and how many have a failed
	 * payment.
	 *
	 * @param int $user_id Reader.
	 * @return array{live:int,renewing:int,past_due:int}
	 */
	public function addon_summary( int $user_id ): array {
		$sum = array(
			'live'     => 0,
			'renewing' => 0,
			'past_due' => 0,
		);
		foreach ( AddOns::for_user( $user_id ) as $addon ) {
			if ( ! $addon->is_active() && Subscriber::STATUS_PAST_DUE !== $addon->status ) {
				continue;
			}
			++$sum['live'];
			$sum['renewing'] += $addon->can_cancel() ? 1 : 0;
			$sum['past_due'] += Subscriber::STATUS_PAST_DUE === $addon->status ? 1 : 0;
		}
		foreach ( $this->orders->for_user( $user_id ) as $order ) {
			if ( ! $order->is_recurring() || ! $order->is_live() ) {
				continue;
			}
			++$sum['live'];
			$sum['renewing'] += ExtraOrder::PENDING_CANCEL !== $order->status ? 1 : 0;
			$sum['past_due'] += ExtraOrder::PAST_DUE === $order->status ? 1 : 0;
		}
		return $sum;
	}

	/**
	 * When the reader's add-ons and products next renew: the soonest
	 * renewal date among those still set to renew, or 0 for none.
	 *
	 * @param int $user_id Reader.
	 * @return int Unix time.
	 */
	public function next_renewal( int $user_id ): int {
		$dates = array();
		foreach ( AddOns::for_user( $user_id ) as $addon ) {
			if ( in_array( $addon->status, array( Subscriber::STATUS_ACTIVE, Subscriber::STATUS_TRIALING ), true ) && $addon->can_cancel() ) {
				$dates[] = $addon->expires_at;
			}
		}
		foreach ( $this->orders->for_user( $user_id ) as $order ) {
			if ( $order->is_recurring() && ExtraOrder::ACTIVE === $order->status && '' !== $order->subscription_id ) {
				$dates[] = $order->expires_at;
			}
		}
		$dates = array_filter( $dates, static fn( int $at ): bool => $at > time() );
		return $dates ? min( $dates ) : 0;
	}

	/**
	 * The "Update payment method" dialog: first the method on file with
	 * "Update with card" and "Use a bank account", then just that form.
	 * Whatever is saved pays for every subscription and pays anything that
	 * failed. Opened by any [data-ppaccess-fix-card] button.
	 *
	 * @param string $currency The reader's currency, which decides what Stripe offers.
	 * @param string $current  The payment method on file ("Visa •••• 4242"), or ''.
	 * @return string HTML.
	 */
	public function card_panel( string $currency = 'USD', string $current = '' ): string {
		ob_start();
		?>
		<div class="ppaccess-modal" data-ppaccess-modal="payment-method" data-ppaccess-fix-card-panel data-currency="<?php echo esc_attr( strtolower( '' !== $currency ? $currency : 'usd' ) ); ?>" hidden>
			<div class="ppaccess-modal__backdrop" data-ppaccess-modal-close></div>
			<div class="ppaccess-modal__dialog ppaccess-modal__dialog--wide ppaccess-paydlg" role="dialog" aria-modal="true" aria-labelledby="ppaccess-paydlg-title">
				<div data-ppaccess-pay-step="choose">
					<h3 class="ppaccess-modal__title" id="ppaccess-paydlg-title"><?php esc_html_e( 'Payment details', 'paywallproject' ); ?></h3>
					<?php if ( '' !== $current ) : ?>
						<div class="ppaccess-paydlg-current">
							<span class="ppaccess-paydlg-label"><?php esc_html_e( 'Payment method', 'paywallproject' ); ?></span>
							<span class="ppaccess-paydlg-method"><?php echo self::brand_logo( $current ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed markup. ?><span><?php echo esc_html( $current ); ?></span></span>
						</div>
					<?php endif; ?>
					<button type="button" class="ppaccess-button ppaccess-button--secondary ppaccess-paydlg-choice" data-ppaccess-pay-type="card"><?php esc_html_e( 'Update with card', 'paywallproject' ); ?></button>
					<button type="button" class="ppaccess-button ppaccess-button--secondary ppaccess-paydlg-choice" data-ppaccess-pay-type="us_bank_account"><?php esc_html_e( 'Use a bank account', 'paywallproject' ); ?></button>
					<p class="ppaccess-paydlg-secure"><?php esc_html_e( 'Secure payment by Stripe', 'paywallproject' ); ?></p>
				</div>
				<div data-ppaccess-pay-step="enter" hidden>
					<h3 class="ppaccess-modal__title"><?php esc_html_e( 'Enter payment details', 'paywallproject' ); ?></h3>
					<div class="ppaccess-extras-card-element" data-ppaccess-fix-card-element></div>
					<p class="ppaccess-paydlg-note"><?php esc_html_e( 'This will be used for all your subscriptions. Anything you owe is charged to it now.', 'paywallproject' ); ?></p>
					<button type="button" class="ppaccess-button ppaccess-paydlg-save" data-ppaccess-fix-card-pay><?php esc_html_e( 'Save', 'paywallproject' ); ?></button>
					<p class="ppaccess-paydlg-back"><button type="button" class="ppaccess-link-button" data-ppaccess-pay-back><?php esc_html_e( 'Use a different payment method', 'paywallproject' ); ?></button></p>
					<div class="ppaccess-form-result" role="status" aria-live="polite" data-ppaccess-fix-card-result></div>
				</div>
			</div>
		</div>
		<?php
		return (string) ob_get_clean();
	}


	/**
	 * What a plan change does to each of the reader's other subscriptions,
	 * for the confirm step. An add-on the new plan includes ends: now with
	 * its unused time credited when the change is prorated, otherwise when
	 * its paid period runs out. Everything else carries on as it is.
	 *
	 * @param int    $user_id      Reader.
	 * @param int    $new_level_id Plan they are moving to.
	 * @param string $billing_mode PlanChangeBilling mode of the change ('' for a new checkout).
	 * @return list<array{name:string,price:string,effect:string,date:string,credit:string}>
	 */
	public function plan_change_effects( int $user_id, int $new_level_id, string $billing_mode ): array {
		$date  = (string) get_option( 'date_format', 'F j, Y' );
		$now   = time();
		$items = array();
		foreach ( AddOns::for_user( $user_id ) as $addon ) {
			$level = $addon->is_active() ? $this->service->level( $addon->level_id ) : null;
			if ( ! $level ) {
				continue;
			}
			$item = array(
				'name'   => $level->name,
				'price'  => $this->level_price_label( $level ),
				'effect' => Subscriber::STATUS_PENDING_CANCEL === $addon->status || ! $addon->is_recurring() ? 'ending' : 'continues',
				'date'   => $addon->expires_at > 0 ? wp_date( $date, $addon->expires_at ) : '',
				'credit' => '',
			);
			if ( $addon->can_cancel() && AddOns::plan_includes( $new_level_id, $addon->level_id ) ) {
				if ( \PaywallProjectAccess\Subscriptions\PlanChangeBilling::PRORATE === $billing_mode ) {
					$item['effect'] = 'ends_now';
					$item['credit'] = $this->money( self::unused_cents( $level, $addon->expires_at, $now ), (string) $level->currency );
				} else {
					$item['effect'] = 'ends_at';
				}
			}
			$items[] = $item;
		}
		foreach ( $this->orders->for_user( $user_id ) as $order ) {
			$extra = $order->is_recurring() && $order->is_live() ? $this->extras->find( $order->extra_id ) : null;
			if ( ! $extra ) {
				continue;
			}
			$items[] = array(
				'name'   => $extra->name,
				'price'  => $this->price_label( $extra ),
				'effect' => ExtraOrder::PENDING_CANCEL === $order->status ? 'ending' : 'continues',
				'date'   => $order->expires_at > 0 ? wp_date( $date, $order->expires_at ) : '',
				'credit' => '',
			);
		}
		return $items;
	}

	/**
	 * Roughly what is left of a paid period, as Stripe will credit it.
	 *
	 * @param Level $level   Level.
	 * @param int   $ends_at End of the paid period.
	 * @param int   $now     Now.
	 * @return int Cents.
	 */
	private static function unused_cents( Level $level, int $ends_at, int $now ): int {
		$count  = max( 1, (int) $level->interval_count );
		$starts = (int) strtotime( '-' . $count . ' ' . ( $level->interval ? $level->interval : 'month' ), $ends_at );
		if ( $ends_at <= $now || $starts >= $ends_at ) {
			return 0;
		}
		return (int) round( (float) $level->price * 100 * min( 1, ( $ends_at - $now ) / ( $ends_at - $starts ) ) );
	}

	/**
	 * The reader's add-on levels worth listing: live ones, and ones that
	 * ended in the last 30 days so a reader can see where one went.
	 *
	 * @param int $user_id Reader.
	 * @return AddOn[]
	 */
	private static function shown_addons( int $user_id ): array {
		$since = time() - 30 * DAY_IN_SECONDS;
		return array_values(
			array_filter(
				array_reverse( AddOns::for_user( $user_id ) ),
				static fn( AddOn $a ): bool => $a->is_active() || Subscriber::STATUS_PAST_DUE === $a->status || ( $a->expires_at > $since )
			)
		);
	}

	/**
	 * One subscription box, the same for the plan, add-on levels and
	 * products: the name with a status badge, when it renews or ends, the
	 * price, then the buttons that need doing now and a Manage menu for the
	 * rest.
	 *
	 * @param array<string,mixed> $box attrs (escaped), class, title, title_class,
	 *                                  badge (label, tone), meta, meta_strong (the part
	 *                                  of meta to bold, usually a date), meta_class,
	 *                                  price, per, notes (HTML), buttons (HTML), menu (HTML).
	 * @return string HTML.
	 */
	public static function box( array $box ): string {
		$badge = (array) ( $box['badge'] ?? array() );
		$tone  = (string) ( $badge[1] ?? '' );
		$class = trim( (string) ( $box['class'] ?? '' ) . ( in_array( $tone, array( 'warn', 'bad' ), true ) ? ' ppaccess-subbox--' . $tone : '' ) );
		$html  = '<div class="ppaccess-subbox ' . esc_attr( $class ) . '" ' . ( $box['attrs'] ?? '' ) . '>';
		$html .= '<div class="ppaccess-subbox-main">';
		$html .= '<div class="ppaccess-subbox-head">';
		$html .= '<h3 class="ppaccess-subbox-title ' . esc_attr( (string) ( $box['title_class'] ?? '' ) ) . '">' . esc_html( (string) $box['title'] ) . '</h3>';
		if ( isset( $badge[0] ) && '' !== $badge[0] ) {
			$html .= '<span class="ppaccess-badge ppaccess-badge--' . esc_attr( (string) ( $badge[1] ?? 'ok' ) ) . '">' . esc_html( (string) $badge[0] ) . '</span>';
		}
		$html .= '</div>';
		if ( '' !== (string) ( $box['meta'] ?? '' ) ) {
			$meta   = esc_html( (string) $box['meta'] );
			$strong = esc_html( (string) ( $box['meta_strong'] ?? '' ) );
			if ( '' !== $strong && false !== strpos( $meta, $strong ) ) {
				// The date is what the reader looks for, so it stands out.
				$at   = (int) strpos( $meta, $strong );
				$meta = substr( $meta, 0, $at ) . '<strong>' . $strong . '</strong>' . substr( $meta, $at + strlen( $strong ) );
			}
			$html .= '<p class="ppaccess-subbox-meta ' . esc_attr( (string) ( $box['meta_class'] ?? '' ) ) . '">' . $meta . '</p>';
		}
		$html .= (string) ( $box['notes'] ?? '' ) . '</div>';
		if ( '' !== (string) ( $box['price'] ?? '' ) ) {
			$html .= '<div class="ppaccess-subbox-price">' . esc_html( (string) $box['price'] ) . ( '' !== (string) ( $box['per'] ?? '' ) ? '<small>' . esc_html( (string) $box['per'] ) . '</small>' : '' ) . '</div>';
		}
		$html .= '<div class="ppaccess-subbox-actions">' . (string) ( $box['buttons'] ?? '' ) . self::menu( (string) ( $box['menu'] ?? '' ) ) . '</div>';
		return $html . '</div>';
	}

	/**
	 * The Manage button and the menu it opens.
	 *
	 * @param string $items Buttons and links, escaped.
	 * @return string HTML, or '' with nothing in it.
	 */
	public static function menu( string $items ): string {
		if ( '' === trim( $items ) ) {
			return '';
		}
		return '<div class="ppaccess-menu" data-ppaccess-menu><button type="button" class="ppaccess-pill" aria-expanded="false" aria-haspopup="true" data-ppaccess-menu-toggle>' . esc_html__( 'Manage', 'paywallproject' ) . '</button><div class="ppaccess-menu-list" hidden>' . $items . '</div></div>';
	}

	/**
	 * The card brand's mark for a payment method label such as
	 * "Visa •••• 4242": Visa, Mastercard, American Express or Discover in
	 * their colours, else a plain card outline.
	 *
	 * @param string $label Payment method label.
	 * @return string HTML.
	 */
	public static function brand_logo( string $label ): string {
		$brand = strtolower( trim( (string) strtok( $label, '•' ) ) );
		$marks = array(
			'visa'             => '<rect width="38" height="24" rx="4" fill="#1a1f71"/><text x="19" y="16" text-anchor="middle" font-family="Arial, Helvetica, sans-serif" font-size="10.5" font-weight="700" font-style="italic" fill="#fff" letter-spacing=".5">VISA</text>',
			'mastercard'       => '<rect x=".5" y=".5" width="37" height="23" rx="3.5" fill="#fff" stroke="#e3e3e3"/><circle cx="15" cy="12" r="7.5" fill="#eb001b"/><circle cx="23" cy="12" r="7.5" fill="#f79e1b"/><path d="M19 5.6a7.5 7.5 0 0 1 0 12.8 7.5 7.5 0 0 1 0-12.8z" fill="#ff5f00"/>',
			'american express' => '<rect width="38" height="24" rx="4" fill="#2e77bc"/><text x="19" y="15.5" text-anchor="middle" font-family="Arial, Helvetica, sans-serif" font-size="8.5" font-weight="700" fill="#fff" letter-spacing=".4">AMEX</text>',
			'discover'         => '<rect x=".5" y=".5" width="37" height="23" rx="3.5" fill="#fff" stroke="#e3e3e3"/><text x="4" y="14.4" font-family="Arial, Helvetica, sans-serif" font-size="5.6" font-weight="700" fill="#231f20">DISC</text><circle cx="19.6" cy="12.3" r="2.5" fill="#f58220"/><text x="22.4" y="14.4" font-family="Arial, Helvetica, sans-serif" font-size="5.6" font-weight="700" fill="#231f20">VER</text>',
		);
		if ( isset( $marks[ $brand ] ) ) {
			return '<span class="ppaccess-card-logo" aria-hidden="true"><svg viewBox="0 0 38 24" width="38" height="24">' . $marks[ $brand ] . '</svg></span>';
		}
		return '<span class="ppaccess-card-chip" aria-hidden="true"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 10h18"/></svg></span>';
	}

	/**
	 * "per month", "per year", "every 3 months".
	 *
	 * @param string $interval Unit key.
	 * @param int    $count    How many.
	 * @return string
	 */
	public static function per_label( string $interval, int $count = 1 ): string {
		if ( $count > 1 ) {
			/* translators: 1: number of units, 2: billing unit such as "months". */
			return sprintf( __( 'every %1$d %2$s', 'paywallproject' ), $count, IntervalLabels::unit( $interval, $count ) );
		}
		return match ( strtolower( $interval ) ) {
			'day'   => __( 'per day', 'paywallproject' ),
			'week'  => __( 'per week', 'paywallproject' ),
			'year'  => __( 'per year', 'paywallproject' ),
			default => __( 'per month', 'paywallproject' ),
		};
	}

	/**
	 * One add-on level the reader holds, as a subscription box.
	 *
	 * @param AddOn  $addon Add-on.
	 * @param string $date  Date format.
	 * @return string HTML.
	 */
	private function addon_level_row( AddOn $addon, string $date ): string {
		$level = $this->service->level( $addon->level_id );
		$on    = $addon->expires_at > 0 ? wp_date( $date, $addon->expires_at ) : '';
		$due   = Subscriber::STATUS_PAST_DUE === $addon->status;
		$badge = array( __( 'Active', 'paywallproject' ), 'ok' );
		if ( $due ) {
			$when  = __( 'Payment due', 'paywallproject' );
			$badge = array( __( 'Past due', 'paywallproject' ), 'bad' );
		} elseif ( ! $addon->is_active() ) {
			/* translators: %s: date the add-on ended. */
			$when  = '' !== $on ? sprintf( __( 'Ended %s', 'paywallproject' ), $on ) : __( 'Ended', 'paywallproject' );
			$badge = array( __( 'Ended', 'paywallproject' ), 'off' );
		} elseif ( ! $addon->is_recurring() ) {
			/* translators: %s: date the add-on expires. */
			$when = '' !== $on ? sprintf( __( 'Expires %s', 'paywallproject' ), $on ) : __( 'Does not expire', 'paywallproject' );
		} elseif ( Subscriber::STATUS_PENDING_CANCEL === $addon->status ) {
			/* translators: %s: date. */
			$when  = sprintf( __( 'Ends %s. You won’t be charged again.', 'paywallproject' ), $on );
			$badge = array( __( 'Ending', 'paywallproject' ), 'warn' );
		} else {
			/* translators: %s: date. */
			$when = sprintf( __( 'Renews %s', 'paywallproject' ), $on );
		}
		$buttons = '';
		$menu    = '';
		if ( $due && $addon->is_recurring() ) {
			$buttons .= '<button type="button" class="ppaccess-button" data-ppaccess-fix-card>' . esc_html__( 'Update card', 'paywallproject' ) . '</button>';
		}
		if ( $addon->can_cancel() ) {
			$menu .= '<button type="button" class="ppaccess-button ppaccess-button--secondary" data-ppaccess-account-action="cancel-addon" data-addon-id="' . esc_attr( (string) $addon->id ) . '">' . esc_html__( 'Cancel', 'paywallproject' ) . '</button>';
		} elseif ( $addon->is_active() && $addon->is_recurring() && Subscriber::STATUS_PENDING_CANCEL === $addon->status ) {
			$buttons .= '<button type="button" class="ppaccess-button ppaccess-button--secondary" data-ppaccess-account-action="resume-addon" data-addon-id="' . esc_attr( (string) $addon->id ) . '">' . esc_html__( 'Resume', 'paywallproject' ) . '</button>';
		}
		return self::box(
			array(
				'class'       => 'ppaccess-extras-row ppaccess-addon-row',
				'attrs'       => 'data-ppaccess-addon data-addon-id="' . esc_attr( (string) $addon->id ) . '" data-addon-level="' . esc_attr( (string) $addon->level_id ) . '" data-addon-status="' . esc_attr( $addon->status ) . '"',
				'title'       => $level ? $level->name : __( 'Add-on', 'paywallproject' ),
				'title_class' => 'ppaccess-extras-row-name',
				'badge'       => $badge,
				'meta'        => $when,
				'meta_strong' => $on,
				'meta_class'  => 'ppaccess-extras-row-meta ppaccess-addon-when' . ( $due ? ' is-due' : '' ),
				'price'       => $level && $addon->is_active() ? $this->money( (int) round( (float) $level->price * 100 ), (string) $level->currency ) : '',
				'per'         => $level && $level->recurring ? self::per_label( (string) $level->interval, max( 1, (int) $level->interval_count ) ) : '',
				'buttons'     => $buttons,
				'menu'        => $menu,
			)
		);
	}


	/**
	 * The confirm dialog every add-on's Cancel opens, levels and products alike.
	 *
	 * @return string HTML.
	 */
	private function cancel_modal(): string {
		ob_start();
		?>
		<div class="ppaccess-modal" data-ppaccess-modal="cancel-addon" hidden>
			<div class="ppaccess-modal__backdrop" data-ppaccess-modal-close></div>
			<div class="ppaccess-modal__dialog" role="dialog" aria-modal="true" aria-labelledby="ppaccess-cancel-addon-modal-title" aria-describedby="ppaccess-cancel-addon-modal-desc">
				<div class="ppaccess-modal__icon" aria-hidden="true">
					<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 9v4"/><path d="M10.24 3.957l-8.422 14.06a1.989 1.989 0 0 0 1.7 2.983h16.845a1.989 1.989 0 0 0 1.7 -2.983l-8.423 -14.06a1.989 1.989 0 0 0 -3.4 0z"/><path d="M12 16h.01"/></svg>
				</div>
				<h3 class="ppaccess-modal__title" id="ppaccess-cancel-addon-modal-title"><?php esc_html_e( 'Cancel add-on?', 'paywallproject' ); ?></h3>
				<p class="ppaccess-modal__body" id="ppaccess-cancel-addon-modal-desc"><?php esc_html_e( 'You keep it until the end of the period you paid for, then it won’t renew. Your plan and your other add-ons aren’t affected.', 'paywallproject' ); ?></p>
				<div class="ppaccess-modal__actions">
					<button type="button" class="ppaccess-button ppaccess-button--secondary" data-ppaccess-modal-close><?php esc_html_e( 'Keep add-on', 'paywallproject' ); ?></button>
					<button type="button" class="ppaccess-button ppaccess-button--danger" data-ppaccess-account-action="cancel-addon" data-ppaccess-confirmed="1"><?php esc_html_e( 'Yes, cancel', 'paywallproject' ); ?></button>
				</div>
			</div>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * "$3.00 / month", "$25.00".
	 *
	 * @param Extra $extra Extra.
	 * @return string
	 */
	public function price_label( Extra $extra ): string {
		$price = $this->money( $extra->amount_cents(), $extra->currency );
		if ( $extra->sale()->running() ) {
			/* translators: 1: sale price, 2: regular price. */
			return sprintf( __( '%1$s (was %2$s)', 'paywallproject' ), $this->money( $extra->charge_cents(), $extra->currency ), $price );
		}
		return match ( $extra->billing ) {
			/* translators: %s: price. */
			Extra::MONTH => sprintf( __( '%s / month', 'paywallproject' ), $price ),
			/* translators: %s: price. */
			Extra::YEAR  => sprintf( __( '%s / year', 'paywallproject' ), $price ),
			default      => $price,
		};
	}

	/**
	 * The price for a list of products: during a sale on a one-time
	 * product, the regular price crossed out before the sale price, with a
	 * Sale tag.
	 *
	 * @param Extra $extra Extra.
	 * @return string HTML.
	 */
	public function price_html( Extra $extra ): string {
		if ( ! $extra->sale()->running() ) {
			return esc_html( $this->price_label( $extra ) );
		}
		$was = $this->money( $extra->amount_cents(), $extra->currency );
		$now = $this->money( $extra->charge_cents(), $extra->currency );
		return '<span class="ppaccess-sale-tag">' . esc_html__( 'Sale', 'paywallproject' ) . '</span> '
			/* translators: %s: regular price. */
			. '<del aria-label="' . esc_attr( sprintf( __( 'Regular price %s', 'paywallproject' ), $was ) ) . '">' . esc_html( $was ) . '</del> '
			. '<ins>' . esc_html( $now ) . '</ins>';
	}

	/**
	 * The extra's main photo, or nothing when it has none.
	 *
	 * @param Extra  $extra Extra.
	 * @param string $css_class CSS class.
	 * @return string HTML.
	 */
	private function thumb( Extra $extra, string $css_class ): string {
		$id = (int) ( $extra->image_ids[0] ?? 0 );
		if ( $id <= 0 ) {
			return '';
		}
		$html = wp_get_attachment_image(
			$id,
			'thumbnail',
			false,
			array(
				'class' => $css_class,
				'alt'   => $extra->name,
			)
		);
		return is_string( $html ) ? $html : '';
	}

	/**
	 * Address inputs.
	 *
	 * @param array<string,string> $address Prefill.
	 * @return string HTML.
	 */
	public static function address_fields( array $address ): string {
		$fields = array(
			'name'        => __( 'Full name', 'paywallproject' ),
			'line1'       => __( 'Address', 'paywallproject' ),
			'line2'       => __( 'Apartment, suite (optional)', 'paywallproject' ),
			'city'        => __( 'City', 'paywallproject' ),
			'state'       => __( 'State / region', 'paywallproject' ),
			'postal_code' => __( 'Postal code', 'paywallproject' ),
			'country'     => __( 'Country code (e.g. US)', 'paywallproject' ),
		);
		$html   = '<div class="ppaccess-extras-address-grid">';
		foreach ( $fields as $key => $label ) {
			$id    = 'ppaccess-extra-ship-' . $key . '-' . wp_rand( 1000, 999999 );
			$html .= sprintf(
				'<label class="ppaccess-extras-field ppaccess-extras-field--%1$s" for="%2$s"><span>%3$s</span><input id="%2$s" type="text" name="ppaccess_ship_%1$s" value="%4$s" autocomplete="%5$s"></label>',
				esc_attr( $key ),
				esc_attr( $id ),
				esc_html( $label ),
				esc_attr( (string) ( $address[ $key ] ?? '' ) ),
				esc_attr( self::autocomplete( $key ) )
			);
		}
		return $html . '</div>';
	}

	/**
	 * Browser autocomplete hint for an address field.
	 *
	 * @param string $key Field.
	 * @return string
	 */
	private static function autocomplete( string $key ): string {
		return array(
			'name'        => 'shipping name',
			'line1'       => 'shipping address-line1',
			'line2'       => 'shipping address-line2',
			'city'        => 'shipping address-level2',
			'state'       => 'shipping address-level1',
			'postal_code' => 'shipping postal-code',
			'country'     => 'shipping country',
		)[ $key ] ?? 'on';
	}

	/**
	 * The reader's saved shipping address.
	 *
	 * @param int $user_id Reader.
	 * @return array<string,string>
	 */
	public static function saved_address( int $user_id ): array {
		if ( $user_id <= 0 ) {
			return array();
		}
		$saved = get_user_meta( $user_id, '_ppaccess_shipping_address', true );
		if ( ! is_array( $saved ) ) {
			return array();
		}
		$user = get_userdata( $user_id );
		return array(
			'name'        => (string) ( $saved['name'] ?? ( $user ? $user->display_name : '' ) ),
			'line1'       => (string) ( $saved['line1'] ?? $saved['address_line1'] ?? '' ),
			'line2'       => (string) ( $saved['line2'] ?? $saved['address_line2'] ?? '' ),
			'city'        => (string) ( $saved['city'] ?? '' ),
			'state'       => (string) ( $saved['state'] ?? '' ),
			'postal_code' => (string) ( $saved['postal_code'] ?? '' ),
			'country'     => (string) ( $saved['country'] ?? '' ),
		);
	}

	/**
	 * Format cents.
	 *
	 * @param int    $cents    Amount.
	 * @param string $currency Currency.
	 * @return string
	 */
	private function money( int $cents, string $currency ): string {
		return ( new CurrencyFormatter( $this->settings ) )->format( $cents / 100, $currency );
	}
}
