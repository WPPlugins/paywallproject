<?php
/**
 * "Gift this article" affordance on single posts.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Frontend;

use PaywallProjectAccess\ArticleGifts\ArticleGiftService;
use PaywallProjectAccess\Restrictions\RestrictionEngine;
use PaywallProjectAccess\Support\HookArgs;
use PaywallProjectAccess\Support\ScriptTranslations;
use PaywallProjectAccess\Support\Settings;
use WP_Post;

/**
 * Renders the in-article gift control for eligible subscribers.
 *
 * The article is where gifting actually happens — someone reads something good
 * and shares it in the moment — so the control lives next to the story. The
 * account page only reports on gifts already sent.
 *
 * @package PaywallProjectAccess\Frontend
 */
final class ArticleGiftUi {

	/** Settings that hold the plugin's own page ids, where no share control belongs. */
	public const PLUGIN_PAGE_SETTINGS = array(
		'page_for_account',
		'page_for_subscribe',
		'page_for_login',
		'page_for_terms',
		'page_for_gift_subscriptions',
		'page_for_gift_redemptions',
	);

	/**
	 * Posts already decorated in this request, so the control is never printed
	 * twice when the_content runs more than once.
	 *
	 * @var array<int,bool>
	 */
	private array $rendered = array();

	/**
	 * Per-request memo of the eligibility decision, keyed by post id.
	 *
	 * The should_render() check runs twice on every subscriber's article view — once
	 * when deciding whether to enqueue the script, once when rendering — and the
	 * checks behind it read post meta, plugin settings and possibly the term
	 * cache. The answer cannot change within a request.
	 *
	 * @var array<int,bool>
	 */
	private array $eligible = array();

	/**
	 * Constructor.
	 *
	 * @param ArticleGiftService $gifts        Gift service.
	 * @param RestrictionEngine  $restrictions Restriction engine, for scope checks.
	 * @param Settings           $settings     Plugin settings.
	 */
	public function __construct(
		private readonly ArticleGiftService $gifts,
		private readonly RestrictionEngine $restrictions,
		private readonly Settings $settings
	) {}

	/**
	 * Register WordPress hooks.
	 */
	public function register(): void {
		add_shortcode( 'ppaccess_gift_article', array( $this, 'shortcode' ) );
		// Priority 25 runs after RestrictionEngine::filter_content (20), so the
		// control is prepended to whatever the reader is actually allowed to see.
		add_filter( 'the_content', array( $this, 'prepend_to_content' ), 25 );
		add_action( 'wp_enqueue_scripts', array( $this, 'maybe_enqueue' ) );
	}

	/**
	 * Prepend the gift control to a single post's content.
	 *
	 * @param mixed $content Post content (core passes a string).
	 * @return string Content, with the control prepended when applicable.
	 */
	public function prepend_to_content( mixed $content ): string {
		$content = HookArgs::string( $content );
		if ( ! is_singular() || ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}
		$post = get_post();
		if ( ! $post instanceof WP_Post || isset( $this->rendered[ (int) $post->ID ] ) ) {
			return $content;
		}
		$control = $this->render( $post );
		if ( '' === $control ) {
			return $content;
		}
		$this->rendered[ (int) $post->ID ] = true;
		return $control . $content;
	}

	/**
	 * Shortcode handler for placing the control manually in a template or post.
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string HTML.
	 */
	public function shortcode( array $atts = array() ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- required by WP shortcode callback signature.
		$post = get_post();
		if ( ! $post instanceof WP_Post ) {
			return '';
		}
		$html = $this->render( $post );
		if ( '' !== $html ) {
			$this->rendered[ (int) $post->ID ] = true;
		}
		return $html;
	}

	/**
	 * Enqueue the gift script when the control will actually be shown.
	 */
	public function maybe_enqueue(): void {
		if ( ! is_singular() ) {
			return;
		}
		$post = get_post();
		if ( ! $post instanceof WP_Post || ! $this->should_render( $post ) ) {
			return;
		}
		wp_enqueue_script(
			'ppaccess-article-gifts',
			PPACCESS_PLUGIN_URL . 'assets/frontend/js/article-gifts.js',
			array( 'wp-i18n', 'ppaccess-frontend' ),
			PPACCESS_VERSION,
			true
		);
		ScriptTranslations::attach( 'ppaccess-article-gifts' );
	}

	/**
	 * Whether the current user may be offered a gift control for this post.
	 *
	 * @param WP_Post $post Post being viewed.
	 * @return bool
	 */
	private function should_render( WP_Post $post ): bool {
		$post_id = (int) $post->ID;
		if ( ! isset( $this->eligible[ $post_id ] ) ) {
			$this->eligible[ $post_id ] = $this->decide_should_render( $post );
		}
		return $this->eligible[ $post_id ];
	}

