<?php
/**
 * WooCommerce Subscriptions, read through its API or from its tables.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Migration\Sources;

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Only placeholder lists are interpolated; every value is prepared.

use Closure;
use PaywallProjectAccess\Integrations\WooCommerce\MappingRepository;

/**
 * Reads WooCommerce Subscriptions' subscriptions, one record per customer.
 *
 * WooCommerce keeps billing these readers: WooCommerce Subscriptions with the
 * WooCommerce Stripe gateway charges saved cards itself, so there are no
 * Stripe subscriptions to take over. Each record links the WooCommerce
 * subscription number with gateway "woocommerce", which is how
 * PaywallProject's WooCommerce integration recognises a reader's renewals.
 *
 * With WooCommerce Subscriptions active, subscriptions are read through
 * wcs_get_users_subscriptions(). Without it they are read from the tables:
 * wc_orders (type shop_subscription) with wc_orders_meta and
 * wc_order_addresses when WooCommerce stores orders in its own tables, or
 * shop_subscription posts and their meta otherwise. Dates (_schedule_*)
 * are UTC; line items name the product.
 *
 * @package PaywallProjectAccess
 */
final class WooSubscriptionsSource implements ImportSource {

	private const CPT_META = array( '_payment_method', '_schedule_next_payment', '_schedule_end', '_requires_manual_renewal', '_billing_first_name', '_billing_last_name', '_billing_phone', '_shipping_first_name', '_shipping_last_name', '_shipping_address_1', '_shipping_address_2', '_shipping_city', '_shipping_state', '_shipping_postcode', '_shipping_country' );

	/**
	 * @param SourceDb                                    $db       Database.
	 * @param list<array{id:int,name:string,slug:string}> $levels   Levels here, for hints.
	 * @param MappingRepository                           $mappings Product-to-level mappings of the WooCommerce integration.
	 * @param bool|null                                   $api      Whether to read through WooCommerce Subscriptions' API; null to check.
	 * @param Closure|null                                $clock    `fn(): int`, for tests.
	 */
	public function __construct(
		private readonly SourceDb $db,
		private readonly array $levels,
		private readonly MappingRepository $mappings,
		private readonly ?bool $api = null,
		private readonly ?Closure $clock = null
	) {}

	/**
	 * Source ID.
	 */
	public function id(): string {
		return 'woocommerce';
	}

	/**
	 * Name people know the source by.
	 */
	public function label(): string {
		return 'WooCommerce Subscriptions';
	}

	/**
	 * What this source holds, or null when there is nothing to import.
	 *
	 * @return array{members:int|null,summary:string}|null
	 */
	public function detect(): ?array {
		$members = $this->count_customers();
		if ( 0 === $members ) {
			return null;
		}
		$hpos   = $this->hpos();
		$active = (int) ( $hpos
			? $this->db->value( "SELECT COUNT(*) FROM %i WHERE type = 'shop_subscription' AND status IN ('wc-active', 'wc-pending-cancel')", array( $this->db->table( 'wc_orders' ) ) )
			: $this->db->value( "SELECT COUNT(*) FROM %i WHERE post_type = 'shop_subscription' AND post_status IN ('wc-active', 'wc-pending-cancel')", array( $this->db->core( 'posts' ) ) ) );
		return array(
			'members' => $members,
			/* translators: 1: customers, 2: subscriptions that are active or set to cancel. */
			'summary' => sprintf( __( '%1$d customers with subscriptions, %2$d subscriptions active or set to cancel.', 'paywallproject' ), $members, $active ),
		);
	}

