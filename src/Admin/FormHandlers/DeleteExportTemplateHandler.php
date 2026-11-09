<?php
/**
 * Deletes a subscriber export template.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

use PaywallProjectAccess\Export\ExportTemplates;
use PaywallProjectAccess\Support\Capabilities;

/**
 * Deletes a subscriber export template; a built-in returns to its defaults.
 */
final class DeleteExportTemplateHandler extends FormHandler {

	/**
	 * Returns the admin-post action name.
	 *
	 * @return string
	 */
	public function action(): string {
		return 'ppaccess_delete_export_template';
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
		check_admin_referer( 'ppaccess_delete_export_template' );
		ExportTemplates::delete( isset( $_POST['id'] ) ? sanitize_key( wp_unslash( (string) $_POST['id'] ) ) : '' );
		$this->redirect_with_notice( 'ppaccess-tools', __( 'Export template deleted.', 'paywallproject' ) );
	}
}
