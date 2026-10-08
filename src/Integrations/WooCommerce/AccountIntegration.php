<?php
/**
 * WooCommerce customer account integration.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Integrations\WooCommerce;

use PaywallProjectAccess\Domain\Subscriber;

/**
 * Supplies a generic external-management URL and prevents Stripe UI/actions.
 */
final class AccountIntegration {

	/** Register account extension filters. */
	public function register(): void {
		add_filter( 'ppaccess_subscription_management_url', array( $this, 'management_url' ), 10, 4 );
		add_filter( 'ppaccess_subscription_is_external', array( $this, 'is_external' ), 10, 3 );
	}

	/**
	 * Return WooCommerce My Account URL for Woo-managed subscribers.
	 *
	 * @param string     $url       Existing URL.
	 * @param int        $user_id   WP user ID.
	 * @param Subscriber $subscriber Subscriber object.
	 * @param mixed      $level     Current level (unused; filter context).
	 * @return string
	 */
	public function management_url( string $url, int $user_id, Subscriber $subscriber, mixed $level = null ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- $level is part of the generic filter contract.
		if ( ! $this->is_woocommerce( $subscriber ) ) {
			return $url;
		}
		if ( function_exists( 'wc_get_page_permalink' ) ) {
			$my_account = (string) wc_get_page_permalink( 'myaccount' );
			if ( '' !== $my_account ) {
				return $my_account;
			}
		}
		if ( function_exists( 'get_option' ) && function_exists( 'get_permalink' ) ) {
			$page_id = absint( get_option( 'woocommerce_myaccount_page_id', 0 ) );
			if ( $page_id > 0 ) {
				$link = (string) get_permalink( $page_id );
				if ( '' !== $link ) {
					return $link;
				}
			}
		}
		return function_exists( 'home_url' ) ? (string) home_url( '/my-account/' ) : $url;
	}

	/**
	 * Mark Woo subscribers as externally managed for account UI and guards.
	 *
	 * @param bool       $external Existing value.
	 * @param int        $user_id  WP user ID.
	 * @param Subscriber $subscriber Subscriber object.
	 * @return bool
	 */
	public function is_external( bool $external, int $user_id, Subscriber $subscriber ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- user ID is part of filter contract.
		return $external || $this->is_woocommerce( $subscriber );
	}

	/**
	 * Whether a subscriber is owned by WooCommerce.
	 *
	 * @param Subscriber $subscriber Subscriber record.
	 * @return bool
	 */
	private function is_woocommerce( Subscriber $subscriber ): bool {
		return 'woocommerce' === strtolower( $subscriber->gateway() );
	}
}