	/**
	 * One page of records.
	 *
	 * @param string $cursor Where the last page ended; '' for the first.
	 * @param int    $limit  Most records to return.
	 * @return array{records:list<array<string,mixed>>,next_cursor:string|null,total:int|null}
	 */
	public function read( string $cursor, int $limit ): array {
		$user_ids = array_map(
			'intval',
			$this->hpos()
				? $this->db->col( "SELECT DISTINCT customer_id FROM %i WHERE type = 'shop_subscription' AND customer_id > %d ORDER BY customer_id LIMIT %d", array( $this->db->table( 'wc_orders' ), (int) $cursor, $limit ) )
				: $this->db->col(
					"SELECT DISTINCT ( pm.meta_value + 0 ) AS customer FROM %i pm JOIN %i p ON p.ID = pm.post_id WHERE p.post_type = 'shop_subscription' AND pm.meta_key = '_customer_user' AND ( pm.meta_value + 0 ) > %d ORDER BY customer LIMIT %d",
					array( $this->db->core( 'postmeta' ), $this->db->core( 'posts' ), (int) $cursor, $limit )
				)
		);
		$total    = '' === $cursor ? $this->count_customers() : null;
		if ( array() === $user_ids ) {
			return array(
				'records'     => array(),
				'next_cursor' => null,
				'total'       => $total,
			);
		}

		$views = $this->use_api() ? $this->views_from_api( $user_ids ) : ( $this->hpos() ? $this->views_from_hpos( $user_ids ) : $this->views_from_posts( $user_ids ) );
		$users = $this->db->users( $user_ids );
		$meta  = $this->db->user_meta( $user_ids, array( 'first_name', 'last_name' ) );

		$records = array();
		foreach ( $user_ids as $user_id ) {
			if ( ! isset( $users[ $user_id ] ) ) {
				continue;
			}
			$candidates = array();
			foreach ( $views[ $user_id ] ?? array() as $view ) {
				$candidates[] = $this->record( $view, $users[ $user_id ], $meta[ $user_id ] ?? array() );
			}
			$best = SourceRecord::best( $candidates );
			if ( null !== $best ) {
				$records[] = $best;
			}
		}

		return array(
			'records'     => $records,
			'next_cursor' => count( $user_ids ) < $limit ? null : (string) end( $user_ids ),
			'total'       => $total,
		);
	}

	/**
	 * Whether WooCommerce stores orders in its own tables (HPOS).
	 */
	private function hpos(): bool {
		return 'yes' === get_option( 'woocommerce_custom_orders_table_enabled', 'no' ) && $this->db->exists( $this->db->table( 'wc_orders' ) );
	}

	/**
	 * Whether to read through WooCommerce Subscriptions' API.
	 */
	private function use_api(): bool {
		return $this->api ?? function_exists( 'wcs_get_users_subscriptions' );
	}

	/**
	 * Customers with a subscription.
	 */
	private function count_customers(): int {
		if ( $this->hpos() ) {
			return (int) $this->db->value( "SELECT COUNT(DISTINCT customer_id) FROM %i WHERE type = 'shop_subscription'", array( $this->db->table( 'wc_orders' ) ) );
		}
		return (int) $this->db->value(
			"SELECT COUNT(DISTINCT pm.meta_value) FROM %i pm JOIN %i p ON p.ID = pm.post_id WHERE p.post_type = 'shop_subscription' AND pm.meta_key = '_customer_user'",
			array( $this->db->core( 'postmeta' ), $this->db->core( 'posts' ) )
		);
	}

	/**
	 * Subscriptions through WooCommerce Subscriptions' own API.
	 *
	 * @param int[] $user_ids Customers.
	 * @return array<int,list<array<string,mixed>>>
	 */
	private function views_from_api( array $user_ids ): array {
		$views = array();
		foreach ( $user_ids as $user_id ) {
			foreach ( (array) wcs_get_users_subscriptions( $user_id ) as $subscription ) {
				if ( ! is_object( $subscription ) ) {
					continue;
				}
				$items = array();
				foreach ( (array) $subscription->get_items() as $item ) {
					$items[] = array(
						'product_id'   => (int) $item->get_product_id(),
						'variation_id' => (int) $item->get_variation_id(),
						'name'         => (string) $item->get_name(),
					);
				}
				$views[ $user_id ][] = array(
					'id'           => (int) $subscription->get_id(),
					'status'       => (string) $subscription->get_status(),
					'next_payment' => SourceRecord::iso( (int) $subscription->get_time( 'next_payment' ) ),
					'end'          => SourceRecord::iso( (int) $subscription->get_time( 'end' ) ),
					'manual'       => (bool) $subscription->is_manual(),
					'first_name'   => (string) $subscription->get_billing_first_name(),
					'last_name'    => (string) $subscription->get_billing_last_name(),
					'phone'        => (string) $subscription->get_billing_phone(),
					'shipping'     => array(
						'name'        => trim( $subscription->get_shipping_first_name() . ' ' . $subscription->get_shipping_last_name() ),
						'line1'       => (string) $subscription->get_shipping_address_1(),
						'line2'       => (string) $subscription->get_shipping_address_2(),
						'city'        => (string) $subscription->get_shipping_city(),
						'state'       => (string) $subscription->get_shipping_state(),
						'postal_code' => (string) $subscription->get_shipping_postcode(),
						'country'     => (string) $subscription->get_shipping_country(),
					),
					'items'        => $items,
				);
			}
		}
		return $views;
	}

