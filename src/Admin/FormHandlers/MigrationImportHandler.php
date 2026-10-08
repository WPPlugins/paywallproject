<?php
/**
 * Migration import form handler.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

use PaywallProjectAccess\Migration\LeakyPaywallImporter;
use PaywallProjectAccess\Support\Settings;
use PaywallProjectAccess\Support\Capabilities;

/**
 * Migration import handler.
 */
final class MigrationImportHandler extends FormHandler {

	/**
	 * Returns the action name for this handler.
	 *
	 * @return string
	 */
	public function action(): string {
		return 'ppaccess_migration_import';
	}

	/**
	 * Handles the form submission.
	 *
	 * @return void
	 */
	public function handle(): void {
		// This handler is kept as a fallback for non-JS environments.
		// The primary migration path uses MigrationBatchHandler via AJAX.
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'paywallproject' ), 403 );
		}
		check_admin_referer( 'ppaccess_migration_import' );

		/** @var Settings $settings */
		$settings = $this->container->get( Settings::class );
		if ( ! $settings->get( 'leaky_paywall_migrator_enabled' ) ) {
			$this->redirect_with_notice( 'ppaccess-tools', __( 'The Leaky Paywall migrator is disabled. Enable it under Settings → Advanced.', 'paywallproject' ), 'error' );
		}

		$this->redirect_with_notice( 'ppaccess-tools', __( 'Please use the migration tool on the Tools page.', 'paywallproject' ) );
	}
}
