<?php
/**
 * Start syncing every existing subscriber to Mailchimp.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

use PaywallProjectAccess\Integrations\Mailchimp\MailchimpBackfill;
use PaywallProjectAccess\Support\Capabilities;
use PaywallProjectAccess\Support\Settings;

/**
 * Start syncing every existing subscriber to Mailchimp.
 *
 * Only starts the run; the work happens in WP-Cron batches, and the
 * Tools page shows progress.
 */
final class MailchimpBackfillHandler extends FormHandler {

	/**
	 * Returns the action name for this handler.
	 *
	 * @return string
	 */
	public function action(): string {
		return 'ppaccess_mailchimp_backfill';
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
		check_admin_referer( 'ppaccess_mailchimp_backfill' );

		/** @var Settings $settings */
		$settings = $this->container->get( Settings::class );
		if ( 1 !== (int) $settings->get( 'mailchimp_enabled', 0 ) || '' === trim( (string) $settings->get( 'mailchimp_api_key', '' ) ) || '' === trim( (string) $settings->get( 'mailchimp_list_id', '' ) ) ) {
			$this->redirect_with_notice( 'ppaccess-tools', __( 'Turn on Mailchimp, add your API key and choose an audience under Settings → Mailchimp first.', 'paywallproject' ), 'error' );
		}

		/** @var MailchimpBackfill $backfill */
		$backfill = $this->container->get( MailchimpBackfill::class );
		$started  = $backfill->start();

		$this->redirect_with_notice(
			'ppaccess-tools',
			$started
				? __( 'Adding your existing subscribers to Mailchimp in the background. Progress is shown below.', 'paywallproject' )
				: __( 'A sync to Mailchimp is already running.', 'paywallproject' ),
			$started ? 'success' : 'warning'
		);
	}
}
