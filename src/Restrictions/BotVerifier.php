<?php
/**
 * BotVerifier — confirms a crawler is who its User-Agent claims, without
 * letting a slow resolver hold a PHP worker.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Restrictions;

/**
 * Verifies search-engine crawlers by reverse then forward DNS.
 *
 * The User-Agent is attacker-controlled, so "is this Googlebot?" can only be
 * answered by resolving the connecting IP. The previous implementation did
 * that with gethostbyaddr(), which PHP offers no way to time out: a single
 * unresponsive PTR authority blocked a worker for as long as the system
 * resolver was willing to retry — 16 seconds measured in production, against
 * 0.06 seconds for a healthy lookup. Because anyone can send
 * "User-Agent: Googlebot", that turned one cheap request into one occupied
 * worker, and bursts of them into an exhausted pool.
 *
 * Two changes make it safe: every lookup is bounded by an explicit timeout,
 * and every verdict is cached per IP so a repeat visitor costs nothing.
 * Rejections are cached too — those are the spoofed requests, and they are the
 * ones that arrive in volume.
 *
 * @package PaywallProjectAccess\Restrictions
 */
final class BotVerifier {

	/** Cache key prefix for per-IP verdicts. */
	private const CACHE_PREFIX = 'ppaccess_botv_';

	/** How long a confirmed crawler IP stays trusted. Crawler IPs are stable. */
	private const TTL_VERIFIED = WEEK_IN_SECONDS;

	/**
	 * How long a rejection is remembered.
	 *
	 * Shorter than a pass so a genuine crawler is not locked out for a week by
	 * one transient resolver failure, but long enough that a spoofing client
	 * hammering the site resolves once rather than once per request.
	 */
	private const TTL_REJECTED = HOUR_IN_SECONDS;

	/**
	 * How long a failure to reach any verdict is remembered.
	 *
	 * Long enough that a flood arriving during a DNS outage does not cost a
	 * lookup per request, short enough that a real crawler is serving indexable
	 * content again a minute after the resolver recovers.
	 */
	private const TTL_UNRESOLVED = MINUTE_IN_SECONDS;

	/** Default per-query budget. Healthy lookups finish far inside this. */
	private const DEFAULT_TIMEOUT_MS = 300;

	/**
	 * How many resolvers one question may be put to.
	 *
	 * A cap rather than "all of them" because the budget is split between them:
	 * past two, each attempt gets too little time to be worth making.
	 */
	private const MAX_RESOLVERS = 2;

	/** DNS record types used here. */
	private const TYPE_A    = 1;
	private const TYPE_PTR  = 12;
	private const TYPE_AAAA = 28;

	/**
	 * Crawlers we will vouch for, and the PTR suffixes that prove them.
	 *
	 * AhrefsBot used to appear in the User-Agent list with no entry here, so
	 * every AhrefsBot request paid for a lookup and was then rejected on the
	 * missing expectation. It is left out deliberately: an SEO crawler that
	 * sends no readers has no claim on paywalled content.
	 */
	private const BOTS = array(
		'Googlebot'   => array( '.googlebot.com', '.google.com' ),
		'Bingbot'     => array( '.search.msn.com' ),
		'DuckDuckBot' => array( '.duckduckgo.com' ),
		'YandexBot'   => array( '.yandex.ru', '.yandex.com', '.yandex.net' ),
		'Baiduspider' => array( '.baidu.com' ),
		'Applebot'    => array( '.applebot.apple.com' ),
	);

	/**
	 * Which crawler a User-Agent claims to be, if any.
	 *
	 * @param string $user_agent Raw User-Agent header.
	 * @return string Bot name, or '' when nothing is claimed.
	 */
	public function claimed_bot( string $user_agent ): string {
		if ( '' === $user_agent ) {
			return '';
		}
		foreach ( array_keys( self::BOTS ) as $name ) {
			if ( stripos( $user_agent, $name ) !== false ) {
				return $name;
			}
		}
		return '';
	}

