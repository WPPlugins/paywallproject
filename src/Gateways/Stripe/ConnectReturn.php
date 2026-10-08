<?php
/**
 * Handles the publisher's return from the connect service.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Gateways\Stripe;

use PaywallProjectAccess\Support\Capabilities;
use PaywallProjectAccess\Support\Settings;

/**
 * Finishes a connection when the publisher lands back on the settings page.
 *
 * The account id and state arrive as query arguments on a URL the publisher's
 * browser followed, so neither is trusted. The state has to match the one this
 * site generated for this user, and the account id only ever reaches the
 * connect service, which will not issue credentials for an account this site
 * did not connect.
 *
 * @package PaywallProjectAccess
 */
final class ConnectReturn {

	/**
	 * Query argument carrying the connected account.
	 */
	public const TOKEN_ARG = 'ppaccess_connect_token';

	/**
	 * Query argument carrying the state this site generated.
	 */
	public const STATE_ARG = 'ppaccess_connect_state';

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Settings.
	 */
	public function __construct( private readonly Settings $settings ) {}

	/**
	 * Hook the return handler.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_init', array( $this, 'maybe_handle' ) );
	}

	/**
	 * Where the connect service should send the publisher back to.
	 *
	 * @return string
	 */
	public static function settings_tab(): string {
		return add_query_arg(
			array(
				'page' => 'ppaccess-settings',
				'tab'  => 'stripe',
			),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * Complete the connection if this request is a return from the service.
	 *
	 * @return void
	 */
	public function maybe_handle(): void {
		// Runs on every admin_init: anyone who cannot manage the plugin is
		// simply not handled here.
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			return;
		}

		// No WordPress nonce is possible: this is a redirect back from the
		// external connect service. The `state` argument plays that role — it
		// is a random value stored per user (transient, 1 use, short TTL) when
		// the connection started, and ConnectService::complete() rejects the
		// request unless hash_equals() matches it before anything is saved.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Verified by the per-user OAuth state in ConnectService::complete().
		if ( ! isset( $_GET[ self::TOKEN_ARG ], $_GET[ self::STATE_ARG ] ) ) {
			return;
		}

		$token = sanitize_text_field( wp_unslash( $_GET[ self::TOKEN_ARG ] ) );
		$state = sanitize_text_field( wp_unslash( $_GET[ self::STATE_ARG ] ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$gateway = new StripeGateway( $this->settings );
		$error   = ( new ConnectService( $gateway ) )->complete( $token, $state );

		$notice = '' === $error
			? __( 'Stripe account connected. Payments now run through PaywallProject.', 'paywallproject' )
			: $error;

		wp_safe_redirect(
			add_query_arg(
				array(
					'ppaccess_notice'      => rawurlencode( $notice ),
					'ppaccess_notice_type' => '' === $error ? 'success' : 'error',
				),
				self::settings_tab()
			)
		);
		exit;
	}
}
