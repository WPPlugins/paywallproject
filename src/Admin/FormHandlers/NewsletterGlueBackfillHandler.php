<?php
/**
 * Start syncing every existing subscriber to Newsletter Glue.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

use PaywallProjectAccess\Integrations\NewsletterGlue\Backfill;
use PaywallProjectAccess\Support\Capabilities;
use PaywallProjectAccess\Support\Settings;

/**
 * Start syncing every existing subscriber to Newsletter Glue.
 *
 * Only starts the run; the work happens in WP-Cron batches, and the Tools
 * page shows progress.
 */
final class NewsletterGlueBackfillHandler extends FormHandler {

	/**
	 * Returns the action name for this handler.
	 *
	 * @return string
	 */
	public function action(): string {
		return 'ppaccess_newsletter_glue_backfill';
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
		check_admin_referer( 'ppaccess_newsletter_glue_backfill' );

		/** @var Settings $settings */
		$settings = $this->container->get( Settings::class );
		// Newsletter Glue ESP (Beta) needs no list: it keeps a profile for every reader.
		$profiles = function_exists( 'newsletterglue_esp_has_profiles' ) && \newsletterglue_esp_has_profiles();
		if ( 1 !== (int) $settings->get( 'newsletter_glue_enabled', 0 ) || ( ! $profiles && '' === (string) $settings->get( 'newsletter_glue_list_id', '' ) ) ) {
			$this->redirect_with_notice( 'ppaccess-tools', __( 'Turn on the Newsletter Glue sync and choose a list under Settings → Newsletter Glue first.', 'paywallproject' ), 'error' );
		}

		/** @var Backfill $backfill */
		$backfill = $this->container->get( Backfill::class );
		$started  = $backfill->start();

		$this->redirect_with_notice(
			'ppaccess-tools',
			$started
				? __( 'Syncing your subscribers to Newsletter Glue in the background. Progress is shown below.', 'paywallproject' )
				: __( 'A sync to Newsletter Glue is already running.', 'paywallproject' ),
			$started ? 'success' : 'warning'
		);
	}
}
