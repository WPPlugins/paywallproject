<?php
/**
 * One reader as an import source reads them.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Migration\Sources;

use DateTimeImmutable;
use DateTimeZone;
use Exception;
use PaywallProjectAccess\Migration\SubscriberImporter;

/**
 * Builds the record every source returns, so the wizard and the MCP tools
 * turn any source into import rows the same way.
 *
 * A record has these keys:
 *
 * - ref             Label for the report, such as "MemberPress user 12".
 * - email, first_name, last_name, phone.
 * - plan_key        Stable key of the old plan, such as "product:12".
 * - plan_label      The old plan as people know it. Unique per plan_key.
 * - status_key      Stable key of the old status, such as "active_renewing".
 * - status_label    The old status in words.
 * - status          The PaywallProject status suggested for it, or "skip".
 * - expires         ISO 8601 UTC end of access, or '' when it never ends.
 * - customer_id     Stripe customer, or ''.
 * - subscription_id Stripe subscription, or the WooCommerce subscription number, or ''.
 * - gateway         stripe, woocommerce, or manual.
 * - resubscribe     True when the old system keeps the billing, so the reader
 *                   must subscribe again here before their access ends.
 * - level_hint      Level ID this plan most likely maps to, or 0.
 * - note            Something the person should know about this reader, or ''.
 * - shipping        Address lines, as SubscriberImporter::SHIPPING_LINES.
 *
 * @package PaywallProjectAccess
 */
final class SourceRecord {

	public const SKIP = 'skip';

	/**
	 * A record with every key, from the fields given.
	 *
	 * @param array<string,mixed> $fields Fields.
	 * @return array<string,mixed>
	 */
	public static function make( array $fields ): array {
		$text = static fn( string $key ): string => trim( (string) ( $fields[ $key ] ?? '' ) );
		return array(
			'ref'             => $text( 'ref' ),
			'email'           => strtolower( $text( 'email' ) ),
			'first_name'      => $text( 'first_name' ),
			'last_name'       => $text( 'last_name' ),
			'plan_key'        => $text( 'plan_key' ),
			'plan_label'      => $text( 'plan_label' ),
			'status_key'      => $text( 'status_key' ),
			'status_label'    => $text( 'status_label' ),
			'status'          => '' !== $text( 'status' ) ? $text( 'status' ) : self::SKIP,
			'expires'         => $text( 'expires' ),
			'customer_id'     => $text( 'customer_id' ),
			'subscription_id' => $text( 'subscription_id' ),
			'gateway'         => '' !== $text( 'gateway' ) ? $text( 'gateway' ) : 'manual',
			'resubscribe'     => ! empty( $fields['resubscribe'] ),
			'level_hint'      => max( 0, (int) ( $fields['level_hint'] ?? 0 ) ),
			'note'            => $text( 'note' ),
			'phone'           => $text( 'phone' ),
			'shipping'        => SubscriberImporter::shipping( (array) ( $fields['shipping'] ?? array() ) ),
		);
	}

	/**
	 * First and last name from a full name, split at the first space.
	 *
	 * @param string $name Full name.
	 * @return array{0:string,1:string}
	 */
	public static function split_name( string $name ): array {
		$parts = preg_split( '/\s+/', trim( $name ), 2 );
		return array( (string) ( $parts[0] ?? '' ), (string) ( $parts[1] ?? '' ) );
	}

	/**
	 * A MySQL date and time stored in UTC, as ISO 8601 UTC. '' when empty or
	 * a zero date, which these plugins use for "never".
	 *
	 * @param string|null $value Such as 2026-12-31 23:59:59.
	 */
	public static function utc( ?string $value ): string {
		return self::convert( $value, new DateTimeZone( 'UTC' ) );
	}

	/**
	 * A MySQL date and time stored in the site's time zone, as ISO 8601 UTC.
	 *
	 * @param string|null $value Such as 2026-12-31 23:59:59.
	 */
	public static function local( ?string $value ): string {
		return self::convert( $value, wp_timezone() );
	}

	/**
	 * A Unix time as ISO 8601 UTC, or '' for none.
	 *
	 * @param int|null $time Unix time.
	 */
	public static function iso( ?int $time ): string {
		return null === $time || $time <= 0 ? '' : gmdate( 'Y-m-d\TH:i:s\Z', $time );
	}

	/**
	 * Unix time of an ISO date from a record, or 0 for none.
	 *
	 * @param string $iso ISO 8601.
	 */
	public static function time( string $iso ): int {
		$time = '' === $iso ? false : strtotime( $iso );
		return false === $time ? 0 : (int) $time;
	}

