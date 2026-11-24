<?php
/**
 * Extras abilities.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Abilities;

use PaywallProjectAccess\Container;
use PaywallProjectAccess\Domain\Extra;
use PaywallProjectAccess\Domain\ExtraOrder;
use PaywallProjectAccess\Extras\ExtraOrders;
use PaywallProjectAccess\Extras\ExtraRepository;
use PaywallProjectAccess\Extras\ExtraService;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Support\Capabilities;
use WP_Error;

/**
 * Extras (products and contributions sold on top of a plan) and the orders
 * waiting to be mailed, as the Extras and Shipping screens show them.
 *
 * @package PaywallProjectAccess
 */
final class ExtraAbilities {

	/**
	 * Definitions this class contributes.
	 *
	 * @param Container $container DI container, resolved lazily inside each callback.
	 * @return list<AbilityDefinition>
	 */
	public static function definitions( Container $container ): array {
		return array(
			new AbilityDefinition(
				name: 'list-extras',
				label: __( 'List products', 'paywallproject' ),
				description: __( 'List the products readers can add to a plan, as the Products screen shows them: price, how often it bills (once, month or year), whether it is mailed, options, stock, and offered_with, the levels that offer it at checkout (set with save-level offer_extras). Archived products are left out unless include_archived is true.', 'paywallproject' ),
				capability: Capabilities::VIEW,
				input_schema: array(
					'type'                 => 'object',
					'properties'           => array(
						'include_archived' => array( 'type' => 'boolean' ),
					),
					'additionalProperties' => false,
				),
				output_schema: array(
					'type'       => 'object',
					'properties' => array(
						'items' => array(
							'type'  => 'array',
							'items' => array( 'type' => 'object' ),
						),
					),
				),
				execute: static function ( array $input ) use ( $container ): array {
					$with = array();
					foreach ( $container->get( LevelRepository::class )->all() as $level ) {
						foreach ( $level->offer_extras as $extra_id ) {
							$with[ $extra_id ][] = $level->id;
						}
					}
					return array(
						'items' => array_map(
							static fn( Extra $extra ): array => self::extra( $extra, $with[ $extra->id ] ?? array() ),
							$container->get( ExtraRepository::class )->all( ! empty( $input['include_archived'] ) )
						),
					);
				},
				read_only: true,
				idempotent: true
			),
			new AbilityDefinition(
				name: 'list-extra-orders',
				label: __( 'List product orders', 'paywallproject' ),
				description: __( 'List product orders. to_ship is the Shipping screen\'s "Orders to ship": paid one-time items with an address, oldest first. shipped is the "Shipped" tab, newest first. Give user_id instead to see every order one reader has, recurring ones included. Orders bought with a gift carry gift_id and the gift buyer\'s email.', 'paywallproject' ),
				capability: Capabilities::VIEW,
				input_schema: array(
					'type'                 => 'object',
					'properties'           => array(
						'list'    => array(
							'type' => 'string',
							'enum' => array( 'to_ship', 'shipped' ),
						),
						'user_id' => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
					) + InsightAbilities::paging_schema(),
					'additionalProperties' => false,
				),
				output_schema: InsightAbilities::page_schema(),
				execute: static function ( array $input ) use ( $container ): array {
					$orders = $container->get( ExtraOrders::class );
					if ( ! empty( $input['user_id'] ) ) {
						$rows = $orders->for_user( (int) $input['user_id'] );
					} elseif ( 'shipped' === ( $input['list'] ?? '' ) ) {
						$rows = $orders->shipped( 500 );
					} else {
						$rows = $orders->to_ship();
					}
					return InsightAbilities::page_of( array_map( array( self::class, 'order' ), $rows ), $input );
				},
				read_only: true,
				idempotent: true
			),
			new AbilityDefinition(
				name: 'mark-extra-shipped',
				label: __( 'Mark order shipped', 'paywallproject' ),
				description: __( 'Mark a paid one-time order shipped, as Mark shipped does on the Shipping screen, with an optional carrier (usps, ups, fedex, dhl or other) and tracking number. With notify true the reader (or, for a gift, its buyer) is emailed the "Order shipped" template with a tracking link. Orders that are not waiting to ship are refused.', 'paywallproject' ),
				capability: Capabilities::MANAGE_CATALOG,
				input_schema: array(
					'type'                 => 'object',
					'properties'           => array(
						'order_id'        => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'carrier'         => array(
							'type'      => 'string',
							'maxLength' => 40,
						),
						'tracking_number' => array(
							'type'      => 'string',
							'maxLength' => 190,
						),
						'notify'          => array( 'type' => 'boolean' ),
					),
					'required'             => array( 'order_id' ),
					'additionalProperties' => false,
				),
				output_schema: array(
					'type'       => 'object',
					'properties' => array(
						'order'   => array( 'type' => 'object' ),
						'message' => array( 'type' => 'string' ),
					),
				),
				execute: static fn( array $input ): array|WP_Error => LevelAbilities::run(
					'mark-extra-shipped',
					static function () use ( $container, $input ): array {
						$order = $container->get( ExtraService::class )->mark_shipped(
							(int) $input['order_id'],
							sanitize_key( (string) ( $input['carrier'] ?? '' ) ),
							sanitize_text_field( (string) ( $input['tracking_number'] ?? '' ) ),
							! empty( $input['notify'] )
						);
						return array(
							'order'   => self::order( $order ),
							'message' => ! empty( $input['notify'] )
								? __( 'Marked shipped. The reader was emailed.', 'paywallproject' )
								: __( 'Marked shipped. No email was sent.', 'paywallproject' ),
						);
					}
				)
			),
		);
	}

	/**
	 * An extra as the tools return it.
	 *
	 * @param Extra $extra        Extra.
	 * @param int[] $offered_with Levels that offer it at checkout.
	 * @return array<string,mixed>
	 */
	public static function extra( Extra $extra, array $offered_with = array() ): array {
		return array(
			'id'           => $extra->id,
			'name'         => $extra->name,
			'description'  => $extra->description,
			'price'        => $extra->price,
			'currency'     => $extra->currency,
			'billing'      => $extra->billing,
			'physical'     => $extra->physical,
			'options'      => $extra->sizes,
			'stock'        => $extra->stock,
			'offered_with' => $offered_with,
			'status'       => $extra->status,
			'on_sale'      => $extra->on_sale(),
		);
	}

	/**
	 * An order as the tools return it.
	 *
	 * @param ExtraOrder $order Order.
	 * @return array<string,mixed>
	 */
	public static function order( ExtraOrder $order ): array {
		$buyer = ExtraService::buyer_contact( $order );
		return array(
			'id'              => $order->id,
			'user_id'         => $order->user_id,
			'email'           => $buyer['email'],
			'extra_id'        => $order->extra_id,
			'status'          => $order->status,
			'option'          => $order->size,
			'quantity'        => $order->quantity,
			'amount'          => (float) ( $order->amount_cents / 100 ),
			'currency'        => $order->currency,
			'recurring'       => $order->is_recurring(),
			'ship_to'         => (object) $order->ship_to,
			'carrier'         => $order->carrier,
			'tracking_number' => $order->tracking_number,
			'shipped_at'      => $order->shipped_at > 0 ? gmdate( 'c', $order->shipped_at ) : null,
			'paid_through'    => $order->expires_at > 0 ? gmdate( 'c', $order->expires_at ) : null,
			'gift_id'         => $order->gift_id,
			'created_at'      => $order->created_at,
		);
	}
}
