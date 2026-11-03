<?php
/**
 * Who performs a support operation, and through which channel.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Support;

/**
 * Identity of the caller behind a subscription write. Services record it in
 * the audit log and pass its channel to the subscriber status history.
 *
 * @package PaywallProjectAccess
 */
final class ActorContext {

	public const CHANNEL_MCP          = 'mcp';
	public const CHANNEL_ADMIN        = 'admin';
	public const CHANNEL_SELF_SERVICE = 'self_service';
	public const CHANNEL_CLI          = 'cli';
	public const CHANNEL_WEBHOOK      = 'webhook';

	/**
	 * @param string      $channel           One of the CHANNEL_* constants.
	 * @param int         $user_id           Acting user, 0 for a system actor.
	 * @param string      $operation         Operation name, such as an ability name or service method.
	 * @param string|null $app_password_uuid UUID of the Application Password that authenticated the request.
	 */
	private function __construct(
		public readonly string $channel,
		public readonly int $user_id,
		public readonly string $operation,
		public readonly ?string $app_password_uuid = null
	) {}

	/**
	 * Actor for a request authenticated by an Application Password on the MCP transport.
	 *
	 * @param int    $user_id   Acting user.
	 * @param string $operation Ability name.
	 * @return self
	 */
	public static function mcp( int $user_id, string $operation ): self {
		return new self( self::CHANNEL_MCP, $user_id, $operation, self::authenticated_app_password_uuid() );
	}

	/**
	 * Actor for a wp-admin form handler.
	 *
	 * @param int    $user_id   Acting user.
	 * @param string $operation Operation name.
	 * @return self
	 */
	public static function admin( int $user_id, string $operation ): self {
		return new self( self::CHANNEL_ADMIN, $user_id, $operation );
	}

	/**
	 * Actor for a reader acting on their own account.
	 *
	 * @param int    $user_id   The reader.
	 * @param string $operation Operation name.
	 * @return self
	 */
	public static function self_service( int $user_id, string $operation ): self {
		return new self( self::CHANNEL_SELF_SERVICE, $user_id, $operation );
	}

	/**
	 * Actor for WP-CLI and eval scripts.
	 *
	 * @param string $operation Operation name.
	 * @return self
	 */
	public static function cli( string $operation ): self {
		return new self( self::CHANNEL_CLI, 0, $operation );
	}

	/**
	 * Actor for a Stripe webhook.
	 *
	 * @param string $operation Operation name.
	 * @return self
	 */
	public static function webhook( string $operation ): self {
		return new self( self::CHANNEL_WEBHOOK, 0, $operation );
	}

	/**
	 * UUID of the Application Password behind the current REST request, if any.
	 *
	 * @return string|null
	 */
	public static function authenticated_app_password_uuid(): ?string {
		if ( ! function_exists( 'rest_get_authenticated_app_password' ) ) {
			return null;
		}
		$uuid = rest_get_authenticated_app_password();
		return is_string( $uuid ) && '' !== $uuid ? $uuid : null;
	}
}
