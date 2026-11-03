<?php
/**
 * Exception for application-service failures that need a stable public code.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Support;

use RuntimeException;
use Throwable;

/**
 * Exception for application-service failures that need a stable public code.
 *
 * @package PaywallProjectAccess
 */
class OperationException extends RuntimeException {

	/**
	 * Constructor.
	 *
	 * @param string         $operation_code Operation code.
	 * @param string         $message        Exception message.
	 * @param int            $status         HTTP status code.
	 * @param array          $data           Extra response data for REST adapters.
	 * @param Throwable|null $previous       Previous exception.
	 */
	public function __construct(
		private readonly string $operation_code,
		string $message,
		private readonly int $status = 400,
		private readonly array $data = array(),
		?Throwable $previous = null
	) {
		parent::__construct( $message, 0, $previous );
	}

	/**
	 * Get operation code.
	 *
	 * @return string
	 */
	public function operation_code(): string {
		return $this->operation_code;
	}

	/**
	 * Get status code.
	 *
	 * @return int
	 */
	public function status(): int {
		return $this->status;
	}

	/**
	 * @return array<string,mixed>
	 */
	public function data(): array {
		return $this->data;
	}

	/**
	 * This failure as a REST error, with the status and any extra data.
	 *
	 * @return \WP_Error
	 */
	public function to_wp_error(): \WP_Error {
		return new \WP_Error( $this->operation_code, $this->getMessage(), array_merge( array( 'status' => $this->status ), $this->data ) );
	}
}
