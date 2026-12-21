<?php
/**
 * Admin menu registration.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin;

use PaywallProjectAccess\Admin\Pages\DashboardPage;
use PaywallProjectAccess\Admin\Pages\McpSettingsPanel;
use PaywallProjectAccess\Admin\Pages\OnboardingPage;
use PaywallProjectAccess\Admin\Pages\SubscriberDetailPage;
use PaywallProjectAccess\Admin\Pages\TransactionDetailPage;
use PaywallProjectAccess\Brand\Brand;
use PaywallProjectAccess\Container;
use PaywallProjectAccess\Support\Capabilities;
use PaywallProjectAccess\Support\HookArgs;

/**
 * Registers the plugin's WordPress admin menu and enqueues page assets.
 *
 * @package PaywallProjectAccess
 */
final class AdminMenu {

	public const SLUG = AdminPageRegistry::ROOT_SLUG;

	/**
	 * Map of WP hook suffix to page object for asset enqueueing.
	 *
	 * @var array<string, object>
	 */
	private array $page_map = array();

	/**
	 * Constructor.
	 *
	 * @param Container $container Service container.
	 */
	public function __construct( private readonly Container $container ) {}

	/**
	 * Registers admin_menu and admin_enqueue_scripts hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ), PHP_INT_MAX );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'in_admin_header', array( $this, 'suppress_third_party_notices' ), 1000 );
		add_action( 'admin_init', array( $this, 'redirect_legacy_insights_page' ) );
		add_action( 'show_user_profile', array( $this, 'render_profile_mcp' ) );
	}

	/**
	 * Support staff have no PaywallProject screens, so they connect an MCP
	 * client from their own profile.
	 *
	 * @param mixed $user Profile being shown (core passes a WP_User).
	 * @return void
	 */
	public function render_profile_mcp( mixed $user ): void {
		if ( ! $user instanceof \WP_User ) {
			return;
		}
		( new McpSettingsPanel( $this->container ) )->render_profile_section( $user );
	}

