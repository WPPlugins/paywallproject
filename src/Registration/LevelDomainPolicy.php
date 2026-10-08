<?php
/**
 * Per-level email-domain grants.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Registration;

use PaywallProjectAccess\Domain\Level;

/**
 * Decides whether an email address may take a level without paying for it.
 *
 * A publisher lists the domains their institution owns on the level itself
 * ("free for anyone at these domains"), which is how a university or a company
 * gets its staff onto a paid tier without a coupon each.
 *
 * Two deliberate limits:
 *
 *   New accounts only  The grant applies while an account is being created and
 *                      never upgrades an existing subscriber. Someone already
 *                      paying keeps paying until they choose otherwise, and a
 *                      grant can never silently cancel a live subscription.
 *   Verified only      The caller must have proved the address by one-time
 *                      code first. Without that this is a free-subscription
 *                      generator for anyone who can type "@university.edu".
 *
 * @package PaywallProjectAccess\Registration
 */
final class LevelDomainPolicy {

	/**
	 * The domains a level is granted to.
	 *
	 * @param Level $level Level to inspect.
	 * @return array<int,string> Normalized domains; empty when the level grants nothing.
	 */
	public static function domains_for( Level $level ): array {
		$domains = array();
		foreach ( (array) $level->free_email_domains as $domain ) {
			$domain = EmailDomainPolicy::parse_list( (string) $domain );
			foreach ( $domain as $normalized ) {
				$domains[ $normalized ] = true;
			}
		}
		return array_keys( $domains );
	}

	/**
	 * Whether this level is limited to the domains it names.
	 *
	 * Listing domains restricts a level whatever it costs. On a priced level
	 * that means "free to these addresses, sold to everyone else". On a level
	 * that is already free it means "only these addresses may take it" — which
	 * is what a school, library or staff plan is for, and without it the plan
	 * is free to the entire internet.
	 *
	 * @param Level $level Level to inspect.
	 * @return bool
	 */
	public static function restricts( Level $level ): bool {
		return ! empty( self::domains_for( $level ) );
	}

	/**
	 * What the sign-up form tells a reader about who this level is for.
	 *
	 * The default wording has to cover every arrangement a publisher might
	 * have — a school, an employer, a library, a membership — so it says
	 * "specific organizations" and names none of them. A publisher who knows
	 * exactly who their plan is for can say so instead, and should: "Free for
	 * Meeker School District staff" answers the reader's question, where the
	 * generic sentence only tells them to try their address and find out.
	 *
	 * @param Level $level Level being claimed.
	 * @return string
	 */
	public static function notice_for( Level $level ): string {
		$notice = trim( (string) $level->domain_notice );

		if ( '' === $notice ) {
			$notice = __( 'This plan is for members of specific organizations. Enter your organization email address and we will send a 6-digit code to confirm it is yours.', 'paywallproject' );
		}

		/**
		 * Filters the notice shown above a domain-restricted level's sign-up form.
		 *
		 * Useful for wording every restricted level the same way without typing
		 * it into each one.
		 *
		 * @param string $notice The notice text.
		 * @param Level  $level  The level being claimed.
		 */
		return (string) apply_filters( 'ppaccess_domain_restriction_notice', $notice, $level );
	}

	/**
	 * Whether a level is free to this address by virtue of its domain.
	 *
	 * @param Level  $level Level being claimed.
	 * @param string $email Address claiming it.
	 * @return bool
	 */
	public static function grants( Level $level, string $email ): bool {
		if ( 'active' !== $level->status ) {
			return false;
		}
		return EmailDomainPolicy::email_matches( $email, self::domains_for( $level ) );
	}
}
