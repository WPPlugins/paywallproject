<?php
/**
 * The site's connection to the PaywallProject Stripe platform.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Gateways\Stripe;

/**
 * Credentials for charging through PaywallProject's Stripe platform.
 *
 * A connected publisher's Stripe calls are made by the PaywallProject hub, not
 * from here. The hub holds the platform secret key, pins each request to the
 * one account this site owns, and adds the platform fee.
 *
 * Nothing stored here can act on Stripe directly. What is kept is:
 *
 *   api_key       proves a request to the hub came from this site
 *   relay_secret  proves a webhook relayed by the hub really came from it
 *   account_id    the publisher's Stripe account, for Stripe.js
 *   fee_percent   what the publisher is charged, for display only
 *
 * The two secrets are separate on purpose. One doing both directions would let
 * a site sign events as though the hub had sent them.
 *
 * Stored per mode. A live connection must never serve a test-mode request: the
 * accounts differ, and a test charge against a live account is a real charge.
 *
 * @package PaywallProjectAccess
 */
final class PlatformConnection {

	/**
	 * Option holding both modes' connections.
	 *
	 * Kept out of the settings array on purpose. Settings are exported, shown in
	 * the admin, and merged on import; credentials belong in none of those.
	 */
	public const OPTION = 'ppaccess_stripe_platform_connection';

	/**
	 * Largest fee this will report, whatever the hub sends.
	 *
	 * The hub applies the fee, so this no longer guards a charge — but a
	 * nonsensical rate shown to a publisher is still worth refusing rather than
	 * repeating.
	 */
	public const MAX_FEE_PERCENT = 20.0;

	/**
	 * Constructor.
	 *
	 * @param string $account_id      Connected Stripe account id.
	 * @param string $api_key         This site's credential for the hub.
	 * @param string $relay_secret    Secret the hub signs relayed events with.
	 * @param string $publishable_key Platform publishable key, for Stripe.js.
	 * @param float  $fee_percent     Platform fee, for display.
	 * @param string $display_name    Account name, for the admin.
	 */
	private function __construct(
		public readonly string $account_id,
		public readonly string $api_key,
		public readonly string $relay_secret,
		public readonly string $publishable_key,
		public readonly float $fee_percent,
		public readonly string $display_name = ''
	) {}

	/**
	 * The connection for a mode, or null when the site is not connected.
	 *
	 * @param string $mode 'live' or 'test'.
	 * @return self|null
	 */
	public static function for_mode( string $mode ): ?self {
		$all  = get_option( self::OPTION, array() );
		$data = is_array( $all ) ? ( $all[ self::normalize_mode( $mode ) ] ?? null ) : null;
		if ( ! is_array( $data ) ) {
			return null;
		}

		$account_id      = (string) ( $data['account_id'] ?? '' );
		$api_key         = (string) ( $data['api_key'] ?? '' );
		$relay_secret    = (string) ( $data['relay_secret'] ?? '' );
		$publishable_key = (string) ( $data['publishable_key'] ?? '' );

		// Without both there is no usable connection. Returning a partial one
		// would leave the gateway believing it can reach the hub when it cannot.
		if ( ! self::has_required_credentials( $account_id, $api_key, $relay_secret, $publishable_key ) ) {
			return null;
		}

		return new self(
			$account_id,
			$api_key,
			$relay_secret,
			$publishable_key,
			self::clamp_fee( (float) ( $data['fee_percent'] ?? 0.0 ) ),
			(string) ( $data['display_name'] ?? '' )
		);
	}

