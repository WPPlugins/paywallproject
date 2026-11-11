<?php
/**
 * Restrictions resolve REST endpoint — the JS counterpart for in-scope posts.
 *
 * Client sends { post_id, viewed_content }, server re-runs all server-side
 * checks (subscriber, role, bot, IP exception), then applies the meter rule
 * against the submitted views. Response tells the resolver script to either
 * reveal the article or replace it with the paywall prompt.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Rest\Routes;

// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Inputs are sanitized at use after nonce/capability checks, or are public token/server values.

use PaywallProjectAccess\ArticleGifts\ArticleGiftRedeemer;
use PaywallProjectAccess\Insights\PaywallDisplay;
use PaywallProjectAccess\Rest\RestController;
use PaywallProjectAccess\Restrictions\RestrictionEngine;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Restrictions resolve REST endpoint — the JS counterpart for in-scope posts.
 *
 * Client sends { post_id, viewed_content }, server re-runs all server-side
 * checks (subscriber, role, bot, IP exception), then applies the meter rule
 * against the submitted views. Response tells the resolver script to either
 * reveal the article or replace it with the paywall prompt.
 *
 * @package PaywallProjectAccess
 */
final class RestrictionsResolveController extends RestController {

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/public/restrictions/resolve',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'resolve' ),
				// Intentionally public: it answers "may the current visitor read this
				// post?" for guests and members alike, returning only what that
				// visitor may see. It acts on a member only when WordPress has
				// authenticated them (valid nonce); a cross-site request is a guest.
				'permission_callback' => '__return_true',
				'args'                => array(
					'post_id'        => array(
						'required'          => true,
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
					),
					'viewed_content' => array(
						'required'          => false,
						'sanitize_callback' => array( $this, 'sanitize_viewed_content' ),
					),
					'gift_token'     => array(
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => array( ArticleGiftRedeemer::class, 'sanitize_token' ),
					),
				),
			)
		);
	}

	/**
	 * Coerce client-submitted viewed_content into a clean nested
	 * [ post_type => [ post_id => expiry_ts ] ] structure. Drops anything
	 * that doesn't fit so we never trust user input as a key into the DB.
	 *
	 * @param mixed $value Value.
	 * @return array Sanitized content.
	 */
	public function sanitize_viewed_content( $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}
		$out = array();
		foreach ( $value as $post_type => $items ) {
			$post_type = sanitize_key( (string) $post_type );
			if ( '' === $post_type || ! is_array( $items ) ) {
				continue;
			}
			$bucket = array();
			foreach ( $items as $post_id => $expiry ) {
				$post_id = absint( $post_id );
				$expiry  = (int) $expiry;
				if ( $post_id > 0 && $expiry > 0 ) {
					$bucket[ $post_id ] = $expiry;
				}
			}
			if ( ! empty( $bucket ) ) {
				$out[ $post_type ] = $bucket;
			}
		}
		return $out;
	}

	/**
	 * Resolve restrictions.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response Response.
	 */
	public function resolve( WP_REST_Request $request ): WP_REST_Response {
		$post_id = (int) $request->get_param( 'post_id' );
		$post    = $post_id > 0 ? get_post( $post_id ) : null;

		if ( ! $post || 'publish' !== $post->post_status ) {
			return new WP_REST_Response(
				array(
					'show_paywall'   => false,
					'reason'         => 'invalid_post',
					'viewed_content' => (object) array(),
				),
				200
			);
		}

		$viewed_content = (array) $request->get_param( 'viewed_content' );

		/** @var RestrictionEngine $engine */
		$engine   = $this->container->get( RestrictionEngine::class );
		$decision = $engine->decide_with_views( $post, $viewed_content );

		// If an anonymous visitor has the ppaccess_registered cookie it means
		// they previously signed up on this browser and then logged out.
		// Override a meter-granted allow to require login instead of giving
		// them a fresh anonymous quota after logout.
		if (
			'allow' === $decision['action']
			&& 'meter' === ( $decision['reason'] ?? '' )
			&& get_current_user_id() === 0
			&& '' !== \PaywallProjectAccess\Support\Request::cookie( 'ppaccess_registered' )
		) {
			$decision = array(
				'action'         => 'block',
				'reason'         => 'registered_login_required',
				'required_level' => null,
			);
		}

		// One-time free-view pass granted immediately after free registration.
		// Only fires when the user has no recorded views yet — prevents overriding
		// the meter if they try to read a second article within the 5-min window.
		// Shared with the server-side metering path in RestrictionEngine so both
		// consume the transient with identical semantics.
		$decision      = $engine->maybe_apply_free_registration_pass( $post, $decision );
		$free_reg_pass = 'free_registration_pass' === ( $decision['reason'] ?? '' );

		// A reader whose level lets them continue without upgrading, and who
		// already chose to. Never spends a meter slot: the meter is used up.
		$decision = $engine->maybe_apply_meter_opt_out( $post, $decision );

		if ( 'allow' === $decision['action'] ) {
			// Spend a meter slot when the meter allowed access, when a capped
			// subscriber was allowed, or when the free-registration pass fired.
			if ( in_array( $decision['reason'], array( 'meter', 'subscriber_meter' ), true ) || $free_reg_pass ) {
				$viewed_content = $engine->record_view( $post, $viewed_content );
			}
			$full_content = $engine->get_full_content( $post );
			$response     = array(
				'show_paywall'   => false,
				'reason'         => $decision['reason'],
				'viewed_content' => empty( $viewed_content ) ? (object) array() : $viewed_content,
			);
			if ( null !== $full_content ) {
				$response['full_content'] = $full_content;
			}
			return new WP_REST_Response( $response, 200 );
		}

		// Blocked on the usual rules — but the reader may hold a gift link for
		// this exact article. Checked only after the normal decision so a gift is
		// never spent on someone who had free access anyway, and evaluated here
		// rather than at render time because this request is the only part of the
		// flow a full-page cache can't serve a stale copy of.
		/** @var ArticleGiftRedeemer $gifts */
		$gifts = $this->container->get( ArticleGiftRedeemer::class );
		if ( $gifts->grants_access( $post, (string) $request->get_param( 'gift_token' ) ) ) {
			$full_content = $engine->get_full_content( $post );
			$response     = array(
				'show_paywall'   => false,
				'reason'         => 'article_gift',
				'viewed_content' => empty( $viewed_content ) ? (object) array() : $viewed_content,
			);
			if ( null !== $full_content ) {
				$response['full_content'] = $full_content;
			}
			return new WP_REST_Response( $response, 200 );
		}

		// Block — work out which prompt this is, then log it. The free-registration
		// variant depends on the reader and a site setting rather than on the
		// decision, so it has to be resolved before recording: previously the row
		// was written three lines above this and every registration prompt was
		// filed as "subscribe", which on a site that leads with free registration
		// is nearly every row it has.
		/** @var \PaywallProjectAccess\Support\Settings $settings */
		$settings     = $this->container->get( \PaywallProjectAccess\Support\Settings::class );
		$free_reg     = (int) $settings->get( 'paywall_free_registration_enabled', 0 ) === 1;
		$display_type = PaywallDisplay::type_for( (string) $decision['reason'], is_user_logged_in(), $free_reg );

		PaywallDisplay::record( $post_id, (string) $decision['reason'], $display_type );

		$layout = (string) $settings->get( 'paywall_layout', 'inline' );
		if ( PaywallDisplay::TYPE_FREE_REGISTRATION === $display_type ) {
			$layout = 'inline';
		}
		$content = $engine->paywall_card_html( $post, $decision );

		$response = array(
			'show_paywall'    => true,
			'reason'          => $decision['reason'],
			'layout'          => 'modal' === $layout ? 'modal' : 'inline',
			'paywall_content' => $content,
			'viewed_content'  => empty( $viewed_content ) ? (object) array() : $viewed_content,
		);
		// The reader followed a gift or staff link that no longer works. Say so
		// above the paywall, instead of leaving them to wonder why it is there.
		$gift_notice = ArticleGiftRedeemer::failure_message( $gifts->failure() );
		if ( '' !== $gift_notice ) {
			$response['gift_notice'] = $gift_notice;
		}

		return new WP_REST_Response( $response, 200 );
	}
}
