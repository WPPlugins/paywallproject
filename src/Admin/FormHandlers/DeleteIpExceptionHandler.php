<?php
/**
 * Delete IP exception handler.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

use PaywallProjectAccess\Restrictions\IpExceptionRepository;
use PaywallProjectAccess\Support\Capabilities;

/**
 * Delete IP exception handler.
 */
final class DeleteIpExceptionHandler extends FormHandler {

	/**
	 * Returns the action name for this handler.
	 *
	 * @return string
	 */
	public function action(): string {
		return 'ppaccess_delete_ip_exception';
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
		check_admin_referer( 'ppaccess_delete_ip_exception' );
		$id = isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0;
		if ( $id > 0 ) {
			$this->container->get( IpExceptionRepository::class )->delete( $id );
		}
		$this->redirect_with_notice( 'ppaccess-ip-protection', __( 'IP exception deleted.', 'paywallproject' ), 'success' );
	}
}
