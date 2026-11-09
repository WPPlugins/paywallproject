<?php
/**
 * Optional WooCommerce integration bootstrap.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Integrations\WooCommerce;

use PaywallProjectAccess\Emails\EmailService;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Subscriptions\SubscriptionService;
use PaywallProjectAccess\Subscriptions\TransactionRepository;
use PaywallProjectAccess\Support\HookArgs;
use PaywallProjectAccess\Support\Logger;

/**
 * Loads all Woo classes only when the setting is enabled.
 */
final class WooCommerceIntegration {

	/** @var OrderProcessor|null Order processor. */
	private ?OrderProcessor $orders = null;

	/** @var SubscriptionLifecycle|null Subscription lifecycle bridge. */
	private ?SubscriptionLifecycle $lifecycle = null;

	/** @var MappingRepository|null Mapping repository. */
	private ?MappingRepository $mappings = null;

	/**
	 * Constructor.
	 *
	 * @param LevelRepository       $levels       Level repository.
	 * @param SubscriptionService   $subscriptions Subscription service.
	 * @param TransactionRepository $transactions Transaction repository.
	 * @param EmailService          $emails        Email service.
	 * @param Logger                $logger        Plugin logger.
	 */
	public function __construct(
		private readonly LevelRepository $levels,
		private readonly SubscriptionService $subscriptions,
		private readonly TransactionRepository $transactions,
		private readonly EmailService $emails,
		private readonly Logger $logger
	) {}

	/**
	 * Register runtime/admin hooks when WooCommerce's public APIs exist.
	 *
	 * @return void
	 */
	public function register(): void {
		$this->mappings  = new MappingRepository();
		$this->orders    = new OrderProcessor( $this->mappings, $this->levels, $this->subscriptions, $this->transactions, $this->logger );
		$this->lifecycle = new SubscriptionLifecycle( $this->mappings, $this->levels, $this->subscriptions, $this->logger );

		add_filter( 'ppaccess_email_should_send', array( $this, 'should_send_email' ), 20, 5 );
		( new AccountIntegration() )->register();

		if ( ! $this->dependency_available() ) {
			if ( is_admin() ) {
				add_action( 'admin_notices', array( $this, 'dependency_notice' ) );
			}
			return;
		}

		// Deliberately woocommerce_order_status_changed rather than the
		// per-status hooks. WooCommerce fires woocommerce_order_status_{status}
		// first and woocommerce_order_status_changed second, and the latter is
		// where WooCommerce Subscriptions advances next_payment. Reading on the
		// per-status hook returned the period that had just been paid for, so a
		// renewal stored an expiry a full billing cycle in the past. Priority 20
		// puts this after WCS's own default-priority handler.
		add_action( 'woocommerce_order_status_changed', array( $this, 'handle_status_change' ), 20, 4 );
		add_action( 'woocommerce_order_status_cancelled', array( $this, 'cancel_order' ), 10, 1 );
		add_action( 'woocommerce_order_fully_refunded', array( $this, 'refund_order' ), 10, 2 );

		if ( is_admin() ) {
			( new AdminIntegration( $this->mappings ) )->register();
		}

		// WooCommerce Subscriptions is optional; hooks are harmlessly absent when
		// it is not installed and all callbacks guard their object shape.
		add_action( 'woocommerce_subscription_renewal_payment_complete', array( $this, 'renewal_complete' ), 10, 2 );
		add_action( 'woocommerce_subscription_renewal_payment_failed', array( $this, 'renewal_failed' ), 10, 1 );
		add_action( 'woocommerce_subscription_renewal_payment_on_hold', array( $this, 'renewal_on_hold' ), 10, 1 );
		add_action( 'woocommerce_subscription_status_active', array( $this, 'status_active' ), 10, 1 );
		add_action( 'woocommerce_subscription_status_pending-cancel', array( $this, 'status_pending_cancel' ), 10, 1 );
		add_action( 'woocommerce_subscription_status_cancelled', array( $this, 'status_cancelled' ), 10, 1 );
		add_action( 'woocommerce_subscription_status_expired', array( $this, 'status_expired' ), 10, 1 );
		add_action( 'woocommerce_subscription_status_updated', array( $this, 'status_updated' ), 10, 2 );
	}

	/**
	 * Whether WooCommerce's public order APIs are available.
	 *
	 * @return bool
	 */
	public function dependency_available(): bool {
		return function_exists( 'wc_get_order' ) && function_exists( 'wc_get_product' );
	}

	/**
	 * Grant access once an order reaches a paid status.
	 *
	 * Both transitions are handled: an order that rests in "processing" (as
	 * physical-goods orders do) is covered by the first call, and one later
	 * marked "completed" runs again so a bad first read cannot become permanent.
	 *
	 * @param mixed $order_id   Order ID or object.
	 * @param mixed $old_status Previous status.
	 * @param mixed $new_status New status.
	 * @param mixed $order      Order object, when WooCommerce supplies one.
	 * @return void
	 */
	public function handle_status_change( mixed $order_id, mixed $old_status = '', mixed $new_status = '', mixed $order = null ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- woocommerce_order_status_changed signature.
		if ( ! in_array( HookArgs::string( $new_status ), array( 'processing', 'completed' ), true ) ) {
			return;
		}
		$this->process_order( is_object( $order ) ? $order : $order_id );
	}

