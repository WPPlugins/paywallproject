<?php
/**
 * Download orders waiting to ship.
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
 * Download orders waiting to ship.
 */
final class ExportOrdersHandler extends FormHandler {

	/**
	 * @return string
	 */
	public function action(): string {
		return 'ppaccess_export_orders';
	}

	/**
	 * @return void
	 */
	public function handle(): void {
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'paywallproject' ), 403 );
		}
		check_admin_referer( 'ppaccess_export_orders' );
		list( $filename, $header, $rows ) = ( new MailingList( $this->container->get( ExtraRepository::class ), $this->container->get( \PaywallProjectAccess\Extras\ExtraOrders::class ), $this->container->get( \PaywallProjectAccess\Subscriptions\LevelRepository::class ) ) )
			->orders_csv();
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
