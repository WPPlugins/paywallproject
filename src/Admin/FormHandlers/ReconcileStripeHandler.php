<?php
/**
 * Reconcile Stripe subscription periods against local expiry — streams CSV.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- CSV export uses PHP streams for response output.

use PaywallProjectAccess\Subscriptions\ReconcileService;
use PaywallProjectAccess\Support\ActorContext;
use PaywallProjectAccess\Support\OperationException;
use PaywallProjectAccess\Support\Settings;
use PaywallProjectAccess\Support\Capabilities;

/**
 * Stream ReconcileService's site-wide report as CSV.
 *
 * Read-only unless the form asks for the repair.
 */
final class ReconcileStripeHandler extends FormHandler {

	/**
	 * Returns the action name for this handler.
	 *
	 * @return string
	 */
	public function action(): string {
		return 'ppaccess_reconcile_stripe';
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
		check_admin_referer( 'ppaccess_reconcile_stripe' );

		// Hiding the card is presentation; this is the check that counts. The
		// action is reachable by anyone who can post to admin-post.php with a
		// valid nonce, and the repair below writes expiry dates, so the switch
		// has to be enforced here rather than only in the markup.
		/** @var Settings $settings */
		$settings = $this->container->get( Settings::class );
		if ( ! $settings->get( 'stripe_reconcile_enabled' ) ) {
			$this->redirect_with_notice(
				'ppaccess-tools',
				__( 'Stripe reconciliation is disabled. Enable it under Settings → Advanced.', 'paywallproject' ),
				'error'
			);
		}

		$repair = ! empty( $_POST['repair'] );

		/** @var ReconcileService $reconcile */
		$reconcile = $this->container->get( ReconcileService::class );
		try {
			$rows = $reconcile->reconcile_site( $repair, ActorContext::admin( get_current_user_id(), 'reconcile_stripe' ) );
		} catch ( OperationException $e ) {
			$this->redirect_with_notice( 'ppaccess-tools', $e->getMessage(), 'error' );
		}

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=ppaccess-stripe-' . ( $repair ? 'repair' : 'reconcile' ) . '-' . gmdate( 'Y-m-d' ) . '.csv' );

		$out = fopen( 'php://output', 'w' );
		fputcsv(
			$out,
			array(
				'result',
				'email',
				'user_id',
				'stripe_customer',
				'stripe_subscription',
				'stripe_status',
				'current_period_end',
				'local_expires',
				'local_status',
				'days_behind',
				'repaired',
			)
		);
		// A clean run writes only the header row. That is the answer, not a failure.
		foreach ( $rows as $row ) {
			fputcsv( $out, array_values( $row ) );
		}
		fclose( $out );
		exit;
	}
}
