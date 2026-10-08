<?php
/**
 * Plugin Name:       PaywallProject
 * Description:       All-in-one paywall and subscription plugin for news publishers and magazines.
 * Version:           3.1.0
 * Requires at least: 6.5
 * Requires PHP:      8.1
 * Author:            PaywallProject
 * Author URI:        https://paywallproject.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       paywallproject
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;


define( 'PPACCESS_VERSION', '3.1.0' );
define( 'PPACCESS_PLUGIN_FILE', __FILE__ );
define( 'PPACCESS_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'PPACCESS_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'PPACCESS_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );

if ( file_exists( PPACCESS_PLUGIN_DIR . 'vendor/autoload.php' ) ) {
	require_once PPACCESS_PLUGIN_DIR . 'vendor/autoload.php';
} else {
	spl_autoload_register(
		static function ( string $class_name ): void {
			$prefix = 'PaywallProjectAccess\\';
			if ( strpos( $class_name, $prefix ) !== 0 ) {
				return;
			}
			$relative = substr( $class_name, strlen( $prefix ) );
			$path     = PPACCESS_PLUGIN_DIR . 'src/' . str_replace( '\\', '/', $relative ) . '.php';
			if ( is_readable( $path ) ) {
				require_once $path;
			}
		}
	);
}

register_activation_hook( __FILE__, array( \PaywallProjectAccess\Plugin::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( \PaywallProjectAccess\Plugin::class, 'deactivate' ) );

add_action(
	'plugins_loaded',
	static function (): void {
		\PaywallProjectAccess\Plugin::instance()->boot();
	},
	10
);
