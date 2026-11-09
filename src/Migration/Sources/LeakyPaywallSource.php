<?php
/**
 * Leaky Paywall, read from its user meta and settings on this site.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Migration\Sources;

use Closure;

/**
 * Reads Leaky Paywall's subscribers straight from user meta, so it works with
 * the plugin deactivated too. Nothing Leaky Paywall stored is changed.
 *
 * - Settings (option issuem-leaky-paywall): levels, numbered from 0, and
 *   test_mode.
 * - User meta _issuem_leaky_paywall_{mode}_{field}{site}: level_id,
 *   payment_status, expires (site time, or a zero date for never),
 *   subscriber_id (cus_… for Stripe), payment_gateway, and plan (sub_… for
 *   a Stripe subscription). {mode} is live or test, {site} is _{blog ID} on
 *   a multisite subsite. Very old installs used _issuem_leaky_paywall_{field}.
 * - Address: the Basic Shipping add-on's flat _address, _city, … keys, else
 *   _lp_billing_address. Phone: _phone.
 * - Group accounts (lp_group_account posts) and payments (lp_transaction
 *   posts) are counted here and brought over by LeakyPaywallHistory.
 *
 * A reader with no Leaky Paywall level, or whose level isn't matched to a
 * level here, is left out: a missing level is never read as level 0.
 *
 * @package PaywallProjectAccess
 */
final class LeakyPaywallSource implements ImportSource {

	public const ID = 'leakypaywall';

	/** Where Leaky Paywall keeps its settings, newest first. */
	public const OPTION_KEYS = array( 'issuem-leaky-paywall', 'leaky_paywall_settings' );

	/** Statuses that give access in Leaky Paywall (leaky_paywall_access_statuses). */
	private const ACCESS = array( 'active', 'trial', 'pending_cancel', 'past_due' );

	private const FIELDS = array( 'level_id', 'payment_status', 'expires', 'subscriber_id', 'payment_gateway', 'plan' );

	private const OTHER_META = array( 'first_name', 'last_name', '_phone', '_address', '_address2', '_city', '_state', '_zip', '_country', '_lp_billing_address' );

	/**
	 * @param SourceDb                                    $db       Database.
	 * @param list<array{id:int,name:string,slug:string}> $levels   Levels here, for hints.
	 * @param string                                      $mode     PaywallProject's Stripe mode, test or live.
	 * @param array<string,mixed>                         $settings Leaky Paywall's settings.
	 * @param string                                      $site     Multisite key suffix, such as _2, or ''.
	 * @param Closure|null                                $clock    `fn(): int`, for tests.
	 */
	public function __construct(
		private readonly SourceDb $db,
		private readonly array $levels,
		private readonly string $mode,
		private readonly array $settings,
		private readonly string $site = '',
		private readonly ?Closure $clock = null
	) {}

	/**
	 * Leaky Paywall's settings, from its own function when it is active (so
	 * its defaults are merged in), else from the option.
	 *
	 * @return array<string,mixed>
	 */
	public static function stored_settings(): array {
		if ( function_exists( 'get_leaky_paywall_settings' ) ) {
			$value = get_leaky_paywall_settings();
			if ( is_array( $value ) && array() !== $value ) {
				return $value;
			}
		}
		foreach ( self::OPTION_KEYS as $key ) {
			$value = get_option( $key, array() );
			if ( is_array( $value ) && array() !== $value ) {
				return $value;
			}
		}
		return array();
	}

	/**
	 * The multisite suffix Leaky Paywall adds to its user meta keys on a subsite.
	 */
	public static function site_suffix(): string {
		if ( function_exists( 'is_multisite' ) && function_exists( 'is_main_site' ) && is_multisite() && ! is_main_site() ) {
			return '_' . (int) get_current_blog_id();
		}
		return '';
	}

