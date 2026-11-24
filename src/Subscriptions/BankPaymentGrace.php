<?php
/**
 * Access while a bank payment that fixes a failed renewal clears.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Subscriptions;

/**
 * A reader who fixes a failed renewal with a bank account has paid, but
 * Stripe keeps the subscription past due until the debit clears, three to
 * five business days on. This keeps their access in the meantime: up to
 * seven days, ended early when the payment clears (the subscription is
 * active again) or fails (ppaccess_payment_failed).
 *
 * Kept in user meta, keyed by Stripe subscription id, so it covers the plan
 * and add-ons alike.
 *
 * @package PaywallProjectAccess
 */
final class BankPaymentGrace {

	public const META = '_ppaccess_bank_payment_grace';

	public const DAYS = 7;

	/**
	 * Hook in.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'ppaccess_payment_failed', array( self::class, 'on_payment_failed' ), 5, 2 );
		add_action( 'ppaccess_subscriber_status_changed', array( self::class, 'on_plan_status' ), 5, 2 );
	}

	/**
	 * The plan is active again: its payment cleared, so the grace is done.
	 *
	 * @param mixed $user_id    Reader.
	 * @param mixed $new_status Plan status.
	 * @return void
	 */
	public static function on_plan_status( $user_id, $new_status ): void {
		if ( \PaywallProjectAccess\Domain\Subscriber::STATUS_ACTIVE !== (string) $new_status ) {
			return;
		}
		$plan = \PaywallProjectAccess\Domain\Subscriber::for_user( (int) $user_id );
		if ( $plan && '' !== $plan->subscription_id() ) {
			self::clear( (int) $user_id, $plan->subscription_id() );
		}
	}

	/**
	 * Start the grace for one subscription.
	 *
	 * @param int    $user_id         Reader.
	 * @param string $subscription_id Stripe subscription.
	 * @return void
	 */
	public static function grant( int $user_id, string $subscription_id ): void {
		if ( $user_id <= 0 || '' === $subscription_id ) {
			return;
		}
		$all                     = self::all( $user_id );
		$all[ $subscription_id ] = time() + self::DAYS * DAY_IN_SECONDS;
		update_user_meta( $user_id, self::META, $all );
	}

	/**
	 * Whether a past-due subscription still has access because its bank
	 * payment is clearing.
	 *
	 * @param int    $user_id         Reader.
	 * @param string $subscription_id Stripe subscription.
	 * @return bool
	 */
	public static function covers( int $user_id, string $subscription_id ): bool {
		if ( $user_id <= 0 || '' === $subscription_id ) {
			return false;
		}
		return ( self::all( $user_id )[ $subscription_id ] ?? 0 ) > time();
	}

	/**
	 * End the grace for one subscription.
	 *
	 * @param int    $user_id         Reader.
	 * @param string $subscription_id Stripe subscription.
	 * @return void
	 */
	public static function clear( int $user_id, string $subscription_id ): void {
		$all = self::all( $user_id );
		if ( ! isset( $all[ $subscription_id ] ) ) {
			return;
		}
		unset( $all[ $subscription_id ] );
		if ( array() === $all ) {
			delete_user_meta( $user_id, self::META );
			return;
		}
		update_user_meta( $user_id, self::META, $all );
	}

	/**
	 * A payment failed: if it was the bank payment, access stops.
	 *
	 * @param mixed $user_id Reader.
	 * @param mixed $invoice Stripe invoice.
	 * @return void
	 */
	public static function on_payment_failed( $user_id, $invoice ): void {
		$invoice = is_array( $invoice ) ? $invoice : array();
		$sub     = $invoice['parent']['subscription_details']['subscription'] ?? $invoice['subscription'] ?? '';
		$sub     = is_array( $sub ) ? (string) ( $sub['id'] ?? '' ) : (string) $sub;
		if ( '' !== $sub ) {
			self::clear( (int) $user_id, $sub );
		}
	}

	/**
	 * Every grace the reader holds, by subscription id.
	 *
	 * @param int $user_id Reader.
	 * @return array<string,int>
	 */
	private static function all( int $user_id ): array {
		$all = get_user_meta( $user_id, self::META, true );
		return is_array( $all ) ? array_map( 'intval', $all ) : array();
	}
}
