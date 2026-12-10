<?php
/**
 * Authorize.net webhook handler with HMAC-SHA512 signature verification + dedupe.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Gateways\AuthorizeNet;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Custom plugin tables and user meta lookup for webhook subscription matching.

use PaywallProjectAccess\Container;
use PaywallProjectAccess\Database\TableRegistry;
use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Emails\EmailService;
use PaywallProjectAccess\Extras\ExtraOrders;
use PaywallProjectAccess\Insights\AnalyticsEvents;
use PaywallProjectAccess\Subscriptions\AddOns;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Subscriptions\SubscriptionService;
use PaywallProjectAccess\Subscriptions\TransactionRepository;
use PaywallProjectAccess\Support\Logger;
use PaywallProjectAccess\Support\Settings;

/**
 * Authorize.net webhook handler.
 *
 * Verifies `X-ANET-Signature` (HMAC-SHA512 over raw payload using the Signature Key),
 * deduplicates via `webhook_events` (`gateway = 'authorizenet'`), and updates
 * subscriptions, transactions, add-ons, and extras.
 *
 * @package PaywallProjectAccess
 */
final class AuthorizeNetWebhookHandler {

	/**
	 * Constructor.
	 *
	 * @param Container                $container DI container.
	 * @param AuthorizeNetGateway|null $gateway   Optional gateway override.
	 */
	public function __construct(
		private readonly Container $container,
		private readonly ?AuthorizeNetGateway $gateway = null
	) {}

	/**
	 * Handle an incoming Authorize.net webhook POST.
	 *
	 * @param string      $payload   Raw request body.
	 * @param string      $signature Value of `X-ANET-Signature` header.
	 * @param string|null $secret    Optional signature key override.
	 * @return array<string,mixed> Response array with `status`.
	 */
	public function handle( string $payload, string $signature, ?string $secret = null ): array {
		$logger  = $this->container->get( Logger::class );
		$gateway = $this->gateway ?? $this->container->get( AuthorizeNetGateway::class );
		$key     = null !== $secret ? $secret : $gateway->signature_key();

		if ( '' === $key ) {
			$logger->warning( 'authorizenet.webhook.secret_unconfigured', array() );
			return array(
				'status' => 503,
				'error'  => 'webhook_secret_unconfigured',
			);
		}

		if ( ! $gateway->verify_webhook_signature( $payload, $signature, $key ) ) {
			$logger->warning( 'authorizenet.webhook.signature_invalid', array() );
			return array(
				'status' => 400,
				'error'  => 'invalid_signature',
			);
		}

		$event = json_decode( $payload, true );
		if ( ! is_array( $event ) || empty( $event['notificationId'] ) || empty( $event['eventType'] ) ) {
			return array(
				'status' => 400,
				'error'  => 'invalid_payload',
			);
		}

		$event_id   = (string) $event['notificationId'];
		$event_type = (string) $event['eventType'];
		$data       = (array) ( $event['payload'] ?? array() );

		if ( $this->is_duplicate( $event_id ) ) {
			return array(
				'status'       => 200,
				'status_label' => 'duplicate',
			);
		}

		$ok = true;
		switch ( $event_type ) {
			case 'net.authorize.payment.authcapture.created':
				$ok = $this->on_authcapture_created( $gateway, $data );
				break;

			case 'net.authorize.customer.subscription.suspended':
				$this->on_subscription_suspended( $data );
				break;

			case 'net.authorize.customer.subscription.terminated':
			case 'net.authorize.customer.subscription.cancelled':
				$this->on_subscription_ended( $data );
				break;

			case 'net.authorize.payment.refund.created':
			case 'net.authorize.payment.void.created':
				$ok = $this->on_payment_refunded( $gateway, $data, 'net.authorize.payment.void.created' === $event_type );
				break;

			case 'net.authorize.payment.fraud.declined':
				$ok = $this->on_fraud_declined( $gateway, $data );
				break;

			default:
				$logger->info(
					'authorizenet.webhook.ignored',
					array(
						'event_id'   => $event_id,
						'event_type' => $event_type,
					)
				);
				break;
		}

		if ( ! $ok ) {
			return array(
				'status'     => 502,
				'error'      => 'gateway_lookup_failed',
				'event_id'   => $event_id,
				'event_type' => $event_type,
			);
		}

		$this->mark_processed( $event_id, $event_type );

		return array(
			'status'     => 200,
			'received'   => true,
			'event_id'   => $event_id,
			'event_type' => $event_type,
		);
	}

