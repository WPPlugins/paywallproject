<?php
/**
 * RevokeStaffShareHandler — handles ppaccess_revoke_staff_share.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

use PaywallProjectAccess\ArticleGifts\StaffShareService;
use PaywallProjectAccess\Support\Capabilities;

/**
 * Revokes a staff share link from the Gifts page.
 */
final class RevokeStaffShareHandler extends FormHandler {

	/**
	 * Returns the action name for this handler.
	 *
	 * @return string
	 */
	public function action(): string {
		return 'ppaccess_revoke_staff_share';
	}

	/**
	 * Handles the form submission.
	 *
	 * @return void
	 */
	public function handle(): void {
		if ( ! current_user_can( Capabilities::MANAGE_GIFTS ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'paywallproject' ), 403 );
		}
		check_admin_referer( 'ppaccess_revoke_staff_share' );
		$gift_id = isset( $_POST['gift_id'] ) ? absint( wp_unslash( $_POST['gift_id'] ) ) : 0;

		/** @var StaffShareService $service */
		$service = $this->container->get( StaffShareService::class );
		$revoked = $service->revoke( $gift_id, get_current_user_id() );

		$this->redirect_with_notice(
			'ppaccess-gifts',
			$revoked
				? __( 'Staff share link revoked. Readers who open it now see the paywall.', 'paywallproject' )
				: __( 'That link was already revoked or does not exist.', 'paywallproject' ),
			$revoked ? 'success' : 'error',
			array( 'view' => 'staff' )
		);
	}
}
