<?php
/**
 * Support actions on one subscriber's billing, gifts, and emails.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Subscriptions;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are escaped at REST/admin output boundaries.

use Closure;
use PaywallProjectAccess\ArticleGifts\ArticleGiftService;
use PaywallProjectAccess\Domain\GroupAccount;
use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Emails\EmailService;
use PaywallProjectAccess\Emails\WelcomeEmail;
use PaywallProjectAccess\Gateways\Stripe\StripeGateway;
use PaywallProjectAccess\Groups\GroupService;
use PaywallProjectAccess\Support\ActorContext;
use PaywallProjectAccess\Support\AuditLog;
use PaywallProjectAccess\Support\OperationException;
use PaywallProjectAccess\Support\Settings;
use RuntimeException;
use Throwable;

/**
 * Each action opens an audit row before it acts and closes it as succeeded
 * or failed. Stripe writes carry that row's key.
 *
 * @package PaywallProjectAccess
 */
final class SupportActionService {

	public const GIFT_GRANT_EXTRA = 'grant_extra';
	public const GIFT_RESET_USAGE = 'reset_usage';
	public const GIFT_CLEAR_EXTRA = 'clear_extra';

	/**
	 * Constructor.
	 *
	 * @param StripeGateway       $stripe        Stripe gateway.
	 * @param AuditLog            $audit         Audit log.
	 * @param SubscriptionService $subscriptions Coupon checks and Stripe coupon IDs.
	 * @param Settings            $settings      Settings.
	 * @param ArticleGiftService  $article_gifts Gift-article allowance.
	 * @param Gifts               $gifts         Gift subscriptions.
	 * @param WelcomeEmail        $welcome       Welcome email.
	 * @param GroupService        $groups        Group accounts.
	 * @param EmailService        $emails        Mail errors from the last send.
	 * @param CouponRepository    $coupons       Coupon redemption counts.
	 */
	public function __construct(
		private readonly StripeGateway $stripe,
		private readonly AuditLog $audit,
		private readonly SubscriptionService $subscriptions,
		private readonly Settings $settings,
		private readonly ArticleGiftService $article_gifts,
		private readonly Gifts $gifts,
		private readonly WelcomeEmail $welcome,
		private readonly GroupService $groups,
		private readonly EmailService $emails,
		private readonly CouponRepository $coupons
	) {}

	/**
	 * Apply a site coupon to the subscriber's Stripe subscription and count it
	 * as a redemption.
	 *
	 * @param int          $user_id Subscriber.
	 * @param string       $code    Coupon code.
	 * @param ActorContext $actor   Who is acting.
	 * @return array<string,mixed>
	 * @throws OperationException When the coupon or subscription does not qualify, or Stripe refuses.
	 */
	public function apply_coupon( int $user_id, string $code, ActorContext $actor ): array {
		$subscriber      = $this->managed( $user_id );
		$subscription_id = $this->subscription_id( $subscriber );
		$code            = strtoupper( trim( $code ) );
		$level           = $this->subscriptions->levels()->find( $subscriber->level_id() );
		if ( '' === $code || ! $level ) {
			throw new OperationException( 'ppaccess_invalid_coupon', sprintf( /* translators: %s: coupon code. */ __( 'Coupon %s cannot be applied to this subscriber.', 'paywallproject' ), $code ), 422 );
		}
		$this->refuse_if_exhausted( $code );
		try {
			$coupon = (array) $this->subscriptions->validate_coupon_for_level( $code, $level );
		} catch ( RuntimeException $e ) {
			throw new OperationException( 'ppaccess_invalid_coupon', sprintf( /* translators: 1: coupon code, 2: reason. */ __( 'Coupon %1$s cannot be applied. %2$s', 'paywallproject' ), $code, $e->getMessage() ), 422, array(), $e );
		}

		return $this->audited(
			$actor,
			'subscriber',
			$user_id,
			array(
				'coupon_code'         => $code,
				'stripe_subscription' => $subscription_id,
			),
			function ( string $key, array &$touched ) use ( $coupon, $level, $subscription_id, $user_id, $code ): array {
				$coupon_id = (int) $coupon['id'];
				if ( ! $this->coupons->increment_redemptions( $coupon_id ) ) {
					$this->refuse_if_exhausted( $code );
					throw new OperationException( 'ppaccess_coupon_not_counted', __( 'Could not record the coupon redemption, so the coupon was not applied. Try again.', 'paywallproject' ), 503 );
				}
				try {
					$stripe_coupon_id = $this->subscriptions->stripe_coupon_id_for( $coupon, $level, $key . '-coupon' );
					$touched[]        = $stripe_coupon_id;
					$this->assert_stripe( $this->stripe->apply_coupon_to_subscription( $subscription_id, $stripe_coupon_id, $key ), __( 'Stripe did not apply the coupon.', 'paywallproject' ) );
				} catch ( Throwable $e ) {
					$this->coupons->release_redemption( $coupon_id );
					throw $e;
				}
				$touched[] = $subscription_id;
				return array(
					'user_id'             => $user_id,
					'stripe_subscription' => $subscription_id,
					'coupon_code'         => $code,
					'stripe_coupon'       => $stripe_coupon_id,
					'outcome'             => 'applied',
					'stripe_mode'         => $this->stripe->mode(),
				);
			}
		);
	}

