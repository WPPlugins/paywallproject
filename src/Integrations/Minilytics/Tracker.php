<?php
/**
 * Minilytics tracking script and visitor link.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Integrations\Minilytics;

use PaywallProjectAccess\Support\Settings;
use WP_User;

/**
 * Adds the Minilytics script to the site, tells it who a logged-in reader is,
 * and remembers which Minilytics visitor each account is.
 *
 * The script keeps its visitor ID in a first-party cookie, ml_vid. Payments
 * are confirmed by Stripe webhooks, which carry no reader cookies, so the ID
 * is saved on the account while the reader is on the site and read back when
 * the payment is sent.
 */
final class Tracker {

	public const META_VISITOR = 'ppaccess_minilytics_visitor_id';

	private const COOKIE = 'ml_vid';

	/**
	 * Whether the integration is on in this request. Set by register(), which
	 * only runs when Minilytics is switched on, so templates can ask without
	 * reaching for the settings.
	 *
	 * @var bool
	 */
	private static bool $active = false;

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Plugin settings.
	 */
	public function __construct( private readonly Settings $settings ) {}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		self::$active = true;
		add_action( 'wp_head', array( $this, 'print_script' ), 1 );
		add_action( 'init', array( $this, 'remember_current_user' ), 20 );
		// Accounts created at checkout are not logged in for the rest of that
		// request, so init above has not seen them.
		add_action( 'ppaccess_subscriber_created', array( $this, 'remember' ), 5, 1 );
	}

	/**
	 * Print the tracking script, and identify a logged-in reader so their
	 * email links to their visits.
	 *
	 * @return void
	 */
	public function print_script(): void {
		$src     = self::script_url( (string) $this->settings->get( 'minilytics_url', '' ) );
		$site_id = trim( (string) $this->settings->get( 'minilytics_site_id', '' ) );
		if ( 1 !== (int) $this->settings->get( 'minilytics_add_script', 1 ) || '' === $src || '' === $site_id ) {
			return;
		}

		// The script runs queued calls once it loads, so these can come first.
		$inline = 'window.minilytics=window.minilytics||function(){(window.minilytics.q=window.minilytics.q||[]).push(arguments)};'
			// One paywall goal per page, so each article's paywall views can be
			// compared with its sign-ups. The paywall is either in the page as
			// served, or put there later by the resolver, which fires the event.
			// The goal is named for the offer: "paywall_shown_free" (free sign-up
			// wall) or "paywall_shown_paid", read from the data-ppaccess-wall
			// attribute the paywall templates print, because Minilytics groups
			// goals by name only. The resolver puts the markup in the page before
			// it fires the event. Markup without the attribute (an older cached
			// page) still sends plain "paywall_shown".
			. '(function(){var s=0;function f(l){if(s)return;s=1;var p={},w=document.querySelector("[data-ppaccess-wall]"),t=w?w.getAttribute("data-ppaccess-wall"):"";'
			. 'if(l)p.layout=String(l);if(t)p.wall=t;'
			. 'window.minilytics("goal",t==="free"||t==="paid"?"paywall_shown_"+t:"paywall_shown",p.layout||p.wall?p:void 0)}'
			. 'document.addEventListener("ppaccess:paywall_shown",function(e){f((e.detail||{}).layout)});'
			. 'document.addEventListener("DOMContentLoaded",function(){if(document.querySelector(".ppaccess-paywall"))f()})})();';
		$user = wp_get_current_user();
		if ( $user instanceof WP_User && $user->ID > 0 ) {
			$identify = wp_json_encode(
				array(
					'user_id' => (string) $user->ID,
					'email'   => (string) $user->user_email,
					'name'    => (string) $user->display_name,
				)
			);
			$inline  .= 'window.minilytics("identify",' . $identify . ');';
		}
		wp_print_inline_script_tag( $inline );
		wp_print_script_tag(
			array(
				'defer'           => true,
				'data-website-id' => $site_id,
				'src'             => $src,
			)
		);
	}

	/**
	 * Attributes that make the Minilytics script record a click on this element
	 * as a goal, e.g. ` data-ml-goal="checkout_submit" data-ml-goal-plan="Monthly"`.
	 * Empty while the integration is off, so templates can always call it.
	 *
	 * @param string               $goal  Goal name, snake_case.
	 * @param array<string,string> $props Details shown with the goal, e.g. the plan.
	 * @return string Escaped attributes with a leading space, or ''.
	 */
	public static function goal_attributes( string $goal, array $props = array() ): string {
		if ( ! self::$active || '' === $goal ) {
			return '';
		}
		$out = ' data-ml-goal="' . esc_attr( $goal ) . '"';
		foreach ( $props as $key => $value ) {
			$key   = (string) preg_replace( '/[^a-z0-9_]/', '', strtolower( (string) $key ) );
			$value = trim( (string) $value );
			if ( '' !== $key && '' !== $value ) {
				$out .= ' data-ml-goal-' . $key . '="' . esc_attr( $value ) . '"';
			}
		}
		return $out;
	}

	/**
	 * Save the visitor ID of the logged-in reader on their account.
	 *
	 * @return void
	 */
	public function remember_current_user(): void {
		$user_id = get_current_user_id();
		if ( $user_id > 0 ) {
			$this->remember( $user_id );
		}
	}

	/**
	 * Save this request's visitor ID on an account, if the request is that
	 * reader's own.
	 *
	 * @param int $user_id User ID.
	 * @return void
	 */
	public function remember( $user_id ): void {
		$user_id = (int) $user_id;
		$visitor = self::visitor_from_request( $user_id );
		if ( $user_id > 0 && '' !== $visitor && get_user_meta( $user_id, self::META_VISITOR, true ) !== $visitor ) {
			update_user_meta( $user_id, self::META_VISITOR, $visitor );
		}
	}

	/**
	 * The Minilytics visitor ID of the person making this request, when that
	 * person is the given account (or a guest, for guest purchases).
	 *
	 * An administrator acting in wp-admin on someone's behalf carries their
	 * own cookie, which must not be credited to the reader. A purchase with no
	 * account (a gift) belongs to whoever is buying it, logged in or not.
	 *
	 * @param int $user_id Account the visitor would belong to; 0 for none.
	 * @return string Visitor ID, or '' when there is none to trust.
	 */
	public static function visitor_from_request( int $user_id ): string {
		if ( is_admin() || wp_doing_cron() ) {
			return '';
		}
		$current = get_current_user_id();
		if ( $user_id > 0 && $current > 0 && $current !== $user_id ) {
			return '';
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated against the UUID pattern below.
		$visitor = isset( $_COOKIE[ self::COOKIE ] ) ? strtolower( (string) wp_unslash( $_COOKIE[ self::COOKIE ] ) ) : '';
		return 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $visitor ) ? $visitor : '';
	}

	/**
	 * The tracker URL for a Minilytics address.
	 *
	 * @param string $base Minilytics address, e.g. https://stats.example.com.
	 * @return string Script URL, or '' when no address is set.
	 */
	public static function script_url( string $base ): string {
		$base = untrailingslashit( trim( $base ) );
		return '' === $base ? '' : $base . '/js/script.js';
	}
}
