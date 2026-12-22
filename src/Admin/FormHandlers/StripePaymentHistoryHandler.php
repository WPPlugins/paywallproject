<?php
/**
 * Start copying readers' past Stripe payments into Transactions.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

use PaywallProjectAccess\Gateways\Stripe\StripeGateway;
use PaywallProjectAccess\Gateways\Stripe\StripePaymentHistoryImport;
use PaywallProjectAccess\Support\Capabilities;

/**
 * Start the "Fetch past payments from Stripe" run. The work happens in
 * batches; the Tools page shows progress.
 */
final class StripePaymentHistoryHandler extends FormHandler {

	/**
	 * Returns the action name for this handler.
	 *
	 * @return string
	 */
	public function action(): string {
		return 'ppaccess_stripe_payment_history';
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
		check_admin_referer( 'ppaccess_stripe_payment_history' );

		/** @var StripeGateway $stripe */
		$stripe = $this->container->get( StripeGateway::class );
		if ( ! $stripe->is_configured() ) {
			$this->redirect_with_notice( 'ppaccess-tools', __( 'Connect Stripe first.', 'paywallproject' ), 'error' );
		}

		/** @var StripePaymentHistoryImport $import */
		$import  = $this->container->get( StripePaymentHistoryImport::class );
		$started = $import->start();

		$this->redirect_with_notice(
			'ppaccess-tools',
			$started
				? __( 'Fetching past payments from Stripe in the background. Progress is shown below.', 'paywallproject' )
				: __( 'Past payments are already being fetched from Stripe.', 'paywallproject' ),
			$started ? 'success' : 'warning'
		);
	}
}
