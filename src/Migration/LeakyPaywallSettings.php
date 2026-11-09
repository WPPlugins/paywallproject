<?php
/**
 * Leaky Paywall's paywall settings and restrictions, brought over on request.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Migration;

use PaywallProjectAccess\Support\Settings;
use PaywallProjectAccess\Support\SettingsDescriptors;

/**
 * Works out what PaywallProject's settings would be with Leaky Paywall's
 * paywall, restriction, and store settings, the same values the old
 * Leaky Paywall importer wrote. Nothing is written unless the admin asks:
 * diff() shows only the settings that would change, apply() saves a copy of
 * their current values first, and undo() puts back each one still as
 * apply() left it.
 *
 * Pages, Stripe keys and modes, and sender details keep a value the site
 * already has; Leaky Paywall's only fills an empty one. Restrictions, the
 * meter, and the rest are replaced.
 *
 * @package PaywallProjectAccess
 */
final class LeakyPaywallSettings {

	public const BACKUP_OPTION = 'ppaccess_lp_settings_backup';

	/**
	 * @param Settings            $settings PaywallProject's settings.
	 * @param array<string,mixed> $lp       Leaky Paywall's settings.
	 */
	public function __construct(
		private readonly Settings $settings,
		private readonly array $lp
	) {}

	/**
	 * Whether there are Leaky Paywall settings to bring over.
	 */
	public function available(): bool {
		return array() !== $this->lp;
	}

	/**
	 * The settings that would change, with their current and new values as
	 * text. Secret values are never shown.
	 *
	 * @return list<array{key:string,label:string,now:string,after:string}>
	 */
	public function diff(): array {
		$labels = self::labels();
		$diff   = array();
		foreach ( $this->changes() as $key => $value ) {
			$diff[] = array(
				'key'   => $key,
				'label' => $labels[ $key ] ?? $key,
				'now'   => self::show( $key, $this->settings->get( $key ) ),
				'after' => self::show( $key, $value ),
			);
		}
		return $diff;
	}

	/**
	 * Save Leaky Paywall's settings over the current ones, after keeping a
	 * copy of each value it replaces. The first copy is kept when this runs
	 * again, so undo always goes back to the settings from before.
	 *
	 * @param int $user_id Admin.
	 * @return array{changed:int,saved_at:int}
	 */
	public function apply( int $user_id ): array {
		$changes = $this->changes();
		$backup  = $this->backup() ?? array(
			'saved_at' => time(),
			'user_id'  => $user_id,
			'previous' => array(),
			'applied'  => array(),
		);
		foreach ( $changes as $key => $value ) {
			if ( ! array_key_exists( $key, $backup['previous'] ) ) {
				$backup['previous'][ $key ] = $this->settings->get( $key );
			}
			$backup['applied'][ $key ] = $value;
		}
		if ( array() !== $changes ) {
			update_option( self::BACKUP_OPTION, $backup, false );
			$this->settings->update( $changes );
		}
		return array(
			'changed'  => count( $changes ),
			'saved_at' => (int) $backup['saved_at'],
		);
	}

	/**
	 * The saved copy, or null when there is none.
	 *
	 * @return array{saved_at:int,user_id:int,previous:array<string,mixed>,applied:array<string,mixed>}|null
	 */
	public function backup(): ?array {
		$backup = get_option( self::BACKUP_OPTION, null );
		if ( ! is_array( $backup ) || ! is_array( $backup['previous'] ?? null ) || ! is_array( $backup['applied'] ?? null ) ) {
			return null;
		}
		return array(
			'saved_at' => (int) ( $backup['saved_at'] ?? 0 ),
			'user_id'  => (int) ( $backup['user_id'] ?? 0 ),
			'previous' => $backup['previous'],
			'applied'  => $backup['applied'],
		);
	}

