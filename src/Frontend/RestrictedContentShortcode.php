<?php
/**
 * Restricted content shortcode renderer.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Frontend;

use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Domain\SubscriberAccess;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Support\Settings;

/**
 * Restricted content shortcode renderer.
 *
 * @package PaywallProjectAccess
 */
final class RestrictedContentShortcode {

	/**
	 * Constructor.
	 *
	 * @param LevelRepository     $levels   The level repository.
	 * @param Settings            $settings The settings service.
	 * @param FrontendUrlResolver $urls     The URL resolver.
	 */
	public function __construct(
		private readonly LevelRepository $levels,
		private readonly Settings $settings,
		private readonly FrontendUrlResolver $urls
	) {}

	/**
	 * Restricted content shortcode handler.
	 *
	 * @param array       $atts    Shortcode attributes.
	 * @param string|null $content Shortcode content.
	 * @return string The rendered content.
	 */
	public function restricted_content( array $atts, ?string $content = null ): string {
		$atts = shortcode_atts( array( 'level' => '' ), $atts );
		if ( ! self::visible_to( get_current_user_id(), (string) $atts['level'], $this->levels ) ) {
			return $this->paywall_block();
		}
		return EnclosedContent::render( $content );
	}

	/**
	 * Whether a user sees a restricted section: an active subscriber, on the
	 * named level when the shortcode names one that exists.
	 *
	 * @param int             $user_id    The user ID, or 0 for a visitor.
	 * @param string          $level_slug The shortcode's `level` attribute.
	 * @param LevelRepository $levels     Levels.
	 */
	public static function visible_to( int $user_id, string $level_slug, LevelRepository $levels ): bool {
		$subscriber = $user_id > 0 ? Subscriber::for_user( $user_id ) : null;
		$active     = $subscriber && $subscriber->is_active();
		$level      = '' !== $level_slug ? $levels->find_by_slug( $level_slug ) : null;
		if ( ! $level ) {
			return $active;
		}
		if ( $active && $subscriber->level_id() === $level->id ) {
			return true;
		}
		return in_array( $level->id, SubscriberAccess::addon_level_ids( $user_id ), true );
	}

	/**
	 * Render paywall block.
	 *
	 * @return string The paywall HTML.
	 */
	private function paywall_block(): string {
		$heading = (string) $this->settings->get( 'paywall_subscribe_heading', '' );
		$subhead = (string) $this->settings->get( 'paywall_subscribe_subhead', '' );
		$cta     = (string) $this->settings->get( 'paywall_subscribe_cta_label', '' );
		$cta_url = (string) $this->settings->get( 'paywall_subscribe_cta_url', '' );

		if ( '' === $heading ) {
			$heading = is_user_logged_in()
				? __( 'Subscribe to keep reading', 'paywallproject' )
				: __( "You've reached premium local news content", 'paywallproject' );
		}

		if ( '' === $subhead ) {
			$subhead = is_user_logged_in()
				? __( "You've reached the free article limit on your account. Pick a plan to keep reading.", 'paywallproject' )
				: __( 'Sign up for a free account or subscribe to continue. We rely on reader support to keep our journalism going.', 'paywallproject' );
		}

		if ( '' === $cta ) {
			$cta = __( 'View subscription options', 'paywallproject' );
		}

		return sprintf(
			'<div class="ppaccess-paywall"><h2>%s</h2>%s <a class="ppaccess-paywall-cta" href="%s">%s</a></div>',
			esc_html( $heading ),
			'' !== $subhead ? wp_kses_post( wpautop( $subhead ) ) : '',
			esc_url( '' !== $cta_url ? $cta_url : $this->urls->subscribe_page_url() ),
			esc_html( $cta )
		);
	}
}
