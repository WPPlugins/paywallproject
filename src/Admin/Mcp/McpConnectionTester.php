<?php
/**
 * The setup screen's "Test connection" check.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\Mcp;

use PaywallProjectAccess\Admin\Pages\McpSettingsPanel;
use PaywallProjectAccess\Rest\RestRouter;
use PaywallProjectAccess\Rest\Routes\McpAuthCheckController;
use PaywallProjectAccess\Support\Capabilities;

/**
 * Calls the site's own MCP endpoint the way a client would, with an
 * Application Password in a Basic Authorization header: `initialize`, then
 * `tools/list`. Each failure maps to a plain fix. Results never contain the
 * password or the header.
 *
 * Every request carries a reusable password, so each one verifies TLS, follows
 * no redirect, and goes only to this site's own host.
 *
 * @package PaywallProjectAccess
 */
final class McpConnectionTester {

	private const PROTOCOL_VERSION = '2025-11-25';

	private const FOREIGN_HOST = 'ppaccess_mcp_foreign_host';

	/**
	 * Sends an HTTP request; same contract as wp_remote_request().
	 *
	 * @var callable
	 */
	private $http;

	/**
	 * Constructor.
	 *
	 * @param string        $endpoint MCP endpoint URL.
	 * @param callable|null $http     Request sender. Defaults to wp_remote_request().
	 */
	public function __construct( private readonly string $endpoint, ?callable $http = null ) {
		$this->http = $http ?? 'wp_remote_request';
	}

	/**
	 * Run the check.
	 *
	 * @param string $login    WordPress login.
	 * @param string $password Application Password.
	 * @return array{ok:bool,code:string,message:string,tools:int}
	 */
	public function test( string $login, string $password ): array {
		$blocked = $this->preflight();
		if ( null !== $blocked ) {
			return $blocked;
		}

		$auth     = 'Basic ' . base64_encode( $login . ':' . $password ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic auth is base64 by definition.
		$response = $this->rpc(
			$auth,
			'',
			'initialize',
			array(
				'protocolVersion' => self::PROTOCOL_VERSION,
				'capabilities'    => new \stdClass(),
				'clientInfo'      => array(
					'name'    => 'paywallproject-setup-test',
					'version' => '1.0.0',
				),
			)
		);
		$failure  = $this->failure( $response, $auth );
		if ( null !== $failure ) {
			return $failure;
		}

		$session = (string) wp_remote_retrieve_header( $response, 'mcp-session-id' );
		try {
			$this->rpc( $auth, $session, 'notifications/initialized', null );
			$response = $this->rpc( $auth, $session, 'tools/list', new \stdClass() );
			$failure  = $this->failure( $response, $auth );
			if ( null !== $failure ) {
				return $failure;
			}
			$result = self::result( wp_remote_retrieve_body( $response ) );
		} finally {
			if ( '' !== $session ) {
				$this->send(
					$this->endpoint,
					array(
						'method'  => 'DELETE',
						'headers' => array(
							'Authorization'  => $auth,
							'Mcp-Session-Id' => $session,
						),
						'timeout' => 5,
					)
				);
			}
		}
		if ( ! isset( $result['tools'] ) || ! is_array( $result['tools'] ) ) {
			return self::outcome( false, 'response', __( 'The endpoint answered, but not with an MCP tool list. A caching or security layer may be rewriting REST responses. Exclude /wp-json/ from it and try again.', 'paywallproject' ) );
		}
		$count = count( $result['tools'] );
		return self::outcome(
			true,
			'connected',
			/* translators: %d: number of tools. */
			sprintf( _n( 'Connected: %d tool available.', 'Connected: %d tools available.', $count, 'paywallproject' ), $count ),
			$count
		);
	}

	/**
	 * Failures that need no request.
	 *
	 * @return array{ok:bool,code:string,message:string,tools:int}|null
	 */
	private function preflight(): ?array {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return self::outcome(
				false,
				'wp_version',
				/* translators: 1: minimum WordPress version, 2: current WordPress version. */
				sprintf( __( 'MCP needs WordPress %1$s or newer. This site runs %2$s. Update WordPress, then test again.', 'paywallproject' ), McpSettingsPanel::MINIMUM_WORDPRESS, get_bloginfo( 'version' ) )
			);
		}
		if ( ! McpAdapterInstaller::is_active() ) {
			return self::outcome( false, 'adapter', __( 'The MCP Adapter plugin is not active. Use Install MCP Adapter in step 1, or activate it on the Plugins screen.', 'paywallproject' ) );
		}
		if ( ! wp_is_application_passwords_available() || ! wp_is_application_passwords_available_for_user( wp_get_current_user() ) ) {
			return self::outcome( false, 'app_passwords', __( 'Application Passwords are turned off. They need HTTPS, and a host setting or security plugin can disable them. Turn them back on, then connect again.', 'paywallproject' ) );
		}
		if ( ! Capabilities::current_user_has_any() ) {
			return self::outcome( false, 'capability', __( 'Your account has no PaywallProject permissions, so the server refuses it. Use an administrator account, or give this user the PaywallProject Support role.', 'paywallproject' ) );
		}
		return null;
	}

