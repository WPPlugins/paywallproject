<?php
/**
 * Explains why a reader can or can't read a post.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Restrictions;

use PaywallProjectAccess\Domain\Level;
use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Frontend\MembersOnlyShortcode;
use PaywallProjectAccess\Frontend\RestrictedContentShortcode;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Support\Settings;
use WP_Post;

/**
 * Turns the decision RestrictionEngine makes for one reader and one post into
 * an answer a support agent can read, including the members-only shortcodes
 * that hide part of a post the engine left open.
 *
 * @package PaywallProjectAccess
 */
final class AccessExplainer {

	private const GATE_SHORTCODES = array( 'ppaccess_members_only', 'ppaccess_restricted_content' );

	/**
	 * Constructor.
	 *
	 * @param RestrictionEngine $engine     The engine that gates content.
	 * @param LevelRepository   $levels     Levels.
	 * @param Settings          $settings   Plugin settings.
	 * @param IpBlocker         $ip_blocker IP protection, for views carried over from a reader's IP.
	 */
	public function __construct(
		private readonly RestrictionEngine $engine,
		private readonly LevelRepository $levels,
		private readonly Settings $settings,
		private readonly IpBlocker $ip_blocker
	) {}

	/**
	 * Explain access to a post for a reader.
	 *
	 * @param WP_Post $post    The post.
	 * @param int     $user_id Reader's user ID, or 0 for an anonymous visitor.
	 * @param string  $ip      Reader's IP for the IP exception check, or '' to skip it.
	 * @return array{can_read:string,reason:string,explanation:string,granting_levels:list<array{id:int,slug:string,name:string}>,meter:array{allowed:int,used:int|null}|null,shortcode_gates:list<array{shortcode:string,levels:list<array{id:int,slug:string,name:string}>,visible:bool}>}
	 */
	public function explain( WP_Post $post, int $user_id, string $ip = '' ): array {
		$decision = $this->engine->decide_server_side( $post, $user_id, $ip );
		$action   = (string) $decision['action'];
		$reason   = (string) $decision['reason'];
		$gates    = $this->shortcode_gates( $post, $user_id );

		$meter = null;
		if ( 'defer' === $action ) {
			$rule  = 'subscriber_capped' === $reason ? null : $this->engine->matching_restriction_rule( $post );
			$meter = array(
				'allowed' => 'subscriber_capped' === $reason ? (int) ( $decision['cap'] ?? 0 ) : (int) ( $rule['allowed'] ?? 0 ),
				'used'    => $user_id > 0 ? $this->meter_views_used( $post, $user_id, 'in_scope' === $reason ) : null,
			);
		}

		if ( 'block' === $action ) {
			$can_read = 'no';
		} elseif ( 'defer' === $action ) {
			$can_read = $this->meter_spent( $post, $user_id, $meter ) ? 'no' : 'metered';
		} else {
			$can_read = in_array( false, array_column( $gates, 'visible' ), true ) ? 'partial' : 'yes';
		}

		$granting    = 'allow' === $action ? array() : $this->granting_levels( $post, $decision );
		$explanation = $this->reason_text( $reason, $meter );
		if ( 'defer' === $action && 'no' === $can_read ) {
			$explanation .= ' ' . __( 'They have no free articles left, so they see the paywall.', 'paywallproject' );
		}
		if ( ! empty( $granting ) ) {
			$explanation .= ' ' . sprintf(
				/* translators: %s: comma-separated level names. */
				__( 'Levels that grant access: %s.', 'paywallproject' ),
				implode( ', ', array_column( $granting, 'name' ) )
			);
		}
		foreach ( $gates as $gate ) {
			if ( ! $gate['visible'] ) {
				$explanation .= ' ' . $this->gate_text( $gate );
			}
		}

		return array(
			'can_read'        => $can_read,
			'reason'          => $reason,
			'explanation'     => $explanation,
			'granting_levels' => $granting,
			'meter'           => $meter,
			'shortcode_gates' => $gates,
		);
	}

	/**
	 * Levels that would let a reader past the engine's gate on this post.
	 *
	 * @param WP_Post             $post     The post.
	 * @param array<string,mixed> $decision The engine's decision.
	 * @return list<array{id:int,slug:string,name:string}>
	 */
	private function granting_levels( WP_Post $post, array $decision ): array {
		if ( isset( $decision['allowed_levels'] ) ) {
			return $this->level_refs( array_map( 'intval', (array) $decision['allowed_levels'] ) );
		}
		$granting = array();
		foreach ( $this->levels->all() as $level ) {
			if ( 'block' !== $this->engine->level_grants_access( $level->id, $post )['grants'] ) {
				$granting[] = self::level_ref( $level );
			}
		}
		return $granting;
	}

