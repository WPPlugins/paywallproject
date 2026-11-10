<?php
/**
 * Printable articles: print stylesheet, print footer and Print button.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Frontend;

use PaywallProjectAccess\Restrictions\ContentAccessService;
use PaywallProjectAccess\Support\ContentSelector;
use PaywallProjectAccess\Support\Settings;
use WP_Post;

/**
 * Makes single articles print cleanly.
 *
 * On every single article this loads a print-only stylesheet and a small
 * script, and prints a footer that only shows on paper: the article URL, the
 * site name and the print date, plus a "Subscribe to read the full story"
 * line when the reader sees the paywall. An optional Print button
 * (print_button_enabled, off by default) sits above the story.
 *
 * Printing cannot show locked text: for a reader without access the server
 * only sends the teaser.
 *
 * @package PaywallProjectAccess\Frontend
 */
final class ArticlePrint {

	/** Setting: show the Print button above articles. */
	public const BUTTON_SETTING = 'print_button_enabled';

	/** Setting: extra CSS selectors to hide when printing, comma separated. */
	public const SELECTORS_SETTING = 'print_hide_selectors';

	/**
	 * Posts that already got the button in this request.
	 *
	 * @var array<int,bool>
	 */
	private array $rendered = array();

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Plugin settings.
	 */
	public function __construct( private readonly Settings $settings ) {}