	/**
	 * Put back the saved settings. A setting changed again since apply() is
	 * left as it is now and listed.
	 *
	 * @return array{restored:int,kept:list<string>}|null Null when there is nothing to undo.
	 */
	public function undo(): ?array {
		$backup = $this->backup();
		if ( null === $backup ) {
			return null;
		}
		$restore = array();
		$kept    = array();
		$labels  = self::labels();
		foreach ( $backup['previous'] as $key => $value ) {
			if ( array_key_exists( $key, $backup['applied'] ) && self::normal( $this->settings->get( $key ) ) !== self::normal( $backup['applied'][ $key ] ) ) {
				$kept[] = $labels[ $key ] ?? $key;
				continue;
			}
			$restore[ $key ] = $value;
		}
		if ( array() !== $restore ) {
			$this->settings->update( $restore );
		}
		delete_option( self::BACKUP_OPTION );
		return array(
			'restored' => count( $restore ),
			'kept'     => $kept,
		);
	}

	/**
	 * Settings whose value would change.
	 *
	 * @return array<string,mixed>
	 */
	public function changes(): array {
		$changes = array();
		foreach ( $this->values() as $key => $value ) {
			if ( self::normal( $this->settings->get( $key ) ) !== self::normal( $value ) ) {
				$changes[ $key ] = $value;
			}
		}
		return $changes;
	}

	/**
	 * Every setting Leaky Paywall's settings give a value for.
	 *
	 * @return array<string,mixed>
	 */
	public function values(): array {
		if ( array() === $this->lp ) {
			return array();
		}
		$lp     = $this->lp;
		$s      = $this->settings;
		$rules  = $this->restriction_rules();
		$types  = self::post_types( $rules, (array) ( $lp['post_types'] ?? array( 'post' ) ) );
		$text   = static fn( string $key, string $fallback ): string => sanitize_text_field( (string) ( $lp[ $key ] ?? $fallback ) );
		$keep   = static fn( mixed $current, mixed $imported ): mixed => $current ? $current : $imported;
		$on     = static fn( string $key, string $fallback = 'no' ): bool => self::truthy( $lp[ $key ] ?? $fallback );
		$lp_set = static fn( string $setting, string $key ): int => '' !== (string) $s->get( $setting, '' ) ? (int) $s->get( $setting ) : ( $on( $key ) ? 1 : 0 );
		$mode   = 'off' === (string) ( $lp['test_mode'] ?? 'off' ) ? 'live' : 'test';

		return array(
			'site_name'                  => $text( 'site_name', (string) $s->get( 'site_name', '' ) ),
			'currency'                   => self::currency( (string) ( $lp['leaky_paywall_currency'] ?? 'USD' ) ),
			'currency_position'          => sanitize_key( (string) ( $lp['leaky_paywall_currency_position'] ?? $s->get( 'currency_position', 'left' ) ) ),
			'thousand_separator'         => $text( 'leaky_paywall_thousand_separator', (string) $s->get( 'thousand_separator', ',' ) ),
			'decimal_separator'          => $text( 'leaky_paywall_decimal_separator', (string) $s->get( 'decimal_separator', '.' ) ),
			'number_decimals'            => max( 0, (int) ( $lp['leaky_paywall_decimal_number'] ?? $s->get( 'number_decimals', 2 ) ) ),
			'page_for_subscribe'         => $keep( (int) $s->get( 'page_for_subscribe', 0 ), (int) ( $lp['page_for_subscription'] ?? 0 ) ),
			'page_for_login'             => $keep( (int) $s->get( 'page_for_login', 0 ), (int) ( $lp['page_for_login'] ?? 0 ) ),
			'page_for_account'           => $keep( (int) $s->get( 'page_for_account', 0 ), (int) ( $lp['page_for_profile'] ?? 0 ) ),
			'page_for_terms'             => $keep( (int) $s->get( 'page_for_terms', 0 ), (int) ( $lp['page_for_terms'] ?? 0 ) ),
			'meter_count'                => $this->meter_count( $rules ),
			'meter_post_types'           => $types,
			'restricted_post_types'      => $types,
			'content_restrictions'       => $rules,
			'bypass_restriction_roles'   => self::roles( (array) ( $lp['bypass_paywall_restrictions'] ?? array( 'administrator' ) ) ),
			'js_post_container'          => $text( 'js_restrictions_post_container', (string) $s->get( 'js_post_container', 'article .entry-content' ) ),
			'js_page_container'          => $text( 'js_restrictions_page_container', (string) $s->get( 'js_page_container', 'article .entry-content' ) ),
			// Leaky Paywall's lead-in counts paragraphs and ours counts words, so ours is kept.
			'meter_period_value'         => max( 1, (int) ( $lp['cookie_expiration'] ?? $s->get( 'meter_period_value', 30 ) ) ),
			'meter_period_unit'          => self::period_unit( (string) ( $lp['cookie_expiration_interval'] ?? 'day' ) ),
			'stripe_mode'                => $keep( $s->get( 'stripe_mode', '' ), $mode ),
			'stripe_checkout_mode'       => $keep( $s->get( 'stripe_checkout_mode', '' ), $on( 'enable_stripe_elements' ) ? 'inline' : 'redirect' ),
			'stripe_test_publishable'    => $keep( $s->get( 'stripe_test_publishable', '' ), $text( 'test_publishable_key', '' ) ),
			'stripe_test_secret'         => $keep( $s->get( 'stripe_test_secret', '' ), $text( 'test_secret_key', '' ) ),
			'stripe_test_webhook_secret' => $keep( $s->get( 'stripe_test_webhook_secret', '' ), $text( 'test_signing_secret', '' ) ),
			'stripe_live_publishable'    => $keep( $s->get( 'stripe_live_publishable', '' ), $text( 'live_publishable_key', '' ) ),
			'stripe_live_secret'         => $keep( $s->get( 'stripe_live_secret', '' ), $text( 'live_secret_key', '' ) ),
			'stripe_live_webhook_secret' => $keep( $s->get( 'stripe_live_webhook_secret', '' ), $text( 'live_signing_secret', '' ) ),
			'stripe_tax_enabled'         => $lp_set( 'stripe_tax_enabled', 'stripe_automatic_tax' ),
			'stripe_customer_portal'     => $lp_set( 'stripe_customer_portal', 'stripe_customer_portal' ),
			'bot_bypass_enabled'         => $on( 'search_engine_bot_bypass', 'off' ) ? 1 : (int) $s->get( 'bot_bypass_enabled', 1 ),
			'from_name'                  => $keep( $s->get( 'from_name', '' ), $text( 'from_name', '' ) ),
			'from_email'                 => $keep( $s->get( 'from_email', '' ), sanitize_email( (string) ( $lp['from_email'] ?? '' ) ) ),
			'admin_notification_email'   => $keep( $s->get( 'admin_notification_email', '' ), sanitize_email( (string) ( $lp['admin_new_subscriber_email_recipients'] ?? '' ) ) ),
		);
	}

