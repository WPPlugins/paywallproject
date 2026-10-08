<?php
/**
 * Export a subscriber's reading history — streams CSV.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- CSV export writes to the PHP output stream.

use PaywallProjectAccess\Insights\ReadingHistoryRepository;
use PaywallProjectAccess\Support\Capabilities;

/**
 * Streams one subscriber's article views as CSV.
 *
 * Built for chargeback responses: the file is meant to be attached to a
 * dispute as evidence that the account was used, so it carries the account it
 * belongs to, timestamps in both UTC and the site's own timezone, and a
 * resolvable URL per article rather than bare post ids.
 */
final class ExportReadingHistoryHandler extends FormHandler {

	/** Safety ceiling on exported rows. */
	private const MAX_ROWS = 5000;

	/**
	 * Returns the action name for this handler.
	 *
	 * @return string
	 */
	public function action(): string {
		return 'ppaccess_export_reading_history';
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
		check_admin_referer( 'ppaccess_export_reading_history' );
		$user_id = absint( wp_unslash( $_POST['user_id'] ?? 0 ) );

		$user = get_user_by( 'id', $user_id );
		if ( ! $user ) {
			wp_die( esc_html__( 'Subscriber not found.', 'paywallproject' ), 404 );
		}

		/** @var ReadingHistoryRepository $history */
		$history = $this->container->get( ReadingHistoryRepository::class );
		$rows    = $history->all_for_user( $user_id, self::MAX_ROWS );

		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=ppaccess-reading-history-' . $user_id . '-' . gmdate( 'Y-m-d' ) . '.csv' );

		$out = fopen( 'php://output', 'w' );
		fputcsv( $out, array( 'subscriber_email', 'subscriber_id', 'viewed_at_utc', 'viewed_at_site', 'post_id', 'post_title', 'post_url' ) );

		$date_format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		foreach ( $rows as $row ) {
			$viewed_ts = strtotime( (string) $row['viewed_at'] . ' UTC' );
			$this->put_csv_row(
				$out,
				array(
					(string) $user->user_email,
					$user_id,
					(string) $row['viewed_at'],
					is_int( $viewed_ts ) ? wp_date( $date_format, $viewed_ts ) : '',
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
