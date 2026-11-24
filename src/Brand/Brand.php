<?php
/**
 * The brand this copy of the plugin ships under.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Brand;

/**
 * The brand this copy of the plugin ships under.
 *
 * The same code is sold under more than one name. PaywallProject is the
 * default and needs no file. A sister brand is a `brand.php` in the plugin
 * folder that returns an array of the keys in {@see Brand::defaults()}; the
 * build puts it there (`composer build:zip -- --brand=<id>`, from
 * `brands/<id>/brand.php`). To try a brand on a development site without
 * building, point `PPACCESS_BRAND_FILE` at its file in wp-config.php.
 *
 * A brand changes what people see: the name, the logo, the admin colours,
 * the update address, the words, and which setup the wizard offers first.
 * It never changes an identifier. Tables, options, hooks, shortcodes and the
 * text domain keep the `ppaccess` / `paywallproject` names under every
 * brand, which is also why two brands cannot run on one site.
 *
 * @package PaywallProjectAccess\Brand
 */
final class Brand {

	public const DEFAULT_ID = 'paywallproject';

	public const WORDING_SUBSCRIPTION = 'subscription';
	public const WORDING_DONATION     = 'donation';

	/**
	 * The merged configuration, loaded once per request.
	 *
	 * @var array<string,mixed>|null
	 */
	private static ?array $config = null;

	/**
	 * What every key is when no brand file overrides it: PaywallProject.
	 *
	 * @return array<string,mixed>
	 */
	public static function defaults(): array {
		return array(
			// Lower-case slug. Also the folder and zip name of a sister brand's build.
			'id'              => self::DEFAULT_ID,
			// The product name, as written in the admin and in the Plugins list.
			'name'            => 'PaywallProject',
			// Where "the product's site" links go.
			'website'         => 'https://paywallproject.com',
			// The brand's own self-hosted update feed. Empty means
			// PaywallProject's, which is written in the main plugin file so the
			// wordpress.org build can cut it out together with the updater.
			'update_info_url' => '',
			// Paths inside the plugin folder.
			'logo'            => 'assets/admin/images/paywall-logo.png',
			// An image path, or a Dashicons class such as 'dashicons-heart'.
			'menu_icon'       => 'assets/admin/images/paywall-icon.png',
			// Admin CSS custom properties to override, name => value
			// (for example '--ppaccess-primary' => '#111214').
			'admin_colors'    => array(),
			// The words readers see when the "Reader wording" setting is on
			// "Automatic": 'subscription' or 'donation'.
			'reader_wording'  => self::WORDING_SUBSCRIPTION,
			// The setup the onboarding wizard selects first: 'subscription' or 'donation'.
			'publisher_type'  => self::WORDING_SUBSCRIPTION,
			// Exact English source string => replacement, applied to this
			// plugin's translatable strings under this brand.
			'strings'         => array(),
			// Whole words to replace in every translatable string of this
			// plugin, applied after 'strings' (for example 'PaywallProject' => the brand's name).
			'terms'           => array(),
		);
	}

	/**
	 * The merged configuration.
	 *
	 * @return array<string,mixed>
	 */
	public static function config(): array {
		if ( null !== self::$config ) {
			return self::$config;
		}

		$defaults = self::defaults();
		$loaded   = self::load_file();

		// Unknown keys are dropped and a wrong type falls back to the default,
		// so a bad brand file degrades to PaywallProject rather than fataling.
		$config = $defaults;
		foreach ( $defaults as $key => $default ) {
			if ( ! array_key_exists( $key, $loaded ) ) {
				continue;
			}
			$value = $loaded[ $key ];
			if ( is_array( $default ) ) {
				if ( is_array( $value ) ) {
					$config[ $key ] = $value;
				}
				continue;
			}
			if ( is_string( $value ) ) {
				$config[ $key ] = $value;
			}
		}

		foreach ( array( 'reader_wording', 'publisher_type' ) as $key ) {
			if ( ! in_array( $config[ $key ], array( self::WORDING_SUBSCRIPTION, self::WORDING_DONATION ), true ) ) {
				$config[ $key ] = $defaults[ $key ];
			}
		}
		if ( '' === $config['id'] || '' === $config['name'] ) {
			$config['id']   = $defaults['id'];
			$config['name'] = $defaults['name'];
		}

		self::$config = $config;
		return self::$config;
	}

