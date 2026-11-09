<?php
/**
 * Restrict Content Pro and the free Restrict Content 3+, read from their tables.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Migration\Sources;

use Closure;

/**
 * Reads Restrict Content's memberships straight from its tables, so it works
 * with the plugin deactivated too. Nothing in its tables is changed.
 *
 * - rcp_memberships: one row per membership. object_id is the level,
 *   expiration_date is in the site's time zone (empty for "never"), and a
 *   Stripe membership carries gateway_customer_id and
 *   gateway_subscription_id.
 * - rcp_customers: maps older memberships without user_id to their user.
 * - restrict_content_pro: level names. It has no site prefix when the
 *   plugin is network-activated.
 *
 * @package PaywallProjectAccess
 */
final class RestrictContentSource implements ImportSource {

	private const STRIPE = array( 'stripe', 'stripe_checkout', 'stripe_elements' );

	private const NO_BILLING = array( '', 'manual', 'free' );

	/**
	 * Level names by ID, read once.
	 *
	 * @var array<int,string>|null
	 */
	private ?array $level_names = null;

	/**
	 * @param SourceDb                                    $db     Database.
	 * @param list<array{id:int,name:string,slug:string}> $levels Levels here, for hints.
	 * @param Closure|null                                $clock  `fn(): int`, for tests.
	 */
	public function __construct(
		private readonly SourceDb $db,
		private readonly array $levels,
		private readonly ?Closure $clock = null
	) {}

	/**
	 * Source ID.
	 */
	public function id(): string {
		return 'rcp';
	}

	/**
	 * Name people know the source by.
	 */
	public function label(): string {
		return 'Restrict Content Pro';
	}

