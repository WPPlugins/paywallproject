<?php
/**
 * Level abilities.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Abilities;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are escaped at REST output boundaries.

use Closure;
use PaywallProjectAccess\ArticleGifts\ArticleGiftScope;
use PaywallProjectAccess\Container;
use PaywallProjectAccess\Domain\Level;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Subscriptions\LevelService;
use PaywallProjectAccess\Subscriptions\PlanChangeBilling;
use PaywallProjectAccess\Support\ActorContext;
use PaywallProjectAccess\Support\Capabilities;
use PaywallProjectAccess\Support\OperationException;
use Throwable;
use WP_Error;

/**
 * Read and write abilities about subscription levels.
 *
 * @package PaywallProjectAccess
 */
final class LevelAbilities {

	private const SUMMARY_FIELDS = array( 'id', 'slug', 'name', 'price', 'currency', 'interval', 'interval_count', 'recurring', 'trial_days', 'hidden_from_subscribe', 'group_accounts', 'article_gifts', 'offer_levels', 'offer_extras', 'addons_account_only', 'include_levels', 'position', 'status' );

	/**
	 * Definitions this class contributes.
	 *
	 * @param Container $container DI container, resolved lazily inside each callback.
	 * @return list<AbilityDefinition>
	 */
	public static function definitions( Container $container ): array {
		$level = array(
			'type'       => 'object',
			'properties' => array(
				'id'                  => array( 'type' => 'integer' ),
				'slug'                => array( 'type' => 'string' ),
				'name'                => array( 'type' => 'string' ),
				'price'               => array( 'type' => 'number' ),
				'currency'            => array( 'type' => 'string' ),
				'interval'            => array( 'type' => 'string' ),
				'status'              => array( 'type' => 'string' ),
				'article_gifts_scope' => array(
					'type' => 'string',
					'enum' => ArticleGiftScope::SCOPES,
				),
				'article_gifts_terms' => array(
					'type'  => 'array',
					'items' => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
				),
			),
		);
		return array(
			new AbilityDefinition(
				name: 'list-levels',
				label: __( 'List levels', 'paywallproject' ),
				description: __( 'List the subscription levels on the Levels screen, in screen order, with price, billing interval, and status. Prices are in major currency units.', 'paywallproject' ),
				capability: Capabilities::VIEW,
				input_schema: array(
					'type'                 => 'object',
					'properties'           => InsightAbilities::paging_schema(),
					'additionalProperties' => false,
				),
				output_schema: InsightAbilities::page_schema(),
				execute: static fn( array $input ): array => InsightAbilities::page_of(
					array_map(
						static fn( Level $l ): array => array_intersect_key( $l->to_array(), array_flip( self::SUMMARY_FIELDS ) ),
						// As on the Levels screen: the level behind an extra that opens content is managed in Extras.
						array_values( array_filter( $container->get( LevelRepository::class )->all(), static fn( Level $l ): bool => ! $l->addon ) )
					),
					$input
				),
				read_only: true,
				idempotent: true
			),
			new AbilityDefinition(
				name: 'get-level',
				label: __( 'Get level', 'paywallproject' ),
				description: __( 'Read one level by ID or slug with its full configuration: trial, access rules, group seats, article gifts and the categories they cover, checkout options, and Stripe product and price IDs.', 'paywallproject' ),
				capability: Capabilities::VIEW,
				input_schema: array(
					'type'                 => 'object',
					'properties'           => array(
						'level_id' => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'slug'     => array(
							'type'      => 'string',
							'minLength' => 1,
						),
					),
					'additionalProperties' => false,
				),
				output_schema: $level,
				execute: static function ( array $input ) use ( $container ): array|WP_Error {
					$levels = $container->get( LevelRepository::class );
					if ( ! empty( $input['level_id'] ) ) {
						$found = $levels->find( (int) $input['level_id'] );
					} else {
						$found = ! empty( $input['slug'] ) ? $levels->find_by_slug( (string) $input['slug'] ) : null;
					}
					if ( ! $found ) {
						return new WP_Error( 'level_not_found', __( 'No level matches the given level_id or slug.', 'paywallproject' ) );
					}
					return $found->to_array();
				},
				read_only: true,
				idempotent: true
			),
			new AbilityDefinition(
				name: 'save-level',
				label: __( 'Save level', 'paywallproject' ),
				description: __( 'Create a level, or change one when level_id is given. Fields you leave out keep their current value. Prices are in major currency units. A price, currency, or interval change creates a new Stripe price for new checkouts; existing subscribers stay on their old price, and their subscriptions are not changed. Access rules, surcharges, checkout fields, and other settings this tool does not cover keep their values; change them on the Levels screen.', 'paywallproject' ),
				capability: Capabilities::MANAGE_CATALOG,
				input_schema: array(
					'type'                 => 'object',
					'properties'           => array(
						'level_id'              => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'description' => __( 'Level to change. Leave out to create a level.', 'paywallproject' ),
						),
						'name'                  => array(
							'type'      => 'string',
							'minLength' => 1,
							'maxLength' => LevelService::NAME_MAX,
						),
						'slug'                  => array(
							'type'        => 'string',
							'maxLength'   => LevelService::SLUG_MAX,
							'description' => __( 'Only when creating. Made from the name when left out. A slug never changes after creation.', 'paywallproject' ),
						),
						'description'           => array( 'type' => 'string' ),
						'price'                 => array(
							'type'    => 'number',
							'minimum' => 0,
						),
						'currency'              => array(
							'type'    => 'string',
							'pattern' => '^[A-Za-z]{3}$',
						),
						'payment_type'          => array(
							'type' => 'string',
							'enum' => array( 'recurring', 'one_time', 'free' ),
						),
						'interval'              => array(
							'type' => 'string',
							'enum' => array( 'day', 'week', 'month', 'year' ),
						),
						'interval_count'        => array(
							'type'        => 'integer',
							'minimum'     => 0,
							'maximum'     => LevelService::COUNT_MAX,
							'description' => __( 'Billing intervals per charge for recurring levels. For one-time and free levels, how many intervals access lasts; 0 means it never ends.', 'paywallproject' ),
						),
						'trial_days'            => array(
							'type'    => 'integer',
							'minimum' => 0,
							'maximum' => LevelService::COUNT_MAX,
						),
						'hidden_from_subscribe' => array( 'type' => 'boolean' ),
						'plan_change_billing'   => array(
							'type'        => 'string',
							'enum'        => array( PlanChangeBilling::INHERIT, PlanChangeBilling::PRORATE, PlanChangeBilling::FULL_PRICE ),
							'description' => __( 'How a reader moving off this recurring level to another plan is billed: an empty string follows Settings, prorate charges the difference now, full_price charges the new plan in full with no credit.', 'paywallproject' ),
						),
						'offer_levels'          => array(
							'type'        => 'array',
							'items'       => array(
								'type'    => 'integer',
								'minimum' => 1,
							),
							'description' => __( 'Add-ons at checkout: ids of other levels a reader buying this one may add, each its own subscription at that level\'s own price. Replaces the whole list; an empty list offers none.', 'paywallproject' ),
						),
						'offer_extras'          => array(
							'type'        => 'array',
							'items'       => array(
								'type'    => 'integer',
								'minimum' => 1,
							),
							'description' => __( 'Add-ons at checkout: ids of products (list-extras) a reader buying this one may add. Replaces the whole list; an empty list offers none.', 'paywallproject' ),
						),
						'addons_account_only'   => array(
							'type'        => 'boolean',
							'description' => __( 'True offers this level\'s add-ons (offer_levels and offer_extras) in My Account only, not at checkout. False, the default, offers them in both places.', 'paywallproject' ),
						),
						'include_levels'        => array(
							'type'        => 'array',
							'items'       => array(
								'type'    => 'integer',
								'minimum' => 1,
							),
							'description' => __( 'Already includes: ids of other levels this one includes. Its readers get what those levels open, are never offered them as add-ons, and stop paying for them as add-ons when they move to this level. Replaces the whole list.', 'paywallproject' ),
						),
						'group_accounts'        => array( 'type' => 'boolean' ),
						'group_seats'           => array(
							'type'    => 'integer',
							'minimum' => 0,
							'maximum' => LevelService::COUNT_MAX,
						),
						'article_gifts'         => array( 'type' => 'boolean' ),
						'article_gifts_quota'   => array(
							'type'    => 'integer',
							'minimum' => 0,
							'maximum' => LevelService::COUNT_MAX,
						),
						'article_gifts_scope'   => array(
							'type'        => 'string',
							'enum'        => ArticleGiftScope::SCOPES,
							'description' => __( 'Which articles subscribers on the level can gift: all, only the categories in article_gifts_terms, or all except them. A category covers its subcategories. A post in several categories counts as in a category if any one of them matches. Posts with no category, and post types without categories, cannot be gifted under only but can under except. Except with no categories is saved as all.', 'paywallproject' ),
						),
						'article_gifts_terms'   => array(
							'type'        => 'array',
							'items'       => array(
								'type'    => 'integer',
								'minimum' => 1,
							),
							'description' => __( 'Category term IDs for article_gifts_scope. IDs of categories that do not exist are dropped.', 'paywallproject' ),
						),
					),
					'additionalProperties' => false,
				),
				output_schema: array(
					'type'       => 'object',
					'properties' => array(
						'level'             => $level,
						'created'           => array( 'type' => 'boolean' ),
						'price_changed'     => array( 'type' => 'boolean' ),
						'previous_price_id' => array( 'type' => 'string' ),
						'new_price_id'      => array( 'type' => 'string' ),
						'message'           => array( 'type' => 'string' ),
					),
				),
				execute: static fn( array $input ): array|WP_Error => self::run(
					'save-level',
					static function ( ActorContext $actor ) use ( $container, $input ): array {
						$changes = $input;
						unset( $changes['level_id'] );
						return self::save_output( $container->get( LevelService::class )->save_changes( (int) ( $input['level_id'] ?? 0 ), $changes, $actor ) );
					}
				)
			),
			new AbilityDefinition(
				name: 'delete-level',
				label: __( 'Delete level', 'paywallproject' ),
				description: __( 'Delete a level and its email overrides. It is refused while subscribers are active, trialing, past due, or set to cancel on the level, unless force is true; forced, they keep their Stripe subscription but sit on a deleted level. Ask the person before forcing. Stripe keeps the product and price. A repeat call changes nothing.', 'paywallproject' ),
				capability: Capabilities::MANAGE_CATALOG,
				input_schema: array(
					'type'                 => 'object',
					'properties'           => array(
						'level_id' => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'force'    => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
					'required'             => array( 'level_id' ),
					'additionalProperties' => false,
				),
				output_schema: array(
					'type'       => 'object',
					'properties' => array(
						'level_id'    => array( 'type' => 'integer' ),
						'deleted'     => array( 'type' => 'boolean' ),
						'subscribers' => array( 'type' => 'integer' ),
						'message'     => array( 'type' => 'string' ),
					),
				),
				execute: static fn( array $input ): array|WP_Error => self::run(
					'delete-level',
					static function ( ActorContext $actor ) use ( $container, $input ): array {
						$result = $container->get( LevelService::class )->delete( (int) ( $input['level_id'] ?? 0 ), ! empty( $input['force'] ), $actor );
						if ( ! $result['deleted'] ) {
							$message = __( 'This level was already deleted. Nothing changed.', 'paywallproject' );
						} elseif ( $result['subscribers'] > 0 ) {
							/* translators: %d: number of subscribers. */
							$message = sprintf( _n( 'The level is deleted. %d subscriber is still on it and keeps their Stripe subscription.', 'The level is deleted. %d subscribers are still on it and keep their Stripe subscriptions.', $result['subscribers'], 'paywallproject' ), $result['subscribers'] );
						} else {
							$message = __( 'The level and its email overrides are deleted.', 'paywallproject' );
						}
						return array(
							'level_id'    => (int) ( $input['level_id'] ?? 0 ),
							'deleted'     => $result['deleted'],
							'subscribers' => $result['subscribers'],
							'message'     => $message,
						);
					}
				),
				destructive: true,
				idempotent: true
			),
		);
	}

