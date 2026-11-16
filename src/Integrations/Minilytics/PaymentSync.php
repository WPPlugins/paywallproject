<?php
/**
 * Sends payments and refunds to Minilytics.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Integrations\Minilytics;

use PaywallProjectAccess\Subscriptions\TransactionRepository;
use PaywallProjectAccess\Support\Logger;
use PaywallProjectAccess\Support\Settings;
use WP_User;

/**
 * Sends every paid transaction, and every refund, to the Minilytics payments
 * API, so revenue shows up against the visit that brought the reader in.
 *
 * Transactions are recorded inside checkout and Stripe webhook requests, so
 * sending only schedules a WP-Cron job; a slow analytics server never slows
 * down a payment. The visitor is worked out when the job is scheduled,
 * because that is the only moment the reader's own request may be at hand.
 *
 * Minilytics ignores a transaction ID it has already seen, so a retry after
 * a timeout cannot count a payment twice. A refund is sent as the amount
 * refunded since the last one, under an ID made from the new total, so each
 * partial refund is counted once.
 */
final class PaymentSync {

	public const HOOK = 'ppaccess_minilytics_send';

	public const KIND_PAYMENT = 'payment';

	public const KIND_REFUND = 'refund';

	/**
	 * Seconds to wait before each retry. Its length is the number of retries.
	 *
	 * @var int[]
	 */
	private const BACKOFF = array( 60, 300, 1800, 7200 );

