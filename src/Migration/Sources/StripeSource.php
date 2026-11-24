<?php
/**
 * Stripe subscriptions, read from the Stripe account connected to this site.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Migration\Sources;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are escaped at REST/admin output boundaries.

use Closure;
use PaywallProjectAccess\Gateways\Stripe\StripeGateway;
use PaywallProjectAccess\Subscriptions\AddOns;
use PaywallProjectAccess\Support\OperationException;

/**
 * Lists the subscriptions in the Stripe account PaywallProject is connected
 * to, in its current mode, 100 at a time. Canceled subscriptions are left
 * out, as Stripe's list does by default. Read only: every call is a GET, made
 * with request() and backing off when Stripe rate-limits it. Never
 * request_idempotent(), which retries every error.
 *
 * Each subscription's price is its plan, named after its product. A level
 * whose Stripe price or product is that price or product is suggested for it.
 *
 * @package PaywallProjectAccess
 */
final class StripeSource implements ImportSource {

	public const PAGE = 100;

	private const RETRIES = 3;

	/**
	 * @param StripeGateway                                                                                 $stripe Stripe.
	 * @param list<array{id:int,name:string,slug:string,stripe_price_id?:string,stripe_product_id?:string}> $levels Levels here.
	 * @param Closure|null                                                                                  $pause  `fn( int $ms ): void`, for tests.
	 */
	public function __construct(
		private readonly StripeGateway $stripe,
		private readonly array $levels,
		private readonly ?Closure $pause = null
	) {}

	/**
	 * Source ID.
	 */
	public function id(): string {
		return 'stripe';
	}

	/**
	 * Name people know the source by.
	 */
	public function label(): string {
		return 'Stripe';
	}

	/**
	 * What this source holds, or null when there is nothing to import.
	 *
	 * @return array{members:int|null,summary:string}|null
	 */
	public function detect(): ?array {
		if ( ! $this->stripe->is_configured() ) {
			return null;
		}
		return array(
			'members' => null,
			'summary' => 'live' === $this->stripe->mode()
				? __( 'Reads the subscriptions in the Stripe account connected to PaywallProject, in live mode.', 'paywallproject' )
				: __( 'Reads the subscriptions in the Stripe account connected to PaywallProject, in test mode.', 'paywallproject' ),
		);
	}

	/**
	 * One page of plan subscriptions, oldest-to-newest order as Stripe lists
	 * them. Add-on subscriptions are left out: they bill an add-on, not a plan.
	 *
	 * @param string $cursor The last subscription of the previous page; '' for the first.
	 * @param int    $limit  Most subscriptions to return, up to 100.
	 * @return array{records:list<array<string,mixed>>,next_cursor:string|null,total:int|null}
	 * @throws OperationException When Stripe cannot be read.
	 */
	public function read( string $cursor, int $limit ): array {
		$query = array(
			'limit'     => max( 1, min( self::PAGE, $limit ) ),
			'expand[0]' => 'data.customer',
		);
		if ( '' !== $cursor ) {
			$query['starting_after'] = $cursor;
		}
		$list = $this->get( 'subscriptions', $query );
		$page = array_values( array_filter( (array) ( $list['data'] ?? array() ), 'is_array' ) );
		$last = end( $page );
		$subs = array_values( array_filter( $page, static fn( array $sub ): bool => ! AddOns::is_addon_object( $sub ) ) );

		$products = array();
		foreach ( $subs as $sub ) {
			$product = self::price( $sub )['product'] ?? '';
			if ( is_string( $product ) && str_starts_with( $product, 'prod_' ) ) {
				$products[ $product ] = '';
			}
		}
		if ( array() !== $products ) {
			try {
				$names = $this->get(
					'products',
					array(
						'ids'   => array_keys( $products ),
						'limit' => 100,
					)
				);
			} catch ( OperationException $e ) {
				// Names only label the plans; without them a plan shows its price's nickname or ID.
				$names = array();
			}
			foreach ( (array) ( $names['data'] ?? array() ) as $product ) {
				if ( is_array( $product ) ) {
					$products[ (string) ( $product['id'] ?? '' ) ] = (string) ( $product['name'] ?? '' );
				}
			}
		}

		$records = array();
		foreach ( $subs as $sub ) {
			$record = $this->record( $sub, $products );
			if ( null !== $record ) {
				$records[] = $record;
			}
		}
		return array(
			'records'     => $records,
			'next_cursor' => ! empty( $list['has_more'] ) && is_array( $last ) ? (string) ( $last['id'] ?? '' ) : null,
			'total'       => null,
		);
	}