	/**
	 * Leaky Paywall's Stripe mode.
	 *
	 * @param array<string,mixed> $settings Leaky Paywall's settings.
	 */
	public static function lp_mode( array $settings ): string {
		return 'off' === (string) ( $settings['test_mode'] ?? 'off' ) ? 'live' : 'test';
	}

	/**
	 * Source ID.
	 */
	public function id(): string {
		return self::ID;
	}

	/**
	 * Name people know the source by.
	 */
	public function label(): string {
		return 'Leaky Paywall';
	}

	/**
	 * What this source holds, or null when there is nothing to import.
	 *
	 * @return array{members:int|null,summary:string}|null
	 */
	public function detect(): ?array {
		$members = (int) $this->db->value(
			'SELECT COUNT(DISTINCT user_id) FROM %i WHERE meta_key IN (' . SourceDb::strings( count( $this->discovery_keys() ) ) . ')',
			array_merge( array( $this->db->core( 'usermeta' ) ), $this->discovery_keys() )
		);
		if ( 0 === $members ) {
			return null;
		}
		$status_keys = $this->keys( 'payment_status' );
		$access      = (int) $this->db->value(
			'SELECT COUNT(DISTINCT user_id) FROM %i WHERE meta_key IN (' . SourceDb::strings( count( $status_keys ) ) . ') AND meta_value IN (' . SourceDb::strings( count( self::ACCESS ) ) . ')',
			array_merge( array( $this->db->core( 'usermeta' ) ), $status_keys, self::ACCESS )
		);
		return array(
			'members' => $members,
			/* translators: 1: subscribers, 2: subscribers with access. */
			'summary' => sprintf( __( '%1$d subscribers, %2$d of them with access.', 'paywallproject' ), $members, $access ),
		);
	}

	/**
	 * How many group accounts and payments Leaky Paywall has, which come over
	 * after the readers.
	 *
	 * @return array{groups:int,payments:int}
	 */
	public function extras(): array {
		$posts = $this->db->core( 'posts' );
		$count = fn( string $type ): int => (int) $this->db->value( 'SELECT COUNT(*) FROM %i WHERE post_type = %s', array( $posts, $type ) );
		return array(
			'groups'   => $count( 'lp_group_account' ),
			'payments' => $count( 'lp_transaction' ),
		);
	}

	/**
	 * One page of records.
	 *
	 * @param string $cursor Where the last page ended; '' for the first.
	 * @param int    $limit  Most records to return.
	 * @return array{records:list<array<string,mixed>>,next_cursor:string|null,total:int|null}
	 */
	public function read( string $cursor, int $limit ): array {
		$usermeta = $this->db->core( 'usermeta' );
		$keys     = $this->discovery_keys();
		$in       = SourceDb::strings( count( $keys ) );
		$user_ids = array_map(
			'intval',
			$this->db->col(
				'SELECT DISTINCT user_id FROM %i WHERE meta_key IN (' . $in . ') AND user_id > %d ORDER BY user_id LIMIT %d',
				array_merge( array( $usermeta ), $keys, array( (int) $cursor, $limit ) )
			)
		);
		$total    = '' === $cursor ? (int) $this->db->value( 'SELECT COUNT(DISTINCT user_id) FROM %i WHERE meta_key IN (' . $in . ')', array_merge( array( $usermeta ), $keys ) ) : null;
		if ( array() === $user_ids ) {
			return array(
				'records'     => array(),
				'next_cursor' => null,
				'total'       => $total,
			);
		}

		$wanted = self::OTHER_META;
		foreach ( self::FIELDS as $field ) {
			$wanted = array_merge( $wanted, $this->keys( $field ) );
		}
		$users   = $this->db->users( $user_ids );
		$meta    = $this->db->user_meta( $user_ids, array_values( array_unique( $wanted ) ) );
		$records = array();
		foreach ( $user_ids as $user_id ) {
			if ( isset( $users[ $user_id ] ) ) {
				$records[] = $this->record( $user_id, $users[ $user_id ], $meta[ $user_id ] ?? array() );
			}
		}

		return array(
			'records'     => $records,
			'next_cursor' => count( $user_ids ) < $limit ? null : (string) end( $user_ids ),
			'total'       => $total,
		);
	}

