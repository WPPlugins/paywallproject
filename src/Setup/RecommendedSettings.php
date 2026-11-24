<?php
/**
 * The configuration PaywallProject recommends for a new site.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Setup;

use PaywallProjectAccess\Support\Settings;

/**
 * The settings a new publisher should start on, and why.
 *
 * These are deliberately *not* the shipped defaults in SettingsDescriptors. A
 * default applies to any site that has never set the value, so changing one
 * there would silently reconfigure every existing install on upgrade — a site
 * running redirect checkout would find itself on inline checkout after a
 * plugin update, with no one having asked for it.
 *
 * Applying them explicitly, from a wizard someone chose to run, keeps the
 * change to sites being set up.
 *
 * @package PaywallProjectAccess
 */
final class RecommendedSettings {

	/**
	 * Checkout configuration.
	 *
	 * Inline Payment Element rather than a redirect to Stripe's hosted page:
	 * the reader stays on the publisher's site, which is most of the point of
	 * running your own paywall. Payment Element over the classic card field
	 * because it offers whatever the reader's browser and country actually
	 * support — wallets included — rather than card only. Stepped layout and
	 * the full-width standalone template because a checkout competing with a
	 * site header and sidebar converts worse than one that does not.
	 *
	 * @return array<string,string>
	 */
	public static function checkout(): array {
		return array(
			'stripe_checkout_mode'   => 'inline',
			'stripe_element_type'    => 'payment',
			'checkout_form_layout'   => 'stepped',
			'checkout_page_template' => 'standalone_full',
		);
	}

	/**
	 * Access and metering.
	 *
	 * A meter rather than a hard gate, because a reader who has never seen the
	 * writing has no reason to pay for it. IP metering on so the count survives
	 * a cleared cookie, which is otherwise a one-click bypass.
	 *
	 * One free article, not several. One is enough to show a reader what they
	 * would be paying for; past that the allowance is just supply, and a reader
	 * who can get what they want for nothing has no reason to ask for an email
	 * address or a card. The larger the number, the longer it takes to turn a
	 * reader into a subscriber — and some never convert at all.
	 *
	 * @param int $free_articles How many articles to allow before the gate.
	 * @return array<string,mixed>
	 */
	public static function access( int $free_articles = 1 ): array {
		$free_articles = max( 0, $free_articles );

		return array(
			'meter_count'           => $free_articles,
			'meter_period_value'    => 1,
			'meter_period_unit'     => 'month',
			'restricted_post_types' => array( 'post' ),
			'content_restrictions'  => array(
				array(
					'post_type' => 'post',
					'taxonomy'  => '',
					'term'      => 0,
					'allowed'   => $free_articles,
				),
			),
			'ip_blocker_enabled'    => 1,
		);
	}

	/**
	 * Access values to save for a site that may already have restriction rules.
	 *
	 * A site with no rules gets the full recommendation. A site with rules keeps
	 * them, its restricted post types and its meter period; only the untargeted
	 * rule for posts takes the new allowance. The setup notice sends configured
	 * sites here, and replacing their rules would drop every category and post
	 * type rule they had.
	 *
	 * @param array<int,mixed> $current_rules Stored content_restrictions.
	 * @param int              $free_articles How many articles to allow before the gate.
	 * @return array<string,mixed>
	 */
	public static function access_for( array $current_rules, int $free_articles ): array {
		if ( empty( $current_rules ) ) {
			return self::access( $free_articles );
		}

		$free_articles = max( 0, $free_articles );

		foreach ( $current_rules as $i => $rule ) {
			if ( is_array( $rule ) && 'post' === ( $rule['post_type'] ?? '' ) && 0 === (int) ( $rule['term'] ?? 0 ) ) {
				$current_rules[ $i ]['allowed'] = $free_articles;
			}
		}

		return array(
			'meter_count'          => $free_articles,
			'content_restrictions' => $current_rules,
			'ip_blocker_enabled'   => 1,
		);
	}

	/**
	 * Access values for a site that asks for donations and never locks a reader out.
	 *
	 * The recommended count stays at one, for the reason access() gives. On
	 * this kind of site the count decides when a new reader is asked for an
	 * email address, and each extra free article is one more they can take
	 * without giving it.
	 *
	 * The difference is the floor. A count of 0 is a hard gate, not a meter
	 * that ran out, so the "keep reading" link is never offered for it (see
	 * MeterOptOut::eligible_level()). On a site that promised to keep every
	 * reader reading, 0 would break the promise, so the lowest value is 1.
	 *
	 * @param array<int,mixed> $current_rules Stored content_restrictions.
	 * @param int              $free_articles How many articles to allow before the ask.
	 * @return array<string,mixed>
	 */
	public static function donation_access_for( array $current_rules, int $free_articles = 1 ): array {
		return self::access_for( $current_rules, max( 1, $free_articles ) );
	}

	/**
	 * Everything, for the one-shot case.
	 *
	 * @param int $free_articles How many articles to allow before the gate.
	 * @return array<string,mixed>
	 */
	public static function all( int $free_articles = 1 ): array {
		return self::checkout() + self::access( $free_articles );
	}

	/**
	 * Which recommended values a site does not currently have.
	 *
	 * Lets the wizard say what it is about to change rather than presenting a
	 * button that might do nothing.
	 *
	 * @param Settings $settings Settings service.
	 * @return array<string,array{current:mixed,recommended:mixed}>
	 */
	public static function differences( Settings $settings ): array {
		$differences = array();

		foreach ( self::checkout() as $key => $recommended ) {
			$current = $settings->get( $key, '' );
			if ( (string) $current !== (string) $recommended ) {
				$differences[ $key ] = array(
					'current'     => $current,
					'recommended' => $recommended,
				);
			}
		}

		if ( 1 !== (int) $settings->get( 'ip_blocker_enabled', 0 ) ) {
			$differences['ip_blocker_enabled'] = array(
				'current'     => 0,
				'recommended' => 1,
			);
		}

		return $differences;
	}
}
