<?php
/**
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

use PaywallProjectAccess\Domain\GroupAccount;
use PaywallProjectAccess\Groups\GroupService;
use PaywallProjectAccess\Support\Capabilities;

/**
 * Resends a pending group invite from the admin.
 */
final class AdminResendGroupInviteHandler extends FormHandler {

	/**
	 * Returns the action name for this handler.
	 *
	 * @return string
	 */
	public function action(): string {
		return 'ppaccess_admin_resend_group_invite';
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
		check_admin_referer( 'ppaccess_admin_resend_invite' );
		$user_id  = absint( wp_unslash( $_POST['user_id'] ?? 0 ) );
		$group_id = absint( wp_unslash( $_POST['group_id'] ?? 0 ) );

		$group = GroupAccount::find( $group_id );
		if ( ! $group ) {
			$this->redirect_with_notice( 'ppaccess-groups', __( 'Group not found.', 'paywallproject' ), 'error' );
		}

		/** @var GroupService $service */
		$service = $this->container->get( GroupService::class );

		try {
			if ( ! $service->resend_invitation( $group, $user_id ) ) {
				$this->redirect_with_notice( 'ppaccess-groups', __( 'The invitation was not sent. This person may have already joined, or the email could not be sent.', 'paywallproject' ), 'error', array( 'group_id' => $group_id ) );
			}
			$this->redirect_with_notice(
				'ppaccess-groups',
				__( 'Invitation resent.', 'paywallproject' ),
				'success',
				array( 'group_id' => $group_id )
			);
		} catch ( \Throwable $e ) {
			$this->redirect_with_notice( 'ppaccess-groups', $e->getMessage(), 'error', array( 'group_id' => $group_id ) );
		}
	}
}
