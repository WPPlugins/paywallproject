<?php
/**
 * Subscriber model (lightweight wrapper around WP_User + user meta).
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Domain;

use WP_User;

/**
 * Subscriber model (lightweight wrapper around WP_User + user meta).
 *
 * @package PaywallProjectAccess
 */
final class Subscriber {

	public const META_CUSTOMER_ID          = '_ppaccess_subscriber_id';
	public const META_SUBSCRIPTION         = '_ppaccess_subscription_id';
	public const META_LEVEL_ID             = '_ppaccess_level_id';
	public const META_STATUS               = '_ppaccess_status';
	public const META_EXPIRES              = '_ppaccess_expires';
	public const META_PAYMENT_GATEWAY      = '_ppaccess_payment_gateway';
	public const META_STATUS_HISTORY       = '_ppaccess_status_history';
	public const META_METER_VIEWS          = '_ppaccess_meter_views';
	public const META_PASSWORDLESS_TOKEN   = '_ppaccess_passwordless_token';
	public const META_PASSWORDLESS_EXPIRES = '_ppaccess_passwordless_expires';
	public const META_DOUBLE_OPT_IN        = '_ppaccess_double_opt_in_token';
	public const META_RSS_TOKEN            = '_ppaccess_rss_token';
	public const META_RSS_GRANTED          = '_ppaccess_rss_granted';

	public const STATUS_ACTIVE         = 'active';
	public const STATUS_TRIALING       = 'trialing';
	public const STATUS_PENDING_CANCEL = 'pending_cancel';
	public const STATUS_PAST_DUE       = 'past_due';
	public const STATUS_CANCELED       = 'canceled';
	public const STATUS_EXPIRED        = 'expired';
	public const STATUS_PENDING        = 'pending_confirmation';

	/**
	 * Constructor.
	 *
	 * @param WP_User $user WordPress user.
	 */
	public function __construct( public readonly WP_User $user ) {}

	/**
	 * Get user ID.
	 *
	 * @return int
	 */
	public function id(): int {
		return $this->user->ID;
	}

	/**
	 * Get status.
	 *
	 * @return string
	 */
	public function status(): string {
		$val = (string) get_user_meta( $this->id(), self::META_STATUS, true );
		return '' !== $val ? $val : '';
	}

	/**
	 * Get level ID.
	 *
	 * @return int
	 */
	public function level_id(): int {
		return (int) get_user_meta( $this->id(), self::META_LEVEL_ID, true );
	}

	/**
	 * Get expiration timestamp.
	 *
	 * @return int
	 */
	public function expires_at(): int {
		return (int) get_user_meta( $this->id(), self::META_EXPIRES, true );
	}

	/**
	 * Get customer ID.
	 *
	 * @return string
	 */
	public function customer_id(): string {
		return (string) get_user_meta( $this->id(), self::META_CUSTOMER_ID, true );
	}

	/**
	 * Get subscription ID.
	 *
	 * @return string
	 */
	public function subscription_id(): string {
		return (string) get_user_meta( $this->id(), self::META_SUBSCRIPTION, true );
	}

	/**
	 * Get payment gateway.
	 *
	 * @return string
	 */
	public function gateway(): string {
		return (string) get_user_meta( $this->id(), self::META_PAYMENT_GATEWAY, true );
	}

	/**
	 * Whether a status and expiry grant access at a given time.
	 *
	 * @param string $status     Subscriber::STATUS_* value, or '' for none.
	 * @param int    $expires_at Unix time; 0 means no end.
	 * @param int    $now        Unix time to decide at.
	 * @return bool
	 */
	public static function grants_access( string $status, int $expires_at, int $now ): bool {
		if ( '' === $status ) {
			return false;
		}
		if ( in_array( $status, array( self::STATUS_ACTIVE, self::STATUS_TRIALING, self::STATUS_PENDING_CANCEL ), true ) ) {
			if ( 0 === $expires_at ) {
				return true;
			}
			return $expires_at > $now;
		}
		// Canceled accounts with a future expiration date (e.g., manual imports)
		// retain access until the expiration date passes.
		if ( self::STATUS_CANCELED === $status ) {
			return $expires_at > $now;
		}
		return false;
	}

