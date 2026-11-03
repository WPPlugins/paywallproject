<?php
/**
 * Authorization header check for the MCP setup test.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Rest\Routes;

use PaywallProjectAccess\Rest\RestController;
use PaywallProjectAccess\Support\Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Reports whether the caller's own Basic Authorization header reached PHP.
 *
 * The MCP route answers a wrong password and a header the web server
 * removed with the same 401, so the setup test asks here to tell them apart.
 * It returns one boolean about the caller's own request, never a value.
 *
 * @package PaywallProjectAccess\Rest\Routes
 */
final class McpAuthCheckController extends RestController {

	public const ROUTE = '/mcp/auth-check';

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			self::ROUTE,
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'check' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Whether WordPress received Basic credentials on this request.
	 *
	 * @return WP_REST_Response Response.
	 */
	public function check(): WP_REST_Response {
		return new WP_REST_Response( array( 'basic_auth' => '' !== Request::server( 'PHP_AUTH_USER' ) ), 200, array( 'Cache-Control' => 'no-store' ) );
	}
}