	/**
	 * One configuration value.
	 *
	 * @param string $key A key of {@see Brand::defaults()}.
	 * @return mixed The value, or null for an unknown key.
	 */
	public static function get( string $key ): mixed {
		return self::config()[ $key ] ?? null;
	}

	/**
	 * The brand's slug.
	 *
	 * @return string
	 */
	public static function id(): string {
		return (string) self::get( 'id' );
	}

	/**
	 * The product name.
	 *
	 * @return string
	 */
	public static function name(): string {
		return (string) self::get( 'name' );
	}

	/**
	 * Whether this copy is PaywallProject itself.
	 *
	 * @return bool
	 */
	public static function is_default(): bool {
		return self::DEFAULT_ID === self::id();
	}

	/**
	 * URL of a brand image.
	 *
	 * @param string $key 'logo' or 'menu_icon'.
	 * @return string The URL, or '' when the brand names no such file.
	 */
	public static function asset_url( string $key ): string {
		$path = ltrim( (string) self::get( $key ), '/' );
		if ( '' === $path || str_contains( $path, '..' ) || str_starts_with( $path, 'dashicons-' ) ) {
			return '';
		}
		return PPACCESS_PLUGIN_URL . $path;
	}

	/**
	 * What to hand add_menu_page() as the icon: an image URL or a Dashicons class.
	 *
	 * @return string
	 */
	public static function menu_icon(): string {
		$icon = (string) self::get( 'menu_icon' );
		if ( str_starts_with( $icon, 'dashicons-' ) ) {
			return sanitize_html_class( $icon );
		}
		$url = self::asset_url( 'menu_icon' );
		return '' !== $url ? $url . '?v=' . PPACCESS_VERSION : 'dashicons-admin-generic';
	}

	/**
	 * The brand's admin colours as a CSS rule, or '' when it sets none.
	 *
	 * @return string
	 */
	public static function admin_colors_css(): string {
		$declarations = '';
		foreach ( (array) self::get( 'admin_colors' ) as $property => $value ) {
			// Custom properties and plain colour values only: this is printed in a <style> tag.
			if ( ! is_string( $property ) || ! is_string( $value ) ) {
				continue;
			}
			if ( 1 !== preg_match( '/^--ppaccess-[a-z0-9-]+$/', $property ) || 1 !== preg_match( '/^#[0-9a-fA-F]{3,8}$/', $value ) ) {
				continue;
			}
			$declarations .= $property . ':' . $value . ';';
		}
		return '' !== $declarations ? ':root{' . $declarations . '}' : '';
	}

	/**
	 * Forget the loaded configuration. For tests.
	 *
	 * @param array<string,mixed>|null $config Configuration to use instead of the file, or null to read the file again.
	 * @return void
	 */
	public static function reset( ?array $config = null ): void {
		self::$config   = null;
		self::$override = $config;
	}

	/**
	 * Configuration injected by a test in place of the brand file.
	 *
	 * @var array<string,mixed>|null
	 */
	private static ?array $override = null;

	/**
	 * Read the brand file, if there is one.
	 *
	 * @return array<string,mixed>
	 */
	private static function load_file(): array {
		if ( null !== self::$override ) {
			return self::$override;
		}

		$file = '';
		if ( defined( 'PPACCESS_BRAND_FILE' ) && is_string( PPACCESS_BRAND_FILE ) ) {
			$file = PPACCESS_BRAND_FILE;
		} elseif ( defined( 'PPACCESS_PLUGIN_DIR' ) ) {
			$file = PPACCESS_PLUGIN_DIR . 'brand.php';
		}

		if ( '' === $file || ! is_readable( $file ) ) {
			return array();
		}

		$loaded = include $file;
		return is_array( $loaded ) ? $loaded : array();
	}
}
