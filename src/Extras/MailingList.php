<?php
/**
 * CSV downloads for shipping.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Extras;

use PaywallProjectAccess\Domain\ExtraOrder;
use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Subscriptions\LevelRepository;

/**
 * The print mailing list (readers on the plans and recurring extras the
 * publisher picks) and the orders-to-ship list, as CSV.
 *
 * @package PaywallProjectAccess
 */
final class MailingList {

	/**
	 * Constructor.
	 *
	 * @param ExtraRepository $extras Extras.
	 * @param ExtraOrders     $orders Orders.
	 * @param LevelRepository $levels Levels.
	 */
	public function __construct(
		private readonly ExtraRepository $extras,
		private readonly ExtraOrders $orders,
		private readonly LevelRepository $levels
	) {}

	/**
	 * One row per reader on a picked plan or holding a picked extra.
	 *
	 * @param int[]    $level_ids Plans.
	 * @param int[]    $extra_ids Recurring extras.
	 * @param string[] $statuses  Statuses to include.
	 * @return array<int,array<string,string>> Rows keyed by user id.
	 */
	public function rows( array $level_ids, array $extra_ids, array $statuses ): array {
		$rows      = array();
		$level_ids = array_values( array_filter( array_map( 'absint', $level_ids ) ) );
		$statuses  = array_values( array_intersect( $statuses, array( Subscriber::STATUS_ACTIVE, Subscriber::STATUS_TRIALING, Subscriber::STATUS_PENDING_CANCEL, Subscriber::STATUS_PAST_DUE, Subscriber::STATUS_CANCELED ) ) );
		if ( array() === $statuses ) {
			return array();
		}
		if ( array() !== $level_ids ) {
			$users = get_users(
				array(
					'fields'     => array( 'ID' ),
					'number'     => -1,
					'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- An export, run on demand.
						'relation' => 'AND',
						array(
							'key'     => Subscriber::META_LEVEL_ID,
							'value'   => array_map( 'strval', $level_ids ),
							'compare' => 'IN',
						),
						array(
							'key'     => Subscriber::META_STATUS,
							'value'   => $statuses,
							'compare' => 'IN',
						),
					),
				)
			);
			foreach ( $users as $user ) {
				$user_id = (int) $user->ID;
				$level   = $this->levels->find( (int) get_user_meta( $user_id, Subscriber::META_LEVEL_ID, true ) );
				$this->add( $rows, $user_id, __( 'Plan', 'paywallproject' ) . ': ' . ( $level ? $level->name : '' ), (int) get_user_meta( $user_id, Subscriber::META_EXPIRES, true ), array() );
			}
		}
		$extra_statuses = array_values( array_intersect( $statuses, array( ExtraOrder::ACTIVE, ExtraOrder::PENDING_CANCEL, ExtraOrder::PAST_DUE, ExtraOrder::CANCELED ) ) );
		foreach ( $this->orders->recurring_for( $extra_ids, $extra_statuses ) as $order ) {
			$extra = $this->extras->find( $order->extra_id );
			$this->add( $rows, $order->user_id, __( 'Product', 'paywallproject' ) . ': ' . ( $extra ? $extra->name : '' ), $order->expires_at, $order->ship_to );
		}
		return $rows;
	}

	/**
	 * Add or extend a reader's row.
	 *
	 * @param array<int,array<string,string>> $rows    Rows so far.
	 * @param int                             $user_id Reader.
	 * @param string                          $reason  Why they are on the list.
	 * @param int                             $until   Paid-through date.
	 * @param array<string,string>            $ship_to Address on the order, if any.
	 * @return void
	 */
	private function add( array &$rows, int $user_id, string $reason, int $until, array $ship_to ): void {
		if ( isset( $rows[ $user_id ] ) ) {
			$rows[ $user_id ]['why'] .= '; ' . $reason;
			return;
		}
		$user    = get_userdata( $user_id );
		$saved   = get_user_meta( $user_id, '_ppaccess_shipping_address', true );
		$address = array() !== $ship_to ? $ship_to : ( is_array( $saved ) ? $saved : array() );
		$name    = (string) ( $address['name'] ?? '' );
		if ( '' === $name && $user ) {
			$name = trim( $user->first_name . ' ' . $user->last_name );
			$name = '' !== $name ? $name : $user->display_name;
		}
		$rows[ $user_id ] = array(
			'name'        => $name,
			'email'       => $user ? $user->user_email : '',
			'line1'       => (string) ( $address['line1'] ?? '' ),
			'line2'       => (string) ( $address['line2'] ?? '' ),
			'city'        => (string) ( $address['city'] ?? '' ),
			'state'       => (string) ( $address['state'] ?? '' ),
			'postal_code' => (string) ( $address['postal_code'] ?? '' ),
			'country'     => (string) ( $address['country'] ?? '' ),
			'why'         => $reason,
			'until'       => $until > 0 ? gmdate( 'Y-m-d', $until ) : '',
		);
	}

	/**
	 * The mailing list as a CSV: file name, header, rows. Readers with no
	 * address come first, so they are seen.
	 *
	 * @param int[]    $level_ids Plans.
	 * @param int[]    $extra_ids Recurring extras.
	 * @param string[] $statuses  Statuses.
	 * @return array{0:string,1:string[],2:array<int,array<int,string>>}
	 */
	public function mailing_csv( array $level_ids, array $extra_ids, array $statuses ): array {
		$rows = array_values( $this->rows( $level_ids, $extra_ids, $statuses ) );
		usort(
			$rows,
			static function ( array $a, array $b ): int {
				$missing = ( '' === $a['line1'] ? 0 : 1 ) <=> ( '' === $b['line1'] ? 0 : 1 );
				return 0 !== $missing ? $missing : strcmp( $a['name'], $b['name'] );
			}
		);
		return array(
			'print-mailing-list-' . gmdate( 'Y-m-d' ) . '.csv',
			array( 'Name', 'Email', 'Address line 1', 'Address line 2', 'City', 'State', 'Postal code', 'Country', 'On the list for', 'Paid through' ),
			array_map( 'array_values', $rows ),
		);
	}

	/**
	 * Orders waiting to ship as a CSV: file name, header, rows.
	 *
	 * @return array{0:string,1:string[],2:array<int,array<int,string>>}
	 */
	public function orders_csv(): array {
		$out = array();
		foreach ( $this->orders->to_ship() as $order ) {
			$extra = $this->extras->find( $order->extra_id );
			$user  = get_userdata( $order->user_id );
			$out[] = array(
				(string) $order->id,
				gmdate( 'Y-m-d', (int) strtotime( $order->created_at . ' UTC' ) ),
				$extra ? $extra->name : '',
				$order->size,
				(string) $order->quantity,
				(string) ( $order->ship_to['name'] ?? '' ),
				$user ? $user->user_email : ExtraService::buyer_contact( $order )['email'],
				(string) ( $order->ship_to['line1'] ?? '' ),
				(string) ( $order->ship_to['line2'] ?? '' ),
				(string) ( $order->ship_to['city'] ?? '' ),
				(string) ( $order->ship_to['state'] ?? '' ),
				(string) ( $order->ship_to['postal_code'] ?? '' ),
				(string) ( $order->ship_to['country'] ?? '' ),
			);
		}
		return array(
			'orders-to-ship-' . gmdate( 'Y-m-d' ) . '.csv',
			array( 'Order', 'Ordered', 'Item', 'Option', 'Quantity', 'Name', 'Email', 'Address line 1', 'Address line 2', 'City', 'State', 'Postal code', 'Country' ),
			$out,
		);
	}
}
