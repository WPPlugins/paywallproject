<?php
/**
 * AJAX: protect or unprotect existing PDFs, one batch per request.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

use PaywallProjectAccess\Container;
use PaywallProjectAccess\EEdition\Migrator;
use PaywallProjectAccess\Support\Capabilities;

/**
 * Runs the settings tab's "Protect existing PDFs" and "Unprotect" buttons.
 */
final class EEditionBatchHandler {

	public const ACTION = 'ppaccess_e_edition_batch';

	private const BATCH = 10;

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
	 * Handle one batch.
	 */
	public function handle(): void {
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'paywallproject' ) ), 403 );
		}
		check_ajax_referer( self::ACTION );

		$op    = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( (string) $_POST['op'] ) ) : '';
		$scope = isset( $_POST['scope'] ) ? sanitize_key( wp_unslash( (string) $_POST['scope'] ) ) : 'dflip';
		$after = isset( $_POST['after'] ) ? absint( wp_unslash( (string) $_POST['after'] ) ) : 0;
		if ( ! in_array( $op, array( Migrator::OP_PROTECT, Migrator::OP_UNPROTECT ), true ) ) {
			wp_send_json_error( array( 'message' => __( 'Unknown operation.', 'paywallproject' ) ), 400 );
		}

		/** @var Migrator $migrator */
		$migrator = $this->container->get( Migrator::class );
		wp_send_json_success( $migrator->batch( $op, 'all' === $scope ? 'all' : 'dflip', $after, self::BATCH ) );
	}
}
