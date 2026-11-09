<?php
/**
 * Leaky Paywall's group accounts and payments, brought over after its readers.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Migration;

use PaywallProjectAccess\Domain\GroupAccount;
use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Groups\GroupService;
use PaywallProjectAccess\Migration\Sources\LeakyPaywallSource;
use PaywallProjectAccess\Migration\Sources\SourceDb;
use PaywallProjectAccess\Subscriptions\TransactionRepository;
use Throwable;

/**
 * The readers themselves come over through the import preview like any
 * other source. Two things Leaky Paywall keeps aren't readers, so they come
 * over here once the readers are in, using the same plan-to-level matches:
 *
 * - Group accounts (lp_group_account posts; the owner's user meta
 *   _leaky_paywall_group_owner and each member's _leaky_paywall_group_member
 *   hold the group's post ID). A group is recreated for an owner who now has
 *   the level their Leaky Paywall level was matched to. Members are attached
 *   as they were, active or pending, with no email.
 * - Payments (lp_transaction posts) are added to Transactions, once each.
 *
 * Both can run again: a group already made for its owner is reused, a member
 * already attached is skipped, and a payment already recorded is skipped.
 *
 * @package PaywallProjectAccess
 */
final class LeakyPaywallHistory {

	/** Payments per request. */
	public const PAGE = 100;

	/**
	 * @param SourceDb              $db           Database.
	 * @param TransactionRepository $transactions Transactions.
	 * @param GroupService          $groups       Group accounts.
	 * @param array<string,mixed>   $settings     Leaky Paywall's settings.
	 * @param string                $site         Multisite key suffix, or ''.
	 */
	public function __construct(
		private readonly SourceDb $db,
		private readonly TransactionRepository $transactions,
		private readonly GroupService $groups,
		private readonly array $settings,
		private readonly string $site = ''
	) {}

	/**
	 * Turn plan matches from the wizard into Leaky Paywall level ID → level ID.
	 * Keys are plan keys (level:3) or bare level IDs; anything else, and any
	 * level that isn't a positive ID, is dropped.
	 *
	 * @param array<mixed,mixed> $raw Plan key → level ID.
	 * @return array<string,int>
	 */
	public static function level_map( array $raw ): array {
		$map = array();
		foreach ( $raw as $key => $level ) {
			if ( ! is_scalar( $level ) || ! ctype_digit( trim( (string) $level ) ) || (int) $level < 1 ) {
				continue;
			}
			$key = sanitize_key( preg_replace( '/\Alevel:/', '', trim( (string) $key ) ) ?? '' );
			if ( '' !== $key && 'none' !== $key ) {
				$map[ $key ] = (int) $level;
			}
		}
		return $map;
	}

