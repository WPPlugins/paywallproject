<?php
/**
 * Refund a Stripe charge behind a transaction, and nothing else.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Subscriptions;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are escaped at REST/admin output boundaries.

use PaywallProjectAccess\Gateways\AuthorizeNet\AuthorizeNetGateway;
use PaywallProjectAccess\Gateways\Stripe\StripeGateway;
use PaywallProjectAccess\Support\ActorContext;
use PaywallProjectAccess\Support\AuditLog;
use PaywallProjectAccess\Support\OperationException;
use PaywallProjectAccess\Support\Settings;

/**
 * Records the refund on the transaction row with the same monotonic update
 * the webhook uses. The subscriber's status, level, expiry, and subscription
 * are never touched.
 *
 * Amounts in and out are in the currency's smallest unit, as Stripe counts
 * them. The transactions table stores Stripe's figure divided by 100 for
 * every currency, zero-decimal ones included, so the row is read and
 * written in that convention.
 *
 * @package PaywallProjectAccess
 */
final class RefundService {

	public const REASONS = array( 'duplicate', 'fraudulent', 'requested_by_customer' );

	private const REFUNDABLE_STATUSES = array( 'succeeded', 'partially_refunded' );

	private const LOCK_PREFIX = 'ppaccess_refund_lock_';

	private const LOCK_TTL = 300;

