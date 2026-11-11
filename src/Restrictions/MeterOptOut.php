<?php
/**
 * Meter opt-out: lets readers on a level keep reading when the paywall stops
 * them, without upgrading or renewing.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Restrictions;

use PaywallProjectAccess\Domain\Level;
use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Subscriptions\LevelRepository;

/**
 * Who may opt out of upgrading, and the opt-outs readers have made.
 *
 * Meant for publishers that can't force a subscription (donation-funded
 * newsrooms, for example). A level turns it on. A signed-in reader on that
 * level, free or paid, who reaches an article limit, or whose subscription
 * is canceled, expired, or past due, still sees the upgrade prompt, but can
 * choose "No thanks, continue reading" and get the article.
 *
 * Anonymous visitors still have to sign up, and posts that need a
 * particular level, or that the editor set to always require a
 * subscription, stay closed.
 *
 * Opt-outs live in user meta:
 *   [ 'posts' => [ post_id => expires_ts ], 'levels' => [ level_id => expires_ts ] ]
 * One for a single post lets the reader come back to that article without
 * being asked again. One for a level, written when the level remembers
 * opt-outs for some days (one by default), covers every article for that
 * long.
 *
 * @package PaywallProjectAccess
 */
final class MeterOptOut {

	public const META = '_ppaccess_meter_opt_out';

	/** Form field that carries the post id. */
	public const FIELD = 'ppaccess_meter_opt_out';

	/** Form field that carries the nonce. */
	public const NONCE_FIELD = 'ppaccess_meter_opt_out_nonce';

	/** Decision reason for an article read through an opt-out. */
	public const REASON = 'meter_opt_out';

	/** How long an opt-out for a single article lasts. */
	public const ARTICLE_TTL = 30 * DAY_IN_SECONDS;

	/** Days a level remembers an opt-out unless the admin picks otherwise. */
	public const DEFAULT_DAYS = 1;

	/** Longest a level may remember an opt-out. */
	public const MAX_DAYS = 365;

	/**
	 * Constructor.
	 *
	 * @param LevelRepository $levels Level repository.
	 */
	public function __construct( private readonly LevelRepository $levels ) {}

	/**
	 * The level that lets this reader opt out of this block, or null.
	 *
	 * The setting follows the reader's level, whatever their status: a reader
	 * whose subscription is canceled, expired, or past due is still "on" the
	 * level they had, and keeps its opt-out. Three blocks qualify:
	 * - level_cap_exceeded: a level's own article limit is used up.
	 *   required_level names that level (the group owner's level for a group
	 *   member, the lapsed-access level for a lapsed subscriber).
	 * - restriction_match: the site-wide article limit is used up.
	 * - past_due: a failed payment, which blocks without any limit.
	 *
	 * The levels tried, in order: the one the block names, the reader's own,
	 * then the free level lapsed access gives them. The first with the
	 * setting on wins.
	 *
	 * A limit has to be at least one article; a limit of 0 is a hard paywall,
	 * not a meter that ran out. Every other block (posts that need a
	 * particular level, or that always require a subscription) stays closed.
	 *
	 * @param array<string,mixed> $decision        Blocked decision.
	 * @param int                 $user_id         Reader.
	 * @param int                 $site_cap        Free articles the site-wide rule allows for this post.
	 * @param int                 $lapsed_level_id Free level lapsed access gives this reader, or 0.
	 * @return Level|null
	 */
	public function eligible_level( array $decision, int $user_id, int $site_cap, int $lapsed_level_id = 0 ): ?Level {
		if ( $user_id <= 0 || 'block' !== ( $decision['action'] ?? '' ) ) {
			return null;
		}
		$reason     = (string) ( $decision['reason'] ?? '' );
		$subscriber = Subscriber::for_user( $user_id );
		$own_level  = $subscriber ? $subscriber->level_id() : 0;
		$candidates = array();
		if ( 'level_cap_exceeded' === $reason ) {
			$named = $this->levels->find( (int) ( $decision['required_level'] ?? 0 ) );
			if ( ! $named || ! $this->level_has_capped_rule( $named ) ) {
				return null;
			}
			$candidates = array( $named->id, $own_level, $lapsed_level_id );
		} elseif ( 'restriction_match' === $reason && $site_cap > 0 ) {
			$candidates = array( $own_level, $lapsed_level_id );
		} elseif ( 'past_due' === $reason ) {
			$candidates = array( $own_level );
		}
		foreach ( array_unique( array_filter( $candidates ) ) as $level_id ) {
			$level = $this->levels->find( (int) $level_id );
			if ( $level && $level->meter_opt_out ) {
				return $level;
			}
		}
		return null;
	}

