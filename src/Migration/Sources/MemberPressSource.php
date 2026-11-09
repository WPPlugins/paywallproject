<?php
/**
 * MemberPress, read from its tables on this site.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Migration\Sources;

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Only placeholder lists are interpolated; every value is prepared.

use Closure;

/**
 * Reads MemberPress's members straight from its tables, so it works with the
 * plugin deactivated too. Nothing in its tables is changed.
 *
 * MemberPress decides access from transactions: a reader can read a product
 * while a "complete" or "confirmed" transaction for it has not expired.
 * expires_at is UTC, and 0000-00-00 00:00:00 means it never expires.
 *
 * - mepr_transactions: user_id, product_id, status, gateway, expires_at.
 * - mepr_subscriptions: the recurring subscription, with status active,
 *   suspended, cancelled, or pending, and subscr_id: sub_… for a Stripe
 *   subscription, or cus_… for one made by an old MemberPress version.
 * - memberpressproduct posts: the product names.
 * - Option mepr_options: integrations (payment methods by ID, with their
 *   gateway class) and currency_code.
 * - User meta _mepr_stripe_customer_id_{method}[_test]_{currency}: the
 *   Stripe customer. "_test" marks a customer from test mode.
 *
 * @package PaywallProjectAccess
 */
final class MemberPressSource implements ImportSource {

	private const PAID = "'complete', 'confirmed'";

	private const ADDRESS = array( 'mepr-address-one', 'mepr-address-two', 'mepr-address-city', 'mepr-address-state', 'mepr-address-zip', 'mepr-address-country' );

	private const CUSTOMER_META = '_mepr_stripe_customer_id_';

	/**
	 * @param SourceDb                                    $db     Database.
	 * @param list<array{id:int,name:string,slug:string}> $levels Levels here, for hints.
	 * @param string                                      $mode   PaywallProject's Stripe mode, test or live.
	 * @param Closure|null                                $clock  `fn(): int`, for tests.
	 */
	public function __construct(
		private readonly SourceDb $db,
		private readonly array $levels,
		private readonly string $mode,
		private readonly ?Closure $clock = null
	) {}

	/**
	 * Source ID.
	 */
	public function id(): string {
		return 'memberpress';
	}

	/**
	 * Name people know the source by.
	 */
	public function label(): string {
		return 'MemberPress';
	}

