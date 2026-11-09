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
 * `user`/`key` pair belonging to an active subscriber, it renders full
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
	 * Whether the feature is turned on in settings.
	 *
	 * @return bool
	 */
	public function is_enabled(): bool {
		return (bool) $this->settings->get( 'rss_feed_enabled', 0 );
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
		load_template( ABSPATH . WPINC . '/feed-rss2.php' );
	}

	/**
	 * Resolve the `user`/`key` query-string pair to an authenticated,
	 * active-subscriber user ID, or 0 if the pair is missing, malformed,
	 * doesn't match the stored token, or belongs to an inactive subscriber.
	 *
	 * @return int Authenticated user ID, or 0.
	 */
	public function authenticate_from_request(): int {
		if ( ! $this->is_enabled() ) {
			return 0;
		}
		$user_id = isset( $_GET['user'] ) ? absint( wp_unslash( $_GET['user'] ) ) : 0;
		$key     = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['key'] ) ) : '';
		if ( $user_id <= 0 || '' === $key ) {
			return 0;
		}
		$stored = (string) get_user_meta( $user_id, Subscriber::META_RSS_TOKEN, true );
		if ( '' === $stored || ! hash_equals( $stored, $key ) ) {
			return 0;
		}
		$subscriber = Subscriber::for_user( $user_id );
		if ( ! $subscriber || ! $subscriber->is_active() ) {
			return 0;
		}
		return $user_id;
	}
}
