<?php
/**
 * The retired Leaky Paywall importer's form action.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

use PaywallProjectAccess\Admin\Pages\ImportWizardPanel;
use PaywallProjectAccess\Migration\Sources\LeakyPaywallSource;
use PaywallProjectAccess\Support\Capabilities;

/**
 * Leaky Paywall is now a source in Tools → Import subscribers. A form or
 * bookmark that still posts to the old importer's action lands on the
 * wizard with Leaky Paywall chosen, and nothing is imported on the way.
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
	 * Send the admin to the wizard.
	 *
	 * @return void
	 */
	public function handle(): void {
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'paywallproject' ), 403 );
		}
		wp_safe_redirect( ImportWizardPanel::url( LeakyPaywallSource::ID ) );
		exit;
	}
}