	/**
	 * Remove the discount from the subscriber's Stripe subscription. A
	 * subscription with no discount is left alone.
	 *
	 * @param int          $user_id Subscriber.
	 * @param ActorContext $actor   Who is acting.
	 * @return array<string,mixed>
	 * @throws OperationException When there is no subscription or Stripe refuses.
	 */
	public function remove_discount( int $user_id, ActorContext $actor ): array {
		$subscription_id = $this->subscription_id( $this->managed( $user_id ) );
		$result          = array(
			'user_id'             => $user_id,
			'stripe_subscription' => $subscription_id,
			'outcome'             => 'unchanged',
			'stripe_mode'         => $this->stripe->mode(),
		);

		$current = $this->stripe->retrieve_subscription( $subscription_id );
		if ( empty( $current ) || isset( $current['error'] ) ) {
			throw new OperationException( 'stripe_read_failed', __( 'Could not read the Stripe subscription. Check the Stripe connection.', 'paywallproject' ), 502 );
		}
		if ( empty( $current['discount'] ) && empty( $current['discounts'] ) ) {
			return $result;
		}

		return $this->audited(
			$actor,
			'subscriber',
			$user_id,
			array( 'stripe_subscription' => $subscription_id ),
			function ( string $key, array &$touched ) use ( $result, $subscription_id ): array {
				$this->assert_stripe( $this->stripe->delete_subscription_discount( $subscription_id, $key ), __( 'Stripe did not remove the discount.', 'paywallproject' ) );
				$touched[] = $subscription_id;
				return array( 'outcome' => 'removed' ) + $result;
			}
		);
	}

	/**
	 * Void one of the subscriber's open invoices so Stripe stops collecting it.
	 * Without an invoice ID, the subscriber's only open invoice is voided.
	 *
	 * @param int          $user_id    Subscriber.
	 * @param string       $invoice_id Stripe invoice ID, or '' for the only open one.
	 * @param ActorContext $actor      Who is acting.
	 * @return array<string,mixed>
	 * @throws OperationException When no single voidable invoice of this subscriber matches, or Stripe refuses.
	 */
	public function void_open_invoice( int $user_id, string $invoice_id, ActorContext $actor ): array {
		$customer = $this->customer_id( $this->managed( $user_id ) );
		$invoice  = '' === $invoice_id ? $this->only_open_invoice( $customer ) : $this->customer_invoice( $customer, $invoice_id );
		$id       = (string) $invoice['id'];
		$status   = (string) ( $invoice['status'] ?? '' );
		$result   = array(
			'user_id'     => $user_id,
			'invoice_id'  => $id,
			'status'      => $status,
			'amount_due'  => (int) ( $invoice['amount_due'] ?? 0 ),
			'currency'    => (string) ( $invoice['currency'] ?? '' ),
			'outcome'     => 'unchanged',
			'stripe_mode' => $this->stripe->mode(),
		);
		if ( 'void' === $status ) {
			return $result;
		}
		if ( ! in_array( $status, array( 'open', 'uncollectible' ), true ) ) {
			throw new OperationException( 'ppaccess_invoice_not_voidable', sprintf( /* translators: 1: invoice ID, 2: invoice status. */ __( 'Invoice %1$s is %2$s. Only an open or uncollectible invoice can be voided.', 'paywallproject' ), $id, $status ), 409 );
		}

		return $this->audited(
			$actor,
			'subscriber',
			$user_id,
			array( 'invoice_id' => $id ),
			function ( string $key, array &$touched ) use ( $result, $id ): array {
				$this->assert_stripe( $this->stripe->void_invoice( $id, $key ), __( 'Stripe did not void the invoice.', 'paywallproject' ) );
				$touched[] = $id;
				return array(
					'status'  => 'void',
					'outcome' => 'voided',
				) + $result;
			}
		);
	}