	/**
	 * Recreate the group accounts whose owner was imported.
	 *
	 * @param array<string,int> $level_map Leaky Paywall level ID → level ID.
	 * @return array{groups:int,created:int,members:int,skipped:list<array{group:int,reason:string}>}
	 */
	public function groups( array $level_map ): array {
		$result = array(
			'groups'  => 0,
			'created' => 0,
			'members' => 0,
			'skipped' => array(),
		);
		$ids    = array_map( 'intval', $this->db->col( 'SELECT ID FROM %i WHERE post_type = %s ORDER BY ID', array( $this->db->core( 'posts' ), 'lp_group_account' ) ) );
		$source = new LeakyPaywallSource( $this->db, array(), 'live', $this->settings, $this->site );
		foreach ( $ids as $lp_group ) {
			++$result['groups'];
			$owner = $this->users_with( '_leaky_paywall_group_owner', $lp_group );
			if ( array() === $owner ) {
				$result['skipped'][] = array(
					'group'  => $lp_group,
					'reason' => 'no_owner',
				);
				continue;
			}
			$owner_id = $owner[0];
			$keys     = $source->keys( 'level_id' );
			$stored   = $this->db->user_meta( array( $owner_id ), $keys )[ $owner_id ] ?? array();
			$old      = '';
			foreach ( $keys as $key ) {
				$old = trim( (string) ( $stored[ $key ] ?? '' ) );
				if ( '' !== $old ) {
					break;
				}
			}
			$level_id = '' === $old ? 0 : (int) ( $level_map[ sanitize_key( $old ) ] ?? 0 );
			if ( 0 === $level_id ) {
				$result['skipped'][] = array(
					'group'  => $lp_group,
					'reason' => 'owner_level_not_matched',
				);
				continue;
			}
			if ( (int) get_user_meta( $owner_id, Subscriber::META_LEVEL_ID, true ) !== $level_id ) {
				$result['skipped'][] = array(
					'group'  => $lp_group,
					'reason' => 'owner_not_imported',
				);
				continue;
			}

			$had   = (int) get_user_meta( $owner_id, GroupAccount::USER_META_GROUP_ID, true );
			$user  = $this->db->users( array( $owner_id ) )[ $owner_id ] ?? null;
			$name  = null === $user ? 'Group ' . $lp_group : ( '' !== $user['display_name'] ? $user['display_name'] : $user['email'] );
			$seats = max( 1, (int) ( $this->post_meta( array( $lp_group ) )[ $lp_group ]['_seats'] ?? 0 ) );
			try {
				$group = $this->groups->create_group( $owner_id, $name, $level_id, $seats );
			} catch ( Throwable $e ) {
				$result['skipped'][] = array(
					'group'  => $lp_group,
					'reason' => 'create_failed',
				);
				continue;
			}
			if ( $had !== (int) $group->id ) {
				++$result['created'];
			}

			$members  = $this->users_with( '_leaky_paywall_group_member', $lp_group );
			$statuses = $this->db->user_meta( $members, array( '_leaky_paywall_group_member_status' ) );
			foreach ( $members as $member_id ) {
				if ( $member_id === $owner_id || (int) get_user_meta( $member_id, GroupAccount::USER_META_GROUP_ID, true ) === (int) $group->id ) {
					continue;
				}
				$status = 'pending' === ( $statuses[ $member_id ]['_leaky_paywall_group_member_status'] ?? '' ) ? GroupAccount::MEMBER_STATUS_PENDING : GroupAccount::MEMBER_STATUS_ACTIVE;
				// Attached directly, with no email and no seat check, so the group stays as it was.
				update_user_meta( $member_id, GroupAccount::USER_META_GROUP_ID, (int) $group->id );
				update_user_meta( $member_id, GroupAccount::USER_META_ROLE, GroupAccount::ROLE_MEMBER );
				update_user_meta( $member_id, GroupAccount::USER_META_STATUS, $status );
				update_user_meta( $member_id, GroupAccount::USER_META_ADDED, time() );
				if ( GroupAccount::MEMBER_STATUS_PENDING === $status ) {
					// Lets the owner send the invitation again later.
					update_user_meta( $member_id, GroupAccount::USER_META_INVITE_KEY, bin2hex( random_bytes( 16 ) ) );
				}
				++$result['members'];
			}
		}
		return $result;
	}

	/**
	 * Add one page of Leaky Paywall payments to Transactions.
	 *
	 * @param array<string,int> $level_map Leaky Paywall level ID → level ID.
	 * @param int               $offset    Payments already handled.
	 * @param int               $limit     Payments in this page.
	 * @return array{total:int,processed:int,recorded:int,next_offset:int,done:bool}
	 */
	public function payments( array $level_map, int $offset, int $limit = self::PAGE ): array {
		$posts    = $this->db->core( 'posts' );
		$total    = (int) $this->db->value( 'SELECT COUNT(*) FROM %i WHERE post_type = %s', array( $posts, 'lp_transaction' ) );
		$rows     = $this->db->rows( 'SELECT ID, post_date, post_date_gmt FROM %i WHERE post_type = %s ORDER BY ID LIMIT %d OFFSET %d', array( $posts, 'lp_transaction', max( 1, $limit ), max( 0, $offset ) ) );
		$ids      = array_map( static fn( array $row ): int => (int) $row['ID'], $rows );
		$meta     = $this->post_meta( $ids );
		$emails   = array_values( array_filter( array_unique( array_map( static fn( array $m ): string => strtolower( sanitize_email( (string) ( $m['_email'] ?? '' ) ) ), $meta ) ) ) );
		$users    = $this->user_ids_by_email( $emails );
		$currency = self::currency( (string) ( $this->settings['leaky_paywall_currency'] ?? 'USD' ) );
		$recorded = 0;
		foreach ( $rows as $row ) {
			$id      = (int) $row['ID'];
			$m       = $meta[ $id ] ?? array();
			$gateway = self::gateway( (string) ( $m['_gateway'] ?? '' ) );
			$txn_id  = sanitize_text_field( (string) ( $m['_gateway_txn_id'] ?? '' ) );
			$txn_id  = '' !== $txn_id ? $txn_id : 'lp_' . $id;
			if ( null !== $this->transactions->find_by_gateway_txn( $gateway, $txn_id ) ) {
				continue;
			}
			$email  = strtolower( sanitize_email( (string) ( $m['_email'] ?? '' ) ) );
			$old    = trim( (string) ( $m['_level_id'] ?? '' ) );
			$status = (string) ( $m['_transaction_status'] ?? '' );
			$status = '' !== $status ? $status : (string) ( $m['_status'] ?? '' );
			$date   = (string) ( $row['post_date_gmt'] ?? '' );
			$this->transactions->record(
				array(
					'user_id'        => $users[ $email ] ?? 0,
					// Never read a missing level as level 0.
					'level_id'       => '' === $old ? 0 : (int) ( $level_map[ sanitize_key( $old ) ] ?? 0 ),
					'gateway'        => $gateway,
					'gateway_txn_id' => $txn_id,
					'amount'         => (float) ( $m['_price'] ?? 0 ),
					'currency'       => '' !== (string) ( $m['_currency'] ?? '' ) ? self::currency( (string) $m['_currency'] ) : $currency,
					'status'         => self::payment_status( $status ),
					'metadata'       => array(
						'source'                       => 'leaky_paywall',
						'leaky_paywall_transaction_id' => $id,
						'leaky_paywall_level_id'       => $old,
						'leaky_paywall_status'         => (string) ( $m['_status'] ?? '' ),
						'leaky_paywall_gateway'        => (string) ( $m['_gateway'] ?? '' ),
						'email'                        => $email,
						'subscriber_id'                => (string) ( $m['_subscriber_id'] ?? '' ),
						'coupon_code'                  => (string) ( $m['_coupon_code'] ?? '' ),
						'is_recurring'                 => (bool) ( $m['_is_recurring'] ?? false ),
					),
					'created_at'     => '' !== $date && ! str_starts_with( $date, '0000-00-00' ) ? $date : (string) ( $row['post_date'] ?? current_time( 'mysql', true ) ),
				)
			);
			++$recorded;
		}
		$next = $offset + count( $rows );
		return array(
			'total'       => $total,
			'processed'   => count( $rows ),
			'recorded'    => $recorded,
			'next_offset' => $next,
			'done'        => array() === $rows || $next >= $total,
		);
	}