	/**
	 * Handle a successful auth+capture event (primarily ARB recurring renewals).
	 *
	 * @param AuthorizeNetGateway $gateway Gateway instance.
	 * @param array<string,mixed> $data    Webhook payload object.
	 * @return bool True when handled (safe to mark processed), false when transient lookup failed (retryable).
	 */
	private function on_authcapture_created( AuthorizeNetGateway $gateway, array $data ): bool {
		$trans_id = (string) ( $data['id'] ?? '' );
		if ( '' === $trans_id ) {
			return true;
		}

		/** @var TransactionRepository $transactions */
		$transactions = $this->container->get( TransactionRepository::class );
		if ( $transactions->find_by_gateway_txn( AuthorizeNetGateway::ID, $trans_id ) ) {
			// Initial checkout already recorded this transaction synchronously.
			return true;
		}

		// Atomic per-transaction lock prevents concurrent renewal deliveries from extending expiry twice.
		// If another worker currently holds the lock, return false (HTTP 502 retryable) so Authorize.net retries
		// rather than marking the event processed before the first worker succeeds.
		$lock_key = 'ppaccess_anet_tx_' . md5( $trans_id );
		if ( function_exists( 'add_option' ) && ! add_option( $lock_key, (string) time(), '', false ) ) {
			return false;
		}

		try {
			if ( $transactions->find_by_gateway_txn( AuthorizeNetGateway::ID, $trans_id ) ) {
				return true;
			}

			$details = $gateway->get_transaction_details( $trans_id );
			if ( ! empty( $details['error'] ) ) {
				return false;
			}

			$subscription_id = (string) ( $details['subscription']['id'] ?? '' );
			if ( '' === $subscription_id ) {
				return true;
			}

			$amount   = (float) ( $details['settleAmount'] ?? $details['authAmount'] ?? ( $data['authAmount'] ?? 0 ) );
			$currency = strtoupper( (string) ( $this->container->get( Settings::class )->get( 'currency', 'USD' ) ) );

			// Check add-ons first.
			$addon = $this->find_addon_by_subscription( $subscription_id );
			if ( is_array( $addon ) ) {
				$this->renew_addon( $addon, $trans_id, $amount, $currency );
				return true;
			}

			// Check recurring extras.
			$extra_order = $this->find_extra_order_by_subscription( $subscription_id );
			if ( is_array( $extra_order ) ) {
				$this->renew_extra( $extra_order, $trans_id, $amount, $currency );
				return true;
			}

			$user_id = $this->find_user_by_subscription( $subscription_id );
			if ( $user_id <= 0 ) {
				return true;
			}

			$subscriber = Subscriber::for_user( $user_id );
			if ( ! $subscriber ) {
				return true;
			}

			/** @var LevelRepository $levels */
			$levels     = $this->container->get( LevelRepository::class );
			$level      = $levels->find( $subscriber->level_id() );
			$base_time  = max( time(), $subscriber->expires_at() );
			$new_expiry = $level ? AuthorizeNetGateway::compute_period_end( $level, $base_time ) : ( $base_time + 30 * DAY_IN_SECONDS );

			$transactions->record(
				array(
					'user_id'        => $user_id,
					'level_id'       => $subscriber->level_id(),
					'gateway'        => AuthorizeNetGateway::ID,
					'gateway_txn_id' => $trans_id,
					'amount'         => $amount,
					'currency'       => $currency,
					'status'         => 'succeeded',
					'metadata'       => array(
						'subscription_id' => $subscription_id,
						'type'            => 'renewal',
					),
				)
			);

			/** @var SubscriptionService $subscriptions */
			$subscriptions = $this->container->get( SubscriptionService::class );
			$subscriptions->activate(
				$user_id,
				$subscriber->level_id(),
				$new_expiry,
				$subscription_id,
				$subscriber->customer_id(),
				AuthorizeNetGateway::ID
			);

			if ( $this->container->has( AnalyticsEvents::class ) ) {
				$this->container->get( AnalyticsEvents::class )->subscription_activated(
					$user_id,
					$subscriber->level_id(),
					array(
						'source'          => 'authorizenet_renewal',
						'gateway'         => AuthorizeNetGateway::ID,
						'subscription_id' => $subscription_id,
						'amount'          => $amount,
					)
				);
			}

			return true;
		} finally {
			if ( function_exists( 'delete_option' ) ) {
				delete_option( $lock_key );
			}
		}
	}

