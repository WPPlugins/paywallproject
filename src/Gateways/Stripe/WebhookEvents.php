<?php
/**
 * Keeps a site's own Stripe webhook subscribed to the events it needs.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Gateways\Stripe;

use PaywallProjectAccess\Support\Settings;

/**
 * A publisher on their own Stripe keys made the webhook by hand, with the
 * events the plugin asked for then. When the plugin starts needing another
 * event (a bounced bank payment arrives as payment_intent.payment_failed),
 * this adds it to their endpoint after an update, so nobody has to.
 *
 * Sites on PaywallProject Connect have no endpoint of their own: the hub's
 * one endpoint receives every connected account's events, and the hub keeps
 * that one up to date.
 *
 * Runs once per version of the list, from cron. What it could not do is
 * shown on Settings → Stripe.
 *
 * @package PaywallProjectAccess
 */
final class WebhookEvents {

	/** Every event the plugin handles. */
	public const EVENTS = array(
		'charge.refunded',
		'checkout.session.completed',
		'customer.subscription.created',
		'customer.subscription.deleted',
		'customer.subscription.updated',
		'invoice.payment_failed',
		'invoice.payment_succeeded',
		'payment_intent.canceled',
		'payment_intent.payment_failed',
		'payment_intent.succeeded',
	);

	/** Bump when EVENTS changes, so sites check their endpoint again. */
	public const VERSION = '2';

	public const VERSION_OPTION = 'ppaccess_webhook_events_version';
	public const RESULT_OPTION  = 'ppaccess_webhook_events_result';
	public const CRON_HOOK      = 'ppaccess_sync_webhook_events';

	/** @var callable(string):StripeGateway */
	private $gateway_for;

	/**
	 * Constructor.
	 *
	 * @param Settings      $settings    Settings.
	 * @param callable|null $gateway_for Gateway for a mode (tests pass their own).
	 */
	public function __construct( private readonly Settings $settings, ?callable $gateway_for = null ) {
		$this->gateway_for = $gateway_for ?? fn( string $mode ): StripeGateway => new StripeGateway( $this->settings, $mode );
	}

	/**
	 * Hook in: run once after an update that changed the list.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( self::CRON_HOOK, array( $this, 'sync' ) );
		add_action( 'init', array( $this, 'maybe_schedule' ) );
	}

	/**
	 * Schedule a check when this version's list has not been applied yet.
	 *
	 * @return void
	 */
	public function maybe_schedule(): void {
		if ( self::VERSION === get_option( self::VERSION_OPTION, '' ) || wp_next_scheduled( self::CRON_HOOK ) ) {
			return;
		}
		wp_schedule_single_event( time() + 30, self::CRON_HOOK );
	}

	/**
	 * Add any missing events to the site's own endpoint, in each mode it has
	 * keys for.
	 *
	 * @return array<string,array<string,mixed>> Result by mode.
	 */
	public function sync(): array {
		$results = array();
		foreach ( array( 'test', 'live' ) as $mode ) {
			$gateway = ( $this->gateway_for )( $mode );
			if ( ! $gateway->has_own_secret_key_for_mode( $mode ) ) {
				continue;
			}
			$results[ $mode ] = $this->sync_mode( $gateway );
		}
		update_option( self::RESULT_OPTION, $results, false );
		update_option( self::VERSION_OPTION, self::VERSION, false );
		return $results;
	}

	/**
	 * One mode.
	 *
	 * @param StripeGateway $gateway Gateway in that mode.
	 * @return array<string,mixed> status: ok, updated, not_found or failed; missing: events still missing.
	 */
	private function sync_mode( StripeGateway $gateway ): array {
		$list = $gateway->request( 'GET', 'webhook_endpoints', array( 'limit' => 100 ) );
		if ( ! empty( $list['error'] ) || ! isset( $list['data'] ) ) {
			return array(
				'status'  => 'failed',
				'missing' => self::EVENTS,
				'message' => (string) ( $list['error']['message'] ?? '' ),
			);
		}
		$ours = array();
		foreach ( (array) $list['data'] as $endpoint ) {
			if ( self::is_ours( (string) ( $endpoint['url'] ?? '' ) ) && 'disabled' !== (string) ( $endpoint['status'] ?? '' ) ) {
				$ours[] = $endpoint;
			}
		}
		if ( array() === $ours ) {
			return array(
				'status'  => 'not_found',
				'missing' => self::EVENTS,
			);
		}
		$status  = 'ok';
		$missing = array();
		foreach ( $ours as $endpoint ) {
			$enabled = array_map( 'strval', (array) ( $endpoint['enabled_events'] ?? array() ) );
			if ( in_array( '*', $enabled, true ) ) {
				continue;
			}
			$lacking = array_values( array_diff( self::EVENTS, $enabled ) );
			if ( array() === $lacking ) {
				continue;
			}
			$body = array();
			foreach ( array_values( array_unique( array_merge( $enabled, self::EVENTS ) ) ) as $i => $event ) {
				$body[ 'enabled_events[' . $i . ']' ] = $event;
			}
			$updated = $gateway->request( 'POST', 'webhook_endpoints/' . rawurlencode( (string) $endpoint['id'] ), $body, 'ppaccess-webhook-events-' . self::VERSION . '-' . md5( (string) $endpoint['id'] ) );
			if ( ! empty( $updated['error'] ) || empty( $updated['id'] ) ) {
				$status  = 'failed';
				$missing = array_values( array_unique( array_merge( $missing, $lacking ) ) );
			} elseif ( 'failed' !== $status ) {
				$status = 'updated';
			}
		}
		return array(
			'status'  => $status,
			'missing' => $missing,
		);
	}

	/**
	 * Whether a Stripe endpoint URL is this site's webhook route, either
	 * pretty or ?rest_route=, http or https.
	 *
	 * @param string $url Endpoint URL.
	 * @return bool
	 */
	public static function is_ours( string $url ): bool {
		$strip      = static fn( string $u ): string => untrailingslashit( (string) preg_replace( '#^https?://#', '', strtolower( $u ) ) );
		$route      = 'ppaccess/v1/webhooks/stripe';
		$candidates = array(
			$strip( rest_url( $route ) ),
			$strip( add_query_arg( 'rest_route', '/' . $route, home_url( '/' ) ) ),
		);
		return in_array( $strip( rawurldecode( $url ) ), array_map( static fn( string $c ): string => $strip( rawurldecode( $c ) ), $candidates ), true );
	}

	/**
	 * What could not be done, for Settings → Stripe. Empty when all is well.
	 *
	 * @return array<string,array<string,mixed>> By mode.
	 */
	public static function problems(): array {
		$results = get_option( self::RESULT_OPTION, array() );
		return array_filter(
			is_array( $results ) ? $results : array(),
			static fn( $r ): bool => is_array( $r ) && in_array( (string) ( $r['status'] ?? '' ), array( 'failed', 'not_found' ), true )
		);
	}
}