	/**
	 * Subscriptions from WooCommerce's order tables.
	 *
	 * @param int[] $user_ids Customers.
	 * @return array<int,list<array<string,mixed>>>
	 */
	private function views_from_hpos( array $user_ids ): array {
		$subs = $this->db->rows(
			"SELECT id, status, customer_id FROM %i WHERE type = 'shop_subscription' AND customer_id IN (" . SourceDb::ints( count( $user_ids ) ) . ') ORDER BY id',
			array_merge( array( $this->db->table( 'wc_orders' ) ), $user_ids )
		);
		if ( array() === $subs ) {
			return array();
		}
		$ids  = array_map( static fn( array $row ): int => (int) $row['id'], $subs );
		$in   = SourceDb::ints( count( $ids ) );
		$meta = array();
		foreach ( $this->db->rows( "SELECT order_id, meta_key, meta_value FROM %i WHERE order_id IN ({$in}) AND meta_key IN ('_schedule_next_payment', '_schedule_end', '_requires_manual_renewal')", array_merge( array( $this->db->table( 'wc_orders_meta' ) ), $ids ) ) as $row ) {
			$meta[ (int) $row['order_id'] ][ (string) $row['meta_key'] ] = (string) $row['meta_value'];
		}
		$addresses = array();
		foreach ( $this->db->rows( "SELECT order_id, address_type, first_name, last_name, address_1, address_2, city, state, postcode, country, phone FROM %i WHERE order_id IN ({$in})", array_merge( array( $this->db->table( 'wc_order_addresses' ) ), $ids ) ) as $row ) {
			$addresses[ (int) $row['order_id'] ][ (string) $row['address_type'] ] = $row;
		}
		$items = $this->items( $ids );

		$views = array();
		foreach ( $subs as $row ) {
			$id                                   = (int) $row['id'];
			$billing                              = $addresses[ $id ]['billing'] ?? array();
			$shipping                             = $addresses[ $id ]['shipping'] ?? array();
			$views[ (int) $row['customer_id'] ][] = array(
				'id'           => $id,
				'status'       => (string) $row['status'],
				'next_payment' => self::date( $meta[ $id ]['_schedule_next_payment'] ?? '' ),
				'end'          => self::date( $meta[ $id ]['_schedule_end'] ?? '' ),
				'manual'       => 'true' === ( $meta[ $id ]['_requires_manual_renewal'] ?? '' ),
				'first_name'   => (string) ( $billing['first_name'] ?? '' ),
				'last_name'    => (string) ( $billing['last_name'] ?? '' ),
				'phone'        => (string) ( $billing['phone'] ?? '' ),
				'shipping'     => array(
					'name'        => trim( ( $shipping['first_name'] ?? '' ) . ' ' . ( $shipping['last_name'] ?? '' ) ),
					'line1'       => (string) ( $shipping['address_1'] ?? '' ),
					'line2'       => (string) ( $shipping['address_2'] ?? '' ),
					'city'        => (string) ( $shipping['city'] ?? '' ),
					'state'       => (string) ( $shipping['state'] ?? '' ),
					'postal_code' => (string) ( $shipping['postcode'] ?? '' ),
					'country'     => (string) ( $shipping['country'] ?? '' ),
				),
				'items'        => $items[ $id ] ?? array(),
			);
		}
		return $views;
	}

