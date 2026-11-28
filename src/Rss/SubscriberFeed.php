<?php
/**
 * Authenticated RSS feed for paying subscribers.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Rss;

// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Public feed URL params (user id + secret token), not a form submission; verified via hash_equals() below.

use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Restrictions\RestrictionEngine;
use PaywallProjectAccess\Support\Settings;
use WP_Post;
use WP_Query;

/**
 * Registers a custom "ppaccess-subscriber" feed. When requested with a valid
 * `user`/`key` pair belonging to a user access_for() allows, it renders full
 * paywalled content (by authenticating as that user before WordPress's own
 * feed template runs, so RestrictionEngine's feed filters see an active
 * subscriber and allow the content through); otherwise it renders the same
 * gated output as the site's default feed. The item list itself is also
 * pared down to only posts the current viewer can actually access — a
 * subscriber whose level only grants specific categories/levels should not
 * see other restricted posts listed at all, even with their body gated.
 *
 * @package PaywallProjectAccess\Rss
 */
final class SubscriberFeed {

	/** Feed slug registered via add_feed(). */
	public const FEED_NAME = 'ppaccess-subscriber';

	/** Byte length of a newly generated token (192 bits). */
	private const TOKEN_BYTES = 24;

	/**
	 * Constructor.
	 *
	 * @param Settings          $settings    Plugin settings.
	 * @param RestrictionEngine $restrictions Restriction engine (shared decision logic).
	 */
	public function __construct(
		private readonly Settings $settings,
		private readonly RestrictionEngine $restrictions
	) {}

	/**
	 * Whether this user may have the feed.
	 *
	 * @param int $user_id User ID.
	 * @return FeedAccess
	 */
	public function access_for( int $user_id ): FeedAccess {
		$subscriber = Subscriber::for_user( $user_id );
		return FeedAccess::decide(
			(bool) $this->settings->get( 'rss_feed_enabled', 0 ),
			$this->selected_only(),
			$this->is_granted( $user_id ),
			null !== $subscriber && $subscriber->is_active()
		);
	}

	/**
	 * Whether only subscribers an admin granted get the feed.
	 *
	 * @return bool
	 */
	public function selected_only(): bool {
		return 'selected' === $this->settings->get( 'rss_feed_audience', 'subscribers' );
	}

	/**
	 * Whether an admin granted this user the feed.
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public function is_granted( int $user_id ): bool {
		return '1' === (string) get_user_meta( $user_id, Subscriber::META_RSS_GRANTED, true );
	}

	/**
	 * Grant a user the feed.
	 *
	 * @param int $user_id User ID.
	 */
	public function grant( int $user_id ): void {
		update_user_meta( $user_id, Subscriber::META_RSS_GRANTED, '1' );
	}

	/**
	 * Take the feed away from a user.
	 *
	 * @param int $user_id User ID.
	 */
	public function revoke( int $user_id ): void {
		delete_user_meta( $user_id, Subscriber::META_RSS_GRANTED );
		delete_user_meta( $user_id, Subscriber::META_RSS_TOKEN );
	}

	/**
	 * Users an admin granted the feed.
	 *
	 * @return list<int>
	 */
	public function granted_user_ids(): array {
		$ids = get_users(
			array(
				'meta_key'   => Subscriber::META_RSS_GRANTED, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Admin-only list of a handful of users.
				'meta_value' => '1', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Admin-only list of a handful of users.
				'fields'     => 'ID',
			)
		);
		return array_values( array_map( 'intval', $ids ) );
	}

	/**
	 * Register WordPress hooks.
	 */
	public function register(): void {
		// Must authenticate on 'init' — the feed's main query (and the
		// the_posts filter below) runs during wp() before do_feed() ever
		// invokes render_feed(), so setting the current user there would be
		// too late to affect which posts the query returns.
		add_action( 'init', array( $this, 'register_feed' ) );
		add_action( 'init', array( $this, 'maybe_authenticate' ) );
		add_filter( 'the_posts', array( $this, 'filter_feed_posts' ), 10, 2 );
	}

	/**
	 * Register the custom feed type. Must run on/before 'init'.
	 */
	public function register_feed(): void {
		add_feed( self::FEED_NAME, array( $this, 'render_feed' ) );
	}

	/**
	 * Authenticate the user/key pair from the query string, before the main
	 * query runs, and set the current user for the rest of the request if
	 * valid. See register()'s note on why this can't happen in render_feed().
	 */
	public function maybe_authenticate(): void {
		if ( ! isset( $_GET['feed'] ) || self::FEED_NAME !== sanitize_key( wp_unslash( (string) $_GET['feed'] ) ) ) {
			return;
		}
		$user_id = $this->authenticate_from_request();
		if ( $user_id > 0 ) {
			wp_set_current_user( $user_id );
		}
	}