	/**
	 * The keys a field may be stored under, in the order Leaky Paywall's own
	 * mode, live, then test, each for this site first; then the legacy keys.
	 *
	 * @param string $field Field, such as level_id.
	 * @return list<string>
	 */
	public function keys( string $field ): array {
		$keys = array();
		foreach ( array( self::lp_mode( $this->settings ), 'live', 'test' ) as $mode ) {
			$keys[] = '_issuem_leaky_paywall_' . $mode . '_' . $field . $this->site;
			$keys[] = '_issuem_leaky_paywall_' . $mode . '_' . $field;
		}
		$legacy = array(
			'level_id'       => 'subscriber_level_id',
			'payment_status' => 'subscriber_status',
			'expires'        => 'subscriber_expires',
		)[ $field ] ?? $field;
		$keys[] = '_issuem_leaky_paywall_' . $legacy;
		$keys[] = '_issuem_leaky_paywall_' . $field;
		return array_values( array_unique( $keys ) );
	}

	/**
	 * Keys whose presence makes an account a Leaky Paywall subscriber.
	 *
	 * @return list<string>
	 */
	private function discovery_keys(): array {
		return array_values(
			array_unique(
				array_merge(
					$this->keys( 'level_id' ),
					$this->keys( 'payment_status' ),
					$this->keys( 'subscriber_id' )
				)
			)
		);
	}

	/**
	 * A field's value and the mode of the key it came from (null for a
	 * legacy key), or '' when it is not set.
	 *
	 * @param array<string,string> $meta  The user's meta.
	 * @param string               $field Field.
	 * @return array{0:string,1:string|null}
	 */
	private function field( array $meta, string $field ): array {
		foreach ( $this->keys( $field ) as $key ) {
			$value = trim( (string) ( $meta[ $key ] ?? '' ) );
			if ( '' !== $value ) {
				$mode = preg_match( '/\A_issuem_leaky_paywall_(live|test)_/', $key, $m ) ? $m[1] : null;
				return array( $value, $mode );
			}
		}
		return array( '', null );
	}

