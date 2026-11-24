<?php
/**
 * Mark an order shipped.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

use PaywallProjectAccess\Admin\Pages\ShippingPage;
use PaywallProjectAccess\Domain\Extra;
use PaywallProjectAccess\Extras\ExtraRepository;
use PaywallProjectAccess\Extras\ExtraService;
use PaywallProjectAccess\Extras\MailingList;
use PaywallProjectAccess\Support\Capabilities;
use PaywallProjectAccess\Support\OperationException;
use PaywallProjectAccess\Support\Settings;

/**
 * Mark an order shipped.
 */
final class MarkShippedHandler extends FormHandler {

	/**
	 * @return string
	 */
	public function action(): string {
		return 'ppaccess_mark_shipped';
	}

	/**
	 * @return void
	 */
	public function handle(): void {
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'paywallproject' ), 403 );
		}
		$order_id = isset( $_POST['order_id'] ) ? absint( wp_unslash( (string) $_POST['order_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked next, with this id.
		check_admin_referer( 'ppaccess_mark_shipped_' . $order_id );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Checked above.
		$carrier  = isset( $_POST['carrier'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['carrier'] ) ) : '';
		$tracking = isset( $_POST['tracking'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['tracking'] ) ) : '';
		$notify   = ! empty( $_POST['notify'] );
		// phpcs:enable
		if ( ! in_array( $carrier, ShippingPage::CARRIERS, true ) ) {
			$carrier = 'Other';
		}
		try {
			$this->container->get( ExtraService::class )->mark_shipped( $order_id, $carrier, $tracking, $notify );
		} catch ( OperationException $e ) {
			$this->redirect_with_notice( 'ppaccess-shipping', $e->getMessage(), 'error' );
		}
		$this->redirect_with_notice( 'ppaccess-shipping', $notify ? __( 'Marked shipped. The reader was emailed.', 'paywallproject' ) : __( 'Marked shipped.', 'paywallproject' ) );
	}
}
