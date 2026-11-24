<?php
/**
 * Which words readers see: subscription words or donation words.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Brand;

use PaywallProjectAccess\Support\Settings;

/**
 * Which words readers see: subscription words or donation words.
 *
 * A newsroom that lives on donations asks readers to "give" and "support",
 * not to "subscribe". The "Reader wording" setting picks one; on "Automatic"
 * the brand decides, so a donation brand starts in donation words and
 * PaywallProject starts in subscription words.
 *
 * @package PaywallProjectAccess\Brand
 */
final class Wording {

	public const SETTING = 'reader_wording';

	/**
	 * The wording in force.
	 *
	 * @param Settings $settings Plugin settings.
	 * @return string Brand::WORDING_SUBSCRIPTION or Brand::WORDING_DONATION.
	 */
	public static function mode( Settings $settings ): string {
		$chosen = (string) $settings->get( self::SETTING, 'auto' );
		if ( Brand::WORDING_SUBSCRIPTION === $chosen || Brand::WORDING_DONATION === $chosen ) {
			return $chosen;
		}
		return (string) Brand::get( 'reader_wording' );
	}

	/**
	 * Whether readers see donation words.
	 *
	 * @param Settings $settings Plugin settings.
	 * @return bool
	 */
	public static function is_donation( Settings $settings ): bool {
		return Brand::WORDING_DONATION === self::mode( $settings );
	}
}
