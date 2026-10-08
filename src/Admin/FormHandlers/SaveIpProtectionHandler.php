<?php
/**
 * Save IP protection handler — persists ip_blocker_* settings.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

use PaywallProjectAccess\Support\Sanitize;
use PaywallProjectAccess\Support\Settings;
use PaywallProjectAccess\Support\Capabilities;

/**
 * Save IP protection handler.
 */
final class SaveIpProtectionHandler extends FormHandler {

	/**
	 * Returns the action name for this handler.
	 *
	 * @return string
	 */
	public function action(): string {
		return 'ppaccess_save_ip_protection';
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
		check_admin_referer( 'ppaccess_save_ip_protection' );
		$post = wp_unslash( $_POST );

		/** @var Settings $settings */
		$settings = $this->container->get( Settings::class );
		$settings->update(
			array(
				'ip_blocker_enabled' => Sanitize::bool( $post['ip_blocker_enabled'] ?? 0 ),
			)
		);

		$this->redirect_with_notice( 'ppaccess-ip-protection', __( 'IP protection settings saved.', 'paywallproject' ) );
	}
}
