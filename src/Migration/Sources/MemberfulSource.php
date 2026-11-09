<?php
/**
 * Memberful members, read through Memberful's GraphQL API.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Migration\Sources;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are escaped at REST/admin output boundaries.

use Closure;
use PaywallProjectAccess\Support\OperationException;

/**
 * Reads a Memberful account's members with an API key from a Memberful
 * custom application. Read only: it only runs queries, never mutations.
 *
 * Memberful charges saved cards itself instead of using Stripe
 * subscriptions, so there is nothing in Stripe to take over. Readers are
 * imported with their end date, no Stripe IDs, and the re-subscribe flag:
 * they keep access until that date and need to subscribe again here.
 *
 * The API is one POST endpoint, https://ACCOUNT.memberful.com/api/graphql,
 * with "Authorization: Bearer KEY". Members come as a connection paged with
 * first/after and pageInfo.endCursor/hasNextPage. A dashboard "plan" is a
 * Pass in the API, and a "price" is a Plan. expiresAt is a Unix time.
 *
 * @package PaywallProjectAccess
 */
final class MemberfulSource implements ImportSource {

	public const PAGE = 100;

	/**
	 * Subscription fields to ask for, fullest first. If Memberful's schema
	 * lacks a field, the next set is tried.
	 */
	private const FIELD_SETS = array(
		'id active autorenew pastDue expiresAt plan { id label } pass { id name }',
		'id active autorenew expiresAt plan { id label } pass { id name }',
		'id active expiresAt plan { id label }',
	);

	/**
	 * @param string                                      $url    https://ACCOUNT.memberful.com, from normalize_url().
	 * @param string                                      $key    API key.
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
	 * The account URL, https://ACCOUNT.memberful.com, from what was typed:
	 * the account name, its memberful.com address, or any URL on it. Null
	 * when it isn't a memberful.com account, so the key is never sent
	 * anywhere else.
	 *
	 * @param string $input As typed.
	 */
	public static function normalize_url( string $input ): ?string {
		$input = strtolower( trim( $input ) );
		if ( 1 === preg_match( '/\A[a-z0-9][a-z0-9-]*\z/', $input ) ) {
			$input .= '.memberful.com';
		}
		$host = (string) wp_parse_url( preg_match( '#^https?://#', $input ) ? $input : 'https://' . $input, PHP_URL_HOST );
		return 1 === preg_match( '/\A[a-z0-9][a-z0-9-]*\.memberful\.com\z/', $host ) ? 'https://' . $host : null;
	}

	/**
	 * Source ID.
	 */
	public function id(): string {
		return 'memberful';
	}

	/**
	 * Name people know the source by.
	 */
	public function label(): string {
		return 'Memberful';
	}

	/**
	 * What this source holds, or null when there is nothing to import.
	 *
	 * @return array{members:int|null,summary:string}|null
	 */
	public function detect(): ?array {
		$this->query( '{ members(first: 1) { pageInfo { hasNextPage } } }' );
		return array(
			'members' => null,
			/* translators: %s: Memberful account address. */
			'summary' => sprintf( __( 'Connected to %s.', 'paywallproject' ), (string) wp_parse_url( $this->url, PHP_URL_HOST ) ),
		);
	}

	/**
	 * One page of records.
	 *
	 * @param string $cursor Where the last page ended; '' for the first.
	 * @param int    $limit  Most records to return.
	 * @return array{records:list<array<string,mixed>>,next_cursor:string|null,total:int|null}
	 * @throws OperationException When Memberful refuses the key or the query.
	 */
	public function read( string $cursor, int $limit ): array {
		$after   = '' !== $cursor ? ', after: ' . wp_json_encode( $cursor ) : '';
		$first   = max( 1, min( self::PAGE, $limit ) );
		$data    = null;
		$no_ends = false;
		foreach ( self::FIELD_SETS as $index => $fields ) {
			try {
				$data = $this->query( "{ members(first: {$first}{$after}) { pageInfo { endCursor hasNextPage } nodes { id email fullName subscriptions { {$fields} } } } }" );
				break;
			} catch ( OperationException $e ) {
				if ( str_contains( $e->getMessage(), 'nteger' ) && ! $no_ends ) {
					// Memberful can't send an end date after 2038; read this page without them.
					$no_ends = true;
					$data    = $this->query( "{ members(first: {$first}{$after}) { pageInfo { endCursor hasNextPage } nodes { id email fullName subscriptions { " . str_replace( 'expiresAt ', '', $fields ) . ' } } } }' );
					break;
				}
				if ( 'ppaccess_import_source_schema' !== $e->operation_code() || count( self::FIELD_SETS ) - 1 === $index ) {
					throw $e;
				}
			}
		}
		$members = (array) ( $data['members'] ?? array() );
		$records = array();
		foreach ( (array) ( $members['nodes'] ?? array() ) as $member ) {
			if ( is_array( $member ) ) {
				$records[] = $this->record( $member, $no_ends );
			}
		}
		$info = (array) ( $members['pageInfo'] ?? array() );
		return array(
			'records'     => $records,
			'next_cursor' => ! empty( $info['hasNextPage'] ) && '' !== (string) ( $info['endCursor'] ?? '' ) ? (string) $info['endCursor'] : null,
			'total'       => null,
		);
	}

