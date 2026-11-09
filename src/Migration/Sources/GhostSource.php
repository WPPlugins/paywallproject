<?php
/**
 * Ghost members, read through Ghost's Admin API.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Migration\Sources;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are escaped at REST/admin output boundaries.

use Closure;
use PaywallProjectAccess\Support\OperationException;

/**
 * Reads a Ghost site's paid, complimentary, and gift members with an Admin
 * API key from a Ghost custom integration. Read only: it only lists members.
 *
 * Ghost bills through the publisher's own Stripe account, so a paid member's
 * subscription (sub_…) and customer (cus_…) can be linked here when
 * PaywallProject uses the same Stripe account. Complimentary and gift
 * members have no Stripe subscription; they keep their tier's end date.
 *
 * Authentication is a short-lived HS256 JWT signed with the key's secret,
 * sent as "Authorization: Ghost <token>", as Ghost's Admin API documents.
 *
 * @package PaywallProjectAccess
 */
final class GhostSource implements ImportSource {

	public const PAGE = 100;

	private const FILTER = 'status:-free';

	/**
	 * @param string                                      $url    Ghost admin URL, from normalize_url().
	 * @param string                                      $key    Admin API key, id:secret.
	 * @param list<array{id:int,name:string,slug:string}> $levels Levels here, for hints.
	 * @param SourceHttp                                  $http   HTTP.
	 * @param Closure|null                                $clock  `fn(): int`, for tests.
	 */
	public function __construct(
		private readonly string $url,
		private readonly string $key,
		private readonly array $levels,
		private readonly SourceHttp $http,
		private readonly ?Closure $clock = null
	) {}

