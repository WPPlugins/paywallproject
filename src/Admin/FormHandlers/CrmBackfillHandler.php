<?php
/**
 * Start syncing every existing subscriber to a donor CRM.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

use PaywallProjectAccess\Integrations\Crm\CrmServices;
use PaywallProjectAccess\Support\Capabilities;
use PaywallProjectAccess\Support\Settings;

/**
 * Start syncing every existing subscriber, and their past payments, to
 * Givebutter or Little Green Light.
 *
 * Only starts the run; the work happens in WP-Cron batches, and the Tools
 * page shows progress.
 */
final class CrmBackfillHandler extends FormHandler {

	/**
	 * Returns the action name for this handler.
	 *
	 * @return string
	 */
	public function action(): string {
		return 'ppaccess_crm_backfill';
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
		check_admin_referer( 'ppaccess_crm_backfill' );

		$crm = isset( $_POST['crm'] ) ? sanitize_key( wp_unslash( (string) $_POST['crm'] ) ) : '';
		if ( ! in_array( $crm, CrmServices::ids(), true ) ) {
			wp_die( esc_html__( 'Unknown integration.', 'paywallproject' ), 400 );
		}

		/** @var Settings $settings */
		$settings = $this->container->get( Settings::class );
		/** @var CrmServices $services */
		$services = $this->container->get( CrmServices::key( $crm ) );
		$name     = $services->sync->label();
		if ( 1 !== (int) $settings->get( $crm . '_enabled', 0 ) || ! $services->sync->configured() ) {
			/* translators: %s: service name. */
			$this->redirect_with_notice( 'ppaccess-tools', sprintf( __( 'Turn on %s and add your API key under Settings first.', 'paywallproject' ), $name ), 'error' );
		}

		$started = $services->backfill->start();
		$this->redirect_with_notice(
			'ppaccess-tools',
			$started
				/* translators: %s: service name. */
				? sprintf( __( 'Adding your existing subscribers to %s in the background. Progress is shown below.', 'paywallproject' ), $name )
				/* translators: %s: service name. */
				: sprintf( __( 'A sync to %s is already running.', 'paywallproject' ), $name ),
			$started ? 'success' : 'warning'
		);
	}
}
