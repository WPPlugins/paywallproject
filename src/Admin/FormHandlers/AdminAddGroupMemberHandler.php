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
 * Adds a member to a group account from the admin.
 */
final class AdminAddGroupMemberHandler extends FormHandler {

	/**
	 * Returns the action name for this handler.
	 *
	 * @return string
	 */
	public function action(): string {
		return 'ppaccess_admin_add_group_member';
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
		check_admin_referer( 'ppaccess_admin_add_group_member' );
		$group_id = absint( wp_unslash( $_POST['group_id'] ?? 0 ) );

		$email       = sanitize_email( (string) wp_unslash( $_POST['email'] ?? '' ) );
		$first_name  = sanitize_text_field( (string) wp_unslash( $_POST['first_name'] ?? '' ) );
		$last_name   = sanitize_text_field( (string) wp_unslash( $_POST['last_name'] ?? '' ) );
		$send_invite = ! empty( $_POST['send_invite'] );

		$group = GroupAccount::find( $group_id );
		if ( ! $group ) {
			$this->redirect_with_notice( 'ppaccess-groups', __( 'Group not found.', 'paywallproject' ), 'error' );
		}

		/** @var GroupService $service */
		$service = $this->container->get( GroupService::class );

		try {
			$service->add_member( $group, $group->owner_id, $email, $first_name, $last_name, $send_invite );
			$this->redirect_with_notice(
				'ppaccess-groups',
				__( 'Member added successfully.', 'paywallproject' ),
				'success',
				array( 'group_id' => $group_id )
			);
		} catch ( \Throwable $e ) {
			$this->redirect_with_notice( 'ppaccess-groups', $e->getMessage(), 'error', array( 'group_id' => $group_id ) );
		}
	}
}
