<?php
/**
 * Sanitized reads of server variables and cookies.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Support;

/**
 * The one place the plugin reads $_SERVER and $_COOKIE.
 */
final class Request {

	/**
	 * The connecting IP address, or '' when REMOTE_ADDR is missing or not an IP.
	 *
	 * @return string
	 */
	public static function remote_ip(): string {
		$ip = self::server( 'REMOTE_ADDR' );
		return false === filter_var( $ip, FILTER_VALIDATE_IP ) ? '' : $ip;
	}

	/**
	 * The User-Agent header.
	 *
	 * @return string
	 */
	public static function user_agent(): string {
		return self::server( 'HTTP_USER_AGENT' );
	}

	/**
	 * A $_SERVER value, unslashed and sanitized.
	 *
	 * @param string $key Server variable name.
	 * @return string
	 */
	public static function server( string $key ): string {
		return isset( $_SERVER[ $key ] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER[ $key ] ) ) : '';
	}

	/**
	 * A cookie value, unslashed and sanitized.
	 *
	 * @param string $name Cookie name.
	 * @return string
	 */
	public static function cookie( string $name ): string {
		return isset( $_COOKIE[ $name ] ) ? sanitize_text_field( wp_unslash( (string) $_COOKIE[ $name ] ) ) : '';
	}
}
