<?php
/**
 * Shared frontend URL helpers for shortcodes.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Frontend;

use PaywallProjectAccess\Support\Settings;

/**
 * Shared frontend URL helpers for shortcodes.
 *
 * @package PaywallProjectAccess
 */
final class FrontendUrlResolver {

	/**
	 * Constructor.
	 *
	 * @param Settings $settings The settings service.
	 */
	public function __construct( private readonly Settings $settings ) {}

	/**
	 * Get subscribe page URL.
	 *
	 * @return string The subscribe page URL.
	 */
	public function subscribe_page_url(): string {
		$page_id = (int) $this->settings->get( 'page_for_subscribe', 0 );
		if ( $page_id ) {
			$link = get_permalink( $page_id );
			if ( $link ) {
				return $link;
			}
		}
		if ( is_singular() ) {
			$current = get_permalink();
			if ( $current ) {
				return $current;
			}
		}
		return home_url( '/' );
	}

	/**
	 * Get subscribe level URL.
	 *
	 * @param string $level_slug The level slug.
	 * @return string The subscribe level URL.
	 */
	public function subscribe_level_url( string $level_slug ): string {
		$args           = array( 'ppaccess_level' => $level_slug );
		$source_post_id = $this->source_post_id_from_request();
		if ( $source_post_id > 0 ) {
			$args['ppaccess_source_post'] = $source_post_id;
		}
		return add_query_arg( $args, $this->subscribe_page_url() );
	}

	/**
	 * Get source post ID from request.
	 *
	 * @return int The source post ID.
	 */
	public function source_post_id_from_request(): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only redirect hint; no state change.
		$post_id = isset( $_GET['ppaccess_source_post'] ) ? absint( wp_unslash( (string) $_GET['ppaccess_source_post'] ) ) : 0;
		if ( $post_id <= 0 || ! get_post( $post_id ) ) {
			return 0;
		}
		return $post_id;
	}
}
