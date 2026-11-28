<?php
/**
 * Tell a reader their plan is set to end.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Emails;

use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Support\Settings;

/**
 * Sends the "Cancellation confirmation" email when a reader's plan is set to
 * end at the close of the period they paid for, from My Account, the
 * subscriber's admin page, a bulk action or Stripe. It says when access ends.
 *
 * The template is off until a publisher turns it on (see
 * {@see EmailService::turn_off_cancellation_once()}).
 *
 * @package PaywallProjectAccess
 */
final class CancellationEmail {

	/**
	 * Constructor.
	 *
	 * @param EmailService    $emails   Email service.
	 * @param LevelRepository $levels   Level repository.
	 * @param Settings        $settings Site settings.
	 */
	public function __construct(
		private readonly EmailService $emails,
		private readonly LevelRepository $levels,
		private readonly Settings $settings
	) {}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'ppaccess_subscriber_status_changed', array( $this, 'on_status_changed' ), 10, 4 );
	}

	/**
	 * Send when a live plan becomes "ending".
	 *
	 * @param int    $user_id    Subscriber user ID.
	 * @param string $new_status New status.
	 * @param string $old_status Previous status.
	 * @param string $source     Change source.
	 * @return void
	 */
	public function on_status_changed( int $user_id, string $new_status, string $old_status, string $source ): void {
		if ( Subscriber::STATUS_PENDING_CANCEL !== $new_status || $new_status === $old_status ) {
			return;
		}
		// WooCommerce sends its own emails for the subscriptions it owns. A
		// card update only re-reads a cancel that was already scheduled.
		if ( in_array( $source, array( 'woocommerce', 'card_update' ), true ) ) {
			return;
		}
		$user = $user_id > 0 ? get_user_by( 'id', $user_id ) : null;
		if ( ! $user || '' === (string) $user->user_email ) {
			return;
		}
		$level_id = (int) get_user_meta( $user_id, Subscriber::META_LEVEL_ID, true );
		$level    = $level_id > 0 ? $this->levels->find( $level_id ) : null;
		$expires  = (int) get_user_meta( $user_id, Subscriber::META_EXPIRES, true );
		$page     = (int) $this->settings->get( 'page_for_account', 0 );

		$this->emails->send(
			'cancellation',
			(string) $user->user_email,
			array(
				'level_name'   => $level ? $level->name : __( 'Subscription', 'paywallproject' ),
				'end_date'     => $expires > 0 ? wp_date( (string) get_option( 'date_format' ), $expires ) : __( 'the end of the period you paid for', 'paywallproject' ),
				'expires_date' => $expires > 0 ? wp_date( (string) get_option( 'date_format' ), $expires ) : '',
				'account_url'  => $page > 0 ? (string) get_permalink( $page ) : home_url( '/' ),
			),
			$user_id,
			$level_id > 0 ? $level_id : null
		);
	}
}
