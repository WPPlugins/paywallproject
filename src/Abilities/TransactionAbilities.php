<?php
/**
 * Transaction read abilities.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Abilities;

use PaywallProjectAccess\Admin\Queries\TransactionQuery;
use PaywallProjectAccess\Container;
use PaywallProjectAccess\Subscriptions\RefundService;
use PaywallProjectAccess\Subscriptions\TransactionRepository;
use PaywallProjectAccess\Support\ActorContext;
use PaywallProjectAccess\Support\Capabilities;
use PaywallProjectAccess\Support\OperationException;
use WP_Error;

/** Transaction reads, and the refund preview and commit. */
final class TransactionAbilities {

	/**
	 * Transaction definitions.
	 *
	 * @param Container $container Services.
	 * @return list<AbilityDefinition>
	 */
	public static function definitions( Container $container ): array {
		$integer    = array(
			'type'    => 'integer',
			'minimum' => 1,
		);
		$properties = array();
		foreach ( array( 'id', 'user_id', 'level_id' ) as $key ) {
			$properties[ $key ] = array( 'type' => 'integer' );
		}
		foreach ( array( 'gateway', 'status', 'currency', 'created_at' ) as $key ) {
			$properties[ $key ] = array( 'type' => 'string' );
		}
		foreach ( array( 'gateway_txn_id', 'gateway_session_id' ) as $key ) {
			$properties[ $key ] = array( 'type' => array( 'string', 'null' ) );
		}
		$properties['amount']          = array(
			'type'        => 'number',
			'description' => __( 'Amount in major currency units, as stored on the Transactions screen.', 'paywallproject' ),
		);
		$properties['amount_refunded'] = array(
			'type'        => 'number',
			'description' => __( 'Amount refunded so far, in major currency units. Zero until Stripe reports a refund.', 'paywallproject' ),
		);
		$row_schema                    = array(
			'type'       => 'object',
			'properties' => $properties,
		);
		$filters                       = array();
		foreach ( array( 'search', 'status', 'gateway', 'kind' ) as $key ) {
			$filters[ $key ] = array( 'type' => 'string' );
		}
		foreach ( array( 'from', 'to' ) as $key ) {
			$filters[ $key ] = array(
				'type'   => 'string',
				'format' => 'date',
			);
		}
		$filters += array(
			'user_id'  => $integer,
			'level_id' => $integer,
			'page'     => $integer,
			'per_page' => $integer + array( 'maximum' => 100 ),
		);
		return array(
			new AbilityDefinition(
				name: 'list-transactions',
				label: __( 'List transactions', 'paywallproject' ),
				description: __( 'List subscriber transactions, newest first, using the Transactions screen filters. Status also accepts paid and free. Amounts are in major currency units. Staff accounts are excluded.', 'paywallproject' ),
				capability: Capabilities::VIEW,
				input_schema: array(
					'type'                 => 'object',
					'properties'           => $filters,
					'additionalProperties' => false,
				),
				output_schema: array(
					'type'       => 'object',
					'properties' => array(
						'items'    => array(
							'type'  => 'array',
							'items' => $row_schema,
						),
						'total'    => array( 'type' => 'integer' ),
						'page'     => $integer,
						'per_page' => $integer,
					),
				),
				execute: static function ( array $input ): array|WP_Error {
					if ( isset( $input['user_id'] ) && ! self::eligible_user( (int) $input['user_id'] ) ) {
						return new WP_Error( 'subscriber_not_found', __( 'No subscriber matches the given user ID.', 'paywallproject' ) );
					}
					$filters = $input;
					$filters['subscribers_only'] = true;
					$filters['subscriber_search'] = true;
					$result = ( new TransactionQuery() )->query( $filters );
					$items = array();
					foreach ( $result['items'] as $row ) {
						if ( self::eligible_user( (int) $row['user_id'] ) ) {
							$items[] = self::public_fields( $row );
						}
					}
					return array(
						'items'    => $items,
						'total'    => $result['total'],
						'page'     => max( 1, (int) ( $input['page'] ?? 1 ) ),
						'per_page' => min( 100, max( 1, (int) ( $input['per_page'] ?? 25 ) ) ),
					);
				},
				read_only: true,
				idempotent: true
			),
			new AbilityDefinition(
				name: 'get-transaction',
				label: __( 'Get transaction', 'paywallproject' ),
				description: __( 'Read one subscriber transaction by its local transaction ID. Returns payment references and amounts without raw metadata or Stripe secrets.', 'paywallproject' ),
				capability: Capabilities::VIEW,
				input_schema: array(
					'type'                 => 'object',
					'properties'           => array( 'transaction_id' => $integer ),
					'required'             => array( 'transaction_id' ),
					'additionalProperties' => false,
				),
				output_schema: $row_schema,
				execute: static function ( array $input ) use ( $container ): array|WP_Error {
					$row = $container->get( TransactionRepository::class )->find( (int) ( $input['transaction_id'] ?? 0 ) );
					if ( ! $row || ! self::eligible_user( (int) $row['user_id'] ) ) {
						return new WP_Error( 'transaction_not_found', __( 'No subscriber transaction matches the given ID.', 'paywallproject' ) );
					}
					return self::public_fields( $row );
				},
				read_only: true,
				idempotent: true
			),
			new AbilityDefinition(
				name: 'preview-refund',
				label: __( 'Preview refund', 'paywallproject' ),
				description: __( 'Read the Stripe charge behind a transaction and return what can still be refunded, with a quote_id for refund-transaction. Amounts are in the smallest currency unit (cents for USD, yen for JPY). The quote expires after ten minutes and can be used once.', 'paywallproject' ),
				capability: Capabilities::ISSUE_REFUNDS,
				input_schema: array(
					'type'                 => 'object',
					'properties'           => array( 'transaction_id' => $integer ),
					'required'             => array( 'transaction_id' ),
					'additionalProperties' => false,
				),
				output_schema: array(
					'type'       => 'object',
					'properties' => array(
						'transaction_id'  => $integer,
						'quote_id'        => array( 'type' => 'string' ),
						'charge'          => array( 'type' => 'string' ),
						'currency'        => array( 'type' => 'string' ),
						'amount'          => array( 'type' => 'integer' ),
						'amount_refunded' => array( 'type' => 'integer' ),
						'max_refundable'  => array( 'type' => 'integer' ),
						'stripe_mode'     => array( 'type' => 'string' ),
						'quote_ttl'       => array( 'type' => 'integer' ),
					),
				),
				execute: static function ( array $input ) use ( $container ): array|WP_Error {
					return self::attempt( static fn(): array => $container->get( RefundService::class )->preview( (int) ( $input['transaction_id'] ?? 0 ) ) );
				},
				read_only: true,
				idempotent: true
			),
			new AbilityDefinition(
				name: 'refund-transaction',
				label: __( 'Refund transaction', 'paywallproject' ),
				description: __( 'Issue a Stripe refund for any transaction with a Stripe charge, including guest and staff rows, using a quote_id from preview-refund. Money moves and cannot be undone. amount is in the smallest currency unit and defaults to everything the quote allows. Access and the subscription are not changed; cancel separately if needed.', 'paywallproject' ),
				capability: Capabilities::ISSUE_REFUNDS,
				input_schema: array(
					'type'                 => 'object',
					'properties'           => array(
						'transaction_id' => $integer,
						'quote_id'       => array( 'type' => 'string' ),
						'amount'         => $integer,
						'reason'         => array(
							'type' => 'string',
							'enum' => RefundService::REASONS,
						),
					),
					'required'             => array( 'transaction_id', 'quote_id' ),
					'additionalProperties' => false,
				),
				output_schema: array(
					'type'       => 'object',
					'properties' => array(
						'transaction_id'  => $integer,
						'refund_id'       => array( 'type' => 'string' ),
						'charge'          => array( 'type' => 'string' ),
						'currency'        => array( 'type' => 'string' ),
						'amount'          => array( 'type' => 'integer' ),
						'amount_refunded' => array( 'type' => 'integer' ),
						'status'          => array( 'type' => 'string' ),
					),
				),
				execute: static function ( array $input ) use ( $container ): array|WP_Error {
					$transaction_id = (int) ( $input['transaction_id'] ?? 0 );
					$actor          = ActorContext::mcp( get_current_user_id(), AbilityDefinition::PREFIX . 'refund-transaction' );
					return self::attempt(
						static fn(): array => $container->get( RefundService::class )->refund(
							$transaction_id,
							(string) ( $input['quote_id'] ?? '' ),
							isset( $input['amount'] ) ? (int) $input['amount'] : null,
							(string) ( $input['reason'] ?? '' ),
							$actor
						)
					);
				},
				destructive: true
			),
		);
	}

