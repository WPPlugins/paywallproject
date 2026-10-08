<?php
/**
 * JSON-LD schema output for restricted articles.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Frontend;

use PaywallProjectAccess\Restrictions\RestrictionEngine;

/**
 * JSON-LD schema output for restricted articles.
 *
 * @package PaywallProjectAccess
 */
final class Schema {

	/**
	 * Constructor.
	 *
	 * @param RestrictionEngine $restrictions The restriction engine.
	 */
	public function __construct( private readonly RestrictionEngine $restrictions ) {}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'wp_head', array( $this, 'output' ), 99 );
	}

	/**
	 * Output JSON-LD schema.
	 *
	 * @return void
	 */
	public function output(): void {
		if ( ! is_singular() ) {
			return;
		}
		$post = get_post();
		if ( ! $post ) {
			return;
		}
		$decision = $this->restrictions->decide_server_side( $post );
		// Emit JSON-LD whenever the post is gated for this visitor — either an outright
		// block or a deferred decision (meter must run client-side).
		if ( ! in_array( $decision['action'], array( 'block', 'defer' ), true ) ) {
			return;
		}
		$schema = array(
			'@context'            => 'https://schema.org',
			'@type'               => 'NewsArticle',
			'headline'            => get_the_title( $post ),
			'datePublished'       => get_post_time( 'c', true, $post ),
			'isAccessibleForFree' => 'False',
			'hasPart'             => array(
				'@type'               => 'WebPageElement',
				'isAccessibleForFree' => 'False',
				'cssSelector'         => '.ppaccess-paywall',
			),
		);
		wp_print_inline_script_tag(
			(string) wp_json_encode( $schema, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE ),
			array( 'type' => 'application/ld+json' )
		);
	}
}
