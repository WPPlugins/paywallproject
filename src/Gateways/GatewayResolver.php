<?php
/**
 * Resolves the site's active payment gateway (Stripe or Authorize.net).
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Gateways;

use PaywallProjectAccess\Gateways\AuthorizeNet\AuthorizeNetGateway;
use PaywallProjectAccess\Gateways\Stripe\StripeGateway;
use PaywallProjectAccess\Support\Settings;

/**
 * Payment gateway resolver.
 *
 * @package PaywallProjectAccess
 */
final class GatewayResolver {

	/**
	 * Supported payment gateway slugs.
	 */
	public const SUPPORTED = array( 'stripe', 'authorizenet' );

	/**
	 * Constructor.
	 *
	 * @param Settings                 $settings     Site settings.
	 * @param StripeGateway            $stripe       Stripe gateway.
	 * @param AuthorizeNetGateway|null $authorizenet Authorize.net gateway (null when disabled).
	 */
	public function __construct(
		private readonly Settings $settings,
		private readonly StripeGateway $stripe,
		private readonly ?AuthorizeNetGateway $authorizenet = null
	) {}

	/**
	 * Whether the Authorize.net integration toggle is enabled in Settings -> Advanced.
	 *
	 * Off by default so Authorize.net classes, endpoints, and scripts are not loaded unless opted in.
	 *
	 * @param Settings $settings Site settings.
	 * @return bool
	 */
	public static function is_authorizenet_enabled( Settings $settings ): bool {
		return (bool) $settings->get( 'authorizenet_enabled', 0 );
	}

	/**
	 * Active gateway slug ('stripe' or 'authorizenet').
	 *
	 * @return string
	 */
	public function active_id(): string {
		return self::active_id_from_settings( $this->settings );
	}

	/**
	 * Read the active gateway slug directly from Settings.
	 *
	 * @param Settings $settings Site settings.
	 * @return string
	 */
	public static function active_id_from_settings( Settings $settings ): string {
		if ( ! self::is_authorizenet_enabled( $settings ) ) {
			return 'stripe';
		}
		$value = (string) $settings->get( 'payment_gateway', 'stripe' );
		return 'authorizenet' === $value ? 'authorizenet' : 'stripe';
	}

	/**
	 * Whether Authorize.net is the active payment gateway.
	 *
	 * @return bool
	 */
	public function is_authorizenet(): bool {
		return 'authorizenet' === $this->active_id();
	}

	/**
	 * Return the active gateway instance.
	 *
	 * @return Gateway
	 */
	public function active(): Gateway {
		return ( $this->is_authorizenet() && null !== $this->authorizenet ) ? $this->authorizenet : $this->stripe;
	}

	/**
	 * Return a specific gateway by ID.
	 *
	 * @param string $gateway_id Gateway slug.
	 * @return Gateway
	 */
	public function by_id( string $gateway_id ): Gateway {
		return ( 'authorizenet' === $gateway_id && null !== $this->authorizenet ) ? $this->authorizenet : $this->stripe;
	}

	/**
	 * Whether the active payment gateway is configured.
	 *
	 * @return bool
	 */
	public function is_configured(): bool {
		return $this->active()->is_configured();
	}
}
