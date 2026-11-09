<?php
/**
 * AJAX batches for the Stripe status reconciler.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

use PaywallProjectAccess\Container;
use PaywallProjectAccess\Subscriptions\StripeStatusReconciler;
use PaywallProjectAccess\Support\ActorContext;
use PaywallProjectAccess\Support\AuditUnavailableException;
use PaywallProjectAccess\Support\Capabilities;
use PaywallProjectAccess\Support\Settings;

/**
 * Scan, apply and undo in small batches, so no single request runs long on a
 * site with thousands of subscribers. The browser drives the loop.
 */
final class StripeStatusBatchHandler {

	public const NONCE = 'ppaccess_stripe_status';

	private const SCAN_BATCH  = 20;
	private const APPLY_BATCH = 20;

	/**
	 * Constructor.
	 *
	 * @param Container $container DI container.
	 */
	public function __construct( private readonly Container $container ) {}

	/**
	 * Register the AJAX actions.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'wp_ajax_ppaccess_stripe_status_scan', array( $this, 'scan' ) );
		add_action( 'wp_ajax_ppaccess_stripe_status_apply', array( $this, 'apply' ) );
		add_action( 'wp_ajax_ppaccess_stripe_status_undo', array( $this, 'undo' ) );
	}

	/**
	 * Scan one batch. Read-only.
	 *
	 * @return void
	 */
	public function scan(): void {
		$this->authorize();
		$after = isset( $_POST['after'] ) ? absint( wp_unslash( $_POST['after'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in authorize().
		wp_send_json_success( $this->reconciler()->scan_batch( $after, self::SCAN_BATCH ) );
	}

	/**
	 * Mark one batch of selected subscribers canceled.
	 *
	 * @return void
	 */
	public function apply(): void {
		$this->authorize();
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified in authorize().
		$run_id   = isset( $_POST['run_id'] ) ? sanitize_text_field( wp_unslash( $_POST['run_id'] ) ) : '';
		$user_ids = isset( $_POST['user_ids'] ) && is_array( $_POST['user_ids'] ) ? array_map( 'absint', wp_unslash( $_POST['user_ids'] ) ) : array();
		// phpcs:enable
		if ( '' === $run_id ) {
			$run_id = StripeStatusReconciler::new_run_id();
		}
		if ( ! StripeStatusReconciler::is_run_id( $run_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Unknown run.', 'paywallproject' ) ), 400 );
		}
		$user_ids = array_slice( array_values( array_filter( $user_ids ) ), 0, self::APPLY_BATCH );
		try {
			$results = $this->reconciler()->apply( $run_id, $user_ids, ActorContext::admin( get_current_user_id(), 'reconcile_stripe_status' ) );
		} catch ( AuditUnavailableException $e ) {
			wp_send_json_error( array( 'message' => __( 'Stopped: the change log is unavailable, so nothing more was changed.', 'paywallproject' ) ), 503 );
		}
		wp_send_json_success(
			array(
				'run_id'    => $run_id,
				'results'   => $results,
				// Left over when the batch ran out of time; the browser sends them again.
				'remaining' => array_slice( $user_ids, count( $results ) ),
			)
		);
	}

	/**
	 * Undo one batch of a run.
	 *
	 * @return void
	 */
	public function undo(): void {
		$this->authorize();
		$run_id = isset( $_POST['run_id'] ) ? sanitize_text_field( wp_unslash( $_POST['run_id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in authorize().
		if ( ! StripeStatusReconciler::is_run_id( $run_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Unknown run.', 'paywallproject' ) ), 400 );
		}
		try {
			$result = $this->reconciler()->undo( $run_id, self::APPLY_BATCH, ActorContext::admin( get_current_user_id(), 'reconcile_stripe_status_undo' ) );
		} catch ( AuditUnavailableException $e ) {
			wp_send_json_error( array( 'message' => __( 'Stopped: the change log is unavailable, so nothing more was changed.', 'paywallproject' ) ), 503 );
		}
		wp_send_json_success( $result );
	}

	/**
	 * Check capability, nonce and the Settings switch, or end the request.
	 *
	 * The Tools page hides this tool while Settings → Advanced → "Stripe
	 * reconciliation" is off, but these actions answer any admin with a
	 * nonce, and apply and undo write statuses, so the switch is enforced
	 * here as well.
	 *
	 * @return void
	 */
	private function authorize(): void {
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'paywallproject' ) ), 403 );
		}
		check_ajax_referer( self::NONCE );
		/** @var Settings $settings */
		$settings = $this->container->get( Settings::class );
		if ( ! $settings->get( 'stripe_reconcile_enabled' ) ) {
			wp_send_json_error( array( 'message' => __( 'Stripe reconciliation is disabled. Enable it under Settings → Advanced.', 'paywallproject' ) ), 403 );
		}
	}

	/**
	 * The reconciler.
	 *
	 * @return StripeStatusReconciler
	 */
	private function reconciler(): StripeStatusReconciler {
		return $this->container->get( StripeStatusReconciler::class );
	}
}
