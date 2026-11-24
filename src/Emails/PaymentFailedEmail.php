<?php
/**
 * Tells a reader when a renewal could not be charged.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Emails;

use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Support\CurrencyFormatter;
use PaywallProjectAccess\Support\Settings;

/**
 * Sends the "Payment failed" template when a renewal of the reader's plan,
 * an add-on level or a recurring product fails. Once per invoice: Stripe
 * retries a failed renewal several times and each retry fails again, so only
 * the first attempt emails. A failure at checkout or on a plan change is not
 * emailed; the reader is on the page and sees it there.
 *
 * @package PaywallProjectAccess
 */
final class PaymentFailedEmail {

	/**
	 * Constructor.
	 *
	 * @param EmailService    $emails   Email service.
	 * @param LevelRepository $levels   Levels.
	 * @param Settings        $settings Settings.
	 */
	public function __construct(
		private readonly EmailService $emails,
		private readonly LevelRepository $levels,
		private readonly Settings $settings
	) {}

	/**
	 * Hook in.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'ppaccess_payment_failed', array( $this, 'on_payment_failed' ), 20, 2 );
	}

	/**
	 * A failed invoice.
	 *
	 * @param mixed $user_id Reader.
	 * @param mixed $invoice Stripe invoice, plus ppaccess_addon_level_id or ppaccess_extra_name for add-ons.
	 * @return void
	 */
	public function on_payment_failed( $user_id, $invoice ): void {
		$user_id = (int) $user_id;
		$invoice = is_array( $invoice ) ? $invoice : array();
		if ( $user_id <= 0 || ! self::should_email( $invoice ) ) {
			return;
		}
		$user = get_user_by( 'id', $user_id );
		if ( ! $user || '' === (string) $user->user_email ) {
			return;
		}
		$level_id = (int) ( $invoice['ppaccess_addon_level_id'] ?? 0 );
		$name     = (string) ( $invoice['ppaccess_extra_name'] ?? '' );
		$is_addon = $level_id > 0 || '' !== $name;
		if ( '' === $name ) {
			$level_id = $level_id > 0 ? $level_id : (int) get_user_meta( $user_id, '_ppaccess_level_id', true );
			$level    = $level_id > 0 ? $this->levels->find( $level_id ) : null;
			$name     = $level ? (string) $level->name : '';
		}
		$next = (int) ( $invoice['next_payment_attempt'] ?? 0 );
		$this->emails->send(
			'payment_failed',
			(string) $user->user_email,
			array(
				'{item_name}'       => $name,
				'{amount}'          => isset( $invoice['amount_due'] ) ? ( new CurrencyFormatter( $this->settings ) )->format( (float) $invoice['amount_due'] / 100, strtoupper( (string) ( $invoice['currency'] ?? '' ) ) ) : '',
				'{retry_date}'      => $next > 0 ? wp_date( (string) get_option( 'date_format', 'F j, Y' ), $next ) : '',
				'{update_card_url}' => $this->account_url( $is_addon ),
			),
			$user_id,
			$is_addon ? null : ( $level_id > 0 ? $level_id : null )
		);
	}

	/**
	 * Only the first failed attempt at a renewal.
	 *
	 * @param array<string,mixed> $invoice Stripe invoice.
	 * @return bool
	 */
	public static function should_email( array $invoice ): bool {
		return 'subscription_cycle' === (string) ( $invoice['billing_reason'] ?? '' )
			&& (int) ( $invoice['attempt_count'] ?? 1 ) <= 1;
	}

	/**
	 * My Account, at the add-ons card for an add-on.
	 *
	 * @param bool $addon Whether the failure is an add-on's.
	 * @return string
	 */
	private function account_url( bool $addon ): string {
		$page = (int) $this->settings->get( 'page_for_account', 0 );
		$url  = $page > 0 ? (string) get_permalink( $page ) : home_url( '/' );
		return $addon ? $url . '#ppaccess-add-ons' : $url;
	}
}
