<?php
/**
 * Rendering for content wrapped in the plugin's gating shortcodes.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Frontend;

/**
 * Sanitizes the enclosed content, then runs nested shortcodes.
 *
 * The content is filtered before do_shortcode(), not after, so nested
 * shortcodes (a registration form inside [ppaccess_guests_only]) keep the
 * form markup they escape themselves. Embeds are already iframes by the time
 * shortcodes run, so iframes are allowed alongside the post allowlist.
 */
final class EnclosedContent {

	/**
	 * Render enclosed shortcode content.
	 *
	 * @param string|null $content Content between the opening and closing tags.
	 * @return string
	 */
	public static function render( ?string $content ): string {
		return do_shortcode( wp_kses( (string) $content, self::allowed_html() ) );
	}

	/**
	 * Post allowlist plus embed iframes.
	 *
	 * @return array<string,array<string,bool>>
	 */
	private static function allowed_html(): array {
		$allowed           = wp_kses_allowed_html( 'post' );
		$allowed['iframe'] = array(
			'src'             => true,
			'width'           => true,
			'height'          => true,
			'title'           => true,
			'frameborder'     => true,
			'allow'           => true,
			'allowfullscreen' => true,
			'loading'         => true,
			'referrerpolicy'  => true,
			'class'           => true,
			'style'           => true,
		);
		return $allowed;
	}
}
