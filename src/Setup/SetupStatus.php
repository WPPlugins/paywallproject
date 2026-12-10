<?php
/**
 * What a site still needs before it can sell a subscription.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Setup;

use PaywallProjectAccess\Gateways\AuthorizeNet\AuthorizeNetGateway;
use PaywallProjectAccess\Gateways\GatewayResolver;
use PaywallProjectAccess\Gateways\Stripe\StripeGateway;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Support\Settings;

/**
 * Reports the gaps in a site's configuration, with a way to each one.
 *
 * The wizard walks a new site forward. This is the other case: a site set up
 * months ago that is missing one thing, where walking six steps to find out
 * which is worse than being told.
 *
 * Nothing here changes anything. It only reports, so it is safe to call on
 * every admin page load.
 *
 * @package PaywallProjectAccess
 */
final class SetupStatus {

	/**
	 * Constructor.
	 *
	 * @param Settings        $settings Settings service.
	 * @param LevelRepository $levels   Level repository.
	 */
	public function __construct(
		private readonly Settings $settings,
		private readonly LevelRepository $levels
	) {}

	/**
	 * The gaps, worst first.
	 *
	 * Ordered by what stops a sale soonest: no way to take money beats no plan
	 * to sell, which beats no page to sell it on, which beats a checkout that
	 * converts less well than it could.
	 *
	 * @return array<int,array{id:string,label:string,detail:string,step:int,blocking:bool}>
	 */
	public function gaps(): array {
		$gaps = array();

		$anet     = GatewayResolver::is_authorizenet_enabled( $this->settings )
			? new AuthorizeNetGateway( $this->settings )
			: null;
		$resolver = new GatewayResolver(
			$this->settings,
			new StripeGateway( $this->settings ),
			$anet
		);
		if ( ! $resolver->is_configured() ) {
			$gaps[] = array(
				'id'       => 'payments',
				'label'    => __( 'Payments are not connected', 'paywallproject' ),
				'detail'   => $resolver->is_authorizenet()
					? __( 'Nothing can be sold until Authorize.net is configured.', 'paywallproject' )
					: __( 'Nothing can be sold until Stripe is connected.', 'paywallproject' ),
				'step'     => 1,
				'blocking' => true,
			);
		}

		if ( empty( $this->levels->all() ) ) {
			$gaps[] = array(
				'id'       => 'level',
				'label'    => __( 'No subscription plan exists', 'paywallproject' ),
				'detail'   => __( 'Readers need something to buy.', 'paywallproject' ),
				'step'     => 2,
				'blocking' => true,
			);
		}

		$missing_pages = array_filter(
			( new PageInstaller( $this->settings ) )->status(),
			static fn( string $state ): bool => 'linked' !== $state
		);

		if ( ! empty( $missing_pages ) ) {
			$titles = array();
			foreach ( array_keys( $missing_pages ) as $key ) {
				$titles[] = PageInstaller::pages()[ $key ]['title'] ?? $key;
			}

			$gaps[] = array(
				'id'       => 'pages',
				'label'    => sprintf(
					/* translators: %d: number of pages that do not exist yet. */
					_n( '%d page is missing', '%d pages are missing', count( $missing_pages ), 'paywallproject' ),
					count( $missing_pages )
				),
				'detail'   => implode( ', ', $titles ),
				'step'     => 3,
				// Subscribing is the one that stops a sale; the rest degrade
				// the experience without preventing one.
				'blocking' => array_key_exists( 'page_for_subscribe', $missing_pages ),
			);
		}

		$checkout = RecommendedSettings::differences( $this->settings );
		unset( $checkout['ip_blocker_enabled'] );

		if ( ! empty( $checkout ) ) {
			$gaps[] = array(
				'id'       => 'checkout',
				'label'    => __( 'Checkout is not on the recommended setup', 'paywallproject' ),
				'detail'   => __( 'Readers are sent to Stripe rather than paying on your own site.', 'paywallproject' ),
				'step'     => 5,
				'blocking' => false,
			);
		}

		if ( 1 !== (int) $this->settings->get( 'ip_blocker_enabled', 0 ) ) {
			$gaps[] = array(
				'id'       => 'ip_metering',
				'label'    => __( 'Free articles are counted by cookie only', 'paywallproject' ),
				'detail'   => __( 'Clearing a cookie resets the meter, so the allowance is one click to bypass.', 'paywallproject' ),
				'step'     => 4,
				'blocking' => false,
			);
		}

		if ( ! $this->captcha_ready() ) {
			$gaps[] = array(
				'id'       => 'captcha',
				'label'    => __( 'Signup has no captcha', 'paywallproject' ),
				'detail'   => __( 'Free registration is the part of a paywall bots find first.', 'paywallproject' ),
				'step'     => 6,
				'blocking' => false,
			);
		}

		return $gaps;
	}

	/**
	 * Whether anything is stopping this site selling a subscription today.
	 *
	 * @return bool
	 */
	public function has_blocking_gap(): bool {
		foreach ( $this->gaps() as $gap ) {
			if ( $gap['blocking'] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether captcha is configured to the point of doing something.
	 *
	 * A provider without keys is not protection; the widget cannot load.
	 *
	 * @return bool
	 */
	private function captcha_ready(): bool {
		return 'none' !== (string) $this->settings->get( 'captcha_provider', 'none' )
			&& '' !== (string) $this->settings->get( 'captcha_site_key', '' )
			&& '' !== (string) $this->settings->get( 'captcha_secret_key', '' );
	}
}