	/**
	 * One subscriber as a record.
	 *
	 * @param int                                     $user_id User.
	 * @param array{email:string,display_name:string} $user    User.
	 * @param array<string,string>                    $meta    User meta.
	 * @return array<string,mixed>
	 */
	private function record( int $user_id, array $user, array $meta ): array {
		$level_id          = $this->field( $meta, 'level_id' )[0];
		$raw               = sanitize_key( $this->field( $meta, 'payment_status' )[0] );
		$expires           = self::expires( $this->field( $meta, 'expires' )[0] );
		list( $cus, $cm )  = $this->field( $meta, 'subscriber_id' );
		list( $plan, $pm ) = $this->field( $meta, 'plan' );
		$gateway_raw       = strtolower( str_replace( array( ' ', '-' ), '_', $this->field( $meta, 'payment_gateway' )[0] ) );

		$customer = str_starts_with( $cus, 'cus_' ) ? $cus : '';
		$sub_id   = str_starts_with( $plan, 'sub_' ) ? $plan : '';
		$stripe   = '' !== $customer || '' !== $sub_id || str_contains( $gateway_raw, 'stripe' );
		$status   = $this->status( $raw, $expires );

		$note        = '';
		$resubscribe = false;
		if ( $stripe ) {
			$from = '' !== $sub_id ? $pm : ( '' !== $customer ? $cm : null );
			if ( null !== $from && $from !== $this->mode ) {
				$note = 'test' === $from
					? __( 'Leaky Paywall stored this reader\'s Stripe IDs in test mode, but PaywallProject is in live mode, so they can\'t be found.', 'paywallproject' )
					: __( 'Leaky Paywall stored this reader\'s Stripe IDs in live mode, but PaywallProject is in test mode, so they can\'t be found.', 'paywallproject' );
			}
		} elseif ( ! in_array( $gateway_raw, array( '', 'manual', 'free', 'free_registration' ), true ) && in_array( $status[2], array( 'active', 'trialing', 'pending_cancel' ), true ) && '' !== $expires ) {
			// Leaky Paywall bills them through PayPal or another gateway, which keeps charging.
			$resubscribe = 'pending_cancel' !== $status[2];
			/* translators: %s: payment gateway, such as PayPal Standard. */
			$note = $resubscribe ? sprintf( __( 'Billed through %s by Leaky Paywall: cancel these renewals there so the reader isn\'t charged twice.', 'paywallproject' ), SourceRecord::gateway_name( $gateway_raw ) ) : '';
		}

		$levels = isset( $this->settings['levels'] ) && is_array( $this->settings['levels'] ) ? $this->settings['levels'] : array();
		$level  = '' !== $level_id && isset( $levels[ $level_id ] ) && is_array( $levels[ $level_id ] ) ? $levels[ $level_id ] : null;
		$name   = null === $level ? '' : trim( (string) ( $level['label'] ?? '' ) );
		if ( '' === $level_id ) {
			$plan_key   = 'none';
			$plan_label = __( 'No Leaky Paywall level', 'paywallproject' );
		} else {
			$plan_key   = 'level:' . $level_id;
			$deleted    = null === $level || in_array( strtolower( (string) ( $level['deleted'] ?? '' ) ), array( '1', 'on', 'yes', 'true' ), true );
			$plan_label = $deleted
				/* translators: 1: level name, 2: Leaky Paywall level ID. */
				? sprintf( __( '%1$s (level #%2$s, deleted)', 'paywallproject' ), '' !== $name ? $name : __( 'Deleted level', 'paywallproject' ), $level_id )
				/* translators: 1: level name, 2: Leaky Paywall level ID. */
				: sprintf( __( '%1$s (level #%2$s)', 'paywallproject' ), '' !== $name ? $name : __( 'Unnamed level', 'paywallproject' ), $level_id );
		}

		$first = (string) ( $meta['first_name'] ?? '' );
		$last  = (string) ( $meta['last_name'] ?? '' );
		if ( '' === $first && '' === $last ) {
			list( $first, $last ) = SourceRecord::split_name( $user['display_name'] );
		}

		return SourceRecord::make(
			array(
				'ref'             => 'Leaky Paywall user ' . $user_id,
				'email'           => $user['email'],
				'first_name'      => $first,
				'last_name'       => $last,
				'plan_key'        => $plan_key,
				'plan_label'      => $plan_label,
				'status_key'      => $status[0],
				'status_label'    => $status[1],
				'status'          => $status[2],
				'expires'         => $expires,
				'customer_id'     => $customer,
				'subscription_id' => $sub_id,
				'gateway'         => $stripe ? 'stripe' : 'manual',
				'resubscribe'     => $resubscribe,
				'level_hint'      => '' === $level_id ? 0 : SourceRecord::level_by_name( $name, $this->levels ),
				'note'            => $note,
				'phone'           => (string) ( $meta['_phone'] ?? '' ),
				'shipping'        => self::address( $meta, trim( $first . ' ' . $last ) ),
			)
		);
	}

