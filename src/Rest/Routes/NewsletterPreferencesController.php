<?php
/**
 * My Account newsletter preference routes.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Rest\Routes;

use PaywallProjectAccess\Integrations\NewsletterGlue\NewsletterPreferences;
use PaywallProjectAccess\Rest\RestController;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WP_User;

/**
 * My Account newsletter preference routes.
 *
 * Both act on the logged-in user only — there is no user or email
 * parameter to point them at anyone else.
 */
final class NewsletterPreferencesController extends RestController {

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/public/account/newsletters',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'show' ),
				'permission_callback' => array( $this, 'check_logged_in_with_nonce' ),
			)
		);
		register_rest_route(
			$this->namespace,
			'/public/account/newsletters/update',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'update' ),
				'permission_callback' => array( $this, 'check_logged_in_with_nonce' ),
			)
		);
	}

	/**
	 * POST /public/account/newsletters — the user's choices on every offered list.
	 *
	 * A POST rather than a GET so it carries the account token the same way
	 * every other My Account call does.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function show( WP_REST_Request $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- REST callback signature.
		$preferences = $this->preferences();
		$user        = wp_get_current_user();
		if ( ! $preferences->enabled() || ! $user instanceof WP_User || $user->ID <= 0 ) {
			return new WP_Error( 'ppaccess_ngesp_disabled', __( 'Newsletter preferences are not available.', 'paywallproject' ), array( 'status' => 404 ) );
		}

		$lists = $preferences->for_user( $user );
		if ( $lists instanceof WP_Error ) {
			return $lists;
		}
		return new WP_REST_Response( array( 'lists' => $lists ) );
	}

	/**
	 * POST /public/account/newsletters/update — change one list.
	 *
	 * Body: { list_id, subscribed, topics: { segment_id: bool } }.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update( WP_REST_Request $request ) {
		$preferences = $this->preferences();
		$user        = wp_get_current_user();
		if ( ! $preferences->enabled() || ! $user instanceof WP_User || $user->ID <= 0 ) {
			return new WP_Error( 'ppaccess_ngesp_disabled', __( 'Newsletter preferences are not available.', 'paywallproject' ), array( 'status' => 404 ) );
		}

		$topics = array();
		foreach ( (array) $request->get_param( 'topics' ) as $segment_id => $wanted ) {
			if ( absint( $segment_id ) > 0 ) {
				$topics[ absint( $segment_id ) ] = rest_sanitize_boolean( $wanted );
			}
		}

		$list = $preferences->update(
			$user,
			sanitize_text_field( (string) $request->get_param( 'list_id' ) ),
			rest_sanitize_boolean( $request->get_param( 'subscribed' ) ),
			$topics
		);
		if ( $list instanceof WP_Error ) {
			return $list;
		}
		return new WP_REST_Response( array( 'list' => $list ) );
	}

	/**
	 * The preferences service.
	 *
	 * @return NewsletterPreferences
	 */
	private function preferences(): NewsletterPreferences {
		return $this->container->get( NewsletterPreferences::class );
	}
}
