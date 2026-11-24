<?php
/**
 * Sends the emails about extras.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Extras;

use PaywallProjectAccess\Domain\ExtraOrder;
use PaywallProjectAccess\Emails\EmailService;
use PaywallProjectAccess\Support\CurrencyFormatter;
use PaywallProjectAccess\Support\Settings;

/**
 * Recurring extras are their own subscriptions and outlive the plan they
 * were bought with. Publishers are emailed about orders to ship, and readers
 * when their order ships.
 *
 * @package PaywallProjectAccess
 */
final class ExtraLifecycle {

	/**
	 * Constructor.
	 *
	 * @param ExtraService    $service  Extras.
	 * @param ExtraRepository $extras   Extras storage.
	 * @param EmailService    $emails   Emails.
	 * @param Settings        $settings Settings.
	 */
	public function __construct(
		private readonly ExtraService $service,
		private readonly ExtraRepository $extras,
		private readonly EmailService $emails,
		private readonly Settings $settings
	) {}

	/**
	 * Hook in.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'ppaccess_extra_orders_paid', array( $this, 'email_publisher' ), 10, 2 );
		add_action( 'ppaccess_extra_order_shipped', array( $this, 'email_reader_shipped' ), 10, 1 );
		add_action( 'ppaccess_extra_needs_approval', array( $this, 'email_reader_approval' ), 10, 1 );
		add_action( 'ppaccess_gift_paid', array( $this, 'on_gift_paid' ), 10, 1 );
	}

	/**
	 * Tell the publisher about new orders, listing what to ship.
	 *
	 * @param int          $user_id Reader.
	 * @param ExtraOrder[] $orders  New orders.
	 * @return void
	 */
	public function email_publisher( $user_id, $orders ): void {
		if ( ! is_array( $orders ) || array() === $orders || ! $orders[0] instanceof ExtraOrder ) {
			return;
		}
		// A gift bought by a guest has no reader account; name the gift's buyer.
		$buyer = ExtraService::buyer_contact( $orders[0] );
		if ( '' === $buyer['email'] ) {
			return;
		}
		$lines   = array();
		$address = '';
		foreach ( $orders as $order ) {
			$extra   = $this->extras->find( $order->extra_id );
			$lines[] = ( $extra ? $extra->name : '#' . $order->extra_id ) . ( '' !== $order->size ? ' (' . $order->size . ')' : '' ) . ' — ' . $this->money( $order->amount_cents, $order->currency );
			if ( '' === $address && array() !== $order->ship_to ) {
				$address = trim( (string) ( $order->ship_to['name'] ?? '' ) . "\n" . $order->address_line() );
			}
		}
		$vars = array(
			'reader_name'  => $buyer['gift']
				/* translators: %s: name of the person who bought the gift. */
				? sprintf( __( '%s (a gift)', 'paywallproject' ), $buyer['name'] )
				: $buyer['name'],
			'reader_email' => $buyer['email'],
			'items'        => implode( "\n", $lines ),
			'ship_to'      => '' !== $address ? $address : __( 'Nothing to mail.', 'paywallproject' ),
			'shipping_url' => admin_url( 'admin.php?page=ppaccess-shipping' ),
		);
		foreach ( $this->emails->admin_recipients() as $to ) {
			$this->emails->send( 'extra_order_admin', $to, $vars );
		}
	}

	/**
	 * Tell the reader their order is on its way.
	 *
	 * @param ExtraOrder $order Order.
	 * @return void
	 */
	public function email_reader_shipped( $order ): void {
		if ( ! $order instanceof ExtraOrder ) {
			return;
		}
		$user  = get_userdata( $order->user_id );
		$extra = $this->extras->find( $order->extra_id );
		// For a gift, the person who bought it hears where it is.
		$buyer = ExtraService::buyer_contact( $order );
		if ( '' === $buyer['email'] ) {
			return;
		}
		$account_id = (int) $this->settings->get( 'page_for_account', 0 );
		$this->emails->send(
			'extra_shipped',
			$buyer['email'],
			array(
				'first_name'      => $user && '' !== $user->first_name ? $user->first_name : $buyer['name'],
				'item_name'       => ( $extra ? $extra->name : '' ) . ( '' !== $order->size ? ' (' . $order->size . ')' : '' ),
				'carrier'         => $order->carrier,
				'tracking_number' => $order->tracking_number,
				'tracking_url'    => ExtraService::tracking_url( $order->carrier, $order->tracking_number ),
				'account_url'     => $account_id ? (string) get_permalink( $account_id ) : home_url( '/' ),
			),
			$order->user_id
		);
	}

	/**
	 * A gift was paid: settle the products bought with it.
	 *
	 * @param int $gift_id Gift.
	 * @return void
	 */
	public function on_gift_paid( $gift_id ): void {
		$this->service->settle_gift( (int) $gift_id );
	}

	/**
	 * Send the reader Stripe's page to approve a charge their bank held.
	 *
	 * @param ExtraOrder $order Order with approve_url set.
	 * @return void
	 */
	public function email_reader_approval( $order ): void {
		if ( ! $order instanceof ExtraOrder || '' === $order->approve_url ) {
			return;
		}
		$user  = get_userdata( $order->user_id );
		$extra = $this->extras->find( $order->extra_id );
		if ( ! $user ) {
			return;
		}
		$account_id = (int) $this->settings->get( 'page_for_account', 0 );
		$this->emails->send(
			'extra_needs_approval',
			$user->user_email,
			array(
				'first_name'  => '' !== $user->first_name ? $user->first_name : $user->display_name,
				'item_name'   => ( $extra ? $extra->name : '' ) . ( '' !== $order->size ? ' (' . $order->size . ')' : '' ),
				'price'       => $this->money( $order->amount_cents, $order->currency ),
				'approve_url' => $order->approve_url,
				'account_url' => $account_id ? (string) get_permalink( $account_id ) : home_url( '/' ),
			),
			$order->user_id
		);
	}

	/**
	 * Format cents for an email.
	 *
	 * @param int    $cents    Amount.
	 * @param string $currency Currency.
	 * @return string
	 */
	private function money( int $cents, string $currency ): string {
		return ( new CurrencyFormatter( $this->settings ) )->format( $cents / 100, $currency );
	}
}
