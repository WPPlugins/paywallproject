<?php
/**
 * Records when a subscriber was last reading.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Insights;

use PaywallProjectAccess\Domain\Subscriber;
use WP_Post;

/**
 * Stamps a last-seen date on active subscribers as they read.
 *
 * Nothing else in the plugin knows whether a paying subscriber is still
 * showing up. Paywall displays only exist for people who were *blocked*, and a
 * subscriber with access is never blocked — so the busiest reader on the site
 * leaves no trace at all. That makes "who is going quiet before they cancel"
 * unanswerable without recording something, which is what this does.
 *
 * One user-meta write per subscriber per day: the stamp is skipped outright if
 * today's date is already stored, so a reader working through ten articles
 * costs a single write.
 *
 * @package PaywallProjectAccess\Insights
 */
final class SubscriberActivity {

	/** User meta: GMT datetime the subscriber was last seen reading. */
	public const META_LAST_SEEN = '_ppaccess_last_seen';

	/** Option: GMT datetime this tracking first ran on the site. */
	public const OPTION_SINCE = 'ppaccess_activity_tracking_since';

	/**
	 * Constructor.
	 *
	 * @param ReadingHistoryRepository|null $history Article view log.
	 */
	public function __construct( private readonly ?ReadingHistoryRepository $history = null ) {}

	/**
	 * Register WordPress hooks.
	 */
	public function register(): void {
		add_action( 'template_redirect', array( $this, 'maybe_record_activity' ) );
	}

	/**
	 * Stamp the current subscriber as seen today, at most once per day.
	 */
	public function maybe_record_activity(): void {
		if ( is_admin() || ! is_singular() ) {
			return;
		}
		$user_id = get_current_user_id();
		if ( $user_id <= 0 ) {
			return;
		}
		$subscriber = Subscriber::for_user( $user_id );
		if ( ! $subscriber || ! $subscriber->is_active() ) {
			return;
		}

		// The per-article log is written first and on every view, because which
		// stories someone opened is the point of it. Its unique key collapses
		// repeat views of the same story on the same day, so this stays one
		// write per article per day rather than one per page load.
		// Off unless a site has switched it on: this is the one part of the
		// plugin that records what named people read, rather than counting
		// anonymous events, so it does not start on its own with an update.
		if ( $this->history && $this->history->is_enabled() ) {
			$post = get_post();
			if ( $post instanceof WP_Post ) {
				$this->history->record_view( $user_id, (int) $post->ID, self::session_hash( $user_id ) );
			}
		}

		$last = (string) get_user_meta( $user_id, self::META_LAST_SEEN, true );
		if ( str_starts_with( $last, gmdate( 'Y-m-d' ) ) ) {
			return;
		}

		update_user_meta( $user_id, self::META_LAST_SEEN, gmdate( 'Y-m-d H:i:s' ) );
		self::ensure_tracking_started();
	}

	/**
	 * Coarse session identifier, matching how paywall displays are stamped.
	 *
	 * @param int $user_id Subscriber user id.
	 * @return string Hex digest.
	 */
	private static function session_hash( int $user_id ): string {
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Server values, hashed immediately and never output.
		return substr(
			hash(
				'sha256',
				\PaywallProjectAccess\Support\Request::remote_ip() . $user_id . \PaywallProjectAccess\Support\Request::user_agent()
			),
			0,
			64
		);
		// phpcs:enable
	}

	/**
	 * Record when this tracking began, once.
	 *
	 * A subscriber with no stamp has not been seen since tracking started, which
	 * only means "quiet" once tracking has been running longer than the quiet
	 * threshold. Without this the first page load after deploying would report
	 * every subscriber on the site as having gone silent.
	 *
	 * @return void
	 */
	public static function ensure_tracking_started(): void {
		if ( '' === (string) get_option( self::OPTION_SINCE, '' ) ) {
			add_option( self::OPTION_SINCE, gmdate( 'Y-m-d H:i:s' ), '', 'yes' );
		}
	}

	/**
	 * How long this tracking has been running, in whole days.
	 *
	 * @param int|null $now Timestamp to measure against.
	 * @return int Days, or 0 when tracking has not started.
	 */
	public static function days_tracked( ?int $now = null ): int {
		$since = (string) get_option( self::OPTION_SINCE, '' );
		if ( '' === $since ) {
			return 0;
		}
		$started = strtotime( $since . ' UTC' );
		if ( ! is_int( $started ) ) {
			return 0;
		}
		return (int) floor( ( ( $now ?? time() ) - $started ) / DAY_IN_SECONDS );
	}
}