	/**
	 * Map a failed response to a fix, or null when it succeeded.
	 *
	 * @param array|\WP_Error $response HTTP response.
	 * @param string          $auth     Authorization header value.
	 * @return array{ok:bool,code:string,message:string,tools:int}|null
	 */
	private function failure( $response, string $auth ): ?array {
		if ( is_wp_error( $response ) ) {
			return self::transport_failure( $response );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( $status >= 300 && $status < 400 ) {
			return self::redirected( $response );
		}
		if ( $status >= 200 && $status < 300 ) {
			$body = self::result( wp_remote_retrieve_body( $response ), true );
			if ( isset( $body['error']['message'] ) ) {
				/* translators: %s: error message from the MCP server. */
				return self::outcome( false, 'mcp_error', sprintf( __( 'The MCP server returned an error: %s', 'paywallproject' ), (string) $body['error']['message'] ) );
			}
			return null;
		}
		if ( 404 === $status ) {
			return self::outcome( false, 'adapter', __( 'The MCP endpoint does not exist. Check that the MCP Adapter plugin is active, then save Settings → Permalinks once to refresh the REST routes.', 'paywallproject' ) );
		}
		if ( 403 === $status ) {
			return self::outcome( false, 'capability', __( 'WordPress accepted the password, but this account may not use the PaywallProject tools. Use an administrator account, or give this user the PaywallProject Support role.', 'paywallproject' ) );
		}
		if ( 401 === $status ) {
			return $this->diagnose_401( $auth );
		}
		return self::outcome(
			false,
			'http',
			/* translators: %d: HTTP status code. */
			sprintf( __( 'The MCP endpoint answered with HTTP %d. A firewall, caching, or security plugin may be blocking /wp-json/ requests.', 'paywallproject' ), $status )
		);
	}

	/**
	 * The MCP route answers 401 both when the password is wrong and when the
	 * Authorization header never reached WordPress. A route that reports only
	 * whether Basic credentials arrived tells them apart.
	 *
	 * @param string $auth Authorization header value.
	 * @return array{ok:bool,code:string,message:string,tools:int}
	 */
	private function diagnose_401( string $auth ): array {
		$response = $this->send(
			rest_url( RestRouter::NAMESPACE . McpAuthCheckController::ROUTE ),
			array(
				'method'  => 'GET',
				'headers' => array( 'Authorization' => $auth ),
				'timeout' => 10,
			)
		);
		if ( is_wp_error( $response ) ) {
			return self::transport_failure( $response );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( $status >= 300 && $status < 400 ) {
			return self::redirected( $response );
		}
		$body = self::result( wp_remote_retrieve_body( $response ), true );
		$code = (string) ( $body['code'] ?? '' );
		if ( in_array( $code, array( 'application_passwords_disabled', 'application_passwords_disabled_for_user' ), true ) ) {
			return self::outcome( false, 'app_passwords', __( 'Application Passwords are turned off for this site or this account. A host setting or security plugin can disable them.', 'paywallproject' ) );
		}
		if ( 200 === $status && false === ( $body['basic_auth'] ?? null ) ) {
			return self::outcome( false, 'header_stripped', __( 'Your web server removed the Authorization header before WordPress saw it. This is common with Apache and PHP-FPM or FastCGI. Add this line to the WordPress section of your .htaccess file, or ask your host to pass the Authorization header to PHP: RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]', 'paywallproject' ) );
		}
		return self::outcome( false, 'credentials', __( 'WordPress rejected this Application Password. It may have been revoked. Click Connect to create a new one.', 'paywallproject' ) );
	}

	/**
	 * Send one JSON-RPC message.
	 *
	 * @param string     $auth    Authorization header value.
	 * @param string     $session MCP session ID, or ''.
	 * @param string     $method  JSON-RPC method.
	 * @param mixed|null $params  Params, or null to omit them and send a notification.
	 * @return array|\WP_Error
	 */
	private function rpc( string $auth, string $session, string $method, $params ) {
		$message = array(
			'jsonrpc' => '2.0',
			'method'  => $method,
		);
		if ( null !== $params ) {
			$message['id']     = 'initialize' === $method ? 1 : 2;
			$message['params'] = $params;
		}
		$headers = array(
			'Authorization'        => $auth,
			'Content-Type'         => 'application/json',
			'Accept'               => 'application/json, text/event-stream',
			'MCP-Protocol-Version' => self::PROTOCOL_VERSION,
		);
		if ( '' !== $session ) {
			$headers['Mcp-Session-Id'] = $session;
		}
		return $this->send(
			$this->endpoint,
			array(
				'method'  => 'POST',
				'headers' => $headers,
				'body'    => wp_json_encode( $message ),
				'timeout' => 15,
			)
		);
	}

	/**
	 * Send one credential-bearing request: TLS verified, no redirects, and
	 * only to this site's host.
	 *
	 * A redirect would resend the Authorization header to wherever it points,
	 * another host or plain HTTP included, so a 3xx comes back as the answer.
	 *
	 * @param string              $url  Request URL.
	 * @param array<string,mixed> $args Request arguments.
	 * @return array|\WP_Error
	 */
	private function send( string $url, array $args ) {
		if ( ! self::is_own_host( $url ) ) {
			return new \WP_Error( self::FOREIGN_HOST, 'The request host is not this site.' );
		}
		$args['redirection'] = 0;
		$args['sslverify']   = self::sslverify( $url );
		return ( $this->http )( $url, $args );
	}

	/**
	 * Whether a URL points at this site's own host.
	 *
	 * @param string $url URL.
	 */
	private static function is_own_host( string $url ): bool {
		$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
		$host   = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$home   = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		return in_array( $scheme, array( 'http', 'https' ), true ) && '' !== $host && $host === $home;
	}

	/**
	 * Decode a JSON or event-stream body.
	 *
	 * @param string $body Response body.
	 * @param bool   $raw  Return the whole message rather than its `result`.
	 * @return array<string,mixed>
	 */
	private static function result( string $body, bool $raw = false ): array {
		$body = trim( $body );
		if ( preg_match_all( '/^data:\s*(.+)$/m', $body, $frames ) && $frames[1] ) {
			$body = (string) end( $frames[1] );
		}
		$data = json_decode( $body, true );
		if ( ! is_array( $data ) ) {
			return array();
		}
		return $raw ? $data : ( is_array( $data['result'] ?? null ) ? $data['result'] : array() );
	}

	/**
	 * The fix for a request that got no HTTP answer.
	 *
	 * @param \WP_Error $error Transport error.
	 * @return array{ok:bool,code:string,message:string,tools:int}
	 */
	private static function transport_failure( \WP_Error $error ): array {
		if ( self::FOREIGN_HOST === $error->get_error_code() ) {
			return self::outcome( false, 'host', __( 'The MCP endpoint is not on this site\'s own address, so the test stopped before sending your password. A plugin may be changing the REST API URL. Check that the endpoint above starts with your Site Address from Settings → General.', 'paywallproject' ) );
		}
		$message = $error->get_error_message();
		if ( preg_match( '/cURL error (51|60|77)\b|SSL certificate|certificate verify failed|did not match expected CN/i', $message ) ) {
			return self::outcome(
				false,
				'ssl',
				/* translators: %s: transport error message. */
				sprintf( __( 'Your site\'s SSL certificate couldn\'t be verified (%s), so the test stopped before sending your password. Install a valid certificate; your host can help. On a local development site with its own certificate authority, see "Testing on a local site" in the MCP connection guide.', 'paywallproject' ), $message )
			);
		}
		return self::loopback_failure( $message );
	}

	/**
	 * The fix when the endpoint answers with a redirect.
	 *
	 * @param array $response HTTP response.
	 * @return array{ok:bool,code:string,message:string,tools:int}
	 */
	private static function redirected( array $response ): array {
		$location = wp_remote_retrieve_header( $response, 'location' );
		$location = is_array( $location ) ? (string) reset( $location ) : (string) $location;
		if ( '' === $location ) {
			return self::outcome( false, 'redirect', __( 'Your site redirected its MCP endpoint, for example from http to https or to the www address. The test does not follow redirects, so your password stays on this site. Set Settings → General → Site Address (URL) to the address your site redirects to, then test again.', 'paywallproject' ) );
		}
		return self::outcome(
			false,
			'redirect',
			/* translators: %s: URL the endpoint redirects to. */
			sprintf( __( 'Your site redirected its MCP endpoint to %s, for example from http to https or to the www address. The test does not follow redirects, so your password stays on this site. Set Settings → General → Site Address (URL) to the address your site redirects to, then test again.', 'paywallproject' ), $location )
		);
	}

	/**
	 * The fix when the site cannot call itself.
	 *
	 * @param string $error Transport error.
	 * @return array{ok:bool,code:string,message:string,tools:int}
	 */
	private static function loopback_failure( string $error ): array {
		return self::outcome(
			false,
			'loopback',
			/* translators: %s: transport error message. */
			sprintf( __( 'This site could not call its own MCP endpoint (%s). Your host may block loopback requests. Clients on other computers can still work, so try connecting one. Site Health → Info shows loopback status.', 'paywallproject' ), $error )
		);
	}

	/**
	 * Verify TLS unless the site opts out.
	 *
	 * WordPress's own loopbacks (cron, Site Health) ask `https_local_ssl_verify`
	 * with a default of false. These requests carry a password, so the default
	 * here is true. A local development site with a self-signed certificate can
	 * still return false from the same core filter.
	 *
	 * @param string $url Request URL.
	 */
	private static function sslverify( string $url ): bool {
		return (bool) apply_filters( 'https_local_ssl_verify', true, $url ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core filter.
	}

	/**
	 * Build a result row.
	 *
	 * @param bool   $ok      Whether the connection works.
	 * @param string $code    Machine-readable outcome.
	 * @param string $message What happened and how to fix it.
	 * @param int    $tools   Number of tools listed.
	 * @return array{ok:bool,code:string,message:string,tools:int}
	 */
	private static function outcome( bool $ok, string $code, string $message, int $tools = 0 ): array {
		return array(
			'ok'      => $ok,
			'code'    => $code,
			'message' => $message,
			'tools'   => $tools,
		);
	}
}
