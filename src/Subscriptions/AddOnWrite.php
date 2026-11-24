<?php
/**
 * What became of a write on the add-ons table.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Subscriptions;

/**
 * What became of a write on the add-ons table.
 *
 * @package PaywallProjectAccess
 */
enum AddOnWrite {
	/** The row holds what was written, or already did. */
	case Done;
	/** Another writer changed the row between the read and the write. Read again, decide again. */
	case Lost;
	/** The database or Stripe refused. Retry later. */
	case Failed;
}
