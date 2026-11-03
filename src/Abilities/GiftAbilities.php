<?php
/**
 * Gift abilities.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Abilities;

use PaywallProjectAccess\Container;
use PaywallProjectAccess\Insights\DashboardStats;
use PaywallProjectAccess\Subscriptions\Gifts;
use PaywallProjectAccess\Support\Capabilities;
use WP_Error;

/**
 * Read abilities about gift subscriptions and gifted articles.
 *
 * @package PaywallProjectAccess
 */
final class GiftAbilities {

	private const GIFT_FIELDS = array( 'id', 'status', 'level_id', 'amount', 'currency', 'sender_user_id', 'purchaser_first_name', 'purchaser_last_name', 'purchaser_email', 'recipient_first_name', 'recipient_last_name', 'recipient_email', 'recipient_user_id', 'coupon_code', 'message', 'stripe_payment_intent_id', 'transaction_id', 'delivery_at', 'delivered_at', 'redeemed_at', 'paid_at', 'created_at' );

	/**
	 * Definitions this class contributes.
	 *
	 * @param Container $container DI container, resolved lazily inside each callback.
	 * @return list<AbilityDefinition>
	 */
	public static function definitions( Container $container ): array {
		$list = array(
			'type'  => 'array',
			'items' => array( 'type' => 'object' ),
		);
		return array(
			new AbilityDefinition(
				name: 'list-gifts',
				label: __( 'List gift subscriptions', 'paywallproject' ),
				description: __( 'List gift subscriptions, newest first, as the Gifts screen shows them, optionally by status, in pages of at most 100. Gifts bought from staff accounts are left out, and redemption tokens are never returned.', 'paywallproject' ),
				capability: Capabilities::VIEW,
				input_schema: array(
					'type'                 => 'object',
					'properties'           => array(
						'status' => array(
							'type' => 'string',
							'enum' => Gifts::statuses(),
						),
					) + InsightAbilities::paging_schema(),
					'additionalProperties' => false,
				),
				output_schema: InsightAbilities::page_schema(),
				execute: static function ( array $input ) use ( $container ): array {
					list( $page, $per_page ) = InsightAbilities::paging( $input );
					$rows                    = $container->get( Gifts::class )->recent( $per_page + 1, (string) ( $input['status'] ?? '' ), ( $page - 1 ) * $per_page, SubscriberAbilities::staff_ids() );
					return array(
						'items'    => array_map(
							static fn( array $row ): array => self::typed( array_intersect_key( $row, array_flip( self::GIFT_FIELDS ) ) ),
							array_slice( $rows, 0, $per_page )
						),
						'page'     => $page,
						'per_page' => $per_page,
						'has_more' => count( $rows ) > $per_page,
					);
				},
				read_only: true,
				idempotent: true
			),
			new AbilityDefinition(
				name: 'article-gift-report',
				label: __( 'Article gift report', 'paywallproject' ),
				description: __( 'Report gifted-article links for a date range, as on the Analytics screen: totals, the 20 most gifted posts, and the 20 most active senders. Dates are Y-m-d in UTC and default to the last 30 days. Gifts sent by staff are left out of every figure.', 'paywallproject' ),
				capability: Capabilities::VIEW,
				input_schema: array(
					'type'                 => 'object',
					'properties'           => InsightAbilities::date_range_schema(),
					'additionalProperties' => false,
				),
				output_schema: array(
					'type'       => 'object',
					'properties' => array(
						'from'        => array( 'type' => 'string' ),
						'to'          => array( 'type' => 'string' ),
						'totals'      => array( 'type' => 'object' ),
						'top_posts'   => $list,
						'top_senders' => $list,
					),
				),
				execute: static function ( array $input ) use ( $container ): array|WP_Error {
					$range = InsightAbilities::date_range( $input );
					if ( $range instanceof WP_Error ) {
						return $range;
					}
					list( $from, $to ) = $range;
					$stats = $container->get( DashboardStats::class );
					$staff = SubscriberAbilities::staff_ids();
					return array(
						'from'        => $from,
						'to'          => $to,
						'totals'      => $stats->article_gifts( $from, $to, $staff ),
						'top_posts'   => $stats->top_gifted_content( $from, $to, 20, $staff ),
						'top_senders' => array_map(
							static fn( array $row ): array => array(
								'user_id'   => (int) $row['sender_user_id'],
								'email'     => (string) $row['user_email'],
								'sent'      => (int) $row['sent'],
								'opened'    => (int) $row['opened'],
								'addressed' => (int) $row['addressed'],
								'posts'     => (int) $row['posts'],
							),
							$stats->top_gift_senders( $from, $to, 20, $staff )
						),
					);
				},
				read_only: true,
				idempotent: true
			),
		);
	}

	/**
	 * A gift row with numeric columns as numbers.
	 *
	 * @param array<string,mixed> $row Gift row as stored.
	 * @return array<string,mixed>
	 */
	private static function typed( array $row ): array {
		foreach ( array( 'id', 'sender_user_id', 'level_id' ) as $key ) {
			$row[ $key ] = (int) $row[ $key ];
		}
		foreach ( array( 'recipient_user_id', 'transaction_id' ) as $key ) {
			$row[ $key ] = null === $row[ $key ] ? null : (int) $row[ $key ];
		}
		$row['amount'] = (float) $row['amount'];
		return $row;
	}
}
