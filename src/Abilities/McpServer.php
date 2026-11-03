<?php
/**
 * The `paywallproject` MCP server.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Abilities;

use PaywallProjectAccess\Support\Capabilities;
use WP\MCP\Core\McpAdapter;
use WP\MCP\Infrastructure\ErrorHandling\ErrorLogMcpErrorHandler;
use WP\MCP\Infrastructure\Observability\NullMcpObservabilityHandler;
use WP\MCP\Transport\HttpTransport;

/**
 * Creates the server at `/wp-json/paywallproject/mcp` with this plugin's own
 * abilities as tools.
 *
 * @package PaywallProjectAccess
 */
final class McpServer {

	public const ID              = 'paywallproject';
	public const ROUTE_NAMESPACE = 'paywallproject';
	public const ROUTE           = 'mcp';

	/**
	 * Register the server with the Adapter.
	 *
	 * @param object   $adapter       The Adapter instance passed by `mcp_adapter_init`.
	 * @param string[] $ability_names Registered names of the abilities to serve as tools.
	 */
	public static function create( object $adapter, array $ability_names ): void {
		if ( ! $adapter instanceof McpAdapter ) {
			return;
		}
		$adapter->create_server(
			self::ID,
			self::ROUTE_NAMESPACE,
			self::ROUTE,
			'PaywallProject',
			__( 'Support operations for PaywallProject subscribers, subscriptions, and billing.', 'paywallproject' ),
			defined( 'PPACCESS_VERSION' ) ? (string) PPACCESS_VERSION : '0',
			array( HttpTransport::class ),
			ErrorLogMcpErrorHandler::class,
			NullMcpObservabilityHandler::class,
			$ability_names,
			array(),
			array(),
			array( Capabilities::class, 'current_user_has_any' )
		);
	}
}
