<?php
/**
 * Plugin settings store with defaults.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Support;

/**
 * Plugin settings store with defaults.
 *
 * @package PaywallProjectAccess
 */
final class Settings {

	public const OPTION_KEY = 'ppaccess_settings';

	private const RETIRED_KEYS = array(
		'list_builder_enabled',
		'list_builder_trigger',
		'list_builder_delay',
		'list_builder_title',
		'list_builder_body',
		'restrict_pdfs',
		// Replaced by a coupon per reminder; AbandonedCheckouts moves it over.
		'abandoned_checkout_coupon_id',
		// The Leaky Paywall importer is a source in Tools → Import subscribers, always offered when found.
		'leaky_paywall_migrator_enabled',
	);

	/**
	 * Default settings cache.
	 *
	 * @var array|null
	 */
	private static ?array $defaults = null;

	/**
	 * Settings cache.
	 *
	 * @var array|null
	 */
	private ?array $cache = null;

	/**
	 * Get default settings.
	 *
	 * @return array
	 */
	public function defaults(): array {
		return self::defaults_cache();
	}

	/**
	 * Get cached default settings.
	 *
	 * @return array
	 */
	private static function defaults_cache(): array {
		if ( null === self::$defaults ) {
			self::$defaults = SettingsDescriptors::defaults();
		}
		return self::$defaults;
	}

	/**
	 * Get all settings.
	 *
	 * @return array
	 */
	public function all(): array {
		if ( null === $this->cache ) {
			$stored      = get_option( self::OPTION_KEY, array() );
			$this->cache = is_array( $stored ) ? array_replace( self::defaults_cache(), $stored ) : self::defaults_cache();
			foreach ( self::RETIRED_KEYS as $key ) {
				unset( $this->cache[ $key ] );
			}
		}
		return $this->cache;
	}

	/**
	 * Get a setting value.
	 *
	 * @param string     $key           Setting key.
	 * @param mixed|null $default_value Default value.
	 * @return mixed
	 */
	public function get( string $key, mixed $default_value = null ): mixed {
		$all = $this->all();
		if ( array_key_exists( $key, $all ) ) {
			return $all[ $key ];
		}
		return $default_value ?? ( self::defaults_cache()[ $key ] ?? null );
	}

	/**
	 * Set a setting value.
	 *
	 * @param string $key   Setting key.
	 * @param mixed  $value Setting value.
	 */
	public function set( string $key, mixed $value ): void {
		$all         = $this->all();
		$all[ $key ] = $value;
		$this->save( $all );
	}

	/**
	 * Update multiple settings.
	 *
	 * @param array $values Settings values.
	 */
	public function update( array $values ): void {
		$all = array_replace( $this->all(), $values );
		$this->save( $all );
	}

	/**
	 * Save settings.
	 *
	 * @param array $values Settings values.
	 */
	public function save( array $values ): void {
		foreach ( self::RETIRED_KEYS as $key ) {
			unset( $values[ $key ] );
		}
		$this->cache = $values;
		update_option( self::OPTION_KEY, $values, false );
	}

	/**
	 * Seed default settings.
	 */
	public function seed_defaults(): void {
		if ( false === get_option( self::OPTION_KEY, false ) ) {
			update_option( self::OPTION_KEY, self::defaults_cache(), false );
		}
	}
}
