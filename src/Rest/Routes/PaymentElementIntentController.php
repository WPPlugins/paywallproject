<?php
/**
 * Payment Element setup-intent endpoint.
 *
 * Creates a SetupIntent (recurring) or PaymentIntent (one-time) client secret
 * so the Stripe Payment Element can mount before the user submits the form.
 * No subscriber record is created here — that still happens in the existing
 * create-subscription-intent flow after the element confirms.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Rest\Routes;

use PaywallProjectAccess\Gateways\Stripe\StripeGateway;
use PaywallProjectAccess\Rest\RestController;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Returns a client_secret for mounting the Stripe Payment Element.
 *
 * @package PaywallProjectAccess\Rest\Routes
 */
final class PaymentElementIntentController extends RestController {

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/public/payment-element-intent',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'create' ),
				'permission_callback' => array( $this, 'check_public_nonce' ),
			)
		);
	}

	/**
	 * Create a SetupIntent (recurring) or PaymentIntent (one-time) and return
	 * the client_secret so the Payment Element can initialise on the page.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response Response.
	 */
	public function create( WP_REST_Request $request ): WP_REST_Response {
		/** @var StripeGateway $stripe */
		$stripe = $this->container->get( StripeGateway::class );

		if ( ! $stripe->is_configured() ) {
			return new WP_REST_Response( array( 'message' => __( 'Stripe is not configured.', 'paywallproject' ) ), 503 );
		}

		/** @var LevelRepository $repo */
		$repo     = $this->container->get( LevelRepository::class );
		$level_id = (int) $request->get_param( 'level_id' );
		$level    = $level_id > 0 ? $repo->find( $level_id ) : null;

		if ( ! $level ) {
			return new WP_REST_Response( array( 'message' => __( 'Level not found.', 'paywallproject' ) ), 404 );
		}

		// Always use a SetupIntent regardless of whether the level is recurring
		// or one-time.  A SetupIntent only saves the payment method — no charge
		// happens on the client.  The actual charge (for one-time levels) or
		// subscription creation (for recurring levels) is handled server-side by
		// create-subscription-intent, which mirrors the classic card-element flow
		// and avoids any risk of double-charging.
		// Restrict the inline Payment Element to cards. The inline subscription is
		// completed by confirming the resulting PaymentIntent with the card-only
		// stripe.confirmCardPayment; non-card methods (Cash App Pay, ACH, Link) need
		// a mandate collected against the PaymentIntent itself, which this
		// SetupIntent-first flow cannot supply — they fail at confirm
		// (payment_intent_incompatible_payment_method / mandate_data conflicts) and
		// leave the subscription stuck `incomplete`. automatic_payment_methods also
		// surfaced those methods even when a publisher only allows Card, so the form
		// offered options it could not charge. Pinning to `card` makes inline work
		// reliably regardless of what each publisher has enabled in Stripe; non-card
		// methods are collected through the redirect (hosted) checkout, where Stripe
		// handles their mandates natively.
		$result = $stripe->request(
			'POST',
			'setup_intents',
			array(
				'usage'                   => 'off_session',
				'payment_method_types[0]' => 'card',
			)
		);
		$type = 'setup_intent';

		if ( ! empty( $result['error'] ) ) {
			return new WP_REST_Response(
				array( 'message' => $result['error']['message'] ?? 'Stripe error.' ),
				502
			);
		}

		return new WP_REST_Response(
			array(
				'client_secret' => $result['client_secret'] ?? '',
				'intent_type'   => $type,
			)
		);
	}
}
