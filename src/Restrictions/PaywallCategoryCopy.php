<?php
/**
 * Category-specific paywall copy overrides.
 *
 * Stores sparse heading/subhead overrides keyed by category term ID.
 * Blank fields inherit the global free-registration / subscribe defaults.
 *
 * Match rule: the first override whose term_id is assigned to the post wins
 * (list order = priority). Posts with no matching override use globals.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Restrictions;

use WP_Post;

/**
 * Sanitize, match, and apply per-category paywall copy.
 *
 * @package PaywallProjectAccess
 */
final class PaywallCategoryCopy {

	public const BOX_FREE      = 'free';
	public const BOX_SUBSCRIBE = 'subscribe';

	/**
	 * Sanitize raw POST/settings rows into a clean list of overrides.
	 *
	 * Drops rows with no term_id. Keeps only free/subscribe heading + subhead.
	 * Dedupes by term_id (first occurrence wins so list order is stable).
	 *
	 * @param array<int|string,mixed> $raw Raw override rows (legacy combined shape).
	 * @return list<array{term_id:int,free:array{heading:string,subhead:string},subscribe:array{heading:string,subhead:string}}>
	 */
	public static function sanitize( array $raw ): array {
		$out  = array();
		$seen = array();

		foreach ( $raw as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$term_id = absint( $row['term_id'] ?? 0 );
			if ( $term_id <= 0 || isset( $seen[ $term_id ] ) ) {
				continue;
			}

			$free      = self::sanitize_box( (array) ( $row[ self::BOX_FREE ] ?? array() ) );
			$subscribe = self::sanitize_box( (array) ( $row[ self::BOX_SUBSCRIBE ] ?? array() ) );
			if ( self::box_is_empty( $free ) && self::box_is_empty( $subscribe ) ) {
				continue;
			}

			$seen[ $term_id ] = true;
			$out[]            = array(
				'term_id'   => $term_id,
				'free'      => $free,
				'subscribe' => $subscribe,
			);
		}

		return $out;
	}

	/**
	 * Merge per-section admin form rows into the stored override list.
	 *
	 * Free-registration and subscribe each submit flat rows:
	 *   [ term_id, heading, subhead ]
	 * Same term_id in both sections is merged into one stored row.
	 * List order: free-section order first, then subscribe-only terms.
	 *
	 * @param array<int|string,mixed> $free_rows      Rows from Free registration section.
	 * @param array<int|string,mixed> $subscribe_rows Rows from Subscribe section.
	 * @return list<array{term_id:int,free:array{heading:string,subhead:string},subscribe:array{heading:string,subhead:string}}>
	 */
	public static function merge_from_sections( array $free_rows, array $subscribe_rows ): array {
		$by_term = array();
		$order   = array();

		foreach ( $free_rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$term_id = absint( $row['term_id'] ?? 0 );
			if ( $term_id <= 0 ) {
				continue;
			}
			if ( ! isset( $by_term[ $term_id ] ) ) {
				$by_term[ $term_id ] = self::empty_row( $term_id );
				$order[]             = $term_id;
			}
			$by_term[ $term_id ]['free'] = self::sanitize_box(
				array(
					'heading' => $row['heading'] ?? '',
					'subhead' => $row['subhead'] ?? '',
				)
			);
		}

		foreach ( $subscribe_rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$term_id = absint( $row['term_id'] ?? 0 );
			if ( $term_id <= 0 ) {
				continue;
			}
			if ( ! isset( $by_term[ $term_id ] ) ) {
				$by_term[ $term_id ] = self::empty_row( $term_id );
				$order[]             = $term_id;
			}
			$by_term[ $term_id ]['subscribe'] = self::sanitize_box(
				array(
					'heading' => $row['heading'] ?? '',
					'subhead' => $row['subhead'] ?? '',
				)
			);
		}

		$out = array();
		foreach ( $order as $term_id ) {
			$row = $by_term[ $term_id ];
			if ( self::box_is_empty( $row['free'] ) && self::box_is_empty( $row['subscribe'] ) ) {
				continue;
			}
			$out[] = $row;
		}

		return $out;
	}

	/**
	 * Rows to show under a single box section (flat term_id + heading + subhead).
	 *
	 * @param list<array<string,mixed>> $overrides Stored overrides.
	 * @param string                    $box       BOX_FREE or BOX_SUBSCRIBE.
	 * @return list<array{term_id:int,heading:string,subhead:string}>
	 */
	public static function rows_for_box( array $overrides, string $box ): array {
		$out = array();
		foreach ( $overrides as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$term_id = (int) ( $row['term_id'] ?? 0 );
			if ( $term_id <= 0 ) {
				continue;
			}
			$fields = self::sanitize_box( (array) ( $row[ $box ] ?? array() ) );
			if ( self::box_is_empty( $fields ) ) {
				continue;
			}
			$out[] = array(
				'term_id' => $term_id,
				'heading' => $fields['heading'],
				'subhead' => $fields['subhead'],
			);
		}
		return $out;
	}

