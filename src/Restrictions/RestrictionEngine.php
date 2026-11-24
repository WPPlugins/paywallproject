<?php
/**
 * RestrictionEngine — decides whether a request can access content.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Restrictions;

use PaywallProjectAccess\ArticleGifts\ArticleGiftRedeemer;
use PaywallProjectAccess\Domain\GroupAccount;
use PaywallProjectAccess\Domain\Level;
use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Domain\SubscriberAccess;
use PaywallProjectAccess\Insights\PaywallDisplay;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Support\HookArgs;
use PaywallProjectAccess\Support\Settings;
use WP_Post;

/**
 * Decides whether a request can access a given piece of content.
 *
 * @package PaywallProjectAccess\Restrictions
 */
final class RestrictionEngine {

	/**
	 * Paywall card data builder instance.
	 *
	 * @var PaywallCardDataBuilder
	 */
	private readonly PaywallCardDataBuilder $paywall_builder;

	/**
	 * Per-request memo of server-side metered decisions, keyed by post id, so
	 * the meter is only spent once even if the_content runs multiple times.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	private array $server_meter_cache = array();

	/**
	 * Crawler verifier, built on first use.
	 *
	 * Most requests never claim to be a crawler, so there is no reason to
	 * construct one on every page load.
	 *
	 * @var BotVerifier|null
	 */
	private ?BotVerifier $bot_verifier = null;

	/**
	 * Meter opt-out store, built on first use.
	 *
	 * @var MeterOptOut|null
	 */
	private ?MeterOptOut $meter_opt_out = null;

	/**
	 * Constructor.
	 *
	 * @param LevelRepository             $levels          Level repository.
	 * @param Settings                    $settings        Plugin settings.
	 * @param IpBlocker                   $ip_blocker      IP blocker service.
	 * @param PaywallCardDataBuilder|null $paywall_builder Optional paywall card builder.
	 */
	public function __construct(
		private readonly LevelRepository $levels,
		private readonly Settings $settings,
		private readonly IpBlocker $ip_blocker,
		?PaywallCardDataBuilder $paywall_builder = null
	) {
		$this->paywall_builder = $paywall_builder ?? new PaywallCardDataBuilder( $levels, $settings );
	}

	/**
	 * Register WordPress hooks.
	 */
	public function register(): void {
		add_filter( 'the_content', array( $this, 'filter_content' ), 20 );
		add_filter( 'the_content_feed', array( $this, 'filter_content_feed' ), 20, 2 );
		add_filter( 'the_excerpt_rss', array( $this, 'filter_excerpt_feed' ), 20 );
	}

	/**
	 * Truncate post content to the lead-in for blocked/deferred posts so the
	 * full article is never present in the HTML source or DOM.
	 * Bot bypass and always-free posts are served in full as normal.
	 *
	 * @param mixed $content Post content (core passes a string).
	 * @return string Truncated or original content.
	 */
	public function filter_content( mixed $content ): string {
		$content = HookArgs::string( $content );
		if ( ! is_singular() || is_admin() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return $content;
		}
		$post = get_post();
		if ( ! $post instanceof WP_Post ) {
			return $content;
		}
		$decision = $this->decide_server_side( $post );
		if ( 'allow' === $decision['action'] ) {
			return $content;
		}
		$lead_in   = $this->get_lead_in_count_for_post( $post );
		$truncated = $this->truncate_to_lead_in( $content, $lead_in );

		// When the decision is final, render the card server-side so it appears with
		// the page — no REST round-trip and no flash. The resolver is skipped for
		// these requests in FrontendAssets::maybe_enqueue_resolver(), which uses the
		// same gate.
		if ( $this->can_render_paywall_server_side( $post, $decision ) ) {
			$this->record_paywall_display( $post, $decision );
			return $this->wrap_lead_in_fade( $truncated ) . $this->paywall_card_html( $post, $decision );
		}

		// Server-authoritative metering for logged-in users: resolve the meter
		// now and render the real article inline (so embedded scripts run at
		// parse time) or truncated + paywall — instead of deferring to the JS
		// resolver, which injects content and breaks ready-bound embeds.
		// Anonymous visitors stay on the cacheable resolver path below.
		if ( $this->can_meter_server_side( $post, $decision ) ) {
			$final = $this->resolve_meter_once( $post );
			if ( 'allow' === $final['action'] ) {
				return $content;
			}
			$this->record_paywall_display( $post, $final );
			return $this->wrap_lead_in_fade( $truncated ) . $this->paywall_card_html( $post, $final );
		}

		return $truncated;
	}

	/**
	 * Write down a paywall this request is about to render in PHP.
	 *
	 * The REST resolver records its own displays; this covers the branches that
	 * never reach it, which are the ones taken for logged-in readers. Without
	 * it, every report built on that table undercounts exactly the people it is
	 * about.
	 *
	 * The prompt type is resolved here rather than inside the recorder because
	 * the free-registration variant depends on the reader and a site setting,
	 * not on the decision — and the resolver must reach the same answer for the
	 * same situation, or one thing lands in the table under two names.
	 *
	 * @param WP_Post             $post     Post the paywall is being shown on.
	 * @param array<string,mixed> $decision Blocked decision being rendered.
	 * @return void
	 */
	private function record_paywall_display( WP_Post $post, array $decision ): void {
		$reason = (string) ( $decision['reason'] ?? '' );
		PaywallDisplay::record(
			(int) $post->ID,
			$reason,
			PaywallDisplay::type_for(
				$reason,
				is_user_logged_in(),
				1 === (int) $this->settings->get( 'paywall_free_registration_enabled', 0 )
			)
		);
	}

	/**
	 * Gate post content inside RSS/Atom feeds the same way filter_content()
	 * gates the_content — the_content is never applied to feed output, so
	 * without this, paywalled posts would be served in full to anyone
	 * fetching the site's default feed. Feed readers don't run JS/CSS, so
	 * blocked/deferred posts get a plain teaser link instead of the paywall
	 * card markup used on the page.
	 *
	 * @param mixed $content   Feed post content (core passes a string).
	 * @param mixed $feed_type Feed type (rss2, atom, etc.), unused but required by the hook signature.
	 * @return string Truncated or original content.
	 */
	public function filter_content_feed( mixed $content, mixed $feed_type = '' ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- required by the_content_feed filter signature.
		$content = HookArgs::string( $content );
		if ( ! is_feed() ) {
			return $content;
		}
		$post = get_post();
		if ( ! $post instanceof WP_Post ) {
			return $content;
		}
		$decision = $this->decide_final( $post );
		if ( 'allow' === $decision['action'] ) {
			return $content;
		}
		$lead_in   = $this->get_lead_in_count_for_post( $post );
		$truncated = $this->truncate_to_lead_in( $content, $lead_in );
		return $this->wrap_feed_teaser( $truncated, $post );
	}

	/**
	 * Gate the_excerpt_rss the same way as filter_content_feed(), closing the
	 * case where a manually-set custom excerpt contains the full article text.
	 *
	 * @param mixed $content Feed excerpt content (core passes a string).
	 * @return string Truncated or original excerpt.
	 */
	public function filter_excerpt_feed( mixed $content ): string {
		$content = HookArgs::string( $content );
		if ( ! is_feed() ) {
			return $content;
		}
		$post = get_post();
		if ( ! $post instanceof WP_Post ) {
			return $content;
		}
		$decision = $this->decide_final( $post );
		if ( 'allow' === $decision['action'] ) {
			return $content;
		}
		$lead_in = $this->get_lead_in_count_for_post( $post );
		return $this->truncate_to_lead_in( $content, $lead_in );
	}

	/**
	 * The final "will this reader ultimately see this post" decision: resolves
	 * decide_server_side(), and — if it defers to the meter — resolves and
	 * spends the meter once for this request via resolve_meter_once(). Shared
	 * by feed content/excerpt gating and (via SubscriberFeed) feed post-list
	 * filtering, so both agree on the same outcome without spending the meter
	 * twice for the same post in one request.
	 *
	 * @param WP_Post $post WordPress post object.
	 * @return array<string,mixed> Final decision.
	 */
	public function decide_final( WP_Post $post ): array {
		$decision = $this->decide_server_side( $post );
		if ( 'defer' === $decision['action'] ) {
			$decision = $this->resolve_meter_once( $post );
		}
		return $decision;
	}