	/**
	 * Check if subscriber is active.
	 *
	 * @return bool
	 */
	public function is_active(): bool {
		if ( self::grants_access( $this->status(), $this->expires_at(), time() ) ) {
			return true;
		}
		// Past due, but paid from a bank account that is still clearing.
		return self::STATUS_PAST_DUE === $this->status()
			&& \PaywallProjectAccess\Subscriptions\BankPaymentGrace::covers( (int) $this->user->ID, $this->subscription_id() );
	}

	/**
	 * Set status.
	 *
	 * @param string $new_status New status.
	 * @param string $source Source of change.
	 */
	public function set_status( string $new_status, string $source = 'system' ): void {
		$old = $this->status();

		// A transition to the status already held is not a transition. Stripe
		// sends customer.subscription.updated for all sorts of reasons and the
		// webhook handler re-asserts "active" every time, so without this the
		// status history grows an "active -> active" entry per webhook, forever,
		// in a single user-meta row that is read and rewritten each time. Every
		// listener on the action below already discards these; now they are not
		// generated in the first place.
		if ( $new_status === $old ) {
			return;
		}

		update_user_meta( $this->id(), self::META_STATUS, $new_status );
		$history = get_user_meta( $this->id(), self::META_STATUS_HISTORY, true );
		if ( ! is_array( $history ) ) {
			$history = array();
		}
		$history[] = array(
			'ts'     => time(),
			'from'   => $old,
			'to'     => $new_status,
			'source' => $source,
		);
		update_user_meta( $this->id(), self::META_STATUS_HISTORY, $history );

		do_action( 'ppaccess_subscriber_status_changed', $this->id(), $new_status, $old, $source );
	}

	/**
	 * Move an existing subscriber from one level to another.
	 *
	 * For plan switches only — first-time assignment at signup, gift
	 * redemption or import still writes the meta directly, because a reader
	 * gaining their first plan has not changed plans.
	 *
	 * A self-service switch is written here locally and then echoed back by
	 * Stripe's customer.subscription.updated and invoice.paid, so the
	 * same-level early return is what keeps one switch from firing three
	 * ppaccess_subscriber_plan_changed actions. A change made in the Stripe
	 * dashboard or Customer Portal arrives only through those webhooks, and
	 * fires once from there.
	 *
	 * @param int    $new_level_id Level being moved to.
	 * @param string $source       What triggered the change.
	 */
	public function switch_level( int $new_level_id, string $source = 'system' ): void {
		$old = $this->level_id();
		if ( $new_level_id <= 0 || $new_level_id === $old ) {
			return;
		}

		update_user_meta( $this->id(), self::META_LEVEL_ID, $new_level_id );

		// No previous level means this is someone's first plan, not a switch —
		// e.g. a webhook landing before checkout has written the level.
		if ( $old > 0 ) {
			do_action( 'ppaccess_subscriber_plan_changed', $this->id(), $new_level_id, $old, $source );
		}
	}

	/**
	 * Get status history.
	 *
	 * @return array
	 */
	public function status_history(): array {
		$h = get_user_meta( $this->id(), self::META_STATUS_HISTORY, true );
		return is_array( $h ) ? $h : array();
	}

	/**
	 * Record a paid renewal in the status history.
	 *
	 * A renewal is not a status change, so ppaccess_subscriber_status_changed
	 * does not fire and its Zapier, analytics and email listeners stay quiet.
	 * Stripe retries and reorders webhook deliveries, so one entry per invoice.
	 *
	 * @param string $invoice_id Stripe invoice id.
	 */
	public function record_renewal( string $invoice_id ): void {
		$history = $this->status_history();
		if ( in_array( $invoice_id, array_column( $history, 'invoice' ), true ) ) {
			return;
		}
		$status    = $this->status();
		$history[] = array(
			'ts'      => time(),
			'from'    => $status,
			'to'      => $status,
			'source'  => 'renewal',
			'invoice' => $invoice_id,
		);
		update_user_meta( $this->id(), self::META_STATUS_HISTORY, $history );
	}

	/**
	 * Get subscriber for user ID.
	 *
	 * @param int $user_id User ID.
	 * @return self|null
	 */
	public static function for_user( int $user_id ): ?self {
		$user = get_user_by( 'id', $user_id );
		return $user instanceof WP_User ? new self( $user ) : null;
	}
}