	/**
	 * Users whose meta key holds a group's post ID.
	 *
	 * @param string $key      Meta key.
	 * @param int    $lp_group Group post ID.
	 * @return list<int>
	 */
	private function users_with( string $key, int $lp_group ): array {
		return array_map( 'intval', $this->db->col( 'SELECT DISTINCT user_id FROM %i WHERE meta_key = %s AND meta_value = %s ORDER BY user_id', array( $this->db->core( 'usermeta' ), $key, (string) $lp_group ) ) );
	}

	/**
	 * Post meta by post ID, first value per key.
	 *
	 * @param int[] $ids Posts.
	 * @return array<int,array<string,string>>
	 */
	private function post_meta( array $ids ): array {
		if ( array() === $ids ) {
			return array();
		}
		$meta = array();
		foreach ( $this->db->rows( 'SELECT post_id, meta_key, meta_value FROM %i WHERE post_id IN (' . SourceDb::ints( count( $ids ) ) . ') ORDER BY meta_id', array_merge( array( $this->db->core( 'postmeta' ) ), $ids ) ) as $row ) {
			$meta[ (int) $row['post_id'] ][ (string) $row['meta_key'] ] ??= (string) $row['meta_value'];
		}
		return $meta;
	}

	/**
	 * Account IDs by lowercase email.
	 *
	 * @param string[] $emails Emails.
	 * @return array<string,int>
	 */
	private function user_ids_by_email( array $emails ): array {
		if ( array() === $emails ) {
			return array();
		}
		$ids = array();
		foreach ( $this->db->rows( 'SELECT ID, user_email FROM %i WHERE user_email IN (' . SourceDb::strings( count( $emails ) ) . ')', array_merge( array( $this->db->core( 'users' ) ), $emails ) ) as $row ) {
			$ids[ strtolower( (string) $row['user_email'] ) ] = (int) $row['ID'];
		}
		return $ids;
	}

	/**
	 * Leaky Paywall's gateway as the slug Transactions uses.
	 *
	 * @param string $gateway Gateway.
	 */
	private static function gateway( string $gateway ): string {
		$gateway = str_replace( array( ' ', '-' ), '_', strtolower( trim( $gateway ) ) );
		return match ( $gateway ) {
			'' => 'manual',
			'free_registration', 'free' => 'free_registration',
			'paypal_standard', 'paypal' => 'paypal_standard',
			default => sanitize_key( $gateway ),
		};
	}

	/**
	 * Leaky Paywall's payment status as Transactions' status.
	 *
	 * @param string $status Status.
	 */
	private static function payment_status( string $status ): string {
		$status = sanitize_key( $status );
		return match ( $status ) {
			'complete', 'completed', 'active', 'paid', 'succeeded', 'success' => 'succeeded',
			'incomplete', 'pending', '' => 'pending',
			'failed', 'failure', 'canceled', 'cancelled' => 'failed',
			default => $status,
		};
	}

	/**
	 * An upper-case currency code, USD when empty.
	 *
	 * @param string $currency Currency.
	 */
	private static function currency( string $currency ): string {
		$currency = strtoupper( (string) preg_replace( '/[^A-Za-z0-9]/', '', $currency ) );
		return '' !== $currency ? $currency : 'USD';
	}
}