	/**
	 * Handle `net.authorize.customer.subscription.suspended` (payment failure on renewal).
	 *
	 * @param array<string,mixed> $data Webhook payload object.
	 * @return void
	 */
	private function on_subscription_suspended( array $data ): void {
		$subscription_id = (string) ( $data['id'] ?? '' );
		if ( '' === $subscription_id ) {
			return;
		}

		$user_id = $this->find_user_by_subscription( $subscription_id );
		if ( $user_id <= 0 ) {
			return;
		}

		/** @var SubscriptionService $subscriptions */
		$subscriptions = $this->container->get( SubscriptionService::class );
		$subscriptions->mark_past_due( $user_id );

		if ( $this->container->has( AnalyticsEvents::class ) ) {
			$this->container->get( AnalyticsEvents::class )->payment_failed(
				$user_id,
				array(
					'gateway'         => AuthorizeNetGateway::ID,
					'subscription_id' => $subscription_id,
				)
			);
		}
	}

	/**
	 * Handle `net.authorize.customer.subscription.terminated` / `cancelled`.
	 *
	 * @param array<string,mixed> $data Webhook payload object.
	 * @return void
	 */
	private function on_subscription_ended( array $data ): void {
		$subscription_id = (string) ( $data['id'] ?? '' );
		if ( '' === $subscription_id ) {
			return;
		}

		// Check add-ons first.
		$addon = $this->find_addon_by_subscription( $subscription_id );
		if ( is_array( $addon ) ) {
			$this->end_addon( $addon );
			return;
		}

		$user_id = $this->find_user_by_subscription( $subscription_id );
		if ( $user_id <= 0 ) {
			return;
		}

		$subscriber = Subscriber::for_user( $user_id );
		if ( ! $subscriber ) {
			return;
		}

		$old_status = $subscriber->status();
		// If the reader still has paid time remaining, keep pending_cancel until ExpirationCron runs.
		$new_status = $subscriber->expires_at() > time() ? Subscriber::STATUS_PENDING_CANCEL : Subscriber::STATUS_CANCELED;
		if ( $old_status === $new_status ) {
			return;
		}

		update_user_meta( $user_id, Subscriber::META_STATUS, $new_status );
		do_action( 'ppaccess_subscriber_status_changed', $user_id, $new_status, $old_status );
	}

	/**
	 * Handle refund or void webhook notifications.
	 *
	 * @param AuthorizeNetGateway $gateway Gateway instance.
	 * @param array<string,mixed> $data    Webhook payload object.
	 * @param bool                $is_void True for void events.
	 * @return bool True when handled, false when lookup failed (retryable).
	 */
	private function on_payment_refunded( AuthorizeNetGateway $gateway, array $data, bool $is_void ): bool {
		$event_trans_id = (string) ( $data['id'] ?? '' );
		if ( '' === $event_trans_id ) {
			return true;
		}

		/** @var TransactionRepository $transactions */
		$transactions = $this->container->get( TransactionRepository::class );

		$target_txn = $transactions->find_by_gateway_txn( AuthorizeNetGateway::ID, $event_trans_id );
		$refund_amt = (float) ( $data['authAmount'] ?? 0 );

		// For refunds, Authorize.net creates a new transaction ID referencing the original via refTransId.
		if ( ! $target_txn ) {
			$details = $gateway->get_transaction_details( $event_trans_id );
			if ( ! empty( $details['error'] ) ) {
				return false;
			}
			$ref_id = (string) ( $details['refTransId'] ?? '' );
			if ( '' !== $ref_id ) {
				$target_txn = $transactions->find_by_gateway_txn( AuthorizeNetGateway::ID, $ref_id );
			}
			if ( $refund_amt <= 0 ) {
				$refund_amt = (float) ( $details['settleAmount'] ?? $details['authAmount'] ?? 0 );
			}
		}

		if ( ! $target_txn ) {
			return true;
		}

		// Reconcile by gateway refund transaction ID so synchronous admin refunds are never double-counted.
		$meta = $target_txn['metadata'] ?? array();
		if ( is_string( $meta ) && '' !== $meta ) {
			$decoded = json_decode( $meta, true );
			$meta    = is_array( $decoded ) ? $decoded : array();
		}
		if ( ! is_array( $meta ) ) {
			$meta = array();
		}
		$recorded_ids = isset( $meta['authorizenet_refund_ids'] ) && is_array( $meta['authorizenet_refund_ids'] )
			? array_map( 'strval', $meta['authorizenet_refund_ids'] )
			: array();
		if ( in_array( $event_trans_id, $recorded_ids, true ) ) {
			return true;
		}

		$original_amount = (float) ( $target_txn['amount'] ?? 0 );
		$already         = (float) ( $target_txn['amount_refunded'] ?? 0 );
		if ( $is_void && $refund_amt <= 0 ) {
			$refund_amt = $original_amount;
		}

		$total_refunded = min( $original_amount, max( $already, $already + $refund_amt ) );
		if ( $total_refunded <= $already && 'refunded' === (string) ( $target_txn['status'] ?? '' ) ) {
			return true;
		}

		$status = ( $original_amount > 0 && $total_refunded >= $original_amount ) ? 'refunded' : 'partially_refunded';
		$transactions->update_refund( (int) $target_txn['id'], $status, $total_refunded );

		$recorded_ids[]                  = $event_trans_id;
		$meta['authorizenet_refund_ids'] = $recorded_ids;
		global $wpdb;
		$wpdb->update(
			$transactions->table(),
			array( 'metadata' => wp_json_encode( $meta ) ),
			array( 'id' => (int) $target_txn['id'] ),
			array( '%s' ),
			array( '%d' )
		);

		return true;
	}

