<?php
/**
 * AJAX handler for the one-click MCP setup.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

use PaywallProjectAccess\Admin\Mcp\McpAdapterInstaller;
use PaywallProjectAccess\Admin\Mcp\McpClientSnippets;
use PaywallProjectAccess\Admin\Mcp\McpConnections;
use PaywallProjectAccess\Admin\Mcp\McpConnectionTester;
use PaywallProjectAccess\Admin\Pages\McpSettingsPanel;
use PaywallProjectAccess\Container;
use PaywallProjectAccess\Support\Capabilities;

/**
 * Install the Adapter, connect, revoke, and test. Connecting returns the new
 * Application Password once, inside the client snippets; nothing here logs
 * or stores it.
 *
 * @package PaywallProjectAccess
 */
final class McpSetupHandler {

	/**
	 * Nonce action shared with the localized admin script.
	 *
	 * @var string
	 */
	public const NONCE = 'ppaccess_mcp_setup';

	/**
	 * Constructor.
	 *
	 * @param Container $container DI container.
	 */
	public function __construct( private readonly Container $container ) {}

	/**
	 * Register the wp_ajax actions.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'wp_ajax_ppaccess_mcp_install', array( $this, 'handle_install' ) );
		add_action( 'wp_ajax_ppaccess_mcp_connect', array( $this, 'handle_connect' ) );
		add_action( 'wp_ajax_ppaccess_mcp_revoke', array( $this, 'handle_revoke' ) );
		add_action( 'wp_ajax_ppaccess_mcp_test', array( $this, 'handle_test' ) );
	}

	/**
	 * Install and activate the MCP Adapter.
	 *
	 * @return void
	 */
	public function handle_install(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			wp_send_json_error( array( 'message' => __( 'Your account cannot install or activate plugins. Ask a site administrator to install the MCP Adapter.', 'paywallproject' ) ), 403 );
		}
		check_ajax_referer( self::NONCE, 'nonce' );

		$result = ( new McpAdapterInstaller() )->install_and_activate();
		if ( is_wp_error( $result ) ) {
			wp_send_json_error(
				array(
					'message'   => $result->get_error_message(),
					'manualUrl' => McpAdapterInstaller::MANUAL_URL,
				),
				400
			);
		}
		wp_send_json_success( array( 'message' => __( 'The MCP Adapter is installed and active.', 'paywallproject' ) ) );
	}

	/**
	 * Create an Application Password and return every client's setup with it.
	 *
	 * @return void
	 */
	public function handle_connect(): void {
		$this->authorize();

		$client = isset( $_POST['client'] ) && is_scalar( $_POST['client'] ) ? sanitize_key( wp_unslash( (string) $_POST['client'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in authorize().
		if ( ! isset( McpConnections::CLIENTS[ $client ] ) ) {
			$client = 'other';
		}
		$user        = wp_get_current_user();
		$connections = new McpConnections();
		$created     = $connections->create( $user, $client );
		if ( is_wp_error( $created ) ) {
			wp_send_json_error( array( 'message' => $created->get_error_message() ), 400 );
		}

		$snippets = new McpClientSnippets( $this->panel()->endpoint(), (string) $user->user_login, $created['password'] );
		wp_send_json_success(
			array(
				'uuid'        => $created['uuid'],
				'name'        => $created['name'],
				'login'       => (string) $user->user_login,
				'password'    => $created['password'],
				'snippets'    => $snippets->all(),
				'connections' => $connections->list( (int) $user->ID ),
			)
		);
	}

	/**
	 * Revoke one of the current user's connections.
	 *
	 * @return void
	 */
	public function handle_revoke(): void {
		$this->authorize();

		$user        = wp_get_current_user();
		$connections = new McpConnections();
		$revoked     = $connections->revoke( (int) $user->ID, $this->posted_uuid() );
		if ( is_wp_error( $revoked ) ) {
			wp_send_json_error( array( 'message' => $revoked->get_error_message() ), 400 );
		}
		wp_send_json_success( array( 'connections' => $connections->list( (int) $user->ID ) ) );
	}

	/**
	 * Test a connection the browser just received.
	 *
	 * @return void
	 */
	public function handle_test(): void {
		$this->authorize();

		$user = wp_get_current_user();
		$uuid = $this->posted_uuid();
		// Application Passwords are letters and digits; the display adds spaces.
		$password = isset( $_POST['password'] ) && is_scalar( $_POST['password'] ) ? (string) preg_replace( '/[^A-Za-z0-9]/', '', wp_unslash( (string) $_POST['password'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Verified in authorize(); the regex keeps only password characters.
		if ( '' === $password || ! ( new McpConnections() )->owns( (int) $user->ID, $uuid ) ) {
			wp_send_json_error( array( 'message' => __( 'Click Connect first. WordPress shows a new password only once, so a test needs a fresh connection.', 'paywallproject' ) ), 400 );
		}

		$result = ( new McpConnectionTester( $this->panel()->endpoint() ) )->test( (string) $user->user_login, $password );
		wp_send_json_success( $result );
	}

	/**
	 * Same rule as the MCP transport: any PaywallProject capability, plus a valid nonce.
	 *
	 * @return void
	 */
	private function authorize(): void {
		if ( ! Capabilities::current_user_has_any() ) {
			wp_send_json_error( array( 'message' => __( 'Your account has no PaywallProject permissions.', 'paywallproject' ) ), 403 );
		}
		check_ajax_referer( self::NONCE, 'nonce' );
	}

	/**
	 * The posted connection UUID.
	 */
	private function posted_uuid(): string {
		return isset( $_POST['uuid'] ) && is_scalar( $_POST['uuid'] ) ? sanitize_key( wp_unslash( (string) $_POST['uuid'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in authorize().
	}

	/**
	 * The settings panel, for the endpoint URL.
	 */
	private function panel(): McpSettingsPanel {
		return new McpSettingsPanel( $this->container );
	}
}
