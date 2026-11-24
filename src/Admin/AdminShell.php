<?php
/**
 * Admin shell renderer (hero header + tabs + sticky sidebar).
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin;

use PaywallProjectAccess\Admin\Pages\BasePage;
use PaywallProjectAccess\Brand\Brand;

/**
 * Renders the shared admin shell: sidebar navigation, header, and content wrapper.
 *
 * @package PaywallProjectAccess
 */
final class AdminShell {

	private const ICON_TAGS = array(
		'span' => array( 'class' => true ),
		'svg'  => array(
			'class'       => true,
			'viewbox'     => true,
			'focusable'   => true,
			'aria-hidden' => true,
		),
		'rect' => array(
			'x'      => true,
			'y'      => true,
			'width'  => true,
			'height' => true,
			'rx'     => true,
		),
		'path' => array( 'd' => true ),
	);

	/**
	 * Returns all navigation tabs keyed by slug.
	 *
	 * @return array<string, string>
	 */
	public static function tabs(): array {
		return AdminPageRegistry::tabs();
	}

	/**
	 * Outputs the opening HTML for the admin shell wrapper.
	 *
	 * @param string $current_slug Active page slug used for CSS class and nav highlighting.
	 * @param string $title        Page heading text.
	 * @param string $intro        Optional introductory paragraph beneath the heading.
	 * @return void
	 */
	public static function open( string $current_slug, string $title, string $intro = '' ): void {
		?>
		<div class="ppaccess-admin ppaccess-admin--<?php echo esc_attr( sanitize_html_class( $current_slug ) ); ?>">
			<aside class="ppaccess-nav" aria-label="<?php esc_attr_e( 'PaywallProject navigation', 'paywallproject' ); ?>">
				<div class="ppaccess-nav-brand">
					<?php $brand_logo = Brand::asset_url( 'logo' ); ?>
					<?php if ( '' !== $brand_logo ) : ?>
					<img class="ppaccess-brand-logo"
						src="<?php echo esc_url( $brand_logo ); ?>"
						alt="<?php esc_attr_e( 'PaywallProject', 'paywallproject' ); ?>">
					<?php else : ?>
					<span class="ppaccess-brand-name"><?php echo esc_html( Brand::name() ); ?></span>
					<?php endif; ?>
				</div>
				<nav class="ppaccess-nav-list" role="tablist">
					<?php foreach ( self::tabs() as $slug => $label ) : ?>
						<a class="ppaccess-nav-item <?php echo esc_attr( $slug === $current_slug ? 'is-active' : '' ); ?>"
							href="<?php echo esc_url( admin_url( 'admin.php?page=' . $slug ) ); ?>">
							<span class="ppaccess-nav-icon" aria-hidden="true"><?php echo wp_kses( self::icon_for( $slug ), self::ICON_TAGS ); ?></span>
							<span class="ppaccess-nav-label"><?php echo esc_html( $label ); ?></span>
						</a>
					<?php endforeach; ?>
				</nav>
			</aside>
			<div class="ppaccess-main">
				<div class="ppaccess-header">
					<div class="ppaccess-header-inner">
						<h1 class="ppaccess-page-title"><?php echo esc_html( '' !== $title ? $title : __( 'PaywallProject', 'paywallproject' ) ); ?></h1>
						<?php if ( '' !== $intro ) : ?>
							<p class="ppaccess-header-intro"><?php echo esc_html( $intro ); ?></p>
						<?php endif; ?>
					</div>
				</div>
				<div class="ppaccess-admin-notice-area"></div>
				<div class="ppaccess-content-wrap">
					<main class="ppaccess-content">
		<?php
	}

	/**
	 * Outputs the closing HTML for the admin shell wrapper.
	 *
	 * @param string $current_slug Active page slug (reserved for future use).
	 * @return void
	 */
	public static function close( string $current_slug ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Reserved for future use.
		?>
					</main>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Returns the HTML icon markup for the given page slug.
	 *
	 * @param string $slug Admin page slug.
	 * @return string HTML icon markup.
	 */
	private static function icon_for( string $slug ): string {
		return AdminPageRegistry::icon_for( $slug );
	}
}
