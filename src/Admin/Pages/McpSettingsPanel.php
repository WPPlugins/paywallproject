<?php
/**
 * The AI and MCP settings tab: status, one-click setup, and the bundled guide.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\Pages;

use PaywallProjectAccess\Abilities\AbilitiesModule;
use PaywallProjectAccess\Abilities\McpServer;
use PaywallProjectAccess\Admin\FormHandlers\McpSetupHandler;
use PaywallProjectAccess\Admin\Mcp\McpAdapterInstaller;
use PaywallProjectAccess\Admin\Mcp\McpClientSnippets;
use PaywallProjectAccess\Admin\Mcp\McpConnections;
use PaywallProjectAccess\Container;
use PaywallProjectAccess\Support\Capabilities;

/**
 * Reports whether the MCP server can run on this site, and how to connect.
 *
 * @package PaywallProjectAccess\Admin\Pages
 */
final class McpSettingsPanel {

	public const MINIMUM_WORDPRESS = '6.9';

	/**
	 * Constructor.
	 *
	 * @param Container $container DI container.
	 */
	public function __construct( private readonly Container $container ) {}

	/**
	 * The three prerequisite checks, each with a label, a pass flag, and what to do.
	 *
	 * @return list<array{label:string,ok:bool,detail:string}>
	 */
	public function checks(): array {
		$wp_version     = get_bloginfo( 'version' );
		$abilities_api  = function_exists( 'wp_register_ability' );
		$adapter_active = McpAdapterInstaller::is_active();
		$app_passwords  = wp_is_application_passwords_available();
		return array(
			array(
				'label'  => __( 'WordPress version', 'paywallproject' ),
				'ok'     => $abilities_api,
				'detail' => $abilities_api
					/* translators: %s: WordPress version. */
					? sprintf( __( 'WordPress %s has the Abilities API.', 'paywallproject' ), $wp_version )
					/* translators: 1: minimum WordPress version, 2: WordPress version. */
					: sprintf( __( 'MCP needs WordPress %1$s or newer. This site runs %2$s.', 'paywallproject' ), self::MINIMUM_WORDPRESS, $wp_version ),
			),
			array(
				'label'  => __( 'MCP Adapter plugin', 'paywallproject' ),
				'ok'     => $adapter_active,
				'detail' => $adapter_active
					/* translators: %s: MCP Adapter version. */
					? sprintf( __( 'MCP Adapter %s is active.', 'paywallproject' ), McpAdapterInstaller::active_version() )
					: __( 'Not active yet. Step 1 below installs it.', 'paywallproject' ),
			),
			array(
				'label'  => __( 'Application Passwords', 'paywallproject' ),
				'ok'     => $app_passwords,
				'detail' => $app_passwords
					? __( 'Application Passwords are available. Each staff member connects with their own.', 'paywallproject' )
					: __( 'Application Passwords are off. They need HTTPS, and a security plugin or host setting can disable them. MCP clients cannot sign in without them.', 'paywallproject' ),
			),
		);
	}