	/**
	 * Pare the feed's post list down to only posts the current viewer can
	 * actually access, so a subscriber whose level only grants specific
	 * categories/levels sees a curated feed rather than every recent post
	 * with just the body gated. Only applies to this custom feed's main
	 * query — the site's default /feed/ keeps listing every post (with
	 * restricted bodies still gated by RestrictionEngine's feed filters).
	 *
	 * @param mixed $posts Matched posts (core passes an array of WP_Post).
	 * @param mixed $query The query that produced them (core passes a WP_Query).
	 * @return mixed Filtered posts.
	 */
	public function filter_feed_posts( mixed $posts, mixed $query = null ): mixed {
		if ( ! is_array( $posts ) || ! $query instanceof WP_Query || ! $query->is_main_query() || self::FEED_NAME !== $query->get( 'feed' ) ) {
			return $posts;
		}
		return array_values( array_filter( $posts, array( $this, 'post_is_allowed' ) ) );
	}

	/**
	 * Whether a post should appear in the feed's item list at all. Only a
	 * hard block excludes it (wrong level/category, past-due, etc.) —
	 * deferred/metered posts stay in the list. Deliberately uses
	 * decide_server_side() rather than decide_final()/resolve_meter_once():
	 * resolving the meter here would spend the reader's metered views just
	 * from their feed reader polling, before they've read anything. Body-level
	 * gating for those posts is unaffected — filter_content_feed()/
	 * filter_excerpt_feed() still resolve and spend the meter once, per post,
	 * when rendering it.
	 *
	 * @param WP_Post $post Post to check.
	 * @return bool
	 */
	private function post_is_allowed( WP_Post $post ): bool {
		return 'block' !== $this->restrictions->decide_server_side( $post )['action'];
	}

	/**
	 * Return a user's feed token, lazily generating one if it doesn't exist yet.
	 *
	 * @param int $user_id User ID.
	 * @return string Token.
	 */
	public function token_for_user( int $user_id ): string {
		$token = (string) get_user_meta( $user_id, Subscriber::META_RSS_TOKEN, true );
		if ( '' !== $token ) {
			return $token;
		}
		return $this->regenerate_for_user( $user_id );
	}

	/**
	 * Generate and store a new feed token for a user, invalidating the old one.
	 *
	 * @param int $user_id User ID.
	 * @return string New token.
	 */
	public function regenerate_for_user( int $user_id ): string {
		$token = bin2hex( random_bytes( self::TOKEN_BYTES ) );
		update_user_meta( $user_id, Subscriber::META_RSS_TOKEN, $token );
		return $token;
	}

	/**
	 * Build a user's personal feed URL.
	 *
	 * @param int $user_id User ID.
	 * @return string Feed URL.
	 */
	public function feed_url_for_user( int $user_id ): string {
		return add_query_arg(
			array(
				'feed' => self::FEED_NAME,
				'user' => $user_id,
				'key'  => $this->token_for_user( $user_id ),
			),
			home_url( '/' )
		);
	}

	/**
	 * Render the custom feed. By the time this runs, maybe_authenticate()
	 * (hooked on 'init') has already set the current user if the request's
	 * user/key pair was valid — so this just defers to WordPress's own RSS2
	 * feed template, which picks up the already-authenticated context.
	 */
	public function render_feed(): void {
		add_action( 'rss2_ns', array( $this, 'print_media_namespace' ) );
		add_action( 'rss2_item', array( $this, 'print_featured_image' ) );
		load_template( ABSPATH . WPINC . '/feed-rss2.php' );
	}

	/**
	 * Declare the Media RSS namespace on the feed's root element.
	 */
	public function print_media_namespace(): void {
		echo "xmlns:media=\"http://search.yahoo.com/mrss/\"\n";
	}

	/**
	 * Print the current item's featured image as a Media RSS tag, where
	 * aggregators look for an article's lead image.
	 */
	public function print_featured_image(): void {
		$image_id = (int) get_post_thumbnail_id();
		if ( $image_id <= 0 ) {
			return;
		}
		$image = wp_get_attachment_image_src( $image_id, 'full' );
		if ( ! is_array( $image ) ) {
			return;
		}
		printf(
			"<media:content url=\"%s\" medium=\"image\" type=\"%s\" width=\"%d\" height=\"%d\" />\n",
			esc_url( (string) $image[0] ),
			esc_attr( (string) get_post_mime_type( $image_id ) ),
			(int) $image[1],
			(int) $image[2]
		);
	}

	/**
	 * Resolve the `user`/`key` query-string pair to an allowed user ID, or 0.
	 *
	 * @return int Authenticated user ID, or 0.
	 */
	public function authenticate_from_request(): int {
		$user_id = isset( $_GET['user'] ) ? absint( wp_unslash( $_GET['user'] ) ) : 0;
		$key     = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['key'] ) ) : '';
		if ( $user_id <= 0 || '' === $key ) {
			return 0;
		}
		$stored = (string) get_user_meta( $user_id, Subscriber::META_RSS_TOKEN, true );
		if ( '' === $stored || ! hash_equals( $stored, $key ) ) {
			return 0;
		}
		return $this->access_for( $user_id )->allowed() ? $user_id : 0;
	}
}
