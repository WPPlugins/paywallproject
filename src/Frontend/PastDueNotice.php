<?php
/**
 * A bar on every page for a reader whose payment failed.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Frontend;

use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Domain\ExtraOrder;
use PaywallProjectAccess\Extras\ExtraOrders;
use PaywallProjectAccess\Subscriptions\AddOns;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Support\Settings;

/**
 * A reader whose card was declined usually only finds out when an article
 * stops opening, or not at all for an add-on. This tells them at the top of
 * whatever page they are reading, with one button that opens the card form
 * in My Account. It stays at the top as they scroll, and shows on locked
 * articles too, beside the paywall's own failed-payment box. "Not now"
 * hides it for a day; it returns until the card is fixed.
 *
 * @package PaywallProjectAccess
 */
final class PastDueNotice {

	/**
	 * Constructor.
	 *
	 * @param Settings        $settings Site settings.
	 * @param LevelRepository $levels   Levels, for add-on names.
	 * @param ExtraOrders     $orders   Product orders.
	 */
	public function __construct(
		private readonly Settings $settings,
		private readonly LevelRepository $levels,
		private readonly ExtraOrders $orders
	) {}

	/**
	 * Hook in.
	 *
	 * @return void
	 */
	public function register(): void {
		// At the top of the page, above the theme's header. Themes without
		// wp_body_open get it from the footer, and the script moves it up.
		add_action( 'wp_body_open', array( $this, 'render' ), 1 );
		add_action( 'wp_footer', array( $this, 'render' ), 5 );
	}

	/**
	 * Whether the strip was already printed on this request.
	 *
	 * @var bool
	 */
	private bool $printed = false;

	/**
	 * Print the strip when the signed-in reader has a failed payment.
	 *
	 * @return void
	 */
	public function render(): void {
		if ( $this->printed ) {
			return;
		}
		$html = $this->html();
		if ( '' !== $html ) {
			$this->printed = true;
			echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in html().
		}
	}

	/**
	 * The strip, or '' when there is nothing to say or it is switched off.
	 *
	 * @return string HTML.
	 */
	public function html(): string {
		if ( ! (int) $this->settings->get( 'past_due_banner', 1 ) || ! is_user_logged_in() ) {
			return '';
		}
		$account = (int) $this->settings->get( 'page_for_account', 0 );
		// My Account says it already, with the button right there.
		if ( $account <= 0 || is_page( $account ) ) {
			return '';
		}
		$message = $this->message( get_current_user_id() );
		if ( '' === $message ) {
			return '';
		}
		$url = self::fix_card_url( $this->settings );
		return '<div class="ppaccess-pastdue" role="region" aria-label="' . esc_attr__( 'Payment problem', 'paywallproject' ) . '" data-ppaccess-pastdue>'
			. '<div class="ppaccess-pastdue-inner">'
			. '<span class="ppaccess-pastdue-icon" aria-hidden="true">!</span>'
			. '<p class="ppaccess-pastdue-text"><strong>' . esc_html__( 'Your payment didn’t go through.', 'paywallproject' ) . '</strong> ' . esc_html( $message ) . '</p>'
			. '<span class="ppaccess-pastdue-actions">'
			. '<a class="ppaccess-pastdue-button" href="' . esc_url( $url ) . '">' . esc_html__( 'Update card', 'paywallproject' ) . '</a>'
			. '<button type="button" class="ppaccess-pastdue-later" data-ppaccess-pastdue-later>' . esc_html__( 'Not now', 'paywallproject' ) . '</button>'
			. '</span></div></div>';
	}

	/**
	 * What failed: the plan first, since it stops reading, then an add-on.
	 *
	 * @param int $user_id Reader.
	 * @return string '' when nothing failed.
	 */
	public function message( int $user_id ): string {
		$subscriber = self::failed_plan( $user_id );
		if ( $subscriber ) {
			return $subscriber->expires_at() > 0
				/* translators: %s: date the renewal was due. */
				? sprintf( __( 'Your renewal on %s was declined, so reading is paused.', 'paywallproject' ), wp_date( (string) get_option( 'date_format' ), $subscriber->expires_at() ) )
				: __( 'Your last renewal was declined, so reading is paused.', 'paywallproject' );
		}
		foreach ( AddOns::for_user( $user_id ) as $addon ) {
			if ( Subscriber::STATUS_PAST_DUE === $addon->status ) {
				$level = $this->levels->find( $addon->level_id );
				return $this->addon_message( $level ? (string) $level->name : '' );
			}
		}
		foreach ( $this->orders->for_user( $user_id ) as $order ) {
			if ( $order->is_recurring() && ExtraOrder::PAST_DUE === $order->status ) {
				return $this->addon_message( '' );
			}
		}
		return '';
	}

	/**
	 * The reader's plan, when its last payment failed and they can fix it
	 * here (not a WooCommerce subscription). Null otherwise.
	 *
	 * @param int $user_id Reader.
	 * @return Subscriber|null
	 */
	public static function failed_plan( int $user_id ): ?Subscriber {
		$subscriber = $user_id > 0 ? Subscriber::for_user( $user_id ) : null;
		if ( $subscriber
			&& Subscriber::STATUS_PAST_DUE === $subscriber->status()
			&& '' !== $subscriber->subscription_id()
			&& 'woocommerce' !== strtolower( trim( $subscriber->gateway() ) )
		) {
			return $subscriber;
		}
		return null;
	}

	/**
	 * My Account, opening the card form as it loads.
	 *
	 * @param Settings $settings Site settings.
	 * @return string '' when there is no account page.
	 */
	public static function fix_card_url( Settings $settings ): string {
		$account = (int) $settings->get( 'page_for_account', 0 );
		return $account > 0 ? add_query_arg( 'ppaccess_fix_card', '1', (string) get_permalink( $account ) ) . '#subscriptions' : '';
	}

	/**
	 * "A payment for Print edition didn't go through."
	 *
	 * @param string $name Add-on name, or '' when unknown.
	 * @return string
	 */
	private function addon_message( string $name ): string {
		return '' !== $name
			/* translators: %s: add-on name. */
			? sprintf( __( 'Update your card to keep %s.', 'paywallproject' ), $name )
			: __( 'Update your card to keep your add-ons.', 'paywallproject' );
	}
}