	/**
	 * Find the first override matching any of the given term IDs.
	 *
	 * List order is priority: earlier rows win when a post has multiple
	 * matching categories.
	 *
	 * @param list<array<string,mixed>> $overrides Stored overrides.
	 * @param array<int,int>            $term_ids  Category term IDs on the post.
	 * @return array{term_id:int,free:array{heading:string,subhead:string},subscribe:array{heading:string,subhead:string}}|null
	 */
	public static function match( array $overrides, array $term_ids ): ?array {
		if ( empty( $overrides ) || empty( $term_ids ) ) {
			return null;
		}

		$term_lookup = array();
		foreach ( $term_ids as $id ) {
			$term_lookup[ (int) $id ] = true;
		}

		foreach ( $overrides as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$term_id = (int) ( $row['term_id'] ?? 0 );
			if ( $term_id > 0 && isset( $term_lookup[ $term_id ] ) ) {
				return array(
					'term_id'   => $term_id,
					'free'      => self::sanitize_box( (array) ( $row[ self::BOX_FREE ] ?? array() ) ),
					'subscribe' => self::sanitize_box( (array) ( $row[ self::BOX_SUBSCRIBE ] ?? array() ) ),
				);
			}
		}

		return null;
	}

	/**
	 * Find the override for a post.
	 *
	 * Prefers an override for the primary category (Yoast / Rank Math) when the
	 * post has one and an override exists for it. Otherwise the first matching
	 * row in list order wins.
	 *
	 * @param WP_Post                   $post      Post being gated.
	 * @param list<array<string,mixed>> $overrides Stored overrides.
	 * @return array{term_id:int,free:array{heading:string,subhead:string},subscribe:array{heading:string,subhead:string}}|null
	 */
	public static function match_for_post( WP_Post $post, array $overrides ): ?array {
		if ( empty( $overrides ) ) {
			return null;
		}

		$term_ids = self::category_ids_for_post( $post );
		if ( empty( $term_ids ) ) {
			return null;
		}

		$primary = self::primary_category_id( $post );
		if ( $primary > 0 && in_array( $primary, $term_ids, true ) ) {
			// Prefer an override written for the primary category when present.
			$primary_match = self::match( $overrides, array( $primary ) );
			if ( null !== $primary_match ) {
				return $primary_match;
			}
		}

		return self::match( $overrides, $term_ids );
	}

	/**
	 * Overlay non-empty override fields onto a base copy array.
	 *
	 * Only heading and subhead are overridable for v1.
	 *
	 * @param array{heading:string,subhead:string,cta_label?:string,cta_url?:string,show_login_link?:bool} $base Base copy.
	 * @param array{heading?:string,subhead?:string}                                                       $box  Override box fields.
	 * @return array{heading:string,subhead:string,cta_label?:string,cta_url?:string,show_login_link?:bool}
	 */
	public static function apply_box( array $base, array $box ): array {
		$heading = isset( $box['heading'] ) ? (string) $box['heading'] : '';
		$subhead = isset( $box['subhead'] ) ? (string) $box['subhead'] : '';

		if ( '' !== $heading ) {
			$base['heading'] = $heading;
		}
		if ( '' !== $subhead ) {
			$base['subhead'] = $subhead;
		}

		return $base;
	}

	/**
	 * Category term IDs assigned to the post.
	 *
	 * @param WP_Post $post Post.
	 * @return list<int>
	 */
	public static function category_ids_for_post( WP_Post $post ): array {
		$terms = get_the_terms( $post, 'category' );
		if ( ! is_array( $terms ) || empty( $terms ) ) {
			return array();
		}

		$ids = array();
		foreach ( $terms as $term ) {
			if ( is_object( $term ) && isset( $term->term_id ) ) {
				$ids[] = (int) $term->term_id;
			}
		}

		return array_values( array_unique( array_filter( $ids ) ) );
	}

	/**
	 * Best-effort primary category ID (Yoast / Rank Math), or 0.
	 *
	 * @param WP_Post $post Post.
	 * @return int
	 */
	public static function primary_category_id( WP_Post $post ): int {
		$yoast = (int) get_post_meta( $post->ID, '_yoast_wpseo_primary_category', true );
		if ( $yoast > 0 ) {
			return $yoast;
		}

		$rank_math = (int) get_post_meta( $post->ID, 'rank_math_primary_category', true );
		if ( $rank_math > 0 ) {
			return $rank_math;
		}

		return 0;
	}

	/**
	 * Sanitize a free/subscribe box field group.
	 *
	 * @param array<string,mixed> $box Raw box fields.
	 * @return array{heading:string,subhead:string}
	 */
	private static function sanitize_box( array $box ): array {
		return array(
			'heading' => sanitize_text_field( (string) ( $box['heading'] ?? '' ) ),
			'subhead' => sanitize_textarea_field( (string) ( $box['subhead'] ?? '' ) ),
		);
	}

	/**
	 * Empty stored override row.
	 *
	 * @param int $term_id Category term ID.
	 * @return array{term_id:int,free:array{heading:string,subhead:string},subscribe:array{heading:string,subhead:string}}
	 */
	private static function empty_row( int $term_id ): array {
		return array(
			'term_id'   => $term_id,
			'free'      => array(
				'heading' => '',
				'subhead' => '',
			),
			'subscribe' => array(
				'heading' => '',
				'subhead' => '',
			),
		);
	}

	/**
	 * Whether a box has no customized fields.
	 *
	 * @param array{heading:string,subhead:string} $box Box fields.
	 * @return bool
	 */
	private static function box_is_empty( array $box ): bool {
		return '' === $box['heading'] && '' === $box['subhead'];
	}
}
