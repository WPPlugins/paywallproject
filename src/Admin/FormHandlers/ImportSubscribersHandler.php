<?php
/**
 * The retired one-step CSV import's form action.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

use PaywallProjectAccess\Admin\Pages\ImportWizardPanel;
use PaywallProjectAccess\Support\Capabilities;

/**
 * Sends a post from the old Tools form, such as a tab left open before the
 * update, to the import wizard with the PaywallProject CSV chosen. The file
 * is not read here: a CSV goes through the wizard's preview and confirmation
 * like every other source, so nothing is saved by this request.
 */
final class ImportSubscribersHandler extends FormHandler {

	/**
	 * The wizard's source for a file with PaywallProject's columns.
	 */
	public const SOURCE = 'paywallproject';

	/**
	 * Returns the action name for this handler.
	 *
	 * @return string
	 */
	public function action(): string {
		return 'ppaccess_import_subscribers';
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
		wp_safe_redirect( ImportWizardPanel::url( self::SOURCE ) );
		exit;
	}
}
