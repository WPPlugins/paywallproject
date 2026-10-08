<?php
/**
 * Connecting a publisher's Stripe account to the PaywallProject platform.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Gateways\Stripe;

use PaywallProjectAccess\Support\Settings;

/**
 * Talks to the PaywallProject hub to link a publisher's Stripe account.
 *
 * The hub exists because the OAuth exchange needs the platform's secret key and
 * this code runs on publishers' servers. Two calls, both at connect time:
 *
 *   1. Send the publisher to the hub, which sends them to Stripe.
 *   2. Trade the single-use token they come back with for this site's
 *      credentials.
 *
 * What comes back is not a Stripe key. It is an api_key for talking to the hub
 * and a relay_secret for recognising webhooks the hub forwards. Stripe calls
 * are made by the hub, which holds the platform key and adds the platform fee.
 *
 * The token in the return URL is not trusted on its own: it is checked against
 * a state value this site generated, and the hub refuses to hand credentials to
 * any host but the one the connection belongs to.
 *
 * @package PaywallProjectAccess
 */
final class ConnectService {

	/**
	 * Prefix for the per-user state transient guarding the round trip.
	 */
	private const STATE_PREFIX = 'ppaccess_connect_state_';

	/**
	 * How long a started connection may sit unfinished.
	 */
	private const STATE_TTL = 900;

	/**
	 * Marks when the fee was last confirmed with the hub.
	 */
	private const RATE_CHECKED = 'ppaccess_connect_rate_checked';

	/**
	 * How often to re-ask.
	 */
	private const RATE_INTERVAL = DAY_IN_SECONDS;

	/**
	 * Transient holding the quoted rate for a site that has not connected yet.
	 */
	private const QUOTE_TRANSIENT = 'ppaccess_connect_quoted_rate';

	/**
	 * How long a quote is reused before asking again.
	 *
	 * Short enough that a change of rate reaches publishers within a day, long
	 * enough that rendering the settings page is not an HTTP call every time.
	 */
	private const QUOTE_TTL = 6 * HOUR_IN_SECONDS;

	/**
	 * Constructor.
	 *
	 * @param StripeGateway $gateway Stripe gateway, for the current mode.
	 */
	public function __construct( private readonly StripeGateway $gateway ) {}

	/**
	 * Base URL of the PaywallProject hub.
	 *
	 * Filterable so a staging site can point at a staging hub. There is no
	 * setting for it: a publisher has no reason to change where their payment
	 * plumbing lives, and every reason for an attacker to want to.
	 *
	 * @return string
	 */
	public static function hub_url(): string {
		return untrailingslashit(
			(string) apply_filters(
				'ppaccess_connect_hub_url',
				'https://paywallproject.com/wp-json/ppconnect/v1'
			)
		);
	}

	/**
	 * The fee this site would be charged, or null when it is not known.
	 *
	 * Asked before the publisher connects, because the rate is the term they are
	 * agreeing to and "a small percentage" is not a term anyone can agree to.
	 *
	 * Null means the hub could not be reached or sent something unusable.
	 * Callers must treat that as "do not offer a connection yet" rather than
	 * falling back to vague wording, since a publisher cannot consent to a rate
	 * nobody can state.
	 *
	 * @return float|null
	 */
	public function quoted_fee_percent(): ?float {
		$cached = get_transient( self::QUOTE_TRANSIENT );
		if ( is_numeric( $cached ) ) {
			return (float) $cached;
		}

		$response = wp_remote_get(
			add_query_arg( 'site_url', rawurlencode( home_url() ), self::hub_url() . '/rate-quote' ),
			array(
				'timeout' => 8,
				'headers' => array( 'Accept' => 'application/json' ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return null;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 300 ) {
			return null;
		}

		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) || ! isset( $data['fee_percent'] ) || ! is_numeric( $data['fee_percent'] ) ) {
			return null;
		}

		$percent = (float) $data['fee_percent'];

		// Held to the same bounds a stored connection is, so the number shown
		// before connecting cannot be one the plugin would refuse afterwards.
		if ( $percent < 0.0 || $percent > PlatformConnection::MAX_FEE_PERCENT ) {
			return null;
		}

		// Quotes are cached; failures are not, so a momentary blip does not hide
		// the offer for the rest of the day.
		set_transient( self::QUOTE_TRANSIENT, $percent, self::QUOTE_TTL );
		return $percent;
	}

