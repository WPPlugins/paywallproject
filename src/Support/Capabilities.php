<?php
/**
 * Capability registration.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Support;

/**
 * Capability registration, the granular capability model, and the support role.
 *
 * @package PaywallProjectAccess
 */
final class Capabilities {

	public const MANAGE = 'manage_ppaccess';

	public const VIEW                 = 'ppaccess_view';
	public const EDIT_SUBSCRIBERS     = 'ppaccess_edit_subscribers';
	public const MANAGE_SUBSCRIPTIONS = 'ppaccess_manage_subscriptions';
	public const MANAGE_GIFTS         = 'ppaccess_manage_gifts';
	public const SEND_EMAILS          = 'ppaccess_send_emails';
	public const MANAGE_BILLING       = 'ppaccess_manage_billing';
	public const ISSUE_REFUNDS        = 'ppaccess_issue_refunds';
	public const MANAGE_CATALOG       = 'ppaccess_manage_catalog';
	public const MANAGE_CONTENT       = 'ppaccess_manage_content';
	public const MANAGE_SETTINGS      = 'ppaccess_manage_settings';

	public const GRANULAR = array(
		self::VIEW,
		self::EDIT_SUBSCRIBERS,
		self::MANAGE_SUBSCRIPTIONS,
		self::MANAGE_GIFTS,
		self::SEND_EMAILS,
		self::MANAGE_BILLING,
		self::ISSUE_REFUNDS,
		self::MANAGE_CATALOG,
		self::MANAGE_CONTENT,
		self::MANAGE_SETTINGS,
	);

	public const SUPPORT_ROLE = 'ppaccess_support';

	public const SUPPORT_ROLE_CAPS = array(
		'read',
		self::VIEW,
		self::EDIT_SUBSCRIBERS,
		self::MANAGE_SUBSCRIPTIONS,
		self::MANAGE_GIFTS,
		self::SEND_EMAILS,
	);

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

	/**
	 * Create the support role with its default capabilities. An existing role
	 * is left as the operator shaped it.
	 */
	public function add_support_role(): void {
		if ( ! get_role( self::SUPPORT_ROLE ) ) {
			add_role( self::SUPPORT_ROLE, __( 'PaywallProject Support', 'paywallproject' ), array_fill_keys( self::SUPPORT_ROLE_CAPS, true ) );
		}
	}

	/**
	 * Remove the support role and every granular capability from every role.
	 */
	public static function remove_all(): void {
		remove_role( self::SUPPORT_ROLE );
		foreach ( wp_roles()->role_objects as $role ) {
			foreach ( array_merge( array( self::MANAGE ), self::GRANULAR ) as $cap ) {
				if ( $role->has_cap( $cap ) ) {
					$role->remove_cap( $cap );
				}
			}
		}
	}

	/**
	 * Hook the filter that lets `manage_ppaccess` imply every granular capability.
	 */
	public function register_filter(): void {
		add_filter( 'user_has_cap', array( $this, 'grant_granular_to_managers' ), 10, 1 );
	}

	/**
	 * `user_has_cap` filter: a `manage_ppaccess` holder passes every granular check.
	 *
	 * @param mixed $allcaps Capabilities the user holds (core passes an array).
	 * @return mixed
	 */
	public function grant_granular_to_managers( mixed $allcaps ): mixed {
		if ( ! is_array( $allcaps ) || empty( $allcaps[ self::MANAGE ] ) ) {
			return $allcaps;
		}
		foreach ( self::GRANULAR as $cap ) {
			$allcaps[ $cap ] = true;
		}
		return $allcaps;
	}

	/**
	 * Whether the current user holds any PaywallProject capability.
	 */
	public static function current_user_has_any(): bool {
		foreach ( array_merge( array( self::MANAGE ), self::GRANULAR ) as $cap ) {
			if ( current_user_can( $cap ) ) {
				return true;
			}
		}
		return false;
	}
}
