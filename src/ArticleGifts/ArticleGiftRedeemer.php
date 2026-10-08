<?php
/**
 * ArticleGiftRedeemer — the read side of a gift link.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\ArticleGifts;

// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- The claim cookie is a public capability value, not a form submission; it is unslashed, sanitized, and validated against the database below.

use WP_Post;

/**
 * Decides whether a request may read a post because it arrived through a gift
 * link, and spends the link the first time it is opened.
 *
 * This runs exclusively from the /restrictions/resolve REST endpoint, never
 * during page render. That is deliberate: the rendered page has to look the
 * same to every anonymous visitor or a full-page cache will store one reader's
 * unlocked article under the gift URL and serve it to everyone. The REST call
 * is never cached, so it is the only safe place to make a per-visitor decision
 * — the same reason the meter resolves there.
 *
 * A gift is single-use. The first reader to open the link spends it, and a
 * claim cookie then binds it to that browser so reloading or coming back later
 * still works until the link expires. Anyone else handed the same URL gets the
 * normal paywall.
 *
 * @package PaywallProjectAccess\ArticleGifts
 */
final class ArticleGiftRedeemer {

	/** Query parameter carrying the gift token. */
	public const QUERY_VAR = 'ppgift';

	/** Cookie name prefix; the post id is appended so lookups stay single-row. */
	private const COOKIE_PREFIX = 'ppaccess_gift_p';

	/**
	 * Constructor.
	 *
	 * @param ArticleGiftRepository $gifts Gift repository.
	 */
	public function __construct( private readonly ArticleGiftRepository $gifts ) {}

	/**
	 * Whether a gift grants this request access to the post, spending an
	 * unopened link in the process.
	 *
	 * @param WP_Post $post  Post being requested.
	 * @param string  $token Gift token from the reader's URL, if any.
	 * @return bool True when a gift grants access.
	 */
	public function grants_access( WP_Post $post, string $token ): bool {
		$post_id = (int) $post->ID;

		if ( '' !== $token ) {
			$gift = $this->gifts->find_by_token( $token );
			if ( $this->gift_is_usable( $gift, $post_id ) ) {
				if ( ArticleGiftRepository::STATUS_REDEEMED === (string) $gift['status'] ) {
					// Already spent — only the browser that claimed it reads on.
					if ( $this->cookie_matches( $gift ) ) {
						return true;
					}
				} elseif ( $this->claim( $gift ) ) {
					return true;
				}
			}
		}

		// The token was missing, spent by someone else, or expired — but the
		// reader may still hold a claim cookie of their own for this article, so
		// returning to it (or being handed a stranger's dead link) never costs
		// them the gift they legitimately opened.
		return $this->cookie_grants( $post_id );
	}

	/**
	 * Read and sanitize a gift token submitted by the resolver.
	 *
	 * @param mixed $raw Raw request value.
	 * @return string Token, or an empty string when absent or malformed.
	 */
	public static function sanitize_token( mixed $raw ): string {
		if ( ! is_string( $raw ) || '' === $raw ) {
			return '';
		}
		// Tokens are wp_generate_password() output without special characters.
		return (string) preg_replace( '/[^A-Za-z0-9]/', '', $raw );
	}

	/**
	 * Whether the current request carries a gift token in its query string.
	 *
	 * Used by the restriction engine to keep such requests on the JS resolver
	 * path, since the gift can only be evaluated there.
	 *
	 * @return bool
	 */
	public static function request_has_token(): bool {
		return ! empty( $_GET[ self::QUERY_VAR ] );
	}

	/**
	 * Whether a gift row could still grant access to this post.
	 *
	 * @param array<string,mixed>|null $gift    Gift row.
	 * @param int                      $post_id Post being requested.
	 * @return bool
	 */
	private function gift_is_usable( ?array $gift, int $post_id ): bool {
		if ( null === $gift ) {
			return false;
		}
		if ( (int) ( $gift['post_id'] ?? 0 ) !== $post_id ) {
			return false;
		}
		if ( ArticleGiftRepository::STATUS_REVOKED === (string) ( $gift['status'] ?? '' ) ) {
			return false;
		}
		return ! $this->is_expired( $gift );
	}

	/**
	 * Whether a gift row is past its expiry.
	 *
	 * @param array<string,mixed> $gift Gift row.
	 * @return bool
	 */
	private function is_expired( array $gift ): bool {
		return $this->expires_timestamp( $gift ) <= time();
	}