	/**
	 * Register WordPress hooks.
	 */
	public function register(): void {
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ), 20 );
		add_action( 'wp_footer', array( $this, 'render_footer' ), 5 );
		// Before the gift (25) and staff share (26) controls, which prepend too,
		// so the button ends up below them.
		add_filter( 'the_content', array( $this, 'prepend_button' ), 24 );
	}

	/**
	 * Whether this request is a single article that should print cleanly.
	 *
	 * @return bool
	 */
	public function applies(): bool {
		if ( is_admin() || is_feed() || ! is_singular() ) {
			return false;
		}
		$post = get_post();
		if ( ! $post instanceof WP_Post ) {
			return false;
		}
		$types = array_values( array_diff( ContentAccessService::post_types(), array( 'page', 'attachment' ) ) );
		/**
		 * Filters the post types that get the print stylesheet and footer.
		 *
		 * @param string[] $types Post types; every paywall post type except pages by default.
		 */
		$types   = (array) apply_filters( 'ppaccess_print_post_types', $types );
		$applies = in_array( $post->post_type, $types, true );
		/**
		 * Filters whether the current single post gets the print stylesheet.
		 *
		 * @param bool    $applies Whether it applies.
		 * @param WP_Post $post    Post being viewed.
		 */
		return (bool) apply_filters( 'ppaccess_print_enabled', $applies, $post );
	}

	/**
	 * Enqueue the print stylesheet and script.
	 */
	public function enqueue(): void {
		if ( ! $this->applies() ) {
			return;
		}
		wp_enqueue_style( 'ppaccess-print', PPACCESS_PLUGIN_URL . 'assets/frontend/css/print.css', array(), PPACCESS_VERSION, 'print' );

		$extra = $this->extra_hide_rule();
		if ( '' !== $extra ) {
			// An inline style is printed as its own <style> without the link's
			// media attribute, so it carries its own @media print.
			wp_add_inline_style( 'ppaccess-print', '@media print{' . $extra . '}' );
		}

		wp_enqueue_script( 'ppaccess-article-print', PPACCESS_PLUGIN_URL . 'assets/frontend/js/article-print.js', array(), PPACCESS_VERSION, true );
		wp_localize_script(
			'ppaccess-article-print',
			'ppaccessPrint',
			array(
				'post_id'   => (int) get_the_ID(),
				'container' => (string) apply_filters( 'ppaccess_js_post_container', ContentSelector::resolve( (string) $this->settings->get( 'js_post_container', ContentSelector::DEFAULT ) ) ),
				// Printed under the featured image when the theme shows none.
				'caption'   => has_post_thumbnail() ? wp_strip_all_tags( (string) wp_get_attachment_caption( (int) get_post_thumbnail_id() ) ) : '',
			)
		);
	}

	/**
	 * The "display: none" rule for the site's extra selectors and for Advanced
	 * Ads wrappers, whose class prefix differs per site.
	 *
	 * @return string CSS rule, or '' when there is nothing to add.
	 */
	public function extra_hide_rule(): string {
		$selectors = self::selectors( (string) $this->settings->get( self::SELECTORS_SETTING, '' ) );

		$prefix = self::advanced_ads_prefix();
		if ( '' !== $prefix && 'advads-' !== $prefix ) {
			$selectors[] = '[class^="' . $prefix . '"]';
			$selectors[] = '[class*=" ' . $prefix . '"]';
			$selectors[] = '[id^="' . $prefix . '"]';
		}

		/**
		 * Filters the extra selectors hidden when an article is printed.
		 *
		 * @param string[] $selectors CSS selectors.
		 */
		$selectors = array_values( array_filter( (array) apply_filters( 'ppaccess_print_hide_selectors', $selectors ), static fn( $s ): bool => is_string( $s ) && '' !== trim( $s ) && FrontendAssets::is_safe_selector( trim( $s ) ) ) );
		if ( array() === $selectors ) {
			return '';
		}
		// Selectors passed is_safe_selector(); stripping tags as well keeps
		// anything from closing the style element.
		return wp_strip_all_tags( implode( ',', array_map( 'trim', $selectors ) ) . '{display:none !important}' );
	}

	/**
	 * Split a comma or newline separated selector list, keeping only safe ones.
	 *
	 * @param string $raw Selector list.
	 * @return string[]
	 */
	public static function selectors( string $raw ): array {
		$out   = array();
		$parts = preg_split( '/[,\r\n]+/', $raw );
		foreach ( false === $parts ? array() : $parts as $selector ) {
			$selector = trim( (string) $selector );
			if ( '' !== $selector && FrontendAssets::is_safe_selector( $selector ) ) {
				$out[] = $selector;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * The class prefix Advanced Ads puts on its wrappers on this site.
	 *
	 * @return string Prefix such as "theiv-", or '' when Advanced Ads is not active.
	 */
	public static function advanced_ads_prefix(): string {
		$prefix = '';
		if ( function_exists( 'wp_advads' ) ) {
			$advads = wp_advads();
			if ( is_object( $advads ) && method_exists( $advads, 'get_frontend_prefix' ) ) {
				$prefix = (string) $advads->get_frontend_prefix();
			}
		} elseif ( class_exists( '\Advanced_Ads_Plugin' ) && method_exists( '\Advanced_Ads_Plugin', 'get_instance' ) ) {
			$plugin = \Advanced_Ads_Plugin::get_instance();
			if ( is_object( $plugin ) && method_exists( $plugin, 'get_frontend_prefix' ) ) {
				$prefix = (string) $plugin->get_frontend_prefix();
			}
		}
		return (string) preg_replace( '/[^A-Za-z0-9_-]/', '', $prefix );
	}

	/**
	 * Prepend the Print button to a single article, when it is switched on.
	 *
	 * @param string $content Post content.
	 * @return string
	 */
	public function prepend_button( string $content ): string {
		if ( 1 !== (int) $this->settings->get( self::BUTTON_SETTING, 0 ) ) {
			return $content;
		}
		if ( ! in_the_loop() || ! is_main_query() || ! $this->applies() ) {
			return $content;
		}
		$post = get_post();
		if ( ! $post instanceof WP_Post || isset( $this->rendered[ (int) $post->ID ] ) ) {
			return $content;
		}
		$this->rendered[ (int) $post->ID ] = true;
		$button                            = sprintf(
			'<div class="ppaccess-print-bar" data-ppaccess-print-bar><button type="button" class="ppaccess-print-button" data-ppaccess-print>%1$s<span>%2$s</span></button></div>',
			'<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M6 9V2h12v7"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><path d="M6 14h12v8H6z"/></svg>',
			esc_html__( 'Print', 'paywallproject' )
		);
		return $button . $content;
	}

	/**
	 * Print the footer that only shows on paper.
	 */
	public function render_footer(): void {
		if ( ! $this->applies() ) {
			return;
		}
		$post = get_post();
		if ( ! $post instanceof WP_Post ) {
			return;
		}
		$site = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		$host = (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		// The clean permalink, never the URL the reader arrived on, so a gift
		// or staff link token is never printed.
		$url = (string) get_permalink( $post );
		?>
		<div class="ppaccess-print-footer" data-ppaccess-print-footer hidden>
			<p class="ppaccess-print-locked-note">
				<?php
				printf(
					/* translators: 1: site name, 2: site domain */
					esc_html__( 'Subscribe to read the full story at %1$s (%2$s).', 'paywallproject' ),
					esc_html( '' !== $site ? $site : $host ),
					esc_html( $host )
				);
				?>
			</p>
			<p class="ppaccess-print-source"><strong><?php echo esc_html( '' !== $site ? $site : $host ); ?></strong></p>
			<p class="ppaccess-print-url"><?php echo esc_html( $url ); ?></p>
			<p class="ppaccess-print-date">
				<?php
				printf(
					/* translators: %s: date the article was printed */
					esc_html__( 'Printed %s', 'paywallproject' ),
					'<span data-ppaccess-print-date>' . esc_html( (string) wp_date( (string) get_option( 'date_format', 'F j, Y' ), time() ) ) . '</span>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The date is escaped; the span is fixed markup.
				);
				?>
			</p>
		</div>
		<?php
	}
}
