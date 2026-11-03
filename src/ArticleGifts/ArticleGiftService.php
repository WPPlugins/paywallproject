<?php
/**
 * ArticleGiftService — the send side of gift links.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\ArticleGifts;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are escaped at REST/admin output boundaries.

use PaywallProjectAccess\Domain\Level;
use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Emails\EmailService;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Support\Logger;
use PaywallProjectAccess\Support\OperationException;
use DateTimeImmutable;
use DateTimeZone;
use WP_Post;

/**
 * Creating, quota-checking, and revoking single-article gift links.
 *
 * The monthly quota is the only lever bounding how far a subscriber's
 * generosity reaches: a link itself is worth exactly one read, so sharing an
 * article with a group of ten costs ten gifts, not one.
 *
 * @package PaywallProjectAccess\ArticleGifts
 */
final class ArticleGiftService {

	/** How long a gift link stays openable, in hours. */
	public const EXPIRY_HOURS = 72;

	/**
	 * User meta: GMT datetime the subscriber's gift count restarts from. An
	 * admin "reset" writes now() here, which simply moves the counting floor
	 * forward instead of deleting the gifts already sent.
	 */
	public const META_RESET_AT = '_ppaccess_article_gift_reset_at';

	/**
	 * User meta: one-month bonus allowance, stored as
	 * array( 'month' => 'YYYY-MM', 'extra' => int ). Keyed by month so the
	 * grant lapses on its own when the calendar rolls over.
	 */
	public const META_BONUS = '_ppaccess_article_gift_bonus';

	/** Rows shown in the subscriber's gift history. */
	private const HISTORY_LIMIT = 20;

	/**
	 * Per-request memo of resolved gifting levels, keyed by user id. The
	 * article control asks whether the reader can gift several times per page
	 * (enqueue, content filter, render), and each miss costs a level lookup.
	 *
	 * @var array<int,Level|null>
	 */
	private array $level_cache = array();

	/**
	 * Constructor.
	 *
	 * @param ArticleGiftRepository $gifts  Gift repository.
	 * @param LevelRepository       $levels Level repository.
	 * @param EmailService          $emails Email service.
	 * @param Logger                $logger Logger.
	 */
	public function __construct(
		private readonly ArticleGiftRepository $gifts,
		private readonly LevelRepository $levels,
		private readonly EmailService $emails,
		private readonly Logger $logger
	) {}

	/**
	 * The gifting level for a user, or null when they cannot gift at all.
	 *
	 * Gifting is a paid-subscriber perk: the subscription must be currently
	 * active and the level must have gifting switched on with a positive quota.
	 *
	 * @param int $user_id User id.
	 * @return Level|null Level granting the perk, or null.
	 */
	public function gifting_level( int $user_id ): ?Level {
		if ( $user_id <= 0 ) {
			return null;
		}
		if ( array_key_exists( $user_id, $this->level_cache ) ) {
			return $this->level_cache[ $user_id ];
		}

		$level      = null;
		$subscriber = Subscriber::for_user( $user_id );
		if ( $subscriber && $subscriber->is_active() ) {
			$found = $this->levels->find( $subscriber->level_id() );
			if ( $found && $found->article_gifts && $found->article_gifts_quota > 0 ) {
				$level = $found;
			}
		}

		$this->level_cache[ $user_id ] = $level;
		return $level;
	}

