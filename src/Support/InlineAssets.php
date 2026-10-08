<?php
/**
 * Inline scripts and styles through the WordPress asset APIs.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Support;

/**
 * Attaches inline JS and CSS to handles without a source file.
 *
 * Page renderers call these mid-render, so the handles print with the late
 * footer scripts and styles.
 *
 * Callers pass fixed code (a nowdoc literal). Anything that comes from PHP at
 * runtime goes in through $values and is JSON-encoded here, at output time,
 * so no unescaped value can reach the printed script.
 */
final class InlineAssets {

	private const HANDLE = 'ppaccess-inline';

	/**
	 * Add inline JavaScript.
	 *
	 * @param string              $js     Script body, without a script tag. Fixed code only.
	 * @param array<int,string>   $deps   Script handles this code needs.
	 * @param array<string,mixed> $values Placeholder token => PHP value. Each value is
	 *                                    JSON-encoded and replaces its token in $js, so
	 *                                    a token stands for a complete JS expression
	 *                                    (string, number, array or object literal).
	 * @return void
	 */
	public static function script( string $js, array $deps = array(), array $values = array() ): void {
		$handle = array() === $deps ? self::HANDLE : self::HANDLE . '-' . implode( '-', $deps );
		if ( ! wp_script_is( $handle, 'registered' ) ) {
			wp_register_script( $handle, false, $deps, PPACCESS_VERSION, true );
		}
		wp_enqueue_script( $handle );
		wp_add_inline_script( $handle, self::prepare_script( $js, $values ) );
	}

	/**
	 * Add inline CSS.
	 *
	 * @param string $css Style rules, without a style tag.
	 * @return void
	 */
	public static function style( string $css ): void {
		if ( ! wp_style_is( self::HANDLE, 'registered' ) ) {
			wp_register_style( self::HANDLE, false, array(), PPACCESS_VERSION );
		}
		wp_enqueue_style( self::HANDLE );
		wp_add_inline_style( self::HANDLE, self::prepare_style( $css ) );
	}

	/**
	 * Substitute JSON-encoded values into a script and make sure nothing in it
	 * can close the surrounding script tag.
	 *
	 * @param string              $js     Script body.
	 * @param array<string,mixed> $values Placeholder token => PHP value.
	 * @return string
	 */
	public static function prepare_script( string $js, array $values = array() ): string {
		$replacements = array();
		foreach ( $values as $token => $value ) {
			// wp_json_encode() escapes "/" so the result cannot contain "</script".
			$replacements[ (string) $token ] = (string) wp_json_encode( $value );
		}
		if ( array() !== $replacements ) {
			$js = strtr( $js, $replacements );
		}
		return str_ireplace( '</script', '<\/script', trim( $js ) );
	}

	/**
	 * Strip anything tag-like from a stylesheet so it cannot close the
	 * surrounding style tag.
	 *
	 * @param string $css Style rules.
	 * @return string
	 */
	public static function prepare_style( string $css ): string {
		return trim( wp_strip_all_tags( $css ) );
	}
}
