<?php
/**
 * Email-domain policy for free registration.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Registration;

use PaywallProjectAccess\Support\Settings;

/**
 * Decides whether an email address may be used for free registration.
 *
 * Publishers can paste a blocklist of disposable / throwaway email domains
 * (one per line, or comma-separated) into the free-registration settings.
 * The blocklist only affects the *free* sign-up paths — paid checkout is
 * never gated by this, so a blocked address can still subscribe to a paid
 * level.
 *
 * @package PaywallProjectAccess\Registration
 */
final class EmailDomainPolicy {

	/**
	 * Settings option key holding the raw blocklist text.
	 */
	public const OPTION_KEY = 'free_reg_blocked_domains';

	/**
	 * Whether an email's domain is blocked for free registration.
	 *
	 * Matches the exact domain and any subdomain of a blocked domain (so a
	 * blocked "moakt.cc" also blocks "mail.moakt.cc") — but never a domain
	 * that merely ends with the same string without a dot boundary (so a
	 * blocked "mail.net" does not block "gmail.net"). Returns false when the
	 * blocklist is empty (feature off) or the address has no parseable domain.
	 *
	 * @param Settings $settings Settings instance.
	 * @param string   $email    Email address to test.
	 * @return bool True when the address is blocked for free registration.
	 */
	public static function is_blocked( Settings $settings, string $email ): bool {
		return self::email_matches( $email, self::blocked_domains( $settings ) );
	}

	/**
	 * Whether an email's domain appears in a list of domains.
	 *
	 * Shared by the free-registration blocklist and by per-level domain grants,
	 * so both answer "is this address in this list" the same way: exact domain
	 * or any subdomain of one, never a bare suffix match.
	 *
	 * @param string            $email   Email address to test.
	 * @param array<int,string> $domains Normalized domains, from parse_list().
	 * @return bool True when the address's domain is in the list.
	 */
	public static function email_matches( string $email, array $domains ): bool {
		if ( empty( $domains ) ) {
			return false;
		}

		$domain = self::domain_of( $email );
		if ( '' === $domain ) {
			return false;
		}

		foreach ( $domains as $needle ) {
			if ( $domain === $needle || str_ends_with( $domain, '.' . $needle ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Parse free-form domain input into a normalized, unique domain list.
	 *
	 * Accepts newlines and/or commas, and tolerates "alias@domain.com",
	 * "http://domain.com" and "@domain.com" by reducing each entry to its host.
	 *
	 * @param string $raw Raw textarea contents.
	 * @return array<int,string> Unique, lowercased domains.
	 */
	public static function parse_list( string $raw ): array {
		if ( '' === trim( $raw ) ) {
			return array();
		}

		$lines = preg_split( '/[\r\n,]+/', $raw );
		if ( false === $lines ) {
			return array();
		}

		$domains = array();
		foreach ( $lines as $line ) {
			$domain = self::normalize_domain( (string) $line );
			if ( '' !== $domain ) {
				$domains[ $domain ] = true;
			}
		}
		return array_keys( $domains );
	}

	/**
	 * Parse the stored blocklist into a normalized set of lowercase domains.
	 *
	 * Accepts newline- and/or comma-separated input, tolerates stray entries
	 * like "alias@domain.com", "http://domain.com", or "@domain.com" by
	 * reducing each line to its bare host.
	 *
	 * @param Settings $settings Settings instance.
	 * @return array<int,string> Unique, lowercased domains.
	 */
	private static function blocked_domains( Settings $settings ): array {
		return self::parse_list( (string) $settings->get( self::OPTION_KEY, '' ) );
	}

	/**
	 * Reduce a free-form blocklist line to a bare lowercase host.
	 *
	 * @param string $line Raw line.
	 * @return string Normalized domain, or '' when nothing usable remains.
	 */
	private static function normalize_domain( string $line ): string {
		$line = strtolower( trim( $line ) );
		if ( '' === $line ) {
			return '';
		}
		// Strip a scheme and any path if someone pasted a URL.
		if ( false !== strpos( $line, '://' ) ) {
			$line = (string) wp_parse_url( $line, PHP_URL_HOST );
		}
		// Keep only the part after an "@" if an address or "@domain" was pasted.
		if ( false !== strpos( $line, '@' ) ) {
			$line = substr( $line, strrpos( $line, '@' ) + 1 );
		}
		// Drop any leftover path/whitespace.
		$line = trim( (string) preg_replace( '#[/\s].*$#', '', $line ) );
		return trim( $line, '.' );
	}

	/**
	 * Extract the lowercase domain from an email address.
	 *
	 * @param string $email Email address.
	 * @return string Domain, or '' when the address has no domain part.
	 */
	private static function domain_of( string $email ): string {
		$email = strtolower( trim( $email ) );
		$at    = strrpos( $email, '@' );
		if ( false === $at ) {
			return '';
		}
		return trim( substr( $email, $at + 1 ), '.' );
	}
}
