<?php
/**
 * Registers PaywallProject abilities and the MCP server.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Abilities;

use PaywallProjectAccess\Container;

/**
 * Feature-detects the Abilities API, then registers the category, every
 * ability, and the MCP server on their hooks.
 *
 * @package PaywallProjectAccess
 */
final class AbilitiesModule {

	/**
	 * Classes that each return a list of definitions.
	 *
	 * @var list<class-string>
	 */
	private const SOURCES = array(
		SubscriberAbilities::class,
		TransactionAbilities::class,
		ToolsAbilities::class,
		ExportAbilities::class,
		SubscriptionAbilities::class,
		LevelAbilities::class,
		CouponAbilities::class,
		GiftAbilities::class,
		ExtraAbilities::class,
		GroupAbilities::class,
		ContentAbilities::class,
		SettingsAbilities::class,
		EmailAbilities::class,
		InsightAbilities::class,
		SupportActionAbilities::class,
		PlanAbilities::class,
		ImportAbilities::class,
	);

	/**
	 * Constructor.
	 *
	 * @param Container $container DI container.
	 */
	public function __construct( private readonly Container $container ) {}

	/**
	 * Hook the category, the abilities, and the server.
	 */
	public function register(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}
		add_action( 'wp_abilities_api_categories_init', array( $this, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( $this, 'register_abilities' ) );
		add_action( 'mcp_adapter_init', array( $this, 'register_server' ) );
	}

	/**
	 * Every ability this plugin defines.
	 *
	 * @return list<AbilityDefinition>
	 */
	public function definitions(): array {
		$definitions = array();
		foreach ( self::SOURCES as $source ) {
			foreach ( $source::definitions( $this->container ) as $definition ) {
				$definitions[] = $definition;
			}
		}
		return $definitions;
	}

	/**
	 * Register the `paywallproject` category.
	 */
	public function register_category(): void {
		wp_register_ability_category(
			AbilityDefinition::CATEGORY,
			array(
				'label'       => __( 'PaywallProject', 'paywallproject' ),
				'description' => __( 'Support operations for PaywallProject subscribers, subscriptions, and billing.', 'paywallproject' ),
			)
		);
	}

	/**
	 * Register every ability.
	 */
	public function register_abilities(): void {
		foreach ( $this->definitions() as $definition ) {
			wp_register_ability( $definition->full_name(), $definition->args() );
		}
	}

	/**
	 * Register the `paywallproject` MCP server.
	 *
	 * @param object $adapter The MCP Adapter instance.
	 */
	public function register_server( object $adapter ): void {
		McpServer::create( $adapter, array_map( static fn( AbilityDefinition $d ) => $d->full_name(), $this->definitions() ) );
	}
}
