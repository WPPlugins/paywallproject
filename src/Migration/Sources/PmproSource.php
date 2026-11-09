<?php
/**
 * Paid Memberships Pro, read from its tables on this site.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Migration\Sources;

use Closure;

/**
 * Reads Paid Memberships Pro's members straight from its tables, so it works
 * with the plugin deactivated too. Nothing in its tables is changed.
 *
 * - pmpro_memberships_users: one row per membership, with status "active"
 *   for the current one and enddate (UTC) when it ends.
 * - pmpro_subscriptions (PMPro 3.0+): the gateway subscription, with
 *   subscription_transaction_id (sub_… for Stripe) and next_payment_date
 *   (UTC). Older versions keep it on pmpro_membership_orders instead.
 * - pmpro_membership_levels: level names.
 * - User meta pmpro_stripe_customerid: the Stripe customer.
 *
 * @package PaywallProjectAccess
 */
final class PmproSource implements ImportSource {

	private const BILLING = array( 'pmpro_bfirstname', 'pmpro_blastname', 'pmpro_baddress1', 'pmpro_baddress2', 'pmpro_bcity', 'pmpro_bstate', 'pmpro_bzipcode', 'pmpro_bcountry', 'pmpro_bphone' );

	private const SHIPPING = array( 'pmpro_sfirstname', 'pmpro_slastname', 'pmpro_saddress1', 'pmpro_saddress2', 'pmpro_scity', 'pmpro_sstate', 'pmpro_szipcode', 'pmpro_scountry' );

