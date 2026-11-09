<?php
/**
 * Translations for the plugin's PHP strings and front-end scripts.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Support;

/**
 * Loads the bundled translations and attaches them to front-end scripts.
 *
 * Front-end scripts call wp.i18n's __() with the plugin's text domain. Each
 * one gets its strings from a JSON file in languages/ named after the
 * script's path (made with `wp i18n make-json`). WordPress reads a script's
 * bundled JSON first; for PHP strings it prefers a language pack from
 * translate.wordpress.org (wp-content/languages/plugins) when one exists.
 */
final class ScriptTranslations {

	public const DOMAIN = 'paywallproject';

	/**
	 * Absolute path of the bundled languages folder.
	 *
	 * @return string
	 */
	public static function path(): string {
		return PPACCESS_PLUGIN_DIR . 'languages';
	}

	/**
	 * Attach the plugin's translations to a registered script handle.
	 *
	 * @param string $handle Script handle.
	 * @return void
	 */
	public static function attach( string $handle ): void {
		wp_set_script_translations( $handle, self::DOMAIN, self::path() );
	}

	/**
	 * Load the PHP translations, including the ones bundled with the plugin.
	 *
	 * Runs on init, once the site and user language are known.
	 *
	 * @return void
	 */
	public static function load_textdomain(): void {
		load_plugin_textdomain( self::DOMAIN, false, dirname( PPACCESS_PLUGIN_BASENAME ) . '/languages' );
	}
}