	private const ZERO_DECIMAL_CURRENCIES = array( 'BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW', 'MGA', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF' );

	/**
	 * @param StripeGateway            $stripe       Stripe gateway.
	 * @param TransactionRepository    $transactions Transactions table.
	 * @param QuoteStore               $quotes       Preview quotes.
	 * @param AuditLog                 $audit        Audit log.
	 * @param AuthorizeNetGateway|null $authorizenet Authorize.net gateway (optional).
	 */
	public function __construct(
		private readonly StripeGateway $stripe,
		private readonly TransactionRepository $transactions,
		private readonly QuoteStore $quotes,
		private readonly AuditLog $audit,
		private readonly ?AuthorizeNetGateway $authorizenet = null
	) {}

	/**
	 * Resolve Authorize.net gateway lazily.
	 *
	 * @return AuthorizeNetGateway
	 */
	private function authorizenet(): AuthorizeNetGateway {
		return $this->authorizenet ?? new AuthorizeNetGateway( new Settings() );
	}

	/**
	 * Atomically record refund status, cumulative amount, and processed Authorize.net
	 * refund transaction ID in one DB row update so concurrent webhooks cannot double-count.
	 *
	 * @param int                 $txn_id          Local transaction row ID.
	 * @param array<string,mixed> $txn             Existing transaction row.
	 * @param string              $status          New transaction status.
	 * @param float               $amount_refunded Cumulative refunded amount.
	 * @param string              $refund_id       Authorize.net refund transaction ID.
	 * @return void
	 * @throws \RuntimeException When the DB update fails.
	 */
	private function record_authorizenet_refund_atomic( int $txn_id, array $txn, string $status, float $amount_refunded, string $refund_id ): void {
		$fresh = $this->transactions->find( $txn_id ) ?? $txn;
		$meta  = $fresh['metadata'] ?? array();
		if ( is_string( $meta ) && '' !== $meta ) {
			$decoded = json_decode( $meta, true );
			$meta    = is_array( $decoded ) ? $decoded : array();
		}
		if ( ! is_array( $meta ) ) {
			$meta = array();
		}
		$ids = isset( $meta['authorizenet_refund_ids'] ) && is_array( $meta['authorizenet_refund_ids'] )
			? array_map( 'strval', $meta['authorizenet_refund_ids'] )
			: array();
		if ( '' !== $refund_id && ! in_array( $refund_id, $ids, true ) ) {
			$ids[]                           = $refund_id;
			$meta['authorizenet_refund_ids'] = $ids;
		}
		// Write metadata first so any concurrent webhook sees the refund ID before total advances,
		// then delegate status/amount update + refund hook emission to TransactionRepository::update_refund().
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned transactions table.
		$meta_saved = $wpdb->update(
			$this->transactions->table(),
			array( 'metadata' => wp_json_encode( $meta ) ),
			array( 'id' => $txn_id ),
			array( '%s' ),
			array( '%d' )
		);
		if ( false === $meta_saved ) {
			throw new \RuntimeException( 'Could not persist Authorize.net refund metadata.' );
		}
		$this->transactions->update_refund( $txn_id, $status, $amount_refunded );
	}

	/**
	 * Read the charge from Stripe and store a quote for refund().
	 *
	 * @param int $transaction_id Local transaction ID.
	 * @return array{transaction_id:int,quote_id:string,charge:string,currency:string,amount:int,amount_refunded:int,max_refundable:int,stripe_mode:string,quote_ttl:int}
	 * @throws OperationException When the transaction cannot be refunded or Stripe is not configured. A quote that cannot be stored throws a plain RuntimeException.
	 */
	public function preview( int $transaction_id ): array {
		$txn = $this->refundable_transaction( $transaction_id );
		if ( AuthorizeNetGateway::ID === (string) ( $txn['gateway'] ?? '' ) ) {
			return $this->preview_authorizenet( $txn );
		}
		$mode = $this->stripe->mode();
		if ( ! $this->stripe->is_configured() ) {
			throw new OperationException(
				'stripe_not_configured',
				sprintf(
					/* translators: %s: Stripe mode, test or live. */
					__( 'Stripe is not configured for %s mode, so nothing can be refunded.', 'paywallproject' ),
					$mode
				),
				400,
				array( 'stripe_mode' => $mode )
			);
		}
		$charge = $this->stripe->retrieve_charge( $txn['reference'] );
		if ( isset( $charge['error'] ) || empty( $charge['id'] ) ) {
			throw new OperationException(
				'refund_not_available',
				sprintf(
					/* translators: %s: Stripe error message. */
					__( 'Stripe could not find the charge for this transaction: %s', 'paywallproject' ),
					self::error_message( $charge, __( 'no charge returned', 'paywallproject' ) )
				),
				400,
				array( 'stripe_mode' => $mode )
			);
		}
		$amount   = (int) ( $charge['amount'] ?? 0 );
		$refunded = (int) ( $charge['amount_refunded'] ?? 0 );
		$max      = max( 0, $amount - $refunded );
		if ( 'succeeded' !== (string) ( $charge['status'] ?? '' ) || $max < 1 ) {
			throw new OperationException(
				'refund_not_available',
				$max < 1
					? __( 'This charge has already been refunded in full.', 'paywallproject' )
					: __( 'This charge did not succeed, so there is nothing to refund.', 'paywallproject' ),
				400,
				array( 'stripe_mode' => $mode )
			);
		}
		$amounts  = array(
			'amount'          => $amount,
			'amount_refunded' => $refunded,
			'max_refundable'  => $max,
			'currency'        => strtoupper( (string) ( $charge['currency'] ?? $txn['currency'] ) ),
		);
		$quote_id = $this->quotes->put(
			(int) $txn['user_id'],
			array(
				'transaction_id' => (int) $txn['id'],
				'charge'         => (string) $charge['id'],
			),
			$amounts,
			$mode,
			time()
		);
		return array(
			'transaction_id' => (int) $txn['id'],
			'quote_id'       => $quote_id,
			'charge'         => (string) $charge['id'],
		) + $amounts + array(
			'stripe_mode' => $mode,
			'quote_ttl'   => QuoteStore::TTL,
		);
	}

	/**
	 * Refund the charge a quote describes.
	 *
	 * Every check runs before the quote is spent, so a refused commit leaves it
	 * usable. The charge is read again right before the refund, and the quote
	 * is stale when Stripe or the local row already holds more refunded than
	 * the preview saw. The row is then written from the charge Stripe returns
	 * with the refund, never from the quote plus this refund.
	 *
	 * @param int          $transaction_id Local transaction ID.
	 * @param string       $quote_id       Quote from preview().
	 * @param int|null     $amount         Amount in the smallest unit, or null for everything the quote allows.
	 * @param string       $reason         One of REASONS, or '' for none.
	 * @param ActorContext $actor          Who is refunding.
	 * @param int|null     $seen_refunded  Refunded total the caller showed the human, in the smallest unit, or null to rely on the quote alone. The wp-admin form passes the row's figure at render, so a double submit is refused once the first refund lands.
	 * @return array{transaction_id:int,refund_id:string,charge:string,currency:string,amount:int,amount_refunded:int,status:string} `status` is the row's status, or `pending` when Stripe has not settled the refund and the webhook will record it.
	 * @throws OperationException When the quote, the amount, or the reason is refused, when another commit holds the transaction's lock, when Stripe refuses or fails the refund, or as AuditUnavailableException when the audit row cannot be written, in which case nothing is refunded. A plain RuntimeException means Stripe refunded but the row could not be written; the audit row is then partial with the refund ID.
	 */
	public function refund( int $transaction_id, string $quote_id, ?int $amount, string $reason, ActorContext $actor, ?int $seen_refunded = null ): array {
		$txn   = $this->refundable_transaction( $transaction_id );
		$mode  = AuthorizeNetGateway::ID === (string) ( $txn['gateway'] ?? '' )
			? $this->authorizenet()->mode()
			: $this->stripe->mode();
		$quote = $this->quotes->peek( $quote_id );
		if ( null === $quote ) {
			self::refuse_stale();
		}
		$bound = (int) ( $quote['inputs']['transaction_id'] ?? 0 ) === (int) $txn['id']
			&& (int) ( $quote['user_id'] ?? -1 ) === (int) $txn['user_id']
			&& (string) ( $quote['stripe_mode'] ?? '' ) === $mode;
		if ( ! $bound ) {
			throw new OperationException( 'quote_mismatch', __( 'The refund quote is for a different transaction, subscriber, or Stripe mode. Run preview-refund again.', 'paywallproject' ), 409 );
		}
		if ( '' !== $reason && ! in_array( $reason, self::REASONS, true ) ) {
			throw new OperationException( 'refund_reason_invalid', __( 'The reason must be duplicate, fraudulent, or requested_by_customer.', 'paywallproject' ), 400 );
		}
		$amounts         = (array) ( $quote['amounts'] ?? array() );
		$currency        = (string) ( $amounts['currency'] ?? $txn['currency'] );
		$quoted_refunded = (int) ( $amounts['amount_refunded'] ?? 0 );
		if ( (int) round( (float) ( $txn['amount_refunded'] ?? 0 ) * 100 ) > $quoted_refunded ) {
			self::refuse_stale();
		}
		$max      = min( (int) ( $amounts['max_refundable'] ?? 0 ), self::local_remaining( $txn ) );
		$amount ??= $max;
		if ( $amount < 1 || $amount > $max ) {
			throw new OperationException(
				'refund_amount_invalid',
				sprintf(
					/* translators: 1: smallest refundable amount with currency, 2: maximum refundable amount with currency. */
					__( 'The amount must be between %1$s and %2$s.', 'paywallproject' ),
					self::display( 1, $currency ),
					self::display( $max, $currency )
				),
				400,
				array( 'max_refundable' => $max )
			);
		}
		$charge_id = (string) ( $quote['inputs']['charge'] ?? '' );
		$lock      = $this->claim_lock( (int) $txn['id'] );
		try {
			return $this->commit( $txn, $quote_id, $charge_id, $quoted_refunded, $seen_refunded, $amount, $reason, $currency, $amounts, $actor, $mode, $lock );
		} finally {
			$this->release_lock( (int) $txn['id'], $lock );
		}
	}

	/**
	 * The part of refund() that runs under the per-transaction lock: the
	 * charge re-read, the quote claim, the Stripe call, and the local write.
	 *
	 * @param array<string,mixed> $txn             Transaction row.
	 * @param string              $quote_id        Quote ID.
	 * @param string              $charge_id       Charge the quote was computed from.
	 * @param int                 $quoted_refunded Refunded total the preview saw.
	 * @param int|null            $seen_refunded   Refunded total the human saw, or null.
	 * @param int                 $amount          Amount to refund.
	 * @param string              $reason          Stripe reason or ''.
	 * @param string              $currency        ISO code.
	 * @param array<string,mixed> $amounts         Quote amounts.
	 * @param ActorContext        $actor           Who is refunding.
	 * @param string              $mode            Stripe mode.
	 * @param string              $lock            Lock value this commit owns.
	 * @return array<string,mixed>
	 * @throws OperationException When the quote is stale or Stripe refuses.
	 * @throws \RuntimeException When Stripe refunded but the row did not take the write.
	 * @throws \Throwable Whatever the local write threw, after the audit row is closed as partial.
	 */
	private function commit( array $txn, string $quote_id, string $charge_id, int $quoted_refunded, ?int $seen_refunded, int $amount, string $reason, string $currency, array $amounts, ActorContext $actor, string $mode, string $lock ): array {
		if ( AuthorizeNetGateway::ID === (string) ( $txn['gateway'] ?? '' ) ) {
			return $this->commit_authorizenet( $txn, $quote_id, $charge_id, $quoted_refunded, $seen_refunded, $amount, $reason, $currency, $amounts, $actor, $mode, $lock );
		}
		$charge = $this->stripe->retrieve_charge( $charge_id );
		if ( isset( $charge['error'] ) || empty( $charge['id'] ) ) {
			throw new OperationException(
				'refund_not_available',
				sprintf(
					/* translators: %s: Stripe error message. */
					__( 'Stripe could not find the charge for this transaction: %s', 'paywallproject' ),
					self::error_message( $charge, __( 'no charge returned', 'paywallproject' ) )
				),
				400
			);
		}
		if ( (int) ( $charge['amount_refunded'] ?? 0 ) !== $quoted_refunded ) {
			self::refuse_stale();
		}
		if ( null !== $seen_refunded && (int) ( $charge['amount_refunded'] ?? 0 ) !== $seen_refunded ) {
			throw new OperationException( 'transaction_changed', __( 'This transaction was refunded since the page loaded. Reload it and check the figures before refunding again.', 'paywallproject' ), 409 );
		}
		if ( null === $this->quotes->take( $quote_id ) ) {
			self::refuse_stale();
		}

		// Two commits from the same charge state send the same key, so Stripe
		// replays or rejects the second instead of refunding twice.
		$stripe_key = 'ppaccess-refund-' . $charge_id . '-' . $quoted_refunded . '-' . $amount;
		$key        = $this->audit->begin(
			$actor,
			'transaction',
			(string) $txn['id'],
			array(
				'quote_id'               => $quote_id,
				'charge'                 => $charge_id,
				'amount'                 => $amount,
				'reason'                 => $reason,
				'stripe_idempotency_key' => $stripe_key,
			),
			$mode
		);

		// The Stripe reads above can outlast LOCK_TTL on a slow network, and a
		// taker that took the lock over may be refunding right now.
		if ( $this->stored_lock( (int) $txn['id'] ) !== $lock ) {
			$message = __( 'Another refund of this transaction took over while this one waited on Stripe. Nothing was refunded here; run preview-refund again.', 'paywallproject' );
			$this->audit->fail( $key, $message );
			throw new OperationException( 'refund_in_progress', $message, 409 );
		}

		$response      = $this->stripe->create_refund(
			$charge_id,
			$amount,
			$reason,
			$stripe_key,
			array(
				'transaction_id' => (int) $txn['id'],
				'audit_key'      => $key,
				'actor_user_id'  => $actor->user_id,
				'channel'        => $actor->channel,
			)
		);
		$refund_status = (string) ( $response['status'] ?? '' );
		if ( isset( $response['error'] ) || empty( $response['id'] ) || in_array( $refund_status, array( 'failed', 'canceled' ), true ) ) {
			$message = self::error_message( $response, __( 'Stripe did not create the refund.', 'paywallproject' ) );
			if ( in_array( $refund_status, array( 'failed', 'canceled' ), true ) ) {
				$message = sprintf(
					/* translators: 1: Stripe refund ID, 2: Stripe refund status. */
					__( 'Stripe reports refund %1$s as %2$s. Nothing was recorded.', 'paywallproject' ),
					(string) $response['id'],
					$refund_status
				);
			}
			$this->audit->fail( $key, $message );
			throw new OperationException( 'stripe_refund_failed', $message, 502 );
		}

		$refund_id    = (string) $response['id'];
		$stripe_ids   = array( $refund_id, $charge_id );
		$refunded_now = (int) ( $response['amount'] ?? $amount );
		$result       = array(
			'transaction_id'  => (int) $txn['id'],
			'refund_id'       => $refund_id,
			'charge'          => $charge_id,
			'currency'        => $currency,
			'amount'          => $refunded_now,
			'amount_refunded' => $quoted_refunded,
			'status'          => 'pending',
		);
		if ( 'succeeded' !== $refund_status ) {
			$this->audit->succeed( $key, $stripe_ids );
			return $result;
		}

		$after  = is_array( $response['charge'] ?? null ) ? $response['charge'] : array();
		$total  = isset( $after['amount_refunded'] ) ? (int) $after['amount_refunded'] : $quoted_refunded + $refunded_now;
		$full   = ! empty( $after['refunded'] ) || $total >= (int) ( $after['amount'] ?? $amounts['amount'] ?? 0 );
		$status = $full ? 'refunded' : 'partially_refunded';
		try {
			$this->transactions->update_refund( (int) $txn['id'], $status, $total / 100 );
			$row = $this->transactions->find( (int) $txn['id'] );
		} catch ( \Throwable $e ) {
			$this->audit->partial( $key, $stripe_ids, $e->getMessage() );
			throw $e;
		}
		if ( ! $row || (int) round( (float) ( $row['amount_refunded'] ?? 0 ) * 100 ) < $total ) {
			$message = sprintf(
				/* translators: %s: Stripe refund ID. */
				__( 'Stripe refunded %s, but the transaction row could not be updated. The webhook will record it.', 'paywallproject' ),
				$refund_id
			);
			$this->audit->partial( $key, $stripe_ids, $message );
			throw new \RuntimeException( $message );
		}
		$this->audit->succeed( $key, $stripe_ids );

		$result['amount_refunded'] = $total;
		$result['status']          = $status;
		return $result;
	}

	/**
	 * Claim the transaction's refund lock: one INSERT IGNORE on the options
	 * table, as the migration lock does, so exactly one commit wins. A lock
	 * older than LOCK_TTL is taken over.
	 *
	 * @param int $transaction_id Local transaction ID.
	 * @return string The lock value this request owns.
	 * @throws OperationException When another commit holds the lock.
	 */
	private function claim_lock( int $transaction_id ): string {
		$name  = self::LOCK_PREFIX . $transaction_id;
		$value = time() . ':' . wp_generate_uuid4();
		if ( $this->insert_lock( $name, $value ) ) {
			return $value;
		}
		$held = $this->stored_lock( $transaction_id );
		if ( '' !== $held && (int) strtok( $held, ':' ) <= time() - self::LOCK_TTL ) {
			$this->release_lock( $transaction_id, $held );
			if ( $this->insert_lock( $name, $value ) ) {
				return $value;
			}
		}
		throw new OperationException( 'refund_in_progress', __( 'Another refund of this transaction is in progress. Wait for it to finish, then run preview-refund again.', 'paywallproject' ), 409 );
	}

	/**
	 * The lock row's value straight from the table, or '' when there is none.
	 *
	 * @param int $transaction_id Local transaction ID.
	 * @return string
	 */
	private function stored_lock( int $transaction_id ): string {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The options cache can hold a stale value; the row is the truth.
		return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, self::LOCK_PREFIX . $transaction_id ) );
	}

	/**
	 * @param string $name  Option name.
	 * @param string $value Lock value.
	 * @return bool Whether this call created the row.
	 */
	private function insert_lock( string $name, string $value ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The row is the lock; add_option() reads then writes and cannot be exclusive.
		$rows = $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)', $wpdb->options, $name, $value, 'off' ) );
		wp_cache_delete( $name, 'options' );
		return 1 === (int) $rows;
	}

	/**
	 * Delete the lock only when it still holds this value.
	 *
	 * @param int    $transaction_id Local transaction ID.
	 * @param string $value          Lock value.
	 * @return void
	 */
	private function release_lock( int $transaction_id, string $value ): void {
		global $wpdb;
		$name = self::LOCK_PREFIX . $transaction_id;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Matching on the value keeps one request from deleting another's lock.
		$wpdb->delete(
			$wpdb->options,
			array(
				'option_name'  => $name,
				'option_value' => $value,
			)
		);
		wp_cache_delete( $name, 'options' );
	}

	/**
	 * @return never
	 * @throws OperationException Always, with the `stale_quote` code.
	 */
	private static function refuse_stale(): never {
		throw new OperationException( 'stale_quote', __( 'The refund quote has expired, was already used, or no longer matches the charge. Run preview-refund again.', 'paywallproject' ), 409 );
	}

	/**
	 * Preview an Authorize.net refund.
	 *
	 * @param array<string,mixed> $txn Refundable transaction row with `reference`.
	 * @return array<string,mixed>
	 * @throws OperationException When unconfigured or nothing remains refundable.
	 */
	private function preview_authorizenet( array $txn ): array {
		$gateway = $this->authorizenet();
		$mode    = $gateway->mode();
		if ( ! $gateway->is_configured() ) {
			throw new OperationException(
				'authorizenet_not_configured',
				sprintf(
					/* translators: %s: Authorize.net mode, sandbox or live. */
					__( 'Authorize.net is not configured for %s mode, so nothing can be refunded.', 'paywallproject' ),
					$mode
				),
				400,
				array( 'stripe_mode' => $mode )
			);
		}
		$amount   = (int) round( (float) ( $txn['amount'] ?? 0 ) * 100 );
		$refunded = (int) round( (float) ( $txn['amount_refunded'] ?? 0 ) * 100 );
		$max      = max( 0, $amount - $refunded );
		if ( $max < 1 ) {
			throw new OperationException(
				'refund_not_available',
				__( 'This charge has already been refunded in full.', 'paywallproject' ),
				400,
				array( 'stripe_mode' => $mode )
			);
		}
		$amounts  = array(
			'amount'          => $amount,
			'amount_refunded' => $refunded,
			'max_refundable'  => $max,
			'currency'        => strtoupper( (string) ( $txn['currency'] ?? 'USD' ) ),
		);
		$quote_id = $this->quotes->put(
			(int) $txn['user_id'],
			array(
				'transaction_id' => (int) $txn['id'],
				'charge'         => (string) $txn['reference'],
			),
			$amounts,
			$mode,
			time()
		);
		return array(
			'transaction_id' => (int) $txn['id'],
			'quote_id'       => $quote_id,
			'charge'         => (string) $txn['reference'],
		) + $amounts + array(
			'stripe_mode' => $mode,
			'quote_ttl'   => QuoteStore::TTL,
		);
	}

	/**
	 * Execute an Authorize.net refund (or void for unsettled full refunds).
	 *
	 * @param array<string,mixed> $txn             Transaction row.
	 * @param string              $quote_id        Quote ID.
	 * @param string              $charge_id       Authorize.net transaction ID.
	 * @param int                 $quoted_refunded Refunded total at preview time.
	 * @param int|null            $seen_refunded   Refunded total shown in UI.
	 * @param int                 $amount          Amount in cents to refund.
	 * @param string              $reason          Optional reason.
	 * @param string              $currency        Currency code.
	 * @param array<string,mixed> $amounts         Quote amounts.
	 * @param ActorContext        $actor           Actor issuing refund.
	 * @param string              $mode            Gateway mode.
	 * @param string              $lock            Lock token.
	 * @return array<string,mixed>
	 * @throws OperationException When quote is stale, lock lost, or Authorize.net refuses.
	 * @throws \Throwable When local DB update fails after refund succeeds.
	 */
	private function commit_authorizenet( array $txn, string $quote_id, string $charge_id, int $quoted_refunded, ?int $seen_refunded, int $amount, string $reason, string $currency, array $amounts, ActorContext $actor, string $mode, string $lock ): array {
		$current_refunded = (int) round( (float) ( $txn['amount_refunded'] ?? 0 ) * 100 );
		if ( $current_refunded !== $quoted_refunded ) {
			self::refuse_stale();
		}
		if ( null !== $seen_refunded && $current_refunded !== $seen_refunded ) {
			throw new OperationException( 'transaction_changed', __( 'This transaction was refunded since the page loaded. Reload it and check the figures before refunding again.', 'paywallproject' ), 409 );
		}
		if ( null === $this->quotes->take( $quote_id ) ) {
			self::refuse_stale();
		}

		$key = $this->audit->begin(
			$actor,
			'transaction',
			(string) $txn['id'],
			array(
				'quote_id' => $quote_id,
				'charge'   => $charge_id,
				'amount'   => $amount,
				'reason'   => $reason,
				'gateway'  => AuthorizeNetGateway::ID,
			),
			$mode
		);

		if ( $this->stored_lock( (int) $txn['id'] ) !== $lock ) {
			$message = __( 'Another refund of this transaction took over while this one waited. Nothing was refunded here; run preview-refund again.', 'paywallproject' );
			$this->audit->fail( $key, $message );
			throw new OperationException( 'refund_in_progress', $message, 409 );
		}

		$original_cents = (int) ( $amounts['amount'] ?? (int) round( (float) ( $txn['amount'] ?? 0 ) * 100 ) );
		$is_full        = ( $quoted_refunded + $amount ) >= $original_cents;
		$response       = $this->authorizenet()->refund_transaction( $charge_id, $amount, '', $is_full );

		if ( ! empty( $response['error'] ) || empty( $response['id'] ) ) {
			$message = self::error_message( $response, __( 'Authorize.net did not process the refund.', 'paywallproject' ) );
			$this->audit->fail( $key, $message );
			throw new OperationException( 'authorizenet_refund_failed', $message, 502 );
		}

		$refund_id = (string) $response['id'];
		$total     = $quoted_refunded + $amount;
		$status    = $total >= $original_cents ? 'refunded' : 'partially_refunded';

		try {
			$this->record_authorizenet_refund_atomic( (int) $txn['id'], $txn, $status, $total / 100, $refund_id );
		} catch ( \Throwable $e ) {
			$this->audit->partial( $key, array( $refund_id, $charge_id ), $e->getMessage() );
			throw $e;
		}

		$this->audit->succeed( $key, array( $refund_id, $charge_id ) );

		return array(
			'transaction_id'  => (int) $txn['id'],
			'refund_id'       => $refund_id,
			'charge'          => $charge_id,
			'currency'        => $currency,
			'amount'          => $amount,
			'amount_refunded' => $total,
			'status'          => $status,
		);
	}

	/**
	 * The payment reference a row can be refunded through, or '' when
	 * the row has nothing to refund.
	 *
	 * @param array<string,mixed> $txn Transaction row.
	 * @return string
	 */
	public static function refundable_reference( array $txn ): string {
		$reference = (string) ( $txn['gateway_txn_id'] ?? '' );
		$gateway   = (string) ( $txn['gateway'] ?? '' );
		$is_stripe = 'stripe' === $gateway && ( str_starts_with( $reference, 'pi_' ) || str_starts_with( $reference, 'ch_' ) );
		$is_anet   = AuthorizeNetGateway::ID === $gateway && '' !== $reference;
		$usable    = ( $is_stripe || $is_anet )
			&& in_array( (string) ( $txn['status'] ?? '' ), self::REFUNDABLE_STATUSES, true )
			&& self::local_remaining( $txn ) > 0;
		return $usable ? $reference : '';
	}

	/**
	 * What the local row says is still refundable, in the smallest unit.
	 *
	 * @param array<string,mixed> $txn Transaction row.
	 * @return int
	 */
	public static function local_remaining( array $txn ): int {
		return (int) round( (float) ( $txn['amount'] ?? 0 ) * 100 ) - (int) round( (float) ( $txn['amount_refunded'] ?? 0 ) * 100 );
	}

	/**
	 * Convert an amount typed in the row's units to the smallest unit Stripe
	 * counts. The row stores Stripe's figure divided by 100 for every currency,
	 * so the typed amount is multiplied by 100 for every currency too.
	 *
	 * @param string $amount Typed amount, such as `2.00`.
	 * @return int Smallest-unit amount, or 0 when the input is not a number.
	 */
	public static function minor_units( string $amount ): int {
		$amount = trim( $amount );
		return is_numeric( $amount ) ? (int) round( (float) $amount * 100 ) : 0;
	}

	/**
	 * A smallest-unit amount in the currency's display units, for messages.
	 *
	 * @param int    $minor    Amount as Stripe counts it.
	 * @param string $currency ISO code.
	 * @return string Such as `5.00 USD` or `500 JPY`.
	 */
	public static function display( int $minor, string $currency ): string {
		$decimals = in_array( strtoupper( $currency ), self::ZERO_DECIMAL_CURRENCIES, true ) ? 0 : 2;
		return number_format( $minor / ( 10 ** $decimals ), $decimals, '.', '' ) . ' ' . strtoupper( $currency );
	}

	/**
	 * Load a row that a refund can act on.
	 *
	 * @param int $transaction_id Local transaction ID.
	 * @return array<string,mixed> The row plus its `reference`.
	 * @throws OperationException When missing or not refundable.
	 */
	private function refundable_transaction( int $transaction_id ): array {
		$txn = $this->transactions->find( $transaction_id );
		if ( ! $txn ) {
			throw new OperationException( 'transaction_not_found', __( 'No transaction matches the given ID.', 'paywallproject' ), 404 );
		}
		$reference = self::refundable_reference( $txn );
		if ( '' === $reference ) {
			throw new OperationException(
				'refund_not_available',
				'refunded' === (string) $txn['status']
					? __( 'This transaction has already been refunded in full.', 'paywallproject' )
					: __( 'This transaction has no Stripe payment that can be refunded.', 'paywallproject' ),
				400
			);
		}
		$txn['reference'] = $reference;
		return $txn;
	}

	/**
	 * @param array<string,mixed> $response Stripe response.
	 * @param string              $fallback Message when the response has none.
	 * @return string
	 */
	private static function error_message( array $response, string $fallback ): string {
		$error   = $response['error'] ?? null;
		$message = is_array( $error ) ? (string) ( $error['message'] ?? '' ) : (string) $error;
		return '' !== $message ? $message : $fallback;
	}
}
