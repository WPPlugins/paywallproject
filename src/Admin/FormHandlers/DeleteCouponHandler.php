<?php
/**
 * Delete coupon handler.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

use PaywallProjectAccess\Subscriptions\CouponRepository;
use PaywallProjectAccess\Support\Capabilities;

/**
 * Delete coupon handler.
 */
final class DeleteCouponHandler extends FormHandler {

	/**
	 * Returns the action name for this handler.
	 *
	 * @return string
	 */
	public function action(): string {
		return 'ppaccess_delete_coupon';
	}

	/**
	 * Handles the form submission.
	 *
	 * @return void
	 */
	public function handle(): void {
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'paywallproject' ), 403 );
		}
		check_admin_referer( 'ppaccess_delete_coupon' );
		$id = isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0;
		if ( $id ) {
			$this->container->get( CouponRepository::class )->delete( $id );
		}
		$this->redirect_with_notice( 'ppaccess-coupons', __( 'Coupon deleted.', 'paywallproject' ) );
	}
}