	/**
	 * Create a Stripe billing portal session where the subscriber updates
	 * their own card. Returns the link only.
	 *
	 * @param int          $user_id Subscriber.
	 * @param ActorContext $actor   Who is acting.
	 * @return array<string,mixed>
	 * @throws OperationException When there is no Stripe customer or Stripe refuses.
	 */
	public function billing_portal_link( int $user_id, ActorContext $actor ): array {
		$customer   = $this->customer_id( $this->managed( $user_id ) );
		$account_id = (int) $this->settings->get( 'page_for_account', 0 );
		$return_url = $account_id > 0 ? (string) get_permalink( $account_id ) : home_url( '/' );

		return $this->audited(
			$actor,
			'subscriber',
			$user_id,
			array(),
			function ( string $key, array &$touched ) use ( $customer, $return_url, $user_id ): array {
				$session = $this->stripe->create_billing_portal_session_data( $customer, $return_url, $key );
				$this->assert_stripe( $session, __( 'Stripe did not create a billing portal session.', 'paywallproject' ) );
				$touched[] = (string) ( $session['id'] ?? '' );
				$url       = (string) ( $session['url'] ?? '' );
				if ( '' === $url ) {
					throw new OperationException( 'ppaccess_stripe_error', __( 'Stripe did not return a billing portal URL.', 'paywallproject' ), 502 );
				}
				return array(
					'user_id'     => $user_id,
					'url'         => $url,
					'stripe_mode' => $this->stripe->mode(),
				);
			}
		);
	}

	/**
	 * Change this month's gift-article allowance.
	 *
	 * @param int          $user_id Subscriber.
	 * @param string       $action  One of the GIFT_* constants.
	 * @param int          $extra   Gifts to add, for GIFT_GRANT_EXTRA.
	 * @param ActorContext $actor   Who is acting.
	 * @return array<string,mixed>
	 * @throws OperationException When the action or amount is invalid, or the subscriber cannot gift.
	 */
	public function adjust_article_gifts( int $user_id, string $action, int $extra, ActorContext $actor ): array {
		if ( ! in_array( $action, array( self::GIFT_GRANT_EXTRA, self::GIFT_RESET_USAGE, self::GIFT_CLEAR_EXTRA ), true ) ) {
			throw new OperationException( 'ppaccess_invalid_gift_action', __( 'action must be grant_extra, reset_usage, or clear_extra.', 'paywallproject' ), 400 );
		}
		if ( self::GIFT_GRANT_EXTRA === $action && $extra < 1 ) {
			throw new OperationException( 'ppaccess_invalid_gift_extra', __( 'grant_extra needs extra of at least 1.', 'paywallproject' ), 400 );
		}
		if ( ! $this->article_gifts->can_gift( $user_id ) ) {
			throw new OperationException( 'ppaccess_gifts_not_included', __( 'This subscriber\'s level doesn\'t include gift articles, or their subscription isn\'t active.', 'paywallproject' ), 409 );
		}

		return $this->audited(
			$actor,
			'subscriber',
			$user_id,
			array(
				'action' => $action,
				'extra'  => $extra,
			),
			function () use ( $user_id, $action, $extra ): array {
				match ( $action ) {
					self::GIFT_RESET_USAGE => $this->article_gifts->reset_usage( $user_id ),
					self::GIFT_CLEAR_EXTRA => $this->article_gifts->grant_extra( $user_id, 0 ),
					default                => $this->article_gifts->grant_extra( $user_id, $extra ),
				};
				return array(
					'user_id' => $user_id,
					'action'  => $action,
					'quota'   => $this->article_gifts->quota( $user_id ),
				);
			}
		);
	}

