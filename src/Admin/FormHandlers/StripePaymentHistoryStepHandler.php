<?php
/**
 * Run the next batch of "Fetch past payments from Stripe" while the Tools page is open.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

use PaywallProjectAccess\Container;
use PaywallProjectAccess\Gateways\Stripe\StripePaymentHistoryImport;
use PaywallProjectAccess\Support\Capabilities;

/**
 * The Tools page calls this again and again while a run is going, so it
 * doesn't wait on WP-Cron. Batches never overlap (see the import's lock).
 */
final class StripePaymentHistoryStepHandler {

	public const ACTION = 'ppaccess_stripe_payment_history_step';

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

		/** @var StripePaymentHistoryImport $import */
		$import = $this->container->get( StripePaymentHistoryImport::class );
		$state  = $import->run_step();

		wp_send_json_success(
			array(
				'running'   => 'running' === ( $state['status'] ?? '' ),
				'processed' => (int) ( $state['processed'] ?? 0 ),
				'total'     => (int) ( $state['total'] ?? 0 ),
				'recorded'  => (int) ( $state['recorded'] ?? 0 ),
				'failed'    => (int) ( $state['failed'] ?? 0 ),
			)
		);
	}
}
