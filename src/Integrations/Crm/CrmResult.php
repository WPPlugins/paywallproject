<?php
/**
 * Results shared by every CRM sync.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Integrations\Crm;

use WP_Error;

/**
 * Results shared by every CRM sync.
 */
final class CrmResult {

	public const ADDED   = 'added';
	public const UPDATED = 'updated';
	public const SKIPPED = 'skipped';
	public const FAILED  = 'failed';

	/**
	 * Build a result.
	 *
	 * @param string $outcome Outcome.
	 * @param string $message Message.
	 * @param bool   $retry   Whether a retry might succeed.
	 * @return array{outcome:string,message:string,retry:bool}
	 */
	public static function make( string $outcome, string $message = '', bool $retry = false ): array {
		return array(
			'outcome' => $outcome,
			'message' => $message,
			'retry'   => $retry,
		);
	}

	/**
	 * A failed result, retried only when waiting might help: no answer, too
	 * many requests, or a server error. A refused key or field won't change.
	 *
	 * @param WP_Error $error Client error.
	 * @return array{outcome:string,message:string,retry:bool}
	 */
	public static function failure( WP_Error $error ): array {
		$status = self::status_of( $error );
		return self::make( self::FAILED, $error->get_error_message(), 0 === $status || 429 === $status || $status >= 500 );
	}

	/**
	 * The HTTP status on a client error, or 0.
	 *
	 * @param WP_Error $error Error.
	 * @return int
	 */
	public static function status_of( WP_Error $error ): int {
		$data = $error->get_error_data();
		return is_array( $data ) ? (int) ( $data['status'] ?? 0 ) : 0;
	}
}
