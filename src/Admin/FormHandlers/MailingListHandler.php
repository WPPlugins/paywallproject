<?php
/**
 * Download the print mailing list.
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
 * Download the print mailing list.
 */
final class MailingListHandler extends FormHandler {

	/**
	 * @return string
	 */
	public function action(): string {
		return 'ppaccess_mailing_list';
	}

	/**
	 * @return void
	 */
	public function handle(): void {
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'paywallproject' ), 403 );
		}
		check_admin_referer( 'ppaccess_mailing_list' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Checked above.
		$picks = array(
			'levels'   => isset( $_POST['levels'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['levels'] ) ) : array(),
			'extras'   => isset( $_POST['extras'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['extras'] ) ) : array(),
			'statuses' => isset( $_POST['statuses'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['statuses'] ) ) : array(),
		);
		// phpcs:enable
		update_option( ShippingPage::PICKS_OPTION, $picks, false );
		list( $filename, $header, $rows ) = ( new MailingList( $this->container->get( ExtraRepository::class ), $this->container->get( \PaywallProjectAccess\Extras\ExtraOrders::class ), $this->container->get( \PaywallProjectAccess\Subscriptions\LevelRepository::class ) ) )
			->mailing_csv( $picks['levels'], $picks['extras'], $picks['statuses'] );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streams the download.
		if ( false !== $out ) {
			fputcsv( $out, $header );
			foreach ( $rows as $row ) {
				$this->put_csv_row( $out, $row );
			}
			fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Streams the download.
		}
		exit;
	}
}
