<?php
/**
 * Capability registration.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Support;

/**
 * Capability registration.
 *
 * @package PaywallProjectAccess
 */
final class Capabilities {

	public const MANAGE = 'manage_ppaccess';

	/**
	 * Add capabilities.
	 */
	public function add(): void {
		$role = get_role( 'administrator' );
		if ( $role && ! $role->has_cap( self::MANAGE ) ) {
			$role->add_cap( self::MANAGE );
		}
	}

	/**
	 * Remove capabilities.
	 */
	public function remove(): void {
		$role = get_role( 'administrator' );
		if ( $role ) {
			$role->remove_cap( self::MANAGE );
		}
	}
}