	/**
	 * Whether this IP really belongs to the crawler it claims to be.
	 *
	 * @param string $bot Bot name from claimed_bot().
	 * @param string $ip  Connecting IP.
	 * @return bool
	 */
	public function verify( string $bot, string $ip ): bool {
		if ( '' === $bot || '' === $ip || ! isset( self::BOTS[ $bot ] ) ) {
			return false;
		}

		$key    = self::CACHE_PREFIX . md5( $bot . '|' . $ip );
		$cached = get_transient( $key );
		if ( '1' === $cached ) {
			return true;
		}
		if ( '0' === $cached ) {
			return false;
		}

		$verified = $this->resolve_and_confirm( $bot, $ip );

		// A verdict and a failure to reach one are different facts, and caching
		// them alike is what would hurt. "Not this crawler" is settled — the
		// resolver answered and the name did not check out — so it is worth
		// remembering for an hour; those are the spoofed requests and they
		// arrive in volume. "The resolver did not answer" settles nothing, and
		// remembering it for an hour would serve the paywall to a real crawler
		// for an hour on the strength of one transient DNS hiccup, which is a
		// slow thing to notice and a slow thing to recover from. It is still
		// cached briefly, so a flood during an outage does not turn into a
		// lookup per request.
		if ( null === $verified ) {
			set_transient( $key, '0', self::TTL_UNRESOLVED );
			return false;
		}

		set_transient(
			$key,
			$verified ? '1' : '0',
			$verified ? self::TTL_VERIFIED : self::TTL_REJECTED
		);
		return $verified;
	}

	/**
	 * Reverse the IP, check the name's suffix, then confirm it forward.
	 *
	 * Both directions are required: a PTR record is set by whoever controls the
	 * IP's delegation, so on its own it proves nothing until the name resolves
	 * back to the same address.
	 *
	 * @param string $bot Bot name.
	 * @param string $ip  Connecting IP.
	 * @return bool|null True when confirmed, false when the resolver answered
	 *                   and the answer rules this crawler out, null when no
	 *                   answer was obtained at all.
	 */
	private function resolve_and_confirm( string $bot, string $ip ): ?bool {
		$timeout = $this->timeout_ms();

		$host = $this->reverse_lookup( $ip, $timeout );
		if ( null === $host ) {
			return null;
		}
		if ( '' === $host ) {
			// The resolver answered and there is no PTR record. Settled.
			return false;
		}

		$host  = strtolower( rtrim( $host, '.' ) );
		$match = false;
		foreach ( self::BOTS[ $bot ] as $suffix ) {
			if ( str_ends_with( $host, $suffix ) ) {
				$match = true;
				break;
			}
		}
		if ( ! $match ) {
			return false;
		}

		$confirmed = $this->forward_lookup( $host, $timeout, str_contains( $ip, ':' ) );
		if ( null === $confirmed ) {
			return null;
		}

		// Normalised through inet_ntop on both sides, so an abbreviated IPv6
		// address in REMOTE_ADDR still matches the record it came from.
		$normalised = @inet_pton( $ip );
		foreach ( $confirmed as $address ) {
			if ( false !== $normalised && @inet_pton( $address ) === $normalised ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Per-query timeout in milliseconds.
	 *
	 * @return int
	 */
	private function timeout_ms(): int {
		/**
		 * Filters the DNS budget for crawler verification, in milliseconds.
		 *
		 * @param int $ms Timeout per query.
		 */
		$ms = (int) apply_filters( 'ppaccess_bot_dns_timeout_ms', self::DEFAULT_TIMEOUT_MS );
		return $ms > 0 ? min( $ms, 2000 ) : self::DEFAULT_TIMEOUT_MS;
	}

	/**
	 * PTR lookup for an IP, bounded by the timeout.
	 *
	 * @param string $ip         IPv4 or IPv6 address.
	 * @param int    $timeout_ms Budget.
	 * @return string|null Hostname, '' when the resolver answered with no PTR,
	 *                     null when no answer was obtained.
	 */
	public function reverse_lookup( string $ip, int $timeout_ms ): ?string {
		$name = $this->reverse_name( $ip );
		if ( '' === $name ) {
			// Not a parseable address; nothing to wait for and nothing to retry.
			return '';
		}
		$answers = $this->query( $name, self::TYPE_PTR, $timeout_ms );
		if ( null === $answers ) {
			return null;
		}
		return $answers[0] ?? '';
	}

	/**
	 * A/AAAA lookup for a hostname, bounded by the timeout.
	 *
	 * @param string $host       Hostname.
	 * @param int    $timeout_ms Budget.
	 * @param bool   $ipv6       Ask for AAAA rather than A.
	 * @return array<int,string>|null Addresses, or null when no answer was obtained.
	 */
	public function forward_lookup( string $host, int $timeout_ms, bool $ipv6 = false ): ?array {
		// Only the family of the connecting address can possibly match it. A
		// crawler host with both records would otherwise answer with its A record
		// and fail an IPv6 request that was perfectly legitimate.
		return $this->query( $host, $ipv6 ? self::TYPE_AAAA : self::TYPE_A, $timeout_ms );
	}

	/**
	 * The in-addr.arpa / ip6.arpa name for an address.
	 *
	 * @param string $ip Address.
	 * @return string Query name, or '' when the address is not parseable.
	 */
	private function reverse_name( string $ip ): string {
		if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			return implode( '.', array_reverse( explode( '.', $ip ) ) ) . '.in-addr.arpa';
		}
		if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			$packed = @inet_pton( $ip );
			if ( false === $packed ) {
				return '';
			}
			$nibbles = str_split( bin2hex( $packed ) );
			return implode( '.', array_reverse( $nibbles ) ) . '.ip6.arpa';
		}
		return '';
	}

	/**
	 * Send one DNS question over UDP and read the answer, or give up.
	 *
	 * PHP's gethostbyaddr()/gethostbyname() hand the query to the system
	 * resolver and offer no way to cap how long it waits, which is the whole
	 * problem. Talking to the resolver directly is what makes the timeout ours
	 * to set.
	 *
	 * Returns null rather than an empty array when nothing came back, so the
	 * caller can tell "the resolver says no" from "the resolver said nothing".
	 * Only the first is a verdict about the crawler.
	 *
	 * @param string $name       Query name.
	 * @param int    $type       Record type.
	 * @param int    $timeout_ms Budget.
	 * @return array<int,string>|null Answer values, or null when unreachable,
	 *                                timed out, or unintelligible.
	 */
	private function query( string $name, int $type, int $timeout_ms ): ?array {
		// The budget is for the question, not per server, so falling back to a
		// second resolver cannot double what a request can cost. Splitting it is
		// what keeps a two-resolver host inside the same worst case as a
		// one-resolver host.
		$servers = array_slice( $this->resolvers(), 0, self::MAX_RESOLVERS );
		if ( empty( $servers ) ) {
			return null;
		}
		$each = max( 50, (int) floor( $timeout_ms / count( $servers ) ) );

		foreach ( $servers as $server ) {
			$answers = $this->ask( $server, $name, $type, $each );
			if ( null !== $answers ) {
				return $answers;
			}
		}
		return null;
	}

	/**
	 * Put one question to one resolver.
	 *
	 * @param string $server     Resolver IP.
	 * @param string $name       Query name.
	 * @param int    $type       Record type.
	 * @param int    $timeout_ms Budget for this server.
	 * @return array<int,string>|null Answer values, or null when this server did
	 *                                not produce a usable answer.
	 */
	private function ask( string $server, string $name, int $type, int $timeout_ms ): ?array {
		$seconds = (int) floor( $timeout_ms / 1000 );
		$micros  = ( $timeout_ms % 1000 ) * 1000;

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- UDP socket, not a file.
		$socket = @stream_socket_client(
			'udp://' . $this->socket_host( $server ) . ':53',
			$errno,
			$errstr,
			max( 1, $seconds ),
			STREAM_CLIENT_CONNECT
		);
		if ( ! is_resource( $socket ) ) {
			return null;
		}
		stream_set_timeout( $socket, $seconds, $micros );
		stream_set_blocking( $socket, true );

		$id     = random_int( 0, 0xFFFF );
		$packet = pack( 'nnnnnn', $id, 0x0100, 1, 0, 0, 0 ) . $this->encode_name( $name ) . pack( 'nn', $type, 1 );

		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.WP.AlternativeFunctions.file_system_operations_fread, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- UDP DNS socket, not a file; WP_Filesystem cannot talk to it.
		@fwrite( $socket, $packet );

		// stream_set_timeout governs the read; a resolver that never answers
		// costs the budget above and not a second more.
		$response = @fread( $socket, 4096 );
		$meta     = stream_get_meta_data( $socket );
		@fclose( $socket );
		// phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.WP.AlternativeFunctions.file_system_operations_fread, WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		if ( ! empty( $meta['timed_out'] ) || ! is_string( $response ) || strlen( $response ) < 12 ) {
			return null;
		}
		return $this->decode_answers( $response, $id, $type );
	}

