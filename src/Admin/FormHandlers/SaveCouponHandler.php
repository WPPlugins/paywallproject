<?php
/**
 * Save coupon handler.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

use PaywallProjectAccess\Subscriptions\CouponService;
use PaywallProjectAccess\Support\ActorContext;
use PaywallProjectAccess\Support\Capabilities;
use PaywallProjectAccess\Support\OperationException;

/**
 * Save coupon handler.
 */
final class SaveCouponHandler extends FormHandler {

	/**
	 * Returns the action name for this handler.
	 *
	 * @return string
	 */
	public function action(): string {
		return 'ppaccess_save_coupon';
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
		check_admin_referer( 'ppaccess_save_coupon' );

		/** @var CouponService $service */
		$service = $this->container->get( CouponService::class );
		try {
			$result = $service->save( $service->sanitize_form( wp_unslash( $_POST ) ), ActorContext::admin( get_current_user_id(), 'save_coupon' ) );
		} catch ( OperationException $e ) {
			$this->redirect_with_notice( 'ppaccess-coupons', $e->getMessage(), 'error' );
		}
		$this->redirect_with_notice(
			'ppaccess-coupons',
			__( 'Coupon saved.', 'paywallproject' ),
			'success',
			array(
				'action' => 'edit',
				'id'     => (int) $result['coupon']['id'],
			)
		);
	}
}
