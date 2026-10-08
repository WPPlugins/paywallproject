<?php
/**
 * Gift-article REST routes.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Rest\Routes;

use PaywallProjectAccess\ArticleGifts\ArticleGiftService;
use PaywallProjectAccess\Rest\RestController;
use PaywallProjectAccess\Support\OperationException;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * REST controller for a subscriber's own gift-article links.
 *
 * @package PaywallProjectAccess\Rest\Routes
 */
final class ArticleGiftsController extends RestController {

	/**
	 * Register REST API routes for article gifts.
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/public/article-gifts',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'create' ),
				'permission_callback' => array( $this, 'check_logged_in_with_nonce' ),
			)
		);

		register_rest_route(
			$this->namespace,
			'/public/article-gifts/revoke',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'revoke' ),
				'permission_callback' => array( $this, 'check_logged_in_with_nonce' ),
			)
		);
	}

	/**
	 * Handle POST /article-gifts — mint a gift link for one article.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create( WP_REST_Request $request ) {
		try {
			return new WP_REST_Response(
				$this->gifts()->create_gift(
					get_current_user_id(),
					absint( $request->get_param( 'post_id' ) ),
					sanitize_email( (string) $request->get_param( 'recipient_email' ) )
				)
			);
		} catch ( OperationException $e ) {
			return $this->operation_error( $e );
		}
	}

	/**
	 * Handle POST /article-gifts/revoke — invalidate an unopened link.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function revoke( WP_REST_Request $request ) {
		try {
			return new WP_REST_Response(
				$this->gifts()->revoke(
					get_current_user_id(),
					absint( $request->get_param( 'gift_id' ) )
				)
			);
		} catch ( OperationException $e ) {
			return $this->operation_error( $e );
		}
	}

	/**
	 * Retrieve the ArticleGiftService from the DI container.
	 *
	 * @return ArticleGiftService
	 */
	private function gifts(): ArticleGiftService {
		return $this->container->get( ArticleGiftService::class );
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