	/**
	 * Subscriptions from shop_subscription posts.
	 *
	 * @param int[] $user_ids Customers.
	 * @return array<int,list<array<string,mixed>>>
	 */
	private function views_from_posts( array $user_ids ): array {
		$subs = $this->db->rows(
			"SELECT p.ID AS id, p.post_status AS status, ( pm.meta_value + 0 ) AS customer_id FROM %i p JOIN %i pm ON pm.post_id = p.ID AND pm.meta_key = '_customer_user' WHERE p.post_type = 'shop_subscription' AND ( pm.meta_value + 0 ) IN (" . SourceDb::ints( count( $user_ids ) ) . ') ORDER BY p.ID',
			array_merge( array( $this->db->core( 'posts' ), $this->db->core( 'postmeta' ) ), $user_ids )
		);
		if ( array() === $subs ) {
			return array();
		}
		$ids  = array_map( static fn( array $row ): int => (int) $row['id'], $subs );
		$meta = array();
		foreach ( $this->db->rows(
			'SELECT post_id, meta_key, meta_value FROM %i WHERE post_id IN (' . SourceDb::ints( count( $ids ) ) . ') AND meta_key IN (' . SourceDb::strings( count( self::CPT_META ) ) . ')',
			array_merge( array( $this->db->core( 'postmeta' ) ), $ids, self::CPT_META )
		) as $row ) {
			$meta[ (int) $row['post_id'] ][ (string) $row['meta_key'] ] = (string) $row['meta_value'];
		}
		$items = $this->items( $ids );

		$views = array();
		foreach ( $subs as $row ) {
			$id                                   = (int) $row['id'];
			$m                                    = $meta[ $id ] ?? array();
			$views[ (int) $row['customer_id'] ][] = array(
				'id'           => $id,
				'status'       => (string) $row['status'],
				'next_payment' => self::date( $m['_schedule_next_payment'] ?? '' ),
				'end'          => self::date( $m['_schedule_end'] ?? '' ),
				'manual'       => 'true' === ( $m['_requires_manual_renewal'] ?? '' ),
				'first_name'   => (string) ( $m['_billing_first_name'] ?? '' ),
				'last_name'    => (string) ( $m['_billing_last_name'] ?? '' ),
				'phone'        => (string) ( $m['_billing_phone'] ?? '' ),
				'shipping'     => array(
					'name'        => trim( ( $m['_shipping_first_name'] ?? '' ) . ' ' . ( $m['_shipping_last_name'] ?? '' ) ),
					'line1'       => (string) ( $m['_shipping_address_1'] ?? '' ),
					'line2'       => (string) ( $m['_shipping_address_2'] ?? '' ),
					'city'        => (string) ( $m['_shipping_city'] ?? '' ),
					'state'       => (string) ( $m['_shipping_state'] ?? '' ),
					'postal_code' => (string) ( $m['_shipping_postcode'] ?? '' ),
					'country'     => (string) ( $m['_shipping_country'] ?? '' ),
				),
				'items'        => $items[ $id ] ?? array(),
			);
		}
		return $views;
	}

	/**
	 * Line items of some subscriptions, by subscription.
	 *
	 * @param int[] $ids Subscriptions.
	 * @return array<int,list<array{product_id:int,variation_id:int,name:string}>>
	 */
	private function items( array $ids ): array {
		$table = $this->db->table( 'woocommerce_order_items' );
		if ( ! $this->db->exists( $table ) ) {
			return array();
		}
		$rows  = $this->db->rows(
			"SELECT i.order_id, i.order_item_id, i.order_item_name, m.meta_key, m.meta_value FROM %i i LEFT JOIN %i m ON m.order_item_id = i.order_item_id AND m.meta_key IN ('_product_id', '_variation_id') WHERE i.order_id IN (" . SourceDb::ints( count( $ids ) ) . ") AND i.order_item_type = 'line_item' ORDER BY i.order_item_id",
			array_merge( array( $table, $this->db->table( 'woocommerce_order_itemmeta' ) ), $ids )
		);
		$items = array();
		foreach ( $rows as $row ) {
			$order                      = (int) $row['order_id'];
			$item                       = (int) $row['order_item_id'];
			$items[ $order ][ $item ] ??= array(
				'product_id'   => 0,
				'variation_id' => 0,
				'name'         => (string) $row['order_item_name'],
			);
			if ( '_product_id' === $row['meta_key'] ) {
				$items[ $order ][ $item ]['product_id'] = (int) $row['meta_value'];
			} elseif ( '_variation_id' === $row['meta_key'] ) {
				$items[ $order ][ $item ]['variation_id'] = (int) $row['meta_value'];
			}
		}
		return array_map( 'array_values', $items );
	}