	/**
	 * Key, label, and suggested status for a Leaky Paywall status.
	 *
	 * Leaky Paywall gives access while a reader is active, on trial, set to
	 * cancel, or past due. Once the end date has passed, its own check turns
	 * them expired on their next visit, so those come in expired.
	 *
	 * @param string $raw     Leaky Paywall's status.
	 * @param string $expires ISO end of access, '' for never.
	 * @return array{0:string,1:string,2:string}
	 */
	private function status( string $raw, string $expires ): array {
		$labels = array(
			'active'         => __( 'Active', 'paywallproject' ),
			'trial'          => __( 'Trial', 'paywallproject' ),
			'pending_cancel' => __( 'Pending cancel: access until the end date', 'paywallproject' ),
			'past_due'       => __( 'Past due', 'paywallproject' ),
			'canceled'       => __( 'Canceled', 'paywallproject' ),
			'cancelled'      => __( 'Canceled', 'paywallproject' ),
			'expired'        => __( 'Expired', 'paywallproject' ),
			'deactivated'    => __( 'Deactivated', 'paywallproject' ),
			'inactive'       => __( 'Inactive', 'paywallproject' ),
			'suspended'      => __( 'Suspended', 'paywallproject' ),
			'pending'        => __( 'Pending', 'paywallproject' ),
		);
		if ( '' === $raw ) {
			return array( 'none', __( 'No status (no access in Leaky Paywall)', 'paywallproject' ), SourceRecord::SKIP );
		}
		if ( in_array( $raw, self::ACCESS, true ) && SourceRecord::ended( $expires, $this->now() ) ) {
			/* translators: %s: Leaky Paywall status, such as Active. */
			return array( $raw . '_ended', sprintf( __( '%s, but the end date has passed', 'paywallproject' ), $labels[ $raw ] ), 'expired' );
		}
		$suggest = array(
			'active'         => 'active',
			'trial'          => 'trialing',
			'pending_cancel' => 'pending_cancel',
			'past_due'       => 'past_due',
			'canceled'       => 'canceled',
			'cancelled'      => 'canceled',
			'deactivated'    => 'canceled',
			'inactive'       => 'canceled',
			'expired'        => 'expired',
			'suspended'      => 'past_due',
			'pending'        => 'pending_confirmation',
		)[ $raw ] ?? SourceRecord::SKIP;
		return array( 'cancelled' === $raw ? 'canceled' : $raw, $labels[ $raw ] ?? $raw, $suggest );
	}

	/**
	 * Leaky Paywall's end date as ISO 8601 UTC, or '' for never. It writes a
	 * site-time date and time, a zero date for never, and very old installs a
	 * Unix time.
	 *
	 * @param string $value Stored value.
	 */
	public static function expires( string $value ): string {
		$value = trim( $value );
		if ( ctype_digit( $value ) ) {
			return SourceRecord::iso( (int) $value );
		}
		return SourceRecord::local( $value );
	}

	/**
	 * The reader's address: the Basic Shipping add-on's fields, else the
	 * billing address Leaky Paywall's checkout saved.
	 *
	 * @param array<string,string> $meta User meta.
	 * @param string               $name Reader's name.
	 * @return array<string,string>
	 */
	private static function address( array $meta, string $name ): array {
		if ( '' !== ( $meta['_address'] ?? '' ) || '' !== ( $meta['_city'] ?? '' ) || '' !== ( $meta['_zip'] ?? '' ) ) {
			return array(
				'name'        => $name,
				'line1'       => (string) ( $meta['_address'] ?? '' ),
				'line2'       => (string) ( $meta['_address2'] ?? '' ),
				'city'        => (string) ( $meta['_city'] ?? '' ),
				'state'       => (string) ( $meta['_state'] ?? '' ),
				'postal_code' => (string) ( $meta['_zip'] ?? '' ),
				'country'     => (string) ( $meta['_country'] ?? '' ),
			);
		}
		$billing = maybe_unserialize( (string) ( $meta['_lp_billing_address'] ?? '' ) );
		if ( ! is_array( $billing ) ) {
			return array();
		}
		$lines = array();
		foreach ( array( 'name', 'line1', 'line2', 'city', 'state', 'postal_code', 'country' ) as $line ) {
			$lines[ $line ] = is_scalar( $billing[ $line ] ?? null ) ? (string) $billing[ $line ] : '';
		}
		return $lines;
	}

	/**
	 * Now, or the test clock.
	 */
	private function now(): int {
		return null === $this->clock ? time() : (int) ( $this->clock )();
	}
}