	/**
	 * Append a plain teaser link to truncated feed content, pointing readers
	 * back to the site to subscribe and read the full article.
	 *
	 * @param string  $truncated Truncated content.
	 * @param WP_Post $post      WordPress post object.
	 * @return string Truncated content with a teaser link appended.
	 */
	private function wrap_feed_teaser( string $truncated, WP_Post $post ): string {
		$teaser = sprintf(
			'<p><a href="%s">%s</a></p>',
			esc_url( (string) get_permalink( $post ) ),
			esc_html__( 'Continue reading — subscribe to unlock the full article.', 'paywallproject' )
		);
		return $truncated . $teaser;
	}

	/**
	 * Whether a deferred metering decision can be resolved server-side during
	 * the page render for the current request, instead of by the JS resolver.
	 *
	 * Limited to logged-in users viewing the main article, and only when the
	 * meter is server-authoritative — a subscriber cap (tracked in user meta)
	 * or IP metering. For anonymous / localStorage metering the count lives in
	 * the browser, so only the client resolver can decide correctly, and the
	 * deferred path keeps the page full-page-cacheable.
	 *
	 * Also limited to the inline paywall layout: on a block we render the
	 * paywall card in the_content, but the modal layout ships its card with the
	 * `hidden` attribute and relies on the resolver JS (showModalPaywall) to
	 * mount and reveal it. That JS is skipped for these requests, so for
	 * modal/other layouts we fall back to the client resolver path instead of
	 * leaving the reader with an invisible, inert paywall and no subscribe path.
	 * This mirrors the inline-only guard in can_render_paywall_server_side().
	 *
	 * @param WP_Post             $post     WordPress post object.
	 * @param array<string,mixed> $decision Decision from decide_server_side().
	 * @return bool
	 */
	public function can_meter_server_side( WP_Post $post, array $decision ): bool {
		if ( 'defer' !== ( $decision['action'] ?? '' ) ) {
			return false;
		}
		if ( ArticleGiftRedeemer::request_has_token() ) {
			return false;
		}
		if ( ! is_user_logged_in() ) {
			return false;
		}
		if ( 'inline' !== (string) $this->settings->get( 'paywall_layout', 'inline' ) ) {
			return false;
		}
		if ( (int) get_queried_object_id() !== (int) $post->ID ) {
			return false;
		}
		if ( 'subscriber_capped' === ( $decision['reason'] ?? '' ) ) {
			return true;
		}
		return (int) $this->settings->get( 'ip_blocker_enabled', 0 ) === 1;
	}

	/**
	 * Resolve and (once) spend the meter for a post in this request.
	 *
	 * @param WP_Post $post WordPress post object.
	 * @return array<string,mixed> Final decision from decide_with_views().
	 */
	private function resolve_meter_once( WP_Post $post ): array {
		$pid = (int) $post->ID;
		if ( isset( $this->server_meter_cache[ $pid ] ) ) {
			return $this->server_meter_cache[ $pid ];
		}
		$final = $this->decide_with_views( $post, array() );

		// Honor the one-time free-registration view pass, identically to the REST
		// resolver, so a user who just registered can read the article they
		// registered to access even when their migrated pre-registration IP views
		// put them over cap.
		$final         = $this->maybe_apply_free_registration_pass( $post, $final );
		$free_reg_pass = 'free_registration_pass' === ( $final['reason'] ?? '' );
		$final         = $this->maybe_apply_meter_opt_out( $post, $final );

		// Spend a meter slot exactly once, mirroring the REST resolver — for a
		// metered allow or when the free-registration pass fired.
		if ( 'allow' === $final['action'] && ( in_array( $final['reason'], array( 'meter', 'subscriber_meter' ), true ) || $free_reg_pass ) ) {
			$this->record_view( $post, array() );
		}
		$this->server_meter_cache[ $pid ] = $final;
		return $final;
	}

	/**
	 * Apply the one-time free-registration view pass to a not-yet-allowed
	 * decision, with identical semantics to the REST resolver
	 * (RestrictionsResolveController). A freshly registered free user is granted
	 * a transient (ppaccess_free_view_{uid}) so they can read the one article
	 * they registered to access, even if their migrated pre-registration IP
	 * views put them over cap.
	 *
	 * Fires only for a logged-in user with a non-allow decision who has no
	 * recorded meter views yet — this prevents the pass from overriding the
	 * meter on a second article read within the transient window. The transient
	 * is consumed (deleted) whether or not the pass is granted, so it works at
	 * most once.
	 *
	 * @param WP_Post             $post     WordPress post object.
	 * @param array<string,mixed> $decision Decision to potentially override.
	 * @return array<string,mixed> Overridden allow decision, or the input unchanged.
	 */
	public function maybe_apply_free_registration_pass( WP_Post $post, array $decision ): array {
		if ( 'allow' === ( $decision['action'] ?? '' ) ) {
			return $decision;
		}
		$user_id = get_current_user_id();
		if ( $user_id <= 0 ) {
			return $decision;
		}
		$transient_key = 'ppaccess_free_view_' . $user_id;
		if ( ! get_transient( $transient_key ) ) {
			return $decision;
		}

		$existing_views = $this->user_meter_views();
		$bucket         = (string) $post->post_type;
		$has_views      = ! empty( $existing_views[ $bucket ] ) || (
			(int) $this->settings->get( 'combined_restrictions', 0 ) && ! empty( array_filter( $existing_views ) )
		);

		// Consume the transient either way: granted once, or discarded as stale
		// once the user already has recorded views.
		delete_transient( $transient_key );

		if ( $has_views ) {
			return $decision;
		}
		return array(
			'action'         => 'allow',
			'reason'         => 'free_registration_pass',
			'required_level' => null,
		);
	}

	/**
	 * The level whose meter opt-out applies to this blocked decision, or null.
	 *
	 * See MeterOptOut::eligible_level() for which blocks qualify.
	 *
	 * @param WP_Post             $post     WordPress post object.
	 * @param array<string,mixed> $decision Decision.
	 * @param int|null            $user_id  Reader. Null means the current user.
	 * @return Level|null
	 */
	public function meter_opt_out_level( WP_Post $post, array $decision, ?int $user_id = null ): ?Level {
		if ( 'block' !== ( $decision['action'] ?? '' ) ) {
			return null;
		}
		$user_id ??= get_current_user_id();
		$rule      = $this->matching_restriction_rule( $post );
		return $this->meter_opt_out()->eligible_level(
			$decision,
			$user_id,
			(int) ( $rule['allowed'] ?? 0 ),
			$this->lapsed_free_level_for( $user_id > 0 ? Subscriber::for_user( $user_id ) : null )
		);
	}

	/**
	 * The free level a lapsed paid subscriber reads as, or 0.
	 *
	 * Lapsed access (Restrictions page) lets past-due, canceled, or expired
	 * subscribers on a paid level read whatever the chosen free level can.
	 *
	 * @param Subscriber|null $subscriber Reader's subscription.
	 * @return int Level id, or 0 when lapsed access does not apply.
	 */
	public function lapsed_free_level_for( ?Subscriber $subscriber ): int {
		if ( ! $subscriber || $subscriber->is_active() || 1 !== (int) $this->settings->get( 'lapsed_free_access_enabled', 0 ) ) {
			return 0;
		}
		$lapsed_level = (int) $this->settings->get( 'lapsed_free_access_level', 0 );
		$lapsed       = array( Subscriber::STATUS_PAST_DUE, Subscriber::STATUS_CANCELED, Subscriber::STATUS_EXPIRED );
		if ( $lapsed_level <= 0 || ! in_array( $subscriber->status(), $lapsed, true ) ) {
			return 0;
		}
		$current_level = $this->levels->find( $subscriber->level_id() );
		return ( $current_level && $current_level->price > 0 ) ? $lapsed_level : 0;
	}

