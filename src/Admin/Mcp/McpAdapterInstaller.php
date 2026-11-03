<?php
/**
 * One-click install of the MCP Adapter plugin.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\Mcp;

use Plugin_Upgrader;
use WP_Ajax_Upgrader_Skin;
use WP_Error;

/**
 * Installs the MCP Adapter from WordPress.org and activates it, with the
 * same checks WordPress applies on its own Plugins screen.
 *
 * @package PaywallProjectAccess
 */
final class McpAdapterInstaller {

	public const SLUG = 'mcp-adapter';

	public const PLUGIN_FILE = 'mcp-adapter/mcp-adapter.php';

	/**
	 * The Adapter version this plugin and its guide were tested with.
	 */
	public const TESTED_VERSION = '0.7.1';

	public const MANUAL_URL = 'https://wordpress.org/plugins/mcp-adapter/';

	/**
	 * Whether the Adapter is loaded.
	 */
	public static function is_active(): bool {
		return defined( 'WP_MCP_VERSION' );
	}

	/**
	 * The active Adapter version, or '' when it is not loaded.
	 */
	public static function active_version(): string {
		return self::is_active() ? (string) WP_MCP_VERSION : '';
	}

	/**
	 * Whether the active Adapter is newer than the tested one.
	 */
	public static function is_newer_than_tested(): bool {
		return self::is_active() && version_compare( self::active_version(), self::TESTED_VERSION, '>' );
	}

	/**
	 * Why the current user cannot install or activate the Adapter here, or
	 * null when the button may run.
	 *
	 * @param bool $installed Whether the Adapter's files are already present.
	 */
	public static function blocker( bool $installed ): ?WP_Error {
		if ( is_multisite() && ! current_user_can( 'manage_network_plugins' ) ) {
			return new WP_Error( 'ppaccess_mcp_network', __( 'On a multisite network only a network administrator can install plugins. Ask them to install and activate the MCP Adapter.', 'paywallproject' ) );
		}
		if ( ! current_user_can( 'activate_plugins' ) || ( ! $installed && ! current_user_can( 'install_plugins' ) ) ) {
			return new WP_Error( 'ppaccess_mcp_install_cap', __( 'Your account cannot install or activate plugins. Ask a site administrator to install the MCP Adapter.', 'paywallproject' ) );
		}
		if ( ! $installed && ! wp_is_file_mod_allowed( 'ppaccess_mcp_adapter' ) ) {
			return new WP_Error( 'ppaccess_mcp_file_mods', __( 'This site does not allow plugin installs from wp-admin (DISALLOW_FILE_MODS is set). Install the MCP Adapter with your deployment process or WP-CLI, then reload this page.', 'paywallproject' ) );
		}
		return null;
	}

	/**
	 * Whether the Adapter's plugin file exists.
	 */
	public static function is_installed(): bool {
		return file_exists( WP_PLUGIN_DIR . '/' . self::PLUGIN_FILE );
	}

	/**
	 * Install the latest Adapter if needed, then activate it.
	 *
	 * @return true|WP_Error
	 */
	public function install_and_activate(): bool|WP_Error {
		$installed = self::is_installed();
		$blocker   = self::blocker( $installed );
		if ( $blocker ) {
			return $blocker;
		}
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		if ( ! $installed ) {
			$result = $this->install();
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}
		$activated = activate_plugin( self::PLUGIN_FILE );
		if ( is_wp_error( $activated ) ) {
			return new WP_Error(
				'ppaccess_mcp_activate',
				/* translators: %s: error message from WordPress. */
				sprintf( __( 'The MCP Adapter is installed but could not be activated: %s', 'paywallproject' ), $activated->get_error_message() )
			);
		}
		return true;
	}

	/**
	 * Download and unpack the Adapter from WordPress.org.
	 *
	 * @return true|WP_Error
	 */
	private function install(): bool|WP_Error {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';
		require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

		$api = plugins_api(
			'plugin_information',
			array(
				'slug'   => self::SLUG,
				'fields' => array( 'sections' => false ),
			)
		);
		if ( is_wp_error( $api ) ) {
			/* translators: %s: error message from WordPress.org. */
			return new WP_Error( 'ppaccess_mcp_api', sprintf( __( 'Could not reach WordPress.org to download the MCP Adapter: %s', 'paywallproject' ), $api->get_error_message() ) );
		}

		$skin     = new WP_Ajax_Upgrader_Skin();
		$upgrader = new Plugin_Upgrader( $skin );
		$result   = $upgrader->install( $api->download_link );

		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( is_wp_error( $skin->result ) ) {
			return $skin->result;
		}
		if ( $skin->get_errors()->has_errors() ) {
			return new WP_Error( 'ppaccess_mcp_install', $skin->get_error_messages() );
		}
		if ( ! $result ) {
			return new WP_Error( 'ppaccess_mcp_filesystem', __( 'WordPress could not write to the plugins folder without FTP credentials. Install the MCP Adapter from Plugins → Add New, or with WP-CLI.', 'paywallproject' ) );
		}
		return true;
	}
}
