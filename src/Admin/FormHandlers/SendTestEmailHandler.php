<?php
/**
 * Send test email handler.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

use PaywallProjectAccess\Emails\EmailService;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Support\Capabilities;

/**
 * Send test email handler.
 */
final class SendTestEmailHandler extends FormHandler {

	/**
	 * Returns the action name for this handler.
	 *
	 * @return string
	 */
	public function action(): string {
		return 'ppaccess_send_test_email';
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
		check_admin_referer( 'ppaccess_send_test_email' );
		$key      = isset( $_POST['template'] ) ? sanitize_key( wp_unslash( (string) $_POST['template'] ) ) : '';
		$to       = isset( $_POST['to'] ) ? sanitize_email( wp_unslash( (string) $_POST['to'] ) ) : '';
		$level_id = isset( $_POST['level_id'] ) ? absint( wp_unslash( $_POST['level_id'] ) ) : 0;
		if ( ! is_email( $to ) || ! array_key_exists( $key, EmailService::TEMPLATES ) ) {
			$this->redirect_with_notice( 'ppaccess-emails', __( 'A valid email and template are required.', 'paywallproject' ), 'error' );
		}
		/** @var EmailService $emails */
		$emails = $this->container->get( EmailService::class );

		$level_name = __( 'Test Plan', 'paywallproject' );
		if ( $level_id > 0 ) {
			$level = $this->container->get( LevelRepository::class )->find( $level_id );
			if ( $level ) {
				$level_name = $level->name;
			}
		}

		$sent = $emails->send(
			$key,
			$to,
			array(
				'user_email'     => $to,
				'level_name'     => $level_name,
				'expires_date'   => wp_date( 'Y-m-d', time() + 30 * DAY_IN_SECONDS ),
				'days_remaining' => '14',
				'sender_name'    => 'Test Sender',
				'redeem_link'    => home_url( '/' ),
				'invite_link'    => home_url( '/' ),
				'group_name'     => 'Test Group',
				'confirm_link'   => home_url( '/' ),
			),
			null,
			$level_id > 0 ? $level_id : null
		);
		$this->redirect_with_notice(
			'ppaccess-emails',
			$sent ? __( 'Test email sent.', 'paywallproject' ) : __( 'Failed to send test email.', 'paywallproject' ),
			$sent ? 'success' : 'error',
			$level_id > 0 ? array(
				'template' => $key,
				'level_id' => $level_id,
			) : array( 'template' => $key )
		);
	}
}
