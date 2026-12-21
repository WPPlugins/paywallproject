<?php
/**
 * Run the next batch of "Sync all subscribers" to Newsletter Glue while the Tools page is open.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

use PaywallProjectAccess\Container;
use PaywallProjectAccess\Integrations\NewsletterGlue\Backfill;
use PaywallProjectAccess\Support\Capabilities;

/**
 * Run the next batch of the Newsletter Glue sync.
 *
 * The Tools page calls this again and again while a sync is running, so the
 * sync moves at full speed with the page open instead of waiting on WP-Cron,
 * which only runs when someone visits the site. Closing the page is fine: the
 * scheduled batches carry on. Batches never overlap (see Backfill's lock).
 */
final class NewsletterGlueBackfillStepHandler {

	public const ACTION = 'ppaccess_newsletter_glue_backfill_step';

	/**
	 * Constructor.
	 *
	 * @param Container $container DI container.
	 */
	public function __construct( private readonly Container $container ) {}

	/**
	 * Register the wp_ajax action.
	 */
	public function register(): void {
		add_action( 'wp_ajax_' . self::ACTION, array( $this, 'handle' ) );
	}

	/**
	 * Run one batch and report progress.
	 */
	public function handle(): void {
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'paywallproject' ) ), 403 );
		}
		check_ajax_referer( self::ACTION );

		/** @var Backfill $backfill */
		$backfill = $this->container->get( Backfill::class );
		$state    = $backfill->run_step();

		wp_send_json_success(
			array(
				'running'   => 'running' === ( $state['status'] ?? '' ),
				'processed' => (int) ( $state['processed'] ?? 0 ),
				'total'     => (int) ( $state['total'] ?? 0 ),
				'added'     => (int) ( $state['added'] ?? 0 ),
				'updated'   => (int) ( $state['updated'] ?? 0 ),
				'skipped'   => (int) ( $state['skipped'] ?? 0 ),
				'failed'    => (int) ( $state['failed'] ?? 0 ),
			)
		);
	}
}
