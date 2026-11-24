<?php
/**
 * "Includes Puzzles at no extra cost" for a plan that includes other levels.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Frontend;

use PaywallProjectAccess\Domain\Level;
use PaywallProjectAccess\Subscriptions\LevelRepository;

/**
 * A plan set to "Include free" for another level gives readers what that
 * level opens at no extra cost. Readers see it as a selling point on the
 * plans page, at checkout and on their plan in My Account. Levels with no
 * price (a free sign-up level, say) are left out: they add nothing worth
 * saying.
 *
 * @package PaywallProjectAccess
 */
final class IncludedLevels {

	/**
	 * The line for a plan, or '' when it includes nothing worth naming.
	 *
	 * @param Level|null           $plan   Plan.
	 * @param LevelRepository|null $levels Levels, to name the included ones.
	 * @return string Plain text.
	 */
	public static function line( ?Level $plan, ?LevelRepository $levels = null ): string {
		if ( null === $plan || array() === $plan->include_levels ) {
			return '';
		}
		$levels = $levels ?? new LevelRepository();
		$names  = array();
		foreach ( $plan->include_levels as $id ) {
			$level = $levels->find( (int) $id );
			if ( $level && 'deleted' !== $level->status && (float) $level->price > 0 && $level->id !== $plan->id ) {
				$names[] = (string) $level->name;
			}
		}
		if ( array() === $names ) {
			return '';
		}
		$last = array_pop( $names );
		$list = array() === $names
			? $last
			/* translators: 1: names separated by commas, 2: the last name. */
			: sprintf( __( '%1$s and %2$s', 'paywallproject' ), implode( ', ', $names ), $last );
		/* translators: %s: names of the levels the plan includes, e.g. "Puzzles and Print edition". */
		return sprintf( __( 'Includes %s at no extra cost', 'paywallproject' ), $list );
	}
}
