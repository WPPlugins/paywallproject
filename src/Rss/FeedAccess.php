<?php
/**
 * Whether a user may have the subscriber RSS feed, and why not.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Rss;

/**
 * The outcome of the feed access policy.
 */
enum FeedAccess: string {

	case Allowed    = 'allowed';
	case FeatureOff = 'feature_off';
	case NotActive  = 'not_active';
	case NotGranted = 'not_granted';

	/**
	 * Decide access from the facts that govern it.
	 *
	 * @param bool $enabled       The feed is switched on.
	 * @param bool $selected_only Only granted subscribers get the feed.
	 * @param bool $granted       An admin granted this user the feed.
	 * @param bool $active        The user has an active subscription.
	 * @return self
	 */
	public static function decide( bool $enabled, bool $selected_only, bool $granted, bool $active ): self {
		if ( ! $enabled ) {
			return self::FeatureOff;
		}
		if ( ! $active ) {
			return self::NotActive;
		}
		if ( $selected_only && ! $granted ) {
			return self::NotGranted;
		}
		return self::Allowed;
	}

	/**
	 * Whether the user may have the feed.
	 *
	 * @return bool
	 */
	public function allowed(): bool {
		return self::Allowed === $this;
	}

	/**
	 * REST error code for a refusal.
	 *
	 * @return string
	 */
	public function error_code(): string {
		return match ( $this ) {
			self::Allowed    => '',
			self::FeatureOff => 'ppaccess_rss_feed_disabled',
			self::NotActive  => 'ppaccess_no_active_subscription',
			self::NotGranted => 'ppaccess_rss_feed_not_granted',
		};
	}

	/**
	 * Translated message for a refusal.
	 *
	 * @return string
	 */
	public function message(): string {
		return match ( $this ) {
			self::Allowed    => '',
			self::FeatureOff => __( 'The subscriber RSS feed is disabled.', 'paywallproject' ),
			self::NotActive  => __( 'An active subscription is required.', 'paywallproject' ),
			self::NotGranted => __( 'Your account does not have access to the subscriber RSS feed.', 'paywallproject' ),
		};
	}
}