	/**
	 * Whether any level offers gift articles at all.
	 *
	 * Lets the admin reports hide their gift sections on sites that never turned
	 * the feature on, instead of showing a row of permanent zeroes.
	 *
	 * @return bool
	 */
	public function any_level_offers_gifts(): bool {
		foreach ( $this->levels->all() as $level ) {
			if ( $level->article_gifts && $level->article_gifts_quota > 0 ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a user can gift articles on their current plan.
	 *
	 * @param int $user_id User id.
	 * @return bool
	 */
	public function can_gift( int $user_id ): bool {
		return null !== $this->gifting_level( $user_id );
	}

	/**
	 * Whether a user can gift this particular post: their plan includes gifting
	 * and the post is inside their level's gift scope.
	 *
	 * @param int $user_id User id.
	 * @param int $post_id Post id.
	 * @return bool
	 */
	public function can_gift_post( int $user_id, int $post_id ): bool {
		$level = $this->gifting_level( $user_id );
		return null !== $level && ArticleGiftScope::allows( $level, $post_id );
	}

	/**
	 * The user's monthly allowance, used count, and what is left.
	 *
	 * Includes any admin adjustments: a bonus grant raises the allowance for the
	 * current month, and a reset moves the point counting starts from.
	 *
	 * @param int      $user_id User id.
	 * @param int|null $now     Timestamp to evaluate the month against.
	 * @return array{quota:int,used:int,remaining:int,base:int,bonus:int} Quota summary.
	 */
	public function quota( int $user_id, ?int $now = null ): array {
		$level = $this->gifting_level( $user_id );
		if ( ! $level ) {
			return array(
				'quota'     => 0,
				'used'      => 0,
				'remaining' => 0,
				'base'      => 0,
				'bonus'     => 0,
			);
		}
		$bonus     = $this->bonus( $user_id, $now );
		$allowance = $level->article_gifts_quota + $bonus;
		$used      = $this->gifts->count_since( $user_id, $this->counting_since( $user_id, $now ) );

		return array(
			'quota'     => $allowance,
			'used'      => $used,
			'remaining' => max( 0, $allowance - $used ),
			'base'      => $level->article_gifts_quota,
			'bonus'     => $bonus,
		);
	}

	/**
	 * The GMT datetime gift usage is counted from: the start of the calendar
	 * month, or a later admin reset.
	 *
	 * @param int      $user_id User id.
	 * @param int|null $now     Timestamp to evaluate the month against.
	 * @return string Y-m-d H:i:s in GMT.
	 */
	private function counting_since( int $user_id, ?int $now = null ): string {
		$month_start = self::month_start_gmt( $now );
		$reset_at    = (string) get_user_meta( $user_id, self::META_RESET_AT, true );
		// Both are Y-m-d H:i:s in GMT, so a string comparison orders them
		// correctly. A reset from a previous month is simply ignored.
		return $reset_at > $month_start ? $reset_at : $month_start;
	}

	/**
	 * Any extra gifts an admin granted for the current month.
	 *
	 * @param int      $user_id User id.
	 * @param int|null $now     Timestamp to evaluate the month against.
	 * @return int Bonus gifts, or 0 when none apply this month.
	 */
	private function bonus( int $user_id, ?int $now = null ): int {
		$stored = get_user_meta( $user_id, self::META_BONUS, true );
		if ( ! is_array( $stored ) ) {
			return 0;
		}
		if ( (string) ( $stored['month'] ?? '' ) !== self::month_key( $now ) ) {
			return 0;
		}
		return max( 0, (int) ( $stored['extra'] ?? 0 ) );
	}

	/**
	 * Restart a subscriber's monthly count from now, without touching the gifts
	 * they have already sent (those links keep working).
	 *
	 * @param int $user_id User id.
	 * @return void
	 */
	public function reset_usage( int $user_id ): void {
		update_user_meta( $user_id, self::META_RESET_AT, gmdate( 'Y-m-d H:i:s' ) );
		$this->logger->info( 'article_gift.usage_reset', array(), $user_id );
	}

	/**
	 * Grant extra gifts for the current month, on top of the level's allowance.
	 *
	 * Grants accumulate, so an admin can top someone up twice. Passing zero
	 * clears the grant.
	 *
	 * @param int $user_id User id.
	 * @param int $extra   Gifts to add (negative values are ignored).
	 * @return void
	 */
	public function grant_extra( int $user_id, int $extra ): void {
		$total = $extra > 0 ? $this->bonus( $user_id ) + $extra : 0;
		update_user_meta(
			$user_id,
			self::META_BONUS,
			array(
				'month' => self::month_key(),
				'extra' => $total,
			)
		);
		$this->logger->info(
			'article_gift.bonus_granted',
			array(
				'extra' => $extra,
				'total' => $total,
			),
			$user_id
		);
	}

	/**
	 * Start of the current month, in the site's own timezone.
	 *
	 * Quotas reset on the 1st rather than on the subscriber's billing
	 * anniversary, so the reset never depends on Stripe period data. The
	 * boundary is the site's midnight, not UTC's: computing it in UTC rolled a
	 * US publisher's allowance over at 8pm on the last day of the month, which
	 * is both wrong and visibly wrong on the account page.
	 *
	 * @param int|null $now Timestamp to evaluate, defaults to now.
	 * @return DateTimeImmutable Local midnight on the 1st.
	 */
	private static function month_start( ?int $now = null ): DateTimeImmutable {
		$local = ( new DateTimeImmutable( '@' . ( $now ?? time() ) ) )->setTimezone( wp_timezone() );
		return $local->modify( 'first day of this month' )->setTime( 0, 0 );
	}

	/**
	 * Start of the current month as a GMT datetime, matching how created_at is
	 * stored so the two can be compared directly.
	 *
	 * @param int|null $now Timestamp to evaluate, defaults to now.
	 * @return string Y-m-d H:i:s in GMT.
	 */
	public static function month_start_gmt( ?int $now = null ): string {
		return self::month_start( $now )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * The current month as a YYYY-MM key, used to stamp admin bonus grants so
	 * they lapse on the same boundary the allowance resets on.
	 *
	 * @param int|null $now Timestamp to evaluate, defaults to now.
	 * @return string
	 */
	public static function month_key( ?int $now = null ): string {
		return self::month_start( $now )->format( 'Y-m' );
	}

	/**
	 * When the allowance next resets, for display on the account page.
	 *
	 * @param int|null $now Timestamp to evaluate, defaults to now.
	 * @return int Unix timestamp of local midnight on the 1st of next month.
	 */
	public static function next_reset_timestamp( ?int $now = null ): int {
		return self::month_start( $now )->modify( '+1 month' )->getTimestamp();
	}

	/**
	 * Create a gift link for a post.
	 *
	 * @param int    $user_id         Subscriber creating the gift.
	 * @param int    $post_id         Post to gift.
	 * @param string $recipient_email Optional address to email the link to.
	 * @return array<string,mixed> Gift summary for the UI.
	 * @throws OperationException When the user may not gift this post.
	 */
	public function create_gift( int $user_id, int $post_id, string $recipient_email = '' ): array {
		$level = $this->gifting_level( $user_id );
		if ( ! $level ) {
			throw new OperationException(
				'ppaccess_gift_not_allowed',
				__( 'Your plan does not include gift articles.', 'paywallproject' ),
				403
			);
		}

		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post || 'publish' !== $post->post_status ) {
			throw new OperationException(
				'ppaccess_gift_invalid_post',
				__( 'That article cannot be gifted.', 'paywallproject' ),
				404
			);
		}

		// Checked before the quota, so an article outside the scope never
		// reports "no gifts left" and never costs one.
		if ( ! ArticleGiftScope::allows( $level, (int) $post->ID ) ) {
			throw new OperationException(
				'ppaccess_gift_out_of_scope',
				__( 'Your plan does not include gifting articles in this category.', 'paywallproject' ),
				403
			);
		}

		$quota = $this->quota( $user_id );
		if ( $quota['remaining'] <= 0 ) {
			throw new OperationException(
				'ppaccess_gift_quota_exhausted',
				__( 'You have used all of your gift articles for this month.', 'paywallproject' ),
				403,
				$quota
			);
		}

		if ( '' !== $recipient_email && ! is_email( $recipient_email ) ) {
			throw new OperationException(
				'ppaccess_gift_invalid_email',
				__( 'Please enter a valid email address.', 'paywallproject' ),
				400
			);
		}

		$token      = wp_generate_password( 32, false );
		$expires_ts = time() + ( self::EXPIRY_HOURS * HOUR_IN_SECONDS );
		$gift_id    = $this->gifts->create(
			$user_id,
			(int) $post->ID,
			$token,
			$recipient_email,
			gmdate( 'Y-m-d H:i:s', $expires_ts )
		);
		if ( $gift_id <= 0 ) {
			throw new OperationException(
				'ppaccess_gift_create_failed',
				__( 'Could not create the gift link. Please try again.', 'paywallproject' ),
				500
			);
		}

		$url = self::gift_url( (int) $post->ID, $token );

		$this->logger->info(
			'article_gift.created',
			array(
				'gift_id'   => $gift_id,
				'post_id'   => (int) $post->ID,
				'has_email' => '' !== $recipient_email,
			),
			$user_id
		);

		$emailed = false;
		if ( '' !== $recipient_email ) {
			$emailed = $this->send_gift_email( $user_id, $post, $recipient_email, $url, $expires_ts );
		}

		/**
		 * Fires after a gift link is created.
		 *
		 * @param int    $gift_id Gift id.
		 * @param int    $user_id Sender user id.
		 * @param int    $post_id Gifted post id.
		 * @param string $url     Gift URL.
		 */
		do_action( 'ppaccess_article_gift_created', $gift_id, $user_id, (int) $post->ID, $url );

		$quota = $this->quota( $user_id );

		return array(
			'id'         => $gift_id,
			'url'        => $url,
			'post_title' => get_the_title( $post ),
			'expires_at' => $expires_ts,
			'emailed'    => $emailed,
			'quota'      => $quota,
		);
	}

	/**
	 * Revoke one of the user's own unopened gift links.
	 *
	 * @param int $user_id Sender user id.
	 * @param int $gift_id Gift id.
	 * @return array<string,mixed> Fresh quota summary.
	 * @throws OperationException When the gift cannot be revoked.
	 */
	public function revoke( int $user_id, int $gift_id ): array {
		if ( ! $this->gifts->revoke( $gift_id, $user_id ) ) {
			throw new OperationException(
				'ppaccess_gift_revoke_failed',
				__( 'That gift link has already been opened or is no longer available.', 'paywallproject' ),
				400
			);
		}
		$this->logger->info( 'article_gift.revoked', array( 'gift_id' => $gift_id ), $user_id );
		return array( 'quota' => $this->quota( $user_id ) );
	}

	/**
	 * The gifts this period's allowance has been spent on, shaped for display.
	 *
	 * Scoped to the same lower bound the quota counts from, so the list and the
	 * remaining count always agree and the card clears down with the allowance
	 * instead of growing forever.
	 *
	 * @param int $user_id Sender user id.
	 * @return array<int,array<string,mixed>> Gift rows with display fields.
	 */
	public function history( int $user_id ): array {
		$out = array();
		foreach ( $this->gifts->recent_for_sender( $user_id, $this->counting_since( $user_id ), self::HISTORY_LIMIT ) as $row ) {
			$expires_ts = strtotime( (string) $row['expires_at'] . ' UTC' );
			$expires_ts = is_int( $expires_ts ) ? $expires_ts : 0;
			$status     = (string) $row['status'];
			$expired    = ArticleGiftRepository::STATUS_ACTIVE === $status && $expires_ts > 0 && $expires_ts <= time();

			$out[] = array(
				'id'              => (int) $row['id'],
				'post_id'         => (int) $row['post_id'],
				'post_title'      => get_the_title( (int) $row['post_id'] ),
				'url'             => self::gift_url( (int) $row['post_id'], (string) $row['token'] ),
				'recipient_email' => (string) $row['recipient_email'],
				'status'          => $expired ? 'expired' : $status,
				'can_revoke'      => ArticleGiftRepository::STATUS_ACTIVE === $status && ! $expired,
				'expires_at'      => $expires_ts,
			);
		}
		return $out;
	}

	/**
	 * Build the public URL for a gift link.
	 *
	 * @param int    $post_id Gifted post id.
	 * @param string $token   Link token.
	 * @return string URL.
	 */
	public static function gift_url( int $post_id, string $token ): string {
		return add_query_arg(
			ArticleGiftRedeemer::QUERY_VAR,
			rawurlencode( $token ),
			(string) get_permalink( $post_id )
		);
	}

	/**
	 * Email a gift link to its recipient.
	 *
	 * @param int     $user_id    Sender user id.
	 * @param WP_Post $post       Gifted post.
	 * @param string  $to         Recipient address.
	 * @param string  $url        Gift URL.
	 * @param int     $expires_ts Expiry timestamp.
	 * @return bool Whether the email was accepted for delivery.
	 */
	private function send_gift_email( int $user_id, WP_Post $post, string $to, string $url, int $expires_ts ): bool {
		$sender      = get_user_by( 'id', $user_id );
		$sender_name = '';
		if ( $sender ) {
			$sender_name = trim( $sender->first_name . ' ' . $sender->last_name );
			if ( '' === $sender_name ) {
				$sender_name = (string) $sender->display_name;
			}
		}

		return $this->emails->send(
			'article_gift',
			$to,
			array(
				'sender_name'   => $sender_name,
				'article_title' => get_the_title( $post ),
				'article_url'   => (string) get_permalink( $post ),
				'gift_link'     => $url,
				'expires_date'  => wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $expires_ts ),
			),
			$user_id
		);
	}
}