	/**
	 * Expiry of a gift row as a Unix timestamp. Stored values are GMT.
	 *
	 * @param array<string,mixed> $gift Gift row.
	 * @return int Timestamp, or 0 when unparseable.
	 */
	private function expires_timestamp( array $gift ): int {
		$ts = strtotime( (string) ( $gift['expires_at'] ?? '' ) . ' UTC' );
		return is_int( $ts ) ? $ts : 0;
	}

	/**
	 * Spend an unopened gift for the current browser.
	 *
	 * @param array<string,mixed> $gift Gift row.
	 * @return bool True when this request claimed it.
	 */
	private function claim( array $gift ): bool {
		$gift_id = (int) $gift['id'];
		$secret  = wp_generate_password( 32, false );
		if ( ! $this->gifts->claim( $gift_id, self::hash_secret( $secret ) ) ) {
			// Lost the race to a concurrent first open, or it was revoked in the
			// meantime. Either way this reader does not get the gift.
			return false;
		}

		$this->set_claim_cookie( (int) $gift['post_id'], $gift_id, $secret, $this->expires_timestamp( $gift ) );

		/**
		 * Fires when a gift link is opened and spent.
		 *
		 * @param int   $post_id Gifted post id.
		 * @param array $gift    Gift row as it was before being claimed.
		 */
		do_action( 'ppaccess_article_gift_redeemed', (int) $gift['post_id'], $gift );

		return true;
	}

	/**
	 * Whether the request's claim cookie belongs to this gift.
	 *
	 * @param array<string,mixed> $gift Gift row.
	 * @return bool
	 */
	private function cookie_matches( array $gift ): bool {
		$claim = $this->cookie_claim( (int) ( $gift['post_id'] ?? 0 ) );
		if ( null === $claim || $claim['gift_id'] !== (int) $gift['id'] ) {
			return false;
		}
		$stored = (string) ( $gift['claim_hash'] ?? '' );
		return '' !== $stored && hash_equals( $stored, self::hash_secret( $claim['secret'] ) );
	}

	/**
	 * Whether a claim cookie alone (no token in the URL) grants access to a post.
	 *
	 * @param int $post_id Post being requested.
	 * @return bool
	 */
	private function cookie_grants( int $post_id ): bool {
		$claim = $this->cookie_claim( $post_id );
		if ( null === $claim ) {
			return false;
		}
		$gift = $this->gifts->find( $claim['gift_id'] );
		if ( ! $this->gift_is_usable( $gift, $post_id ) ) {
			return false;
		}
		return $this->cookie_matches( $gift );
	}

	/**
	 * Parse the claim cookie for a post.
	 *
	 * @param int $post_id Post being requested.
	 * @return array{gift_id:int,secret:string}|null Parsed claim, or null.
	 */
	private function cookie_claim( int $post_id ): ?array {
		$name = self::COOKIE_PREFIX . $post_id;
		if ( '' === \PaywallProjectAccess\Support\Request::cookie( $name ) ) {
			return null;
		}
		$raw   = \PaywallProjectAccess\Support\Request::cookie( $name );
		$parts = explode( ':', $raw, 2 );
		if ( 2 !== count( $parts ) || '' === $parts[1] ) {
			return null;
		}
		$gift_id = (int) $parts[0];
		if ( $gift_id <= 0 ) {
			return null;
		}
		return array(
			'gift_id' => $gift_id,
			'secret'  => $parts[1],
		);
	}

	/**
	 * Bind this browser to a claimed gift.
	 *
	 * @param int    $post_id Gifted post id.
	 * @param int    $gift_id Gift id.
	 * @param string $secret  Claim secret (only the hash is stored server-side).
	 * @param int    $expires Cookie/gift expiry timestamp.
	 */
	private function set_claim_cookie( int $post_id, int $gift_id, string $secret, int $expires ): void {
		$name  = self::COOKIE_PREFIX . $post_id;
		$value = $gift_id . ':' . $secret;

		// Populate $_COOKIE too: the cookie header only reaches us on the *next*
		// request, but the rest of this one still needs to see the claim.
		$_COOKIE[ $name ] = $value;

		if ( headers_sent() ) {
			return;
		}
		setcookie(
			$name,
			$value,
			array(
				'expires'  => $expires > time() ? $expires : time() + DAY_IN_SECONDS,
				'path'     => '/',
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);
	}

	/**
	 * Hash a claim secret for storage.
	 *
	 * @param string $secret Claim secret.
	 * @return string Hex digest.
	 */
	private static function hash_secret( string $secret ): string {
		return hash( 'sha256', $secret );
	}
}
