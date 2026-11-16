<?php
/**
 * REST router that registers all controllers under ppaccess/v1.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Rest;

use PaywallProjectAccess\Container;
use PaywallProjectAccess\Rest\Routes\ArticleGiftsController;
use PaywallProjectAccess\Rest\Routes\CouponCheckController;
use PaywallProjectAccess\Rest\Routes\FreeClaimController;
use PaywallProjectAccess\Rest\Routes\FreeRegistrationController;
use PaywallProjectAccess\Rest\Routes\CaptchaCodeController;
use PaywallProjectAccess\Rest\Routes\GiftSubscriptionsController;
use PaywallProjectAccess\Rest\Routes\PublicAuthController;
use PaywallProjectAccess\Rest\Routes\CheckoutLeadController;
use PaywallProjectAccess\Rest\Routes\RestrictionsResolveController;
use PaywallProjectAccess\Rest\Routes\SubscribeController;
use PaywallProjectAccess\Rest\Routes\SubscribeIntentController;
use PaywallProjectAccess\Rest\Routes\LevelReorderController;
use PaywallProjectAccess\Rest\Routes\NewsletterPreferencesController;
use PaywallProjectAccess\Rest\Routes\PaymentElementIntentController;
use PaywallProjectAccess\Rest\Routes\TaxCalculationController;
use PaywallProjectAccess\Rest\Routes\WebhooksController;
use PaywallProjectAccess\Rest\Routes\McpAuthCheckController;

/**
 * REST router that registers all controllers under ppaccess/v1.
 *
 * @package PaywallProjectAccess
 */
final class RestRouter {

	/**
	 * REST namespace.
	 *
	 * @var string
	 */
	public const NAMESPACE = 'ppaccess/v1';

	/**
	 * Constructor.
	 *
	 * @param Container $container Container.
	 */
	public function __construct( private readonly Container $container ) {}

	/**
	 * Register the rest_authentication_errors filter early (before rest_api_init)
	 * so it is in place when WP dispatches REST requests.
	 */
	public function register_auth_filter(): void {
		// Priority 200: must run AFTER WP core's rest_cookie_check_errors which
		// is hooked at priority 100.  At priority 10 we ran before the error was
		// set, so $result was null and we returned early without clearing anything.
		add_filter(
			'rest_authentication_errors',
			static function ( $result ) {
				if ( ! is_wp_error( $result ) || 'rest_cookie_invalid_nonce' !== $result->get_error_code() ) {
					return $result;
				}
				$route = \PaywallProjectAccess\Support\Request::server( 'REQUEST_URI' );
				if ( strpos( $route, '/ppaccess/v1/' ) === false ) {
					return $result;
				}
				// The nonce sent with this request is stale or forged. Instead of
				// failing the request outright, treat it as logged out — exactly
				// what core does when no nonce is sent at all — so it can still
				// reach permission_callback and authenticate with a checkout or
				// account token. The auth cookie alone never authenticates a
				// request without a valid nonce, which is the CSRF protection.
				wp_set_current_user( 0 );
				return null;
			},
			200
		);
	}

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register(): void {
		$controllers = array(
			PublicAuthController::class,
			CheckoutLeadController::class,
			SubscribeController::class,
			SubscribeIntentController::class,
			FreeClaimController::class,
			RestrictionsResolveController::class,
			FreeRegistrationController::class,
			CaptchaCodeController::class,
			CouponCheckController::class,
			GiftSubscriptionsController::class,
			ArticleGiftsController::class,
			TaxCalculationController::class,
			PaymentElementIntentController::class,
			LevelReorderController::class,
			NewsletterPreferencesController::class,
			WebhooksController::class,
			McpAuthCheckController::class,
		);

		foreach ( $controllers as $class ) {
			if ( ! $this->container->has( $class ) ) {
				$this->container->factory( $class, static fn( Container $c ) => new $class( $c ) );
			}
			$this->container->get( $class )->register_routes();
		}
	}
}