	/**
	 * Process an order callback.
	 *
	 * @param mixed $order_id Woo order ID or object.
	 * @return void
	 */
	public function process_order( mixed $order_id ): void {
		if ( $this->orders ) {
			$this->orders->process_order( is_object( $order_id ) ? $order_id : absint( $order_id ) );
		}
	}

	/**
	 * Revoke access when a paid one-time order is cancelled.
	 *
	 * @param mixed $order_id Woo order ID or object.
	 * @return void
	 */
	public function cancel_order( mixed $order_id ): void {
		$this->orders?->revoke_order( is_object( $order_id ) ? $order_id : absint( $order_id ), 'canceled' );
	}

	/**
	 * Revoke access when an order is fully refunded.
	 *
	 * Partial refunds deliberately do not revoke access. WooCommerce passes the
	 * refund ID as the second callback argument; the order transaction remains
	 * keyed by the parent order ID.
	 *
	 * @param mixed $order_id Woo order ID or object.
	 * @param mixed $refund_id Refund ID (unused).
	 * @return void
	 */
	public function refund_order( mixed $order_id, mixed $refund_id = null ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Woo callback contract includes the refund ID.
		$this->orders?->revoke_order( is_object( $order_id ) ? $order_id : absint( $order_id ), 'refunded' );
	}

	/**
	 * Process a successful renewal.
	 *
	 * @param mixed $subscription WCS subscription.
	 * @param mixed $last_order   Renewal order.
	 * @return void
	 */
	public function renewal_complete( mixed $subscription, mixed $last_order = null ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WCS callback contract.
		$this->lifecycle?->renewal_complete( $subscription, $last_order );
	}

	/**
	 * Process a failed renewal.
	 *
	 * @param mixed $subscription WCS subscription.
	 * @return void
	 */
	public function renewal_failed( mixed $subscription ): void {
		$this->lifecycle?->renewal_failed( $subscription );
	}

	/**
	 * Process a renewal placed on hold.
	 *
	 * @param mixed $subscription WCS subscription.
	 * @return void
	 */
	public function renewal_on_hold( mixed $subscription ): void {
		$this->lifecycle?->renewal_on_hold( $subscription );
	}

	/**
	 * Process an active/reactivated subscription.
	 *
	 * @param mixed $subscription WCS subscription.
	 * @return void
	 */
	public function status_active( mixed $subscription ): void {
		$this->lifecycle?->status_active( $subscription );
	}

	/**
	 * Process a pending-cancel subscription.
	 *
	 * @param mixed $subscription WCS subscription.
	 * @return void
	 */
	public function status_pending_cancel( mixed $subscription ): void {
		$this->lifecycle?->status_pending_cancel( $subscription );
	}

	/**
	 * Process a terminal cancellation.
	 *
	 * @param mixed $subscription WCS subscription.
	 * @return void
	 */
	public function status_cancelled( mixed $subscription ): void {
		$this->lifecycle?->status_cancelled( $subscription );
	}

	/**
	 * Process a terminal expiry.
	 *
	 * @param mixed $subscription WCS subscription.
	 * @return void
	 */
	public function status_expired( mixed $subscription ): void {
		$this->lifecycle?->status_expired( $subscription );
	}

	/**
	 * Process a generic WCS status update.
	 *
	 * @param mixed $subscription WCS subscription.
	 * @param mixed $new_status   New status.
	 * @return void
	 */
	public function status_updated( mixed $subscription, mixed $new_status = '' ): void {
		$this->lifecycle?->status_updated( $subscription, $new_status );
	}

	/**
	 * Suppress only opted-out Woo new-subscriber emails.
	 *
	 * @param bool     $should_send Existing decision.
	 * @param string   $template    Template key.
	 * @param int|null $user_id     Subscriber user ID.
	 * @param int|null $level_id    Level ID.
	 * @param array    $vars        Merge variables/context.
	 * @return bool
	 */
	public function should_send_email( bool $should_send, string $template, ?int $user_id = null, ?int $level_id = null, array $vars = array() ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- $vars is part of the generic seam.
		if ( ! $should_send || 'new_subscriber' !== $template || ! $user_id || ! $this->mappings ) {
			return $should_send;
		}
		if ( 'woocommerce' !== (string) get_user_meta( $user_id, '_ppaccess_payment_gateway', true ) ) {
			return $should_send;
		}
		if ( ! $level_id ) {
			$level_id = (int) get_user_meta( $user_id, '_ppaccess_level_id', true );
		}
		if ( $level_id > 0 && $this->mappings->disables_welcome_email( $level_id ) ) {
			$this->logger->debug(
				'email.send_skipped',
				array(
					'template' => $template,
					'reason'   => 'woocommerce_mapping',
					'level_id' => $level_id,
				),
				$user_id
			);
			return false;
		}
		return $should_send;
	}

	/** Display a useful status when enabled without WooCommerce. */
	public function dependency_notice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		printf( '<div class="notice notice-warning"><p>%s</p></div>', esc_html__( 'Paywall Project WooCommerce integration is enabled, but WooCommerce is not active. Access mapping and order processing are paused until WooCommerce is activated.', 'paywallproject' ) );
	}
}
