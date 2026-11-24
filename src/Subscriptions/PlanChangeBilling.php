<?php
declare( strict_types=1 );

namespace PaywallProjectAccess\Subscriptions;

use PaywallProjectAccess\Domain\Level;
use PaywallProjectAccess\Support\Settings;

/** @package PaywallProjectAccess */
final class PlanChangeBilling {

	public const PRORATE    = 'prorate';
	public const FULL_PRICE = 'full_price';

	/** A level's setting that defers to the site setting. */
	public const INHERIT = '';

	/**
	 * The site-wide mode.
	 *
	 * @param Settings $settings Site settings.
	 * @return string
	 */
	public static function mode( Settings $settings ): string {
		return self::FULL_PRICE === $settings->get( 'plan_change_billing' ) ? self::FULL_PRICE : self::PRORATE;
	}

	/**
	 * The mode for a reader leaving `$from`. The level the reader is on decides,
	 * because the question is whether their unused time there is credited. A
	 * level left on "use site setting" (every level that predates the option)
	 * follows the site, so nothing changes until a publisher opts a level in.
	 *
	 * @param Settings   $settings Site settings.
	 * @param Level|null $from     The reader's current level, when known.
	 * @return string
	 */
	public static function for_change( Settings $settings, ?Level $from ): string {
		$own = $from ? self::sanitize_level_mode( $from->plan_change_billing ) : self::INHERIT;
		return self::INHERIT === $own ? self::mode( $settings ) : $own;
	}

	/**
	 * A level's stored value: inherit, prorate or full_price.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	public static function sanitize_level_mode( mixed $value ): string {
		$value = is_string( $value ) ? $value : '';
		return in_array( $value, array( self::PRORATE, self::FULL_PRICE ), true ) ? $value : self::INHERIT;
	}

	/**
	 * @param string $mode Billing mode.
	 * @param int    $date Proration timestamp.
	 * @return array<string,int|string>
	 */
	public static function stripe_parameters( string $mode, int $date ): array {
		return self::FULL_PRICE === $mode
			? array(
				'proration_behavior'   => 'none',
				'billing_cycle_anchor' => 'now',
			)
			: array(
				'proration_behavior' => 'always_invoice',
				'proration_date'     => $date > 0 ? $date : time(),
			);
	}
}
