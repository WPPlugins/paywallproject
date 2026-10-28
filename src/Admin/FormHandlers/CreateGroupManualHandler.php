<?php
/**
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

use PaywallProjectAccess\Groups\GroupService;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Support\Capabilities;

/**
 * Creates a group account by hand from the admin.
 */
final class CreateGroupManualHandler extends FormHandler {

	/**
	 * Returns the action name for this handler.
	 *
	 * @return string
	 */
	public function action(): string {
		return 'ppaccess_create_group_manual';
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
		check_admin_referer( 'ppaccess_create_group_manual' );

		$owner_email  = sanitize_email( (string) wp_unslash( $_POST['owner_email'] ?? '' ) );
		$level_id     = isset( $_POST['level_id'] ) ? absint( wp_unslash( $_POST['level_id'] ) ) : 0;
		$group_name   = sanitize_text_field( (string) wp_unslash( $_POST['group_name'] ?? '' ) );
		$posted_seats = isset( $_POST['group_seats'] ) ? absint( wp_unslash( $_POST['group_seats'] ) ) : 5;
		$group_seats  = max( 1, $posted_seats );

		if ( ! is_email( $owner_email ) ) {
			$this->redirect_with_notice( 'ppaccess-groups', __( 'Invalid owner email.', 'paywallproject' ), 'error' );
		}

		$owner = get_user_by( 'email', $owner_email );
		if ( ! $owner ) {
			$this->redirect_with_notice( 'ppaccess-groups', __( 'No WordPress user found with that email address.', 'paywallproject' ), 'error' );
		}

		if ( $level_id ) {
			/** @var LevelRepository $levels */
			$levels = $this->container->get( LevelRepository::class );
			$level  = $levels->find( $level_id );
			if ( $level && $level->group_seats > 0 && 0 === $posted_seats ) {
				$group_seats = $level->group_seats;
			}
		}

		if ( '' === $group_name ) {
			$group_name = $owner->display_name ? $owner->display_name : $owner->user_email;
		}

		/** @var GroupService $service */
		$service = $this->container->get( GroupService::class );

		try {
			$group = $service->create_group( $owner->ID, $group_name, $level_id, $group_seats );
			$this->redirect_with_notice(
				'ppaccess-groups',
				__( 'Group created successfully.', 'paywallproject' ),
				'success',
				array( 'group_id' => $group->id )
			);
		} catch ( \Throwable $e ) {
			$this->redirect_with_notice( 'ppaccess-groups', $e->getMessage(), 'error' );
		}
	}
}
