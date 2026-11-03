<?php
/**
 * When a staff cancel takes effect.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Subscriptions;

/**
 * When a staff cancel takes effect.
 *
 * @package PaywallProjectAccess
 */
enum CancelWhen: string {
	case Immediate = 'immediate';
	case PeriodEnd = 'period_end';
}