	/**
	 * Send a paid gift subscription's email to its recipient again. A gift
	 * scheduled for a later date is sent early only with `$send_now`.
	 *
	 * @param int          $gift_id  Gift subscription ID.
	 * @param bool         $send_now Send a gift scheduled for later now.
	 * @param ActorContext $actor    Who is acting.
	 * @return array<string,mixed>
	 * @throws OperationException When the gift is missing, unpaid, closed, not yet due, or the mail fails.
	 */
	public function resend_gift_email( int $gift_id, bool $send_now, ActorContext $actor ): array {
		$gift   = $this->gifts->find( $gift_id );
		$status = (string) ( $gift['status'] ?? '' );
		if ( null === $gift ) {
			throw new OperationException( 'ppaccess_gift_not_found', __( 'No gift subscription has this gift_id.', 'paywallproject' ), 404 );
		}
		if ( in_array( $status, array( Gifts::STATUS_PENDING_PAYMENT, Gifts::STATUS_REDEEMED, Gifts::STATUS_CANCELED ), true ) ) {
			throw new OperationException( 'ppaccess_gift_not_sendable', sprintf( /* translators: %s: gift status. */ __( 'This gift is %s, so its email cannot be sent.', 'paywallproject' ), $status ), 409 );
		}
		$deliver_at = empty( $gift['delivery_at'] ) ? 0 : (int) strtotime( (string) $gift['delivery_at'] );
		if ( Gifts::STATUS_SCHEDULED === $status && $deliver_at > time() && ! $send_now ) {
			throw new OperationException( 'ppaccess_gift_not_due', sprintf( /* translators: %s: delivery date and time in UTC. */ __( 'This gift is scheduled to be emailed on %s UTC, and the buyer chose that date. To send it now anyway, call again with send_now set to true.', 'paywallproject' ), gmdate( 'Y-m-d H:i', $deliver_at ) ), 409 );
		}

		return $this->audited(
			$actor,
			'gift',
			$gift_id,
			array( 'send_now' => $send_now ),
			function () use ( $gift_id, $gift ): array {
				if ( ! $this->gifts->resend( $gift_id ) ) {
					throw new OperationException( 'ppaccess_email_failed', sprintf( /* translators: %s: mail error. */ __( 'The gift email was not sent. %s', 'paywallproject' ), $this->gifts->last_error() ), 502 );
				}
				return array(
					'gift_id' => $gift_id,
					'status'  => (string) ( $this->gifts->find( $gift_id )['status'] ?? '' ),
					'sent_to' => (string) $gift['recipient_email'],
				);
			}
		);
	}

	/**
	 * Send the welcome email to an active subscriber again.
	 *
	 * @param int          $user_id Subscriber.
	 * @param ActorContext $actor   Who is acting.
	 * @return array<string,mixed>
	 * @throws OperationException When the subscriber is not active or the mail fails.
	 */
	public function resend_welcome_email( int $user_id, ActorContext $actor ): array {
		$subscriber = Subscriber::for_user( $user_id );
		if ( ! $subscriber || ! $subscriber->is_active() ) {
			throw new OperationException( 'ppaccess_not_active', __( 'Only an active subscriber can be sent the welcome email.', 'paywallproject' ), 409 );
		}

		return $this->audited(
			$actor,
			'subscriber',
			$user_id,
			array(),
			function () use ( $user_id ): array {
				if ( ! $this->welcome->resend( $user_id ) ) {
					throw new OperationException( 'ppaccess_email_failed', sprintf( /* translators: %s: mail error. */ __( 'The welcome email was not sent. %s', 'paywallproject' ), $this->emails->last_error() ), 502 );
				}
				return array(
					'user_id' => $user_id,
					'sent_to' => (string) get_user_by( 'id', $user_id )->user_email,
				);
			}
		);
	}

