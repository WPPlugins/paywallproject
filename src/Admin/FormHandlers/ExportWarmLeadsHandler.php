<?php
/**
 * Export warm leads handler — streams CSV.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- CSV export writes to the PHP output stream.

use PaywallProjectAccess\Insights\DashboardStats;
use PaywallProjectAccess\Support\Capabilities;

/**
 * Streams the warm-leads list as CSV.
 *
 * The list is only useful if you can act on it, and acting means putting the
 * addresses into whatever the publication already sends mail with.
 */
final class ExportWarmLeadsHandler extends FormHandler {

	/** Hard ceiling on exported rows, so a large window cannot exhaust memory. */
	private const MAX_ROWS = 5000;

	/**
	 * Returns the action name for this handler.
	 *
	 * @return string
	 */
	public function action(): string {
		return 'ppaccess_export_warm_leads';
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
		check_admin_referer( 'ppaccess_export_warm_leads' );

		$from = isset( $_POST['from'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['from'] ) ) : '';
		$to   = isset( $_POST['to'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['to'] ) ) : '';

		if ( ! $this->is_date( $from ) || ! $this->is_date( $to ) ) {
			$from = gmdate( 'Y-m-d', time() - 30 * DAY_IN_SECONDS );
			$to   = gmdate( 'Y-m-d' );
		}

		/** @var DashboardStats $stats */
		$stats = $this->container->get( DashboardStats::class );
		$leads = $stats->warm_leads( $from, $to, self::MAX_ROWS );

		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=ppaccess-warm-leads-' . gmdate( 'Y-m-d' ) . '.csv' );

		$out = fopen( 'php://output', 'w' );
		fputcsv( $out, array( 'email', 'first_name', 'last_name', 'paywall_hits', 'active_days', 'last_seen', 'score', 'registered' ) );

		foreach ( $leads as $lead ) {
			$user_id = (int) $lead['user_id'];
			$this->put_csv_row(
				$out,
				array(
					(string) $lead['user_email'],
					(string) get_user_meta( $user_id, 'first_name', true ),
					(string) get_user_meta( $user_id, 'last_name', true ),
					(int) $lead['hits'],
					(int) $lead['active_days'],
					(string) $lead['last_seen'],
					(string) $lead['score'],
					(string) $lead['user_registered'],
				)
			);
		}

		fclose( $out );
		exit;
	}
}
