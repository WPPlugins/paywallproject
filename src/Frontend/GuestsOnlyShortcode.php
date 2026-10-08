<?php
/**
 * Guests-only content shortcode renderer.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Frontend;

/**
 * Shows the enclosed content only to logged-out visitors. Any logged-in user
 * (regardless of subscription level) sees nothing — the inverse of
 * [ppaccess_members_only]. Useful for sign-up / log-in prompts that should
 * disappear once the visitor has an account.
 *
 *     [ppaccess_guests_only]
 *     Create a free account to keep reading.
 *     [/ppaccess_guests_only]
 *
 * @package PaywallProjectAccess
 */
final class GuestsOnlyShortcode {

	/**
	 * Render the enclosed content only when no user is logged in.
	 *
	 * @param array<string,mixed> $atts    Shortcode attributes (unused).
	 * @param string|null         $content Shortcode content.
	 * @return string The rendered content, or an empty string when hidden.
	 */
	public function guests_only( array $atts = array(), ?string $content = null ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- $atts is required by the WP shortcode callback signature.
		if ( is_user_logged_in() ) {
			return '';
		}
		return EnclosedContent::render( $content );
	}
}
