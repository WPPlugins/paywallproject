<?php
/**
 * ArticleGiftScope — which articles a level's subscribers may gift.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\ArticleGifts;

use PaywallProjectAccess\Domain\Level;
use WP_Term;

/**
 * Decides whether a post falls inside a level's gift scope.
 *
 * A level gifts every article by default. A publisher can limit that to
 * "only these categories", or to "all except these categories". The rules,
 * in one place:
 *
 * - A selected category covers its subcategories, at any depth.
 * - Only: a post can be gifted when any of its categories is covered. A post
 *   with no category cannot be gifted.
 * - Except: a post cannot be gifted when any of its categories is covered.
 *   A post with no category can be gifted, and so can a post type that has
 *   no categories at all. With nothing excluded it means the same as All.
 * - A selected category that has since been deleted matches nothing.
 *
 * The scope only decides whether a new link can be made. Links already sent
 * keep working until they expire: the sender spent a gift on a promise to the
 * reader, and the 72-hour expiry bounds how long that promise lasts.
 *
 * @package PaywallProjectAccess\ArticleGifts
 */
final class ArticleGiftScope {

	public const ALL    = 'all';
	public const ONLY   = 'only';
	public const EXCEPT = 'except';

	public const SCOPES = array( self::ALL, self::ONLY, self::EXCEPT );

	/** The taxonomy a gift scope selects from. */
	public const TAXONOMY = 'category';

	/**
	 * Whether a level's gift scope lets its subscribers gift this post.
	 *
	 * @param Level $level   Gifting level.
	 * @param int   $post_id Post id.
	 * @return bool
	 */
	public static function allows( Level $level, int $post_id ): bool {
		$scope = self::sanitize_scope( $level->article_gifts_scope );
		if ( self::ALL === $scope ) {
			return true;
		}

		$terms = get_the_terms( $post_id, self::TAXONOMY );
		if ( ! is_array( $terms ) || array() === $terms ) {
			// Nothing to match: no category is picked, and none is excluded.
			return self::EXCEPT === $scope;
		}

		$selected = array_flip( array_map( 'intval', $level->article_gifts_terms ) );
		$covered  = false;
		foreach ( $terms as $term ) {
			if ( self::covers( (int) $term->term_id, $selected ) ) {
				$covered = true;
				break;
			}
		}
		return self::ONLY === $scope ? $covered : ! $covered;
	}

	/**
	 * Normalise a stored or submitted scope, falling back to "all".
	 *
	 * @param mixed $value Raw value.
	 * @return string One of SCOPES.
	 */
	public static function sanitize_scope( mixed $value ): string {
		$value = is_string( $value ) ? sanitize_key( $value ) : '';
		return in_array( $value, self::SCOPES, true ) ? $value : self::ALL;
	}

	/**
	 * Keep only the ids of categories that exist, de-duplicated and in order.
	 * An id is a positive integer or a string of digits; anything else ("1e1",
	 * 10.9) is dropped rather than rounded to some other category.
	 *
	 * @param mixed $value Raw list of term ids.
	 * @return list<int>
	 */
	public static function sanitize_categories( mixed $value ): array {
		$out = array();
		foreach ( is_array( $value ) ? $value : array() as $raw ) {
			$id = is_int( $raw ) || ( is_string( $raw ) && ctype_digit( $raw ) ) ? (int) $raw : 0;
			if ( $id <= 0 || isset( $out[ $id ] ) ) {
				continue;
			}
			if ( get_term( $id, self::TAXONOMY ) instanceof WP_Term ) {
				$out[ $id ] = $id;
			}
		}
		return array_values( $out );
	}

	/**
	 * Whether a term, or any of its ancestors, is selected.
	 *
	 * @param int                   $term_id  Term id.
	 * @param array<int,int|string> $selected Selected term ids as keys.
	 * @return bool
	 */
	private static function covers( int $term_id, array $selected ): bool {
		// Visited ids stop a corrupt parent loop; a real chain of any depth
		// is walked to the top.
		$seen = array();
		while ( $term_id > 0 && ! isset( $seen[ $term_id ] ) ) {
			if ( isset( $selected[ $term_id ] ) ) {
				return true;
			}
			$seen[ $term_id ] = true;
			$term             = get_term( $term_id, self::TAXONOMY );
			$term_id          = $term instanceof WP_Term ? (int) $term->parent : 0;
		}
		return false;
	}
}