	/**
	 * Level names by ID, read once.
	 *
	 * @var array<int,string>|null
	 */
	private ?array $level_names = null;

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
		return 'pmpro';
	}

	/**
	 * Name people know the source by.
	 */
	public function label(): string {
		return 'Paid Memberships Pro';
	}

	/**
	 * What this source holds, or null when there is nothing to import.
	 *
	 * @return array{members:int|null,summary:string}|null
	 */
	public function detect(): ?array {
		$table = $this->db->table( 'pmpro_memberships_users' );
		if ( ! $this->db->exists( $table ) ) {
			return null;
		}
		$members = (int) $this->db->value( 'SELECT COUNT(DISTINCT user_id) FROM %i', array( $table ) );
		if ( 0 === $members ) {
			return null;
		}
		$active = (int) $this->db->value( "SELECT COUNT(DISTINCT user_id) FROM %i WHERE status = 'active'", array( $table ) );
		return array(
			'members' => $members,
			/* translators: 1: members, 2: members with an active membership. */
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
		$table    = $this->db->table( 'pmpro_memberships_users' );
		$user_ids = array_map(
			'intval',
			$this->db->col( 'SELECT DISTINCT user_id FROM %i WHERE user_id > %d ORDER BY user_id LIMIT %d', array( $table, (int) $cursor, $limit ) )
		);
		$total    = '' === $cursor ? (int) $this->db->value( 'SELECT COUNT(DISTINCT user_id) FROM %i', array( $table ) ) : null;
		if ( array() === $user_ids ) {
			return array(
				'records'     => array(),
				'next_cursor' => null,
				'total'       => $total,
			);
		}

		$in          = SourceDb::ints( count( $user_ids ) );
		$memberships = $this->db->rows(
			'SELECT id, user_id, membership_id, status, enddate FROM %i WHERE user_id IN (' . $in . ') ORDER BY id',
			array_merge( array( $table ), $user_ids )
		);
		$subs        = $this->subscriptions( $user_ids );
		$users       = $this->db->users( $user_ids );
		$meta        = $this->db->user_meta( $user_ids, array_merge( array( 'first_name', 'last_name', 'pmpro_stripe_customerid' ), self::BILLING, self::SHIPPING ) );

		$by_user = array();
		foreach ( $memberships as $row ) {
			$by_user[ (int) $row['user_id'] ][] = $row;
		}

		$records = array();
		foreach ( $user_ids as $user_id ) {
			if ( ! isset( $users[ $user_id ], $by_user[ $user_id ] ) ) {
				continue;
			}
			$rows   = $by_user[ $user_id ];
			$active = array_values( array_filter( $rows, static fn( array $row ): bool => 'active' === (string) $row['status'] ) );
			// Only the current memberships matter; without one, the latest ended one.
			$rows      = array() !== $active ? $active : array( end( $rows ) );
			$candidate = array();
			foreach ( $rows as $row ) {
				$candidate[] = $this->record( $row, $subs[ $user_id ] ?? array(), $users[ $user_id ], $meta[ $user_id ] ?? array() );
			}
			$best = SourceRecord::best( $candidate );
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
	 * Each user's gateway subscriptions, newest first.
	 *
	 * @param int[] $user_ids Users.
	 * @return array<int,list<array<string,mixed>>>
	 */
	private function subscriptions( array $user_ids ): array {
		$in    = SourceDb::ints( count( $user_ids ) );
		$table = $this->db->table( 'pmpro_subscriptions' );
		if ( $this->db->exists( $table ) ) {
			$rows = $this->db->rows(
				'SELECT id, user_id, membership_level_id, gateway, gateway_environment, subscription_transaction_id, status, enddate, next_payment_date FROM %i WHERE user_id IN (' . $in . ') ORDER BY id DESC',
				array_merge( array( $table ), $user_ids )
			);
		} else {
			// Before PMPro 3.0 the subscription lived only on its orders.
			$orders = $this->db->table( 'pmpro_membership_orders' );
			$rows   = ! $this->db->exists( $orders ) ? array() : array_map(
				static fn( array $row ): array => array(
					'id'                          => $row['id'],
					'user_id'                     => $row['user_id'],
					'membership_level_id'         => $row['membership_id'],
					'gateway'                     => $row['gateway'],
					'gateway_environment'         => $row['gateway_environment'],
					'subscription_transaction_id' => $row['subscription_transaction_id'],
					'status'                      => 'success' === (string) $row['status'] ? 'active' : 'cancelled',
					'enddate'                     => null,
					'next_payment_date'           => null,
				),
				$this->db->rows(
					"SELECT id, user_id, membership_id, gateway, gateway_environment, subscription_transaction_id, status FROM %i WHERE user_id IN ({$in}) AND subscription_transaction_id <> '' ORDER BY id DESC",
					array_merge( array( $orders ), $user_ids )
				)
			);
		}
		$by_user = array();
		foreach ( $rows as $row ) {
			$by_user[ (int) $row['user_id'] ][] = $row;
		}
		return $by_user;
	}

	/**
	 * One membership as a record.
	 *
	 * @param array<string,mixed>                     $row   Membership row.
	 * @param list<array<string,mixed>>               $subs  The user's subscriptions, newest first.
	 * @param array{email:string,display_name:string} $user User.
	 * @param array<string,string>                    $meta  User meta.
	 * @return array<string,mixed>
	 */
	private function record( array $row, array $subs, array $user, array $meta ): array {
		$level_id = (int) $row['membership_id'];
		$name     = $this->level_name( $level_id );
		$sub      = null;
		foreach ( $subs as $candidate ) {
			if ( (int) $candidate['membership_level_id'] === $level_id && ( null === $sub || ( self::running( $candidate ) && ! self::running( $sub ) ) ) ) {
				$sub = $candidate;
			}
		}
		$renewing = null !== $sub && self::running( $sub );
		$end      = SourceRecord::utc( (string) ( $row['enddate'] ?? '' ) );
		$expires  = '' !== $end ? $end : ( $renewing ? SourceRecord::utc( (string) ( $sub['next_payment_date'] ?? '' ) ) : '' );

		if ( 'active' !== (string) $row['status'] || SourceRecord::ended( $expires, $this->now() ) ) {
			$raw    = sanitize_key( (string) $row['status'] );
			$raw    = 'active' === $raw ? 'expired' : $raw;
			$status = array(
				'ended_' . $raw,
				/* translators: %s: Paid Memberships Pro's status, such as expired or cancelled. */
				sprintf( __( 'Ended (%s)', 'paywallproject' ), $raw ),
				SourceRecord::SKIP,
			);
		} elseif ( $renewing ) {
			$status = array( 'active_renewing', __( 'Active, renewing', 'paywallproject' ), 'active' );
		} elseif ( '' !== $end && null !== $sub ) {
			$status = array( 'active_cancelled', __( 'Active, canceled: access until the end date', 'paywallproject' ), 'pending_cancel' );
		} elseif ( '' !== $end ) {
			$status = array( 'active_until', __( 'Active until the end date', 'paywallproject' ), 'active' );
		} else {
			$status = array( 'active_no_end', __( 'Active, no end date', 'paywallproject' ), 'active' );
		}

		$gateway     = 'manual';
		$customer    = '';
		$sub_id      = '';
		$resubscribe = false;
		$note        = '';
		if ( null !== $sub ) {
			$sub_gateway = sanitize_key( (string) $sub['gateway'] );
			if ( 'stripe' === $sub_gateway ) {
				$gateway  = 'stripe';
				$sub_id   = str_starts_with( (string) $sub['subscription_transaction_id'], 'sub_' ) ? (string) $sub['subscription_transaction_id'] : '';
				$customer = str_starts_with( (string) ( $meta['pmpro_stripe_customerid'] ?? '' ), 'cus_' ) ? (string) $meta['pmpro_stripe_customerid'] : '';
				$sandbox  = 'sandbox' === (string) $sub['gateway_environment'];
				$testing  = 'test' === $this->mode;
				if ( $testing !== $sandbox ) {
					$note = $sandbox
						? __( 'This Stripe subscription is in test (sandbox) mode, but PaywallProject is in live mode, so it can\'t be found.', 'paywallproject' )
						: __( 'This Stripe subscription is in live mode, but PaywallProject is in test mode, so it can\'t be found.', 'paywallproject' );
				}
			} elseif ( '' !== $sub_gateway && 'free' !== $sub_gateway && $renewing ) {
				$resubscribe = true;
				/* translators: %s: payment gateway, such as PayPal Express. */
				$note = sprintf( __( 'Billed through %s by Paid Memberships Pro: cancel these renewals there so the reader isn\'t charged twice.', 'paywallproject' ), SourceRecord::gateway_name( $sub_gateway ) );
			}
		}

		$first = (string) ( $meta['first_name'] ?? '' );
		$last  = (string) ( $meta['last_name'] ?? '' );
		if ( '' === $first && '' === $last ) {
			$first = (string) ( $meta['pmpro_bfirstname'] ?? '' );
			$last  = (string) ( $meta['pmpro_blastname'] ?? '' );
		}
		if ( '' === $first && '' === $last ) {
			list( $first, $last ) = SourceRecord::split_name( $user['display_name'] );
		}
		$ship = '' !== (string) ( $meta['pmpro_saddress1'] ?? '' ) ? 's' : 'b';

		return SourceRecord::make(
			array(
				'ref'             => 'PMPro user ' . (int) $row['user_id'],
				'email'           => $user['email'],
				'first_name'      => $first,
				'last_name'       => $last,
				'plan_key'        => 'level:' . $level_id,
				/* translators: 1: level name, 2: level ID. */
				'plan_label'      => sprintf( __( '%1$s (level #%2$d)', 'paywallproject' ), '' !== $name ? $name : __( 'Deleted level', 'paywallproject' ), $level_id ),
				'status_key'      => $status[0],
				'status_label'    => $status[1],
				'status'          => $status[2],
				'expires'         => $expires,
				'customer_id'     => $customer,
				'subscription_id' => $sub_id,
				'gateway'         => $gateway,
				'resubscribe'     => $resubscribe,
				'level_hint'      => SourceRecord::level_by_name( $name, $this->levels ),
				'note'            => $note,
				'phone'           => (string) ( $meta['pmpro_bphone'] ?? '' ),
				'shipping'        => array(
					'name'        => trim( ( $meta[ 'pmpro_' . $ship . 'firstname' ] ?? '' ) . ' ' . ( $meta[ 'pmpro_' . $ship . 'lastname' ] ?? '' ) ),
					'line1'       => $meta[ 'pmpro_' . $ship . 'address1' ] ?? '',
					'line2'       => $meta[ 'pmpro_' . $ship . 'address2' ] ?? '',
					'city'        => $meta[ 'pmpro_' . $ship . 'city' ] ?? '',
					'state'       => $meta[ 'pmpro_' . $ship . 'state' ] ?? '',
					'postal_code' => $meta[ 'pmpro_' . $ship . 'zipcode' ] ?? '',
					'country'     => $meta[ 'pmpro_' . $ship . 'country' ] ?? '',
				),
			)
		);
	}

	/**
	 * Whether a gateway subscription still bills. PMPro's status column
	 * defaults to "active", and a subscription whose first sync with its
	 * gateway failed is saved with an empty status, so anything not
	 * "cancelled" counts as running.
	 *
	 * @param array<string,mixed> $sub Subscription row.
	 */
	private static function running( array $sub ): bool {
		return 'cancelled' !== (string) $sub['status'];
	}

	/**
	 * @param int $level_id PMPro level.
	 */
	private function level_name( int $level_id ): string {
		if ( null === $this->level_names ) {
			$this->level_names = array();
			$table             = $this->db->table( 'pmpro_membership_levels' );
			if ( $this->db->exists( $table ) ) {
				foreach ( $this->db->rows( 'SELECT id, name FROM %i', array( $table ) ) as $row ) {
					$this->level_names[ (int) $row['id'] ] = (string) $row['name'];
				}
			}
		}
		return $this->level_names[ $level_id ] ?? '';
	}

	/**
	 * Now, or the test clock.
	 */
	private function now(): int {
		return null === $this->clock ? time() : (int) ( $this->clock )();
	}
}