	/**
	 * Handle fraud-declined notification.
	 *
	 * @param AuthorizeNetGateway $gateway Gateway instance.
	 * @param array<string,mixed> $data    Webhook payload object.
	 * @return bool True when handled, false when lookup failed (retryable).
	 */
	private function on_fraud_declined( AuthorizeNetGateway $gateway, array $data ): bool {
		$trans_id = (string) ( $data['id'] ?? '' );
		if ( '' === $trans_id ) {
			return true;
		}
		$details = $gateway->get_transaction_details( $trans_id );
		if ( ! empty( $details['error'] ) ) {
			return false;
		}
		$subscription_id = (string) ( $details['subscription']['id'] ?? '' );
		if ( '' !== $subscription_id ) {
			$this->on_subscription_suspended( array( 'id' => $subscription_id ) );
		}
		return true;
	}

	/**
	 * Find WordPress user ID owning an Authorize.net subscription ID.
	 *
	 * @param string $subscription_id ARB subscriptionId.
	 * @return int
	 */
	private function find_user_by_subscription( string $subscription_id ): int {
		$users = get_users(
			array(
				'meta_key'   => Subscriber::META_SUBSCRIPTION,
				'meta_value' => $subscription_id,
				'number'     => 1,
				'fields'     => 'ID',
			)
		);
		return (int) ( $users[0] ?? 0 );
	}

	/**
	 * Find an add-on row by ARB subscription ID.
	 *
	 * @param string $subscription_id ARB subscriptionId.
	 * @return array<string,mixed>|null
	 */
	private function find_addon_by_subscription( string $subscription_id ): ?array {
		global $wpdb;
		$table = $wpdb->prefix . TableRegistry::ADDONS;
		$row   = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE subscription_id = %s LIMIT 1", $subscription_id ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from registry.
			ARRAY_A
		);
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Renew an add-on row when an ARB renewal transaction lands.
	 *
	 * @param array<string,mixed> $addon    Add-on DB row.
	 * @param string              $trans_id Transaction ID.
	 * @param float               $amount   Charged amount.
	 * @param string              $currency Currency code.
	 * @return void
	 */
	private function renew_addon( array $addon, string $trans_id, float $amount, string $currency ): void {
		global $wpdb;
		$table      = $wpdb->prefix . TableRegistry::ADDONS;
		$levels     = $this->container->get( LevelRepository::class );
		$level      = $levels->find( (int) ( $addon['level_id'] ?? 0 ) );
		$base_time  = max( time(), (int) ( $addon['expires_at'] ?? 0 ) );
		$new_expiry = $level ? AuthorizeNetGateway::compute_period_end( $level, $base_time ) : ( $base_time + 30 * DAY_IN_SECONDS );

		$wpdb->update(
			$table,
			array(
				'status'     => Subscriber::STATUS_ACTIVE,
				'expires_at' => $new_expiry,
			),
			array( 'id' => (int) $addon['id'] ),
			array( '%s', '%d' ),
			array( '%d' )
		);

		$this->container->get( TransactionRepository::class )->record(
			array(
				'user_id'        => (int) $addon['user_id'],
				'level_id'       => (int) $addon['level_id'],
				'gateway'        => AuthorizeNetGateway::ID,
				'gateway_txn_id' => $trans_id,
				'amount'         => $amount,
				'currency'       => $currency,
				'status'         => 'succeeded',
				'metadata'       => array(
					'subscription_id' => (string) $addon['subscription_id'],
					'addon_id'        => (int) $addon['id'],
					'type'            => 'addon_renewal',
				),
			)
		);
	}

