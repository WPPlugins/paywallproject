<?php
/**
 * Frontend shortcode registry.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Frontend;

use PaywallProjectAccess\ArticleGifts\ArticleGiftService;
use PaywallProjectAccess\Gateways\Stripe\StripeGateway;
use PaywallProjectAccess\Restrictions\RestrictionEngine;
use PaywallProjectAccess\Rss\SubscriberFeed;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Support\CurrencyFormatter;
use PaywallProjectAccess\Support\Settings;

/**
 * Frontend shortcode registry.
 *
 * @package PaywallProjectAccess
 */
final class ShortcodeRegistry {

	/** @var FrontendAssets */
	private readonly FrontendAssets $assets;

	/** @var SubscribeShortcode */
	private readonly SubscribeShortcode $subscribe;

	/** @var StandaloneCheckoutController */
	private readonly StandaloneCheckoutController $standalone_checkout;

	/** @var AuthShortcodes */
	private readonly AuthShortcodes $auth;

	/** @var AccountShortcode */
	private readonly AccountShortcode $account;

	/** @var RestrictedContentShortcode */
	private readonly RestrictedContentShortcode $restricted_content;

	/** @var MembersOnlyShortcode */
	private readonly MembersOnlyShortcode $members_only;

	/** @var GuestsOnlyShortcode */
	private readonly GuestsOnlyShortcode $guests_only;

	/** @var ArticleGiftUi|null */
	private readonly ?ArticleGiftUi $article_gifts;

	/**
	 * Constructor.
	 *
	 * @param RestrictionEngine       $restrictions       The restriction engine.
	 * @param LevelRepository         $levels             The level repository.
	 * @param Settings                $settings           The settings service.
	 * @param StripeGateway           $stripe             The Stripe gateway.
	 * @param SubscriberFeed          $feed               The subscriber feed service.
	 * @param CurrencyFormatter|null  $currency_formatter The currency formatter (optional).
	 * @param ArticleGiftService|null $gift_service       The gift-article service (optional).
	 */
	public function __construct(
		RestrictionEngine $restrictions,
		LevelRepository $levels,
		Settings $settings,
		StripeGateway $stripe,
		SubscriberFeed $feed,
		?CurrencyFormatter $currency_formatter = null,
		?ArticleGiftService $gift_service = null
	) {
		$urls                      = new FrontendUrlResolver( $settings );
		$checkout                  = new CheckoutRenderer( $settings, $currency_formatter );
		$this->assets              = new FrontendAssets( $restrictions, $settings, $stripe, $currency_formatter );
		$this->subscribe           = new SubscribeShortcode( $levels, $settings, $checkout, $urls, $currency_formatter );
		$this->standalone_checkout = new StandaloneCheckoutController( $levels, $settings, $checkout, $urls );
		$this->auth                = new AuthShortcodes();
		$this->account             = new AccountShortcode( $levels, $settings, $feed, $currency_formatter, $gift_service );
		$this->article_gifts       = $gift_service ? new ArticleGiftUi( $gift_service, $restrictions, $settings ) : null;
		$this->restricted_content  = new RestrictedContentShortcode( $levels, $settings, $urls );
		$this->members_only        = new MembersOnlyShortcode( $settings );
		$this->guests_only         = new GuestsOnlyShortcode();
	}

	/**
	 * Register shortcodes and hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_shortcode( 'ppaccess_subscribe', array( $this->subscribe, 'subscribe' ) );
		add_shortcode( 'ppaccess_levels', array( $this->subscribe, 'levels_grid' ) );
		add_shortcode( 'ppaccess_login', array( $this->account, 'login' ) );
		add_shortcode( 'ppaccess_account', array( $this->account, 'account' ) );
		add_shortcode( 'ppaccess_quick_register', array( $this->auth, 'quick_register' ) );
		add_shortcode( 'ppaccess_restricted_content', array( $this->restricted_content, 'restricted_content' ) );
		add_shortcode( 'ppaccess_members_only', array( $this->members_only, 'members_only' ) );
		add_shortcode( 'ppaccess_guests_only', array( $this->guests_only, 'guests_only' ) );

		if ( $this->article_gifts ) {
			$this->article_gifts->register();
		}

		add_action( 'wp_enqueue_scripts', array( $this->assets, 'enqueue_frontend_assets' ) );
		add_action( 'wp_enqueue_scripts', array( $this->assets, 'maybe_enqueue_resolver' ) );
		// Late, so a page builder's template_include choice does not replace
		// the standalone document. See filter_template_include() for why this
		// is not template_redirect.
		add_filter( 'template_include', array( $this->standalone_checkout, 'filter_template_include' ), 1000 );
	}
}