	/**
	 * Run a refund step and turn a refusal into the error the client sees.
	 *
	 * @param callable $step Service call that returns the result array.
	 * @return array<string,mixed>|WP_Error
	 */
	private static function attempt( callable $step ): array|WP_Error {
		try {
			return $step();
		} catch ( OperationException $e ) {
			return new WP_Error( $e->operation_code(), $e->getMessage(), array( 'status' => $e->status() ) + $e->data() );
		} catch ( \RuntimeException $e ) {
			return new WP_Error( 'refund_failed', $e->getMessage(), array( 'status' => 500 ) );
		}
	}

	/**
	 * Whether this transaction belongs to a subscriber support may describe.
	 *
	 * @param int $user_id Account ID.
	 * @return bool
	 */
	private static function eligible_user( int $user_id ): bool {
		if ( 0 === $user_id ) {
			return true;
		}
		$user = get_user_by( 'id', $user_id );
		return $user && SubscriberAbilities::is_subscriber( $user );
	}

	/**
	 * Public transaction field allowlist.
	 *
	 * @param array<string,mixed> $row Stored row.
	 * @return array<string,mixed>
	 */
	private static function public_fields( array $row ): array {
		$result = array();
		foreach ( array( 'id', 'user_id', 'level_id' ) as $key ) {
			$result[ $key ] = (int) $row[ $key ];
		}
		foreach ( array( 'gateway', 'status', 'currency', 'created_at' ) as $key ) {
			$result[ $key ] = (string) $row[ $key ];
		}
		foreach ( array( 'gateway_txn_id', 'gateway_session_id' ) as $key ) {
			$result[ $key ] = isset( $row[ $key ] ) ? (string) $row[ $key ] : null;
		}
		$result['amount']          = (float) $row['amount'];
		$result['amount_refunded'] = (float) ( $row['amount_refunded'] ?? 0 );
		return $result;
	}
}