	/**
	 * Send the old Insights URL to Analytics.
	 *
	 * The page was renamed and its slug moved with it. Bookmarks, links pasted
	 * into Slack, and anything a publisher saved before the rename all point at
	 * ppaccess-insights, and without this they land on an empty "you do not have
	 * permission" screen rather than the page they wanted. Query args are
	 * preserved so a saved date range still applies.
	 *
	 * @return void
	 */
	public function redirect_legacy_insights_page(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page routing, no state change.
		if ( ! isset( $_GET['page'] ) || self::SLUG . '-insights' !== sanitize_key( wp_unslash( (string) $_GET['page'] ) ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page routing, no state change.
		$args         = map_deep( wp_unslash( (array) $_GET ), 'sanitize_text_field' );
		$args['page'] = self::SLUG . '-analytics';

		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * On our admin pages, strip every other plugin's notice hooks so the shell stays clean.
	 * We re-add our own ppaccess_* notices afterwards.
	 */
	public function suppress_third_party_notices(): void {
		if ( ! $this->is_plugin_page() ) {
			return;
		}
		remove_all_actions( 'admin_notices' );
		remove_all_actions( 'all_admin_notices' );
		remove_all_actions( 'user_admin_notices' );
		remove_all_actions( 'network_admin_notices' );

		// Restore one controlled entry point after third-party callbacks are gone.
		// PaywallProject notices register on this private hook, so they survive the
		// cleanup without preserving notices from every installed plugin.
		add_action( 'admin_notices', array( $this, 'render_plugin_notices' ) );
	}

	/**
	 * Render notices owned by PaywallProject.
	 *
	 * @return void
	 */
	public function render_plugin_notices(): void {
		do_action( 'ppaccess_admin_notices' );
	}

	/**
	 * Returns true when the current request is for one of this plugin's admin pages.
	 *
	 * @return bool
	 */
	private function is_plugin_page(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page routing, no state change.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( (string) $_GET['page'] ) ) : '';
		return '' !== $page && ( self::SLUG === $page || str_starts_with( $page, self::SLUG . '-' ) );
	}

	/**
	 * Show how many orders wait to be mailed beside Shipping in the menu.
	 * Sites that never sold an extra skip the query.
	 *
	 * @return void
	 */
	private function badge_shipping(): void {
		global $submenu;
		if ( ! isset( $submenu[ self::SLUG ] ) || ( ! \PaywallProjectAccess\Extras\ExtraRepository::any_on_sale() && '' === (string) get_option( \PaywallProjectAccess\Extras\ExtraRepository::ANY_OPTION, '' ) ) ) {
			return;
		}
		$count = $this->container->get( \PaywallProjectAccess\Extras\ExtraOrders::class )->to_ship_count();
		if ( $count <= 0 ) {
			return;
		}
		foreach ( $submenu[ self::SLUG ] as $index => $item ) {
			if ( self::SLUG . '-shipping' === ( $item[2] ?? '' ) ) {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Adding a count badge, as core does for comments and updates.
				$submenu[ self::SLUG ][ $index ][0] .= ' <span class="awaiting-mod">' . (int) $count . '</span>';
			}
		}
	}

	/**
	 * Registers the top-level menu page and all submenu pages with WordPress.
	 *
	 * @return void
	 */
	public function register_menu(): void {
		$cap = Capabilities::MANAGE;

		$menu_icon = Brand::menu_icon();

		add_menu_page(
			__( 'PaywallProject', 'paywallproject' ),
			__( 'PaywallProject', 'paywallproject' ),
			$cap,
			self::SLUG,
			array( $this->page( DashboardPage::class ), 'render' ),
			$menu_icon,
			999
		);

		foreach ( AdminPageRegistry::submenu_pages() as $submenu ) {
			$slug                    = $submenu['slug'];
			$label                   = $submenu['label'];
			$class                   = $submenu['class'];
			$page                    = $this->page( $class );
			$hook                    = add_submenu_page(
				self::SLUG,
				$label,
				$label,
				$cap,
				$slug,
				array( $page, 'render' )
			);
			$this->page_map[ $hook ] = $page;
			if ( $hook && method_exists( $page, 'on_load' ) ) {
				add_action( 'load-' . $hook, array( $page, 'on_load' ) );
			}
		}

		$this->badge_shipping();

		// Hidden admin pages.
		$detail = $this->page( SubscriberDetailPage::class );
		$hook   = add_submenu_page(
			'',
			__( 'Subscriber Detail', 'paywallproject' ),
			__( 'Subscriber Detail', 'paywallproject' ),
			$cap,
			self::SLUG . '-subscriber-detail',
			array( $detail, 'render' )
		);
		if ( $hook ) {
			$this->page_map[ $hook ] = $detail;
			$this->title_hidden_page( $hook, __( 'Subscriber Detail', 'paywallproject' ) );
		}

		$transaction_detail = $this->page( TransactionDetailPage::class );
		$hook               = add_submenu_page(
			'',
			__( 'Transaction', 'paywallproject' ),
			__( 'Transaction', 'paywallproject' ),
			$cap,
			self::SLUG . '-transaction-detail',
			array( $transaction_detail, 'render' )
		);
		if ( $hook ) {
			$this->page_map[ $hook ] = $transaction_detail;
			$this->title_hidden_page( $hook, __( 'Transaction', 'paywallproject' ) );
		}

		// Visible, not hidden behind a URL. A site set up months ago that is
		// missing one thing has no way to find a wizard nobody links to.
		$onboarding = $this->page( OnboardingPage::class );
		$hook       = add_submenu_page(
			self::SLUG,
			__( 'Setup', 'paywallproject' ),
			__( 'Setup', 'paywallproject' ),
			$cap,
			self::SLUG . '-onboarding',
			array( $onboarding, 'render' )
		);
		if ( $hook ) {
			$this->page_map[ $hook ] = $onboarding;
		}
	}

	/**
	 * Assets for the one-click MCP setup steps.
	 *
	 * @return void
	 */
	private function enqueue_mcp_setup(): void {
		wp_enqueue_style(
			'ppaccess-admin-mcp',
			PPACCESS_PLUGIN_URL . 'assets/admin/css/admin-mcp.css',
			array(),
			PPACCESS_VERSION
		);
		wp_enqueue_script(
			'ppaccess-admin-mcp',
			PPACCESS_PLUGIN_URL . 'assets/admin/js/admin-mcp.js',
			array(),
			PPACCESS_VERSION,
			true
		);
		wp_localize_script( 'ppaccess-admin-mcp', 'ppaccessMcp', McpSettingsPanel::script_config() );
	}

	/**
	 * Give a hidden page a browser title before the admin header prints it.
	 *
	 * A page registered without a parent is in no menu, so
	 * get_admin_page_title() finds nothing and leaves the global `$title`
	 * null. admin-header.php then passes it to strip_tags(), which PHP 8.1+
	 * reports as deprecated on every load of the page.
	 *
	 * @param string $hook  Hook suffix returned by add_submenu_page().
	 * @param string $label Title to show.
	 * @return void
	 */
	private function title_hidden_page( string $hook, string $label ): void {
		add_action(
			'load-' . $hook,
			static function () use ( $label ): void {
				self::prime_page_title( $label );
			}
		);
	}

	/**
	 * Set the global admin page title when WordPress has none.
	 *
	 * @param string $label Title to use.
	 * @return void
	 */
	public static function prime_page_title( string $label ): void {
		global $title;
		if ( ! is_string( $title ) || '' === $title ) {
			$title = $label; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Core reads this global for the page's <title>; hidden pages leave it null.
		}
	}

	/**
	 * Retrieves (or lazily registers) a page instance from the container.
	 *
	 * @param string $class_name Fully-qualified class name of the page.
	 * @return object
	 */
	private function page( string $class_name ): object {
		if ( ! $this->container->has( $class_name ) ) {
			$this->container->factory( $class_name, static fn( Container $c ) => new $class_name( $c ) );
		}
		return $this->container->get( $class_name );
	}

	/**
	 * Enqueues styles and scripts for this plugin's admin pages.
	 *
	 * @param mixed $hook Current admin page hook suffix (core passes a string).
	 * @return void
	 */
	public function enqueue_assets( mixed $hook = '' ): void {
		$hook = HookArgs::string( $hook );
		// Always enqueue menu icon CSS on admin pages.
		wp_add_inline_style(
			'wp-admin',
			'
			#toplevel_page_ppaccess .wp-menu-image img {
				width: 20px;
				height: 20px;
				object-fit: contain;
				padding: 6px 0;
			}
		'
		);

		if ( 'profile.php' === $hook && McpSettingsPanel::shows_on_profile() ) {
			$this->enqueue_mcp_setup();
			return;
		}

		if ( ! isset( $this->page_map[ $hook ] ) && ! str_contains( isset( $_GET['page'] ) ? sanitize_key( wp_unslash( (string) $_GET['page'] ) ) : '', self::SLUG ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page routing, no state change.
			return;
		}

		wp_enqueue_style(
			'ppaccess-admin-shell',
			PPACCESS_PLUGIN_URL . 'assets/admin/css/admin-shell.css',
			array(),
			PPACCESS_VERSION
		);
		$brand_colors = Brand::admin_colors_css();
		if ( '' !== $brand_colors ) {
			wp_add_inline_style( 'ppaccess-admin-shell', $brand_colors );
		}
		wp_enqueue_style(
			'ppaccess-admin-tables',
			PPACCESS_PLUGIN_URL . 'assets/admin/css/admin-tables.css',
			array( 'ppaccess-admin-shell' ),
			PPACCESS_VERSION
		);
		wp_enqueue_script(
			'ppaccess-admin-shell',
			PPACCESS_PLUGIN_URL . 'assets/admin/js/admin-shell.js',
			array(),
			PPACCESS_VERSION,
			true
		);
		wp_enqueue_script(
			'ppaccess-admin-conditional-fields',
			PPACCESS_PLUGIN_URL . 'assets/admin/js/admin-conditional-fields.js',
			array(),
			PPACCESS_VERSION,
			true
		);

		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( (string) $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page routing, no state change.
		if ( in_array( $page, array( self::SLUG . '-levels', self::SLUG . '-extras', self::SLUG . '-settings', self::SLUG . '-restrictions' ), true ) ) {
			wp_enqueue_script(
				'ppaccess-admin-access-rules',
				PPACCESS_PLUGIN_URL . 'assets/admin/js/admin-access-rules.js',
				array(),
				PPACCESS_VERSION,
				true
			);
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab routing, no state change.
		if ( self::SLUG . '-settings' === $page && isset( $_GET['tab'] ) && 'ai-mcp' === sanitize_key( wp_unslash( (string) $_GET['tab'] ) ) ) {
			$this->enqueue_mcp_setup();
		}
		if ( self::SLUG . '-levels' === $page ) {
			wp_enqueue_script(
				'ppaccess-admin-payment-type',
				PPACCESS_PLUGIN_URL . 'assets/admin/js/admin-payment-type.js',
				array(),
				PPACCESS_VERSION,
				true
			);
			wp_enqueue_script( 'jquery-ui-sortable' );
		}
		if ( self::SLUG . '-checkout' === $page ) {
			wp_enqueue_script(
				'ppaccess-admin-checkout',
				PPACCESS_PLUGIN_URL . 'assets/admin/js/admin-checkout.js',
				array(),
				PPACCESS_VERSION,
				true
			);
			// The checkout live preview reuses the frontend checkout component
			// classes (steps, payment choice, order summary) so it mirrors the
			// real storefront — load the same stylesheet visitors get.
			wp_enqueue_style(
				'ppaccess-frontend',
				PPACCESS_PLUGIN_URL . 'assets/frontend/css/paywall.css',
				array(),
				PPACCESS_VERSION
			);
		}

		// Paywall settings page needs the frontend stylesheet so the live preview
		// at the top of the page renders the active preset 1:1 with what
		// visitors see — same template, same CSS, same fade color.
		if ( self::SLUG . '-paywall' === $page ) {
			wp_enqueue_style(
				'ppaccess-frontend',
				PPACCESS_PLUGIN_URL . 'assets/frontend/css/paywall.css',
				array(),
				PPACCESS_VERSION
			);
		}

		// Dashboard + Insights charts are rendered by a local script.
		if ( in_array( $page, array( self::SLUG, self::SLUG . '-analytics' ), true ) ) {
			wp_enqueue_script(
				'ppaccess-admin-charts',
				PPACCESS_PLUGIN_URL . 'assets/admin/js/admin-charts.js',
				array( 'wp-i18n' ),
				PPACCESS_VERSION,
				true
			);
			\PaywallProjectAccess\Support\ScriptTranslations::attach( 'ppaccess-admin-charts' );
		}

		if ( self::SLUG . '-tools' === $page && \PaywallProjectAccess\Admin\Pages\ImportWizardPanel::requested() ) {
			wp_enqueue_style(
				'ppaccess-admin-import',
				PPACCESS_PLUGIN_URL . 'assets/admin/css/admin-import.css',
				array( 'ppaccess-admin-shell' ),
				PPACCESS_VERSION
			);
			wp_enqueue_script(
				'ppaccess-admin-import',
				PPACCESS_PLUGIN_URL . 'assets/admin/js/admin-import.js',
				array(),
				PPACCESS_VERSION,
				true
			);
			wp_localize_script(
				'ppaccess-admin-import',
				'ppaccessImport',
				\PaywallProjectAccess\Admin\Pages\ImportWizardPanel::script_config(
					$this->container->get( \PaywallProjectAccess\Subscriptions\LevelRepository::class )->all(),
					$this->container->get( \PaywallProjectAccess\Migration\Sources\ImportSources::class )->catalog( get_current_user_id() )
				)
			);
		}

		// Subscribers list (debounced realtime search) + detail page (quick-jump
		// autocomplete that hops straight to another subscriber).
		if ( in_array( $page, array( self::SLUG . '-subscribers', self::SLUG . '-subscriber-detail' ), true ) ) {
			wp_enqueue_style(
				'ppaccess-admin-subscribers',
				PPACCESS_PLUGIN_URL . 'assets/admin/css/admin-subscribers.css',
				array( 'ppaccess-admin-tables' ),
				PPACCESS_VERSION
			);
			wp_enqueue_script(
				'ppaccess-admin-subscribers',
				PPACCESS_PLUGIN_URL . 'assets/admin/js/admin-subscribers.js',
				array(),
				PPACCESS_VERSION,
				true
			);
			wp_localize_script(
				'ppaccess-admin-subscribers',
				'ppaccessSubscribers',
				array(
					'ajaxUrl'      => admin_url( 'admin-ajax.php' ),
					'nonce'        => wp_create_nonce( \PaywallProjectAccess\Admin\FormHandlers\SubscriberSearchHandler::NONCE ),
					'presetsNonce' => wp_create_nonce( \PaywallProjectAccess\Admin\FormHandlers\LevelPresetsHandler::NONCE ),
					'detailBase'   => admin_url( 'admin.php?page=' . self::SLUG . '-subscriber-detail&user=' ),
				)
			);
		}
	}
}
