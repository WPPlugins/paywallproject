<?php
/**
 * Plan-change abilities.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Abilities;

use PaywallProjectAccess\Container;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Subscriptions\SubscriptionService;
use PaywallProjectAccess\Support\ActorContext;
use PaywallProjectAccess\Support\Capabilities;
use PaywallProjectAccess\Support\OperationException;
use WP_Error;
use WP_User;

/**
 * Preview and commit a subscriber's plan change through SubscriptionService.
 *
 * @package PaywallProjectAccess
 */
final class PlanAbilities {

	/**
	 * Definitions this class contributes.
	 *
	 * @param Container $container DI container, resolved lazily inside each callback.
	 * @return list<AbilityDefinition>
	 */
	public static function definitions( Container $container ): array {
		$money = array(
			'amount_due'       => array(
				'type'        => 'integer',
				'description' => __( 'Charged today, in the smallest currency unit.', 'paywallproject' ),
			),
			'proration_total'  => array(
				'type'        => 'integer',
				'description' => __( 'Invoice total before account balance. Negative is a credit for the next invoice.', 'paywallproject' ),
			),
			'starting_balance' => array( 'type' => 'integer' ),
			'currency'         => array( 'type' => 'string' ),
			'new_price'        => array(
				'type'        => 'integer',
				'description' => __( 'The new level\'s renewal price, in the smallest currency unit.', 'paywallproject' ),
			),
		);
		$level = array(
			'level_id'   => array( 'type' => 'integer' ),
			'level_slug' => array( 'type' => 'string' ),
			'level_name' => array( 'type' => 'string' ),
		);
		return array(
			new AbilityDefinition(
				name: 'preview-plan-change',
				label: __( 'Preview plan change', 'paywallproject' ),
				description: __( 'Quote what moving a subscriber to another level charges or credits today, using the plan-change billing set on the subscriber’s current level (or the site default when it has none), and return the quote_id that change-plan needs. The quote expires after 10 minutes and works once. A one-time level quotes zero: committing it cancels the Stripe subscription immediately and charges nothing. Nothing changes until change-plan runs.', 'paywallproject' ),
				capability: Capabilities::MANAGE_SUBSCRIPTIONS,
				input_schema: array(
					'type'                 => 'object',
					'properties'           => array(
						'user_id' => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'description' => __( 'WordPress user ID of the subscriber.', 'paywallproject' ),
						),
						'level'   => array(
							'type'        => 'string',
							'minLength'   => 1,
							'description' => __( 'Slug of the level to move to.', 'paywallproject' ),
						),
						'coupon'  => array(
							'type'        => 'string',
							'description' => __( 'Coupon code to apply to the new plan. An unknown code is ignored and coupon_code comes back empty.', 'paywallproject' ),
						),
					),
					'required'             => array( 'user_id', 'level' ),
					'additionalProperties' => false,
				),
				output_schema: array(
					'type'       => 'object',
					'properties' => $level + $money + array(
						'quote_id'       => array( 'type' => 'string' ),
						'recurring'      => array( 'type' => 'boolean' ),
						'interval'       => array( 'type' => 'string' ),
						'interval_count' => array( 'type' => 'integer' ),
						'coupon_code'    => array( 'type' => 'string' ),
						'stripe_mode'    => array( 'type' => 'string' ),
						'proration_date' => array( 'type' => 'integer' ),
						'billing_mode'   => array(
							'type' => 'string',
							'enum' => array( 'prorate', 'full_price' ),
						),
						'renewal_at'     => array( 'type' => 'integer' ),
						'renewal_date'   => array( 'type' => 'string' ),
						'expires_at'     => array( 'type' => 'integer' ),
					),
				),
				execute: static function ( array $input ) use ( $container ): array|WP_Error {
					$user = self::subscriber( $input );
					if ( $user instanceof WP_Error ) {
						return $user;
					}
					$level = $container->get( LevelRepository::class )->find_by_slug( sanitize_key( (string) $input['level'] ) );
					if ( ! $level ) {
						return new WP_Error( 'level_not_found', __( 'No level has that slug.', 'paywallproject' ) );
					}
					return self::run(
						static fn(): array => $container->get( SubscriptionService::class )->preview_plan_change(
							$user->ID,
							$level,
							(string) ( $input['coupon'] ?? '' ),
							ActorContext::mcp( get_current_user_id(), 'paywallproject/preview-plan-change' )
						)
					);
				},
				read_only: true
			),
			new AbilityDefinition(
				name: 'change-plan',
				label: __( 'Change plan', 'paywallproject' ),
				description: __( 'Commit a plan change quoted by preview-plan-change. Stripe uses the quoted billing mode and amount, then the local level and expiry update. Refuses an expired, used, or stale quote, or one made for another subscriber.', 'paywallproject' ),
				capability: Capabilities::MANAGE_SUBSCRIPTIONS,
				input_schema: array(
					'type'                 => 'object',
					'properties'           => array(
						'user_id'  => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'description' => __( 'WordPress user ID of the subscriber the quote was made for.', 'paywallproject' ),
						),
						'quote_id' => array(
							'type'        => 'string',
							'minLength'   => 1,
							'description' => __( 'quote_id from preview-plan-change.', 'paywallproject' ),
						),
					),
					'required'             => array( 'user_id', 'quote_id' ),
					'additionalProperties' => false,
				),
				output_schema: array(
					'type'       => 'object',
					'properties' => $level + array(
						'user_id'                => array( 'type' => 'integer' ),
						'status'                 => array( 'type' => 'string' ),
						'expires_at'             => array( 'type' => array( 'string', 'null' ) ),
						'stripe_subscription_id' => array( 'type' => 'string' ),
						'quoted_amount_due'      => array( 'type' => 'integer' ),
						'currency'               => array( 'type' => 'string' ),
						'invoice_id'             => array( 'type' => 'string' ),
						'invoice_amount_due'     => array( 'type' => array( 'integer', 'null' ) ),
						'invoice_amount_paid'    => array( 'type' => array( 'integer', 'null' ) ),
						'invoice_status'         => array( 'type' => 'string' ),
					),
				),
				execute: static function ( array $input ) use ( $container ): array|WP_Error {
					$user = self::subscriber( $input );
					if ( $user instanceof WP_Error ) {
						return $user;
					}
					return self::run(
						static fn(): array => $container->get( SubscriptionService::class )->change_plan(
							$user->ID,
							(string) $input['quote_id'],
							ActorContext::mcp( get_current_user_id(), 'paywallproject/change-plan' )
						)
					);
				},
				destructive: true
			),
		);
	}

	/**
	 * The subscriber named by `user_id`. Staff and non-subscribers are refused.
	 *
	 * @param array<string,mixed> $input Validated input.
	 * @return WP_User|WP_Error
	 */
	private static function subscriber( array $input ): WP_User|WP_Error {
		$user = get_user_by( 'id', (int) $input['user_id'] );
		if ( ! $user instanceof WP_User || ! SubscriberAbilities::is_subscriber( $user ) ) {
			return new WP_Error( 'subscriber_not_found', __( 'No subscriber has that user_id.', 'paywallproject' ) );
		}
		return $user;
	}

	/**
	 * Run a service call and turn its exceptions into tool errors.
	 *
	 * @param callable $call The service call, returning the result array.
	 * @return array<string,mixed>|WP_Error
	 */
	private static function run( callable $call ): array|WP_Error {
		try {
			return $call();
		} catch ( OperationException $e ) {
			return $e->to_wp_error();
		} catch ( \Throwable $e ) {
			return new WP_Error( 'plan_change_failed', $e->getMessage() );
		}
	}
}
