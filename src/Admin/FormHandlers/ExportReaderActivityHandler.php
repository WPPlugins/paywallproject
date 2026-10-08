<?php
/**
 * Export site-wide reader activity — streams CSV.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- CSV export writes to the PHP output stream.

use PaywallProjectAccess\Insights\ReadingHistoryRepository;
use PaywallProjectAccess\Support\Capabilities;

/**
 * Streams every recorded article view in a date range as CSV.
 *
 * The on-screen feed is a sample by design — it answers "is anyone reading?"
 * at a glance. This is for the times the answer needs working on: pulling a
 * period into a spreadsheet, cross-referencing against a campaign, or handing
 * a slice of it to someone who does not have admin access.
 */
final class ExportReaderActivityHandler extends FormHandler {

	/** Safety ceiling on exported rows. */
	private const MAX_ROWS = 20000;

	/**
	 * Returns the action name for this handler.
	 *
	 * @return string
	 */
	public function action(): string {
		return 'ppaccess_export_reader_activity';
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
		check_admin_referer( 'ppaccess_export_reader_activity' );

		$from = isset( $_POST['from'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['from'] ) ) : '';
		$to   = isset( $_POST['to'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['to'] ) ) : '';

		if ( ! $this->is_date( $from ) || ! $this->is_date( $to ) ) {
			$from = gmdate( 'Y-m-d', time() - 30 * DAY_IN_SECONDS );
			$to   = gmdate( 'Y-m-d' );
		}

		/** @var ReadingHistoryRepository $history */
		$history = $this->container->get( ReadingHistoryRepository::class );
		$rows    = $history->activity_between( $from, $to, self::MAX_ROWS );

		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=ppaccess-reader-activity-' . $from . '-to-' . $to . '.csv' );

		$out = fopen( 'php://output', 'w' );
		fputcsv( $out, array( 'viewed_at_utc', 'viewed_at_site', 'reader_email', 'reader_id', 'post_id', 'post_title', 'post_url' ) );

		$date_format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		foreach ( $rows as $row ) {
			$viewed_ts = strtotime( (string) $row['viewed_at'] . ' UTC' );
			$this->put_csv_row(
				$out,
				array(
					(string) $row['viewed_at'],
					is_int( $viewed_ts ) ? wp_date( $date_format, $viewed_ts ) : '',
					(string) $row['user_email'],
					(int) $row['user_id'],
					(int) $row['post_id'],
					(string) get_the_title( (int) $row['post_id'] ),
					(string) get_permalink( (int) $row['post_id'] ),
				)
			);
		}

		fclose( $out );
		exit;
	}
}