	/**
	 * Work out whether the gift control applies, ignoring the memo.
	 *
	 * @param WP_Post $post Post being viewed.
	 * @return bool
	 */
	private function decide_should_render( WP_Post $post ): bool {
		// Cheapest and most selective check first: this runs on every singular
		// view, and almost all of them are anonymous readers, for whom this
		// returns false without touching the database or the term cache.
		if ( ! $this->gifts->can_gift( get_current_user_id() ) ) {
			return false;
		}
		if ( 'publish' !== $post->post_status ) {
			return false;
		}
		// Only offer a gift where there is something to unlock. is_singular() is
		// true for ordinary pages too, so without this the control turned up on
		// My Account and every other page the paywall never touches.
		if ( ! $this->restrictions->post_is_in_scope( $post ) ) {
			return false;
		}
		// The reader's level may only gift some categories.
		if ( ! $this->gifts->can_gift_post( get_current_user_id(), (int) $post->ID ) ) {
			return false;
		}
		// The plugin's own pages can be inside the paywall's scope on sites that
		// gate pages, but gifting My Account or the subscribe form is nonsense.
		return ! $this->is_plugin_page( (int) $post->ID );
	}

	/**
	 * Whether a post id is one of the plugin's own configured pages.
	 *
	 * @param int $post_id Post id.
	 * @return bool
	 */
	private function is_plugin_page( int $post_id ): bool {
		foreach ( self::PLUGIN_PAGE_SETTINGS as $setting ) {
			if ( $post_id === (int) $this->settings->get( $setting, 0 ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Render the gift control.
	 *
	 * @param WP_Post $post Post being viewed.
	 * @return string HTML, or an empty string when the control does not apply.
	 */
	private function render( WP_Post $post ): string {
		if ( ! $this->should_render( $post ) ) {
			return '';
		}
		$quota     = $this->gifts->quota( get_current_user_id() );
		$remaining = (int) $quota['remaining'];

		ob_start();
		try {
			?>
		<div class="ppaccess-agift" data-ppaccess-agift-root data-post-id="<?php echo esc_attr( (string) $post->ID ); ?>">
			<div class="ppaccess-agift-bar">
				<button type="button" class="ppaccess-button ppaccess-button--secondary ppaccess-agift-trigger" data-ppaccess-agift-open <?php disabled( 0, $remaining ); ?>>
					<?php // Explicit width/height so the icon stays 18px even if a theme's stylesheet outranks ours. ?>
					<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 12v9H4v-9"/><path d="M2 7h20v5H2z"/><path d="M12 21V7"/><path d="M12 7H7.5a2.5 2.5 0 0 1 0-5C11 2 12 7 12 7z"/><path d="M12 7h4.5a2.5 2.5 0 0 0 0-5C13 2 12 7 12 7z"/></svg>
					<span><?php esc_html_e( 'Gift this article', 'paywallproject' ); ?></span>
				</button>
				<span class="ppaccess-agift-quota">
					<?php
					if ( $remaining > 0 ) {
						printf(
							/* translators: 1: gifts remaining, 2: monthly gift allowance */
							esc_html__( '%1$d of %2$d gifts left this month', 'paywallproject' ),
							(int) $remaining,
							(int) $quota['quota']
						);
					} else {
						esc_html_e( 'No gifts left this month', 'paywallproject' );
					}
					?>
				</span>
			</div>
			<div class="ppaccess-agift-panel" data-ppaccess-agift-panel hidden>
				<p class="ppaccess-agift-help"><?php esc_html_e( 'Creates a link that unlocks this article for one person, once. It expires in 72 hours. To share with several people, send each of them their own gift.', 'paywallproject' ); ?></p>
				<div class="ppaccess-agift-form">
					<label class="ppaccess-agift-label" for="ppaccess-agift-email-<?php echo esc_attr( (string) $post->ID ); ?>"><?php esc_html_e( 'Send to (optional)', 'paywallproject' ); ?></label>
					<input id="ppaccess-agift-email-<?php echo esc_attr( (string) $post->ID ); ?>" type="email" class="ppaccess-input" data-ppaccess-agift-email placeholder="<?php esc_attr_e( 'friend@example.com', 'paywallproject' ); ?>" autocomplete="off">
					<button type="button" class="ppaccess-button" data-ppaccess-agift-create><?php esc_html_e( 'Create gift link', 'paywallproject' ); ?></button>
				</div>
				<div class="ppaccess-agift-result" data-ppaccess-agift-result hidden>
					<label class="ppaccess-agift-label" for="ppaccess-agift-url-<?php echo esc_attr( (string) $post->ID ); ?>"><?php esc_html_e( 'Your gift link', 'paywallproject' ); ?></label>
					<div class="ppaccess-agift-link-row">
						<input id="ppaccess-agift-url-<?php echo esc_attr( (string) $post->ID ); ?>" type="text" class="ppaccess-input" data-ppaccess-agift-url readonly>
						<button type="button" class="ppaccess-button ppaccess-button--secondary" data-ppaccess-agift-copy><?php esc_html_e( 'Copy', 'paywallproject' ); ?></button>
					</div>
				</div>
				<div class="ppaccess-agift-message" data-ppaccess-agift-message role="status" aria-live="polite"></div>
			</div>
		</div>
			<?php
		} finally {
			$html = (string) ob_get_clean();
		}
		return $html;
	}
}