	/**
	 * Whether the reader already opted out for this post, or for every post on this level.
	 *
	 * @param int   $user_id Reader.
	 * @param int   $post_id Post.
	 * @param Level $level   Level the reader opted out on.
	 * @return bool
	 */
	public function has_opted_out( int $user_id, int $post_id, Level $level ): bool {
		$stored = $this->stored( $user_id );
		$now    = time();
		if ( ( $stored['posts'][ $post_id ] ?? 0 ) > $now ) {
			return true;
		}
		return $level->meter_opt_out_days > 0 && ( $stored['levels'][ $level->id ] ?? 0 ) > $now;
	}

	/**
	 * Record that the reader chose to keep reading without upgrading.
	 *
	 * @param int   $user_id Reader.
	 * @param int   $post_id Post they opted out on.
	 * @param Level $level   Their level.
	 * @return void
	 */
	public function record( int $user_id, int $post_id, Level $level ): void {
		if ( $user_id <= 0 || $post_id <= 0 ) {
			return;
		}
		$now    = time();
		$stored = $this->stored( $user_id );
		// Drop what has expired so the meta doesn't grow with every article.
		foreach ( array( 'posts', 'levels' ) as $bucket ) {
			$stored[ $bucket ] = array_filter( $stored[ $bucket ], static fn( $expires ) => (int) $expires > $now );
		}
		$stored['posts'][ $post_id ] = $now + self::ARTICLE_TTL;
		if ( $level->meter_opt_out_days > 0 ) {
			$days                           = min( self::MAX_DAYS, $level->meter_opt_out_days );
			$stored['levels'][ $level->id ] = $now + $days * DAY_IN_SECONDS;
		}
		update_user_meta( $user_id, self::META, $stored );
	}

	/**
	 * Nonce action for the opt-out form on one post.
	 *
	 * @param int $post_id Post.
	 * @return string
	 */
	public static function nonce_action( int $post_id ): string {
		return 'ppaccess_meter_opt_out_' . $post_id;
	}

	/**
	 * The link text readers see.
	 *
	 * @param Level $level Level.
	 * @return string
	 */
	public static function label( Level $level ): string {
		$label = trim( $level->meter_opt_out_label );
		return '' !== $label ? $label : __( 'No thanks, continue reading', 'paywallproject' );
	}

	/**
	 * Whether the level grants a number of articles somewhere, so that
	 * level_cap_exceeded on it is a used-up meter.
	 *
	 * @param Level $level Level.
	 * @return bool
	 */
	private function level_has_capped_rule( Level $level ): bool {
		foreach ( (array) $level->access_rules as $rule ) {
			if ( is_array( $rule ) && (int) ( $rule['allowed'] ?? -1 ) > 0 ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The reader's stored opt-outs, in a known shape.
	 *
	 * @param int $user_id Reader.
	 * @return array{posts:array<int,int>,levels:array<int,int>}
	 */
	private function stored( int $user_id ): array {
		$raw = $user_id > 0 ? get_user_meta( $user_id, self::META, true ) : array();
		$raw = is_array( $raw ) ? $raw : array();
		return array(
			'posts'  => is_array( $raw['posts'] ?? null ) ? array_map( 'intval', $raw['posts'] ) : array(),
			'levels' => is_array( $raw['levels'] ?? null ) ? array_map( 'intval', $raw['levels'] ) : array(),
		);
	}
}
