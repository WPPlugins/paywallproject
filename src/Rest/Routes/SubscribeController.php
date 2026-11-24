<?php
/**
 * Subscribe REST endpoint — registers (if needed) + starts Stripe Checkout.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Rest\Routes;

use PaywallProjectAccess\Rest\RestController;
use PaywallProjectAccess\Subscriptions\CheckoutAttempts;
use PaywallProjectAccess\Subscriptions\SubscriptionCheckoutService;
use PaywallProjectAccess\Support\OperationException;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Subscribe REST endpoint — registers (if needed) + starts Stripe Checkout.
 *
 * @package PaywallProjectAccess
 */
final class SubscribeController extends RestController {

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/public/subscribe',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'subscribe' ),
				// Guests may start a checkout (it acts only on the email/password in
				// the request body). When a user is logged in the request acts on
				// their account and may change their existing subscription, so it
				// must carry a valid wp_rest nonce — see check_guest_or_nonce().
				'permission_callback' => array( $this, 'check_guest_or_nonce' ),
				'args'                => array(
					'level'                => array(
						'required' => true,
						'type'     => 'string',
					),
					'email'                => array(
						'required' => false,
						'type'     => 'string',
					),
					'password'             => array(
						'required' => false,
						'type'     => 'string',
					),
					'coupon'               => array(
						'required' => false,
						'type'     => 'string',
					),
					'shipping_line1'       => array(
						'required' => false,
						'type'     => 'string',
					),
					'shipping_line2'       => array(
						'required' => false,
						'type'     => 'string',
					),
					'shipping_city'        => array(
						'required' => false,
						'type'     => 'string',
					),
					'shipping_state'       => array(
						'required' => false,
						'type'     => 'string',
					),
					'shipping_postal_code' => array(
						'required' => false,
						'type'     => 'string',
					),
					'shipping_country'     => array(
						'required' => false,
						'type'     => 'string',
					),
					'source_post_id'       => array(
						'required'          => false,
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
					),
				),
			)
		);
	}

	/**
	 * Subscribe.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response Response.
	 */
	public function subscribe( WP_REST_Request $request ) {
		$throttled = CheckoutAttempts::take();
		if ( null !== $throttled ) {
			return $throttled;
		}

		/** @var SubscriptionCheckoutService $checkout */
		$checkout = $this->container->get( SubscriptionCheckoutService::class );

		try {
			return new WP_REST_Response(
				$checkout->create_redirect_checkout(
					array(
						'level'                => $request->get_param( 'level' ),
						'email'                => $request->get_param( 'email' ),
						'password'             => $request->get_param( 'password' ),
						'coupon'               => $request->get_param( 'coupon' ),
						'custom_amount'        => $request->get_param( 'custom_amount' ),
						'shipping_line1'       => $request->get_param( 'shipping_line1' ),
						'shipping_line2'       => $request->get_param( 'shipping_line2' ),
						'shipping_city'        => $request->get_param( 'shipping_city' ),
						'shipping_state'       => $request->get_param( 'shipping_state' ),
						'shipping_postal_code' => $request->get_param( 'shipping_postal_code' ),
						'shipping_country'     => $request->get_param( 'shipping_country' ),
						'source_post_id'       => $this->source_post_id_from_request( $request ),
						'return_url'           => $request->get_param( 'redirect_to' ),
						'extras'               => ExtrasController::picks( $request->get_param( 'extras' ) ),
						'extras_ship_to'       => (array) ( $request->get_param( 'extras_ship_to' ) ?? array() ),
					)
				)
			);
		} catch ( OperationException $e ) {
			return $this->operation_error( $e );
		}
	}

	/**
	 * Get source post ID from request.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return int Post ID.
	 */
	private function source_post_id_from_request( WP_REST_Request $request ): int {
		return absint( $request->get_param( 'source_post_id' ) );
	}

	/**
	 * Convert operation exception to WP_Error.
	 *
	 * @param OperationException $e Exception.
	 * @return WP_Error Error.
	 */
	private function operation_error( OperationException $e ): WP_Error {
		return new WP_Error(
			$e->operation_code(),
			$e->getMessage(),
			array_merge( array( 'status' => $e->status() ), $e->data() )
		);
	}
}