	/**
	 * Let the reader through when they already chose to continue without
	 * upgrading or renewing — on this article, or on every article while
	 * their level remembers the choice.
	 *
	 * Only the blocks MeterOptOut::eligible_level() accepts are turned into a
	 * read: a used-up article limit, or a past-due payment. Any other block
	 * stands.
	 *
	 * @param WP_Post             $post     WordPress post object.
	 * @param array<string,mixed> $decision Decision to potentially override.
	 * @param int|null            $user_id  Reader. Null means the current user.
	 * @return array<string,mixed> Allow decision, or the input unchanged.
	 */
	public function maybe_apply_meter_opt_out( WP_Post $post, array $decision, ?int $user_id = null ): array {
		$user_id ??= get_current_user_id();
		$level     = $this->meter_opt_out_level( $post, $decision, $user_id );
		if ( ! $level || ! $this->meter_opt_out()->has_opted_out( $user_id, (int) $post->ID, $level ) ) {
			return $decision;
		}
		return array(
			'action'         => 'allow',
			'reason'         => MeterOptOut::REASON,
			'required_level' => $level->id,
		);
	}

	/**
	 * The meter opt-out store, built on first use.
	 *
	 * @return MeterOptOut
	 */
	public function meter_opt_out(): MeterOptOut {
		return $this->meter_opt_out ??= new MeterOptOut( $this->levels );
	}

	/**
	 * Whether the paywall for this request can be rendered server-side in
	 * the_content instead of being injected by the JS resolver.
	 *
	 * True only when: the paywall uses the inline layout, the decision is final
	 * (no client-side meter can change it), and the free-registration slide-up
	 * variant is not in play. The slide-up variant is mounted into the resolver's
	 * portal/mask wrapper for its layout, so it must stay on the JS path.
	 *
	 * @param WP_Post             $post     WordPress post object.
	 * @param array<string,mixed> $decision Decision from decide_server_side().
	 * @return bool
	 */
	public function can_render_paywall_server_side( WP_Post $post, array $decision ): bool {
		// A gift token can only be evaluated by the REST resolver — doing it here
		// would bake one reader's unlocked article into the full-page cache under
		// the gift URL. Stay on the JS path so the rendered page is the same for
		// everyone and the per-visitor decision happens in an uncacheable request.
		if ( ArticleGiftRedeemer::request_has_token() ) {
			return false;
		}
		if ( 'inline' !== (string) $this->settings->get( 'paywall_layout', 'inline' ) ) {
			return false;
		}
		if ( ! $this->is_final_decision( $post, $decision ) ) {
			return false;
		}
		if ( ! is_user_logged_in() && (int) $this->settings->get( 'paywall_free_registration_enabled', 0 ) === 1 ) {
			return false;
		}
		return true;
	}

	/**
	 * Whether a gated decision is final server-side — i.e. no client-side meter
	 * can change the outcome — so the paywall card can be rendered in PHP instead
	 * of being injected by the JS resolver after a REST round-trip.
	 *
	 * @param WP_Post             $post     WordPress post object.
	 * @param array<string,mixed> $decision Decision from decide_server_side().
	 * @return bool
	 */
	public function is_final_decision( WP_Post $post, array $decision ): bool {
		$action = (string) ( $decision['action'] ?? '' );
		if ( 'block' === $action ) {
			return true;
		}
		if ( 'defer' === $action ) {
			// A capped subscriber genuinely needs the meter to count uses.
			if ( 'subscriber_capped' === ( $decision['reason'] ?? '' ) ) {
				return false;
			}
			// The meter grants free views only while a positive cap remains. The
			// cap is the matching restriction rule's `allowed` value — the same
			// source decide_with_views() meters against (see meter_allows_with_cap,
			// which hard-blocks when cap <= 0). When it is zero the meter can never
			// grant a view for anyone — anonymous or logged-in, cookie or IP — so
			// the block is final and can be rendered server-side.
			$rule = $this->matching_restriction_rule( $post );
			$cap  = (int) ( $rule['allowed'] ?? 0 );
			return $cap <= 0;
		}
		return false;
	}