	/**
	 * What this source holds, or null when there is nothing to import.
	 *
	 * @return array{members:int|null,summary:string}|null
	 */
	public function detect(): ?array {
		if ( ! $this->db->exists( $this->db->table( 'mepr_transactions' ) ) ) {
			return null;
		}
		$members = $this->count();
		if ( 0 === $members ) {
			return null;
		}
		$active = (int) $this->db->value(
			'SELECT COUNT(DISTINCT user_id) FROM %i WHERE status IN (' . self::PAID . ") AND ( expires_at IS NULL OR expires_at = '0000-00-00 00:00:00' OR expires_at > %s )",
			array( $this->db->table( 'mepr_transactions' ), gmdate( 'Y-m-d H:i:s', $this->now() ) )
		);
		return array(
			'members' => $members,
			/* translators: 1: members, 2: members who can read now. */
			'summary' => sprintf( __( '%1$d members, %2$d of them active.', 'paywallproject' ), $members, $active ),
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
		$txn_table = $this->db->table( 'mepr_transactions' );
		$sub_table = $this->db->table( 'mepr_subscriptions' );
		$has_subs  = $this->db->exists( $sub_table );
		$user_ids  = array_map(
			'intval',
			$has_subs
				? $this->db->col(
					'SELECT user_id FROM ( SELECT user_id FROM %i WHERE user_id > %d AND status IN (' . self::PAID . ') UNION SELECT user_id FROM %i WHERE user_id > %d ) AS members ORDER BY user_id LIMIT %d',
					array( $txn_table, (int) $cursor, $sub_table, (int) $cursor, $limit )
				)
				: $this->db->col(
					'SELECT DISTINCT user_id FROM %i WHERE user_id > %d AND status IN (' . self::PAID . ') ORDER BY user_id LIMIT %d',
					array( $txn_table, (int) $cursor, $limit )
				)
		);
		$total     = '' === $cursor ? $this->count() : null;
		if ( array() === $user_ids ) {
			return array(
				'records'     => array(),
				'next_cursor' => null,
				'total'       => $total,
			);
		}

		$in   = SourceDb::ints( count( $user_ids ) );
		$txns = $this->db->rows(
			'SELECT id, user_id, product_id, gateway, expires_at FROM %i WHERE user_id IN (' . $in . ') AND status IN (' . self::PAID . ') ORDER BY id',
			array_merge( array( $txn_table ), $user_ids )
		);
		$subs = ! $has_subs ? array() : $this->db->rows(
			'SELECT id, user_id, product_id, subscr_id, gateway, status FROM %i WHERE user_id IN (' . $in . ') ORDER BY id DESC',
			array_merge( array( $sub_table ), $user_ids )
		);

		$products = array();
		foreach ( array_merge( $txns, $subs ) as $row ) {
			$products[ (int) $row['product_id'] ] = '';
		}
		foreach ( $this->db->rows( 'SELECT ID, post_title FROM %i WHERE ID IN (' . SourceDb::ints( count( $products ) ) . ')', array_merge( array( $this->db->core( 'posts' ) ), array_keys( $products ) ) ) as $row ) {
			$products[ (int) $row['ID'] ] = (string) $row['post_title'];
		}

		$users     = $this->db->users( $user_ids );
		$meta      = $this->db->user_meta( $user_ids, array_merge( array( 'first_name', 'last_name' ), self::ADDRESS ) );
		$customers = $this->db->user_meta_like( $user_ids, self::CUSTOMER_META );
		$options   = get_option( 'mepr_options', array() );
		$options   = is_array( $options ) ? $options : array();

		$grouped = array();
		foreach ( $txns as $txn ) {
			$grouped[ (int) $txn['user_id'] ][ (int) $txn['product_id'] ]['txns'][] = $txn;
		}
		foreach ( $subs as $sub ) {
			$grouped[ (int) $sub['user_id'] ][ (int) $sub['product_id'] ]['subs'][] = $sub;
		}

		$records = array();
		foreach ( $user_ids as $user_id ) {
			if ( ! isset( $users[ $user_id ] ) ) {
				continue;
			}
			$candidates = array();
			foreach ( $grouped[ $user_id ] ?? array() as $product_id => $group ) {
				$candidates[] = $this->record( $user_id, (int) $product_id, $products[ (int) $product_id ] ?? '', $group['txns'] ?? array(), $group['subs'] ?? array(), $users[ $user_id ], $meta[ $user_id ] ?? array(), $customers[ $user_id ] ?? array(), $options );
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
	 * One product a reader bought, as a record.
	 *
	 * @param int                                     $user_id   User.
	 * @param int                                     $product   Product.
	 * @param string                                  $name      Product name.
	 * @param list<array<string,mixed>>               $txns      Paid transactions for it, oldest first.
	 * @param list<array<string,mixed>>               $subs      Subscriptions for it, newest first.
	 * @param array{email:string,display_name:string} $user      User.
	 * @param array<string,string>                    $meta      User meta.
	 * @param array<string,string>                    $customers Stripe customer meta by key.
	 * @param array<string,mixed>                     $options   mepr_options.
	 * @return array<string,mixed>
	 */
	private function record( int $user_id, int $product, string $name, array $txns, array $subs, array $user, array $meta, array $customers, array $options ): array {
		$lifetime = false;
		$latest   = '';
		foreach ( $txns as $txn ) {
			$end = SourceRecord::utc( (string) ( $txn['expires_at'] ?? '' ) );
			if ( '' === $end ) {
				$lifetime = true;
			} elseif ( '' === $latest || SourceRecord::time( $end ) > SourceRecord::time( $latest ) ) {
				$latest = $end;
			}
		}
		$expires = $lifetime ? '' : $latest;
		$access  = array() !== $txns && ( $lifetime || ! SourceRecord::ended( $latest, $this->now() ) );

		$sub = null;
		foreach ( array( 'active', 'suspended', 'cancelled', 'pending' ) as $wanted ) {
			foreach ( $subs as $candidate ) {
				if ( null === $sub && $wanted === (string) $candidate['status'] ) {
					$sub = $candidate;
				}
			}
		}
		$sub_status = null === $sub ? '' : (string) $sub['status'];

		if ( array() === $txns ) {
			$status = array( 'never_paid', __( 'No paid transaction', 'paywallproject' ), SourceRecord::SKIP );
		} elseif ( ! $access ) {
			$status = 'active' === $sub_status
				? array( 'overdue', __( 'Subscription active, but the paid period has ended', 'paywallproject' ), 'past_due' )
				: array( 'expired', __( 'Expired', 'paywallproject' ), SourceRecord::SKIP );
		} elseif ( 'active' === $sub_status ) {
			$status = array( 'active', __( 'Active, renewing', 'paywallproject' ), 'active' );
		} elseif ( 'suspended' === $sub_status ) {
			$status = array( 'suspended', __( 'Suspended (paused)', 'paywallproject' ), 'past_due' );
		} elseif ( 'cancelled' === $sub_status ) {
			$status = array( 'cancelled', __( 'Canceled: access until the end date', 'paywallproject' ), 'canceled' );
		} elseif ( $lifetime ) {
			$status = array( 'lifetime', __( 'Paid once, never expires', 'paywallproject' ), 'active' );
		} else {
			$status = array( 'one_time', __( 'Paid once, until the end date', 'paywallproject' ), 'active' );
		}

		$last_txn     = array() !== $txns ? $txns[ count( $txns ) - 1 ] : array();
		$method       = (string) ( null !== $sub ? $sub['gateway'] : ( $last_txn['gateway'] ?? '' ) );
		$integrations = is_array( $options['integrations'] ?? null ) ? $options['integrations'] : array();
		$integration  = is_array( $integrations[ $method ] ?? null ) ? $integrations[ $method ] : array();
		$class        = (string) ( $integration['gateway'] ?? '' );
		$stripe       = str_contains( $class, 'Stripe' );
		$billing      = null !== $sub && in_array( $sub_status, array( 'active', 'suspended' ), true );

		$customer = '';
		$sub_id   = '';
		$note     = '';
		if ( $stripe ) {
			$subscr = null === $sub ? '' : (string) $sub['subscr_id'];
			if ( str_starts_with( $subscr, 'sub_' ) ) {
				$sub_id = $subscr;
			} elseif ( str_starts_with( $subscr, 'cus_' ) ) {
				// Old MemberPress versions keyed Stripe subscriptions by customer.
				$customer = $subscr;
			}
			if ( '' === $customer ) {
				$customer = $this->customer( $customers, $method, (string) ( $options['currency_code'] ?? '' ) );
			}
		}
		$resubscribe = ! $stripe && $billing && ! in_array( $method, array( '', 'manual', 'free' ), true );
		if ( $resubscribe ) {
			$label = (string) ( $integration['label'] ?? '' );
			$note  = sprintf(
				/* translators: %s: payment method, such as PayPal. */
				__( 'Billed through %s by MemberPress: cancel these renewals there so the reader isn\'t charged twice.', 'paywallproject' ),
				'' !== $label ? $label : ( '' !== $class ? $class : $method )
			);
		}

		$first = (string) ( $meta['first_name'] ?? '' );
		$last  = (string) ( $meta['last_name'] ?? '' );
		if ( '' === $first && '' === $last ) {
			list( $first, $last ) = SourceRecord::split_name( $user['display_name'] );
		}

		return SourceRecord::make(
			array(
				'ref'             => 'MemberPress user ' . $user_id,
				'email'           => $user['email'],
				'first_name'      => $first,
				'last_name'       => $last,
				'plan_key'        => 'product:' . $product,
				/* translators: 1: membership name, 2: its ID. */
				'plan_label'      => sprintf( __( '%1$s (membership #%2$d)', 'paywallproject' ), '' !== $name ? $name : __( 'Deleted membership', 'paywallproject' ), $product ),
				'status_key'      => $status[0],
				'status_label'    => $status[1],
				'status'          => $status[2],
				'expires'         => $expires,
				'customer_id'     => $customer,
				'subscription_id' => $sub_id,
				'gateway'         => $stripe && ( '' !== $customer || '' !== $sub_id ) ? 'stripe' : 'manual',
				'resubscribe'     => $resubscribe,
				'level_hint'      => SourceRecord::level_by_name( $name, $this->levels ),
				'note'            => $note,
				'shipping'        => array(
					'name'        => '' !== (string) ( $meta['mepr-address-one'] ?? '' ) ? trim( $first . ' ' . $last ) : '',
					'line1'       => $meta['mepr-address-one'] ?? '',
					'line2'       => $meta['mepr-address-two'] ?? '',
					'city'        => $meta['mepr-address-city'] ?? '',
					'state'       => $meta['mepr-address-state'] ?? '',
					'postal_code' => $meta['mepr-address-zip'] ?? '',
					'country'     => $meta['mepr-address-country'] ?? '',
				),
			)
		);
	}

	/**
	 * The reader's Stripe customer for a payment method, in PaywallProject's
	 * Stripe mode.
	 *
	 * @param array<string,string> $customers Meta by key.
	 * @param string               $method    Payment method ID.
	 * @param string               $currency  Currency code.
	 */
	private function customer( array $customers, string $method, string $currency ): string {
		$found = '';
		foreach ( $customers as $key => $value ) {
			$rest = substr( $key, strlen( self::CUSTOMER_META ) );
			if ( '' === $method || ! str_starts_with( $rest, $method . '_' ) || ! str_starts_with( $value, 'cus_' ) ) {
				continue;
			}
			$rest   = substr( $rest, strlen( $method ) + 1 );
			$wanted = 'test' === $this->mode;
			if ( str_starts_with( $rest, 'test_' ) !== $wanted ) {
				continue;
			}
			$found = $value;
			if ( '' === $currency || str_ends_with( $key, '_' . $currency ) ) {
				return $value;
			}
		}
		return $found;
	}

	/**
	 * Members in the source.
	 */
	private function count(): int {
		$txn_table = $this->db->table( 'mepr_transactions' );
		return (int) $this->db->value( 'SELECT COUNT(DISTINCT user_id) FROM %i WHERE status IN (' . self::PAID . ')', array( $txn_table ) );
	}

	/**
	 * Now, or the test clock.
	 */
	private function now(): int {
		return null === $this->clock ? time() : (int) ( $this->clock )();
	}
}