	/**
	 * A resolver address as stream_socket_client wants it written.
	 *
	 * @param string $server Resolver IP.
	 * @return string Host part of the socket address.
	 */
	private function socket_host( string $server ): string {
		return str_contains( $server, ':' ) ? '[' . $server . ']' : $server;
	}

	/**
	 * The resolvers to talk to, in preference order.
	 *
	 * All nameserver lines are read, not just the first: the point of this
	 * class is to survive a resolver that is not answering, and stopping at the
	 * first line means the second one configured for exactly that reason never
	 * gets used.
	 *
	 * @return string[] Resolver IP addresses; empty when none can be determined.
	 */
	public function resolvers(): array {
		static $cached = null;

		if ( null === $cached ) {
			$found = array();
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local resolver config, not a remote request.
			$conf = @file_get_contents( '/etc/resolv.conf' );
			if ( is_string( $conf ) && preg_match_all( '/^\s*nameserver\s+(\S+)/mi', $conf, $m ) ) {
				foreach ( $m[1] as $candidate ) {
					$candidate = trim( $candidate );
					// Strip any zone index on a link-local IPv6 nameserver;
					// stream_socket_client cannot use one.
					$candidate = (string) preg_replace( '/%.*$/', '', $candidate );
					if ( filter_var( $candidate, FILTER_VALIDATE_IP ) ) {
						$found[] = $candidate;
					}
				}
			}
			$cached = array_values( array_unique( $found ) );
		}

		/**
		 * Filters the resolvers used for crawler verification, in the order they
		 * are tried.
		 *
		 * An empty list means no resolver could be determined and verification is
		 * skipped, which fails closed: an unverified crawler is not granted
		 * bypass. That is the safe direction for access, but it does mean real
		 * crawlers see the paywall — so a host with no readable /etc/resolv.conf
		 * (Windows, some containers) wants to set this.
		 *
		 * @param string[] $servers Resolver IP addresses.
		 */
		$servers = apply_filters( 'ppaccess_bot_dns_resolvers', $cached );

		return is_array( $servers ) ? array_values( array_filter( $servers, 'is_string' ) ) : array();
	}

