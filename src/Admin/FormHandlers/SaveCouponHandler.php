<?php
/**
 * Save coupon handler.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

use PaywallProjectAccess\Subscriptions\CouponRepository;
use PaywallProjectAccess\Support\Capabilities;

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
		$post = wp_unslash( $_POST );

		$id   = (int) ( $post['id'] ?? 0 );
		$data = array(
			'id'              => $id,
			'code'            => sanitize_text_field( (string) ( $post['code'] ?? '' ) ),
			'type'            => 'fixed' === ( $post['type'] ?? 'percent' ) ? 'fixed' : 'percent',
			'value'           => (float) ( $post['value'] ?? 0 ),
			'max_redemptions' => '' !== $post['max_redemptions'] ? (int) $post['max_redemptions'] : null,
			'expires_at'      => ! empty( $post['expires_at'] ) ? sanitize_text_field( (string) $post['expires_at'] ) . ' 23:59:59' : null,
			'level_ids'       => array_values( array_map( 'absint', (array) ( $post['level_ids'] ?? array() ) ) ),
			'status'          => 'active',
		);
		if ( '' === $data['code'] ) {
			$this->redirect_with_notice( 'ppaccess-coupons', __( 'Coupon code is required.', 'paywallproject' ), 'error' );
		}

		/** @var CouponRepository $repo */
		$repo     = $this->container->get( CouponRepository::class );
		$saved_id = $repo->save( $data );
		$this->redirect_with_notice(
			'ppaccess-coupons',
			__( 'Coupon saved.', 'paywallproject' ),
			'success',
			array(
				'action' => 'edit',
				'id'     => $saved_id,
			)
		);
	}
}
