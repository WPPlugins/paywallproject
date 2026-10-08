<?php
/**
 * Export subscribers handler — streams CSV.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- CSV import/export uses PHP streams for uploaded files and response output.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value, WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Custom plugin tables and reporting queries intentionally use wpdb with sanitized values.

use PaywallProjectAccess\Admin\ListTables\SubscriberLevelFilter;
use PaywallProjectAccess\Admin\ListTables\SubscriberLevelPresets;
use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Support\Capabilities;

/**
 * Export subscribers handler.
 */
final class ExportSubscribersHandler extends FormHandler {

	/**
	 * Returns the action name for this handler.
	 *
	 * @return string
	 */
	public function action(): string {
		return 'ppaccess_export_subscribers';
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
		check_admin_referer( 'ppaccess_export_subscribers' );

		// Optional level-preset filter: only the preset NAME is posted; the
		// level ids are resolved server-side from the shared presets option.
		$preset_name = isset( $_POST['ppaccess_preset'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['ppaccess_preset'] ) ) : '';
		$level_ids   = null;
		if ( '' !== $preset_name ) {
			$level_ids = SubscriberLevelPresets::find_level_ids( get_option( SubscriberLevelPresets::OPTION, array() ), $preset_name );
			if ( null === $level_ids ) {
				// Preset deleted between page load and submit — refuse rather
				// than silently exporting everyone.
				wp_die( esc_html__( 'The selected filter preset no longer exists. Reload the Tools page and try again.', 'paywallproject' ), 400 );
			}
		}

		// An explicit level selection wins over the preset.
		$picked_levels = isset( $_POST['ppaccess_levels'] )
			? array_values( array_filter( array_map( 'absint', (array) wp_unslash( $_POST['ppaccess_levels'] ) ) ) )
			: array();
		if ( ! empty( $picked_levels ) ) {
			$level_ids = $picked_levels;
		}

		$status = isset( $_POST['ppaccess_status'] ) ? sanitize_key( wp_unslash( (string) $_POST['ppaccess_status'] ) ) : '';
		if ( ! in_array( $status, array( 'active', 'trialing', 'pending_cancel', 'past_due', 'canceled', 'expired', 'pending_confirmation' ), true ) ) {
			$status = '';
		}

		// Expiry range: dates arrive as Y-m-d from <input type="date">. The range
		// is inclusive — from midnight on the start date to 23:59:59 on the end.
		$from_raw     = isset( $_POST['ppaccess_expires_from'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['ppaccess_expires_from'] ) ) : '';
		$to_raw       = isset( $_POST['ppaccess_expires_to'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['ppaccess_expires_to'] ) ) : '';
		$expires_from = '' !== $from_raw ? (int) strtotime( $from_raw . ' 00:00:00' ) : 0;
		$expires_to   = '' !== $to_raw ? (int) strtotime( $to_raw . ' 23:59:59' ) : 0;

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=ppaccess-subscribers-' . gmdate( 'Y-m-d' ) . '.csv' );

		$out = fopen( 'php://output', 'w' );
		fputcsv( $out, array( 'email', 'first_name', 'last_name', 'level_id', 'status', 'expires', 'phone', 'shipping_name', 'shipping_line1', 'shipping_line2', 'shipping_city', 'shipping_state', 'shipping_postal_code', 'shipping_country' ) );

		$meta_query = array(
			'relation' => 'AND',
			array(
				'key'     => Subscriber::META_STATUS,
				'compare' => 'EXISTS',
			),
		);
		if ( null !== $level_ids ) {
			$meta_query[] = SubscriberLevelFilter::meta_query_clause( $level_ids, Subscriber::META_LEVEL_ID );
		}
		if ( '' !== $status ) {
			$meta_query[] = array(
				'key'   => Subscriber::META_STATUS,
				'value' => $status,
			);
		}
		// A date filter should exclude "never expires" (0/empty) accounts — and
		// without this guard, a to-only range would match them (0 <= to).
		if ( $expires_from > 0 || $expires_to > 0 ) {
			$meta_query[] = array(
				'key'     => Subscriber::META_EXPIRES,
				'value'   => 0,
				'compare' => '>',
				'type'    => 'NUMERIC',
			);
		}
		if ( $expires_from > 0 ) {
			$meta_query[] = array(
				'key'     => Subscriber::META_EXPIRES,
				'value'   => $expires_from,
				'compare' => '>=',
				'type'    => 'NUMERIC',
			);
		}
		if ( $expires_to > 0 ) {
			$meta_query[] = array(
				'key'     => Subscriber::META_EXPIRES,
				'value'   => $expires_to,
				'compare' => '<=',
				'type'    => 'NUMERIC',
			);
		}

		$users = get_users(
			array(
				'meta_query' => $meta_query,
				'fields'     => array( 'ID', 'user_email' ),
				'number'     => -1,
			)
		);

		foreach ( $users as $user ) {
			$ship = (array) get_user_meta( $user->ID, '_ppaccess_shipping_address', true );
			$this->put_csv_row(
				$out,
				array(
					$user->user_email,
					(string) get_user_meta( $user->ID, 'first_name', true ),
					(string) get_user_meta( $user->ID, 'last_name', true ),
					(int) get_user_meta( $user->ID, Subscriber::META_LEVEL_ID, true ),
					(string) get_user_meta( $user->ID, Subscriber::META_STATUS, true ),
					( ( (int) get_user_meta( $user->ID, Subscriber::META_EXPIRES, true ) ) > 0 ? gmdate( 'Y-m-d', (int) get_user_meta( $user->ID, Subscriber::META_EXPIRES, true ) ) : '' ),
					(string) get_user_meta( $user->ID, '_ppaccess_phone', true ),
					(string) ( $ship['name'] ?? '' ),
					(string) ( $ship['line1'] ?? '' ),
					(string) ( $ship['line2'] ?? '' ),
					(string) ( $ship['city'] ?? '' ),
					(string) ( $ship['state'] ?? '' ),
					(string) ( $ship['postal_code'] ?? '' ),
					(string) ( $ship['country'] ?? '' ),
				)
			);
		}

		fclose( $out );
		exit;
	}
}