	/**
	 * Encode a hostname as DNS labels.
	 *
	 * @param string $name Hostname.
	 * @return string Wire format.
	 */
	private function encode_name( string $name ): string {
		$out = '';
		foreach ( explode( '.', trim( $name, '.' ) ) as $label ) {
			$out .= chr( min( 63, strlen( $label ) ) ) . substr( $label, 0, 63 );
		}
		return $out . "\0";
	}

	/**
	 * Pull the answer values out of a response.
	 *
	 * A packet that is not an answer to this question — unreadable, or carrying
	 * someone else's transaction id — yields null rather than an empty list. An
	 * empty list means the resolver answered and had nothing, which is a fact
	 * about the address; a stray packet is not.
	 *
	 * @param string $response Raw packet.
	 * @param int    $id       Expected transaction id.
	 * @param int    $type     Record type we asked for.
	 * @return array<int,string>|null
	 */
	private function decode_answers( string $response, int $id, int $type ): ?array {
		$header = unpack( 'nid/nflags/nqd/nan/nns/nar', substr( $response, 0, 12 ) );
		if ( ! is_array( $header ) || (int) $header['id'] !== $id ) {
			return null;
		}
		if ( (int) $header['an'] < 1 ) {
			return array();
		}

		$offset = 12;
		for ( $i = 0; $i < (int) $header['qd']; $i++ ) {
			$this->read_name( $response, $offset );
			$offset += 4;
		}

		$answers = array();
		for ( $i = 0; $i < (int) $header['an']; $i++ ) {
			$this->read_name( $response, $offset );
			if ( $offset + 10 > strlen( $response ) ) {
				break;
			}
			$rr = unpack( 'ntype/nclass/Nttl/nlen', substr( $response, $offset, 10 ) );
			if ( ! is_array( $rr ) ) {
				break;
			}
			$offset += 10;
			$len     = (int) $rr['len'];
			$data    = substr( $response, $offset, $len );

			if ( (int) $rr['type'] === $type ) {
				if ( self::TYPE_PTR === $type ) {
					$pos       = $offset;
					$answers[] = $this->read_name( $response, $pos );
				} elseif ( self::TYPE_A === $type && 4 === $len ) {
					$answers[] = inet_ntop( $data );
				} elseif ( self::TYPE_AAAA === $type && 16 === $len ) {
					$answers[] = inet_ntop( $data );
				}
			}
			$offset += $len;
		}
		return array_values( array_filter( $answers, 'is_string' ) );
	}

	/**
	 * Read a possibly-compressed name, advancing the offset past it.
	 *
	 * @param string $response Raw packet.
	 * @param int    $offset   Cursor, advanced in place.
	 * @return string Decoded name.
	 */
	private function read_name( string $response, int &$offset ): string {
		$labels   = array();
		$jumped   = false;
		$safety   = 0;
		$length   = strlen( $response );
		$original = $offset;

		while ( $offset < $length && $safety++ < 128 ) {
			$len = ord( $response[ $offset ] );
			if ( 0 === $len ) {
				$offset++;
				break;
			}
			if ( 0xC0 === ( $len & 0xC0 ) ) {
				if ( $offset + 1 >= $length ) {
					break;
				}
				$pointer = ( ( $len & 0x3F ) << 8 ) | ord( $response[ $offset + 1 ] );
				if ( ! $jumped ) {
					$original = $offset + 2;
					$jumped   = true;
				}
				$offset = $pointer;
				continue;
			}
			$labels[] = substr( $response, $offset + 1, $len );
			$offset  += $len + 1;
		}

		if ( $jumped ) {
			$offset = $original;
		}
		return implode( '.', $labels );
	}
}
