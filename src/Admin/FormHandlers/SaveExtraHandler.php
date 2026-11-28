<?php
/**
 * Save an extra.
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
 * Save an extra.
 */
final class SaveExtraHandler extends FormHandler {

	/**
	 * @return string
	 */
	public function action(): string {
		return 'ppaccess_save_extra';
	}

	/**
	 * @return void
	 */
	public function handle(): void {
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'paywallproject' ), 403 );
		}
		check_admin_referer( 'ppaccess_save_extra' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Checked above.
		$id      = isset( $_POST['id'] ) ? absint( wp_unslash( (string) $_POST['id'] ) ) : 0;
		$billing = isset( $_POST['billing'] ) ? sanitize_key( wp_unslash( (string) $_POST['billing'] ) ) : Extra::ONCE;
		$price   = isset( $_POST['price'] ) ? (float) sanitize_text_field( wp_unslash( (string) $_POST['price'] ) ) : 0.0;
		$sizes   = isset( $_POST['sizes'] ) ? array_values( array_filter( array_map( 'trim', explode( ',', sanitize_text_field( wp_unslash( (string) $_POST['sizes'] ) ) ) ) ) ) : array();
		$stock   = isset( $_POST['stock'] ) ? trim( sanitize_text_field( wp_unslash( (string) $_POST['stock'] ) ) ) : '';
		$sale    = isset( $_POST['sale_price'] ) ? trim( sanitize_text_field( wp_unslash( (string) $_POST['sale_price'] ) ) ) : '';
		$starts  = \PaywallProjectAccess\Domain\SalePrice::local_time( isset( $_POST['sale_starts'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['sale_starts'] ) ) : '' );
		$ends    = \PaywallProjectAccess\Domain\SalePrice::local_time( isset( $_POST['sale_ends'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['sale_ends'] ) ) : '' );
		$data    = array(
			'id'          => $id,
			'name'        => isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['name'] ) ) : '',
			'description' => isset( $_POST['description'] ) ? sanitize_textarea_field( wp_unslash( (string) $_POST['description'] ) ) : '',
			'image_ids'   => isset( $_POST['image_ids'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['image_ids'] ) ) : array(),
			'price'       => round( $price, 2 ),
			'currency'    => strtoupper( (string) $this->container->get( Settings::class )->get( 'currency', 'USD' ) ),
			'billing'     => in_array( $billing, Extra::BILLINGS, true ) ? $billing : Extra::ONCE,
			'physical'    => isset( $_POST['kind'] ) ? 'physical' === sanitize_key( wp_unslash( (string) $_POST['kind'] ) ) : ! empty( $_POST['physical'] ),
			'sizes'       => $sizes,
			'stock'       => '' === $stock ? null : max( 0, (int) $stock ),
			'status'      => ! empty( $_POST['archived'] ) ? Extra::ARCHIVED : Extra::ACTIVE,
			// Only one-time products go on sale.
			'sale_price'  => '' === $sale || Extra::ONCE !== $billing ? null : round( (float) $sale, 2 ),
			'sale_starts' => '' === $sale || Extra::ONCE !== $billing ? null : $starts,
			'sale_ends'   => '' === $sale || Extra::ONCE !== $billing ? null : $ends,
		);
		// phpcs:enable
		if ( ! $data['physical'] ) {
			// Options and stock are for things that ship.
			$data['sizes'] = array();
			$data['stock'] = null;
		}
		$back = array( 'action' => $id > 0 ? 'edit' : 'new' ) + ( $id > 0 ? array( 'id' => $id ) : array() );
		if ( '' === $data['name'] ) {
			$this->redirect_with_notice( 'ppaccess-extras', __( 'Give the product a name.', 'paywallproject' ), 'error', $back );
		}
		if ( $data['price'] < 0.5 ) {
			$this->redirect_with_notice( 'ppaccess-extras', __( 'A product needs a price of at least 0.50.', 'paywallproject' ), 'error', $back );
		}
		$sale_error = \PaywallProjectAccess\Domain\SalePrice::error( $data['price'], $data['sale_price'], $data['sale_starts'], $data['sale_ends'] );
		if ( '' !== $sale_error ) {
			$this->redirect_with_notice( 'ppaccess-extras', $sale_error, 'error', $back );
		}
		/** @var ExtraRepository $repo */
		$repo  = $this->container->get( ExtraRepository::class );
		$saved = $repo->save( $data );
		if ( $saved <= 0 ) {
			$this->redirect_with_notice( 'ppaccess-extras', __( 'The product could not be saved.', 'paywallproject' ), 'error', $back );
		}
		$extra = $repo->find( $saved );
		$note  = __( 'Product saved.', 'paywallproject' );
		if ( $extra && Extra::ACTIVE === $extra->status ) {
			try {
				$this->container->get( ExtraService::class )->sync_stripe( $extra );
			} catch ( OperationException $e ) {
				/* translators: %s: Stripe's message. */
				$note = sprintf( __( 'Product saved, but Stripe could not be updated: %s', 'paywallproject' ), $e->getMessage() );
				$this->redirect_with_notice(
					'ppaccess-extras',
					$note,
					'warning',
					array(
						'action' => 'edit',
						'id'     => $saved,
					)
				);
			}
		}
		$this->redirect_with_notice( 'ppaccess-extras', $note, 'success' );
	}
}
