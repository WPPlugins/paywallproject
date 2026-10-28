<?php
/**
 * Which Newsletter Glue subscriber an account is, per list.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Integrations\NewsletterGlue;

/**
 * Which Newsletter Glue subscriber an account is, per list.
 *
 * Stored as list ID => the email address last written to that list for the
 * account. Having an entry for a list means "this account has been on that
 * list before"; the address is how the subscriber is found again after the
 * account's email changes. Keyed by list so that being on one list says
 * nothing about another — switching the synced list must not make everyone
 * look like they were removed from the new one.
 */
final class SubscriberLinks {

	/**
	 * User meta holding the list ID => email map.
	 *
	 * @var string
	 */
	public const META = '_ppaccess_ngesp_emails';

	/**
	 * Every list the account is linked to.
	 *
	 * @param int $user_id User ID.
	 * @return array<string,string> List ID => email.
	 */
	public static function all( int $user_id ): array {
		$links = get_user_meta( $user_id, self::META, true );
		if ( ! is_array( $links ) ) {
			return array();
		}
		$out = array();
		foreach ( $links as $list_id => $email ) {
			if ( '' !== (string) $list_id && '' !== (string) $email ) {
				$out[ (string) $list_id ] = (string) $email;
			}
		}
		return $out;
	}

	/**
	 * The email the account is linked to on one list, or '' when none.
	 *
	 * @param int    $user_id User ID.
	 * @param string $list_id List ID.
	 * @return string
	 */
	public static function email( int $user_id, string $list_id ): string {
		return self::all( $user_id )[ $list_id ] ?? '';
	}

	/**
	 * Record the email the account is on a list as.
	 *
	 * @param int    $user_id User ID.
	 * @param string $list_id List ID.
	 * @param string $email   Email address.
	 * @return void
	 */
	public static function remember( int $user_id, string $list_id, string $email ): void {
		$links = self::all( $user_id );
		if ( ( $links[ $list_id ] ?? '' ) === $email ) {
			return;
		}
		$links[ $list_id ] = $email;
		update_user_meta( $user_id, self::META, $links );
	}
}