	/**
	 * Constructor.
	 *
	 * @param TransactionRepository $transactions Transactions.
	 * @param Settings              $settings     Plugin settings.
	 * @param Logger                $logger       Plugin logger.
	 */
	public function __construct(
		private readonly TransactionRepository $transactions,
		private readonly Settings $settings,
		private readonly Logger $logger
	) {}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'ppaccess_transaction_recorded', array( $this, 'on_recorded' ), 20, 2 );
		add_action( 'ppaccess_transaction_refunded', array( $this, 'on_refunded' ), 20, 3 );
		add_action( self::HOOK, array( $this, 'run' ), 10, 6 );
	}

	/**
	 * Queue a newly recorded paid transaction.
	 *
	 * @param int                 $user_id     User ID.
	 * @param array<string,mixed> $transaction Transaction row.
	 * @return void
	 */
	public function on_recorded( $user_id, $transaction ): void {
		$transaction = (array) $transaction;
		$metadata    = is_array( $transaction['metadata'] ?? null ) ? $transaction['metadata'] : array();
		if ( 'succeeded' !== (string) ( $transaction['status'] ?? '' ) || (float) ( $transaction['amount'] ?? 0 ) <= 0 ) {
			return;
		}
		// Rows brought over from Leaky Paywall are past sales, not new ones.
		if ( isset( $metadata['leaky_paywall_transaction_id'] ) ) {
			return;
		}
		$this->enqueue( (int) ( $transaction['id'] ?? 0 ), self::KIND_PAYMENT, $this->visitor_for( (int) $user_id ) );
	}

	/**
	 * Queue the part of a transaction refunded just now.
	 *
	 * @param int   $transaction_id Transaction ID.
	 * @param float $total          Total refunded now, in major units.
	 * @param float $previous       Total refunded before, in major units.
	 * @return void
	 */
	public function on_refunded( $transaction_id, $total, $previous = 0.0 ): void {
		$total_cents    = (int) round( (float) $total * 100 );
		$previous_cents = (int) round( (float) $previous * 100 );
		if ( $total_cents > $previous_cents ) {
			$this->enqueue( (int) $transaction_id, self::KIND_REFUND, '', $total_cents, $previous_cents );
		}
	}

	/**
	 * Send one queued transaction.
	 *
	 * @param int    $transaction_id Transaction ID.
	 * @param string $kind           KIND_PAYMENT or KIND_REFUND.
	 * @param string $visitor        Minilytics visitor ID, or ''.
	 * @param int    $attempt        Zero-based attempt number.
	 * @param int    $refunded       For a refund, total refunded now, in cents.
	 * @param int    $previously     For a refund, total refunded before, in cents.
	 * @return void
	 */
	public function run( $transaction_id, $kind = self::KIND_PAYMENT, $visitor = '', $attempt = 0, $refunded = 0, $previously = 0 ): void {
		$transaction_id = (int) $transaction_id;
		$kind           = (string) $kind;
		$attempt        = (int) $attempt;
		$transaction    = $this->transactions->find( $transaction_id );
		$endpoint       = self::endpoint( (string) $this->settings->get( 'minilytics_url', '' ) );
		$api_key        = trim( (string) $this->settings->get( 'minilytics_api_key', '' ) );
		if ( null === $transaction || '' === $endpoint || '' === $api_key ) {
			return;
		}

		$body     = $this->payload( $transaction, $kind, (string) $visitor, (int) $refunded, (int) $previously );
		$response = wp_remote_post(
			$endpoint,
			array(
				'timeout' => 15,
				'headers' => array(
					'Authorization' => 'Bearer ' . $api_key,
					'Content-Type'  => 'application/json',
				),
				'body'    => (string) wp_json_encode( $body ),
			)
		);

		$code = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		if ( $code >= 200 && $code < 300 ) {
			$this->logger->debug(
				'minilytics.sent',
				array(
					'transaction_id' => $transaction_id,
					'kind'           => $kind,
				),
				(int) $transaction['user_id']
			);
			return;
		}

		$message = is_wp_error( $response ) ? $response->get_error_message() : 'HTTP ' . $code . ' ' . wp_remote_retrieve_body( $response );
		// A bad key or a rejected payload will not get better by waiting.
		$retry = 0 === $code || 429 === $code || $code >= 500;
		if ( $retry && isset( self::BACKOFF[ $attempt ] ) ) {
			wp_schedule_single_event( time() + self::BACKOFF[ $attempt ], self::HOOK, array( $transaction_id, $kind, (string) $visitor, $attempt + 1, (int) $refunded, (int) $previously ) );
			$this->logger->warning(
				'minilytics.retry',
				array(
					'transaction_id' => $transaction_id,
					'attempt'        => $attempt + 1,
					'message'        => $message,
				)
			);
			return;
		}
		$this->logger->error(
			'minilytics.failed',
			array(
				'transaction_id' => $transaction_id,
				'attempts'       => $attempt + 1,
				'message'        => $message,
			)
		);
	}

	/**
	 * The body Minilytics expects for a transaction.
	 *
	 * @param array<string,mixed> $transaction Transaction row.
	 * @param string              $kind        KIND_PAYMENT or KIND_REFUND.
	 * @param string              $visitor     Visitor ID captured when queued.
	 * @param int                 $refunded    For a refund, total refunded now, in cents.
	 * @param int                 $previously  For a refund, total refunded before, in cents.
	 * @return array<string,mixed>
	 */
	public function payload( array $transaction, string $kind, string $visitor, int $refunded = 0, int $previously = 0 ): array {
		$user_id  = (int) ( $transaction['user_id'] ?? 0 );
		$metadata = $transaction['metadata'] ?? array();
		if ( is_string( $metadata ) ) {
			$metadata = json_decode( $metadata, true );
		}
		$metadata = is_array( $metadata ) ? $metadata : array();
		$user     = $user_id > 0 ? get_user_by( 'id', $user_id ) : false;
		// A refund carries no visitor: the account's may have changed since the
		// purchase, and Minilytics finds the buyer's own visit by customer ID.
		if ( '' === $visitor && $user_id > 0 && self::KIND_PAYMENT === $kind ) {
			$visitor = (string) get_user_meta( $user_id, Tracker::META_VISITOR, true );
		}
		// A gift buyer has no account; their email is on the gift.
		$email   = $user instanceof WP_User ? (string) $user->user_email : (string) ( $metadata['purchaser_email'] ?? '' );
		$created = strtotime( (string) ( $transaction['created_at'] ?? '' ) . ' UTC' );

		$body = array(
			'transaction_id' => 'ppaccess-' . (int) $transaction['id'],
			'amount'         => round( (float) ( $transaction['amount'] ?? 0 ), 2 ),
			'currency'       => strtoupper( (string) ( $transaction['currency'] ?? 'USD' ) ),
			'timestamp'      => gmdate( 'c', false === $created ? time() : $created ),
			// Stripe's own word for a scheduled renewal invoice.
			'renewal'        => 'subscription_cycle' === (string) ( $metadata['billing_reason'] ?? '' ),
		);
		if ( self::KIND_REFUND === $kind ) {
			$body['transaction_id'] .= '-refunded-' . $refunded;
			$body['amount']          = round( ( $refunded - $previously ) / 100, 2 );
			$body['refunded']        = true;
			$body['timestamp']       = gmdate( 'c' );
		}
		if ( '' !== $visitor ) {
			$body['visitor_id'] = $visitor;
		}
		if ( $user_id > 0 ) {
			$body['customer_id'] = (string) $user_id;
		}
		if ( '' !== $email ) {
			$body['email'] = strtolower( $email );
		}
		if ( $user instanceof WP_User && '' !== (string) $user->display_name ) {
			$body['name'] = (string) $user->display_name;
		}
		return $body;
	}

	/**
	 * The payments API URL for a Minilytics address.
	 *
	 * @param string $base Minilytics address, e.g. https://stats.example.com.
	 * @return string Endpoint, or '' when no address is set.
	 */
	public static function endpoint( string $base ): string {
		$base = untrailingslashit( trim( $base ) );
		return '' === $base ? '' : $base . '/api/v1/payments';
	}

	/**
	 * Schedule a send, unless the same one is already waiting.
	 *
	 * @param int    $transaction_id Transaction ID.
	 * @param string $kind           KIND_PAYMENT or KIND_REFUND.
	 * @param string $visitor        Visitor ID, or ''.
	 * @param int    $refunded       For a refund, total refunded now, in cents.
	 * @param int    $previously     For a refund, total refunded before, in cents.
	 * @return void
	 */
	private function enqueue( int $transaction_id, string $kind, string $visitor, int $refunded = 0, int $previously = 0 ): void {
		if ( $transaction_id <= 0 ) {
			return;
		}
		$args = array( $transaction_id, $kind, $visitor, 0, $refunded, $previously );
		if ( false === wp_next_scheduled( self::HOOK, $args ) ) {
			wp_schedule_single_event( time(), self::HOOK, $args );
		}
	}

	/**
	 * The visitor to credit for a transaction recorded in this request.
	 *
	 * @param int $user_id Paying account; 0 for a guest.
	 * @return string
	 */
	private function visitor_for( int $user_id ): string {
		$visitor = Tracker::visitor_from_request( $user_id );
		if ( '' === $visitor && $user_id > 0 ) {
			$visitor = (string) get_user_meta( $user_id, Tracker::META_VISITOR, true );
		}
		return $visitor;
	}
}
