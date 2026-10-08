<?php
/**
 * Coupon validation REST endpoint.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Rest\Routes;

use PaywallProjectAccess\Rest\RestController;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Subscriptions\SubscriptionService;
use RuntimeException;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Coupon validation REST endpoint.
 *
 * @package PaywallProjectAccess
 */
final class CouponCheckController extends RestController {

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/public/check-coupon',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'check' ),
				'permission_callback' => array( $this, 'check_public_nonce' ),
			)
		);
	}

	/**
	 * Check coupon.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error Response.
	 */
	public function check( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$code     = strtoupper( sanitize_text_field( (string) $request->get_param( 'code' ) ) );
		$level_id = (int) $request->get_param( 'level_id' );
		if ( '' === $code ) {
			return new WP_Error( 'ppaccess_missing_coupon', __( 'Coupon code is required.', 'paywallproject' ), array( 'status' => 400 ) );
		}
		/** @var LevelRepository $levels */
		$levels = $this->container->get( LevelRepository::class );
		$level  = $level_id > 0 ? $levels->find( $level_id ) : null;
		if ( ! $level ) {
			return new WP_Error( 'ppaccess_invalid_level', __( 'Subscription level not found.', 'paywallproject' ), array( 'status' => 404 ) );
		}

		/** @var SubscriptionService $service */
		$service = $this->container->get( SubscriptionService::class );
		try {
			$coupon = $service->validate_coupon_for_level( $code, $level );
		} catch ( RuntimeException $e ) {
			$message = $e->getMessage();
			$status  = 'That coupon is not valid.' === $message ? 404 : 400;
			$error   = 'That coupon does not apply to the selected level.' === $message ? 'ppaccess_coupon_level' : 'ppaccess_invalid_coupon';
			return new WP_Error( $error, $message, array( 'status' => $status ) );
		}

		return new WP_REST_Response(
			array(
				'valid'    => true,
				'code'     => $coupon['code'],
				'type'     => $coupon['type'],
				'value'    => (float) $coupon['value'],
				'currency' => $coupon['currency'] ?? null,
			)
		);
	}
}