	/**
	 * Whether every check passes.
	 */
	public function is_ready(): bool {
		foreach ( $this->checks() as $check ) {
			if ( ! $check['ok'] ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * The MCP endpoint URL.
	 */
	public function endpoint(): string {
		return rest_url( McpServer::ROUTE_NAMESPACE . '/' . McpServer::ROUTE );
	}

	/**
	 * Render the tab: a status checklist, then install, connect, and pick an app.
	 */
	public function render(): void {
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			return;
		}
		$ready = $this->is_ready();
		$user  = wp_get_current_user();
		?>
		<div class="ppaccess-card ppaccess-mcp" id="ppaccess-mcp-status">
			<h2><?php esc_html_e( 'AI and MCP', 'paywallproject' ); ?></h2>
			<p class="description"><?php esc_html_e( 'PaywallProject exposes its support operations as tools on a Model Context Protocol server. Connect Claude Code, Claude Desktop, Cursor, or another MCP client to this site in three steps.', 'paywallproject' ); ?></p>
			<p>
				<strong><?php esc_html_e( 'Status', 'paywallproject' ); ?></strong>
				<span class="ppaccess-status-badge ppaccess-status-<?php echo $ready ? 'active' : 'canceled'; ?>" style="margin-left:6px"><?php echo $ready ? esc_html__( 'Ready', 'paywallproject' ) : esc_html__( 'Not ready', 'paywallproject' ); ?></span>
			</p>
			<ul class="ppaccess-mcp-checklist">
			<?php foreach ( $this->checks() as $check ) : ?>
				<li class="<?php echo $check['ok'] ? 'is-ok' : 'is-missing'; ?>">
					<span class="ppaccess-mcp-check" aria-hidden="true"><?php echo $check['ok'] ? '&#10003;' : '&#10007;'; ?></span>
					<strong><?php echo esc_html( $check['label'] ); ?></strong>
					<span><?php echo esc_html( $check['detail'] ); ?></span>
				</li>
			<?php endforeach; ?>
			</ul>
			<p><?php esc_html_e( 'Prefer to set things up by hand, or need the details?', 'paywallproject' ); ?> <a href="#ppaccess-mcp-guide"><?php esc_html_e( 'Follow the MCP connection guide', 'paywallproject' ); ?></a></p>
			<?php if ( McpAdapterInstaller::is_newer_than_tested() ) : ?>
				<p class="ppaccess-mcp-note" data-ppaccess-mcp-version-note>
					<?php
					/* translators: 1: installed MCP Adapter version, 2: tested version. */
					echo esc_html( sprintf( __( 'MCP Adapter %1$s is newer than the version PaywallProject was tested with (%2$s). It should work; if a client cannot connect, tell us which version you run.', 'paywallproject' ), McpAdapterInstaller::active_version(), McpAdapterInstaller::TESTED_VERSION ) );
					?>
				</p>
			<?php endif; ?>
		</div>
		<?php $this->render_install_step(); ?>
		<?php $this->render_connect_steps( $user, 2 ); ?>
		<div class="ppaccess-card">
			<details>
				<summary><strong><?php esc_html_e( 'Advanced: set up by hand', 'paywallproject' ); ?></strong></summary>
				<div class="ppaccess-form-row">
					<label><?php esc_html_e( 'Endpoint', 'paywallproject' ); ?></label>
					<div><code><?php echo esc_html( $this->endpoint() ); ?></code></div>
				</div>
				<div class="ppaccess-form-row">
					<label><?php esc_html_e( 'Application Password', 'paywallproject' ); ?></label>
					<div>
						<a class="button" href="<?php echo esc_url( admin_url( 'profile.php#application-passwords-section' ) ); ?>"><?php esc_html_e( 'Create an Application Password', 'paywallproject' ); ?></a>
						<p class="description"><?php esc_html_e( 'Create one on your own profile, name it after the client, and revoke it there when you stop using that client.', 'paywallproject' ); ?></p>
					</div>
				</div>
				<div class="ppaccess-form-row">
					<label><?php esc_html_e( 'Claude Code', 'paywallproject' ); ?></label>
					<div>
						<pre class="ppaccess-mcp-pre"><?php echo esc_html( $this->claude_snippet( (string) $user->user_login ) ); ?></pre>
						<p class="description"><?php esc_html_e( 'Replace the password with the Application Password you created. Other clients take the same URL and a Basic Authorization header.', 'paywallproject' ); ?></p>
					</div>
				</div>
				<div class="ppaccess-form-row">
					<label><?php esc_html_e( 'Tools', 'paywallproject' ); ?></label>
					<div>
						<ul style="margin:0">
						<?php foreach ( $this->container->get( AbilitiesModule::class )->definitions() as $definition ) : ?>
							<li><code><?php echo esc_html( str_replace( '/', '-', $definition->full_name() ) ); ?></code> <?php echo esc_html( $definition->description ); ?></li>
						<?php endforeach; ?>
						</ul>
					</div>
				</div>
			</details>
		</div>
		<div class="ppaccess-card" id="ppaccess-mcp-guide">
			<details open>
				<summary><?php esc_html_e( 'MCP connection guide', 'paywallproject' ); ?></summary>
				<?php
				$guide_path = dirname( __DIR__, 3 ) . '/docs/mcp.md';
				$guide      = is_readable( $guide_path ) ? file_get_contents( $guide_path ) : __( 'The bundled MCP guide is unavailable. Reinstall the plugin to restore it.', 'paywallproject' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- This is a fixed bundled local file, not a remote URL.
				echo wp_kses_post( self::guide_html( self::with_translated_title( (string) $guide ) ) );
				?>
			</details>
		</div>
		<?php
	}

	/**
	 * Whether the profile screen shows the connect steps to this user: staff
	 * with a PaywallProject capability but no PaywallProject screens.
	 */
	public static function shows_on_profile(): bool {
		return ! current_user_can( Capabilities::MANAGE ) && Capabilities::current_user_has_any();
	}

	/**
	 * Render the connect steps on the user's own profile, for support staff.
	 *
	 * @param \WP_User $user Profile being edited; always the current user on show_user_profile.
	 */
	public function render_profile_section( \WP_User $user ): void {
		if ( ! self::shows_on_profile() || get_current_user_id() !== (int) $user->ID ) {
			return;
		}
		?>
		<h2 id="ppaccess-mcp-profile"><?php esc_html_e( 'PaywallProject MCP', 'paywallproject' ); ?></h2>
		<div class="ppaccess-mcp ppaccess-mcp--profile">
			<?php if ( ! $this->is_ready() ) : ?>
				<p class="ppaccess-mcp-note"><?php esc_html_e( 'MCP is not set up on this site yet. Ask an administrator to open PaywallProject → Settings → AI and MCP.', 'paywallproject' ); ?></p>
			<?php endif; ?>
			<?php $this->render_connect_steps( $user, 1 ); ?>
		</div>
		<?php
	}

	/**
	 * Data for the setup script.
	 *
	 * @return array<string,mixed>
	 */
	public static function script_config(): array {
		return array(
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( McpSetupHandler::NONCE ),
			'i18n'    => array(
				'working'      => __( 'Working…', 'paywallproject' ),
				'copied'       => __( 'Copied', 'paywallproject' ),
				'copy'         => __( 'Copy', 'paywallproject' ),
				'revoke'       => __( 'Revoke', 'paywallproject' ),
				'confirm'      => __( 'Revoke this connection? Any client using it stops working at once.', 'paywallproject' ),
				'never'        => __( 'Never used', 'paywallproject' ),
				'lastUsed'     => __( 'Last used', 'paywallproject' ),
				'none'         => __( 'No connections yet.', 'paywallproject' ),
				'failed'       => __( 'The request failed. Reload the page and try again.', 'paywallproject' ),
				'installed'    => __( 'Installed. Reloading…', 'paywallproject' ),
				'manual'       => __( 'Install it by hand from WordPress.org', 'paywallproject' ),
				'testRevoked'  => __( 'This connection was revoked. Click Connect to create a new one.', 'paywallproject' ),
				'downloadName' => 'claude_desktop_config.json',
			),
		);
	}

	/**
	 * Step 1: the MCP Adapter.
	 */
	private function render_install_step(): void {
		$active    = McpAdapterInstaller::is_active();
		$wp_ok     = function_exists( 'wp_register_ability' );
		$installed = McpAdapterInstaller::is_installed();
		$blocker   = $active || ! $wp_ok ? null : McpAdapterInstaller::blocker( $installed );
		?>
		<div class="ppaccess-card ppaccess-mcp" id="ppaccess-mcp-install">
			<h2><span class="ppaccess-mcp-step">1</span><?php esc_html_e( 'Install the MCP Adapter', 'paywallproject' ); ?></h2>
			<?php if ( $active ) : ?>
				<p class="ppaccess-mcp-done">&#10003;
				<?php
				/* translators: %s: MCP Adapter version. */
				echo esc_html( sprintf( __( 'MCP Adapter %s is active. Nothing to do here.', 'paywallproject' ), McpAdapterInstaller::active_version() ) );
				?>
				</p>
			<?php elseif ( ! $wp_ok ) : ?>
				<p class="ppaccess-mcp-error">
				<?php
				/* translators: %s: minimum WordPress version. */
				echo esc_html( sprintf( __( 'Update WordPress to %s or newer first. The MCP Adapter does not run on older versions.', 'paywallproject' ), self::MINIMUM_WORDPRESS ) );
				?>
				</p>
			<?php elseif ( null !== $blocker ) : ?>
				<p class="ppaccess-mcp-error"><?php echo esc_html( $blocker->get_error_message() ); ?></p>
				<p><a href="<?php echo esc_url( McpAdapterInstaller::MANUAL_URL ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Install it by hand from WordPress.org', 'paywallproject' ); ?></a></p>
			<?php else : ?>
				<p class="description"><?php esc_html_e( 'The free MCP Adapter plugin from WordPress.org serves the PaywallProject tools over HTTP.', 'paywallproject' ); ?></p>
				<p>
					<button type="button" class="ppaccess-button" data-ppaccess-mcp-install>
						<?php echo $installed ? esc_html__( 'Activate MCP Adapter', 'paywallproject' ) : esc_html__( 'Install MCP Adapter', 'paywallproject' ); ?>
					</button>
				</p>
				<p class="ppaccess-mcp-result" data-ppaccess-mcp-install-result role="status" aria-live="polite"></p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Steps to connect, pick an app, and test, numbered from $first.
	 *
	 * @param \WP_User $user  The user connecting.
	 * @param int      $first Number of the connect step.
	 */
	private function render_connect_steps( \WP_User $user, int $first ): void {
		$connections   = ( new McpConnections() )->list( (int) $user->ID );
		$app_passwords = wp_is_application_passwords_available();
		?>
		<div class="ppaccess-card ppaccess-mcp" id="ppaccess-mcp-connect">
			<h2><span class="ppaccess-mcp-step"><?php echo (int) $first; ?></span><?php esc_html_e( 'Connect', 'paywallproject' ); ?></h2>
			<p class="description">
			<?php
			printf(
				/* translators: 1: user login, 2: support role name. */
				esc_html__( 'Connect creates an Application Password for %1$s. Your AI client then acts as you, with your permissions: it can do what your account can do, and nothing more. For staff, give each person their own account with the %2$s role; they sign in and connect from their own Profile page.', 'paywallproject' ),
				'<strong>' . esc_html( (string) $user->user_login ) . '</strong>',
				'<code>' . esc_html( Capabilities::SUPPORT_ROLE ) . '</code>'
			);
			?>
			</p>
			<?php if ( ! $app_passwords ) : ?>
				<p class="ppaccess-mcp-error"><?php esc_html_e( 'Application Passwords are off on this site, so Connect cannot create one. They need HTTPS, and a host setting or security plugin can disable them.', 'paywallproject' ); ?></p>
			<?php else : ?>
				<p class="ppaccess-mcp-connect-row">
					<label for="ppaccess-mcp-client"><?php esc_html_e( 'App', 'paywallproject' ); ?></label>
					<select id="ppaccess-mcp-client" data-ppaccess-mcp-client>
						<?php foreach ( McpConnections::CLIENTS as $slug => $label ) : ?>
							<option value="<?php echo esc_attr( $slug ); ?>"><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
					<button type="button" class="ppaccess-button" data-ppaccess-mcp-connect><?php esc_html_e( 'Connect', 'paywallproject' ); ?></button>
				</p>
				<p class="ppaccess-mcp-result" data-ppaccess-mcp-connect-result role="status" aria-live="polite"></p>
			<?php endif; ?>
			<h3><?php esc_html_e( 'Your connections', 'paywallproject' ); ?></h3>
			<table class="widefat striped ppaccess-mcp-connections" data-ppaccess-mcp-connections>
				<tbody>
				<?php if ( ! $connections ) : ?>
					<tr class="ppaccess-mcp-empty"><td colspan="3"><?php esc_html_e( 'No connections yet.', 'paywallproject' ); ?></td></tr>
				<?php endif; ?>
				<?php foreach ( $connections as $connection ) : ?>
					<tr data-uuid="<?php echo esc_attr( $connection['uuid'] ); ?>">
						<td><?php echo esc_html( $connection['name'] ); ?></td>
						<td><?php echo esc_html( null === $connection['last_used'] ? __( 'Never used', 'paywallproject' ) : __( 'Last used', 'paywallproject' ) . ' ' . wp_date( (string) get_option( 'date_format' ), $connection['last_used'] ) ); ?></td>
						<td style="text-align:right"><button type="button" class="ppaccess-button ppaccess-button--danger" data-ppaccess-mcp-revoke="<?php echo esc_attr( $connection['uuid'] ); ?>"><?php esc_html_e( 'Revoke', 'paywallproject' ); ?></button></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<div class="ppaccess-card ppaccess-mcp" id="ppaccess-mcp-clients">
			<h2><span class="ppaccess-mcp-step"><?php echo (int) ( $first + 1 ); ?></span><?php esc_html_e( 'Pick your app', 'paywallproject' ); ?></h2>
			<p class="description" data-ppaccess-mcp-waiting><?php esc_html_e( 'Click Connect above. Your ready-to-use setup for each app appears here.', 'paywallproject' ); ?></p>
			<div data-ppaccess-mcp-setup hidden>
				<p class="ppaccess-mcp-warning"><strong><?php esc_html_e( 'These snippets contain your password.', 'paywallproject' ); ?></strong> <?php esc_html_e( 'Do not share them, commit them, or paste them into a chat. This page shows the password once; reload and it is gone. Revoke the connection if it leaks.', 'paywallproject' ); ?></p>
				<div class="ppaccess-pill-tabs ppaccess-mcp-tabs" role="tablist">
					<?php
					$tabs = array(
						'claude-code'    => __( 'Claude Code', 'paywallproject' ),
						'cursor'         => __( 'Cursor', 'paywallproject' ),
						'claude-desktop' => __( 'Claude Desktop', 'paywallproject' ),
						'other'          => __( 'Other MCP clients', 'paywallproject' ),
					);
					foreach ( $tabs as $slug => $label ) :
						?>
						<button type="button" role="tab" id="ppaccess-mcp-tab-<?php echo esc_attr( $slug ); ?>" aria-controls="ppaccess-mcp-panel-<?php echo esc_attr( $slug ); ?>" data-ppaccess-mcp-tab="<?php echo esc_attr( $slug ); ?>"><?php echo esc_html( $label ); ?></button>
					<?php endforeach; ?>
				</div>
				<div class="ppaccess-mcp-panel" role="tabpanel" id="ppaccess-mcp-panel-claude-code" aria-labelledby="ppaccess-mcp-tab-claude-code" hidden>
					<p><?php esc_html_e( 'Run this once in a terminal. It adds the server for every project on this computer.', 'paywallproject' ); ?></p>
					<?php self::copy_block( 'claude_code' ); ?>
					<p class="description"><?php esc_html_e( 'Then run claude mcp list and check that paywallproject connects. Restart Claude Code if it was open.', 'paywallproject' ); ?></p>
				</div>
				<div class="ppaccess-mcp-panel" role="tabpanel" id="ppaccess-mcp-panel-cursor" aria-labelledby="ppaccess-mcp-tab-cursor" hidden>
					<p><a class="ppaccess-button" href="#" data-ppaccess-mcp-deeplink><?php esc_html_e( 'Add to Cursor', 'paywallproject' ); ?></a></p>
					<p class="description"><?php esc_html_e( 'The button opens Cursor and asks you to confirm. The link carries your password, so do not share it. If the button does nothing, paste this into ~/.cursor/mcp.json instead (merge it with any servers already there):', 'paywallproject' ); ?></p>
					<?php self::copy_block( 'cursor_json' ); ?>
				</div>
				<div class="ppaccess-mcp-panel" role="tabpanel" id="ppaccess-mcp-panel-claude-desktop" aria-labelledby="ppaccess-mcp-tab-claude-desktop" hidden>
					<p><?php esc_html_e( 'Claude Desktop reaches the site through a small bridge that runs with Node.js, so install Node.js first. In Claude Desktop, open Settings → Developer → Edit Config, and add this server to the mcpServers in claude_desktop_config.json. Then restart Claude Desktop.', 'paywallproject' ); ?></p>
					<p><button type="button" class="ppaccess-button ppaccess-button--secondary" data-ppaccess-mcp-download><?php esc_html_e( 'Download claude_desktop_config.json', 'paywallproject' ); ?></button></p>
					<?php self::copy_block( 'claude_desktop' ); ?>
					<p class="description"><?php esc_html_e( 'Use the downloaded file as is only if you have no other servers configured.', 'paywallproject' ); ?></p>
				</div>
				<div class="ppaccess-mcp-panel" role="tabpanel" id="ppaccess-mcp-panel-other" aria-labelledby="ppaccess-mcp-tab-other" hidden>
					<p><?php esc_html_e( 'Any client that speaks MCP over Streamable HTTP can connect with this URL and header.', 'paywallproject' ); ?></p>
					<p><strong><?php esc_html_e( 'URL', 'paywallproject' ); ?></strong></p>
					<?php self::copy_block( 'endpoint' ); ?>
					<p><strong><?php esc_html_e( 'Header', 'paywallproject' ); ?></strong></p>
					<?php self::copy_block( 'header' ); ?>
				</div>
				<h3><?php esc_html_e( 'Test the connection', 'paywallproject' ); ?></h3>
				<p class="description"><?php esc_html_e( 'This site calls its own MCP endpoint with the new password, the way your app will.', 'paywallproject' ); ?></p>
				<p><button type="button" class="ppaccess-button ppaccess-button--secondary" data-ppaccess-mcp-test><?php esc_html_e( 'Test connection', 'paywallproject' ); ?></button></p>
				<p class="ppaccess-mcp-result" data-ppaccess-mcp-test-result role="status" aria-live="polite"></p>
			</div>
		</div>
		<?php
	}

	/**
	 * A read-only snippet with a copy button. The script fills it in.
	 *
	 * @param string $key Snippet key from McpClientSnippets::all().
	 */
	private static function copy_block( string $key ): void {
		?>
		<div class="ppaccess-mcp-copy">
			<pre class="ppaccess-mcp-pre" data-ppaccess-mcp-snippet="<?php echo esc_attr( $key ); ?>"></pre>
			<button type="button" class="ppaccess-button ppaccess-button--secondary" data-ppaccess-mcp-copy="<?php echo esc_attr( $key ); ?>"><?php esc_html_e( 'Copy', 'paywallproject' ); ?></button>
		</div>
		<?php
	}

	/**
	 * The bundled guide with its opening heading in the site's language. The
	 * guide body is English-only, but its title shows as the card's heading,
	 * so it reads as untranslated on a Spanish site without this (#348).
	 *
	 * @param string $markdown Guide Markdown.
	 */
	public static function with_translated_title( string $markdown ): string {
		return (string) preg_replace( '/\A# [^\n]*/', '# ' . __( 'Connect your site to an MCP client', 'paywallproject' ), $markdown, 1 );
	}

	/**
	 * Format the bundled guide's headings, paragraphs, lists, and code blocks.
	 * Links remain escaped text. Raw HTML is never accepted.
	 *
	 * @param string $markdown Guide text.
	 */
	public static function guide_html( string $markdown ): string {
		$html     = '';
		$sections = preg_split( '/^\t?```[^\n]*\n/m', $markdown );
		foreach ( $sections as $index => $section ) {
			if ( 1 === $index % 2 ) {
				$html .= '<pre class="ppaccess-mcp-code"><code>' . esc_html( preg_replace( '/^\t/m', '', $section ) ) . '</code></pre>';
				continue;
			}
			foreach ( preg_split( '/\n\s*\n/', trim( $section ) ) as $block ) {
				if ( '' === $block ) {
					continue;
				}
				if ( preg_match( '/\A(#{1,6}) (.+)\z/s', $block, $heading ) ) {
					$tag   = 'h' . min( 6, strlen( $heading[1] ) + 1 );
					$html .= '<' . $tag . '>' . self::guide_inline_html( $heading[2] ) . '</' . $tag . '>';
				} elseif ( preg_match( '/\A(\d+\.|-) /', $block, $list ) ) {
					$ordered = '-' !== $list[1];
					$tag     = $ordered ? 'ol' : 'ul';
					$html   .= $ordered ? '<ol start="' . (int) $list[1] . '">' : '<ul>';
					foreach ( preg_split( '/\n(?=\d+\. |- )/', $block ) as $item ) {
						$html .= '<li>' . self::guide_inline_html( preg_replace( '/\A(?:\d+\.|-) /', '', $item ) ) . '</li>';
					}
					$html .= '</' . $tag . '>';
				} else {
					$html .= '<p>' . self::guide_inline_html( $block ) . '</p>';
				}
			}
		}
		return $html;
	}

	/**
	 * Escape prose and inline code independently before adding code tags.
	 *
	 * @param string $text Markdown text.
	 */
	private static function guide_inline_html( string $text ): string {
		$html = '';
		foreach ( preg_split( '/(`[^`]+`)/', $text, -1, PREG_SPLIT_DELIM_CAPTURE ) as $index => $part ) {
			$html .= 1 === $index % 2 ? '<code>' . esc_html( substr( $part, 1, -1 ) ) . '</code>' : esc_html( preg_replace( '/\[([^\]]+)\]\(([^)]+)\)/', '$1 ($2)', $part ) );
		}
		return $html;
	}

	/**
	 * The `claude mcp add` command for the given login.
	 *
	 * @param string $login WordPress login of the connecting user.
	 */
	public function claude_snippet( string $login ): string {
		return sprintf(
			"claude mcp add --transport http paywallproject %s \\\n  --header \"Authorization: Basic $(printf '%%s' %s | base64)\"",
			McpClientSnippets::shell_quote( $this->endpoint() ),
			McpClientSnippets::shell_quote( $login . ':APPLICATION-PASSWORD' )
		);
	}
}
