<?php
/**
 * Structured analytics event writer.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Insights;

use PaywallProjectAccess\Support\Logger;

/**
 * Structured analytics event writer.
 *
 * @package PaywallProjectAccess
 */
final class AnalyticsEvents {

	/**
	 * Constructor.
	 *
	 * @param Logger $logger Logger instance.
	 */
	public function __construct( private readonly Logger $logger ) {}

	/**
	 * Record checkout started event.
	 *
	 * @param int                 $user_id User ID.
	 * @param int                 $level_id Level ID.
	 * @param array<string,mixed> $context Event context.
	 */
	public function checkout_started( int $user_id, int $level_id, array $context = array() ): void {
		$this->record(
			AnalyticsEventTypes::CHECKOUT_STARTED,
			array_merge(
				array(
					'user_id'  => $user_id,
					'level_id' => $level_id,
				),
				$context
			),
			$user_id
		);
	}

	/**
	 * Record subscribe intent event.
	 *
	 * @param int                 $user_id User ID.
	 * @param int                 $level_id Level ID.
	 * @param array<string,mixed> $context Event context.
	 */
	public function subscribe_intent( int $user_id, int $level_id, array $context = array() ): void {
		$this->record(
			AnalyticsEventTypes::SUBSCRIBE_INTENT,
			array_merge(
				array(
					'user_id'  => $user_id,
					'level_id' => $level_id,
				),
				$context
			),
			$user_id
		);
	}

	/**
	 * Record subscription activated event.
	 *
	 * @param int                 $user_id User ID.
	 * @param int                 $level_id Level ID.
	 * @param array<string,mixed> $context Event context.
	 */
	public function subscription_activated( int $user_id, int $level_id, array $context = array() ): void {
		$this->record(
			AnalyticsEventTypes::SUBSCRIPTION_ACTIVATED,
			array_merge(
				array(
					'user_id'  => $user_id,
					'level_id' => $level_id,
				),
				$context
			),
			$user_id
		);
	}

	/**
	 * Record gift paid event.
	 *
	 * @param int                 $gift_id Gift ID.
	 * @param int                 $level_id Level ID.
	 * @param array<string,mixed> $context Event context.
	 */
	public function gift_paid( int $gift_id, int $level_id, array $context = array() ): void {
		$this->record(
			AnalyticsEventTypes::GIFT_PAID,
			array_merge(
				array(
					'gift_id'  => $gift_id,
					'level_id' => $level_id,
				),
				$context
			)
		);
	}

	/**
	 * Record gift redeemed event.
	 *
	 * @param int                 $gift_id Gift ID.
	 * @param int                 $user_id User ID.
	 * @param int                 $level_id Level ID.
	 * @param array<string,mixed> $context Event context.
	 */
	public function gift_redeemed( int $gift_id, int $user_id, int $level_id, array $context = array() ): void {
		$this->record(
			AnalyticsEventTypes::GIFT_REDEEMED,
			array_merge(
				array(
					'gift_id'  => $gift_id,
					'user_id'  => $user_id,
					'level_id' => $level_id,
				),
				$context
			),
			$user_id
		);
	}

	/**
	 * Record free conversion event.
	 *
	 * @param int                 $user_id User ID.
	 * @param int                 $level_id Level ID.
	 * @param int                 $source_post_id Source post ID.
	 * @param array<string,mixed> $context Event context.
	 */
	public function free_conversion( int $user_id, int $level_id, int $source_post_id, array $context = array() ): void {
		$this->record(
			AnalyticsEventTypes::FREE_CONVERSION,
			array_merge(
				array(
					'user_id'        => $user_id,
					'level_id'       => $level_id,
					'source_post_id' => $source_post_id,
				),
				$context
			),
			$user_id
		);
	}

	/**
	 * Record a subscriber status transition.
	 *
	 * Reporting counts cancellations and churn out of the event log, because a
	 * subscriber's status meta only says where they are now — the moment someone
	 * lapses and later resubscribes, the fact that they ever cancelled is gone.
	 * This is the durable record of that.
	 *
	 * @param int    $user_id    User ID.
	 * @param string $new_status Status being moved to.
	 * @param string $old_status Status being moved from.
	 * @param string $source     What triggered the change.
	 */
	public function status_changed( int $user_id, string $new_status, string $old_status, string $source = 'system' ): void {
		$this->record(
			AnalyticsEventTypes::SUBSCRIBER_STATUS_CHANGED,
			array(
				'user_id' => $user_id,
				'to'      => $new_status,
				'from'    => $old_status,
				'source'  => $source,
			),
			$user_id
		);
	}

	/**
	 * Record a failed payment attempt.
	 *
	 * @param int                 $user_id User ID.
	 * @param array<string,mixed> $context Failure context.
	 */
	public function payment_failed( int $user_id, array $context = array() ): void {
		$this->record(
			AnalyticsEventTypes::PAYMENT_FAILED,
			array_merge( array( 'user_id' => $user_id ), $context ),
			$user_id
		);
	}

	/**
	 * Record an analytics event.
	 *
	 * @param string              $type Event type.
	 * @param array<string,mixed> $payload Event payload.
	 * @param int|null            $user_id User ID.
	 */
	private function record( string $type, array $payload, ?int $user_id = null ): void {
		$this->logger->event( $type, $payload, $user_id );
	}
}
