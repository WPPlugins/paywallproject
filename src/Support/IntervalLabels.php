<?php
/**
 * Translated names for billing and trial units.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Support;

/**
 * Levels store their billing interval and trial unit as keys (day, week,
 * month, year). Readers see the translated word instead of the key.
 */
final class IntervalLabels {

	/**
	 * The translated unit, singular or plural for the count.
	 *
	 * @param string $unit  Unit key: day, week, month or year. Anything else is returned unchanged.
	 * @param int    $count How many of the unit, which picks the plural form.
	 * @return string
	 */
	public static function unit( string $unit, int $count = 1 ): string {
		return match ( strtolower( $unit ) ) {
			'day'   => _n( 'day', 'days', $count, 'paywallproject' ),
			'week'  => _n( 'week', 'weeks', $count, 'paywallproject' ),
			'month' => _n( 'month', 'months', $count, 'paywallproject' ),
			'year'  => _n( 'year', 'years', $count, 'paywallproject' ),
			default => $unit,
		};
	}
}
