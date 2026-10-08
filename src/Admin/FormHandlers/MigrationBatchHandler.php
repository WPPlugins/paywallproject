<?php
/**
 * AJAX handler for batched subscriber migration.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

use PaywallProjectAccess\Container;
use PaywallProjectAccess\Migration\LeakyPaywallImporter;
use PaywallProjectAccess\Support\Settings;

/**
 * Processes one batch of the subscriber migration via AJAX.
 * The Tools page JS fires repeated calls, advancing the offset each time,
 * and updates a progress bar between requests.
 */
final class MigrationBatchHandler {

	/**
	 * Constructor.
	 *
	 * @param Container $container DI container.
	 */
	public function __construct( private readonly Container $container ) {}

	/**
	 * Register the wp_ajax action.
	 */
	public function register(): void {
		add_action( 'wp_ajax_ppaccess_migration_batch', array( $this, 'handle' ) );
	}

	/**
	 * Handle the AJAX request.
	 */
	public function handle(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Unauthorized' ), 403 );
		}
		check_ajax_referer( 'ppaccess_migration_import' );

		/** @var Settings $settings */
		$settings = $this->container->get( Settings::class );
		if ( ! $settings->get( 'leaky_paywall_migrator_enabled' ) ) {
			wp_send_json_error( array( 'message' => __( 'The Leaky Paywall migrator is disabled. Enable it under Settings → Advanced.', 'paywallproject' ) ), 403 );
		}

		$commit     = ! empty( $_POST['commit'] );
		$offset     = isset( $_POST['offset'] ) ? absint( wp_unslash( $_POST['offset'] ) ) : 0;
		$batch_size = isset( $_POST['batch_size'] ) ? max( 1, absint( wp_unslash( $_POST['batch_size'] ) ) ) : 100;
		$phase      = isset( $_POST['phase'] ) ? sanitize_key( wp_unslash( $_POST['phase'] ) ) : 'users';
		if ( ! in_array( $phase, array( 'users', 'transactions', 'groups' ), true ) ) {
			$phase = 'users';
		}

		$raw_pp_map       = isset( $_POST['pp_level_map'] ) && is_array( $_POST['pp_level_map'] )
			? map_deep( wp_unslash( $_POST['pp_level_map'] ), 'sanitize_text_field' )
			: array();
		$manual_level_map = self::sanitize_level_map( $raw_pp_map );

		/** @var LeakyPaywallImporter $importer */
		$importer = $this->container->get( LeakyPaywallImporter::class );
		$report   = $importer->import( $commit, $manual_level_map, $offset, $batch_size, true, $phase );

		// Transactions phase: paginate lp_transaction posts.
		if ( 'transactions' === $phase ) {
			$processed   = (int) $report['transactions'];
			$total       = (int) ( $report['total_transactions'] ?? 0 );
			$next_offset = $offset + $processed;
			$done        = $processed <= 0 || $next_offset >= $total;
			wp_send_json_success(
				array(
					'phase'       => 'transactions',
					'processed'   => $processed,
					'next_offset' => $next_offset,
					'total'       => $total,
					'done'        => $done,
					'next_phase'  => $done ? 'groups' : 'transactions',
				)
			);
		}

		// Groups phase: processed in a single pass (groups are few). Always done.
		if ( 'groups' === $phase ) {
			wp_send_json_success(
				array(
					'phase'       => 'groups',
					'processed'   => (int) ( $report['groups'] ?? 0 ),
					'next_offset' => 0,
					'total'       => (int) ( $report['groups'] ?? 0 ),
					'done'        => true,
					'groups'      => (int) ( $report['groups'] ?? 0 ),
				)
			);
		}

		// Users phase.
		$next_offset = $offset + (int) $report['users'];
		$total       = (int) $report['total_users'];
		$users_done  = $report['users'] <= 0 || $next_offset >= $total;

		// On the first batch, store the dry-run details transient.
		if ( ! $commit && 0 === $offset && ! empty( $report['details'] ) ) {
			set_transient( 'ppaccess_migration_dry_run_' . get_current_user_id(), $report['details'], 5 * MINUTE_IN_SECONDS );
		}

		// When users finish, hand the client to the transactions phase (offset 0).
		wp_send_json_success(
			array(
				'phase'       => 'users',
				'processed'   => (int) $report['users'],
				'next_offset' => $users_done ? 0 : $next_offset,
				'total'       => $total,
				'done'        => false,
				'next_phase'  => $users_done ? 'transactions' : 'users',
				'levels'      => $report['levels'],
			)
		);
	}

	/**
	 * Turn the posted PP-level-ID => LP-level-ID pairs into the importer's
	 * LP-level-ID => PP-level-ID map, dropping anything malformed.
	 *
	 * Keys must be positive integers (PaywallProject level IDs). Values are
	 * Leaky Paywall level keys, which are array indexes in its settings, so
	 * only [a-z0-9_-] survives; nested arrays and empty values are skipped.
	 *
	 * @param array<mixed,mixed> $raw Unslashed, sanitize_text_field'd input.
	 * @return array<string|int,int>
	 */
	public static function sanitize_level_map( array $raw ): array {
		$map = array();
		foreach ( $raw as $pp_id => $lp_id ) {
			if ( ! is_scalar( $lp_id ) ) {
				continue;
			}
			$pp_id = absint( $pp_id );
			$lp_id = sanitize_key( trim( (string) $lp_id ) );
			if ( '' === $lp_id || $pp_id < 1 ) {
				continue;
			}
			$map[ $lp_id ] = $pp_id;
			if ( ctype_digit( $lp_id ) ) {
				$map[ (int) $lp_id ] = $pp_id;
			}
		}
		return $map;
	}
}
