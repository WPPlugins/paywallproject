<?php
/**
 * Builds subscriber export rows from subscriber records and a template.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Export;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Reporting query over usermeta with prepared values.

use PaywallProjectAccess\Domain\Level;
use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Subscriptions\TransactionRepository;

/**
 * Loads subscriber records, then filters, formats and sorts them.
 *
 * A record is a flat array: user_id, email, login, display_name, first_name,
 * last_name, phone, level_id, status, expires, start, last_payment (Unix
 * time of the latest subscription payment, 0 for none), shipping (array),
 * billing (array).
 */
final class ExportTemplateBuilder {

	/** Statuses that count as the start of a paid run. */
	private const PAID_STATUSES = array( Subscriber::STATUS_ACTIVE, Subscriber::STATUS_TRIALING, Subscriber::STATUS_PENDING_CANCEL );

	/**
	 * Record loader; tests swap this for a fixed list.
	 *
	 * @var callable|null
	 */
	private $loader;

	/**
	 * Constructor.
	 *
	 * @param LevelRepository $levels Level names.
	 * @param callable|null   $loader Returns records (see class doc).
	 */
	public function __construct( private readonly LevelRepository $levels, ?callable $loader = null ) {
		$this->loader = $loader;
	}

	/**
	 * Build the export for a template.
	 *
	 * @param array<string,mixed> $tpl Template.
	 * @return array{header: string[], rows: array<int,string[]>, counts: array<string,int>, total: int}
	 */
	public function build( array $tpl ): array {
		$names = array();
		foreach ( $this->levels->all( true ) as $level ) {
			if ( $level instanceof Level ) {
				$names[ $level->id ] = $level->name;
			}
		}
		$records = null !== $this->loader ? ( $this->loader )() : $this->load();
		return self::compose( ExportTemplates::normalize( $tpl ), $records, $names );
	}

	/**
	 * Read every account that has a subscription status.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function load(): array {
		global $wpdb;
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT DISTINCT user_id FROM %i WHERE meta_key = %s',
				$wpdb->usermeta,
				Subscriber::META_STATUS
			)
		);
		$ids = array_map( 'intval', is_array( $ids ) ? $ids : array() );
		if ( array() === $ids ) {
			return array();
		}
		$paid = ( new TransactionRepository() )->latest_subscription_payment_times();
		$out  = array();
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			update_meta_cache( 'user', $chunk );
			$users = get_users(
				array(
					'include' => $chunk,
					'fields'  => array( 'ID', 'user_email', 'user_login', 'display_name', 'user_registered' ),
					'number'  => -1,
				)
			);
			foreach ( $users as $user ) {
				$id    = (int) $user->ID;
				$out[] = array(
					'user_id'      => $id,
					'email'        => (string) $user->user_email,
					'login'        => (string) $user->user_login,
					'display_name' => (string) $user->display_name,
					'first_name'   => (string) get_user_meta( $id, 'first_name', true ),
					'last_name'    => (string) get_user_meta( $id, 'last_name', true ),
					'phone'        => (string) get_user_meta( $id, '_ppaccess_phone', true ),
					'level_id'     => (int) get_user_meta( $id, Subscriber::META_LEVEL_ID, true ),
					'status'       => (string) get_user_meta( $id, Subscriber::META_STATUS, true ),
					'expires'      => (int) get_user_meta( $id, Subscriber::META_EXPIRES, true ),
					'start'        => self::start_time( $id, (string) $user->user_registered ),
					'last_payment' => $paid[ $id ] ?? 0,
					'shipping'     => (array) get_user_meta( $id, '_ppaccess_shipping_address', true ),
					'billing'      => (array) get_user_meta( $id, '_ppaccess_address', true ),
				);
			}
		}
		return $out;
	}

	/**
	 * When the subscriber's run started: the first status change into a paid
	 * status, or the registration date.
	 *
	 * @param int    $user_id    User ID.
	 * @param string $registered user_registered (UTC).
	 * @return int
	 */
	private static function start_time( int $user_id, string $registered ): int {
		$history = get_user_meta( $user_id, Subscriber::META_STATUS_HISTORY, true );
		if ( is_array( $history ) ) {
			foreach ( $history as $entry ) {
				if ( is_array( $entry ) && in_array( (string) ( $entry['to'] ?? '' ), self::PAID_STATUSES, true ) && ! empty( $entry['ts'] ) ) {
					return (int) $entry['ts'];
				}
			}
		}
		$ts = strtotime( $registered . ' UTC' );
		return false === $ts ? 0 : $ts;
	}