	/**
	 * Store a connection for a mode.
	 *
	 * @param string              $mode 'live' or 'test'.
	 * @param array<string,mixed> $data Payload from the hub's claim response.
	 * @return bool True when the payload was usable and stored.
	 */
	public static function store( string $mode, array $data ): bool {
		$account_id      = (string) ( $data['account_id'] ?? '' );
		$api_key         = (string) ( $data['api_key'] ?? '' );
		$relay_secret    = (string) ( $data['relay_secret'] ?? '' );
		$publishable_key = (string) ( $data['publishable_key'] ?? '' );
		if ( ! self::has_required_credentials( $account_id, $api_key, $relay_secret, $publishable_key ) ) {
			return false;
		}

		$all = get_option( self::OPTION, array() );
		if ( ! is_array( $all ) ) {
			$all = array();
		}

		$all[ self::normalize_mode( $mode ) ] = array(
			'account_id'      => $account_id,
			'api_key'         => $api_key,
			'relay_secret'    => $relay_secret,
			'publishable_key' => $publishable_key,
			'fee_percent'     => self::clamp_fee( (float) ( $data['fee_percent'] ?? 0.0 ) ),
			'display_name'    => (string) ( $data['display_name'] ?? '' ),
			'connected_at'    => time(),
		);

		update_option( self::OPTION, $all, false );

		// update_option() reports false when the stored value did not change,
		// which reconnecting the same account within a second can produce. The
		// question the caller is asking is whether the connection is now in
		// place, so answer that instead.
		return self::for_mode( $mode ) instanceof self;
	}

	/**
	 * Update the cached fee for a mode.
	 *
	 * Display only. The hub applies the fee to the charge; this is what the
	 * settings page tells the publisher they are paying.
	 *
	 * @param string $mode    'live' or 'test'.
	 * @param float  $percent New rate.
	 * @return void
	 */
	public static function update_fee( string $mode, float $percent ): void {
		$all  = get_option( self::OPTION, array() );
		$mode = self::normalize_mode( $mode );
		if ( ! is_array( $all ) || ! isset( $all[ $mode ] ) || ! is_array( $all[ $mode ] ) ) {
			return;
		}

		$all[ $mode ]['fee_percent'] = self::clamp_fee( $percent );
		update_option( self::OPTION, $all, false );
	}

	/**
	 * Forget the connection for a mode.
	 *
	 * @param string $mode 'live' or 'test'.
	 * @return void
	 */
	public static function forget( string $mode ): void {
		$all = get_option( self::OPTION, array() );
		if ( ! is_array( $all ) ) {
			return;
		}
		unset( $all[ self::normalize_mode( $mode ) ] );
		update_option( self::OPTION, $all, false );
	}

	/**
	 * Whether a fee is charged on this connection.
	 *
	 * A connection with a zero fee is still a connection: charges route through
	 * the platform, they just cost the publisher nothing.
	 *
	 * @return bool
	 */
	public function charges_a_fee(): bool {
		return $this->fee_percent > 0.0;
	}

	/**
	 * Anything outside 0 to MAX_FEE_PERCENT is treated as no fee rather than
	 * trusted, so a malformed response cannot misreport what someone pays.
	 *
	 * @param float $percent Fee percentage.
	 * @return float
	 */
	private static function clamp_fee( float $percent ): float {
		if ( $percent <= 0.0 || $percent > self::MAX_FEE_PERCENT ) {
			return 0.0;
		}
		return round( $percent, 3 );
	}

	/**
	 * Whether a string looks like a Stripe account id.
	 *
	 * @param string $account_id Candidate.
	 * @return bool
	 */
	public static function is_account_id( string $account_id ): bool {
		return 1 === preg_match( '/^acct_[A-Za-z0-9]+$/', $account_id );
	}

	/**
	 * Whether a hub response contains everything checkout and webhooks need.
	 *
	 * @param string $account_id      Connected Stripe account ID.
	 * @param string $api_key         Credential for requests to the hub.
	 * @param string $relay_secret    Secret used to authenticate relayed webhooks.
	 * @param string $publishable_key Stripe.js publishable key.
	 * @return bool
	 */
	private static function has_required_credentials( string $account_id, string $api_key, string $relay_secret, string $publishable_key ): bool {
		return self::is_account_id( $account_id )
			&& '' !== $api_key
			&& '' !== $relay_secret
			&& '' !== $publishable_key;
	}

	/**
	 * Only 'live' and 'test' exist; anything else is treated as test.
	 *
	 * @param string $mode Mode.
	 * @return string
	 */
	private static function normalize_mode( string $mode ): string {
		return 'live' === $mode ? 'live' : 'test';
	}
}