	/**
	 * One subscription as a record, or null when its customer has no email.
	 *
	 * @param array<string,mixed>  $sub      Subscription, customer expanded.
	 * @param array<string,string> $products Product names by ID.
	 * @return array<string,mixed>|null
	 */
	private function record( array $sub, array $products ): ?array {
		$customer = is_array( $sub['customer'] ?? null ) ? $sub['customer'] : array( 'id' => (string) ( $sub['customer'] ?? '' ) );
		$price    = self::price( $sub );
		$product  = is_string( $price['product'] ?? null ) ? (string) $price['product'] : (string) ( $price['product']['id'] ?? '' );
		$name     = (string) ( $products[ $product ] ?? '' );
		$name     = '' !== $name ? $name : ( '' !== (string) ( $price['nickname'] ?? '' ) ? (string) $price['nickname'] : $product );
		$price_id = (string) ( $price['id'] ?? '' );

		$state  = (string) ( $sub['status'] ?? '' );
		$cancel = ! empty( $sub['cancel_at_period_end'] );
		$status = match ( true ) {
			'active' === $state && $cancel => array( 'active_cancels', __( 'Active, cancels at period end', 'paywallproject' ), 'pending_cancel' ),
			'active' === $state => array( 'active', __( 'Active', 'paywallproject' ), 'active' ),
			'trialing' === $state => array( 'trialing', __( 'Trialing', 'paywallproject' ), 'trialing' ),
			'past_due' === $state => array( 'past_due', __( 'Past due', 'paywallproject' ), 'past_due' ),
			'unpaid' === $state => array( 'unpaid', __( 'Unpaid', 'paywallproject' ), 'canceled' ),
			default => array( $state, $state, SourceRecord::SKIP ),
		};

		$email                = (string) ( $customer['email'] ?? '' );
		list( $first, $last ) = SourceRecord::split_name( (string) ( $customer['name'] ?? '' ) );
		$address              = is_array( $customer['shipping']['address'] ?? null ) ? $customer['shipping']['address'] : array();
		$items                = (array) ( $sub['items']['data'] ?? array() );

		return SourceRecord::make(
			array(
				'ref'             => 'Stripe ' . (string) ( $sub['id'] ?? '' ),
				'email'           => $email,
				'first_name'      => $first,
				'last_name'       => $last,
				'plan_key'        => '' !== $price_id ? $price_id : 'no-price',
				'plan_label'      => sprintf( '%s — %s (%s)', '' !== $name ? $name : __( 'No product', 'paywallproject' ), self::amount( $price ), $price_id ),
				'status_key'      => $status[0],
				'status_label'    => $status[1],
				'status'          => $status[2],
				'expires'         => SourceRecord::iso( (int) ( $sub['current_period_end'] ?? 0 ) ),
				'customer_id'     => (string) ( $customer['id'] ?? '' ),
				'subscription_id' => (string) ( $sub['id'] ?? '' ),
				'gateway'         => 'stripe',
				'level_hint'      => $this->hint( $price_id, $product, $name ),
				'note'            => trim(
					( '' === $email || ! empty( $customer['deleted'] ) ? __( 'Its Stripe customer has no email address, so it can\'t be matched to a reader.', 'paywallproject' ) : '' )
					. ( count( $items ) > 1 ? ' ' . __( 'This subscription has more than one price. Its first price is used as the plan.', 'paywallproject' ) : '' )
				),
				'phone'           => (string) ( $customer['phone'] ?? '' ),
				'shipping'        => array(
					'name'        => (string) ( $customer['shipping']['name'] ?? '' ),
					'line1'       => (string) ( $address['line1'] ?? '' ),
					'line2'       => (string) ( $address['line2'] ?? '' ),
					'city'        => (string) ( $address['city'] ?? '' ),
					'state'       => (string) ( $address['state'] ?? '' ),
					'postal_code' => (string) ( $address['postal_code'] ?? '' ),
					'country'     => (string) ( $address['country'] ?? '' ),
				),
			)
		);
	}

