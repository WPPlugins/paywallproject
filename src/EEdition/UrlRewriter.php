<?php
/**
 * Swaps public PDF URLs in HTML for protected ones.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\EEdition;

use Closure;

/**
 * Finds uploads PDF URLs in markup and asks a resolver for a replacement.
 *
 * The dFlip plugin prints the PDF twice: in an HTML attribute and inside a JSON blob in
 * an inline script, where json_encode() has escaped every slash. Both forms
 * are matched, and the replacement is written back in the same form. The
 * whole URL is replaced, query string included: the protected URL carries
 * its own query, and a `?ver=2` left behind would end up inside the token.
 *
 * @package PaywallProjectAccess\EEdition
 */
final class UrlRewriter {

	/**
	 * Rewrite.
	 *
	 * @param string  $html      Markup.
	 * @param string  $base_path Uploads URL path, such as `/wp-content/uploads`.
	 * @param string  $host      Site host; URLs naming any other host are left alone.
	 * @param Closure $resolve   Callback fn( string $relative ): ?string. Gets the path inside uploads (`2026/02/a.pdf`), returns the new URL or null to leave it.
	 * @return string
	 */
	public static function rewrite( string $html, string $base_path, string $host, Closure $resolve ): string {
		if ( '' === $html || false === stripos( $html, '.pdf' ) ) {
			return $html;
		}
		$base_path = trim( $base_path, '/' );
		if ( '' === $base_path ) {
			return $html;
		}
		$slash   = '\\\\?/';
		$base_re = implode( $slash, array_map( static fn( string $p ): string => preg_quote( $p, '#' ), explode( '/', $base_path ) ) );
		$pattern = '#(?:https?:)?(?:' . $slash . $slash . '(?<host>[A-Za-z0-9.\-]+(?::\d+)?))?' . $slash . $base_re . $slash . '(?<rel>[^"\'\s<>?\#]+?\.pdf)(?![A-Za-z0-9])(?:\?[^"\'\s<>\#\\\\]*)?#i';

		return (string) preg_replace_callback(
			$pattern,
			static function ( array $m ) use ( $host, $resolve ): string {
				if ( '' !== ( $m['host'] ?? '' ) && 0 !== strcasecmp( (string) preg_replace( '/:\d+$/', '', $m['host'] ), $host ) ) {
					return $m[0];
				}
				$escaped = str_contains( $m[0], '\\/' );
				$rel     = rawurldecode( str_replace( '\\/', '/', $m['rel'] ) );
				$url     = $resolve( $rel );
				if ( null === $url ) {
					return $m[0];
				}
				return $escaped ? str_replace( '/', '\\/', $url ) : $url;
			},
			$html
		);
	}
}
