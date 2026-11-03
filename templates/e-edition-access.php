<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Template variables are scoped to included template files.
/**
 * The page shown instead of a protected e-edition PDF the reader can't open.
 *
 * To customize it in your theme, copy this file to:
 *   wp-content/themes/<your-theme>/paywall-project-access/e-edition-access.php
 *
 * Variables available in scope:
 *   $data array Built by AccessPage::content(). Keys: status (401|403|404),
 *              variant ('subscribe'|'upgrade'|'missing'), heading, subhead,
 *              issue, cover_url, primary_label, primary_url, login_label,
 *              login_url, back_label, back_url, preset, custom_colors, site_name.
 *              subhead may hold inline HTML (links, bold, italics, line breaks).
 *
 * @package PaywallProjectAccess
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$custom_colors = is_array( $data['custom_colors'] ?? null ) ? $data['custom_colors'] : array();
$color_vars    = array(
	'box_bg'      => '--ppaccess-box-bg',
	'text'        => '--ppaccess-box-text',
	'button_bg'   => '--ppaccess-box-button-bg',
	'button_text' => '--ppaccess-box-button-text',
);
$color_style   = '';
foreach ( $color_vars as $color_key => $color_var ) {
	$color_value = sanitize_hex_color( (string) ( $custom_colors[ $color_key ] ?? '' ) );
	if ( $color_value ) {
		$color_style .= $color_var . ':' . $color_value . ';';
	}
}
$variant = sanitize_html_class( (string) $data['variant'] );
$preset  = sanitize_html_class( (string) ( $data['preset'] ?? 'default' ) );
// Keep "e-edition" on one line: a break after "e-" reads badly on phones.
$keep_word = static fn( string $text ): string => str_replace( 'e-edition', "e\u{2011}edition", $text );
?>
<div class="ppaccess-eedition-access" id="ppaccess-eedition-access">
	<section class="ppaccess-paywall ppaccess-paywall--<?php echo esc_attr( $variant ); ?> ppaccess-paywall--preset-<?php echo esc_attr( $preset ); ?>"<?php echo '' !== $color_style ? ' style="' . esc_attr( $color_style ) . '" data-custom-colors' : ''; ?> aria-labelledby="ppaccess-eedition-heading" data-status="<?php echo esc_attr( (string) $data['status'] ); ?>">
		<div class="ppaccess-paywall-card">
			<?php if ( '' !== (string) $data['issue'] ) : ?>
				<div class="ppaccess-eedition-issue">
					<?php if ( '' !== (string) $data['cover_url'] ) : ?>
						<img src="<?php echo esc_url( (string) $data['cover_url'] ); ?>" alt="" width="72" height="96" loading="eager" decoding="async">
					<?php endif; ?>
					<span class="ppaccess-eedition-issue-text">
						<span class="ppaccess-eedition-issue-label">
							<?php
							/* translators: %s: site name */
							echo esc_html( sprintf( __( '%s e-edition', 'paywallproject' ), (string) $data['site_name'] ) );
							?>
						</span>
						<span class="ppaccess-eedition-issue-name"><?php echo esc_html( (string) $data['issue'] ); ?></span>
					</span>
				</div>
			<?php endif; ?>
			<div class="ppaccess-paywall-icon" aria-hidden="true">
				<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" width="28" height="28"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect><path d="M7 11V7a5 5 0 0 1 10 0v4"></path></svg>
			</div>
			<h1 class="ppaccess-paywall-heading" id="ppaccess-eedition-heading"><?php echo esc_html( $keep_word( (string) $data['heading'] ) ); ?></h1>
			<p class="ppaccess-paywall-subhead"><?php echo wp_kses( $keep_word( (string) $data['subhead'] ), \PaywallProjectAccess\Support\Sanitize::INLINE_HTML ); ?></p>
			<?php if ( '' !== (string) $data['primary_url'] || '' !== (string) $data['login_url'] ) : ?>
				<div class="ppaccess-paywall-actions">
					<?php if ( '' !== (string) $data['primary_url'] ) : ?>
						<a class="ppaccess-paywall-cta ppaccess-eedition-primary" href="<?php echo esc_url( (string) $data['primary_url'] ); ?>"><?php echo esc_html( (string) $data['primary_label'] ); ?></a>
					<?php endif; ?>
					<?php if ( '' !== (string) $data['login_url'] ) : ?>
						<a class="ppaccess-eedition-login" href="<?php echo esc_url( (string) $data['login_url'] ); ?>"><?php echo esc_html( (string) $data['login_label'] ); ?></a>
					<?php endif; ?>
				</div>
			<?php endif; ?>
			<p class="ppaccess-eedition-back"><a href="<?php echo esc_url( (string) $data['back_url'] ); ?>"><?php echo esc_html( (string) $data['back_label'] ); ?></a></p>
		</div>
	</section>
</div>
