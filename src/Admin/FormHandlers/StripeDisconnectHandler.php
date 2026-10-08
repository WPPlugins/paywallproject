<?php
/**
 * Disconnects a publisher's Stripe account from the platform.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

use PaywallProjectAccess\Gateways\Stripe\ConnectService;
use PaywallProjectAccess\Gateways\Stripe\StripeGateway;
use PaywallProjectAccess\Support\Settings;
use PaywallProjectAccess\Support\Capabilities;

/**
 * Forgets the platform credentials for the current mode.
 *
 * The publisher's Stripe account, their customers and their live subscriptions
 * are untouched. The site simply goes back to charging with its own keys, which
 * means those keys need to still be in place before anyone disconnects.
 */
final class StripeDisconnectHandler extends FormHandler {

	/**
	 * Returns the action name for this handler.
	 *
	 * @return string
	 */
	public function action(): string {
		return 'ppaccess_stripe_disconnect';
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
		check_admin_referer( 'ppaccess_stripe_disconnect' );

		$gateway = new StripeGateway( $this->container->get( Settings::class ) );
		$error   = ( new ConnectService( $gateway ) )->disconnect();
		if ( '' !== $error ) {
			$this->redirect_with_notice(
				'ppaccess-settings',
				$error,
				'error',
				array( 'tab' => 'stripe' )
			);
			return;
		}

		$this->redirect_with_notice(
			'ppaccess-settings',
			__( 'Stripe account disconnected. This site now charges with its own keys.', 'paywallproject' ),
			'success',
			array( 'tab' => 'stripe' )
		);
	}
}
