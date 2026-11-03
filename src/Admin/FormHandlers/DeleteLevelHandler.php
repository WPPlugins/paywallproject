<?php
/**
 * Delete level handler.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

use PaywallProjectAccess\Subscriptions\LevelService;
use PaywallProjectAccess\Support\ActorContext;
use PaywallProjectAccess\Support\Capabilities;
use PaywallProjectAccess\Support\OperationException;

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
			try {
				$this->container->get( LevelService::class )->delete( $id, force: true, actor: ActorContext::admin( get_current_user_id(), 'delete_level' ) );
			} catch ( OperationException $e ) {
				$this->redirect_with_notice( 'ppaccess-levels', $e->getMessage(), 'error' );
			}
		}
		$this->redirect_with_notice( 'ppaccess-levels', __( 'Level deleted.', 'paywallproject' ) );
	}
}
