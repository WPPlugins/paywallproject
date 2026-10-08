<?php
/**
 * Classifying and naming paywall displays.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Insights;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table written through wpdb with prepared values.
// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Server values, hashed immediately and never output.

use PaywallProjectAccess\Database\TableRegistry;

/**
 * Everything about a paywall display: which prompt a blocked decision
 * corresponds to, how that is written down, and how it reads back in English.
 *
 * All three live together because they are one question asked at three moments
 * — classifying, recording, reporting — and they have to agree. They did not
 * always: the type was computed in the REST resolver, the row was written a few
 * lines below it, and the labels lived on the dashboard page, so a new prompt
 * type could be introduced in one place and silently mis-filed by another.
 *
 * @package PaywallProjectAccess\Insights
 */
final class PaywallDisplay {

	public const TYPE_SUBSCRIBE         = 'subscribe';
	public const TYPE_UPGRADE           = 'upgrade';
	public const TYPE_FREE_REGISTRATION = 'free_registration';

	/**
	 * Post ids already recorded this request. the_content can run more than
	 * once per page, and one page view is one display.
	 *
	 * @var array<int,bool>
	 */
	private static array $recorded = array();

	/**
	 * Reasons that mean "you are paying, just not for this" rather than
	 * "please subscribe" — a different ask, counted separately.
	 */
	private const UPGRADE_REASONS = array( 'level_cap_exceeded', 'level_no_access' );

	/**
	 * Which prompt was shown for a blocked decision.
	 *
	 * The free-registration variant is not a property of the decision — it
	 * depends on who is asking and on a site setting — which is why it has to be
	 * passed in rather than derived from the reason alone.
	 *
	 * @param string $reason                    Decision reason.
	 * @param bool   $logged_in                 Whether the reader is signed in.
	 * @param bool   $free_registration_enabled Whether the free-registration wall is on.
	 * @return string One of the TYPE_* constants.
	 */
	public static function type_for( string $reason, bool $logged_in = false, bool $free_registration_enabled = false ): string {
		if ( in_array( $reason, self::UPGRADE_REASONS, true ) ) {
			return self::TYPE_UPGRADE;
		}
		if ( ! $logged_in && $free_registration_enabled ) {
			return self::TYPE_FREE_REGISTRATION;
		}
		return self::TYPE_SUBSCRIBE;
	}

	/**
	 * Record that a paywall was shown for a post.
	 *
	 * Called from both places a paywall can appear. It used to be written in
	 * one place only — the REST resolver — which quietly meant "displays"
	 * counted JS round-trips rather than paywalls: whenever the engine renders
	 * the card in PHP instead of deferring to the resolver, no request reaches
	 * REST and the view went unrecorded. That path is taken precisely for
	 * logged-in readers, so every report built on this table undercounted
	 * exactly the people it was about.
	 *
	 * Static because the callers are the restriction engine and a REST
	 * controller, whose constructors are shared with other work; a sink like
	 * this is not worth threading through both.
	 *
	 * @param int      $post_id      Post the paywall was shown on.
	 * @param string   $reason       Decision reason, stored as the location.
	 * @param string   $display_type One of the TYPE_* constants.
	 * @param int|null $user_id      Reader, or null to read the current user.
	 * @return void
	 */
	public static function record( int $post_id, string $reason, string $display_type = self::TYPE_SUBSCRIBE, ?int $user_id = null ): void {
		if ( $post_id > 0 && isset( self::$recorded[ $post_id ] ) ) {
			return;
		}
		if ( $post_id > 0 ) {
			self::$recorded[ $post_id ] = true;
		}

		global $wpdb;
		$user_id = $user_id ?? get_current_user_id();
		$wpdb->insert(
			$wpdb->prefix . TableRegistry::PAYWALL_DISPLAYS,
			array(
				'user_id'      => $user_id > 0 ? $user_id : null,
				'session_hash' => self::session_hash( $user_id ),
				'post_id'      => $post_id > 0 ? $post_id : null,
				'display_type' => $display_type,
				'location'     => $reason,
				'action'       => 'view',
				'created_at'   => current_time( 'mysql', true ),
			)
		);
	}

	/**
	 * Forget what this request has already recorded.
	 *
	 * Only for tests — the static above is per-request in production, where the
	 * process ends before it could go stale.
	 *
	 * @return void
	 */
	public static function reset_recorded(): void {
		self::$recorded = array();
	}

	/**
	 * Coarse session identifier for grouping repeat views.
	 *
	 * @param int $user_id Reader id, or 0 when anonymous.
	 * @return string Hex digest.
	 */
	private static function session_hash( int $user_id ): string {
		return substr(
			hash(
				'sha256',
				\PaywallProjectAccess\Support\Request::remote_ip() . ( $user_id > 0 ? $user_id : 'anon' ) . \PaywallProjectAccess\Support\Request::user_agent()
			),
			0,
			64
		);
	}

	/**
	 * Human label for a stored display type.
	 *
	 * @param string $type Stored display type.
	 * @return string
	 */
	public static function type_label( string $type ): string {
		return ucwords( str_replace( array( '_', '-' ), ' ', $type ) );
	}

	/**
	 * Human label for a stored decision reason.
	 *
	 * Only block decisions ever reach this table; anything unrecognised falls
	 * back to the raw value so a new reason shows up as itself rather than
	 * disappearing behind "Other".
	 *
	 * @param string $reason Stored reason.
	 * @return string
	 */
	public static function reason_label( string $reason ): string {
		$labels = array(
			'restriction_match'         => __( 'Free views used up', 'paywallproject' ),
			'level_no_access'           => __( 'Plan does not cover this', 'paywallproject' ),
			'level_cap_exceeded'        => __( 'Plan allowance used up', 'paywallproject' ),
			'past_due'                  => __( 'Payment past due', 'paywallproject' ),
			'override_require'          => __( 'Always-gated post', 'paywallproject' ),
			'specific_levels_required'  => __( 'Requires a specific plan', 'paywallproject' ),
			'registered_login_required' => __( 'Registered — needs sign-in', 'paywallproject' ),
			'pending_checkout'          => __( 'Checkout not completed', 'paywallproject' ),
			// Current code resolves this into meter/restriction_match before
			// recording; only rows from older versions carry it.
			'in_scope'                  => __( 'Legacy', 'paywallproject' ),
		);
		return $labels[ $reason ] ?? self::type_label( $reason );
	}
}
