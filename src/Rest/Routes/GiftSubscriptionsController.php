<?php
/**
 * Gift subscription REST routes.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Rest\Routes;

use PaywallProjectAccess\Rest\RestController;
use PaywallProjectAccess\Subscriptions\GiftCheckoutService;
use PaywallProjectAccess\Support\OperationException;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * REST controller for public gift subscription endpoints.
 *
 * @package PaywallProjectAccess\Rest\Routes
 */
final class GiftSubscriptionsController extends RestController {

	/**
	 * Register REST API routes for gift subscriptions.
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/public/gifts/coupon',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'coupon' ),
				'permission_callback' => array( $this, 'check_public_nonce' ),
			)
		);

		register_rest_route(
			$this->namespace,
			'/public/gifts/checkout-intent',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'create_intent' ),
				'permission_callback' => array( $this, 'check_public_nonce' ),
			)
		);

		register_rest_route(
			$this->namespace,
			'/public/gifts/finalize-payment',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'finalize_payment' ),
				'permission_callback' => array( $this, 'check_public_nonce' ),
			)
		);

		register_rest_route(
			$this->namespace,
			'/public/gifts/redeem',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'redeem' ),
				'permission_callback' => array( $this, 'check_public_nonce' ),
			)
		);
	}

	/**
	 * Handle POST /gifts/coupon — price a gift with a coupon code.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function coupon( WP_REST_Request $request ) {
		try {
			return new WP_REST_Response( $this->checkout()->price_gift( $this->request_payload( $request ) ) );
		} catch ( OperationException $e ) {
			return $this->operation_error( $e );
		}
	}

	/**
	 * Handle POST /gifts/checkout-intent — create a Stripe PaymentIntent for a gift.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_intent( WP_REST_Request $request ) {
		try {
			$payload           = $this->request_payload( $request );
			$payload['extras'] = ExtrasController::picks( $request->get_param( 'extras' ) );
			return new WP_REST_Response( $this->checkout()->create_gift_intent( $payload ) );
		} catch ( OperationException $e ) {
			return $this->operation_error( $e );
		}
	}

	/**
	 * Handle POST /gifts/finalize-payment — finalize a gift payment after Stripe confirmation.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function finalize_payment( WP_REST_Request $request ) {
		try {
			return new WP_REST_Response(
				$this->checkout()->finalize_gift_payment(
					sanitize_text_field( (string) $request->get_param( 'payment_intent_id' ) ),
					absint( $request->get_param( 'gift_id' ) ),
					sanitize_text_field( (string) $request->get_param( 'finalize_token' ) )
				)
			);
		} catch ( OperationException $e ) {
			return $this->operation_error( $e );
		}
	}

	/**
	 * Handle POST /gifts/redeem — redeem a gift subscription by token.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function redeem( WP_REST_Request $request ) {
		try {
			return new WP_REST_Response( $this->checkout()->redeem_gift( $this->request_payload( $request ) ) );
		} catch ( OperationException $e ) {
			return $this->operation_error( $e );
		}
	}

	/**
	 * Retrieve the GiftCheckoutService from the DI container.
	 *
	 * @return GiftCheckoutService
	 */
	private function checkout(): GiftCheckoutService {
		return $this->container->get( GiftCheckoutService::class );
	}

	/**
	 * Extract the JSON/form payload from a REST request as an array.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return array<string,mixed> Request parameters.
	 */
	private function request_payload( WP_REST_Request $request ): array {
		$params = $request->get_params();
		return is_array( $params ) ? $params : array();
	}

	/**
	 * Convert an OperationException to a WP_Error response.
	 *
	 * @param OperationException $e The exception to convert.
	 * @return WP_Error
	 */
	private function operation_error( OperationException $e ): WP_Error {
		return new WP_Error(
			$e->operation_code(),
			$e->getMessage(),
			array_merge( array( 'status' => $e->status() ), $e->data() )
		);
	}
}