	/**
	 * Run a query and return its data.
	 *
	 * @param string $query GraphQL query.
	 * @return array<string,mixed>
	 * @throws OperationException When Memberful refuses the key or the query.
	 */
	private function query( string $query ): array {
		$answer = $this->http->send(
			'POST',
			$this->url . '/api/graphql',
			array(
				'Authorization' => 'Bearer ' . trim( $this->key ),
				'Content-Type'  => 'application/json',
				'Accept'        => 'application/json',
			),
			(string) wp_json_encode( array( 'query' => $query ) ),
			'Memberful'
		);
		$json   = is_array( $answer['json'] ) ? $answer['json'] : array();
		$errors = array_values( array_filter( (array) ( $json['errors'] ?? array() ), 'is_array' ) );
		if ( array() !== $errors || 200 !== $answer['code'] || ! is_array( $json['data'] ?? null ) ) {
			$message = (string) ( $errors[0]['message'] ?? '' );
			$auth    = in_array( $answer['code'], array( 401, 403 ), true ) || str_contains( strtolower( $message ), 'authentication' );
			$schema  = str_contains( $message, "doesn't exist" ) || str_contains( $message, 'does not exist' );
			throw new OperationException(
				$auth ? 'ppaccess_import_source_auth' : ( $schema ? 'ppaccess_import_source_schema' : 'ppaccess_import_source_failed' ),
				$auth
					/* translators: %s: Memberful's error message. */
					? sprintf( __( 'Memberful refused the API key: %s Check the key and the account address.', 'paywallproject' ), $message )
					/* translators: 1: HTTP status, 2: Memberful's error message. */
					: sprintf( __( 'Memberful answered with HTTP %1$d. %2$s', 'paywallproject' ), $answer['code'], $message ),
				502
			);
		}
		return $json['data'];
	}

	/**
	 * One member as a record.
	 *
	 * @param array<string,mixed> $member  Member.
	 * @param bool                $no_ends Whether this page was read without end dates.
	 * @return array<string,mixed>
	 */
	private function record( array $member, bool $no_ends ): array {
		$sub = null;
		foreach ( (array) ( $member['subscriptions'] ?? array() ) as $candidate ) {
			if ( ! is_array( $candidate ) ) {
				continue;
			}
			$better = null === $sub
				|| ( ! empty( $candidate['active'] ) && empty( $sub['active'] ) )
				|| ( ! empty( $candidate['active'] ) === ! empty( $sub['active'] ) && (int) ( $candidate['expiresAt'] ?? 0 ) > (int) ( $sub['expiresAt'] ?? 0 ) );
			if ( $better ) {
				$sub = $candidate;
			}
		}
		$sub     = $sub ?? array();
		$active  = ! empty( $sub['active'] );
		$expires = SourceRecord::iso( (int) ( $sub['expiresAt'] ?? 0 ) );
		$status  = match ( true ) {
			! $active => array( 'inactive', __( 'Not active', 'paywallproject' ), SourceRecord::SKIP ),
			! empty( $sub['pastDue'] ) => array( 'past_due', __( 'Active, payment past due', 'paywallproject' ), 'past_due' ),
			array_key_exists( 'autorenew', $sub ) && false === $sub['autorenew'] => array( 'active_ending', __( 'Active, does not renew', 'paywallproject' ), 'pending_cancel' ),
			default => array( 'active', __( 'Active, renews', 'paywallproject' ), 'active' ),
		};
		if ( $active && SourceRecord::ended( $expires, $this->now() ) ) {
			$status = array( 'ended', __( 'Ended: the end date has passed', 'paywallproject' ), SourceRecord::SKIP );
		}
		$pass                 = (string) ( $sub['pass']['name'] ?? '' );
		$price                = (string) ( $sub['plan']['label'] ?? '' );
		$plan                 = (string) ( $sub['plan']['id'] ?? '' );
		list( $first, $last ) = SourceRecord::split_name( (string) ( $member['fullName'] ?? '' ) );

		$notes = array();
		if ( SourceRecord::SKIP !== $status[2] ) {
			$notes[] = __( 'Memberful bills this reader itself: stop Memberful\'s renewals so they aren\'t charged twice.', 'paywallproject' );
		}
		if ( $no_ends ) {
			$notes[] = __( 'Memberful couldn\'t send end dates for this page because one of them is after 2038, so no end date is imported for this reader.', 'paywallproject' );
		}

		return SourceRecord::make(
			array(
				'ref'          => 'Memberful member ' . (string) ( $member['id'] ?? '' ),
				'email'        => (string) ( $member['email'] ?? '' ),
				'first_name'   => $first,
				'last_name'    => $last,
				'plan_key'     => 'plan:' . ( '' !== $plan ? $plan : 'none' ),
				'plan_label'   => '' !== $pass && '' !== $price ? $pass . ' — ' . $price : ( '' !== $pass . $price ? $pass . $price : __( 'No plan', 'paywallproject' ) ),
				'status_key'   => $status[0],
				'status_label' => $status[1],
				'status'       => $status[2],
				'expires'      => $expires,
				'gateway'      => 'manual',
				'resubscribe'  => SourceRecord::SKIP !== $status[2],
				'level_hint'   => SourceRecord::level_by_name( '' !== $pass ? $pass : $price, $this->levels ),
				'note'         => implode( ' ', $notes ),
			)
		);
	}

	/**
	 * Now, or the test clock.
	 */
	private function now(): int {
		return null === $this->clock ? time() : (int) ( $this->clock )();
	}
}