	/**
	 * Names of the settings, as their screens show them.
	 *
	 * @return array<string,string>
	 */
	public static function labels(): array {
		return array(
			'site_name'                  => __( 'Site name', 'paywallproject' ),
			'currency'                   => __( 'Currency', 'paywallproject' ),
			'currency_position'          => __( 'Currency position', 'paywallproject' ),
			'thousand_separator'         => __( 'Thousand separator', 'paywallproject' ),
			'decimal_separator'          => __( 'Decimal separator', 'paywallproject' ),
			'number_decimals'            => __( 'Number of decimals', 'paywallproject' ),
			'page_for_subscribe'         => __( 'Subscribe page', 'paywallproject' ),
			'page_for_login'             => __( 'Log in page', 'paywallproject' ),
			'page_for_account'           => __( 'Account page', 'paywallproject' ),
			'page_for_terms'             => __( 'Terms page', 'paywallproject' ),
			'meter_count'                => __( 'Free articles (meter)', 'paywallproject' ),
			'meter_post_types'           => __( 'Metered post types', 'paywallproject' ),
			'restricted_post_types'      => __( 'Restricted post types', 'paywallproject' ),
			'content_restrictions'       => __( 'Content restrictions', 'paywallproject' ),
			'bypass_restriction_roles'   => __( 'Roles that skip the paywall', 'paywallproject' ),
			'js_post_container'          => __( 'Post content container', 'paywallproject' ),
			'js_page_container'          => __( 'Page content container', 'paywallproject' ),
			'meter_period_value'         => __( 'Meter resets every', 'paywallproject' ),
			'meter_period_unit'          => __( 'Meter reset unit', 'paywallproject' ),
			'stripe_mode'                => __( 'Stripe mode', 'paywallproject' ),
			'stripe_checkout_mode'       => __( 'Stripe checkout', 'paywallproject' ),
			'stripe_test_publishable'    => __( 'Stripe test publishable key', 'paywallproject' ),
			'stripe_test_secret'         => __( 'Stripe test secret key', 'paywallproject' ),
			'stripe_test_webhook_secret' => __( 'Stripe test webhook signing secret', 'paywallproject' ),
			'stripe_live_publishable'    => __( 'Stripe live publishable key', 'paywallproject' ),
			'stripe_live_secret'         => __( 'Stripe live secret key', 'paywallproject' ),
			'stripe_live_webhook_secret' => __( 'Stripe live webhook signing secret', 'paywallproject' ),
			'stripe_tax_enabled'         => __( 'Stripe Tax', 'paywallproject' ),
			'stripe_customer_portal'     => __( 'Stripe customer portal', 'paywallproject' ),
			'bot_bypass_enabled'         => __( 'Let search engines past the paywall', 'paywallproject' ),
			'from_name'                  => __( 'Email from name', 'paywallproject' ),
			'from_email'                 => __( 'Email from address', 'paywallproject' ),
			'admin_notification_email'   => __( 'New subscriber notifications go to', 'paywallproject' ),
		);
	}