	/**
	 * A Ghost admin URL as scheme://host[:port][/path], or null when it is not
	 * an http(s) URL.
	 *
	 * @param string $url As typed.
	 */
	public static function normalize_url( string $url ): ?string {
		$url = trim( $url );
		if ( 1 === preg_match( '#^[a-z][a-z0-9+.-]*://#i', $url ) && 1 !== preg_match( '#^https?://#i', $url ) ) {
			return null;
		}
		if ( '' !== $url && ! preg_match( '#^https?://#i', $url ) ) {
			$url = 'https://' . $url;
		}
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || ! in_array( strtolower( (string) ( $parts['scheme'] ?? '' ) ), array( 'http', 'https' ), true ) ) {
			return null;
		}
		$path = (string) preg_replace( '#/ghost(/.*)?$#', '', rtrim( (string) ( $parts['path'] ?? '' ), '/' ) );
		return strtolower( (string) $parts['scheme'] ) . '://' . strtolower( (string) $parts['host'] ) . ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' ) . $path;
	}

	/**
	 * Whether a key looks like a Ghost Admin API key: hex id, colon, hex secret.
	 *
	 * @param string $key Key.
	 */
	public static function valid_key( string $key ): bool {
		return 1 === preg_match( '/\A[a-f0-9]{8,64}:([a-f0-9]{2}){16,64}\z/i', trim( $key ) );
	}

	/**
	 * Source ID.
	 */
	public function id(): string {
		return 'ghost';
	}

	/**
	 * Name people know the source by.
	 */
	public function label(): string {
		return 'Ghost';
	}

	/**
	 * What this source holds, or null when there is nothing to import.
	 *
	 * @return array{members:int|null,summary:string}|null
	 */
	public function detect(): ?array {
		$page    = $this->members( 1, 1 );
		$members = (int) ( $page['meta']['pagination']['total'] ?? 0 );
		return array(
			'members' => $members,
			/* translators: 1: members, 2: Ghost site address. */
			'summary' => sprintf( __( '%1$d paid, complimentary, and gift members on %2$s.', 'paywallproject' ), $members, (string) wp_parse_url( $this->url, PHP_URL_HOST ) ),
		);
	}

	/**
	 * One page of members. Ghost pages by number, so every page holds PAGE
	 * members whatever $limit asks for; a page of another size would shift
	 * the next cursor.
	 *
	 * @param string $cursor Page number from the last page; '' for the first.
	 * @param int    $limit  Ignored.
	 * @return array{records:list<array<string,mixed>>,next_cursor:string|null,total:int|null}
	 */
	public function read( string $cursor, int $limit ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- The interface's limit can't apply to page-number paging.
		$page    = max( 1, (int) $cursor );
		$answer  = $this->members( $page, self::PAGE );
		$records = array();
		foreach ( (array) ( $answer['members'] ?? array() ) as $member ) {
			if ( is_array( $member ) ) {
				$records[] = $this->record( $member );
			}
		}
		$next = $answer['meta']['pagination']['next'] ?? null;
		return array(
			'records'     => $records,
			'next_cursor' => is_numeric( $next ) && (int) $next > $page ? (string) (int) $next : null,
			'total'       => isset( $answer['meta']['pagination']['total'] ) ? (int) $answer['meta']['pagination']['total'] : null,
		);
	}

	/**
	 * One page of members who aren't free, oldest first, so a page doesn't
	 * shift when someone joins during the import.
	 *
	 * @param int $page  Page.
	 * @param int $limit Members per page.
	 * @return array<string,mixed>
	 * @throws OperationException When Ghost refuses the key or can't be read.
	 */
	private function members( int $page, int $limit ): array {
		$query  = http_build_query(
			array(
				'limit'   => $limit,
				'page'    => $page,
				'filter'  => self::FILTER,
				'include' => 'tiers',
				'order'   => 'created_at asc',
			),
			'',
			'&',
			PHP_QUERY_RFC3986
		);
		$answer = $this->http->send(
			'GET',
			$this->url . '/ghost/api/admin/members/?' . $query,
			array(
				'Authorization'  => 'Ghost ' . $this->token(),
				'Accept-Version' => 'v5.0',
				'Accept'         => 'application/json',
			),
			null,
			'Ghost'
		);
		$json   = is_array( $answer['json'] ) ? $answer['json'] : array();
		if ( 200 !== $answer['code'] || ! isset( $json['members'] ) ) {
			$message = (string) ( $json['errors'][0]['message'] ?? '' );
			throw new OperationException(
				in_array( $answer['code'], array( 401, 403 ), true ) ? 'ppaccess_import_source_auth' : 'ppaccess_import_source_failed',
				in_array( $answer['code'], array( 401, 403 ), true )
					/* translators: %s: Ghost's error message. */
					? sprintf( __( 'Ghost refused the Admin API key: %s Check the key and the admin URL.', 'paywallproject' ), $message )
					/* translators: 1: HTTP status, 2: Ghost's error message. */
					: sprintf( __( 'Ghost answered with HTTP %1$d. %2$s Check the admin URL.', 'paywallproject' ), $answer['code'], $message ),
				502
			);
		}
		return $json;
	}

	/**
	 * A five-minute Admin API token.
	 */
	private function token(): string {
		list( $id, $secret ) = array_pad( explode( ':', trim( $this->key ), 2 ), 2, '' );
		$now                 = $this->now();
		$header              = SourceHttp::base64url(
			(string) wp_json_encode(
				array(
					'alg' => 'HS256',
					'typ' => 'JWT',
					'kid' => $id,
				)
			)
		);
		$payload             = SourceHttp::base64url(
			(string) wp_json_encode(
				array(
					'iat' => $now,
					'exp' => $now + 5 * MINUTE_IN_SECONDS,
					'aud' => '/admin/',
				)
			)
		);
		$binary              = ctype_xdigit( $secret ) && 0 === strlen( $secret ) % 2 ? (string) hex2bin( $secret ) : '';
		return $header . '.' . $payload . '.' . SourceHttp::base64url( hash_hmac( 'sha256', $header . '.' . $payload, $binary, true ) );
	}

	/**
	 * One member as a record.
	 *
	 * @param array<string,mixed> $member Member.
	 * @return array<string,mixed>
	 */
	private function record( array $member ): array {
		$kind = (string) ( $member['status'] ?? '' );
		$sub  = null;
		foreach ( (array) ( $member['subscriptions'] ?? array() ) as $candidate ) {
			if ( is_array( $candidate ) && ( null === $sub || self::sub_rank( $candidate ) > self::sub_rank( $sub ) ) ) {
				$sub = $candidate;
			}
		}
		$sub       = $sub ?? array();
		$price     = is_array( $sub['price'] ?? null ) ? $sub['price'] : ( is_array( $sub['plan'] ?? null ) ? $sub['plan'] : array() );
		$tiers     = array_values( array_filter( (array) ( $member['tiers'] ?? array() ), 'is_array' ) );
		$tier      = is_array( $sub['tier'] ?? null ) ? $sub['tier'] : ( $tiers[0] ?? array() );
		$tier_id   = (string) ( $tier['id'] ?? $price['tier']['tier_id'] ?? '' );
		$tier_name = (string) ( $tier['name'] ?? $price['tier']['name'] ?? '' );
		// The member's own tier entry carries the end of a complimentary or gift tier.
		$held = $tiers[0] ?? array();
		foreach ( $tiers as $candidate ) {
			if ( (string) ( $candidate['id'] ?? '' ) === $tier_id ) {
				$held = $candidate;
				break;
			}
		}
		$expiry = self::iso( $sub['current_period_end'] ?? null );
		if ( '' === $expiry && 'paid' !== $kind ) {
			$expiry = self::iso( $tier['expiry_at'] ?? $held['expiry_at'] ?? null );
		}

		$state  = (string) ( $sub['status'] ?? '' );
		$cancel = ! empty( $sub['cancel_at_period_end'] );
		if ( 'paid' === $kind ) {
			$interval = (string) ( $price['interval'] ?? '' );
			$plan_key = 'tier:' . $tier_id . ':' . ( '' !== $interval ? $interval : 'paid' );
			$period   = match ( $interval ) {
				'month' => __( 'monthly', 'paywallproject' ),
				'year' => __( 'yearly', 'paywallproject' ),
				default => __( 'paid', 'paywallproject' ),
			};
			$status = match ( true ) {
				'active' === $state && $cancel => array( 'paid_active_cancels', __( 'Paid, cancels at period end', 'paywallproject' ), 'pending_cancel' ),
				'active' === $state => array( 'paid_active', __( 'Paid, active', 'paywallproject' ), 'active' ),
				'trialing' === $state => array( 'paid_trialing', __( 'Paid, trialing', 'paywallproject' ), 'trialing' ),
				'past_due' === $state => array( 'paid_past_due', __( 'Paid, past due', 'paywallproject' ), 'past_due' ),
				'unpaid' === $state => array( 'paid_unpaid', __( 'Paid, unpaid', 'paywallproject' ), 'canceled' ),
				/* translators: %s: Stripe subscription status. */
				default => array( 'paid_' . sanitize_key( '' !== $state ? $state : 'none' ), sprintf( __( 'Paid, %s', 'paywallproject' ), '' !== $state ? $state : __( 'no subscription', 'paywallproject' ) ), SourceRecord::SKIP ),
			};
			$customer = (string) ( $sub['customer']['id'] ?? '' );
			$sub_id   = (string) ( $sub['id'] ?? '' );
			$gateway  = 'stripe';
		} else {
			$gift     = 'gift' === $kind;
			$plan_key = 'tier:' . $tier_id . ':' . ( $gift ? 'gift' : 'comped' );
			$period   = $gift ? __( 'gift', 'paywallproject' ) : __( 'complimentary', 'paywallproject' );
			$status   = $gift
				? array( 'gift', __( 'Gift', 'paywallproject' ), 'active' )
				: array( 'comped', __( 'Complimentary', 'paywallproject' ), 'active' );
			$customer = '';
			$sub_id   = '';
			$gateway  = 'manual';
		}
		if ( 'skip' !== $status[2] && SourceRecord::ended( $expiry, $this->now() ) ) {
			$status = array( 'ended', __( 'Ended: the end date has passed', 'paywallproject' ), SourceRecord::SKIP );
		}
		list( $first, $last ) = SourceRecord::split_name( (string) ( $member['name'] ?? '' ) );

		return SourceRecord::make(
			array(
				'ref'             => 'Ghost member ' . (string) ( $member['id'] ?? '' ),
				'email'           => (string) ( $member['email'] ?? '' ),
				'first_name'      => $first,
				'last_name'       => $last,
				'plan_key'        => $plan_key,
				'plan_label'      => sprintf( '%s — %s', '' !== $tier_name ? $tier_name : __( 'No tier', 'paywallproject' ), $period ),
				'status_key'      => $status[0],
				'status_label'    => $status[1],
				'status'          => $status[2],
				'expires'         => $expiry,
				'customer_id'     => str_starts_with( $customer, 'cus_' ) ? $customer : '',
				'subscription_id' => str_starts_with( $sub_id, 'sub_' ) ? $sub_id : '',
				'gateway'         => $gateway,
				'level_hint'      => SourceRecord::level_by_name( $tier_name, $this->levels ),
			)
		);
	}

	/**
	 * How well a subscription stands for the member, higher is better.
	 *
	 * @param array<string,mixed> $sub Subscription.
	 */
	private static function sub_rank( array $sub ): int {
		return array(
			'active'   => 4,
			'trialing' => 3,
			'past_due' => 2,
			'unpaid'   => 1,
		)[ (string) ( $sub['status'] ?? '' ) ] ?? 0;
	}

	/**
	 * A date from Ghost as ISO 8601 UTC, or ''. Ghost sends ISO strings, but a
	 * tier's expiry_at comes as milliseconds since 1970.
	 *
	 * @param mixed $value Date.
	 */
	private static function iso( mixed $value ): string {
		if ( is_int( $value ) || is_float( $value ) || ( is_string( $value ) && ctype_digit( $value ) ) ) {
			$number = (int) $value;
			return SourceRecord::iso( $number > 100_000_000_000 ? intdiv( $number, 1000 ) : $number );
		}
		$time = is_string( $value ) && '' !== $value ? strtotime( $value ) : false;
		return false === $time ? '' : SourceRecord::iso( $time );
	}

	/**
	 * Now, or the test clock.
	 */
	private function now(): int {
		return null === $this->clock ? time() : (int) ( $this->clock )();
	}
}
