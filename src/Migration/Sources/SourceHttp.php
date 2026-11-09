<?php
/**
 * HTTP for the hosted import sources.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Migration\Sources;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are escaped at REST/admin output boundaries.

use Closure;
use PaywallProjectAccess\Support\OperationException;

/**
 * Sends one request to a hosted source's API and decodes its JSON answer.
 *
 * Requests go through wp_safe_remote_request(), which refuses private
 * addresses unless WordPress's own filters allow them. The API key travels
 * only in the request header: it is never put in a URL, an error message, or
 * a log.
 *
 * @package PaywallProjectAccess
 */
final class SourceHttp {

	/**
	 * @param Closure|null $transport `fn( string $url, array $args ): array|WP_Error`, for tests.
	 */
	public function __construct( private readonly ?Closure $transport = null ) {}

	/**
	 * @param string               $method  GET or POST.
	 * @param string               $url     URL.
	 * @param array<string,string> $headers Headers.
	 * @param string|null          $body    Body.
	 * @param string               $service Name for error messages, such as Ghost.
	 * @return array{code:int,json:mixed}
	 * @throws OperationException When the service can't be reached.
	 */
	public function send( string $method, string $url, array $headers, ?string $body, string $service ): array {
		$args = array(
			'method'      => $method,
			'headers'     => $headers,
			'timeout'     => 30,
			'redirection' => 0,
		);
		if ( null !== $body ) {
			$args['body'] = $body;
		}
		$response = null !== $this->transport ? ( $this->transport )( $url, $args ) : wp_safe_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			throw new OperationException(
				'ppaccess_import_source_unreachable',
				/* translators: 1: service, such as Ghost, 2: error. */
				sprintf( __( '%1$s could not be reached: %2$s', 'paywallproject' ), $service, $response->get_error_message() ),
				502
			);
		}
		return array(
			'code' => (int) wp_remote_retrieve_response_code( $response ),
			'json' => json_decode( (string) wp_remote_retrieve_body( $response ), true ),
		);
	}

	/**
	 * Base64url, as JWTs use it.
	 *
	 * @param string $data Bytes.
	 */
	public static function base64url( string $data ): string {
		return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- JWT encoding.
	}
}
