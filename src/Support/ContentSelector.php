<?php
/**
 * The article-container selectors the paywall resolver hides and fills.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Support;

/**
 * Resolves the `js_post_container` and `js_page_container` settings.
 *
 * The stock selector used to be `article .entry-content`, which classic themes
 * match but block themes do not: Twenty Twenty-Five and other block themes
 * render the story in a `.wp-block-post-content` that is not inside an
 * `<article>`. On those themes the resolver found no container, so a reader
 * opening a staff share or gift link saw only the teaser. Saving any settings
 * tab stores the default explicitly, so changing the descriptor default alone
 * would not reach existing sites; a stored value that is exactly the old stock
 * selector is therefore read as the new one. A selector an admin typed is
 * left alone.
 *
 * @package PaywallProjectAccess
 */
final class ContentSelector {

	/**
	 * The stock selector before block themes were covered.
	 */
	public const LEGACY_DEFAULT = 'article .entry-content';

	/**
	 * The stock selector: classic themes' entry content, or the block theme
	 * post content block.
	 */
	public const DEFAULT = 'article .entry-content, .wp-block-post-content';

	/**
	 * The selector to use for a stored setting value.
	 *
	 * @param string $stored The stored `js_post_container` or `js_page_container` value.
	 */
	public static function resolve( string $stored ): string {
		$stored = trim( $stored );
		if ( '' === $stored || self::LEGACY_DEFAULT === $stored ) {
			return self::DEFAULT;
		}
		return $stored;
	}
}