	/**
	 * Members-only sections in the post body and whether this reader sees each.
	 *
	 * @param WP_Post $post    The post.
	 * @param int     $user_id Reader's user ID, or 0.
	 * @return list<array{shortcode:string,levels:list<array{id:int,slug:string,name:string}>,visible:bool}>
	 */
	private function shortcode_gates( WP_Post $post, int $user_id ): array {
		if ( ! str_contains( (string) $post->post_content, '[ppaccess_' ) ) {
			return array();
		}
		preg_match_all( '/' . get_shortcode_regex( self::GATE_SHORTCODES ) . '/', (string) $post->post_content, $matches, PREG_SET_ORDER );

		$bypass = (array) $this->settings->get( 'bypass_restriction_roles', array( 'administrator' ) );
		$gates  = array();
		foreach ( $matches as $match ) {
			$tag  = $match[2];
			$atts = (array) shortcode_parse_atts( $match[3] );
			if ( 'ppaccess_members_only' === $tag ) {
				$csv     = (string) ( $atts['levels'] ?? '' );
				$levels  = $this->level_refs( MembersOnlyShortcode::parse_levels( $csv ) );
				$visible = MembersOnlyShortcode::visible_to( $user_id, $csv, $bypass );
			} else {
				$slug    = (string) ( $atts['level'] ?? '' );
				$level   = '' !== $slug ? $this->levels->find_by_slug( $slug ) : null;
				$levels  = $level ? array( self::level_ref( $level ) ) : array();
				$visible = RestrictedContentShortcode::visible_to( $user_id, $slug, $this->levels );
			}
			$gates[] = array(
				'shortcode' => $tag,
				'levels'    => $levels,
				'visible'   => $visible,
			);
		}
		return $gates;
	}

