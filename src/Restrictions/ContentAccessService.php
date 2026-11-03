<?php
/**
 * Per-post access settings, as the visibility metabox saves them.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Restrictions;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are escaped at REST/admin output boundaries.

use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Support\Capabilities;
use PaywallProjectAccess\Support\OperationException;
use PaywallProjectAccess\Support\SettingsService;
use WP_Post;

/**
 * Writes a post's paywall visibility, allowed levels, free sign-up opt-out,
 * and lead-in override.
 *
 * @package PaywallProjectAccess
 */
final class ContentAccessService {

	public const VISIBILITIES = array( 'always_free', 'always_require', 'require_specific_levels' );

	/**
	 * Constructor.
	 *
	 * @param LevelRepository $levels Level repository.
	 */
	public function __construct( private readonly LevelRepository $levels ) {}

	/**
	 * Post types that carry a per-post access setting.
	 *
	 * @return list<string>
	 */
	public static function post_types(): array {
		return array_values( (array) apply_filters( 'ppaccess_visibility_metabox_post_types', array( 'post', 'page' ) ) );
	}

	/**
	 * Whether the current user may change a post's access setting.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function can_edit( int $post_id ): bool {
		return current_user_can( 'edit_post', $post_id ) || current_user_can( Capabilities::MANAGE_CONTENT );
	}

	/**
	 * Store the visibility. An unknown value clears it, so the site rules apply.
	 * Allowed levels are kept only for `require_specific_levels`.
	 *
	 * @param int        $post_id        Post ID.
	 * @param string     $visibility     One of VISIBILITIES, or '' for the site rules.
	 * @param int[]|null $allowed_levels Level IDs, or null when none were given.
	 */
	public function set_visibility( int $post_id, string $visibility, ?array $allowed_levels ): void {
		if ( in_array( $visibility, self::VISIBILITIES, true ) ) {
			update_post_meta( $post_id, '_ppaccess_visibility', $visibility );
		} else {
			delete_post_meta( $post_id, '_ppaccess_visibility' );
		}

		if ( 'require_specific_levels' === $visibility && null !== $allowed_levels ) {
			update_post_meta( $post_id, '_ppaccess_allowed_levels', array_filter( array_map( 'absint', $allowed_levels ) ) );
		} else {
			delete_post_meta( $post_id, '_ppaccess_allowed_levels' );
		}
	}

	/**
	 * Store whether the paywall on this post hides the free sign-up offer.
	 *
	 * @param int  $post_id Post ID.
	 * @param bool $opt_out Hide the offer.
	 */
	public function set_free_signup_opt_out( int $post_id, bool $opt_out ): void {
		if ( $opt_out ) {
			update_post_meta( $post_id, '_ppaccess_no_free_registration', 1 );
		} else {
			delete_post_meta( $post_id, '_ppaccess_no_free_registration' );
		}
	}

	/**
	 * Store the lead-in word count, or clear it so the site default applies.
	 *
	 * @param int      $post_id Post ID.
	 * @param int|null $words   Word count, or null for the site default.
	 */
	public function set_lead_in_words( int $post_id, ?int $words ): void {
		if ( null === $words ) {
			delete_post_meta( $post_id, '_ppaccess_lead_in_words' );
		} else {
			update_post_meta( $post_id, '_ppaccess_lead_in_words', max( 0, $words ) );
		}
	}

	/**
	 * Set a post's visibility for a caller outside the editor, checking what
	 * the metabox's form controls guarantee, then purge the page cache that
	 * saving the post in the editor would have purged.
	 *
	 * @param WP_Post $post       Post.
	 * @param string  $visibility One of VISIBILITIES, or '' for the site rules.
	 * @param int[]   $level_ids  Levels for `require_specific_levels`; empty otherwise.
	 * @throws OperationException When the caller may not edit the post, the post type has no access setting, or the levels do not fit the visibility.
	 */
	public function apply( WP_Post $post, string $visibility, array $level_ids ): void {
		if ( ! self::can_edit( (int) $post->ID ) ) {
			throw new OperationException( 'ppaccess_post_forbidden', __( 'You can’t edit this post, so you can’t change who can read it.', 'paywallproject' ), 403 );
		}
		if ( ! in_array( $post->post_type, self::post_types(), true ) ) {
			throw new OperationException( 'ppaccess_post_type_unsupported', __( 'This post type has no paywall setting of its own. The site rules decide who can read it.', 'paywallproject' ), 400 );
		}
		if ( '' !== $visibility && ! in_array( $visibility, self::VISIBILITIES, true ) ) {
			throw new OperationException( 'ppaccess_invalid_visibility', __( 'Unknown visibility.', 'paywallproject' ), 400 );
		}
		if ( 'require_specific_levels' !== $visibility && array() !== $level_ids ) {
			throw new OperationException( 'ppaccess_levels_not_applicable', __( 'allowed_levels applies only to require_specific_levels.', 'paywallproject' ), 400 );
		}
		foreach ( $level_ids as $level_id ) {
			if ( null === $this->levels->find( $level_id ) ) {
				/* translators: %d: level ID. */
				throw new OperationException( 'ppaccess_level_not_found', sprintf( __( 'No level has ID %d. Find level IDs with list-levels.', 'paywallproject' ), $level_id ), 404 );
			}
		}
		$this->set_visibility( (int) $post->ID, $visibility, array() === $level_ids ? null : array_values( array_unique( $level_ids ) ) );
		clean_post_cache( (int) $post->ID );
		SettingsService::purge_page_cache();
	}
}