	/**
	 * Forget any cached rate quote.
	 *
	 * @return void
	 */
	public static function forget_quoted_rate(): void {
		delete_transient( self::QUOTE_TRANSIENT );
	}

	/**
	 * Where to send the publisher to begin.
	 *
	 * Live unless asked otherwise. The site's own stripe_mode is not the right
	 * input: it defaults to test so an unconfigured site cannot charge anyone,
	 * and passing that through sent every new publisher to connect a test
	 * account they then could not sell with.
	 *
	 * @param string $return_url Where the hub should send them back to.
	 * @param string $mode       'live' or 'test'.
	 * @return string
	 */
	public function start_url( string $return_url, string $mode = 'live' ): string {
		$state = wp_generate_password( 32, false, false );
		set_transient( self::STATE_PREFIX . get_current_user_id(), $state, self::STATE_TTL );

		return add_query_arg(
			array(
				'site'   => rawurlencode( home_url() ),
				'return' => rawurlencode( $return_url ),
				'state'  => rawurlencode( $state ),
				'mode'   => 'test' === $mode ? 'test' : 'live',
			),
			self::hub_url() . '/start'
		);
	}

	/**
	 * Finish a connection the publisher has just come back from.
	 *
	 * @param string $exchange_token Single-use token from the return URL.
	 * @param string $state          State value from the return URL.
	 * @return string Empty string on success, otherwise a message for the admin.
	 */
	public function complete( string $exchange_token, string $state ): string {
		$expected = get_transient( self::STATE_PREFIX . get_current_user_id() );
		if ( ! is_string( $expected ) || '' === $expected || ! hash_equals( $expected, $state ) ) {
			return __( 'That connection link has expired. Please start again.', 'paywallproject' );
		}
		delete_transient( self::STATE_PREFIX . get_current_user_id() );

		if ( '' === $exchange_token ) {
			return __( 'Stripe did not complete the connection. Please try again.', 'paywallproject' );
		}

		$data = self::post( '/claim', array( 'exchange_token' => $exchange_token ) );
		if ( null === $data ) {
			return __( 'Could not reach PaywallProject to finish connecting. Please try again.', 'paywallproject' );
		}

		// Stripe decides which mode the connection is in and the hub passes that
		// through. Its answer wins over the mode this site thought it was
		// connecting: storing a live account under 'test' would let a test-mode
		// request act on real money.
		$mode = 'live' === ( $data['mode'] ?? '' ) ? 'live' : 'test';

		$stored = PlatformConnection::store(
			$mode,
			array(
				'account_id'      => (string) ( $data['account_id'] ?? '' ),
				'api_key'         => (string) ( $data['api_key'] ?? '' ),
				'relay_secret'    => (string) ( $data['relay_secret'] ?? '' ),
				'publishable_key' => (string) ( $data['publishable_key'] ?? '' ),
				'fee_percent'     => (float) ( $data['fee_percent'] ?? 0.0 ),
				'display_name'    => (string) ( $data['display_name'] ?? '' ),
			)
		);

		if ( ! $stored ) {
			return __( 'PaywallProject did not return usable credentials.', 'paywallproject' );
		}

		// Put the site on the mode it just connected. Storing a live connection
		// while stripe_mode still reads test leaves the gateway looking at an
		// empty test slot, which presents as "Stripe is not configured" straight
		// after a successful connect.
		//
		// Only when the current mode has nothing working. A site already taking
		// payments in one mode that connects the other — a live publisher trying
		// a test account — must not be moved off the mode its checkout runs on.
		//
		// Scoped to the current mode. A leftover key in the mode the site is not
		// on cannot take a payment, so counting it here would strand a legacy
		// publisher on an empty mode with a working connection sitting unused.
		$settings = new Settings();
		$current  = (string) $settings->get( 'stripe_mode', 'test' );
		if ( $current !== $mode ) {
			$current_works = PlatformConnection::for_mode( $current ) instanceof PlatformConnection
				|| ( new StripeGateway( $settings ) )->has_own_secret_key_for_mode( $current );
			if ( ! $current_works ) {
				$settings->set( 'stripe_mode', $mode );
			}
		}

		set_transient( self::RATE_CHECKED, time(), self::RATE_INTERVAL );
		self::forget_quoted_rate();
		return '';
	}