	/**
	 * Whether access from this record has ended.
	 *
	 * @param string $expires ISO end of access, '' for never.
	 * @param int    $now     Now.
	 */
	public static function ended( string $expires, int $now ): bool {
		return '' !== $expires && self::time( $expires ) <= $now;
	}

	/**
	 * Rank of a suggested status, higher is better, for choosing between a
	 * reader's records.
	 *
	 * @param string $status Status.
	 */
	public static function rank( string $status ): int {
		return array(
			'active'         => 6,
			'trialing'       => 5,
			'pending_cancel' => 4,
			'past_due'       => 3,
			'canceled'       => 2,
			'expired'        => 1,
		)[ $status ] ?? 0;
	}

	/**
	 * The better of two records for the same reader: the better status, then
	 * the later end date, where "never" is latest.
	 *
	 * @param array<string,mixed>|null $current Current pick.
	 * @param array<string,mixed>      $other   Candidate.
	 */
	public static function better( ?array $current, array $other ): bool {
		if ( null === $current ) {
			return true;
		}
		$a = self::rank( (string) $current['status'] );
		$b = self::rank( (string) $other['status'] );
		if ( $a !== $b ) {
			return $b > $a;
		}
		$end = static fn( array $r ): int => '' === (string) $r['expires'] ? PHP_INT_MAX : self::time( (string) $r['expires'] );
		return $end( $other ) > $end( $current );
	}

	/**
	 * Pick a reader's best record and note the others in it.
	 *
	 * @param list<array<string,mixed>> $records One reader's records.
	 * @return array<string,mixed>|null
	 */
	public static function best( array $records ): ?array {
		$best = null;
		foreach ( $records as $record ) {
			if ( self::better( $best, $record ) ) {
				$best = $record;
			}
		}
		if ( null === $best || count( $records ) < 2 ) {
			return $best;
		}
		$others = array();
		foreach ( $records as $record ) {
			if ( $record !== $best ) {
				$others[] = sprintf( '%s (%s)', (string) $record['plan_label'], (string) $record['status_label'] );
			}
		}
		$also = sprintf(
			/* translators: %s: the reader's other plans and their statuses. */
			__( 'Also had: %s. PaywallProject gives each reader one level, so only this plan is imported.', 'paywallproject' ),
			implode( '; ', array_unique( $others ) )
		);
		$best['note'] = trim( (string) $best['note'] . ' ' . $also );
		return $best;
	}

	/**
	 * A payment gateway's name from its slug, such as PayPal Express for
	 * paypalexpress. Unknown slugs come back as they are.
	 *
	 * @param string $slug Gateway slug.
	 */
	public static function gateway_name( string $slug ): string {
		$names = array(
			'paypal'          => 'PayPal',
			'paypalexpress'   => 'PayPal Express',
			'paypal_express'  => 'PayPal Express',
			'paypalstandard'  => 'PayPal Standard',
			'paypal_standard' => 'PayPal Standard',
			'paypal_pro'      => 'PayPal Pro',
			'payflowpro'      => 'PayPal Payflow Pro',
			'authorizenet'    => 'Authorize.net',
			'braintree'       => 'Braintree',
			'twocheckout'     => '2Checkout',
			'2checkout'       => '2Checkout',
			'check'           => __( 'pay by check', 'paywallproject' ),
		);
		return $names[ strtolower( trim( $slug ) ) ] ?? $slug;
	}

	/**
	 * The level whose name or slug matches an old plan's name, or 0.
	 *
	 * @param string                                      $name   Old plan name.
	 * @param list<array{id:int,name:string,slug:string}> $levels Levels here.
	 */
	public static function level_by_name( string $name, array $levels ): int {
		$name = strtolower( trim( $name ) );
		if ( '' === $name ) {
			return 0;
		}
		foreach ( $levels as $level ) {
			if ( strtolower( $level['name'] ) === $name || sanitize_title( $name ) === $level['slug'] ) {
				return (int) $level['id'];
			}
		}
		return 0;
	}

	/**
	 * @param string|null  $value MySQL date and time.
	 * @param DateTimeZone $zone  Zone it is stored in.
	 */
	private static function convert( ?string $value, DateTimeZone $zone ): string {
		$value = trim( (string) $value );
		if ( '' === $value || str_starts_with( $value, '0000-00-00' ) || 'none' === strtolower( $value ) ) {
			return '';
		}
		try {
			$date = new DateTimeImmutable( $value, $zone );
		} catch ( Exception $e ) {
			return '';
		}
		return $date->getTimestamp() > 0 ? gmdate( 'Y-m-d\TH:i:s\Z', $date->getTimestamp() ) : '';
	}
}