	/**
	 * Send a pending group member their invitation again.
	 *
	 * @param int          $user_id Pending member.
	 * @param ActorContext $actor   Who is acting.
	 * @return array<string,mixed>
	 * @throws OperationException When the user has no pending invitation or the mail fails.
	 */
	public function resend_group_invite( int $user_id, ActorContext $actor ): array {
		$group = GroupAccount::find( (int) get_user_meta( $user_id, GroupAccount::USER_META_GROUP_ID, true ) );
		if ( ! $group || GroupAccount::MEMBER_STATUS_PENDING !== get_user_meta( $user_id, GroupAccount::USER_META_STATUS, true ) ) {
			throw new OperationException( 'ppaccess_no_pending_invite', __( 'This user has no pending group invitation.', 'paywallproject' ), 409 );
		}

		return $this->audited(
			$actor,
			'subscriber',
			$user_id,
			array( 'group_id' => $group->id ),
			function () use ( $user_id, $group ): array {
				if ( ! $this->groups->resend_invitation( $group, $user_id ) ) {
					throw new OperationException( 'ppaccess_email_failed', sprintf( /* translators: %s: mail error. */ __( 'The group invitation was not sent. %s', 'paywallproject' ), $this->emails->last_error() ), 502 );
				}
				return array(
					'user_id'    => $user_id,
					'group_id'   => $group->id,
					'group_name' => $group->name,
					'sent_to'    => (string) get_user_by( 'id', $user_id )->user_email,
				);
			}
		);
	}

	/**
	 * Open an audit row, run the action, and close the row.
	 *
	 * @param ActorContext        $actor       Who is acting.
	 * @param string              $target_type Target kind.
	 * @param int                 $target_id   Target ID.
	 * @param array<string,mixed> $input       Recorded input.
	 * @param Closure             $act         `fn( string $key, string[] &$touched ): array`, the result. It adds each Stripe object it creates or changes to `$touched`.
	 * @return array<string,mixed>
	 * @throws Throwable Whatever the action threw, after the row is closed as failed.
	 */
	private function audited( ActorContext $actor, string $target_type, int $target_id, array $input, Closure $act ): array {
		$key     = $this->audit->begin( $actor, $target_type, (string) $target_id, $input, $this->stripe->mode() );
		$touched = array();
		try {
			$result = $act( $key, $touched );
		} catch ( Throwable $e ) {
			$this->audit->fail( $key, $e->getMessage(), $touched );
			throw $e;
		}
		$this->audit->succeed( $key, $touched );
		return $result;
	}

	/**
	 * @param string $code Coupon code.
	 * @return void
	 * @throws OperationException When the coupon has reached its redemption limit.
	 */
	private function refuse_if_exhausted( string $code ): void {
		$coupon = $this->coupons->find_by_code( $code );
		if ( $coupon && ! empty( $coupon['max_redemptions'] ) && (int) $coupon['redemptions'] >= (int) $coupon['max_redemptions'] ) {
			throw new OperationException( 'ppaccess_coupon_exhausted', sprintf( /* translators: %s: coupon code. */ __( 'Coupon %s has reached its redemption limit.', 'paywallproject' ), $code ), 409 );
		}
	}

	/**
	 * The subscriber, when this plugin owns their billing.
	 *
	 * @param int $user_id User ID.
	 * @return Subscriber
	 * @throws OperationException When missing or managed by WooCommerce.
	 */
	private function managed( int $user_id ): Subscriber {
		$subscriber = Subscriber::for_user( $user_id );
		if ( ! $subscriber ) {
			throw new OperationException( 'subscriber_not_found', __( 'No subscriber has this user_id.', 'paywallproject' ), 404 );
		}
		if ( $this->subscriptions->is_external_subscription( $subscriber ) ) {
			throw new OperationException( 'ppaccess_external_subscription', __( 'This subscription is managed in WooCommerce. Change it there.', 'paywallproject' ), 409 );
		}
		return $subscriber;
	}

