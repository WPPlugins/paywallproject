<?php
/**
 * Sanitization helpers.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Support;

/**
 * Sanitization helpers.
 *
 * @package PaywallProjectAccess
 */
final class Sanitize {

	/**
	 * Inline tags allowed in short publisher messages shown inside a <p>.
	 */
	public const INLINE_HTML = array(
		'a'      => array(
			'href'   => true,
			'title'  => true,
			'target' => true,
			'rel'    => true,
		),
		'strong' => array(),
		'b'      => array(),
		'em'     => array(),
		'i'      => array(),
		'br'     => array(),
	);

	/**
	 * Sanitize integer array.
	 *
	 * @param mixed $value Value to sanitize.
	 * @return array
	 */
	public static function int_array( mixed $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}
		return array_values( array_unique( array_map( 'absint', $value ) ) );
	}

	/**
	 * Sanitize slug array.
	 *
	 * @param mixed $value Value to sanitize.
	 * @return array
	 */
	public static function slug_array( mixed $value ): array {
		if ( is_string( $value ) ) {
			$value = preg_split( '/[\s,]+/', $value );
		}
		if ( ! is_array( $value ) ) {
			return array();
		}
		$out = array();
		foreach ( $value as $v ) {
			$slug = sanitize_key( (string) $v );
			if ( '' !== $slug ) {
				$out[] = $slug;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Sanitize boolean value.
	 *
	 * @param mixed $value Value to sanitize.
	 * @return int
	 */
	public static function bool( mixed $value ): int {
		return ! empty( $value ) && '0' !== $value && 'false' !== $value ? 1 : 0;
	}

	/**
	 * Sanitize key or return default.
	 *
	 * @param mixed  $value         Value to sanitize.
	 * @param array  $allowed       Allowed values.
	 * @param string $default_value Default value.
	 * @return string
	 */
	public static function key_or_default( mixed $value, array $allowed, string $default_value ): string {
		$key = is_string( $value ) ? sanitize_key( $value ) : '';
		return in_array( $key, $allowed, true ) ? $key : $default_value;
	}

	/**
	 * Sanitize decimal value.
	 *
	 * @param mixed $value  Value to sanitize.
	 * @param int   $places Decimal places.
	 * @return string
	 */
	public static function decimal( mixed $value, int $places = 2 ): string {
		if ( ! is_numeric( $value ) ) {
			return number_format( 0, $places, '.', '' );
		}
		return number_format( (float) $value, $places, '.', '' );
	}
}
