<?php
/**
 * Save custom registration field handler.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

use PaywallProjectAccess\Support\Capabilities;
use PaywallProjectAccess\Support\SettingsService;

/**
 * Save custom field handler.
 */
final class SaveCustomFieldHandler extends FormHandler {

	/**
	 * Returns the action name for this handler.
	 *
	 * @return string
	 */
	public function action(): string {
		return 'ppaccess_save_custom_field';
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
		check_admin_referer( 'ppaccess_save_custom_field' );
		$this->container->get( SettingsService::class )->add_registration_field( wp_unslash( $_POST ) );
		$this->redirect_with_notice( 'ppaccess-settings', __( 'Field added.', 'paywallproject' ), 'success', array( 'tab' => 'registration-fields' ) );
	}
}
