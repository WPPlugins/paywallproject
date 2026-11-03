<?php
/**
 * Refund form handler for the transaction detail page.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

use PaywallProjectAccess\Subscriptions\RefundService;
use PaywallProjectAccess\Support\ActorContext;
use PaywallProjectAccess\Support\Capabilities;
use PaywallProjectAccess\Support\CurrencyFormatter;

/**
 * Previews on submit rather than at render, so the quote reflects what the
 * charge still allows at the moment the admin confirms.
 *
 * @package PaywallProjectAccess
 */
final class RefundTransactionHandler extends FormHandler {

	public const ACTION = 'ppaccess_refund_transaction';

	/**
	 * @return string
	 */
	public function action(): string {
		return self::ACTION;
	}

	/**
	 * @return void
	 */
	public function handle(): void {
		if ( ! current_user_can( Capabilities::ISSUE_REFUNDS ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'paywallproject' ), 403 );
		}
		check_admin_referer( self::ACTION );

		$transaction_id = isset( $_POST['transaction_id'] ) ? absint( wp_unslash( $_POST['transaction_id'] ) ) : 0;
		$typed_amount   = isset( $_POST['amount'] ) ? sanitize_text_field( wp_unslash( $_POST['amount'] ) ) : '';
		$reason         = isset( $_POST['reason'] ) ? sanitize_key( wp_unslash( $_POST['reason'] ) ) : '';
		$seen_refunded  = isset( $_POST['refunded_before'] ) ? absint( wp_unslash( $_POST['refunded_before'] ) ) : 0;
		$page_args      = array( 'id' => $transaction_id );

		if ( ! in_array( $reason, RefundService::REASONS, true ) ) {
			$this->redirect_with_notice( 'ppaccess-transaction-detail', __( 'Choose a reason for the refund.', 'paywallproject' ), 'error', $page_args );
			return;
		}

		/** @var RefundService $refunds */
		$refunds = $this->container->get( RefundService::class );
		try {
			$quote  = $refunds->preview( $transaction_id );
			$result = $refunds->refund(
				$transaction_id,
				$quote['quote_id'],
				RefundService::minor_units( $typed_amount ),
				$reason,
				ActorContext::admin( get_current_user_id(), self::ACTION ),
				$seen_refunded
			);
		} catch ( \RuntimeException $e ) {
			$this->redirect_with_notice( 'ppaccess-transaction-detail', $e->getMessage(), 'error', $page_args );
			return;
		}

		/** @var CurrencyFormatter $formatter */
		$formatter = $this->container->get( CurrencyFormatter::class );
		$this->redirect_with_notice(
			'ppaccess-transaction-detail',
			sprintf(
				/* translators: 1: refunded amount with currency, 2: Stripe refund ID. */
				__( 'Refunded %1$s in Stripe (%2$s).', 'paywallproject' ),
				$formatter->format( $result['amount'] / 100, $result['currency'] ) . ' ' . $result['currency'],
				$result['refund_id']
			),
			'success',
			$page_args
		);
	}
}