	/**
	 * Return the full filtered post content for the REST allow response so JS
	 * can swap in the full article after an IP/meter grant.
	 *
	 * @param WP_Post $post Post object.
	 * @return string|null Full content HTML, or null if empty.
	 */
	public function get_full_content( WP_Post $post ): ?string {
		if ( '' === trim( $post->post_content ) ) {
			return null;
		}
		$backup          = $GLOBALS['post'] ?? null;
		$GLOBALS['post'] = $post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		setup_postdata( $post );
		$content = apply_filters( 'the_content', get_the_content( null, false, $post ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core filter.
		if ( $backup instanceof WP_Post ) {
			$GLOBALS['post'] = $backup; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			setup_postdata( $backup );
		} else {
			wp_reset_postdata();
		}
		$content = trim( $content );
		return '' !== $content ? $content : null;
	}

	/**
	 * Get lead-in word count for a post.
	 * Checks for post-specific override first, falls back to site default.
	 *
	 * @param WP_Post $post WordPress post object.
	 * @return int Number of lead-in words.
	 */
	private function get_lead_in_count_for_post( WP_Post $post ): int {
		$override = get_post_meta( $post->ID, '_ppaccess_lead_in_words', true );
		if ( '' !== $override ) {
			return max( 0, (int) $override );
		}
		return max( 0, (int) $this->settings->get( 'lead_in_words', 75 ) );
	}

	/**
	 * Truncate HTML content to the first N words, preserving HTML structure.
	 *
	 * Walks the DOM accumulating words across text nodes and stops once the word
	 * budget is reached, truncating the text node it lands in at a word boundary
	 * and dropping everything after. Counting words (rather than block elements)
	 * makes the lead-in resilient to how the content was authored — a single
	 * pasted paragraph, many short paragraphs, or unstructured text all yield a
	 * consistent teaser length. Cost is a single DOM pass, same as before.
	 *
	 * @param string $content Post content HTML.
	 * @param int    $words   Number of words to keep.
	 * @return string Truncated HTML.
	 */
	private function truncate_to_lead_in( string $content, int $words ): string {
		if ( $words <= 0 ) {
			return '';
		}
		$doc = new \DOMDocument();
		libxml_use_internal_errors( true );
		$doc->loadHTML( '<?xml encoding="UTF-8"><div id="ppaccess-wrap">' . $content . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD );
		libxml_clear_errors();
		$doc->encoding = 'UTF-8';
		$wrap          = $doc->getElementById( 'ppaccess-wrap' );
		if ( ! $wrap ) {
			return $content;
		}

		$remaining = $words;
		$this->truncate_node_to_words( $wrap, $remaining );

		$output = '';
		foreach ( iterator_to_array( $wrap->childNodes ) as $node ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			$output .= $doc->saveHTML( $node );
		}
		return $output;
	}

	/**
	 * Recursively trim a node's children to a remaining word budget.
	 *
	 * Text nodes consume from the budget; once it runs out the offending text
	 * node is truncated at a word boundary and all later nodes are removed.
	 *
	 * @param \DOMNode $node      Node whose children are trimmed.
	 * @param int      $remaining Words still allowed (by reference).
	 * @return void
	 */
	private function truncate_node_to_words( \DOMNode $node, int &$remaining ): void {
		foreach ( iterator_to_array( $node->childNodes ) as $child ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			if ( $remaining <= 0 ) {
				$node->removeChild( $child );
				continue;
			}
			if ( XML_TEXT_NODE === $child->nodeType ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				$words = preg_split( '/\s+/', trim( (string) $child->nodeValue ), -1, PREG_SPLIT_NO_EMPTY ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				$words = is_array( $words ) ? $words : array();
				$count = count( $words );
				if ( $count <= $remaining ) {
					$remaining -= $count;
				} else {
					$child->nodeValue = implode( ' ', array_slice( $words, 0, $remaining ) ) . '…'; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
					$remaining        = 0;
				}
			} elseif ( XML_ELEMENT_NODE === $child->nodeType ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				$this->truncate_node_to_words( $child, $remaining );
			}
		}
	}

	/**
	 * Get the plugin settings instance.
	 *
	 * @return Settings Plugin settings.
	 */
	public function settings(): Settings {
		return $this->settings;
	}

	/**
	 * Whether a post is still inside its configured free window.
	 *
	 * The window is a global number of days after a post's publish date during
	 * which rule-restricted content stays free. Zero (the default) disables it.
	 * Uses the GMT publish time so the boundary is timezone-stable.
	 *
	 * @param WP_Post $post WordPress post object.
	 * @return bool True while the post is within the free window.
	 */
	private function post_in_free_window( WP_Post $post ): bool {
		$days = (int) $this->settings->get( 'free_window_days', 0 );
		if ( $days <= 0 ) {
			return false;
		}
		$published = get_post_time( 'U', true, $post );
		if ( ! is_int( $published ) || $published <= 0 ) {
			return false;
		}
		return time() < ( $published + ( $days * DAY_IN_SECONDS ) );
	}

	/**
	 * Server-side decision that does NOT consult the meter.
	 *
	 * Returns one of:
	 * - { action: 'allow', reason: 'override_free' | 'role_bypass' | 'bot_bypass' | 'ip_exception' | 'subscribed' | 'default_open' | 'free_window' }
	 * - { action: 'block', reason: 'override_require' | 'level_no_access' }
	 * - { action: 'defer', reason: 'in_scope' } — meter decision must run client-side via REST.
	 *
	 * @param WP_Post     $post    WordPress post object.
	 * @param int|null    $user_id Reader to decide for. Null means the current user.
	 * @param string|null $ip      Reader's IP for the exception check. Null means the request IP; an empty string skips the check.
	 * @return array<string,mixed> Decision array with action and reason.
	 */
	public function decide_server_side( WP_Post $post, ?int $user_id = null, ?string $ip = null ): array {
		$user_id ??= get_current_user_id();
		$decision = $this->decide_server_side_unopted( $post, $user_id, $ip );
		// A past-due block skips the meter, so a reader who chose to keep
		// reading is let through here rather than after it.
		if ( 'past_due' === ( $decision['reason'] ?? '' ) ) {
			$decision = $this->maybe_apply_meter_opt_out( $post, $decision, $user_id );
		}
		return $decision;
	}

	/**
	 * The server-side decision before a reader's opt-out is honoured.
	 *
	 * @param WP_Post     $post    WordPress post object.
	 * @param int         $user_id Reader to decide for.
	 * @param string|null $ip      Reader's IP for the exception check.
	 * @return array<string,mixed> Decision array with action and reason.
	 */
	private function decide_server_side_unopted( WP_Post $post, int $user_id, ?string $ip ): array {
		if ( $user_id > 0 ) {
			$bypass = (array) $this->settings->get( 'bypass_restriction_roles', array( 'administrator' ) );
			$user   = get_userdata( $user_id );
			if ( $user && array_intersect( (array) $user->roles, $bypass ) ) {
				return array(
					'action'         => 'allow',
					'reason'         => 'role_bypass',
					'required_level' => null,
				);
			}
		}

		$bypass_cats = (array) $this->settings->get( 'bypass_categories', array() );
		if ( ! empty( $bypass_cats ) ) {
			$post_cats = wp_get_post_terms( $post->ID, 'category', array( 'fields' => 'ids' ) );
			if ( ! is_wp_error( $post_cats ) && array_intersect( array_map( 'absint', $bypass_cats ), array_map( 'absint', (array) $post_cats ) ) ) {
				return array(
					'action'         => 'allow',
					'reason'         => 'category_bypass',
					'required_level' => null,
				);
			}
		}

		$bypass_tags = (array) $this->settings->get( 'bypass_tags', array() );
		if ( ! empty( $bypass_tags ) ) {
			$post_tags = wp_get_post_terms( $post->ID, 'post_tag', array( 'fields' => 'ids' ) );
			if ( ! is_wp_error( $post_tags ) && array_intersect( array_map( 'absint', $bypass_tags ), array_map( 'absint', (array) $post_tags ) ) ) {
				return array(
					'action'         => 'allow',
					'reason'         => 'tag_bypass',
					'required_level' => null,
				);
			}
		}

		$override = (string) get_post_meta( $post->ID, '_ppaccess_visibility', true );
		if ( 'always_free' === $override ) {
			return array(
				'action'         => 'allow',
				'reason'         => 'override_free',
				'required_level' => null,
			);
		}

		// Handle specific level requirements.
		if ( 'require_specific_levels' === $override ) {
			return $this->decide_specific_levels( $post, $user_id );
		}

		$in_scope = ( 'always_require' === $override ) || ( null !== $this->matching_restriction_rule( $post ) );

		if ( $this->ip_blocker->ip_is_in_exception( $ip ) ) {
			return array(
				'action'         => 'allow',
				'reason'         => 'ip_exception',
				'required_level' => null,
			);
		}

		if ( ! $in_scope ) {
			return array(
				'action'         => 'allow',
				'reason'         => 'default_open',
				'required_level' => null,
			);
		}

		// Deliberately below the scope check: an unrestricted post is allowed
		// either way, so verifying the crawler first only bought a DNS lookup to
		// reach the same answer. On these sites that is most of the traffic.
		//
		// The pre-filter exists so an operator whose edge already screens
		// crawlers can skip verification entirely — passing the verdict as the
		// default argument to ppaccess_bot_bypass evaluates it regardless of
		// what any hook would have said.
		$bot_bypass = apply_filters( 'ppaccess_bot_bypass_pre', null, $post );
		if ( null === $bot_bypass ) {
			$bot_bypass = $this->is_search_engine_bot();
		}
		if ( apply_filters( 'ppaccess_bot_bypass', (bool) $bot_bypass, $post ) ) {
			return array(
				'action'         => 'allow',
				'reason'         => 'bot_bypass',
				'required_level' => null,
			);
		}

		// Time-boxed free window: keep rule-restricted posts free for a configured
		// number of days after publish, then gate normally (paywall / free
		// registration). Explicitly gated posts are excluded — always_require is
		// filtered out here, and require_specific_levels already returned above —
		// so an editor's deliberate per-post gate always wins over the window.
		if ( 'always_require' !== $override && $this->post_in_free_window( $post ) ) {
			return array(
				'action'         => 'allow',
				'reason'         => 'free_window',
				'required_level' => null,
			);
		}

		if ( $user_id > 0 ) {
			$subscriber = Subscriber::for_user( $user_id );
			// A pending_confirmation user has an account but has not completed
			// payment. Hard-block them on in-scope content so they cannot
			// consume free meter reads while their checkout is incomplete.
			if ( $subscriber && Subscriber::STATUS_PENDING === $subscriber->status() ) {
				return array(
					'action'         => 'block',
					'reason'         => 'pending_checkout',
					'required_level' => null,
				);
			}
			foreach ( SubscriberAccess::addon_level_ids( $user_id ) as $addon_level_id ) {
				if ( 'unlimited' === $this->level_grants_access( $addon_level_id, $post )['grants'] ) {
					return array(
						'action'         => 'allow',
						'reason'         => 'addon',
						'required_level' => $addon_level_id,
					);
				}
			}
			// Group member access: inherit the owner's level if the member has no personal subscription.
			// This runs before the lapsed-access and past-due branches so that an
			// active group member always wins the group owner's access, even when
			// their own former paid subscription has lapsed.
			if ( ( ! $subscriber || ! $subscriber->is_active() ) ) {
				$group = GroupAccount::for_user( $user_id );
				if ( $group && GroupAccount::MEMBER_STATUS_ACTIVE === get_user_meta( $user_id, GroupAccount::USER_META_STATUS, true ) ) {
					$owner_subscriber = Subscriber::for_user( $group->owner_id );
					if ( $owner_subscriber && $owner_subscriber->is_active() ) {
						$level_id = (int) $owner_subscriber->level_id();
						$grant    = $this->level_grants_access( $level_id, $post );
						if ( 'unlimited' === $grant['grants'] ) {
							return array(
								'action'         => 'allow',
								'reason'         => 'group_member',
								'required_level' => $level_id,
							);
						}
						// The inherited level has a finite quota — meter the
						// member exactly like a personal subscriber on that
						// level. The count is tracked against the member's own
						// user meta, so each seat gets its own allowance.
						// Without this branch a capped level silently fell
						// through and members got no group access at all, while
						// a solo subscriber on the same level could read up to
						// the cap.
						if ( 'capped' === $grant['grants'] ) {
							return array(
								'action'         => 'defer',
								'reason'         => 'subscriber_capped',
								'required_level' => $level_id,
								'cap'            => (int) $grant['allowed'],
								'rule'           => $grant['rule'],
							);
						}
					}
				}
			}
			// Lapsed access: optionally let past_due / canceled / expired
			// subscribers who were on a paid level see exactly what the
			// configured free level can access (nothing is mutated — this only
			// widens what they can read). Runs after the group-member check so a
			// group member is never downgraded to the free level's metered cap.
			$lapsed_free_level = $this->lapsed_free_level_for( $subscriber );
			$lapsed_free       = $lapsed_free_level > 0;
			if ( $lapsed_free ) {
				$lapsed_grant = $this->level_grants_access( $lapsed_free_level, $post );
				if ( 'unlimited' === $lapsed_grant['grants'] ) {
					return array(
						'action'         => 'allow',
						'reason'         => 'lapsed_free_access',
						'required_level' => $lapsed_free_level,
					);
				}
				if ( 'capped' === $lapsed_grant['grants'] ) {
					return array(
						'action'         => 'defer',
						'reason'         => 'subscriber_capped',
						'required_level' => $lapsed_free_level,
						'cap'            => (int) $lapsed_grant['allowed'],
						'rule'           => $lapsed_grant['rule'],
					);
				}
				// No grant on the free level for this post — fall through to
				// the global meter, exactly like a free-level subscriber.
			}
			// Past-due subscribers have failed payment — hard-block immediately,
			// do not fall through to the meter (unless lapsed-free access applies).
			if ( $subscriber && Subscriber::STATUS_PAST_DUE === $subscriber->status() && ! $lapsed_free ) {
				$level_id = $subscriber->level_id();
				return array(
					'action'         => 'block',
					'reason'         => 'past_due',
					'required_level' => $level_id > 0 ? $level_id : null,
				);
			}

			if ( $subscriber && $subscriber->is_active() ) {
				$level_id = (int) $subscriber->level_id();
				$grant    = $this->level_grants_access( $level_id, $post );
				if ( 'unlimited' === $grant['grants'] ) {
					return array(
						'action'         => 'allow',
						'reason'         => 'subscribed',
						'required_level' => $level_id,
					);
				}
				if ( 'capped' === $grant['grants'] ) {
					// Subscriber has a finite quota for this rule — meter must run client-side.
					return array(
						'action'         => 'defer',
						'reason'         => 'subscriber_capped',
						'required_level' => $level_id,
						'cap'            => (int) $grant['allowed'],
						'rule'           => $grant['rule'],
					);
				}
				// No matching rule on their level — check if this is a free-level subscriber.
				// If so, fall through to the global meter rather than hard-blocking.
				$level = $this->levels->find( $level_id );
				if ( ! $level || $level->price > 0 ) {
					return array(
						'action'         => 'block',
						'reason'         => 'level_no_access',
						'required_level' => $level_id,
					);
				}
				// Free-level subscriber: defer to global meter below.
			}
		}

		if ( 'always_require' === $override ) {
			return array(
				'action'         => 'block',
				'reason'         => 'override_require',
				'required_level' => null,
			);
		}

		return array(
			'action'         => 'defer',
			'reason'         => 'in_scope',
			'required_level' => null,
		);
	}

	/**
	 * Decide access when specific levels are required for this post.
	 * Returns allow if subscriber has one of the allowed levels,
	 * block otherwise (with no free/meter fallback).
	 *
	 * @param WP_Post $post    WordPress post object.
	 * @param int     $user_id Current user ID.
	 * @return array<string,mixed> Decision array with action and reason.
	 */
	private function decide_specific_levels( WP_Post $post, int $user_id ): array {
		$allowed_level_ids = (array) get_post_meta( $post->ID, '_ppaccess_allowed_levels', true );
		if ( empty( $allowed_level_ids ) ) {
			// No levels specified, treat as standard always_require.
			return array(
				'action'         => 'block',
				'reason'         => 'override_require',
				'required_level' => null,
				'allowed_levels' => array(),
			);
		}

		if ( $user_id <= 0 ) {
			// Anonymous user — hard block, show which levels are needed.
			return array(
				'action'         => 'block',
				'reason'         => 'specific_levels_required',
				'required_level' => null,
				'allowed_levels' => $allowed_level_ids,
			);
		}

		$allowed = array_map( 'intval', $allowed_level_ids );

		$subscriber = Subscriber::for_user( $user_id );
		if ( $subscriber && $subscriber->is_active() ) {
			$user_level_id = (int) $subscriber->level_id();
			if ( in_array( $user_level_id, $allowed, true ) ) {
				// User has one of the allowed levels.
				return array(
					'action'         => 'allow',
					'reason'         => 'specific_level_matched',
					'required_level' => $user_level_id,
					'allowed_levels' => $allowed_level_ids,
				);
			}
		}

		$addon_match = array_values( array_intersect( SubscriberAccess::addon_level_ids( $user_id ), $allowed ) );
		if ( array() !== $addon_match ) {
			return array(
				'action'         => 'allow',
				'reason'         => 'addon',
				'required_level' => $addon_match[0],
				'allowed_levels' => $allowed_level_ids,
			);
		}

		// Group inheritance: an active group member's effective level is the
		// owner's level — members have no personal subscription of their own
		// (it's cancelled on joining), so without this check a member of a
		// group on an allowed level was hard-blocked as if unsubscribed.
		$group = GroupAccount::for_user( $user_id );
		if ( $group && GroupAccount::MEMBER_STATUS_ACTIVE === get_user_meta( $user_id, GroupAccount::USER_META_STATUS, true ) ) {
			$owner_subscriber = Subscriber::for_user( $group->owner_id );
			if ( $owner_subscriber && $owner_subscriber->is_active() ) {
				$owner_level_id = (int) $owner_subscriber->level_id();
				if ( in_array( $owner_level_id, $allowed, true ) ) {
					return array(
						'action'         => 'allow',
						'reason'         => 'group_member',
						'required_level' => $owner_level_id,
						'allowed_levels' => $allowed_level_ids,
					);
				}
			}
		}

		if ( ! $subscriber || ! $subscriber->is_active() ) {
			// No active subscription (and no qualifying group) — hard block.
			return array(
				'action'         => 'block',
				'reason'         => 'specific_levels_required',
				'required_level' => null,
				'allowed_levels' => $allowed_level_ids,
			);
		}

		// User has a subscription but not an allowed level.
		return array(
			'action'         => 'block',
			'reason'         => 'level_no_access',
			'required_level' => (int) $subscriber->level_id(),
			'allowed_levels' => $allowed_level_ids,
		);
	}

	/**
	 * Final decision combining server-side checks + a client-submitted views map.
	 * Called from the /restrictions/resolve REST endpoint.
	 *
	 * For anonymous visitors $viewed_content comes from the resolver's localStorage.
	 * For logged-in subscribers we ignore that and read from user meta instead, so
	 * clearing browser data can't extend a capped subscriber's quota.
	 *
	 * Shape (mirrors LP):
	 *   [ 'post' => [ 12 => 1714000000, 34 => 1714000000 ], 'page' => [...] ]
	 *
	 * Returns same shape as decide_server_side() with action in allow|block.
	 *
	 * @param WP_Post             $post           WordPress post object.
	 * @param array<string,mixed> $viewed_content Client-submitted views map.
	 * @return array<string,mixed> Decision array with action and reason.
	 */
	public function decide_with_views( WP_Post $post, array $viewed_content ): array {
		$decision = $this->decide_server_side( $post );
		if ( 'defer' !== $decision['action'] ) {
			return $decision;
		}

		// Capped subscriber path — server-authoritative meter against their level cap.
		if ( 'subscriber_capped' === $decision['reason'] ) {
			$cap   = (int) ( $decision['cap'] ?? 0 );
			$views = $this->user_meter_views();
			if ( $cap <= 0 ) {
				return array(
					'action'         => 'block',
					'reason'         => 'level_cap_exceeded',
					'required_level' => $decision['required_level'] ?? null,
				);
			}
			if ( $this->meter_allows_with_cap( $post, $views, $cap ) ) {
				return array(
					'action'         => 'allow',
					'reason'         => 'subscriber_meter',
					'required_level' => $decision['required_level'] ?? null,
				);
			}
			return array(
				'action'         => 'block',
				'reason'         => 'level_cap_exceeded',
				'required_level' => $decision['required_level'] ?? null,
			);
		}

		$user_id    = get_current_user_id();
		$ip_enabled = (int) $this->settings->get( 'ip_blocker_enabled', 0 );

		// -----------------------------------------------------------------------
		// IP-meter-as-sole-gate path.
		//
		// When IP protection is enabled, the IP meter is the ONLY gate for:
		// - anonymous visitors (user_id = 0)
		// - logged-in users without a paid subscription (free accounts)
		//
		// The restriction rule's `allowed` cap is used as the threshold — no
		// separate IP threshold setting exists.
		// -----------------------------------------------------------------------
		$rule   = $this->matching_restriction_rule( $post );
		$ip_cap = (int) ( $rule['allowed'] ?? 0 );

		if ( $ip_enabled ) {
			if ( $user_id <= 0 ) {
				// Anonymous: use IP-stored views directly.
				$ip_views = $this->ip_blocker->get_views();
				if ( $this->meter_allows_with_cap( $post, $ip_views, $ip_cap ) ) {
					return array(
						'action'         => 'allow',
						'reason'         => 'meter',
						'required_level' => null,
					);
				}
				return array(
					'action'         => 'block',
					'reason'         => 'restriction_match',
					'required_level' => null,
				);
			}

			// Logged-in free/unsubscribed user: use user-meta views only.
			// IP views are separate - logging out gives fresh IP-based quota.
			if ( ! $this->ip_blocker->current_user_is_paid_subscriber_public() ) {
				$views = $this->user_meter_views();
				// Only add migrated views from before registration.
				$migrated = $this->ip_blocker->migrated_views_for_user( $user_id );
				if ( $migrated > 0 ) {
					$views = $this->pad_viewed_content_with_ip_views( $views, $migrated, $post );
				}
				if ( $this->meter_allows_with_cap( $post, $views, $ip_cap ) ) {
					return array(
						'action'         => 'allow',
						'reason'         => 'meter',
						'required_level' => null,
					);
				}
				return array(
					'action'         => 'block',
					'reason'         => 'restriction_match',
					'required_level' => null,
				);
			}
		}

		// -----------------------------------------------------------------------
		// Standard path (IP protection off, or paid subscriber).
		// -----------------------------------------------------------------------
		$cap          = $ip_cap;
		$views_to_use = $user_id > 0 ? $this->user_meter_views() : $viewed_content;

		// For logged-in free/unsubscribed users, factor in any IP views they
		// accumulated before registering so registering doesn't reset their quota.
		if ( $user_id > 0 && $ip_enabled ) {
			$migrated = $this->ip_blocker->migrated_views_for_user( $user_id );
			if ( $migrated > 0 ) {
				$views_to_use = $this->pad_viewed_content_with_ip_views( $views_to_use, $migrated, $post );
			}
		}

		if ( $this->meter_allows_with_cap( $post, $views_to_use, $cap ) ) {
			return $this->ip_blocker->maybe_block(
				array(
					'action'         => 'allow',
					'reason'         => 'meter',
					'required_level' => null,
				),
				$post
			);
		}
		return array(
			'action'         => 'block',
			'reason'         => 'restriction_match',
			'required_level' => null,
		);
	}

	/**
	 * Update the views map after granting meter access.
	 *
	 * For anonymous visitors we mutate and return the client-submitted map (the
	 * resolver writes it back to localStorage). For logged-in users we update
	 * user meta directly and return an empty map so the resolver doesn't
	 * overwrite the subscriber's authoritative state with whatever they had
	 * cached from a previous visit.
	 *
	 * @param WP_Post             $post           WordPress post object.
	 * @param array<string,mixed> $viewed_content Client-submitted views map.
	 * @return array<string,mixed> Updated views map.
	 */
	public function record_view( WP_Post $post, array $viewed_content ): array {
		$user_id = get_current_user_id();
		if ( $user_id > 0 ) {
			$subscriber = Subscriber::for_user( $user_id );
			// Paid subscribers: track views in user_meta only.
			if ( $subscriber && $subscriber->is_active() ) {
				$views = $this->user_meter_views();
				$views = $this->add_view_to_map( $post, $views );
				update_user_meta( $user_id, Subscriber::META_METER_VIEWS, $views );
				return array();
			}
			// Logged-in free/unsubscribed users: track ONLY in user_meta.
			// IP views are separate — logging out gives fresh IP-based quota.
			if ( ! $this->ip_blocker->current_user_is_paid_subscriber_public() ) {
				$views = $this->user_meter_views();
				$views = $this->add_view_to_map( $post, $views );
				update_user_meta( $user_id, Subscriber::META_METER_VIEWS, $views );
				return array();
			}
		}
		// Anonymous meter consumption — stamp the IP blocker.
		$this->ip_blocker->record_view( $post );
		return $this->add_view_to_map( $post, $viewed_content );
	}

	/**
	 * Add a view entry for the given post to the views map.
	 *
	 * @param WP_Post             $post  WordPress post object.
	 * @param array<string,mixed> $views Current views map.
	 * @return array<string,mixed> Updated views map.
	 */
	private function add_view_to_map( WP_Post $post, array $views ): array {
		$bucket = (string) $post->post_type;
		if ( ! isset( $views[ $bucket ] ) || ! is_array( $views[ $bucket ] ) ) {
			$views[ $bucket ] = array();
		}
		$views[ $bucket ][ (int) $post->ID ] = $this->view_expiry();
		return $views;
	}

	/**
	 * Get the meter views map for the current logged-in user from user meta.
	 *
	 * @return array<string,mixed> Views map keyed by post type.
	 */
	public function user_meter_views(): array {
		$user_id = get_current_user_id();
		if ( $user_id <= 0 ) {
			return array();
		}
		$raw = get_user_meta( $user_id, Subscriber::META_METER_VIEWS, true );
		return is_array( $raw ) ? $raw : array();
	}

	/**
	 * Calculate the expiry timestamp for a new view based on the meter period setting.
	 *
	 * @return int Unix timestamp when the view expires.
	 */
	private function view_expiry(): int {
		$value = max( 1, (int) $this->settings->get( 'meter_period_value', 30 ) );
		$unit  = (string) $this->settings->get( 'meter_period_unit', 'days' );
		$map   = array(
			'hours'  => 'hours',
			'days'   => 'days',
			'weeks'  => 'weeks',
			'months' => 'months',
		);
		$unit  = $map[ $unit ] ?? 'days';
		$ts    = strtotime( '+' . $value . ' ' . $unit );
		return false !== $ts ? $ts : ( time() + DAY_IN_SECONDS * 30 );
	}

	/**
	 * Wrapper for IpBlocker::get_views() — used when building IP-based viewed_content maps.
	 *
	 * @return array<string,mixed> IP-based views map.
	 */
	public function ip_blocker_get_views(): array {
		return $this->ip_blocker->get_views();
	}

	/**
	 * Pad the viewed_content map with synthetic entries representing views
	 * the user made before they registered (tracked by IP). This ensures
	 * that registering doesn't silently reset their meter quota.
	 */
	/**
	 * Pad the viewed_content map with synthetic entries representing views
	 * the user made before they registered (tracked by IP). This ensures
	 * that registering doesn't silently reset their meter quota.
	 *
	 * @param array<string,mixed> $viewed_content Existing views map.
	 * @param int                 $count          Number of IP views to inject.
	 * @param WP_Post             $post           WordPress post object.
	 * @return array<string,mixed> Padded views map.
	 */
	private function pad_viewed_content_with_ip_views( array $viewed_content, int $count, WP_Post $post ): array {
		$bucket = (string) $post->post_type;
		if ( ! isset( $viewed_content[ $bucket ] ) ) {
			$viewed_content[ $bucket ] = array();
		}
		$expires = time() + $this->window_seconds_for_padding();
		for ( $i = 1; $i <= $count; $i++ ) {
			// Use negative IDs as synthetic keys — real post IDs are always positive.
			$fake_id = -$i;
			if ( ! isset( $viewed_content[ $bucket ][ $fake_id ] ) ) {
				$viewed_content[ $bucket ][ $fake_id ] = $expires;
			}
		}
		return $viewed_content;
	}

	/**
	 * Return the meter window duration in seconds, used when padding IP views.
	 *
	 * @return int Number of seconds in the meter window.
	 */
	private function window_seconds_for_padding(): int {
		$value = max( 1, (int) $this->settings->get( 'meter_period_value', 30 ) );
		$unit  = (string) $this->settings->get( 'meter_period_unit', 'days' );
		$map   = array(
			'hours'  => 'hours',
			'days'   => 'days',
			'weeks'  => 'weeks',
			'months' => 'months',
		);
		$unit  = $map[ $unit ] ?? 'days';
		$ts    = strtotime( '+' . $value . ' ' . $unit );
		return $ts ? $ts - time() : DAY_IN_SECONDS * 30;
	}

	/**
	 * Determine if the meter allows access given a cap and the current views.
	 *
	 * @param WP_Post             $post           WordPress post object.
	 * @param array<string,mixed> $viewed_content Views map to count against.
	 * @param int                 $cap            Maximum allowed views.
	 * @return bool True if access is allowed, false if cap exceeded.
	 */
	private function meter_allows_with_cap( WP_Post $post, array $viewed_content, int $cap ): bool {
		if ( $cap <= 0 ) {
			return false;
		}

		$now      = time();
		$bucket   = (string) $post->post_type;
		$combined = (int) $this->settings->get( 'combined_restrictions', 0 );

		// Already viewed (and not expired) → still allowed; this view doesn't cost.
		if ( $combined ) {
			foreach ( (array) $viewed_content as $items ) {
				if ( is_array( $items ) && isset( $items[ $post->ID ] ) && (int) $items[ $post->ID ] > $now ) {
					return true;
				}
			}
		} elseif ( isset( $viewed_content[ $bucket ][ $post->ID ] ) && (int) $viewed_content[ $bucket ][ $post->ID ] > $now ) {
			return true;
		}

		// Count distinct unexpired views.
		$total = 0;
		if ( $combined ) {
			foreach ( (array) $viewed_content as $items ) {
				if ( ! is_array( $items ) ) {
					continue;
				}
				foreach ( $items as $expiry ) {
					if ( (int) $expiry > $now ) {
						++$total;
					}
				}
			}
		} else {
			$items = (array) ( $viewed_content[ $bucket ] ?? array() );
			foreach ( $items as $expiry ) {
				if ( (int) $expiry > $now ) {
					++$total;
				}
			}
		}

		return $total < $cap;
	}

	/**
	 * Wrap the server-side lead-in so the WSJ/NYT-style fade gradient applies.
	 *
	 * The JS resolver wraps the lead-in in .ppaccess-paywall-leadin with the
	 * fade color set inline (see restriction-resolver.js). The server-side
	 * render path (logged-in metered/capped subscribers, and the upgrade box)
	 * must do the same, or the fade only shows on the JS-rendered subscribe box.
	 *
	 * @param string $lead_in_html Truncated lead-in HTML.
	 * @return string Wrapped lead-in, or the input unchanged when empty.
	 */
	private function wrap_lead_in_fade( string $lead_in_html ): string {
		if ( '' === trim( $lead_in_html ) ) {
			return $lead_in_html;
		}
		$fade = (string) $this->settings->get( 'paywall_fade_color', '#ffffff' );
		return '<div class="ppaccess-paywall-leadin" style="--ppaccess-fade-color:' . esc_attr( $fade ) . '">' . $lead_in_html . '</div>';
	}

	/**
	 * Render the lead-in fallback for non-JS clients (and as the source the
	 * resolver JS uses when building the in-content paywall prompt).
	 *
	 * @param WP_Post $post WordPress post object.
	 * @return string Lead-in HTML.
	 */
	public function lead_in_html( WP_Post $post ): string {
		$count = $this->get_lead_in_count_for_post( $post );
		if ( $count <= 0 ) {
			return '';
		}
		$raw = (string) $post->post_content;
		if ( '' === trim( $raw ) ) {
			return '';
		}

		if ( has_blocks( $raw ) ) {
			$blocks = parse_blocks( $raw );
			$out    = '';
			$kept   = 0;
			foreach ( $blocks as $block ) {
				$name = (string) ( $block['blockName'] ?? '' );
				if ( '' === $name ) {
					continue;
				}
				$rendered = trim( (string) render_block( $block ) );
				if ( '' === $rendered ) {
					continue;
				}
				$out .= $rendered;
				++$kept;
				if ( $kept >= $count ) {
					break;
				}
			}
			if ( '' !== trim( $out ) ) {
				return $out;
			}
		}

		$paragraphs = preg_split( '/(?:\R{2,}|<\/p>)/i', $raw );
		if ( ! is_array( $paragraphs ) ) {
			return '';
		}
		$kept = array_slice( array_filter( array_map( 'trim', $paragraphs ) ), 0, $count );
		if ( empty( $kept ) ) {
			return '';
		}
		$html = '';
		foreach ( $kept as $p ) {
			if ( false !== strpos( $p, '<' ) ) {
				$html .= $p . ( str_ends_with( $p, '>' ) ? '' : '</p>' );
			} else {
				$html .= '<p>' . wp_kses_post( $p ) . '</p>';
			}
		}
		return wpautop( $html );
	}

	/**
	 * Build the data array that drives the paywall card.
	 *
	 * Empty settings fall through to built-in defaults so admins only override
	 * what they want to change. Run through `ppaccess_paywall_card_data` so
	 * developers can mutate any field without owning the entire HTML.
	 *
	 * @param WP_Post             $post     WordPress post object.
	 * @param array<string,mixed> $decision Decision array from decide_server_side().
	 * @return array<string,mixed> Paywall card data.
	 */
	public function build_paywall_data( WP_Post $post, array $decision ): array {
		$context = array();
		$level   = $this->meter_opt_out_level( $post, $decision );
		if ( $level ) {
			$context['meter_opt_out'] = array(
				'label'   => MeterOptOut::label( $level ),
				'post_id' => (int) $post->ID,
				'nonce'   => wp_create_nonce( MeterOptOut::nonce_action( (int) $post->ID ) ),
				'url'     => (string) get_permalink( $post ),
			);
		}
		return $this->paywall_builder->build( $post, $decision, $context );
	}

	/**
	 * Render the full paywall card HTML for a post.
	 *
	 * @param WP_Post             $post     WordPress post object.
	 * @param array<string,mixed> $decision Decision array from decide_server_side().
	 * @return string Rendered paywall card HTML.
	 */
	public function paywall_card_html( WP_Post $post, array $decision ): string {
		$data   = $this->build_paywall_data( $post, $decision );
		$layout = (string) ( $data['layout'] ?? 'inline' );
		$file   = 'modal' === $layout ? 'paywall-card-modal.php' : 'paywall-card.php';

		$paywall_error = null;
		ob_start();
		try {
			do_action( 'ppaccess_before_paywall', $post, $decision );

			$theme_template = locate_template( array( 'paywall-project-access/' . $file ) );
			$template       = '' !== $theme_template ? $theme_template : PPACCESS_PLUGIN_DIR . 'templates/' . $file;

			if ( file_exists( $template ) ) {
				include $template;
			}

			do_action( 'ppaccess_after_paywall', $post, $decision );
		} catch ( \Throwable $e ) {
			$paywall_error = $e;
		} finally {
			$html = (string) ob_get_clean();
		}

		if ( null !== $paywall_error ) {
			return '<div style="background:#fff3cd;border:1px solid #ffc107;padding:12px;margin:12px 0;font-family:monospace;font-size:13px;"><strong>PPAccess paywall_card_html error:</strong><br>' . esc_html( $paywall_error->getMessage() ) . '<br><em>' . esc_html( $paywall_error->getFile() . ':' . $paywall_error->getLine() ) . '</em><br><pre style="overflow:auto;max-height:200px">' . esc_html( $paywall_error->getTraceAsString() ) . '</pre></div>';
		}

		return (string) apply_filters( 'ppaccess_paywall_card_html', $html, $data, $post, $decision );
	}

	/**
	 * Evaluate the level's access_rules against the post.
	 *
	 * Walks every matching rule and picks the most permissive outcome:
	 *   - any rule with allowed = -1 — unlimited
	 *   - else any rule with allowed >= 1 — capped, allowed = max(N)
	 *   - else (only 0s matched, or nothing matched) — block
	 *
	 * Returns:
	 *   [ 'grants' => 'unlimited'|'capped'|'block', 'allowed' => int, 'rule' => array|null ]
	 *
	 * @param int     $level_id WordPress level ID.
	 * @param WP_Post $post     WordPress post object.
	 * @return array<string,mixed> Grant result with grants, allowed, and rule keys.
	 */
	public function level_grants_access( int $level_id, WP_Post $post ): array {
		$denied = array(
			'grants'  => 'block',
			'allowed' => 0,
			'rule'    => null,
		);
		if ( $level_id <= 0 ) {
			return $denied;
		}
		$level = $this->levels->find( $level_id );
		if ( ! $level ) {
			return $denied;
		}

		$rules = is_array( $level->access_rules ) ? $level->access_rules : array();
		if ( empty( $rules ) ) {
			// Back-compat: a paid level with `post_types` and no rules = unlimited for those types.
			// Free levels with no rules get no special grant — the global meter handles them.
			// An add-on opens only what it is given, so with no rules it opens nothing.
			if ( ! $level->addon && ! ( $level->price <= 0 ) && in_array( $post->post_type, (array) $level->post_types, true ) ) {
				return array(
					'grants'  => 'unlimited',
					'allowed' => -1,
					'rule'    => null,
				);
			}
			return $denied;
		}

		$best_capped = null; // [ allowed => int, rule => array ]
		$saw_zero    = false;

		foreach ( $rules as $rule ) {
			if ( ! is_array( $rule ) ) {
				continue;
			}
			$rule_pt = isset( $rule['post_type'] ) ? (string) $rule['post_type'] : '';
			if ( $rule_pt !== $post->post_type ) {
				continue;
			}
			$term_id  = isset( $rule['term'] ) ? (int) $rule['term'] : 0;
			$taxonomy = isset( $rule['taxonomy'] ) ? (string) $rule['taxonomy'] : '';
			if ( $term_id > 0 && '' !== $taxonomy ) {
				$assigned = wp_get_post_terms( $post->ID, $taxonomy, array( 'fields' => 'ids' ) );
				if ( is_wp_error( $assigned ) || ! in_array( $term_id, array_map( 'absint', (array) $assigned ), true ) ) {
					continue;
				}
			}
			$allowed = isset( $rule['allowed'] ) ? (int) $rule['allowed'] : -1;

			if ( -1 === $allowed ) {
				return array(
					'grants'  => 'unlimited',
					'allowed' => -1,
					'rule'    => $rule,
				);
			}
			if ( 0 === $allowed ) {
				$saw_zero = true;
				continue;
			}
			if ( $allowed > 0 && ( null === $best_capped || $allowed > $best_capped['allowed'] ) ) {
				$best_capped = array(
					'allowed' => $allowed,
					'rule'    => $rule,
				);
			}
		}

		if ( null !== $best_capped ) {
			return array(
				'grants'  => 'capped',
				'allowed' => $best_capped['allowed'],
				'rule'    => $best_capped['rule'],
			);
		}
		if ( $saw_zero ) {
			return $denied;
		}
		return $denied;
	}

	/**
	 * Whether this post is content the paywall covers at all — either through an
	 * explicit per-post gate or by matching a configured restriction rule.
	 *
	 * This is the "could a non-subscriber ever be blocked here?" question, asked
	 * without reference to who is currently reading. Features that only make
	 * sense on gateable content (gift links) use it to stay off pages like My
	 * Account, which are singular but were never paywalled.
	 *
	 * @param WP_Post $post WordPress post object.
	 * @return bool True when the post is in the paywall's scope.
	 */
	public function post_is_in_scope( WP_Post $post ): bool {
		$override = (string) get_post_meta( $post->ID, '_ppaccess_visibility', true );
		if ( 'always_free' === $override ) {
			return false;
		}
		if ( in_array( $override, array( 'always_require', 'require_specific_levels' ), true ) ) {
			return true;
		}
		return null !== $this->matching_restriction_rule( $post );
	}

	/**
	 * Find the first content_restrictions row that matches this post.
	 *
	 * @param WP_Post $post WordPress post object.
	 * @return array<string,mixed>|null Matching rule or null if none found.
	 */
	public function matching_restriction_rule( WP_Post $post ): ?array {
		$rules = (array) $this->settings->get( 'content_restrictions', array() );

		foreach ( $rules as $rule ) {
			if ( ! is_array( $rule ) ) {
				continue;
			}
			$rule_pt = isset( $rule['post_type'] ) ? (string) $rule['post_type'] : '';
			if ( $rule_pt !== $post->post_type ) {
				continue;
			}
			$term_id  = isset( $rule['term'] ) ? (int) $rule['term'] : 0;
			$taxonomy = isset( $rule['taxonomy'] ) ? (string) $rule['taxonomy'] : '';
			if ( $term_id > 0 && '' !== $taxonomy ) {
				$assigned = wp_get_post_terms( $post->ID, $taxonomy, array( 'fields' => 'ids' ) );
				if ( is_wp_error( $assigned ) || ! in_array( $term_id, array_map( 'absint', (array) $assigned ), true ) ) {
					continue;
				}
			}
			return $rule;
		}
		return null;
	}

	/**
	 * Whether this request is a crawler we are willing to let through.
	 *
	 * Delegates to BotVerifier, which caches per IP and bounds every lookup.
	 * The work used to happen inline here via gethostbyaddr(), which PHP cannot
	 * time out — a single unresponsive PTR authority held a PHP worker for as
	 * long as the system resolver kept retrying.
	 *
	 * @return bool
	 */
	private function is_search_engine_bot(): bool {
		if ( ! $this->settings->get( 'bot_bypass_enabled', 1 ) ) {
			return false;
		}
		$bot = $this->bots()->claimed_bot( \PaywallProjectAccess\Support\Request::user_agent() );
		if ( '' === $bot ) {
			return false;
		}
		// Operators who trust their edge to filter spoofed crawlers can skip
		// verification; the claim is then taken at face value.
		if ( ! $this->settings->get( 'bot_bypass_reverse_dns', 1 ) ) {
			return true;
		}
		return $this->bots()->verify( $bot, \PaywallProjectAccess\Support\Request::remote_ip() );
	}

	/**
	 * Lazily-built crawler verifier.
	 *
	 * @return BotVerifier
	 */
	private function bots(): BotVerifier {
		if ( null === $this->bot_verifier ) {
			$this->bot_verifier = new BotVerifier();
		}
		return $this->bot_verifier;
	}
}