	/**
	 * Whether the meter can no longer let this reader in: the allowance is
	 * zero, or a known reader has used it up on other posts. A post already
	 * read inside the period stays open, as the engine's meter allows.
	 *
	 * @param WP_Post                               $post    The post.
	 * @param int                                   $user_id Reader's user ID, or 0.
	 * @param array{allowed:int,used:int|null}|null $meter   Meter state.
	 */
	private function meter_spent( WP_Post $post, int $user_id, ?array $meter ): bool {
		if ( null === $meter || $meter['allowed'] <= 0 ) {
			return true;
		}
		if ( null === $meter['used'] || $meter['used'] < $meter['allowed'] ) {
			return false;
		}
		$views = get_user_meta( $user_id, Subscriber::META_METER_VIEWS, true );
		foreach ( is_array( $views ) ? $views : array() as $bucket => $items ) {
			if ( ( (int) $this->settings->get( 'combined_restrictions', 0 ) || $bucket === $post->post_type ) && (int) ( ( (array) $items )[ $post->ID ] ?? 0 ) > time() ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Unexpired metered views a reader has spent in the bucket this post counts
	 * against. On the rule meter with IP protection on, views carried over from
	 * the reader's IP before they registered count too, as the engine pads them.
	 *
	 * @param WP_Post $post       The post.
	 * @param int     $user_id    Reader's user ID.
	 * @param bool    $rule_meter Whether the post is on the rule meter rather than a level cap.
	 */
	private function meter_views_used( WP_Post $post, int $user_id, bool $rule_meter ): int {
		$views   = get_user_meta( $user_id, Subscriber::META_METER_VIEWS, true );
		$views   = is_array( $views ) ? $views : array();
		$buckets = (int) $this->settings->get( 'combined_restrictions', 0 ) ? $views : array( $views[ $post->post_type ] ?? array() );
		$now     = time();
		$used    = 0;
		foreach ( $buckets as $items ) {
			foreach ( (array) $items as $expiry ) {
				if ( (int) $expiry > $now ) {
					++$used;
				}
			}
		}
		if ( $rule_meter && (int) $this->settings->get( 'ip_blocker_enabled', 0 ) ) {
			$used += $this->ip_blocker->migrated_views_for_user( $user_id );
		}
		return $used;
	}

	/**
	 * Level references for IDs, skipping levels that no longer exist.
	 *
	 * @param int[] $ids Level IDs.
	 * @return list<array{id:int,slug:string,name:string}>
	 */
	private function level_refs( array $ids ): array {
		$refs = array();
		foreach ( $ids as $id ) {
			$level = $this->levels->find( $id );
			if ( $level ) {
				$refs[] = self::level_ref( $level );
			}
		}
		return $refs;
	}

	/**
	 * The fields that name a level.
	 *
	 * @param Level $level The level.
	 * @return array{id:int,slug:string,name:string}
	 */
	private static function level_ref( Level $level ): array {
		return array(
			'id'   => $level->id,
			'slug' => $level->slug,
			'name' => $level->name,
		);
	}

	/**
	 * A sentence for an engine reason.
	 *
	 * @param string                                $reason Engine reason code.
	 * @param array{allowed:int,used:int|null}|null $meter  Meter state when the post is metered.
	 */
	private function reason_text( string $reason, ?array $meter ): string {
		return match ( $reason ) {
			'role_bypass'              => __( 'Their user role bypasses restrictions.', 'paywallproject' ),
			'category_bypass'          => __( 'The post is in a category that is always free.', 'paywallproject' ),
			'tag_bypass'               => __( 'The post has a tag that is always free.', 'paywallproject' ),
			'override_free'            => __( 'The post is set to always free in its access settings.', 'paywallproject' ),
			'ip_exception'             => __( 'Their IP address is in an IP exception range.', 'paywallproject' ),
			'default_open'             => __( 'No restriction rule or post setting covers this post.', 'paywallproject' ),
			'bot_bypass'               => __( 'The request was verified as a search engine crawler.', 'paywallproject' ),
			'free_window'              => __( 'The post is still inside its free window after publishing.', 'paywallproject' ),
			'group_member'             => __( 'They are an active member of a group whose owner’s level grants access.', 'paywallproject' ),
			'lapsed_free_access'       => __( 'Their subscription lapsed, and the lapsed free access level grants this post.', 'paywallproject' ),
			'subscribed'               => __( 'Their active subscription level grants this post.', 'paywallproject' ),
			'specific_level_matched'   => __( 'Their level is one of the levels this post requires.', 'paywallproject' ),
			'addon'                    => __( 'An add-on they hold grants this post.', 'paywallproject' ),
			'pending_checkout'         => __( 'Their checkout is not complete, so restricted posts are blocked.', 'paywallproject' ),
			'past_due'                 => __( 'Their subscription is past due after a failed payment.', 'paywallproject' ),
			'meter_opt_out'            => __( 'They chose to keep reading without upgrading or renewing, which their level allows.', 'paywallproject' ),
			'level_no_access'          => __( 'Their level does not include this post.', 'paywallproject' ),
			'override_require'         => __( 'The post is set to require a subscription in its access settings.', 'paywallproject' ),
			'specific_levels_required' => __( 'The post requires one of specific levels, and they have no active subscription on one.', 'paywallproject' ),
			'subscriber_capped'        => sprintf(
				/* translators: 1: articles allowed, 2: articles already read. */
				__( 'Their level allows %1$d articles like this per period; they have read %2$s.', 'paywallproject' ),
				(int) ( $meter['allowed'] ?? 0 ),
				null === ( $meter['used'] ?? null ) ? '?' : (string) $meter['used']
			),
			'in_scope'                 => null === ( $meter['used'] ?? null )
				? sprintf(
					(int) $this->settings->get( 'ip_blocker_enabled', 0 )
						/* translators: %d: free articles allowed. */
						? __( 'A restriction rule covers this post. Visitors get %d free articles per period, counted by IP address, then need a subscription.', 'paywallproject' )
						/* translators: %d: free articles allowed. */
						: __( 'A restriction rule covers this post. Visitors get %d free articles per period, counted in their browser, then need a subscription.', 'paywallproject' ),
					(int) ( $meter['allowed'] ?? 0 )
				)
				: sprintf(
					/* translators: 1: free articles allowed, 2: articles already read. */
					__( 'A restriction rule covers this post. They get %1$d free articles per period and have read %2$d, then need a subscription.', 'paywallproject' ),
					(int) ( $meter['allowed'] ?? 0 ),
					(int) $meter['used']
				),
			default                    => $reason,
		};
	}

	/**
	 * A sentence for a members-only section the reader can't see.
	 *
	 * @param array{shortcode:string,levels:list<array{id:int,slug:string,name:string}>,visible:bool} $gate The gate.
	 */
	private function gate_text( array $gate ): string {
		if ( empty( $gate['levels'] ) ) {
			return __( 'Part of the post is in a members-only section that needs any active subscription.', 'paywallproject' );
		}
		return sprintf(
			/* translators: %s: comma-separated level names. */
			__( 'Part of the post is in a members-only section that needs an active subscription on: %s.', 'paywallproject' ),
			implode( ', ', array_column( $gate['levels'], 'name' ) )
		);
	}
}
