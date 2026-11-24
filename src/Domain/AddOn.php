<?php
/**
 * One add-on a reader holds.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Domain;

/**
 * One row of ppaccess_addons.
 *
 * @package PaywallProjectAccess
 */
final class AddOn {

	/**
	 * Constructor.
	 *
	 * @param int    $id              Row id.
	 * @param int    $user_id         Reader.
	 * @param int    $level_id        Add-on level.
	 * @param string $status          Subscriber::STATUS_* value.
	 * @param int    $expires_at      Unix time; 0 means no end.
	 * @param string $subscription_id Stripe subscription id, or '' for a one-time add-on.
	 * @param string $customer_id     Stripe customer the add-on was bought on.
	 * @param string $created_at      Created date.
	 * @param string $updated_at      Updated date.
	 */
	public function __construct(
		public readonly int $id,
		public readonly int $user_id,
		public readonly int $level_id,
		public readonly string $status,
		public readonly int $expires_at,
		public readonly string $subscription_id,
		public readonly string $customer_id,
		public readonly string $created_at = '',
		public readonly string $updated_at = '',
	) {}

	/**
	 * Create from database row.
	 *
	 * @param array<string,mixed> $row Database row.
	 * @return self
	 */
	public static function from_row( array $row ): self {
		return new self(
			id: (int) ( $row['id'] ?? 0 ),
			user_id: (int) ( $row['user_id'] ?? 0 ),
			level_id: (int) ( $row['level_id'] ?? 0 ),
			status: (string) ( $row['status'] ?? '' ),
			expires_at: (int) ( $row['expires_at'] ?? 0 ),
			subscription_id: (string) ( $row['subscription_id'] ?? '' ),
			customer_id: (string) ( $row['customer_id'] ?? '' ),
			created_at: (string) ( $row['created_at'] ?? '' ),
			updated_at: (string) ( $row['updated_at'] ?? '' ),
		);
	}

	/**
	 * Whether the add-on grants access now.
	 *
	 * @param int|null $now Unix time to decide at; null means now.
	 * @return bool
	 */
	public function is_active( ?int $now = null ): bool {
		if ( Subscriber::grants_access( $this->status, $this->expires_at, $now ?? time() ) ) {
			return true;
		}
		// Past due, but paid from a bank account that is still clearing.
		return Subscriber::STATUS_PAST_DUE === $this->status
			&& \PaywallProjectAccess\Subscriptions\BankPaymentGrace::covers( $this->user_id, $this->subscription_id );
	}

	/**
	 * Whether a Stripe subscription bills this add-on.
	 *
	 * @return bool
	 */
	public function is_recurring(): bool {
		return '' !== $this->subscription_id;
	}

	/**
	 * Whether the reader can stop this add-on.
	 *
	 * @return bool
	 */
	public function can_cancel(): bool {
		return $this->is_recurring() && in_array( $this->status, array( Subscriber::STATUS_ACTIVE, Subscriber::STATUS_TRIALING, Subscriber::STATUS_PAST_DUE ), true );
	}
}
