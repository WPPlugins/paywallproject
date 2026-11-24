<?php
/**
 * Members-only content shortcode renderer.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Frontend;

use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Domain\SubscriberAccess;
use PaywallProjectAccess\Support\Settings;

/**
 * Shows inner content only to active subscribers, optionally limited to
 * specific subscription level IDs.
 *
 *     [ppaccess_members_only]
 *     Shown to any active subscriber.
 *     [/ppaccess_members_only]
 *
 *     [ppaccess_members_only levels="1,2"]
 *     Shown only to subscribers on level 1 or 2.
 *     [/ppaccess_members_only]
 *
 * Non-subscribers (and subscribers on a non-matching level) see nothing.
 * Users whose role is in the `bypass_restriction_roles` setting (administrators
 * by default) always see the content so they can preview and edit gated pages.
 *
 * @package PaywallProjectAccess
 */
final class MembersOnlyShortcode {

	/**
	 * Constructor.
	 *
	 * @param Settings $settings The settings service.
	 */
	public function __construct(
		private readonly Settings $settings
	) {}

	/**
	 * Render content only when the current user is an active subscriber whose
	 * level is allowed by the (optional) `levels` attribute.
	 *
	 * @param array<string,mixed> $atts    Shortcode attributes.
	 * @param string|null         $content Shortcode content.
	 * @param string              $tag     The shortcode tag that was invoked.
	 * @return string The rendered content, or an empty string when hidden.
	 */
	public function members_only( array $atts, ?string $content = null, string $tag = 'ppaccess_members_only' ): string {
		$atts = shortcode_atts( array( 'levels' => '' ), $atts, $tag );

		$bypass = (array) $this->settings->get( 'bypass_restriction_roles', array( 'administrator' ) );
		if ( ! self::visible_to( get_current_user_id(), (string) $atts['levels'], $bypass ) ) {
			return '';
		}

		return EnclosedContent::render( $content );
	}

	/**
	 * Whether a user sees a members-only section. Users whose role is in the
	 * bypass list always do, mirroring RestrictionEngine's role_bypass, so an
	 * administrator can preview a gated page.
	 *
	 * @param int      $user_id      The user ID, or 0 for a visitor.
	 * @param string   $levels_csv   The shortcode's `levels` attribute.
	 * @param string[] $bypass_roles Roles that bypass restrictions.
	 */
	public static function visible_to( int $user_id, string $levels_csv, array $bypass_roles ): bool {
		if ( 0 === $user_id ) {
			return false;
		}
		$user = get_userdata( $user_id );
		if ( $user && array_intersect( (array) $user->roles, $bypass_roles ) ) {
			return true;
		}
		$subscriber = Subscriber::for_user( $user_id );
		if ( $subscriber && $subscriber->is_active() && self::level_matches( $subscriber->level_id(), $levels_csv ) ) {
			return true;
		}
		$allowed = self::parse_levels( $levels_csv );
		return array() !== $allowed && array() !== array_intersect( SubscriberAccess::addon_level_ids( $user_id ), $allowed );
	}

	/**
	 * Parse a comma-separated list of level IDs into a unique list of positive ints.
	 *
	 * @param string $levels_csv Comma-separated level IDs (e.g. "1, 2,4").
	 * @return int[] Unique, positive level IDs.
	 */
	public static function parse_levels( string $levels_csv ): array {
		if ( '' === trim( $levels_csv ) ) {
			return array();
		}
		// Mirror absint() with a pure expression so this helper stays usable
		// (and unit-testable) without WordPress loaded.
		$ids = array_map(
			static fn( string $part ): int => abs( (int) trim( $part ) ),
			explode( ',', $levels_csv )
		);
		return array_values( array_unique( array_filter( $ids ) ) );
	}

	/**
	 * Determine whether a subscriber's level is allowed by the `levels` attribute.
	 *
	 * An empty `levels` list means "any active subscriber".
	 *
	 * @param int    $subscriber_level_id The subscriber's current level ID.
	 * @param string $levels_csv          Comma-separated allowed level IDs.
	 * @return bool
	 */
	public static function level_matches( int $subscriber_level_id, string $levels_csv ): bool {
		$allowed = self::parse_levels( $levels_csv );
		if ( empty( $allowed ) ) {
			return true;
		}
		return in_array( $subscriber_level_id, $allowed, true );
	}
}
