<?php
/**
 * Save webhook handler (alias to SaveSettingsHandler for tab=webhooks).
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

use PaywallProjectAccess\Support\Capabilities;

/**
 * Save webhook handler.
 */
final class SaveWebhookHandler extends FormHandler {

	/**
	 * Returns the action name for this handler.
	 *
	 * @return string
	 */
	public function action(): string {
		return 'ppaccess_save_webhook';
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
		check_admin_referer( 'ppaccess_save_webhook' );
		$this->redirect_with_notice( 'ppaccess-settings', __( 'Webhook saved.', 'paywallproject' ), 'success', array( 'tab' => 'webhooks' ) );
	}
}
