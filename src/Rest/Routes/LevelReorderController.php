<?php
/**
 * Level reorder REST endpoint.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Rest\Routes;

use PaywallProjectAccess\Rest\RestController;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Saves a new position order for subscription levels.
 *
 * @package PaywallProjectAccess\Rest\Routes
 */
final class LevelReorderController extends RestController {

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/admin/levels/reorder',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'reorder' ),
				'permission_callback' => static fn() => current_user_can( 'manage_options' ),
			)
		);
	}

	/**
	 * Save new level positions.
	 *
	 * @param WP_REST_Request $request Request containing `order` — an array of level IDs in desired order.
	 * @return WP_REST_Response Response.
	 */
	public function reorder( WP_REST_Request $request ): WP_REST_Response {
		$order = $request->get_param( 'order' );
		if ( ! is_array( $order ) ) {
			return new WP_REST_Response( array( 'success' => false ), 400 );
		}

		/** @var LevelRepository $repo */
		$repo = $this->container->get( LevelRepository::class );

		foreach ( $order as $position => $id ) {
			$repo->set_position( (int) $id, (int) $position );
		}

		return new WP_REST_Response( array( 'success' => true ) );
	}
}
