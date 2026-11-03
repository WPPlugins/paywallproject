<?php
/**
 * Create subscriber handler.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Subscriptions\SubscriberAdminService;
use PaywallProjectAccess\Support\ActorContext;
use PaywallProjectAccess\Support\Capabilities;
use PaywallProjectAccess\Support\OperationException;

/**
 * Create subscriber handler.
 */
final class CreateSubscriberHandler extends FormHandler {

	/**
	 * Returns the action name for this handler.
	 *
	 * @return string
	 */
	public function action(): string {
		return 'ppaccess_create_subscriber';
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
		check_admin_referer( 'ppaccess_create_subscriber' );

		$email          = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( (string) $_POST['email'] ) ) : '';
		$first_name     = isset( $_POST['first_name'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['first_name'] ) ) : '';
		$last_name      = isset( $_POST['last_name'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['last_name'] ) ) : '';
		$level_id       = isset( $_POST['level_id'] ) ? absint( wp_unslash( (string) $_POST['level_id'] ) ) : 0;
		$status         = isset( $_POST['status'] ) ? sanitize_key( wp_unslash( (string) $_POST['status'] ) ) : Subscriber::STATUS_ACTIVE;
		$expires        = isset( $_POST['expires'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['expires'] ) ) : '';
		$payment_method = isset( $_POST['payment_method'] ) ? sanitize_key( wp_unslash( (string) $_POST['payment_method'] ) ) : 'manual';

		try {
			$created = $this->container->get( SubscriberAdminService::class )->create(
				array(
					'email'              => $email,
					'first_name'         => $first_name,
					'last_name'          => $last_name,
					'level_id'           => $level_id,
					'status'             => $status,
					'expires'            => $expires,
					'payment_method'     => $payment_method,
					'send_welcome_email' => isset( $_POST['send_welcome_email'] ),
				),
				ActorContext::admin( get_current_user_id(), 'create_subscriber' )
			);
		} catch ( OperationException $e ) {
			$this->redirect_with_notice( 'ppaccess-subscribers', $e->getMessage(), 'error' );
		}

		$this->redirect_with_notice(
			'ppaccess-subscribers',
			$created['attached']
				? __( 'Existing WordPress user found — the subscription was added to their account.', 'paywallproject' )
				: __( 'Subscriber created successfully.', 'paywallproject' ),
			'success'
		);
	}
}
