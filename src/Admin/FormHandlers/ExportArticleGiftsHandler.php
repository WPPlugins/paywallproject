<?php
/**
 * Export article gifts handler — streams CSV.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- CSV export writes to the PHP output stream.

use PaywallProjectAccess\Insights\DashboardStats;
use PaywallProjectAccess\Support\Capabilities;

/**
 * Streams gift activity as CSV: who sent what, to whom, and whether it landed.
 *
 * The on-screen reports answer "which articles get gifted" and "who gifts the
 * most". This answers the row-level question neither can: the individual link,
 * its sender, and the address it was sent to.
 *
 * Recipient addresses are blank for any gift created with the copy-link flow,
 * which does not ask for one. That is a gap in the data, not in the export.
 */
final class ExportArticleGiftsHandler extends FormHandler {

	/** Hard ceiling on exported rows, so a large window cannot exhaust memory. */
	private const MAX_ROWS = 5000;

	/**
	 * Returns the action name for this handler.
	 *
	 * @return string
	 */
	public function action(): string {
		return 'ppaccess_export_article_gifts';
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
		check_admin_referer( 'ppaccess_export_article_gifts' );

		$from = isset( $_POST['from'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['from'] ) ) : '';
		$to   = isset( $_POST['to'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['to'] ) ) : '';

		if ( ! $this->is_date( $from ) || ! $this->is_date( $to ) ) {
			$from = gmdate( 'Y-m-d', time() - 30 * DAY_IN_SECONDS );
			$to   = gmdate( 'Y-m-d' );
		}

		/** @var DashboardStats $stats */
		$stats = $this->container->get( DashboardStats::class );
		$rows  = $stats->gift_details( $from, $to, self::MAX_ROWS );

		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=ppaccess-article-gifts-' . gmdate( 'Y-m-d' ) . '.csv' );

		$out = fopen( 'php://output', 'w' );
		fputcsv(
			$out,
			array(
				__( 'Sent', 'paywallproject' ),
				__( 'Sender', 'paywallproject' ),
				__( 'Sender name', 'paywallproject' ),
				__( 'Recipient email', 'paywallproject' ),
				__( 'Article', 'paywallproject' ),
				__( 'Article URL', 'paywallproject' ),
				__( 'Status', 'paywallproject' ),
				__( 'Opened', 'paywallproject' ),
			)
		);

		foreach ( $rows as $row ) {
			$post_id = (int) $row['post_id'];
			$this->put_csv_row(
				$out,
				array(
					(string) $row['created_at'],
					(string) ( $row['sender_email'] ?? '' ),
					(string) ( $row['sender_name'] ?? '' ),
					(string) ( $row['recipient_email'] ?? '' ),
					(string) get_the_title( $post_id ),
					(string) get_permalink( $post_id ),
					(string) $row['status'],
					(string) ( $row['redeemed_at'] ?? '' ),
				)
			);
		}

		fclose( $out );
		exit;
	}
}