	/**
	 * What this source holds, or null when there is nothing to import.
	 *
	 * @return array{members:int|null,summary:string}|null
	 */
	public function detect(): ?array {
		$table = $this->db->table( 'rcp_memberships' );
		if ( ! $this->db->exists( $table ) ) {
			return null;
		}
		$members = $this->count();
		if ( 0 === $members ) {
			return null;
		}
		$active = (int) $this->db->value( "SELECT COUNT(*) FROM %i WHERE status IN ('active', 'cancelled') AND ( disabled IS NULL OR disabled = 0 )", array( $table ) );
		return array(
			'members' => $members,
			/* translators: 1: members, 2: memberships that still give access. */
			'summary' => sprintf( __( '%1$d members, %2$d active or canceled memberships.', 'paywallproject' ), $members, $active ),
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
		$user     = $this->user_sql();
		$user_ids = array_map(
			'intval',
			$this->db->col(
				"SELECT DISTINCT {$user} AS uid FROM %i m LEFT JOIN %i c ON c.id = m.customer_id WHERE {$user} > %d ORDER BY uid LIMIT %d",
				array( $this->db->table( 'rcp_memberships' ), $this->db->table( 'rcp_customers' ), (int) $cursor, $limit )
			)
		);
		$total    = '' === $cursor ? $this->count() : null;
		if ( array() === $user_ids ) {
			return array(
				'records'     => array(),
				'next_cursor' => null,
				'total'       => $total,
			);
		}

		$rows  = $this->db->rows(
			"SELECT m.id, {$user} AS uid, m.object_id, m.status, m.expiration_date, m.auto_renew, m.gateway, m.gateway_customer_id, m.gateway_subscription_id, m.disabled FROM %i m LEFT JOIN %i c ON c.id = m.customer_id WHERE {$user} IN (" . SourceDb::ints( count( $user_ids ) ) . ') ORDER BY m.id',
			array_merge( array( $this->db->table( 'rcp_memberships' ), $this->db->table( 'rcp_customers' ) ), $user_ids )
		);
		$users = $this->db->users( $user_ids );
		$meta  = $this->db->user_meta( $user_ids, array( 'first_name', 'last_name' ) );

		$by_user = array();
		foreach ( $rows as $row ) {
			$uid = (int) $row['uid'];
			if ( isset( $users[ $uid ] ) ) {
				$by_user[ $uid ][] = $this->record( $row, $users[ $uid ], $meta[ $uid ] ?? array() );
			}
		}
		$records = array();
		foreach ( $user_ids as $uid ) {
			$best = SourceRecord::best( $by_user[ $uid ] ?? array() );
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
	 * One membership as a record.
	 *
	 * @param array<string,mixed>                     $row  Membership.
	 * @param array{email:string,display_name:string} $user User.
	 * @param array<string,string>                    $meta User meta.
	 * @return array<string,mixed>
	 */
	private function record( array $row, array $user, array $meta ): array {
		$level_id = (int) $row['object_id'];
		$name     = $this->level_name( $level_id );
		$expires  = SourceRecord::local( (string) ( $row['expiration_date'] ?? '' ) );
		$ended    = SourceRecord::ended( $expires, $this->now() );
		$state    = sanitize_key( (string) $row['status'] );
		$renews   = '1' === (string) $row['auto_renew'];

		if ( '1' === (string) ( $row['disabled'] ?? '' ) ) {
			$status = array( 'disabled', __( 'Disabled', 'paywallproject' ), SourceRecord::SKIP );
		} elseif ( 'pending' === $state ) {
			$status = array( 'pending', __( 'Pending (never paid)', 'paywallproject' ), SourceRecord::SKIP );
		} elseif ( 'expired' === $state || $ended ) {
			$status = array( 'expired', __( 'Expired', 'paywallproject' ), SourceRecord::SKIP );
		} elseif ( 'cancelled' === $state ) {
			$status = array( 'cancelled', __( 'Canceled: access until the end date', 'paywallproject' ), 'canceled' );
		} elseif ( 'active' === $state ) {
			$status = $renews
				? array( 'active_renewing', __( 'Active, renewing', 'paywallproject' ), 'active' )
				: array( 'active', __( 'Active, not renewing', 'paywallproject' ), 'active' );
		} else {
			/* translators: %s: Restrict Content's membership status. */
			$status = array( 'other_' . $state, sprintf( __( 'Other (%s)', 'paywallproject' ), $state ), SourceRecord::SKIP );
		}

		$gateway     = sanitize_key( (string) $row['gateway'] );
		$stripe      = in_array( $gateway, self::STRIPE, true );
		$customer    = (string) ( $row['gateway_customer_id'] ?? '' );
		$sub         = (string) ( $row['gateway_subscription_id'] ?? '' );
		$resubscribe = ! $stripe && ! in_array( $gateway, self::NO_BILLING, true ) && $renews && 'active' === $state && ! $ended;
		$name_parts  = array( (string) ( $meta['first_name'] ?? '' ), (string) ( $meta['last_name'] ?? '' ) );
		if ( '' === implode( '', $name_parts ) ) {
			$name_parts = SourceRecord::split_name( $user['display_name'] );
		}

		return SourceRecord::make(
			array(
				'ref'             => 'Restrict Content membership ' . (int) $row['id'],
				'email'           => $user['email'],
				'first_name'      => $name_parts[0],
				'last_name'       => $name_parts[1],
				'plan_key'        => 'level:' . $level_id,
				/* translators: 1: membership level name, 2: level ID. */
				'plan_label'      => sprintf( __( '%1$s (level #%2$d)', 'paywallproject' ), '' !== $name ? $name : __( 'Deleted level', 'paywallproject' ), $level_id ),
				'status_key'      => $status[0],
				'status_label'    => $status[1],
				'status'          => $status[2],
				'expires'         => $expires,
				'customer_id'     => $stripe && str_starts_with( $customer, 'cus_' ) ? $customer : '',
				'subscription_id' => $stripe && str_starts_with( $sub, 'sub_' ) ? $sub : '',
				'gateway'         => $stripe ? 'stripe' : 'manual',
				'resubscribe'     => $resubscribe,
				'level_hint'      => SourceRecord::level_by_name( $name, $this->levels ),
				'note'            => $resubscribe
					/* translators: %s: payment gateway, such as PayPal Express. */
					? sprintf( __( 'Billed through %s by Restrict Content: cancel these renewals there so the reader isn\'t charged twice.', 'paywallproject' ), SourceRecord::gateway_name( $gateway ) )
					: '',
			)
		);
	}

	/**
	 * The membership's user, from the row or, for old rows, its customer.
	 */
	private function user_sql(): string {
		return 'COALESCE(m.user_id, c.user_id)';
	}

	/**
	 * Members in the source.
	 */
	private function count(): int {
		$user = $this->user_sql();
		return (int) $this->db->value(
			"SELECT COUNT(DISTINCT {$user}) FROM %i m LEFT JOIN %i c ON c.id = m.customer_id",
			array( $this->db->table( 'rcp_memberships' ), $this->db->table( 'rcp_customers' ) )
		);
	}

	/**
	 * @param int $level_id Level.
	 */
	private function level_name( int $level_id ): string {
		if ( null === $this->level_names ) {
			$this->level_names = array();
			foreach ( array( $this->db->table( 'restrict_content_pro' ), 'restrict_content_pro' ) as $table ) {
				if ( $this->db->exists( $table ) ) {
					foreach ( $this->db->rows( 'SELECT id, name FROM %i', array( $table ) ) as $row ) {
						$this->level_names[ (int) $row['id'] ] = (string) $row['name'];
					}
					break;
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
