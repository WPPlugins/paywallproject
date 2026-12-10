<?php
/**
 * Stripe webhook receiver.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Rest\Routes;

use PaywallProjectAccess\Gateways\AuthorizeNet\AuthorizeNetWebhookHandler;
use PaywallProjectAccess\Gateways\Stripe\PlatformConnection;
use PaywallProjectAccess\Gateways\Stripe\StripeGateway;
use PaywallProjectAccess\Gateways\Stripe\WebhookHandler;
use PaywallProjectAccess\Rest\RestController;
use PaywallProjectAccess\Support\Settings;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Stripe webhook receiver.
 *
 * @package PaywallProjectAccess
 */
final class WebhooksController extends RestController {

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/webhooks/stripe',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'stripe' ),
				// Public by necessity: Stripe calls it with no WordPress session. Every
				// event is authenticated by its Stripe-Signature (HMAC-SHA256 with the
				// webhook signing secret, 5-minute replay window); WebhookHandler
				// refuses unsigned, wrongly signed, or stale events and fails closed
				// when no secret is configured.
				'permission_callback' => '__return_true',
			)
		);

		if ( \PaywallProjectAccess\Gateways\GatewayResolver::is_authorizenet_enabled( $this->container->get( Settings::class ) ) ) {
			register_rest_route(
				$this->namespace,
				'/webhooks/authorizenet',
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'authorizenet' ),
					// Public by necessity: Authorize.net calls it with no WordPress session.
					// Authenticated via X-ANET-Signature (HMAC-SHA512 with the Signature Key);
					// AuthorizeNetWebhookHandler fails closed when unconfigured or invalid.
					'permission_callback' => '__return_true',
				)
			);
		}

		// Events for a connected site arrive from the PaywallProject hub rather
		// than from Stripe. Direct charges are scoped to the platform's Connect
		// endpoint, so Stripe delivers them there, and the hub forwards each one
		// to the site it belongs to.
		register_rest_route(
			$this->namespace,
			'/stripe-relay',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'relay' ),
				// Public by necessity: the PaywallProject hub calls it server to
				// server. Each event must carry a valid signature made with this
				// site's relay secret and name this site's connected account; the
				// route refuses everything when the site is not connected.
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Handle Stripe webhook.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response Response.
	 */
	public function stripe( WP_REST_Request $request ): WP_REST_Response {
		$payload   = $request->get_body();
		$signature = (string) $request->get_header( 'stripe_signature' );

		$handler = new WebhookHandler( $this->container );
		$result  = $handler->handle( $payload, $signature );

		return new WP_REST_Response( $result, $result['status'] ?? 200 );
	}

	/**
	 * Handle Authorize.net webhook.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response Response.
	 */
	public function authorizenet( WP_REST_Request $request ): WP_REST_Response {
		$payload   = $request->get_body();
		$signature = (string) $request->get_header( 'x_anet_signature' );

		$handler = new AuthorizeNetWebhookHandler( $this->container );
		$result  = $handler->handle( $payload, $signature );

		return new WP_REST_Response( $result, $result['status'] ?? 200 );
	}

	/**
	 * Handle an event relayed by the PaywallProject hub.
	 *
	 * The body is Stripe's own event, unaltered, so it goes through exactly the
	 * same handler. Only the signing key differs: the hub signs with the relay
	 * secret issued to this site when it connected, using Stripe's own scheme.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response Response.
	 */
	public function relay( WP_REST_Request $request ): WP_REST_Response {
		$payload = $request->get_body();
		$event   = json_decode( $payload, true );
		if ( ! is_array( $event ) || ! is_bool( $event['livemode'] ?? null ) ) {
			return new WP_REST_Response( array( 'error' => 'invalid_payload' ), 400 );
		}

		$mode       = $event['livemode'] ? 'live' : 'test';
		$connection = PlatformConnection::for_mode( $mode );

		// Fail closed. A site that is not connected has no reason to accept
		// relayed events, and one with no relay secret cannot tell a real relay
		// from a forged one — either way, refusing beats trusting.
		if ( ! $connection instanceof PlatformConnection || '' === $connection->relay_secret ) {
			return new WP_REST_Response( array( 'error' => 'not_connected' ), 403 );
		}

		// The hub names the account it is relaying for. A mismatch means the
		// event belongs to a different connection than the one this site holds,
		// which should never happen and must not be acted on if it does.
		$account = (string) $request->get_header( 'pp_account' );
		if ( '' === $account ) {
			return new WP_REST_Response( array( 'error' => 'account_required' ), 400 );
		}
		if ( ! hash_equals( $connection->account_id, $account ) ) {
			return new WP_REST_Response( array( 'error' => 'account_mismatch' ), 409 );
		}

		$gateway = new StripeGateway( $this->container->get( Settings::class ), $mode );
		$handler = new WebhookHandler( $this->container, $gateway );
		$result  = $handler->handle(
			$payload,
			(string) $request->get_header( 'pp_signature' ),
			$connection->relay_secret
		);

		return new WP_REST_Response( $result, $result['status'] ?? 200 );
	}
}
