<?php
/**
 * Removes what the dropped print features of early 4.1.1 test builds left.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Support;

/**
 * Test builds of the print features (never released) scheduled two hourly
 * cron events and stored an on/off switch. Nothing handles those events any
 * more, so they would run forever with no listener. This runs once per site.
 *
 * Their saved export templates are kept: ExportTemplates reads them.
 */
final class LegacyPrintCleanup {

	public const DONE_OPTION = 'ppaccess_legacy_print_cleanup';

	public const CRON_HOOKS = array( 'ppaccess_cron_mailing_lists', 'ppaccess_cron_delivery_holds' );

	public const OPTIONS = array( 'ppaccess_print_features' );

	/**
	 * Hook the one-time cleanup.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'init', array( self::class, 'maybe_run' ) );
	}

	/**
	 * Run the cleanup unless it already ran.
	 *
	 * @return void
	 */
	public static function maybe_run(): void {
		if ( '1' === (string) get_option( self::DONE_OPTION, '' ) ) {
			return;
		}
		self::run();
		update_option( self::DONE_OPTION, '1', true );
	}

	/**
	 * Clear the legacy cron events and options.
	 *
	 * @return void
	 */
	public static function run(): void {
		foreach ( self::CRON_HOOKS as $hook ) {
			wp_clear_scheduled_hook( $hook );
		}
		foreach ( self::OPTIONS as $option ) {
			delete_option( $option );
		}
	}
}