	/**
	 * Pure build over records.
	 *
	 * @param array<string,mixed>            $tpl         Normalized template.
	 * @param array<int,array<string,mixed>> $records     Subscriber records.
	 * @param array<int,string>              $level_names Level names by id.
	 * @return array{header: string[], rows: array<int,string[]>, counts: array<string,int>, total: int}
	 */
	public static function compose( array $tpl, array $records, array $level_names ): array {
		$levels        = (array) $tpl['levels'];
		$statuses      = (array) $tpl['statuses'];
		$shipping_only = 'shipping' === (string) ( $tpl['address_source'] ?? '' );
		$need_address  = ! empty( $tpl['require_address'] );
		$kept          = array();
		foreach ( $records as $record ) {
			if ( array() !== $levels && ! in_array( (int) ( $record['level_id'] ?? 0 ), $levels, true ) ) {
				continue;
			}
			if ( ! in_array( (string) ( $record['status'] ?? '' ), $statuses, true ) ) {
				continue;
			}
			if ( $need_address && ! self::has_mailing_address( $record, $shipping_only ) ) {
				continue;
			}
			$kept[] = $record;
		}
		$sort = (string) ( $tpl['sort'] ?? 'zip' );
		usort(
			$kept,
			static function ( array $a, array $b ) use ( $sort, $shipping_only ): int {
				if ( 'account' === $sort ) {
					return (int) $a['user_id'] <=> (int) $b['user_id'];
				}
				if ( 'last_payment' === $sort ) {
					// Newest first; readers who never paid go last, by name.
					$by_payment = (int) ( $b['last_payment'] ?? 0 ) <=> (int) ( $a['last_payment'] ?? 0 );
					if ( 0 !== $by_payment ) {
						return $by_payment;
					}
				}
				if ( 'zip' === $sort ) {
					// Sort by the ZIP that is printed, from the same address.
					$za = self::zip5( self::address( $a, $shipping_only )['postal_code'] );
					$zb = self::zip5( self::address( $b, $shipping_only )['postal_code'] );
					if ( $za !== $zb ) {
						// Blank ZIPs go last, together.
						if ( '' === $za || '' === $zb ) {
							return '' === $za ? 1 : -1;
						}
						return strcmp( $za, $zb );
					}
				}
				$by_name = strcasecmp( self::sort_name( $a ), self::sort_name( $b ) );
				return 0 !== $by_name ? $by_name : ( (int) $a['user_id'] <=> (int) $b['user_id'] );
			}
		);

		$header = array_map( static fn( array $c ): string => (string) $c['label'], (array) $tpl['columns'] );
		$rows   = array();
		$counts = array();
		foreach ( $kept as $record ) {
			$row = array();
			foreach ( (array) $tpl['columns'] as $col ) {
				$row[] = self::cell( (string) $col['key'], $record, $tpl, $level_names );
			}
			$rows[]                = $row;
			$level_name            = (string) ( $level_names[ (int) ( $record['level_id'] ?? 0 ) ] ?? __( '(no level)', 'paywallproject' ) );
			$counts[ $level_name ] = ( $counts[ $level_name ] ?? 0 ) + 1;
		}
		ksort( $counts, SORT_NATURAL | SORT_FLAG_CASE );
		return array(
			'header' => $header,
			'rows'   => $rows,
			'counts' => $counts,
			'total'  => count( $rows ),
		);
	}

	/**
	 * Mailing address: shipping when it has a street line, else billing.
	 * With $shipping_only, always shipping (blank when there is none).
	 *
	 * @param array<string,mixed> $record        Record.
	 * @param bool                $shipping_only Skip the billing fallback.
	 * @return array<string,string>
	 */
	public static function address( array $record, bool $shipping_only = false ): array {
		$ship = (array) ( $record['shipping'] ?? array() );
		$addr = ( $shipping_only || '' !== trim( (string) ( $ship['line1'] ?? '' ) ) ) ? $ship : (array) ( $record['billing'] ?? array() );
		$out  = array();
		foreach ( array( 'line1', 'line2', 'city', 'state', 'postal_code', 'country' ) as $k ) {
			$out[ $k ] = trim( (string) ( $addr[ $k ] ?? '' ) );
		}
		$out['name'] = trim( (string) ( $ship['name'] ?? '' ) );
		return $out;
	}

