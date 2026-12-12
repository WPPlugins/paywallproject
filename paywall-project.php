<?php
/**
 * Plugin Name:       PaywallProject
 * Description:       All-in-one paywall and subscription plugin for news publishers and magazines.
 * Version:           4.10.0
 * Requires at least: 6.5
 * Requires PHP:      8.1
 * Author:            PaywallProject
 * Author URI:        https://paywallproject.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       paywallproject
 * Domain Path:       /languages
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

// Another copy of this plugin, in a different folder, has already loaded in
// this request (for example the wordpress.org "paywallproject" build next to
// the self-hosted "paywall-project" one). Its constants, classes and hooks are
// the ones in memory, so loading this copy as well would only redefine them.
// Leave it to the first copy and tell the administrator.
if ( defined( 'PPACCESS_PLUGIN_FILE' ) ) {
	add_action(
		'admin_notices',
		static function (): void {
			if ( ! current_user_can( 'activate_plugins' ) ) {
				return;
			}
			printf(
				'<div class="notice notice-error"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: %s: plugin file of the copy that is running, relative to the plugins folder. */
						__( 'Two copies of PaywallProject are active. Only %s is running; deactivate the other copy on the Plugins screen.', 'paywallproject' ),
						plugin_basename( PPACCESS_PLUGIN_FILE )
					)
				)
			);
		}
	);
	return;
}


define( 'PPACCESS_VERSION', '4.10.0' );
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

require_once PPACCESS_PLUGIN_DIR . 'src/functions.php';

register_activation_hook( __FILE__, array( \PaywallProjectAccess\Plugin::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( \PaywallProjectAccess\Plugin::class, 'deactivate' ) );

add_action(
	'plugins_loaded',
	static function (): void {
		\PaywallProjectAccess\Plugin::instance()->boot();
	},
	10
);
