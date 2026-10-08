<?php
/**
 * Creating the pages the plugin needs, and pointing settings at them.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Setup;

use PaywallProjectAccess\Support\Settings;

/**
 * Creates the front-end pages a paywall needs and links them to their settings.
 *
 * Every operation here is idempotent, because this runs from a wizard someone
 * can re-enter, from a browser they can refresh, and from a button they can
 * press twice. Running it again must never leave a site with two account pages
 * and a setting pointing at the wrong one.
 *
 * @package PaywallProjectAccess
 */
final class PageInstaller {

	/**
	 * Meta key marking a page this installer created.
	 *
	 * Lets a second run recognise its own work even if the setting was later
	 * cleared, so a publisher who unset a page does not silently accumulate
	 * duplicates every time the wizard is opened.
	 */
	public const MARKER_META = '_ppaccess_installed_page';

	/**
	 * The pages, as setting key => [title, shortcode].
	 *
	 * Terms is deliberately absent. It has no shortcode and no generated
	 * content worth having — a terms page nobody wrote is worse than none,
	 * because it looks like it says something.
	 *
	 * @return array<string,array{title:string,shortcode:string,description:string}>
	 */
	public static function pages(): array {
		return array(
			'page_for_subscribe'          => array(
				'title'       => __( 'Subscribe', 'paywallproject' ),
				'shortcode'   => 'ppaccess_subscribe',
				'description' => __( 'Where readers choose a plan and pay.', 'paywallproject' ),
			),
			'page_for_account'            => array(
				'title'       => __( 'My Account', 'paywallproject' ),
				'shortcode'   => 'ppaccess_account',
				'description' => __( 'Where subscribers manage their plan, card and details.', 'paywallproject' ),
			),
			'page_for_login'              => array(
				'title'       => __( 'Log In', 'paywallproject' ),
				'shortcode'   => 'ppaccess_login',
				'description' => __( 'Where returning subscribers sign in.', 'paywallproject' ),
			),
			'page_for_gift_subscriptions' => array(
				'title'       => __( 'Gift a Subscription', 'paywallproject' ),
				'shortcode'   => 'ppaccess_gift_subscriptions',
				'description' => __( 'Where a reader buys a subscription for someone else.', 'paywallproject' ),
			),
			'page_for_gift_redemptions'   => array(
				'title'       => __( 'Redeem a Gift', 'paywallproject' ),
				'shortcode'   => 'ppaccess_gift_redemptions',
				'description' => __( 'Where the recipient of a gift claims it.', 'paywallproject' ),
			),
		);
	}

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Settings service.
	 */
	public function __construct( private readonly Settings $settings ) {}

	/**
	 * What a run would do, without doing it.
	 *
	 * @return array<string,string> Setting key => 'linked' | 'orphaned' | 'missing'.
	 */
	public function status(): array {
		$status = array();

		foreach ( array_keys( self::pages() ) as $key ) {
			$page_id = (int) $this->settings->get( $key, 0 );

			if ( $page_id > 0 && $this->is_usable( $page_id ) ) {
				$status[ $key ] = 'linked';
				continue;
			}

			// A page this installer made before, which the setting has lost
			// track of — reconnect it rather than making a second one.
			$status[ $key ] = $this->find_installed( $key ) > 0 ? 'orphaned' : 'missing';
		}

		return $status;
	}

	/**
	 * Create whatever is missing and link it.
	 *
	 * @return array<string,int> Setting key => page id, for pages created or relinked.
	 */
	public function install(): array {
		$changed = array();
		$updates = array();

		foreach ( self::pages() as $key => $page ) {
			$existing = (int) $this->settings->get( $key, 0 );
			if ( $existing > 0 && $this->is_usable( $existing ) ) {
				continue;
			}

			$orphan = $this->find_installed( $key );
			if ( $orphan > 0 ) {
				$updates[ $key ] = $orphan;
				$changed[ $key ] = $orphan;
				continue;
			}

			$page_id = wp_insert_post(
				array(
					'post_title'   => $page['title'],
					'post_content' => '[' . $page['shortcode'] . ']',
					'post_status'  => 'publish',
					'post_type'    => 'page',
					'post_name'    => sanitize_title( $page['title'] ),
					'meta_input'   => array( self::MARKER_META => $key ),
				),
				true
			);

			if ( is_wp_error( $page_id ) || 0 === (int) $page_id ) {
				continue;
			}

			$updates[ $key ] = (int) $page_id;
			$changed[ $key ] = (int) $page_id;
		}

		// One write rather than one per page: Settings::update() reads, merges
		// and saves the whole option, so doing it in a loop would be five
		// read-modify-writes racing each other.
		if ( ! empty( $updates ) ) {
			$this->settings->update( $updates );
		}

		return $changed;
	}

	/**
	 * Whether a page id points at something a reader could actually reach.
	 *
	 * A setting pointing at a trashed or deleted page is worse than an empty
	 * one, because nothing looks wrong until a subscriber follows the link.
	 *
	 * @param int $page_id Page id.
	 * @return bool
	 */
	private function is_usable( int $page_id ): bool {
		$post = get_post( $page_id );

		return $post instanceof \WP_Post
			&& 'page' === $post->post_type
			&& 'publish' === $post->post_status;
	}

	/**
	 * A page this installer created for a setting, if one still exists.
	 *
	 * @param string $key Setting key.
	 * @return int Page id, or 0.
	 */
	private function find_installed( string $key ): int {
		$found = get_posts(
			array(
				'post_type'        => 'page',
				'post_status'      => 'publish',
				'numberposts'      => 1,
				'fields'           => 'ids',
				'meta_key'         => self::MARKER_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'       => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'suppress_filters' => false,
			)
		);

		return ! empty( $found ) ? (int) $found[0] : 0;
	}
}
