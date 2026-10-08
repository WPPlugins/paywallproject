<?php
/**
 * Starts connecting a publisher's Stripe account to the platform.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

use PaywallProjectAccess\Gateways\Stripe\ConnectReturn;
use PaywallProjectAccess\Gateways\Stripe\ConnectService;
use PaywallProjectAccess\Gateways\Stripe\StripeGateway;
use PaywallProjectAccess\Support\Settings;
use PaywallProjectAccess\Support\Capabilities;

/**
 * Sends the publisher to the connect service to authorise their Stripe account.
 *
 * They come back to the Stripe settings tab, where ConnectReturn finishes the
 * job.
 */
final class StripeConnectHandler extends FormHandler {

	/**
	 * Returns the action name for this handler.
	 *
	 * @return string
	 */
	public function action(): string {
		return 'ppaccess_stripe_connect';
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
		check_admin_referer( 'ppaccess_stripe_connect' );

		// Live unless the publisher explicitly chose a test account.
		$mode = isset( $_POST['mode'] ) && 'test' === sanitize_key( wp_unslash( (string) $_POST['mode'] ) ) ? 'test' : 'live';

		$gateway = new StripeGateway( $this->container->get( Settings::class ) );
		$service = new ConnectService( $gateway );
		$url     = $service->start_url( ConnectReturn::settings_tab(), $mode );

		if ( '' === $url ) {
			$this->redirect_with_notice(
				'ppaccess-settings',
				__( 'Could not reach the PaywallProject connect service. Please try again in a moment.', 'paywallproject' ),
				'error',
				array( 'tab' => 'stripe' )
			);
			return;
		}

		// Deliberately not wp_safe_redirect: the destination is the connect
		// service, which is by definition off this host.
		wp_redirect( esc_url_raw( $url ) ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- External by design.
		exit;
	}
}
