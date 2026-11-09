<?php
/**
 * Read WordPress hook arguments without trusting their types.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Support;

/**
 * Normalises the arguments other code passes to WordPress hooks.
 *
 * Core documents each hook's argument types, but themes and plugins can call
 * any hook themselves (`apply_filters( 'get_attached_file', $file, $post )`)
 * and core hands their values straight to every callback. A typed parameter
 * on a callback turns that sloppiness into a fatal TypeError, on whatever
 * screen fired the hook. So callbacks on core and third-party hooks take
 * `mixed` and read their arguments through these helpers.
 *
 * @package PaywallProjectAccess\Support
 */
final class HookArgs {

	/**
	 * An object ID from an int, a numeric string, or a WP_Post, WP_User,
	 * WP_Term or WP_Comment (or anything else with a public `ID`).
	 *
	 * @param mixed $value Hook argument.
	 * @return int The ID, or 0 when there isn't one.
	 */
	public static function id( mixed $value ): int {
		if ( is_int( $value ) ) {
			return max( 0, $value );
		}
		if ( is_string( $value ) ) {
			$value = trim( $value );
			return ctype_digit( $value ) ? (int) $value : 0;
		}
		if ( is_float( $value ) ) {
			return $value >= 1 && floor( $value ) === $value ? (int) $value : 0;
		}
		if ( is_object( $value ) ) {
			foreach ( array( 'ID', 'term_id', 'comment_ID' ) as $field ) {
				if ( isset( $value->$field ) && is_scalar( $value->$field ) ) {
					return self::id( (string) $value->$field );
				}
			}
		}
		return 0;
	}

	/**
	 * A string from a scalar or a Stringable; '' for anything else.
	 *
	 * @param mixed $value Hook argument.
	 * @return string
	 */
	public static function string( mixed $value ): string {
		if ( is_string( $value ) ) {
			return $value;
		}
		if ( is_scalar( $value ) || $value instanceof \Stringable ) {
			return (string) $value;
		}
		return '';
	}
}
