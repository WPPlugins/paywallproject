<?php
/**
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

use PaywallProjectAccess\Domain\GroupAccount;
use PaywallProjectAccess\Groups\GroupRepository;
use PaywallProjectAccess\Support\Capabilities;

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

		$seats = max( 1, absint( wp_unslash( $_POST['seats'] ?? 1 ) ) );

		$group = GroupAccount::find( $group_id );
		if ( ! $group ) {
			$this->redirect_with_notice( 'ppaccess-groups', __( 'Group not found.', 'paywallproject' ), 'error' );
		}

		/** @var GroupRepository $repo */
		$repo = $this->container->get( GroupRepository::class );
		$repo->update_seats( $group_id, $seats );

		$this->redirect_with_notice(
			'ppaccess-groups',
			__( 'Seat count updated.', 'paywallproject' ),
			'success',
			array( 'group_id' => $group_id )
		);
	}
}
