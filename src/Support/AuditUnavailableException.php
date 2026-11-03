<?php
/**
 * The audit log could not record an operation, so the operation did not run.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Support;

/**
 * Distinct from a Stripe refusal: callers that tolerate a failed Stripe cancel
 * must still stop on this, because nothing was recorded. No money moves; a
 * profile write that ran earlier in the request may stand, so the message
 * does not claim nothing changed.
 *
 * @package PaywallProjectAccess
 */
final class AuditUnavailableException extends OperationException {

	/**
	 * Always the same code and 503 status. The default message is for readers.
	 *
	 * @param string|null $message Message for the person who asked.
	 */
	public function __construct( ?string $message = null ) {
		parent::__construct(
			'ppaccess_audit_unavailable',
			$message ?? __( 'We could not complete this right now and you have not been charged. Please try again in a few minutes.', 'paywallproject' ),
			503
		);
	}

	/**
	 * The same failure, worded for staff acting on a subscriber.
	 *
	 * @return self
	 */
	public static function for_staff(): self {
		return new self( __( 'The change could not be recorded, so nothing was changed at Stripe. Try again in a few minutes.', 'paywallproject' ) );
	}
}
