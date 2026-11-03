<?php
/**
 * Checkout lead capture REST endpoint.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Rest\Routes;

use PaywallProjectAccess\Rest\RestController;
use PaywallProjectAccess\Subscriptions\CheckoutLeads;
use PaywallProjectAccess\Support\Request;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Keeps the email a signed-out reader typed at checkout, for abandoned
 * checkout reminders. The reply never changes, so it tells nobody whether
 * an address has an account, was kept, or hit a limit.
 *
 * @package PaywallProjectAccess
 */
final class CheckoutLeadController extends RestController {

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/public/checkout-lead',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'capture' ),
				'permission_callback' => array( $this, 'check_public_nonce' ),
			)
		);
	}

	/**
	 * Capture a lead.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function capture( WP_REST_Request $request ): WP_REST_Response {
		/** @var CheckoutLeads $leads */
		$leads = $this->container->get( CheckoutLeads::class );
		$leads->capture(
			(string) $request->get_param( 'email' ),
			(int) $request->get_param( 'level_id' ),
			(string) $request->get_param( 'return_url' ),
			true === filter_var( $request->get_param( 'consent' ), FILTER_VALIDATE_BOOLEAN ),
			Request::remote_ip(),
			Request::user_agent()
		);
		return new WP_REST_Response( array( 'ok' => true ), 200 );
	}
}