	/**
	 * Mark an add-on canceled or pending_cancel when its ARB subscription ends.
	 *
	 * @param array<string,mixed> $addon Add-on DB row.
	 * @return void
	 */
	private function end_addon( array $addon ): void {
		global $wpdb;
		$table      = $wpdb->prefix . TableRegistry::ADDONS;
		$new_status = ( (int) ( $addon['expires_at'] ?? 0 ) > time() ) ? Subscriber::STATUS_PENDING_CANCEL : Subscriber::STATUS_CANCELED;
		$wpdb->update(
			$table,
			array( 'status' => $new_status ),
			array( 'id' => (int) $addon['id'] ),
			array( '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Find a recurring extra order by ARB subscription ID.
	 *
	 * @param string $subscription_id ARB subscriptionId.
	 * @return array<string,mixed>|null
	 */
	private function find_extra_order_by_subscription( string $subscription_id ): ?array {
		global $wpdb;
		$table = $wpdb->prefix . TableRegistry::EXTRA_ORDERS;
		$row   = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE subscription_id = %s LIMIT 1", $subscription_id ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from registry.
			ARRAY_A
		);
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Record a renewal transaction for a recurring extra order.
	 *
	 * @param array<string,mixed> $order    Extra order DB row.
	 * @param string              $trans_id Transaction ID.
	 * @param float               $amount   Charged amount.
	 * @param string              $currency Currency code.
	 * @return void
	 */
	private function renew_extra( array $order, string $trans_id, float $amount, string $currency ): void {
		global $wpdb;
		$order_id = (int) ( $order['id'] ?? 0 );
		if ( $order_id > 0 ) {
			$extra_id = (int) ( $order['extra_id'] ?? 0 );
			$billing  = 'month';
			if ( $extra_id > 0 ) {
				$extra_row = $wpdb->get_row(
					$wpdb->prepare( 'SELECT billing FROM %i WHERE id = %d LIMIT 1', $wpdb->prefix . TableRegistry::EXTRAS, $extra_id ),
					ARRAY_A
				);
				if ( is_array( $extra_row ) && 'year' === (string) ( $extra_row['billing'] ?? '' ) ) {
					$billing = 'year';
				}
			}
			$base_ts    = max( time(), (int) ( $order['expires_at'] ?? 0 ) );
			$new_expiry = strtotime( 'year' === $billing ? '+1 year' : '+1 month', $base_ts );
			$new_expiry = false !== $new_expiry ? $new_expiry : ( $base_ts + 30 * DAY_IN_SECONDS );
			$wpdb->update(
				$wpdb->prefix . TableRegistry::EXTRA_ORDERS,
				array(
					'status'     => 'active',
					'expires_at' => $new_expiry,
					'updated_at' => current_time( 'mysql', true ),
				),
				array( 'id' => $order_id ),
				array( '%s', '%d', '%s' ),
				array( '%d' )
			);
		}

		$this->container->get( TransactionRepository::class )->record(
			array(
				'user_id'        => (int) ( $order['user_id'] ?? 0 ),
				'level_id'       => 0,
				'gateway'        => AuthorizeNetGateway::ID,
				'gateway_txn_id' => $trans_id,
				'amount'         => $amount,
				'currency'       => $currency,
				'status'         => 'succeeded',
				'metadata'       => array(
					'subscription_id' => (string) ( $order['subscription_id'] ?? '' ),
					'extra_id'        => (int) ( $order['extra_id'] ?? 0 ),
					'order_id'        => $order_id,
					'type'            => 'extra_renewal',
				),
			)
		);
	}

	/**
	 * Check whether an Authorize.net notificationId was already processed.
	 *
	 * @param string $event_id Notification ID.
	 * @return bool
	 */
	private function is_duplicate( string $event_id ): bool {
		global $wpdb;
		$table = $wpdb->prefix . TableRegistry::WEBHOOK_EVENTS;
		$found = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$table} WHERE gateway = %s AND event_id = %s LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from registry.
				AuthorizeNetGateway::ID,
				$event_id
			)
		);
		return ! empty( $found );
	}

	/**
	 * Record a processed Authorize.net webhook notification.
	 *
	 * @param string $event_id   Notification ID.
	 * @param string $event_type Event type string.
	 * @return void
	 */
	private function mark_processed( string $event_id, string $event_type ): void {
		global $wpdb;
		$table = $wpdb->prefix . TableRegistry::WEBHOOK_EVENTS;
		$wpdb->insert(
			$table,
			array(
				'gateway'      => AuthorizeNetGateway::ID,
				'event_id'     => $event_id,
				'event_type'   => $event_type,
				'processed_at' => current_time( 'mysql', true ),
			),
			array( '%s', '%s', '%s', '%s' )
		);
	}
}