	/**
	 * One subscription as a record.
	 *
	 * @param array<string,mixed>                     $view Subscription.
	 * @param array{email:string,display_name:string} $user Its customer.
	 * @param array<string,string>                    $meta Customer meta.
	 * @return array<string,mixed>
	 */
	private function record( array $view, array $user, array $meta ): array {
		$state   = (string) preg_replace( '/^wc-/', '', (string) $view['status'] );
		$item    = $view['items'][0] ?? array(
			'product_id'   => 0,
			'variation_id' => 0,
			'name'         => '',
		);
		$product = (int) ( 0 < (int) $item['variation_id'] ? $item['variation_id'] : $item['product_id'] );
		$level   = $this->mappings->find_level( (int) $item['variation_id'], (int) $item['product_id'] ) ?? SourceRecord::level_by_name( (string) $item['name'], $this->levels );
		$next    = (string) $view['next_payment'];
		$end     = (string) $view['end'];
		$expires = 'pending-cancel' === $state ? ( '' !== $end ? $end : $next ) : ( '' !== $next ? $next : $end );

		$status = match ( $state ) {
			'active' => array( 'active', __( 'Active', 'paywallproject' ), 'active' ),
			'pending-cancel' => array( 'pending-cancel', __( 'Pending cancellation: access until the end date', 'paywallproject' ), 'pending_cancel' ),
			'on-hold' => array( 'on-hold', __( 'On hold (renewal not paid)', 'paywallproject' ), 'past_due' ),
			'cancelled' => array( 'cancelled', __( 'Canceled (ended)', 'paywallproject' ), SourceRecord::SKIP ),
			'expired' => array( 'expired', __( 'Expired', 'paywallproject' ), SourceRecord::SKIP ),
			'pending' => array( 'pending', __( 'Pending (never paid)', 'paywallproject' ), SourceRecord::SKIP ),
			default => array( $state, $state, SourceRecord::SKIP ),
		};
		// An active subscription past its next payment date is waiting for its
		// renewal, which WooCommerce still runs; one set to cancel has ended.
		if ( 'pending-cancel' === $state && SourceRecord::ended( $expires, $this->now() ) ) {
			$status = array( 'ended', __( 'Ended: the end date has passed', 'paywallproject' ), SourceRecord::SKIP );
		}

		$first = (string) $view['first_name'];
		$last  = (string) $view['last_name'];
		if ( '' === $first && '' === $last ) {
			$first = (string) ( $meta['first_name'] ?? '' );
			$last  = (string) ( $meta['last_name'] ?? '' );
		}
		if ( '' === $first && '' === $last ) {
			list( $first, $last ) = SourceRecord::split_name( $user['display_name'] );
		}

		return SourceRecord::make(
			array(
				'ref'             => 'WooCommerce subscription #' . (int) $view['id'],
				'email'           => $user['email'],
				'first_name'      => $first,
				'last_name'       => $last,
				'plan_key'        => 'product:' . $product,
				/* translators: 1: product name, 2: product ID. */
				'plan_label'      => sprintf( __( '%1$s (product #%2$d)', 'paywallproject' ), '' !== (string) $item['name'] ? (string) $item['name'] : __( 'No product', 'paywallproject' ), $product ),
				'status_key'      => $status[0],
				'status_label'    => $status[1],
				'status'          => $status[2],
				'expires'         => $expires,
				'subscription_id' => (string) (int) $view['id'],
				'gateway'         => 'woocommerce',
				'level_hint'      => (int) $level,
				'note'            => count( (array) $view['items'] ) > 1 ? __( 'This subscription has more than one product. Its first product is used as the plan.', 'paywallproject' ) : '',
				'phone'           => (string) $view['phone'],
				'shipping'        => (array) $view['shipping'],
			)
		);
	}

	/**
	 * A _schedule_* value (UTC, or 0 for none) as ISO 8601.
	 *
	 * @param string $value Stored value.
	 */
	private static function date( string $value ): string {
		return '0' === trim( $value ) ? '' : SourceRecord::utc( $value );
	}

	/**
	 * Now, or the test clock.
	 */
	private function now(): int {
		return null === $this->clock ? time() : (int) ( $this->clock )();
	}
}
