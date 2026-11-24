<?php
/**
 * One extra a reader bought.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Domain;

/**
 * A reader's purchase of an extra. A one-time purchase is a single row that
 * moves from paid to shipped (or refunded). A monthly or yearly extra is one
 * row that mirrors its Stripe subscription.
 *
 * @package PaywallProjectAccess
 */
final class ExtraOrder {

	// One-time.
	public const PAID     = 'paid';
	public const SHIPPED  = 'shipped';
	public const REFUNDED = 'refunded';
	/** Paid from a bank account: submitted, clearing in a few business days. Not shipped until it clears. */
	public const PROCESSING = 'processing';

	// Recurring, the same words as a plan.
	public const ACTIVE         = 'active';
	public const PENDING_CANCEL = 'pending_cancel';
	public const PAST_DUE       = 'past_due';
	public const CANCELED       = 'canceled';
	public const INCOMPLETE     = 'incomplete';

	/**
	 * Constructor.
	 *
	 * @param int                  $id                Row id.
	 * @param int                  $user_id           Reader.
	 * @param int                  $extra_id          Extra.
	 * @param string               $status            See the constants.
	 * @param string               $size              Option the reader picked, or empty.
	 * @param int                  $quantity          How many.
	 * @param int                  $amount_cents      What one charge costs.
	 * @param string               $currency          Currency code.
	 * @param string               $subscription_id   Stripe subscription for a recurring extra.
	 * @param string               $payment_intent_id Stripe PaymentIntent for a one-time purchase.
	 * @param array<string,string> $ship_to           name, line1, line2, city, state, postal_code, country.
	 * @param string               $carrier           Carrier the publisher shipped with.
	 * @param string               $tracking_number   Tracking number, if any.
	 * @param int                  $shipped_at        When it was marked shipped.
	 * @param int                  $expires_at        Paid-through date for a recurring extra.
	 * @param string               $created_at        When it was bought (UTC, Y-m-d H:i:s).
	 * @param string               $approve_url       Stripe page where the reader approves a charge their bank held.
	 * @param int                  $gift_id           Gift this item was bought with, or 0.
	 */
	public function __construct(
		public int $id,
		public int $user_id,
		public int $extra_id,
		public string $status,
		public string $size = '',
		public int $quantity = 1,
		public int $amount_cents = 0,
		public string $currency = 'USD',
		public string $subscription_id = '',
		public string $payment_intent_id = '',
		public array $ship_to = array(),
		public string $carrier = '',
		public string $tracking_number = '',
		public int $shipped_at = 0,
		public int $expires_at = 0,
		public string $created_at = '',
		public string $approve_url = '',
		public int $gift_id = 0,
	) {}

	/**
	 * From a database row.
	 *
	 * @param array<string,mixed> $row Row.
	 * @return self
	 */
	public static function from_row( array $row ): self {
		$ship = json_decode( (string) ( $row['ship_to'] ?? '' ), true );
		return new self(
			id: (int) ( $row['id'] ?? 0 ),
			user_id: (int) ( $row['user_id'] ?? 0 ),
			extra_id: (int) ( $row['extra_id'] ?? 0 ),
			status: (string) ( $row['status'] ?? '' ),
			size: (string) ( $row['size'] ?? '' ),
			quantity: max( 1, (int) ( $row['quantity'] ?? 1 ) ),
			amount_cents: (int) ( $row['amount_cents'] ?? 0 ),
			currency: strtoupper( (string) ( $row['currency'] ?? 'USD' ) ),
			subscription_id: (string) ( $row['subscription_id'] ?? '' ),
			payment_intent_id: (string) ( $row['payment_intent_id'] ?? '' ),
			ship_to: is_array( $ship ) ? array_map( 'strval', $ship ) : array(),
			carrier: (string) ( $row['carrier'] ?? '' ),
			tracking_number: (string) ( $row['tracking_number'] ?? '' ),
			shipped_at: (int) ( $row['shipped_at'] ?? 0 ),
			expires_at: (int) ( $row['expires_at'] ?? 0 ),
			created_at: (string) ( $row['created_at'] ?? '' ),
			approve_url: (string) ( $row['approve_url'] ?? '' ),
			gift_id: (int) ( $row['gift_id'] ?? 0 ),
		);
	}

	/**
	 * Whether this order renews.
	 *
	 * @return bool
	 */
	public function is_recurring(): bool {
		return '' !== $this->subscription_id;
	}

	/**
	 * Whether the reader holds it now (recurring) or it has not ended (one-time).
	 *
	 * @return bool
	 */
	public function is_live(): bool {
		return in_array( $this->status, array( self::ACTIVE, self::PENDING_CANCEL, self::PAST_DUE ), true );
	}

	/**
	 * Whether it is waiting to be mailed.
	 *
	 * @return bool
	 */
	public function to_ship(): bool {
		return ! $this->is_recurring() && self::PAID === $this->status && array() !== $this->ship_to;
	}

	/**
	 * The address on one line.
	 *
	 * @return string
	 */
	public function address_line(): string {
		$parts = array();
		foreach ( array( 'line1', 'line2', 'city', 'state', 'postal_code', 'country' ) as $key ) {
			$value = trim( (string) ( $this->ship_to[ $key ] ?? '' ) );
			if ( '' !== $value ) {
				$parts[] = $value;
			}
		}
		return implode( ', ', $parts );
	}
}
