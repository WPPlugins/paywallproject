<?php
/**
 * Minilytics integration bootstrap.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Integrations\Minilytics;

/**
 * Connects the site to a self-hosted Minilytics (https://github.com/rizaardiyanto1412/minilytics),
 * so every payment is credited to the article, campaign or referrer that
 * brought the reader in.
 *
 * Only registered when the integration is switched on in settings.
 */
final class MinilyticsIntegration {

	/**
	 * Constructor.
	 *
	 * @param Tracker     $tracker  Tracking script and visitor link.
	 * @param PaymentSync $payments Payment sender.
	 * @param SignupGoal  $signups  Sign-up goal sender.
	 */
	public function __construct(
		private readonly Tracker $tracker,
		private readonly PaymentSync $payments,
		private readonly SignupGoal $signups
	) {}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		$this->tracker->register();
		$this->payments->register();
		$this->signups->register();
	}
}
