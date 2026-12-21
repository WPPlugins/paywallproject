<?php
/**
 * Inline Stripe Payment Element subscribe flow.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Rest\Routes;

use PaywallProjectAccess\Rest\RestController;
use PaywallProjectAccess\Subscriptions\CheckoutAttempts;
use PaywallProjectAccess\Subscriptions\FinalizeToken;
use PaywallProjectAccess\Subscriptions\SubscriptionCheckoutService;
use PaywallProjectAccess\Support\OperationException;
use PaywallProjectAccess\Extras\ExtraService;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Inline Stripe Payment Element subscribe flow.
 *
 * @package PaywallProjectAccess
 */
final class SubscribeIntentController extends RestController {

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/public/create-subscription-intent',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'create' ),
				// Guests may start a checkout; a signed-in buyer must send a valid
				// REST nonce so a cross-site request cannot act on their account.
				// A checkout token from the stepped checkout is consumed in create().
				'permission_callback' => array( $this, 'check_guest_or_nonce' ),
				'args'                => array(
					'level'                => array(
						'required' => true,
						'type'     => 'string',
					),
					'email'                => array(
						'required' => false,
						'type'     => 'string',
					),
					'first_name'           => array(
						'required' => false,
						'type'     => 'string',
					),
					'last_name'            => array(
						'required' => false,
						'type'     => 'string',
					),
					'phone'                => array(
						'required' => false,
						'type'     => 'string',
					),
					'company'              => array(
						'required' => false,
						'type'     => 'string',
					),
					'address_line1'        => array(
						'required' => false,
						'type'     => 'string',
					),
					'address_line2'        => array(
						'required' => false,
						'type'     => 'string',
					),
					'address_city'         => array(
						'required' => false,
						'type'     => 'string',
					),
					'address_state'        => array(
						'required' => false,
						'type'     => 'string',
					),
					'address_postal_code'  => array(
						'required' => false,
						'type'     => 'string',
					),
					'address_country'      => array(
						'required' => false,
						'type'     => 'string',
					),
					'shipping_line1'       => array(
						'required' => false,
						'type'     => 'string',
					),
					'shipping_line2'       => array(
						'required' => false,
						'type'     => 'string',
					),
					'shipping_city'        => array(
						'required' => false,
						'type'     => 'string',
					),
					'shipping_state'       => array(
						'required' => false,
						'type'     => 'string',
					),
					'shipping_postal_code' => array(
						'required' => false,
						'type'     => 'string',
					),
					'shipping_country'     => array(
						'required' => false,
						'type'     => 'string',
					),
					'card_postal_code'     => array(
						'required' => false,
						'type'     => 'string',
					),
					'payment_method'       => array(
						'required' => true,
						'type'     => 'string',
					),
					'coupon'               => array(
						'required' => false,
						'type'     => 'string',
					),
					'password'             => array(
						'required' => false,
						'type'     => 'string',
					),
					'source_post_id'       => array(
						'required'          => false,
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/public/finalize-subscription',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'finalize' ),
				// Guests reach this before they have a session, so the proof of
				// ownership is the single-use finalize token handed to the browser
				// that created the subscription.
				'permission_callback' => array( $this, 'can_finalize' ),
				'args'                => array(
					// One of these: a subscription, or a one-time level payment.
					'subscription_id'   => array(
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'payment_intent_id' => array(
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'finalize_token'    => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);
	}

	/**
	 * Allow finalizing only with the token issued for this subscription.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error True when the token matches the subscription.
	 */
	public function can_finalize( WP_REST_Request $request ) {
		$user_id = FinalizeToken::user_for(
			(string) $request->get_param( 'finalize_token' ),
			self::finalize_subject( $request )
		);
		if ( $user_id > 0 ) {
			return true;
		}
		return new WP_Error(
			'ppaccess_finalize_forbidden',
			__( 'This checkout session has expired. Please sign in to see your subscription.', 'paywallproject' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * What the finalize request claims to finish: a subscription, or a
	 * one-time level payment.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return string Finalize token subject, or empty.
	 */
	private static function finalize_subject( WP_REST_Request $request ): string {
		$subscription_id = (string) $request->get_param( 'subscription_id' );
		if ( '' !== $subscription_id ) {
			return $subscription_id;
		}
		$payment_intent_id = (string) $request->get_param( 'payment_intent_id' );
		return '' !== $payment_intent_id ? SubscriptionCheckoutService::one_time_subject( $payment_intent_id ) : '';
	}

	/**
	 * Finalize subscription.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response Response.
	 */
	public function finalize( WP_REST_Request $request ) {
		/** @var SubscriptionCheckoutService $checkout */
		$checkout = $this->container->get( SubscriptionCheckoutService::class );

		if ( '' === (string) $request->get_param( 'subscription_id' ) && '' !== (string) $request->get_param( 'payment_intent_id' ) ) {
			// Read the buyer before the token is spent, for the extras below.
			$buyer = FinalizeToken::user_for( (string) $request->get_param( 'finalize_token' ), self::finalize_subject( $request ) );
			try {
				$result = $checkout->finalize_one_time_payment( (string) $request->get_param( 'payment_intent_id' ), (string) $request->get_param( 'finalize_token' ) );
			} catch ( OperationException $e ) {
				return $this->operation_error( $e );
			}
			return new WP_REST_Response( $this->with_extras( $result, $buyer, $request ) );
		}

		try {
			$subscription_id = (string) $request->get_param( 'subscription_id' );
			$result          = $checkout->finalize_inline_payment( $subscription_id, (string) $request->get_param( 'finalize_token' ) );
		} catch ( OperationException $e ) {
			return $this->operation_error( $e );
		}
		if ( 'succeeded' === ( $result['status'] ?? '' ) && '' !== $subscription_id ) {
			$owners = get_users(
				array(
					'meta_key'   => \PaywallProjectAccess\Domain\Subscriber::META_SUBSCRIPTION, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- One lookup after a checkout.
					'meta_value' => $subscription_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- As above.
					'number'     => 1,
					'fields'     => 'ID',
				)
			);
			$result = $this->with_extras( $result, (int) ( $owners[0] ?? 0 ), $request );
		}
		return new WP_REST_Response( $result );
	}

	/**
	 * Charge the extras ticked on the checkout form, once the plan is paid.
	 * A failure here never undoes the plan; the reader is told and can add
	 * the extras later from My Account.
	 *
	 * @param array<string,mixed> $result  Checkout response.
	 * @param int                 $user_id Buyer.
	 * @param WP_REST_Request     $request Request with `extras` and `extras_ship_to`.
	 * @return array<string,mixed>
	 */
	private function with_extras( array $result, int $user_id, WP_REST_Request $request ): array {
		$picks = ExtrasController::picks( $request->get_param( 'extras' ) );
		if ( array() === $picks || $user_id <= 0 ) {
			return $result;
		}
		// A level that offers its add-ons in My Account only takes none at
		// checkout. Check the level being bought: the reader's saved level can
		// still be their old one, or none, when this runs.
		$levels = $this->container->get( \PaywallProjectAccess\Subscriptions\LevelRepository::class );
		$slug   = sanitize_key( (string) ( $request->get_param( 'level' ) ?? '' ) );
		$plan   = '' !== $slug ? $levels->find_by_slug( $slug ) : null;
		$plan ??= $levels->find( (int) get_user_meta( $user_id, \PaywallProjectAccess\Domain\Subscriber::META_LEVEL_ID, true ) );
		if ( null !== $plan && $plan->addons_account_only ) {
			return $result;
		}
		try {
			$raw_pm = sanitize_text_field( (string) ( $request->get_param( 'payment_method' ) ?? '' ) );
			// Accept.js nonces are single-use and were already consumed by the plan checkout;
			// pass empty payment_method so ExtraService charges the reader's saved CIM profile.
			if ( null !== \PaywallProjectAccess\Gateways\AuthorizeNet\AuthorizeNetGateway::parse_opaque_token( $raw_pm ) ) {
				$raw_pm = '';
			}
			$result['extras'] = $this->container->get( ExtraService::class )->purchase(
				$user_id,
				$picks,
				(array) ( $request->get_param( 'extras_ship_to' ) ?? array() ),
				$raw_pm
			);
		} catch ( \Throwable $e ) {
			$result['extras'] = array(
				'status'  => 'failed',
				'message' => $e instanceof OperationException
					/* translators: %s: why the extras failed. */
					? sprintf( __( 'Your subscription is active, but the add-ons were not added: %s You can add them from your account.', 'paywallproject' ), $e->getMessage() )
					: __( 'Your subscription is active, but the add-ons were not added. You can add them from your account.', 'paywallproject' ),
			);
		}
		return $result;
	}

	/**
	 * Create subscription intent.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response Response.
	 */
	public function create( WP_REST_Request $request ) {
		// Before the checkout token below is spent, so a refused attempt
		// leaves the reader able to try again later.
		$throttled = CheckoutAttempts::take();
		if ( null !== $throttled ) {
			return $throttled;
		}

		// Authenticate via checkout_token if present (issued by /public/checkout-account
		// for existing accounts going through the stepped checkout). Guests have no token
		// and remain unauthenticated — that is fine, the checkout service handles both.
		$token         = $request->get_header( 'X-PPAccess-Checkout-Token' );
		$token_user_id = 0;
		if ( $token ) {
			$token_user_id = self::consume_checkout_token( $token );
			if ( $token_user_id > 0 ) {
				wp_set_current_user( $token_user_id );
			}
		}

		/** @var SubscriptionCheckoutService $checkout */
		$checkout = $this->container->get( SubscriptionCheckoutService::class );

		try {
			$result = $checkout->create_inline_intent(
				array(
					'level'                => $request->get_param( 'level' ),
					'email'                => $request->get_param( 'email' ),
					'first_name'           => $request->get_param( 'first_name' ),
					'last_name'            => $request->get_param( 'last_name' ),
					'phone'                => $request->get_param( 'phone' ),
					'company'              => $request->get_param( 'company' ),
					'address_line1'        => $request->get_param( 'address_line1' ),
					'address_line2'        => $request->get_param( 'address_line2' ),
					'address_city'         => $request->get_param( 'address_city' ),
					'address_state'        => $request->get_param( 'address_state' ),
					'address_postal_code'  => $request->get_param( 'address_postal_code' ),
					'address_country'      => $request->get_param( 'address_country' ),
					'shipping_line1'       => $request->get_param( 'shipping_line1' ),
					'shipping_line2'       => $request->get_param( 'shipping_line2' ),
					'shipping_city'        => $request->get_param( 'shipping_city' ),
					'shipping_state'       => $request->get_param( 'shipping_state' ),
					'shipping_postal_code' => $request->get_param( 'shipping_postal_code' ),
					'shipping_country'     => $request->get_param( 'shipping_country' ),
					'card_postal_code'     => $request->get_param( 'card_postal_code' ),
					'payment_method'       => $request->get_param( 'payment_method' ),
					'coupon'               => $request->get_param( 'coupon' ),
					'return_url'           => $request->get_param( 'redirect_to' ),
					'custom_amount'        => $request->get_param( 'custom_amount' ),
					'password'             => $request->get_param( 'password' ),
					'source_post_id'       => $this->source_post_id_from_request( $request ),
				)
			);
		} catch ( OperationException $e ) {
			$result = $e;
		}

		// A card can still be declined after this request created the buyer's
		// account (or spent their checkout token). They are not signed in yet,
		// so hand back a fresh token to retry as that account.
		$created_user  = $checkout->created_user_id();
		$retry_user_id = $created_user > 0 ? $created_user : $token_user_id;
		$retry         = array();
		if ( $retry_user_id > 0 && ! ( is_array( $result ) && 'succeeded' === ( $result['status'] ?? '' ) ) ) {
			$retry = array( 'retry_token' => self::create_checkout_token( $retry_user_id ) );
		}

		if ( $result instanceof OperationException ) {
			return $this->operation_error( $result, $retry );
		}
		if ( 'succeeded' === ( $result['status'] ?? '' ) ) {
			$result = $this->with_extras( $result, $created_user > 0 ? $created_user : get_current_user_id(), $request );
		}
		return new WP_REST_Response( array_merge( $result, $retry ) );
	}

	/**
	 * Get source post ID from request.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return int Post ID.
	 */
	private function source_post_id_from_request( WP_REST_Request $request ): int {
		$post_id = absint( $request->get_param( 'source_post_id' ) );
		if ( $post_id <= 0 || ! get_post( $post_id ) ) {
			return 0;
		}
		return $post_id;
	}

	/**
	 * Convert operation exception to WP_Error.
	 *
	 * @param OperationException  $e     Exception.
	 * @param array<string,mixed> $extra Extra error data.
	 * @return WP_Error Error.
	 */
	private function operation_error( OperationException $e, array $extra = array() ): WP_Error {
		return new WP_Error(
			$e->operation_code(),
			$e->getMessage(),
			array_merge( array( 'status' => $e->status() ), $e->data(), $extra )
		);
	}
}