	/**
	 * Restriction rules from Leaky Paywall's Restrictions settings.
	 *
	 * @return list<array{post_type:string,taxonomy:string,term:int,allowed:int}>
	 */
	private function restriction_rules(): array {
		$rows = $this->lp['restrictions']['post_types'] ?? array();
		if ( is_array( $rows ) && isset( $rows['post_type'] ) ) {
			$rows = array( $rows );
		}
		$rules = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$post_type = sanitize_key( (string) ( $row['post_type'] ?? 'post' ) );
			if ( '' === $post_type ) {
				continue;
			}
			// "Unlimited" lets readers see all of it, so it is no restriction at all.
			// The old importer turned it into a rule with 0 free articles.
			if ( 'unlimited' === strtolower( (string) ( $row['allowed'] ?? '' ) ) ) {
				continue;
			}
			$taxonomy = sanitize_key( (string) ( $row['taxonomy'] ?? '' ) );
			$allowed  = is_numeric( $row['allowed_value'] ?? null ) ? (int) $row['allowed_value'] : (int) ( $this->lp['free_articles'] ?? 0 );
			$rules[]  = array(
				'post_type' => $post_type,
				'taxonomy'  => 'all' === $taxonomy ? '' : $taxonomy,
				'term'      => max( 0, (int) ( $row['term'] ?? $row['term_id'] ?? 0 ) ),
				'allowed'   => max( 0, $allowed ),
			);
		}
		return $rules;
	}

	/**
	 * Free articles: the combined limit when Leaky Paywall counts every post
	 * type together, else the first rule's, else its free_articles.
	 *
	 * @param list<array<string,mixed>> $rules Rules.
	 */
	private function meter_count( array $rules ): int {
		if ( self::truthy( $this->lp['enable_combined_restrictions'] ?? 'off' ) && is_numeric( $this->lp['combined_restrictions_total_allowed'] ?? null ) ) {
			return max( 0, (int) $this->lp['combined_restrictions_total_allowed'] );
		}
		if ( array() !== $rules ) {
			return max( 0, (int) $rules[0]['allowed'] );
		}
		return max( 0, (int) ( $this->lp['free_articles'] ?? $this->settings->get( 'meter_count', 1 ) ) );
	}

	/**
	 * Post types the rules name, else the fallback.
	 *
	 * @param list<array<string,mixed>> $rules    Rules.
	 * @param array<int,mixed>          $fallback Post types.
	 * @return list<string>
	 */
	private static function post_types( array $rules, array $fallback ): array {
		$types = array_map( static fn( array $rule ): string => (string) $rule['post_type'], $rules );
		if ( array() === $types ) {
			$types = array_map( static fn( mixed $type ): string => sanitize_key( (string) $type ), $fallback );
		}
		return array_values( array_unique( array_filter( $types ) ) );
	}

	/**
	 * Roles, always with administrator.
	 *
	 * @param array<int,mixed> $roles Roles.
	 * @return list<string>
	 */
	private static function roles( array $roles ): array {
		$out = array_values( array_filter( array_map( static fn( mixed $role ): string => sanitize_key( (string) $role ), $roles ) ) );
		if ( ! in_array( 'administrator', $out, true ) ) {
			$out[] = 'administrator';
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Leaky Paywall's cookie interval as the meter's reset unit.
	 *
	 * @param string $interval Such as day or months.
	 */
	private static function period_unit( string $interval ): string {
		return match ( rtrim( sanitize_key( $interval ), 's' ) ) {
			'week' => 'weeks',
			'month', 'year' => 'months',
			'hour' => 'hours',
			default => 'days',
		};
	}

	/**
	 * @param string $currency Currency.
	 */
	private static function currency( string $currency ): string {
		$currency = strtoupper( (string) preg_replace( '/[^A-Za-z0-9]/', '', $currency ) );
		return '' !== $currency ? $currency : 'USD';
	}

	/**
	 * @param mixed $value Leaky Paywall checkbox value.
	 */
	private static function truthy( mixed $value ): bool {
		return in_array( strtolower( (string) $value ), array( '1', 'on', 'yes', 'true' ), true );
	}

	/**
	 * A value in a form that compares equal however it was stored.
	 *
	 * @param mixed $value Value.
	 */
	private static function normal( mixed $value ): string {
		if ( is_bool( $value ) ) {
			$value = (int) $value;
		}
		return is_array( $value ) ? (string) wp_json_encode( $value ) : (string) $value;
	}

	/**
	 * A setting's value as text for the diff. Secrets show only whether one is set.
	 *
	 * @param string $key   Setting.
	 * @param mixed  $value Value.
	 */
	private static function show( string $key, mixed $value ): string {
		static $secret = null;
		if ( null === $secret ) {
			$secret = array();
			foreach ( SettingsDescriptors::domains() as $fields ) {
				foreach ( $fields as $name => $descriptor ) {
					if ( ! empty( $descriptor['secret'] ) ) {
						$secret[ $name ] = true;
					}
				}
			}
		}
		if ( isset( $secret[ $key ] ) ) {
			return '' === (string) $value ? __( '(not set)', 'paywallproject' ) : __( '(set, hidden)', 'paywallproject' );
		}
		if ( 'content_restrictions' === $key && is_array( $value ) ) {
			if ( array() === $value ) {
				return __( '(none)', 'paywallproject' );
			}
			return implode(
				'; ',
				array_map(
					static function ( mixed $rule ): string {
						$rule  = (array) $rule;
						$where = (string) ( $rule['post_type'] ?? '' );
						if ( '' !== (string) ( $rule['taxonomy'] ?? '' ) ) {
							$where .= ' (' . $rule['taxonomy'] . ( ! empty( $rule['term'] ) ? ' #' . (int) $rule['term'] : '' ) . ')';
						}
						/* translators: 1: post type and taxonomy, 2: free articles. */
						return sprintf( __( '%1$s: %2$d free', 'paywallproject' ), $where, (int) ( $rule['allowed'] ?? 0 ) );
					},
					$value
				)
			);
		}
		if ( is_array( $value ) ) {
			return array() === $value ? __( '(none)', 'paywallproject' ) : implode( ', ', array_map( 'strval', array_filter( $value, 'is_scalar' ) ) );
		}
		if ( str_starts_with( $key, 'page_for_' ) ) {
			$id = (int) $value;
			if ( $id <= 0 ) {
				return __( '(not set)', 'paywallproject' );
			}
			$title = function_exists( 'get_the_title' ) ? (string) get_the_title( $id ) : '';
			/* translators: 1: page title, 2: page ID. */
			return '' !== $title ? sprintf( __( '%1$s (#%2$d)', 'paywallproject' ), $title, $id ) : '#' . $id;
		}
		if ( in_array( $key, array( 'stripe_tax_enabled', 'stripe_customer_portal', 'bot_bypass_enabled' ), true ) ) {
			return (int) $value ? __( 'On', 'paywallproject' ) : __( 'Off', 'paywallproject' );
		}
		return '' === (string) $value ? __( '(not set)', 'paywallproject' ) : (string) $value;
	}
}
