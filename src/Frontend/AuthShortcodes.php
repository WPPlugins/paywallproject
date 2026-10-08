<?php
/**
 * Authentication shortcodes.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Frontend;

/**
 * Authentication shortcodes.
 *
 * @package PaywallProjectAccess
 */
final class AuthShortcodes {

	/**
	 * Quick registration form shortcode.
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string The rendered form.
	 */
	public function quick_register( array $atts = array() ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Required by WP shortcode callback signature.
		if ( is_user_logged_in() ) {
			return '';
		}
		ob_start();
		try {
			?>
		<form class="ppaccess-form ppaccess-quick-register" data-quick="1">
			<div class="ppaccess-form-row">
				<label for="ppaccess-quick-email"><?php esc_html_e( 'Email', 'paywallproject' ); ?></label>
				<input id="ppaccess-quick-email" type="email" name="email" required>
			</div>
			<?php do_action( 'ppaccess_captcha_fields', 'quick_register' ); ?>
			<button type="submit" class="ppaccess-button"><?php esc_html_e( 'Sign up', 'paywallproject' ); ?></button>
			<div class="ppaccess-form-result" role="status" aria-live="polite"></div>
		</form>
			<?php
		} finally {
			$html = (string) ob_get_clean();
		}
		return $html;
	}
}
