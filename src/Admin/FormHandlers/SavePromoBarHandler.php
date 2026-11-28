<?php
/**
 * Save the promo bar settings.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

use PaywallProjectAccess\Domain\SalePrice;
use PaywallProjectAccess\Frontend\PromoBar;
use PaywallProjectAccess\Support\Capabilities;
use PaywallProjectAccess\Support\Settings;

/**
 * Saves the promo bar card on the Products screen.
 */
final class SavePromoBarHandler extends FormHandler {

	/**
	 * @return string
	 */
	public function action(): string {
		return 'ppaccess_save_promo_bar';
	}

	/**
	 * @return void
	 */
	public function handle(): void {
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'paywallproject' ), 403 );
		}
		check_admin_referer( 'ppaccess_save_promo_bar' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Checked above.
		$starts = SalePrice::local_time( isset( $_POST['promo_bar_starts'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['promo_bar_starts'] ) ) : '' );
		$ends   = SalePrice::local_time( isset( $_POST['promo_bar_ends'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['promo_bar_ends'] ) ) : '' );
		$items  = isset( $_POST['promo_bar_items'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['promo_bar_items'] ) ) : array();
		$values = array(
			PromoBar::ENABLED       => ! empty( $_POST['promo_bar_enabled'] ) ? 1 : 0,
			PromoBar::MESSAGE       => isset( $_POST['promo_bar_message'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['promo_bar_message'] ) ) : '',
			PromoBar::BUTTON        => isset( $_POST['promo_bar_button'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['promo_bar_button'] ) ) : '',
			PromoBar::STARTS        => (int) $starts,
			PromoBar::ENDS          => (int) $ends,
			PromoBar::GUEST_ENABLED => ! empty( $_POST['promo_bar_guest_enabled'] ) ? 1 : 0,
			PromoBar::GUEST_MESSAGE => isset( $_POST['promo_bar_guest_message'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['promo_bar_guest_message'] ) ) : '',
			PromoBar::GUEST_BUTTON  => isset( $_POST['promo_bar_guest_button'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['promo_bar_guest_button'] ) ) : '',
			PromoBar::ITEMS         => array_values( array_filter( $items, static fn( string $key ): bool => 1 === preg_match( '/^(extra|level):\d+$/', $key ) ) ),
		);
		// phpcs:enable
		if ( null !== $starts && null !== $ends && $ends <= $starts ) {
			$this->redirect_with_notice( 'ppaccess-extras', __( 'The promo bar needs to end after it starts.', 'paywallproject' ), 'error' );
		}
		$this->container->get( Settings::class )->update( $values );
		$this->redirect_with_notice( 'ppaccess-extras', __( 'Promo bar saved.', 'paywallproject' ) );
	}
}
