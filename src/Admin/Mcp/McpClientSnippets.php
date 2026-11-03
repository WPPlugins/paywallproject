<?php
/**
 * Ready-to-paste MCP client configuration.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\Mcp;

use PaywallProjectAccess\Abilities\McpServer;

/**
 * Builds each client's setup from an endpoint, a login, and an Application
 * Password. Every value returned holds the password, so callers send it to
 * the browser once and keep no copy.
 *
 * @package PaywallProjectAccess
 */
final class McpClientSnippets {

	/**
	 * The stdio bridge Claude Desktop runs, pinned to the tested version.
	 */
	public const DESKTOP_BRIDGE = '@automattic/mcp-wordpress-remote@0.5.4';

	/**
	 * Constructor.
	 *
	 * @param string $endpoint MCP endpoint URL.
	 * @param string $login    WordPress login.
	 * @param string $password Application Password, as WordPress generated it.
	 */
	public function __construct(
		private readonly string $endpoint,
		private readonly string $login,
		private readonly string $password
	) {}

	/**
	 * The `Authorization` header value.
	 */
	public function authorization(): string {
		return 'Basic ' . base64_encode( $this->login . ':' . $this->password ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic auth is base64 by definition.
	}

	/**
	 * One `claude mcp add` command, for every project of this computer's user.
	 */
	public function claude_code(): string {
		return sprintf(
			'claude mcp add --scope user --transport http %1$s %2$s --header %3$s',
			McpServer::ID,
			self::shell_quote( $this->endpoint ),
			self::shell_quote( 'Authorization: ' . $this->authorization() )
		);
	}

	/**
	 * Cursor's server entry: a remote URL with the header.
	 *
	 * @return array{url:string,headers:array{Authorization:string}}
	 */
	public function cursor_server(): array {
		return array(
			'url'     => $this->endpoint,
			'headers' => array( 'Authorization' => $this->authorization() ),
		);
	}

	/**
	 * Cursor's one-click install link. `config` is the base64 of the server
	 * entry without its name, as Cursor's install-link format defines it.
	 */
	public function cursor_deeplink(): string {
		return 'cursor://anysphere.cursor-deeplink/mcp/install?' . http_build_query(
			array(
				'name'   => McpServer::ID,
				'config' => base64_encode( self::json( $this->cursor_server(), false ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Cursor's link format requires base64.
			),
			'',
			'&',
			PHP_QUERY_RFC3986
		);
	}

	/**
	 * A complete `mcp.json` for Cursor.
	 */
	public function cursor_json(): string {
		return self::json( array( 'mcpServers' => array( McpServer::ID => $this->cursor_server() ) ) );
	}

	/**
	 * A complete `claude_desktop_config.json` using the stdio bridge.
	 */
	public function claude_desktop_json(): string {
		return self::json(
			array(
				'mcpServers' => array(
					McpServer::ID => array(
						'command' => 'npx',
						'args'    => array( '-y', self::DESKTOP_BRIDGE ),
						'env'     => array(
							'WP_API_URL'      => $this->endpoint,
							'WP_API_USERNAME' => $this->login,
							'WP_API_PASSWORD' => $this->password,
						),
					),
				),
			)
		);
	}

	/**
	 * Every snippet, keyed for the setup screen.
	 *
	 * @return array<string,string>
	 */
	public function all(): array {
		return array(
			'claude_code'     => $this->claude_code(),
			'cursor_deeplink' => $this->cursor_deeplink(),
			'cursor_json'     => $this->cursor_json(),
			'claude_desktop'  => $this->claude_desktop_json(),
			'endpoint'        => $this->endpoint,
			'header'          => 'Authorization: ' . $this->authorization(),
		);
	}

	/**
	 * Single-quote a value for POSIX shells.
	 *
	 * @param string $value Raw value.
	 */
	public static function shell_quote( string $value ): string {
		return "'" . str_replace( "'", "'\\''", $value ) . "'";
	}

	/**
	 * Encode JSON without escaped slashes, so URLs stay readable.
	 *
	 * @param array<string,mixed> $data   Data.
	 * @param bool                $pretty Pretty-print with tabs.
	 */
	private static function json( array $data, bool $pretty = true ): string {
		$json = (string) wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | ( $pretty ? JSON_PRETTY_PRINT : 0 ) );
		return $pretty ? (string) preg_replace_callback( '/^( {4})+/m', static fn( array $m ): string => str_repeat( "\t", (int) ( strlen( $m[0] ) / 4 ) ), $json ) : $json;
	}
}
