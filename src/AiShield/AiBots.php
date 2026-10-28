<?php
/**
 * AiBots — the AI crawlers AI Shield knows how to turn away.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\AiShield;

/**
 * The one list of AI crawlers, and the search crawlers that must never join it.
 *
 * New AI bots appear every few months; adding one here is the whole change.
 * Sites store the bots they chose to let through rather than the ones they
 * block, so a bot added in an update is blocked on every site that has the
 * shield on, without anyone re-saving the settings.
 *
 * @package PaywallProjectAccess\AiShield
 */
final class AiBots {

	/** Crawlers that collect content to train models. */
	public const GROUP_TRAINING = 'training';

	/** Fetchers that read a page for an AI answer, search result or assistant. */
	public const GROUP_SEARCH = 'search';

	/**
	 * The catalogue, in the order robots.txt lists it.
	 *
	 * `robots_only` marks a token that exists only as a robots.txt switch: no
	 * crawler sends it as a User-Agent. Google-Extended and Applebot-Extended
	 * are read by Googlebot and Applebot themselves, so a Cloudflare rule
	 * matching them against the User-Agent could only ever catch the search
	 * crawlers. They are left out of that rule.
	 *
	 * @var array<int,array{token:string,operator:string,group:string,robots_only?:bool}>
	 */
	private const BOTS = array(
		array(
			'token'    => 'GPTBot',
			'operator' => 'OpenAI',
			'group'    => self::GROUP_TRAINING,
		),
		array(
			'token'    => 'ClaudeBot',
			'operator' => 'Anthropic',
			'group'    => self::GROUP_TRAINING,
		),
		array(
			'token'    => 'anthropic-ai',
			'operator' => 'Anthropic',
			'group'    => self::GROUP_TRAINING,
		),
		array(
			'token'       => 'Google-Extended',
			'operator'    => 'Google Gemini',
			'group'       => self::GROUP_TRAINING,
			'robots_only' => true,
		),
		array(
			'token'       => 'Applebot-Extended',
			'operator'    => 'Apple Intelligence',
			'group'       => self::GROUP_TRAINING,
			'robots_only' => true,
		),
		array(
			'token'    => 'meta-externalagent',
			'operator' => 'Meta',
			'group'    => self::GROUP_TRAINING,
		),
		array(
			'token'    => 'CCBot',
			'operator' => 'Common Crawl',
			'group'    => self::GROUP_TRAINING,
		),
		array(
			'token'    => 'Bytespider',
			'operator' => 'ByteDance',
			'group'    => self::GROUP_TRAINING,
		),
		array(
			'token'    => 'Amazonbot',
			'operator' => 'Amazon',
			'group'    => self::GROUP_TRAINING,
		),
		array(
			'token'    => 'cohere-ai',
			'operator' => 'Cohere',
			'group'    => self::GROUP_TRAINING,
		),
		array(
			'token'    => 'cohere-training-data-crawler',
			'operator' => 'Cohere',
			'group'    => self::GROUP_TRAINING,
		),
		array(
			'token'    => 'Diffbot',
			'operator' => 'Diffbot',
			'group'    => self::GROUP_TRAINING,
		),
		array(
			'token'    => 'Omgilibot',
			'operator' => 'Webz.io',
			'group'    => self::GROUP_TRAINING,
		),
		array(
			'token'    => 'Timpibot',
			'operator' => 'Timpi',
			'group'    => self::GROUP_TRAINING,
		),
		array(
			'token'    => 'ImagesiftBot',
			'operator' => 'ImageSift',
			'group'    => self::GROUP_TRAINING,
		),
		array(
			'token'    => 'PanguBot',
			'operator' => 'Huawei',
			'group'    => self::GROUP_TRAINING,
		),
		array(
			'token'    => 'AI2Bot',
			'operator' => 'Allen Institute for AI',
			'group'    => self::GROUP_TRAINING,
		),
		array(
			'token'    => 'FacebookBot',
			'operator' => 'Meta',
			'group'    => self::GROUP_TRAINING,
		),
		array(
			'token'    => 'OAI-SearchBot',
			'operator' => 'OpenAI',
			'group'    => self::GROUP_SEARCH,
		),
		array(
			'token'    => 'ChatGPT-User',
			'operator' => 'OpenAI',
			'group'    => self::GROUP_SEARCH,
		),
		array(
			'token'    => 'Claude-SearchBot',
			'operator' => 'Anthropic',
			'group'    => self::GROUP_SEARCH,
		),
		array(
			'token'    => 'Claude-User',
			'operator' => 'Anthropic',
			'group'    => self::GROUP_SEARCH,
		),
		array(
			'token'    => 'PerplexityBot',
			'operator' => 'Perplexity',
			'group'    => self::GROUP_SEARCH,
		),
		array(
			'token'    => 'Perplexity-User',
			'operator' => 'Perplexity',
			'group'    => self::GROUP_SEARCH,
		),
		array(
			'token'    => 'meta-externalfetcher',
			'operator' => 'Meta',
			'group'    => self::GROUP_SEARCH,
		),
		array(
			'token'    => 'MistralAI-User',
			'operator' => 'Mistral',
			'group'    => self::GROUP_SEARCH,
		),
		array(
			'token'    => 'DuckAssistBot',
			'operator' => 'DuckDuckGo AI answers',
			'group'    => self::GROUP_SEARCH,
		),
		array(
			'token'    => 'YouBot',
			'operator' => 'You.com',
			'group'    => self::GROUP_SEARCH,
		),
	);

	/**
	 * Search crawlers AI Shield never blocks.
	 *
	 * Blocking any of these removes the site from that engine's results.
	 * AiBotsTest fails if a catalogue token is one of them, and AiShieldTest
	 * fails if the Cloudflare rule could match their User-Agents.
	 */
	public const PROTECTED_CRAWLERS = array( 'Googlebot', 'Bingbot', 'Applebot', 'DuckDuckBot', 'YandexBot', 'Baiduspider' );

	/**
	 * Every bot, keyed by its id (the lowercased token, which is what settings store).
	 *
	 * @return array<string,array{token:string,operator:string,group:string,robots_only:bool}>
	 */
	public static function all(): array {
		$out = array();
		foreach ( self::BOTS as $bot ) {
			$out[ strtolower( $bot['token'] ) ] = array(
				'token'       => $bot['token'],
				'operator'    => $bot['operator'],
				'group'       => $bot['group'],
				'robots_only' => (bool) ( $bot['robots_only'] ?? false ),
			);
		}
		return $out;
	}

	/**
	 * The bots let through once the boxes ticked on the settings form are blocked.
	 *
	 * @param array<int|string,mixed> $blocked_ids Ids ticked on the form.
	 * @return array<int,string> Ids left unticked, in catalogue order.
	 */
	public static function allowed_from_blocked( array $blocked_ids ): array {
		$blocked = array_map( static fn( $id ): string => sanitize_key( (string) $id ), array_filter( $blocked_ids, 'is_scalar' ) );
		return array_values( array_diff( array_keys( self::all() ), $blocked ) );
	}
}