	/**
	 * @param Subscriber $subscriber Subscriber.
	 * @return string
	 * @throws OperationException When there is none.
	 */
	private function subscription_id( Subscriber $subscriber ): string {
		$id = $subscriber->subscription_id();
		if ( '' === $id ) {
			throw new OperationException( 'ppaccess_no_stripe_subscription', __( 'This subscriber has no Stripe subscription.', 'paywallproject' ), 409 );
		}
		return $id;
	}

	/**
	 * @param Subscriber $subscriber Subscriber.
	 * @return string
	 * @throws OperationException When there is none.
	 */
	private function customer_id( Subscriber $subscriber ): string {
		$id = $subscriber->customer_id();
		if ( '' === $id ) {
			throw new OperationException( 'ppaccess_no_stripe_customer', __( 'This subscriber has no Stripe customer.', 'paywallproject' ), 409 );
		}
		return $id;
	}

	/**
	 * The customer's one open invoice.
	 *
	 * @param string $customer Stripe customer ID.
	 * @return array<string,mixed>
	 * @throws OperationException When there are none or several.
	 */
	private function only_open_invoice( string $customer ): array {
		$list = $this->stripe->request_idempotent(
			'GET',
			'invoices',
			array(
				'customer' => $customer,
				'status'   => 'open',
				'limit'    => 10,
			)
		);
		if ( ! empty( $list['error'] ) || ! isset( $list['data'] ) || ! is_array( $list['data'] ) ) {
			throw new OperationException( 'stripe_read_failed', __( 'Could not read this customer’s invoices from Stripe. Check the Stripe connection.', 'paywallproject' ), 502 );
		}
		if ( array() === $list['data'] ) {
			throw new OperationException( 'ppaccess_no_open_invoice', __( 'This subscriber has no open invoice.', 'paywallproject' ), 404 );
		}
		if ( count( $list['data'] ) > 1 ) {
			$ids = implode( ', ', array_map( static fn( array $invoice ): string => (string) $invoice['id'], $list['data'] ) );
			throw new OperationException( 'ppaccess_several_open_invoices', sprintf( /* translators: %s: invoice IDs. */ __( 'This subscriber has several open invoices. Pass invoice_id to choose one: %s', 'paywallproject' ), $ids ), 409 );
		}
		return $list['data'][0];
	}

	/**
	 * One invoice, if it belongs to the customer.
	 *
	 * @param string $customer   Stripe customer ID.
	 * @param string $invoice_id Stripe invoice ID.
	 * @return array<string,mixed>
	 * @throws OperationException When it does not exist or belongs to someone else.
	 */
	private function customer_invoice( string $customer, string $invoice_id ): array {
		$invoice = $this->stripe->request_idempotent( 'GET', 'invoices/' . rawurlencode( $invoice_id ), array() );
		if ( ! empty( $invoice['error'] ) || empty( $invoice['id'] ) || (string) ( $invoice['customer'] ?? '' ) !== $customer ) {
			throw new OperationException( 'ppaccess_invoice_not_found', sprintf( /* translators: %s: invoice ID. */ __( 'No invoice %s belongs to this subscriber.', 'paywallproject' ), $invoice_id ), 404 );
		}
		return $invoice;
	}

	/**
	 * @param array  $response Stripe response.
	 * @param string $fallback Message when Stripe gives none.
	 * @return void
	 * @throws OperationException When Stripe answered with an error or nothing.
	 */
	private function assert_stripe( array $response, string $fallback ): void {
		if ( array() === $response || isset( $response['error'] ) ) {
			$message = is_array( $response['error'] ?? null ) ? (string) ( $response['error']['message'] ?? '' ) : '';
			throw new OperationException( 'ppaccess_stripe_error', '' !== $message ? $message : $fallback, 502 );
		}
	}
}