	/**
	 * Pick up a fee the hub has changed since this site connected.
	 *
	 * Cosmetic here: the hub applies the fee to the charge, so this only keeps
	 * the number shown on the settings page honest. Deliberately failure
	 * tolerant — an unreachable hub leaves the last known figure in place rather
	 * than blanking what a publisher is told they pay.
	 *
	 * @return void
	 */
	public function maybe_refresh_fee(): void {
		// Connection first, then the clock. An unconnected site has nothing to
		// refresh, and checking that before writing anything keeps this a pure
		// read on the sites that are never going to connect — which is most of
		// them.
		$connection = PlatformConnection::for_mode( $this->gateway->mode() );
		if ( ! $connection instanceof PlatformConnection ) {
			return;
		}

		if ( get_transient( self::RATE_CHECKED ) ) {
			return;
		}
		set_transient( self::RATE_CHECKED, time(), self::RATE_INTERVAL );

		$data = self::post( '/rate', array(), $connection->api_key );
		if ( null === $data || ! isset( $data['fee_percent'] ) || ! is_numeric( $data['fee_percent'] ) ) {
			return;
		}

		PlatformConnection::update_fee( $this->gateway->mode(), (float) $data['fee_percent'] );
	}

	/**
	 * Disconnect this site's account for the current mode.
	 *
	 * The publisher's Stripe account is untouched. The hub is told so it stops
	 * proxying and revokes this site's credentials, then the local record goes.
	 * Told first, because once the api_key is forgotten there is no way to say
	 * it.
	 *
	 * @return string Empty on success, otherwise a message for the administrator.
	 */
	public function disconnect(): string {
		$connection = PlatformConnection::for_mode( $this->gateway->mode() );
		if ( $connection instanceof PlatformConnection ) {
			if ( ! self::revoke( $connection ) ) {
				return __( 'PaywallProject could not revoke this connection. Nothing was changed; please try again.', 'paywallproject' );
			}
		}

		PlatformConnection::forget( $this->gateway->mode() );
		delete_transient( self::RATE_CHECKED );
		self::forget_quoted_rate();
		return '';
	}

	/**
	 * Revoke one connection at the hub.
	 *
	 * Kept public for uninstall.php, which must revoke remote credentials before
	 * removing the only local record that can identify them.
	 *
	 * A 401 or 403 counts as revoked. The hub only accepts an api_key that
	 * belongs to a live connection, so a rejected key was already revoked there,
	 * and refusing to forget it would strand the site with it forever.
	 *
	 * @param PlatformConnection $connection Connection to revoke.
	 * @return bool
	 */
	public static function revoke( PlatformConnection $connection ): bool {
		$response = self::request( '/disconnect', array(), $connection->api_key );
		if ( is_wp_error( $response ) ) {
			return false;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		return ( $code >= 200 && $code < 300 ) || 401 === $code || 403 === $code;
	}

	/**
	 * POST to the hub and decode the reply.
	 *
	 * @param string              $path    Path under the hub base URL.
	 * @param array<string,mixed> $body    Request body.
	 * @param string              $api_key Bearer credential, where the route needs one.
	 * @return array<string,mixed>|null Null on transport, HTTP, or decoding failure.
	 */
	private static function post( string $path, array $body, string $api_key = '' ): ?array {
		$response = self::request( $path, $body, $api_key );
		if ( is_wp_error( $response ) ) {
			return null;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 300 ) {
			return null;
		}

		$response_body = (string) wp_remote_retrieve_body( $response );
		if ( '' === $response_body ) {
			return array();
		}

		$decoded = json_decode( $response_body, true );
		return is_array( $decoded ) ? $decoded : null;
	}

	/**
	 * Send a POST to the hub.
	 *
	 * @param string              $path    Path under the hub base URL.
	 * @param array<string,mixed> $body    Request body.
	 * @param string              $api_key Bearer credential, where the route needs one.
	 * @return array<string,mixed>|\WP_Error
	 */
	private static function request( string $path, array $body, string $api_key ): array|\WP_Error {
		$headers = array(
			'Content-Type' => 'application/json',
			'Accept'       => 'application/json',
		);

		if ( '' !== $api_key ) {
			$headers['Authorization'] = 'Bearer ' . $api_key;
		}

		return wp_remote_post(
			self::hub_url() . $path,
			array(
				'timeout' => 15,
				'headers' => $headers,
				// site_url travels with every call: the hub refuses to hand
				// credentials to a host other than the one they belong to.
				'body'    => (string) wp_json_encode( $body + array( 'site_url' => home_url() ) ),
			)
		);
	}
}