	/**
	 * The level whose Stripe price, then product, then name matches.
	 *
	 * @param string $price   Price ID.
	 * @param string $product Product ID.
	 * @param string $name    Product name.
	 */
	private function hint( string $price, string $product, string $name ): int {
		foreach ( array(
			'stripe_price_id'   => $price,
			'stripe_product_id' => $product,
		) as $field => $id ) {
			if ( '' === $id ) {
				continue;
			}
			foreach ( $this->levels as $level ) {
				if ( (string) ( $level[ $field ] ?? '' ) === $id ) {
					return (int) $level['id'];
				}
			}
		}
		return SourceRecord::level_by_name( $name, $this->levels );
	}

	/**
	 * A subscription's first price.
	 *
	 * @param array<string,mixed> $sub Subscription.
	 * @return array<string,mixed>
	 */
	private static function price( array $sub ): array {
		$item = $sub['items']['data'][0] ?? array();
		return is_array( $item['price'] ?? null ) ? $item['price'] : ( is_array( $item['plan'] ?? null ) ? $item['plan'] : array() );
	}

	/**
	 * "USD 10.00 / month", or "every 3 months".
	 *
	 * @param array<string,mixed> $price Price.
	 */
	private static function amount( array $price ): string {
		$amount   = (int) ( $price['unit_amount'] ?? $price['amount'] ?? 0 );
		$currency = strtoupper( (string) ( $price['currency'] ?? '' ) );
		$interval = (string) ( $price['recurring']['interval'] ?? $price['interval'] ?? '' );
		$count    = (int) ( $price['recurring']['interval_count'] ?? $price['interval_count'] ?? 1 );
		$text     = trim( $currency . ' ' . number_format( $amount / 100, 2 ) );
		if ( '' === $interval ) {
			return $text;
		}
		return $count > 1 ? sprintf( '%s / %d %ss', $text, $count, $interval ) : sprintf( '%s / %s', $text, $interval );
	}

	/**
	 * A Stripe GET that waits and retries while Stripe rate-limits it.
	 *
	 * @param string              $endpoint Endpoint.
	 * @param array<string,mixed> $query    Query.
	 * @return array<string,mixed>
	 * @throws OperationException When Stripe answers with an error or not at all.
	 */
	private function get( string $endpoint, array $query ): array {
		for ( $attempt = 0; ; ++$attempt ) {
			$response = $this->stripe->request( 'GET', $endpoint, $query );
			$limited  = 'rate_limit' === (string) ( $response['error']['code'] ?? '' ) || 'rate_limit_error' === (string) ( $response['error']['type'] ?? '' );
			if ( ! $limited || $attempt >= self::RETRIES ) {
				break;
			}
			$ms = 500 * ( 2 ** $attempt );
			null !== $this->pause ? ( $this->pause )( $ms ) : usleep( $ms * 1000 );
		}
		if ( array() === $response || isset( $response['error'] ) ) {
			throw new OperationException(
				'ppaccess_import_source_failed',
				/* translators: %s: Stripe's error message. */
				sprintf( __( 'Stripe could not be read: %s Try again.', 'paywallproject' ), (string) ( $response['error']['message'] ?? __( 'no answer.', 'paywallproject' ) ) ),
				502
			);
		}
		return $response;
	}
}
