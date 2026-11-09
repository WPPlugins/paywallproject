<?php
/**
 * Quick export buttons for pinned export templates.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin;

use PaywallProjectAccess\Export\ExportTemplates;
use PaywallProjectAccess\Support\Capabilities;

/**
 * One button per pinned export template, on the Subscribers page. Each
 * button posts to the same handler as Tools → Export subscribers, so the file
 * is identical. The button names only the template; the template decides the
 * columns, filters, file type and the button's style.
 */
final class ExportTemplateButtons {

	/**
	 * The buttons' HTML, or '' when the user can't export or nothing is pinned.
	 *
	 * @return string
	 */
	public static function html(): string {
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			return '';
		}
		$pinned = ExportTemplates::pinned();
		if ( array() === $pinned ) {
			return '';
		}
		$nonce = wp_create_nonce( 'ppaccess_run_export_template' );
		$out   = '<div class="ppaccess-export-buttons" data-ppaccess-export-buttons>';
		foreach ( $pinned as $tpl ) {
			$out .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'
				. '<input type="hidden" name="action" value="ppaccess_run_export_template">'
				. '<input type="hidden" name="template" value="' . esc_attr( (string) $tpl['id'] ) . '">'
				. '<input type="hidden" name="_wpnonce" value="' . esc_attr( $nonce ) . '">'
				. '<button type="submit" class="' . esc_attr( self::classes( (string) $tpl['button_style'] ) ) . '">'
				. '<span class="dashicons dashicons-download" aria-hidden="true"></span> '
				. esc_html( (string) $tpl['name'] )
				. '</button></form>';
		}
		return $out . '</div>';
	}

	/**
	 * A quick button's classes. The default keeps the secondary look; any
	 * other style adds a `--<style>` modifier class instead.
	 *
	 * @param string $style One of ExportTemplates::BUTTON_STYLES.
	 * @return string
	 */
	public static function classes( string $style ): string {
		if ( 'default' === $style || ! in_array( $style, ExportTemplates::BUTTON_STYLES, true ) ) {
			return 'ppaccess-button ppaccess-button--secondary ppaccess-export-buttons__button';
		}
		return 'ppaccess-button ppaccess-export-buttons__button ppaccess-export-buttons__button--' . $style;
	}

	/**
	 * Print the buttons.
	 *
	 * @return void
	 */
	public static function render(): void {
		echo self::html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in html().
	}
}