	/**
	 * Whether the record has an address a label can be printed for: a street
	 * line plus a ZIP or a city, from the same address the row prints.
	 *
	 * @param array<string,mixed> $record        Record.
	 * @param bool                $shipping_only Skip the billing fallback.
	 * @return bool
	 */
	public static function has_mailing_address( array $record, bool $shipping_only = false ): bool {
		$addr = self::address( $record, $shipping_only );
		return '' !== $addr['line1'] && ( '' !== $addr['postal_code'] || '' !== $addr['city'] );
	}

	/**
	 * Full name: first + last. With $fallback, when the account has no first
	 * or last name: the shipping name, then the billing name, then the
	 * display name. A display name that is only the login or an email address
	 * is not a name, so it is skipped.
	 *
	 * @param array<string,mixed> $record   Record.
	 * @param bool                $fallback Fall back when first + last is blank.
	 * @return string
	 */
	public static function full_name( array $record, bool $fallback = true ): string {
		$name = trim( trim( (string) ( $record['first_name'] ?? '' ) ) . ' ' . trim( (string) ( $record['last_name'] ?? '' ) ) );
		if ( '' !== $name || ! $fallback ) {
			return $name;
		}
		$display = trim( (string) ( $record['display_name'] ?? '' ) );
		if ( trim( (string) ( $record['login'] ?? '' ) ) === $display || str_contains( $display, '@' ) ) {
			$display = '';
		}
		$candidates = array(
			(string) ( ( (array) ( $record['shipping'] ?? array() ) )['name'] ?? '' ),
			(string) ( ( (array) ( $record['billing'] ?? array() ) )['name'] ?? '' ),
			$display,
		);
		foreach ( $candidates as $candidate ) {
			$candidate = trim( $candidate );
			if ( '' !== $candidate ) {
				return $candidate;
			}
		}
		return '';
	}

	/**
	 * First five digits of a US ZIP; other postcodes come back trimmed.
	 *
	 * @param string $zip Postcode.
	 * @return string
	 */
	public static function zip5( string $zip ): string {
		$zip = trim( $zip );
		return 1 === preg_match( '/^(\d{5})(?:[\s-]?\d{4})?$/', $zip, $m ) ? $m[1] : $zip;
	}


	/**
	 * Sort key for the name: last name first.
	 *
	 * @param array<string,mixed> $record Record.
	 * @return string
	 */
	private static function sort_name( array $record ): string {
		$last = trim( (string) ( $record['last_name'] ?? '' ) );
		return '' !== $last ? $last . ' ' . (string) ( $record['first_name'] ?? '' ) : self::full_name( $record );
	}

	/**
	 * One cell.
	 *
	 * @param string              $key         Column key.
	 * @param array<string,mixed> $record      Record.
	 * @param array<string,mixed> $tpl         Template.
	 * @param array<int,string>   $level_names Level names by id.
	 * @return string
	 */
	private static function cell( string $key, array $record, array $tpl, array $level_names ): string {
		$source = (string) ( $tpl['address_source'] ?? '' );
		$addr   = self::address( $record, 'shipping' === $source );
		switch ( $key ) {
			case 'name':
				return self::full_name( $record, ! empty( $tpl['name_fallback'] ) );
			case 'first_name':
			case 'last_name':
			case 'email':
			case 'phone':
			case 'status':
				return trim( (string) ( $record[ $key ] ?? '' ) );
			case 'address':
				return trim( $addr['line1'] . ' ' . $addr['line2'] );
			case 'address_line1':
				return $addr['line1'];
			case 'address_line2':
				return $addr['line2'];
			case 'city':
			case 'state':
			case 'country':
				return $addr[ $key ];
			case 'zip':
				return empty( $tpl['zip_plus4'] ) ? self::zip5( $addr['postal_code'] ) : $addr['postal_code'];
			case 'account':
				return (string) (int) ( $record['user_id'] ?? 0 );
			case 'level':
				return (string) ( $level_names[ (int) ( $record['level_id'] ?? 0 ) ] ?? '' );
			case 'start_date':
			case 'expires':
			case 'last_payment':
				$ts = (int) ( $record[ 'start_date' === $key ? 'start' : $key ] ?? 0 );
				return $ts > 0 ? (string) wp_date( (string) $tpl['date_format'], $ts ) : '';
		}
		return '';
	}
}