	/**
	 * Run a write as the MCP caller and turn its exceptions into errors the client can read.
	 *
	 * @param string  $name  Ability name without the prefix.
	 * @param Closure $write Takes the ActorContext, returns the ability output.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function run( string $name, Closure $write ): array|WP_Error {
		try {
			return $write( ActorContext::mcp( get_current_user_id(), AbilityDefinition::PREFIX . $name ) );
		} catch ( OperationException $e ) {
			return new WP_Error( $e->operation_code(), $e->getMessage(), array( 'status' => $e->status() ) + $e->data() );
		} catch ( Throwable $e ) {
			return new WP_Error( 'ppaccess_catalog_write_failed', $e->getMessage(), array( 'status' => 500 ) );
		}
	}

	/**
	 * @param array{level:Level,created:bool,previous_price_id:string,new_price_id:string,stripe_note:string,group_backfill_waiting:int} $result LevelService::save() result.
	 * @return array<string,mixed>
	 */
	private static function save_output( array $result ): array {
		$level         = $result['level'];
		$price_changed = ! $result['created'] && '' !== $result['previous_price_id'] && '' !== $result['new_price_id'];
		if ( $result['created'] ) {
			/* translators: 1: level name, 2: level slug. */
			$message = sprintf( __( 'Created level %1$s (%2$s).', 'paywallproject' ), $level->name, $level->slug );
			if ( '' !== $result['new_price_id'] ) {
				/* translators: %s: Stripe price ID. */
				$message .= ' ' . sprintf( __( 'Its Stripe price is %s.', 'paywallproject' ), $result['new_price_id'] );
			}
		} elseif ( $price_changed ) {
			/* translators: 1: new Stripe price ID, 2: old Stripe price ID. */
			$message = sprintf( __( 'Saved. New checkouts use the new Stripe price %1$s. Existing subscribers keep the old price %2$s; their subscriptions were not changed.', 'paywallproject' ), $result['new_price_id'], $result['previous_price_id'] );
		} elseif ( '' !== $result['new_price_id'] ) {
			/* translators: %s: Stripe price ID. */
			$message = sprintf( __( 'Saved. New checkouts use the Stripe price %s.', 'paywallproject' ), $result['new_price_id'] );
		} else {
			$message = __( 'Saved. The Stripe price did not change.', 'paywallproject' );
		}
		if ( '' !== $result['stripe_note'] ) {
			$message .= ' ' . $result['stripe_note'];
		}
		if ( $result['group_backfill_waiting'] > 0 ) {
			/* translators: %d: number of subscribers. */
			$message .= ' ' . sprintf( _n( '%d subscriber already on this level has no group until they renew. Run the group backfill on the Group accounts screen.', '%d subscribers already on this level have no group until they renew. Run the group backfill on the Group accounts screen.', $result['group_backfill_waiting'], 'paywallproject' ), $result['group_backfill_waiting'] );
		}
		return array(
			'level'             => $level->to_array(),
			'created'           => $result['created'],
			'price_changed'     => $price_changed,
			'previous_price_id' => $result['previous_price_id'],
			'new_price_id'      => $result['new_price_id'],
			'message'           => $message,
		);
	}
}
