<?php
/**
 * Coupon abilities.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Abilities;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are escaped at REST output boundaries.

use PaywallProjectAccess\Container;
use PaywallProjectAccess\Subscriptions\CouponDuration;
use PaywallProjectAccess\Subscriptions\CouponRepository;
use PaywallProjectAccess\Subscriptions\CouponService;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Support\ActorContext;
use PaywallProjectAccess\Support\Capabilities;
use PaywallProjectAccess\Support\OperationException;
use WP_Error;

/**
 * Read and write abilities about coupons.
 *
 * @package PaywallProjectAccess
 */
final class CouponAbilities {

	/**
	 * Definitions this class contributes.
	 *
	 * @param Container $container DI container, resolved lazily inside each callback.
	 * @return list<AbilityDefinition>
	 */
	public static function definitions( Container $container ): array {
		return array(
			new AbilityDefinition(
				name: 'list-coupons',
				label: __( 'List coupons', 'paywallproject' ),
				description: __( 'List the coupons on the Coupons screen, newest first, active and inactive, with discount, redemptions, expiry, duration, and the level IDs each applies to. An empty level_ids list means every level.', 'paywallproject' ),
				capability: Capabilities::VIEW,
				input_schema: array(
					'type'                 => 'object',
					'properties'           => InsightAbilities::paging_schema(),
					'additionalProperties' => false,
				),
				output_schema: InsightAbilities::page_schema(),
				execute: static function ( array $input ) use ( $container ): array {
					$items = array();
					foreach ( $container->get( CouponRepository::class )->all( true ) as $row ) {
						if ( 'deleted' === ( $row['status'] ?? '' ) ) {
							continue;
						}
						$items[] = self::summary( $row );
					}
					return InsightAbilities::page_of( $items, $input );
				},
				read_only: true,
				idempotent: true
			),
			new AbilityDefinition(
				name: 'save-coupon',
				label: __( 'Save coupon', 'paywallproject' ),
				description: __( 'Create a coupon, or change one when coupon_id is given. Fields you leave out keep their current value. A percent coupon takes 0 to 100; a fixed coupon takes an amount in major currency units. Codes are stored in capitals and stay taken after a coupon is deleted. Readers type the code at checkout; Stripe gets its own coupon at the first checkout that uses it, and a change to the discount or duration makes a fresh one.', 'paywallproject' ),
				capability: Capabilities::MANAGE_CATALOG,
				input_schema: array(
					'type'                 => 'object',
					'properties'           => array(
						'coupon_id'          => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'description' => __( 'Coupon to change. Leave out to create a coupon.', 'paywallproject' ),
						),
						'code'               => array(
							'type'      => 'string',
							'minLength' => 1,
							'maxLength' => 64,
						),
						'type'               => array(
							'type' => 'string',
							'enum' => array( 'percent', 'fixed' ),
						),
						'value'              => array(
							'type'    => 'number',
							'minimum' => 0,
						),
						'max_redemptions'    => array(
							'type'        => array( 'integer', 'null' ),
							'minimum'     => 1,
							'description' => __( 'Null for no limit.', 'paywallproject' ),
						),
						'expires_on'         => array(
							'type'        => array( 'string', 'null' ),
							'pattern'     => '^\d{4}-\d{2}-\d{2}$',
							'description' => __( 'Last day the code works, as YYYY-MM-DD. Null for never.', 'paywallproject' ),
						),
						'level_ids'          => array(
							'type'        => 'array',
							'items'       => array(
								'type'    => 'integer',
								'minimum' => 1,
							),
							'description' => __( 'Levels the coupon applies to. An empty list means every level.', 'paywallproject' ),
						),
						'duration'           => array(
							'type'        => 'string',
							'enum'        => array( CouponDuration::ONCE, CouponDuration::FOREVER, CouponDuration::REPEATING ),
							'description' => __( 'Which payments of a recurring level it discounts: the first, every one, or every one for duration_in_months.', 'paywallproject' ),
						),
						'duration_in_months' => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => CouponDuration::MAX_MONTHS,
						),
					),
					'additionalProperties' => false,
				),
				output_schema: array(
					'type'       => 'object',
					'properties' => array(
						'coupon'              => array( 'type' => 'object' ),
						'created'             => array( 'type' => 'boolean' ),
						'stripe_coupon_reset' => array( 'type' => 'boolean' ),
						'message'             => array( 'type' => 'string' ),
					),
				),
				execute: static fn( array $input ): array|WP_Error => LevelAbilities::run(
					'save-coupon',
					static function ( ActorContext $actor ) use ( $container, $input ): array {
						$live = array();
						foreach ( $container->get( LevelRepository::class )->all() as $level ) {
							$live[ $level->id ] = true;
						}
						foreach ( (array) ( $input['level_ids'] ?? array() ) as $level_id ) {
							if ( ! isset( $live[ (int) $level_id ] ) ) {
								/* translators: %d: level ID. */
								throw new OperationException( 'level_not_found', sprintf( __( 'No level has the ID %d.', 'paywallproject' ), (int) $level_id ), 404 );
							}
						}
						$changes = $input;
						unset( $changes['coupon_id'] );
						$result = $container->get( CouponService::class )->save_changes( (int) ( $input['coupon_id'] ?? 0 ), $changes, $actor );
						$coupon = self::summary( $result['coupon'] );
						if ( $result['created'] ) {
							/* translators: %s: coupon code. */
							$message = sprintf( __( 'Created coupon %s. Readers can use it at checkout now.', 'paywallproject' ), $coupon['code'] );
						} elseif ( $result['stripe_coupon_reset'] ) {
							$message = __( 'Saved. The discount or duration changed, so the next checkout creates a new Stripe coupon. Subscriptions that already use the old one keep it.', 'paywallproject' );
						} else {
							$message = __( 'Saved.', 'paywallproject' );
						}
						return array(
							'coupon'              => $coupon,
							'created'             => $result['created'],
							'stripe_coupon_reset' => $result['stripe_coupon_reset'],
							'message'             => $message,
						);
					}
				)
			),
			new AbilityDefinition(
				name: 'delete-coupon',
				label: __( 'Delete coupon', 'paywallproject' ),
				description: __( 'Delete a coupon so its code stops working at checkout. Subscriptions that already have its discount keep it. The code stays taken. A repeat call changes nothing.', 'paywallproject' ),
				capability: Capabilities::MANAGE_CATALOG,
				input_schema: array(
					'type'                 => 'object',
					'properties'           => array(
						'coupon_id' => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
					),
					'required'             => array( 'coupon_id' ),
					'additionalProperties' => false,
				),
				output_schema: array(
					'type'       => 'object',
					'properties' => array(
						'coupon_id' => array( 'type' => 'integer' ),
						'code'      => array( 'type' => 'string' ),
						'deleted'   => array( 'type' => 'boolean' ),
						'message'   => array( 'type' => 'string' ),
					),
				),
				execute: static fn( array $input ): array|WP_Error => LevelAbilities::run(
					'delete-coupon',
					static function ( ActorContext $actor ) use ( $container, $input ): array {
						$result = $container->get( CouponService::class )->delete( (int) ( $input['coupon_id'] ?? 0 ), $actor );
						return array(
							'coupon_id' => (int) $result['coupon']['id'],
							'code'      => (string) $result['coupon']['code'],
							'deleted'   => $result['deleted'],
							'message'   => $result['deleted'] ? __( 'The coupon is deleted. Its code no longer works at checkout.', 'paywallproject' ) : __( 'This coupon was already deleted. Nothing changed.', 'paywallproject' ),
						);
					}
				),
				destructive: true,
				idempotent: true
			),
		);
	}

	/**
	 * One coupon as the coupon abilities return it.
	 *
	 * @param array<string,mixed> $row Coupon row.
	 * @return array<string,mixed>
	 */
	private static function summary( array $row ): array {
		$level_ids = json_decode( (string) ( $row['level_ids'] ?? '' ), true );
		return array(
			'id'                 => (int) $row['id'],
			'code'               => (string) $row['code'],
			'type'               => (string) $row['type'],
			'value'              => (float) $row['value'],
			'currency'           => null === $row['currency'] ? null : (string) $row['currency'],
			'max_redemptions'    => null === $row['max_redemptions'] ? null : (int) $row['max_redemptions'],
			'redemptions'        => (int) $row['redemptions'],
			'expires_at'         => $row['expires_at'],
			'level_ids'          => is_array( $level_ids ) ? array_map( 'intval', $level_ids ) : array(),
			'duration'           => (string) $row['duration'],
			'duration_in_months' => null === $row['duration_in_months'] ? null : (int) $row['duration_in_months'],
			'stripe_coupon_id'   => $row['stripe_coupon_id'],
			'status'             => (string) $row['status'],
			'created_at'         => (string) $row['created_at'],
		);
	}
}
