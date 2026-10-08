<?php
/**
 * Delete level handler.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

use PaywallProjectAccess\Emails\EmailService;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Support\Capabilities;

/**
 * Delete level handler.
 */
final class DeleteLevelHandler extends FormHandler {

	/**
	 * Returns the action name for this handler.
	 *
	 * @return string
	 */
	public function action(): string {
		return 'ppaccess_delete_level';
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
		check_admin_referer( 'ppaccess_delete_level' );
		$id = isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0;
		if ( $id > 0 ) {
			$this->container->get( LevelRepository::class )->delete( $id );
			$this->container->get( EmailService::class )->delete_level_overrides( $id );
			do_action( 'ppaccess_level_deleted', $id );
		}
		$this->redirect_with_notice( 'ppaccess-levels', __( 'Level deleted.', 'paywallproject' ) );
	}
}
