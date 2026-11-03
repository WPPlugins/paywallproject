<?php
/**
 * Application Passwords created by the MCP setup screen.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\Mcp;

use WP_Application_Passwords;
use WP_Error;
use WP_User;

/**
 * Creates, lists, and revokes the current user's MCP connections. A
 * connection is an Application Password tagged with this plugin's app ID,
 * so the screen never lists or revokes a password made elsewhere.
 *
 * @package PaywallProjectAccess
 */
final class McpConnections {

	/**
	 * Fixed app ID that marks a password as created here.
	 */
	public const APP_ID = '6f1c7a52-3d0e-4b8a-9c61-2a9e5b7d4f10';

	/**
	 * Clients offered on the setup screen, keyed by slug.
	 */
	public const CLIENTS = array(
		'claude-code'    => 'Claude Code',
		'cursor'         => 'Cursor',
		'claude-desktop' => 'Claude Desktop',
		'other'          => 'Other client',
	);

	/**
	 * Create a connection for a user.
	 *
	 * @param WP_User $user   The user the connection acts as.
	 * @param string  $client Client slug from CLIENTS.
	 * @return array{password:string,uuid:string,name:string}|WP_Error The plain password is in this return value only.
	 */
	public function create( WP_User $user, string $client ): array|WP_Error {
		if ( ! wp_is_application_passwords_available_for_user( $user ) ) {
			return new WP_Error( 'ppaccess_mcp_app_passwords_unavailable', __( 'Application Passwords are turned off for your account. A host setting or security plugin can disable them, and they need HTTPS.', 'paywallproject' ) );
		}
		$created = WP_Application_Passwords::create_new_application_password(
			(int) $user->ID,
			array(
				'name'   => self::name( $client, wp_date( 'Y-m-d', time() ) ),
				'app_id' => self::APP_ID,
			)
		);
		if ( is_wp_error( $created ) ) {
			return $created;
		}
		return array(
			'password' => (string) $created[0],
			'uuid'     => (string) $created[1]['uuid'],
			'name'     => (string) $created[1]['name'],
		);
	}

	/**
	 * The connections a user made here, newest first. Hashes are left out.
	 *
	 * @param int $user_id User ID.
	 * @return list<array{uuid:string,name:string,created:int,last_used:int|null}>
	 */
	public function list( int $user_id ): array {
		$connections = array();
		foreach ( WP_Application_Passwords::get_user_application_passwords( $user_id ) as $item ) {
			if ( self::APP_ID !== ( $item['app_id'] ?? '' ) ) {
				continue;
			}
			$connections[] = array(
				'uuid'      => (string) $item['uuid'],
				'name'      => (string) $item['name'],
				'created'   => (int) $item['created'],
				'last_used' => isset( $item['last_used'] ) ? (int) $item['last_used'] : null,
			);
		}
		usort( $connections, static fn( array $a, array $b ): int => $b['created'] <=> $a['created'] );
		return $connections;
	}

	/**
	 * Whether the UUID is one of the user's connections made here.
	 *
	 * @param int    $user_id User ID.
	 * @param string $uuid    Password UUID.
	 */
	public function owns( int $user_id, string $uuid ): bool {
		foreach ( $this->list( $user_id ) as $connection ) {
			if ( $connection['uuid'] === $uuid ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Revoke one of the user's connections made here.
	 *
	 * @param int    $user_id User ID.
	 * @param string $uuid    Password UUID.
	 * @return true|WP_Error
	 */
	public function revoke( int $user_id, string $uuid ): bool|WP_Error {
		if ( ! $this->owns( $user_id, $uuid ) ) {
			return new WP_Error( 'ppaccess_mcp_unknown_connection', __( 'That connection no longer exists, or it was not created here.', 'paywallproject' ) );
		}
		$deleted = WP_Application_Passwords::delete_application_password( $user_id, $uuid );
		return is_wp_error( $deleted ) ? $deleted : true;
	}

	/**
	 * The password's name, for example "PaywallProject MCP – Cursor – 2026-10-29".
	 *
	 * @param string $client Client slug.
	 * @param string $date   Date to show.
	 */
	public static function name( string $client, string $date ): string {
		return sprintf( 'PaywallProject MCP – %1$s – %2$s', self::CLIENTS[ $client ] ?? self::CLIENTS['other'], $date );
	}
}
