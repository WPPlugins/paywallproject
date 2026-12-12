<?php
/**
 * Uninstall handler for PaywallProject.
 *
 * Removes capabilities and (optionally) drops custom tables when the publisher
 * confirms the destructive uninstall in Tools.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value, WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Uninstall drops plugin-owned tables only when the stored option requests it.

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

$autoload = __DIR__ . '/vendor/autoload.php';
if ( is_readable( $autoload ) ) {
	require_once $autoload;
} else {
	require_once __DIR__ . '/src/Database/TableRegistry.php';
	require_once __DIR__ . '/src/Gateways/Stripe/PlatformConnection.php';
	require_once __DIR__ . '/src/Gateways/Stripe/ConnectService.php';
	require_once __DIR__ . '/src/Support/Capabilities.php';
}

\PaywallProjectAccess\Support\Capabilities::remove_all();

// Revoke each hub credential before removing its local record. If the hub is
// unavailable, keep that record so a reinstall or support intervention can
// still identify and revoke it. Deleting the only copy after a failed request
// would leave an active bearer credential at the hub with no recovery path on
// this site.
foreach ( array( 'live', 'test' ) as $ppaccess_mode ) {
	$ppaccess_connection = \PaywallProjectAccess\Gateways\Stripe\PlatformConnection::for_mode( $ppaccess_mode );
	if (
		$ppaccess_connection instanceof \PaywallProjectAccess\Gateways\Stripe\PlatformConnection
		&& \PaywallProjectAccess\Gateways\Stripe\ConnectService::revoke( $ppaccess_connection )
	) {
		\PaywallProjectAccess\Gateways\Stripe\PlatformConnection::forget( $ppaccess_mode );
	}
}
if ( empty( get_option( 'ppaccess_stripe_platform_connection', array() ) ) ) {
	delete_option( 'ppaccess_stripe_platform_connection' );
}
delete_option( 'ppaccess_activation_pending' );
delete_transient( 'ppaccess_connect_rate_checked' );
delete_transient( 'ppaccess_connect_quoted_rate' );

$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'ppaccess_mcp_write_' ) . '%' ) );

$drop_tables = get_option( 'ppaccess_drop_tables_on_uninstall', false );
if ( $drop_tables ) {
	foreach ( \PaywallProjectAccess\Database\TableRegistry::names() as $table ) {
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . $table ) );
	}
	delete_option( 'ppaccess_settings' );
	delete_option( 'ppaccess_db_version' );
	delete_option( 'ppaccess_db_migrating' );
	delete_option( 'ppaccess_drop_tables_on_uninstall' );
	delete_option( 'ppaccess_export_templates' );
	delete_option( 'ppaccess_export_email_sent' );
	delete_option( 'ppaccess_export_email_tries' );
	delete_option( 'ppaccess_mailing_list_templates' );
	delete_option( 'ppaccess_legacy_print_cleanup' );
	delete_option( 'ppaccess_addon_level_ids' );
	delete_option( 'ppaccess_extras_on_sale' );
	delete_option( 'ppaccess_mailing_list_picks' );
	delete_option( 'ppaccess_givebutter_backfill' );
	delete_option( 'ppaccess_lgl_backfill' );
}
