<?php
/**
 * Gift-article REST routes.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Rest\Routes;

use PaywallProjectAccess\ArticleGifts\ArticleGiftService;
use PaywallProjectAccess\ArticleGifts\StaffShareService;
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

		register_rest_route(
			$this->namespace,
			'/staff/article-share',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'create_staff_share' ),
				'permission_callback' => array( $this, 'check_staff_share' ),
				'args'                => array(
					'post_id'     => array(
						'type'     => 'integer',
						'required' => true,
					),
					'expiry_days' => array(
						'type'    => 'integer',
						'default' => StaffShareService::DEFAULT_EXPIRY_DAYS,
						'enum'    => StaffShareService::EXPIRY_CHOICES,
					),
					'max_opens'   => array(
						'type'    => 'integer',
						'default' => 0,
						'minimum' => 0,
						'maximum' => StaffShareService::MAX_OPENS_LIMIT,
					),
				),
			)
		);
	}

	/**
	 * Permission check for staff share links: the setting is on, and a
	 * logged-in user with a valid REST nonce holds the staff share capability.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return bool|WP_Error
	 */
	public function check_staff_share( WP_REST_Request $request ): bool|WP_Error {
		if ( ! self::has_valid_rest_nonce( $request ) || ! is_user_logged_in() ) {
			return new WP_Error( 'ppaccess_invalid_nonce', __( 'Invalid security token.', 'paywallproject' ), array( 'status' => 403 ) );
		}
		if ( ! StaffShareService::enabled() ) {
			return new WP_Error( 'ppaccess_staff_share_disabled', StaffShareService::disabled_message(), array( 'status' => 403 ) );
		}
		if ( ! StaffShareService::current_user_can_share() ) {
			return new WP_Error( 'ppaccess_staff_share_forbidden', __( 'You are not allowed to create free share links.', 'paywallproject' ), array( 'status' => 403 ) );
		}
		return true;
	}

	/**
	 * Handle POST /staff/article-share — create a free staff share link.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_staff_share( WP_REST_Request $request ) {
		try {
			/** @var StaffShareService $service */
			$service = $this->container->get( StaffShareService::class );
			return new WP_REST_Response(
				$service->create(
					get_current_user_id(),
					absint( $request->get_param( 'post_id' ) ),
					(int) $request->get_param( 'expiry_days' ),
					(int) $request->get_param( 'max_opens' )
				)
			);
		} catch ( OperationException $e ) {
			return $this->operation_error( $e );
		}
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
