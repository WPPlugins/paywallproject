<?php
/**
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

use PaywallProjectAccess\Groups\GroupService;
use PaywallProjectAccess\Support\ActorContext;
use PaywallProjectAccess\Support\Capabilities;
use PaywallProjectAccess\Support\OperationException;

/**
 * Changes a group account's seat count from the admin.
 */
final class UpdateGroupSeatsHandler extends FormHandler {

	/**
	 * Returns the action name for this handler.
	 *
	 * @return string
	 */
	public function action(): string {
		return 'ppaccess_update_group_seats';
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
		check_admin_referer( 'ppaccess_update_group_seats' );
		$group_id = absint( wp_unslash( $_POST['group_id'] ?? 0 ) );
		$seats    = max( 1, absint( wp_unslash( $_POST['seats'] ?? 1 ) ) );

		try {
			$this->container->get( GroupService::class )->update_seats( $group_id, $seats, ActorContext::admin( get_current_user_id(), 'update_group_seats' ) );
		} catch ( OperationException $e ) {
			$this->redirect_with_notice( 'ppaccess-groups', $e->getMessage(), 'error', 'ppaccess_group_not_found' === $e->operation_code() ? array() : array( 'group_id' => $group_id ) );
		}

		$this->redirect_with_notice(
			'ppaccess-groups',
			__( 'Seat count updated.', 'paywallproject' ),
			'success',
			array( 'group_id' => $group_id )
		);
	}
}
