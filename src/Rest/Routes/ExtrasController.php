<?php
/**
 * Reader endpoints for extras.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Rest\Routes;

use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Extras\ExtraService;
use PaywallProjectAccess\Subscriptions\AddOns;
use PaywallProjectAccess\Subscriptions\CardUpdater;
use PaywallProjectAccess\Rest\RestController;
use PaywallProjectAccess\Support\OperationException;
use Throwable;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Buy, cancel and resume extras from My Account.
 *
 * @package PaywallProjectAccess
 */
final class ExtrasController extends RestController {

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/public/extras/purchase',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'purchase' ),
				'permission_callback' => array( $this, 'check_logged_in_with_nonce' ),
			)
		);
		register_rest_route(
			$this->namespace,
			'/public/extras/setup-intent',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'setup_intent' ),
				'permission_callback' => array( $this, 'check_logged_in_with_nonce' ),
			)
		);
		register_rest_route(
			$this->namespace,
			'/public/extras/update-card',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'update_card' ),
				'permission_callback' => array( $this, 'check_logged_in_with_nonce' ),
			)
		);
		foreach ( array( 'cancel', 'resume' ) as $action ) {
			register_rest_route(
				$this->namespace,
				'/public/extras/' . $action,
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, $action ),
					'permission_callback' => array( $this, 'check_logged_in_with_nonce' ),
					'args'                => array(
						'order_id' => array(
							'required' => true,
							'type'     => 'integer',
						),
					),
				)
			);
		}
	}

	/**
	 * Buy extras on the card the reader's plan uses.
	 *
	 * @param WP_REST_Request $request Request: extras [{id, size}], ship_to {}, expected_cents, and payment_method when the reader entered a card.
	 * @return WP_REST_Response|WP_Error
	 */
	public function purchase( WP_REST_Request $request ) {
		$user_id = get_current_user_id();
		$card    = sanitize_text_field( (string) ( $request->get_param( 'payment_method' ) ?? '' ) );
		$is_anet = null !== \PaywallProjectAccess\Gateways\AuthorizeNet\AuthorizeNetGateway::parse_opaque_token( $card );
		$is_pm   = 1 === preg_match( '/^pm_[A-Za-z0-9]+$/', $card );
		if ( '' !== $card && ! $is_pm && ! $is_anet ) {
			return new WP_Error( 'ppaccess_card_refused', __( 'That payment method could not be used. Please try another.', 'paywallproject' ), array( 'status' => 400 ) );
		}
		try {
			$result = $this->service()->purchase(
				$user_id,
				self::picks( $request->get_param( 'extras' ) ),
				(array) ( $request->get_param( 'ship_to' ) ?? array() ),
				// The card on the reader's plan, or one they just entered here
				// because they had none on file.
				$card,
				'' !== $card,
				// What the page showed for today, so a sale that started or
				// ended since is caught before anything is charged.
				null === $request->get_param( 'expected_cents' ) ? null : (int) $request->get_param( 'expected_cents' )
			);
		} catch ( OperationException $e ) {
			return $e->to_wp_error();
		} catch ( Throwable $e ) {
			return new WP_Error( 'ppaccess_extra_failed', __( 'Could not add the add-ons. Please try again.', 'paywallproject' ), array( 'status' => 500 ) );
		}
		return new WP_REST_Response( $result );
	}

	/**
	 * Stop a recurring extra at the end of its period.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function cancel( WP_REST_Request $request ) {
		try {
			$order = $this->service()->cancel( get_current_user_id(), (int) $request->get_param( 'order_id' ) );
		} catch ( OperationException $e ) {
			return $e->to_wp_error();
		}
		return new WP_REST_Response(
			array(
				'order_id' => $order->id,
				'status'   => $order->status,
				'message'  => $order->expires_at > 0
					/* translators: %s: date the extra ends. */
					? sprintf( __( 'Your add-on ends on %s.', 'paywallproject' ), wp_date( (string) get_option( 'date_format' ), $order->expires_at ) )
					: __( 'Your add-on will not renew.', 'paywallproject' ),
			)
		);
	}

	/**
	 * Start a cancelled recurring extra again.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function resume( WP_REST_Request $request ) {
		try {
			$order = $this->service()->resume( get_current_user_id(), (int) $request->get_param( 'order_id' ) );
		} catch ( OperationException $e ) {
			return $e->to_wp_error();
		}
		return new WP_REST_Response(
			array(
				'order_id' => $order->id,
				'status'   => $order->status,
				'message'  => __( 'Your add-on will renew again.', 'paywallproject' ),
			)
		);
	}

	/**
	 * The picks in a request: products as {id, size}, other levels as
	 * {level}.
	 *
	 * @param mixed $raw Raw param.
	 * @return array<int,array{id?:int,size?:string,level?:int}>
	 */
	public static function picks( mixed $raw ): array {
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $pick ) {
			if ( is_numeric( $pick ) ) {
				$pick = array( 'id' => (int) $pick );
			}
			if ( is_array( $pick ) && (int) ( $pick['level'] ?? 0 ) > 0 ) {
				$out[] = array( 'level' => (int) $pick['level'] );
				continue;
			}
			if ( ! is_array( $pick ) || (int) ( $pick['id'] ?? 0 ) <= 0 ) {
				continue;
			}
			$out[] = array(
				'id'   => (int) $pick['id'],
				'size' => sanitize_text_field( (string) ( $pick['size'] ?? '' ) ),
			);
		}
		return $out;
	}

	/**
	 * A SetupIntent on the reader's customer, so the Payment Element can save
	 * a new card or bank account (with the authorization a bank debit needs)
	 * before it is used.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function setup_intent( WP_REST_Request $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- REST callback signature.
		$user_id = get_current_user_id();
		// A reader with a live plan but no Stripe customer yet (added by
		// hand, an import, a free level) gets one, so they can enter a card
		// for add-ons. Anyone else needs the customer they already have.
		$plan = Subscriber::for_user( $user_id );
		if ( '' === (string) get_user_meta( $user_id, Subscriber::META_CUSTOMER_ID, true ) && ( ! $plan || ! $plan->is_active() ) ) {
			return new WP_Error( 'ppaccess_no_customer', __( 'We could not find your payment details. Please contact us.', 'paywallproject' ), array( 'status' => 409 ) );
		}
		try {
			$customer_id = $this->service()->ensure_customer( $user_id );
		} catch ( OperationException $e ) {
			return $e->to_wp_error();
		}
		$intent = $this->container->get( \PaywallProjectAccess\Gateways\Stripe\StripeGateway::class )->request(
			'POST',
			'setup_intents',
			array(
				'customer'                           => $customer_id,
				'usage'                              => 'off_session',
				'automatic_payment_methods[enabled]' => 'true',
				'metadata[user_id]'                  => (string) $user_id,
			)
		);
		if ( empty( $intent['client_secret'] ) ) {
			return new WP_Error( 'ppaccess_setup_failed', __( 'Could not open the payment form. Please try again.', 'paywallproject' ), array( 'status' => 502 ) );
		}
		return new WP_REST_Response( array( 'client_secret' => (string) $intent['client_secret'] ) );
	}

	/**
	 * Save the reader's one payment method: their plan and every add-on move
	 * to it, and anything that failed is paid with it at once.
	 *
	 * @param WP_REST_Request $request Request: payment_method.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_card( WP_REST_Request $request ) {
		$user_id     = get_current_user_id();
		$card        = sanitize_text_field( (string) ( $request->get_param( 'payment_method' ) ?? '' ) );
		$customer_id = (string) get_user_meta( $user_id, Subscriber::META_CUSTOMER_ID, true );
		$live        = array( Subscriber::STATUS_ACTIVE, Subscriber::STATUS_TRIALING, Subscriber::STATUS_PENDING_CANCEL, Subscriber::STATUS_PAST_DUE );
		$subs        = array();
		$plan        = Subscriber::for_user( $user_id );
		if ( $plan && '' !== $plan->subscription_id() && in_array( $plan->status(), $live, true ) ) {
			$subs[]      = $plan->subscription_id();
			$customer_id = '' !== $plan->customer_id() ? $plan->customer_id() : $customer_id;
		}
		foreach ( AddOns::for_user( $user_id ) as $addon ) {
			if ( $addon->is_recurring() && in_array( $addon->status, $live, true ) ) {
				$subs[]      = $addon->subscription_id;
				$customer_id = '' !== $customer_id ? $customer_id : $addon->customer_id;
			}
		}
		foreach ( $this->service()->live_recurring( $user_id ) as $order ) {
			$subs[] = $order->subscription_id;
		}
		if ( '' === $customer_id ) {
			return new WP_Error( 'ppaccess_no_customer', __( 'We could not find your payment details. Please contact us.', 'paywallproject' ), array( 'status' => 409 ) );
		}
		$subs          = array_values( array_unique( array_filter( $subs ) ) );
		$opaque        = \PaywallProjectAccess\Gateways\AuthorizeNet\AuthorizeNetGateway::parse_opaque_token( $card );
		$plan_is_anet  = $plan && \PaywallProjectAccess\Gateways\AuthorizeNet\AuthorizeNetGateway::ID === $plan->gateway();
		$is_stripe_cus = str_starts_with( $customer_id, 'cus_' );
		if ( ! $plan_is_anet && $is_stripe_cus && null !== $opaque ) {
			return new WP_Error( 'ppaccess_gateway_mismatch', __( 'Your subscription is managed through Stripe. Please reload the page to update your card.', 'paywallproject' ), array( 'status' => 409 ) );
		}
		if ( $plan_is_anet ) {
			if ( null === $opaque ) {
				return new WP_Error( 'ppaccess_card_missing', __( 'Enter your new card details.', 'paywallproject' ), array( 'status' => 400 ) );
			}
			try {
				/** @var \PaywallProjectAccess\Gateways\AuthorizeNet\AuthorizeNetGateway $anet */
				$anet = $this->container->get( \PaywallProjectAccess\Gateways\AuthorizeNet\AuthorizeNetGateway::class );
				$user = get_userdata( $user_id );
				$mail = $user ? (string) $user->user_email : '';
				if ( '' !== $customer_id && ctype_digit( $customer_id ) ) {
					$created = $anet->create_customer_payment_profile( $customer_id, $opaque['data_descriptor'], $opaque['data_value'], array(), true );
				} else {
					$created = $anet->create_customer_profile( $mail, 'user_' . $user_id, $opaque['data_descriptor'], $opaque['data_value'] );
				}
				\PaywallProjectAccess\Gateways\AuthorizeNet\AuthorizeNetGateway::assert_ok( $created, __( 'That payment method could not be used. Please try another.', 'paywallproject' ), 402 );
				$customer_id        = (string) ( $created['customer_profile_id'] ?? $customer_id );
				$payment_profile_id = (string) ( $created['payment_profile_id'] ?? '' );
				update_user_meta( $user_id, Subscriber::META_CUSTOMER_ID, $customer_id );
				update_user_meta( $user_id, \PaywallProjectAccess\Gateways\AuthorizeNet\AuthorizeNetGateway::META_PAYMENT_PROFILE_ID, $payment_profile_id );
				foreach ( $subs as $sub ) {
					$updated = $anet->update_subscription(
						(string) $sub,
						array(
							'customer_profile_id' => $customer_id,
							'payment_profile_id'  => $payment_profile_id,
						)
					);
					\PaywallProjectAccess\Gateways\AuthorizeNet\AuthorizeNetGateway::assert_ok( $updated, __( 'Card saved, but could not update your recurring subscription.', 'paywallproject' ), 502 );
				}
				$was_past_due = Subscriber::STATUS_PAST_DUE === $plan->status();
				$label        = $anet->saved_card_label( $customer_id, $payment_profile_id );
				return new WP_REST_Response(
					array(
						'paid'          => ! $was_past_due,
						'client_secret' => '',
						'owed'          => 0,
						'notice'        => array(
							'title' => __( 'Payment method updated.', 'paywallproject' ),
							'body'  => '' !== $label
								/* translators: %s: saved card label such as "Visa •••• 1111". */
								? sprintf( __( 'Future renewals will be billed to %s.', 'paywallproject' ), $label )
								: __( 'Future renewals will be billed to your new card.', 'paywallproject' ),
						),
					)
				);
			} catch ( OperationException $e ) {
				return $e->to_wp_error();
			} catch ( Throwable $e ) {
				return new WP_Error( 'ppaccess_card_failed', __( 'That payment method could not be used. Please try another.', 'paywallproject' ), array( 'status' => 500 ) );
			}
		}
		try {
			$result = $this->container->get( CardUpdater::class )->replace( $user_id, $customer_id, (string) ( $subs[0] ?? '' ), $card, array_slice( $subs, 1 ) );
		} catch ( OperationException $e ) {
			return $e->to_wp_error();
		} catch ( Throwable $e ) {
			return new WP_Error( 'ppaccess_card_failed', __( 'That payment method could not be used. Please try another.', 'paywallproject' ), array( 'status' => 500 ) );
		}
		// Bring the rows up to date now rather than waiting for the webhooks,
		// so the page the reader reloads into already shows them back in.
		foreach ( $subs as $sub ) {
			$this->container->get( AddOns::class )->handle_event( 'customer.subscription.updated', array( 'id' => $sub ) );
			$this->service()->handle_event( 'customer.subscription.updated', array( 'id' => $sub ) );
		}
		$was_due = $plan && Subscriber::STATUS_PAST_DUE === $plan->status();
		if ( $was_due ) {
			$this->refresh_plan( $plan );
		}
		$result['notice'] = $this->card_notice( $user_id, $card, $result, $was_due );
		return new WP_REST_Response( $result );
	}

	/**
	 * A past-due plan whose renewal the new card just paid: active again
	 * with its new period, now rather than when Stripe's webhook arrives.
	 *
	 * @param Subscriber $plan Reader's plan.
	 * @return void
	 */
	private function refresh_plan( Subscriber $plan ): void {
		try {
			$stripe = $this->container->get( \PaywallProjectAccess\Gateways\Stripe\StripeGateway::class );
			$sub    = $stripe->retrieve_subscription( $plan->subscription_id() );
		} catch ( Throwable $e ) {
			return;
		}
		if ( ! in_array( (string) ( $sub['status'] ?? '' ), array( 'active', 'trialing' ), true ) ) {
			return;
		}
		$end = \PaywallProjectAccess\Gateways\Stripe\SubscriptionPeriod::end( $sub );
		if ( $end > 0 ) {
			update_user_meta( $plan->id(), Subscriber::META_EXPIRES, $end );
		}
		$plan->set_status( empty( $sub['cancel_at_period_end'] ) ? Subscriber::STATUS_ACTIVE : Subscriber::STATUS_PENDING_CANCEL, 'card_update' );
	}

	/**
	 * What the reader is told once the page reloads: what was charged, on
	 * which card, and that they are back in; or just that the card is saved.
	 *
	 * @param int                 $user_id Reader.
	 * @param string              $card    New payment method.
	 * @param array<string,mixed> $result  From CardUpdater::replace().
	 * @param bool                $was_due Whether their plan was past due.
	 * @return array{title:string,body:string}
	 */
	private function card_notice( int $user_id, string $card, array $result, bool $was_due ): array {
		$label = '';
		try {
			$pm    = $this->container->get( \PaywallProjectAccess\Gateways\Stripe\StripeGateway::class )->request( 'GET', 'payment_methods/' . rawurlencode( $card ), array() );
			$label = \PaywallProjectAccess\Subscriptions\PaymentMethodLabels::label( $pm );
		} catch ( Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- The notice reads fine without the card's name.
		}
		$label = '' !== $label ? $label : __( 'your new card', 'paywallproject' );
		if ( ! empty( $result['processing'] ) ) {
			return array(
				'title' => __( 'Bank account saved.', 'paywallproject' ),
				'body'  => __( 'Your payment is on its way and usually clears in 3–5 business days. You keep access in the meantime.', 'paywallproject' ),
			);
		}
		$owed = (int) ( $result['owed'] ?? 0 );
		if ( $owed > 0 ) {
			$amount = $this->container->get( \PaywallProjectAccess\Support\CurrencyFormatter::class )->format( $owed / 100, strtoupper( (string) ( $result['currency'] ?? '' ) ) );
			return array(
				'title' => __( 'You’re all set.', 'paywallproject' ),
				'body'  => $was_due
					/* translators: 1: amount charged, 2: payment method such as "Visa •••• 4242". */
					? sprintf( __( 'We charged %1$s to %2$s and your access is back.', 'paywallproject' ), $amount, $label )
					/* translators: 1: amount charged, 2: payment method such as "Visa •••• 4242". */
					: sprintf( __( 'We charged %1$s to %2$s.', 'paywallproject' ), $amount, $label ),
			);
		}
		$plan = Subscriber::for_user( $user_id );
		$next = $plan && in_array( $plan->status(), array( Subscriber::STATUS_ACTIVE, Subscriber::STATUS_TRIALING ), true ) && $plan->expires_at() > time() ? $plan->expires_at() : 0;
		return array(
			'title' => __( 'Card updated.', 'paywallproject' ),
			'body'  => $next > 0
				/* translators: 1: date of the next payment, 2: payment method such as "Visa •••• 4242". */
				? sprintf( __( 'Your next payment on %1$s will use %2$s.', 'paywallproject' ), wp_date( (string) get_option( 'date_format' ), $next ), $label )
				/* translators: %s: payment method such as "Visa •••• 4242". */
				: sprintf( __( 'Your payments will use %s from now on.', 'paywallproject' ), $label ),
		);
	}


	/**
	 * The extras service.
	 *
	 * @return ExtraService
	 */
	private function service(): ExtraService {
		return $this->container->get( ExtraService::class );
	}
}
