<?php
/**
 * ResendGiftEmailHandler — handles ppaccess_resend_gift_email.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

use PaywallProjectAccess\Subscriptions\Gifts;
use PaywallProjectAccess\Support\Capabilities;

/**
 * Resend gift email handler.
 */
final class ResendGiftEmailHandler extends FormHandler {

	/**
	 * Returns the action name for this handler.
	 *
	 * @return string
	 */
	public function action(): string {
		return 'ppaccess_resend_gift_email';
	}

	/**
	 * Handles the form submission.
	 *
	 * @return void
	 */
	public function handle(): void {
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'paywallproject' ), 403 );
		}
		check_admin_referer( 'ppaccess_resend_gift_email' );
		$gift_id = isset( $_GET['gift_id'] ) ? absint( wp_unslash( $_GET['gift_id'] ) ) : 0;

		/** @var Gifts $gifts */
		$gifts   = $this->container->get( Gifts::class );
		$sent    = $gift_id > 0 ? $gifts->resend( $gift_id ) : false;
		$gift    = $gift_id > 0 ? $gifts->find( $gift_id ) : null;
		$error   = $gifts->last_error();
		$code    = is_array( $gift ) ? (string) ( $gift['redeem_token'] ?? '' ) : '';
		$message = $sent
			? __( 'Gift recipient email resent.', 'paywallproject' )
			: __( 'Could not resend the gift email.', 'paywallproject' );
		if ( ! $sent && '' !== $error ) {
			$message .= ' ' . sprintf(
				/* translators: %s: email provider error message. */
				__( 'Mail error: %s', 'paywallproject' ),
				$error
			);
		}
		if ( ! $sent && '' !== $code ) {
			$message .= ' ' . sprintf(
				/* translators: %s: gift redemption code. */
				__( 'Gift code: %s', 'paywallproject' ),
				$code
			);
		}
		$this->redirect_with_notice(
			'ppaccess-gifts',
			$message,
			$sent ? 'success' : 'error'
		);
	}
}
