<?php
/**
 * Send a subscriber who opens checkout for their own plan to My Account.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Frontend;

use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Subscriptions\UpgradePathResolver;
use PaywallProjectAccess\Support\Settings;

/**
 * A subscriber who reaches checkout for the plan they already have (often
 * signed out, picking their plan to get a sale add-on, then signing in) can't
 * buy it again: checkout refuses it. So before the page is shown they are
 * sent to My Account, with "Add to your subscription" open, where the add-ons
 * their plan offers can be bought.
 *
 * It uses checkout's own test, so a one-time plan that is renewed through
 * checkout still reaches checkout.
 */
final class OwnPlanCheckout {

	/**
	 * Constructor.
	 *
	 * @param Settings        $settings Site settings.
	 * @param LevelRepository $levels   Levels.
	 */
	public function __construct(
		private readonly Settings $settings,
		private readonly LevelRepository $levels
	) {}

	/**
	 * Hook in.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'template_redirect', array( $this, 'maybe_redirect' ), 5 );
	}

	/**
	 * Redirect when the signed-in reader is opening checkout for their plan.
	 *
	 * @return void
	 */
	public function maybe_redirect(): void {
		$url = $this->redirect_url();
		if ( '' !== $url && wp_safe_redirect( $url ) ) {
			exit;
		}
	}

	/**
	 * Where to send the reader, or '' to show checkout as usual.
	 *
	 * @return string
	 */
	public function redirect_url(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only routing.
		if ( is_admin() || ! is_user_logged_in() || ! isset( $_GET['ppaccess_level'] ) ) {
			return '';
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only routing.
		$slug    = sanitize_key( wp_unslash( (string) $_GET['ppaccess_level'] ) );
		$level   = '' !== $slug ? $this->levels->find_by_slug( $slug ) : null;
		$account = (int) $this->settings->get( 'page_for_account', 0 );
		if ( ! $level || $account <= 0 || is_page( $account ) ) {
			return '';
		}
		$subscriber = Subscriber::for_user( get_current_user_id() );
		if ( ! $subscriber
			|| ! UpgradePathResolver::is_upgrade_candidate( $subscriber->subscription_id(), $subscriber->status() )
			|| ! UpgradePathResolver::already_has_level( $subscriber->level_id(), $subscriber->status(), $level ) ) {
			return '';
		}
		$link = (string) get_permalink( $account );
		return '' === $link ? '' : add_query_arg( 'ppaccess_open_add', '1', $link ) . '#subscriptions';
	}
}
