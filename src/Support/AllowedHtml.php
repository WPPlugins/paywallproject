<?php
/**
 * Allowed-HTML lists for escaping rendered markup with wp_kses().
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Support;

/**
 * Allow-lists for wp_kses() when echoing markup that wp_kses_post() would
 * damage: forms and their controls, inline SVG icons, data-* hooks for our
 * scripts, and ARIA attributes.
 */
final class AllowedHtml {

	/**
	 * Attributes allowed on every tag in the forms() list.
	 */
	private const GLOBAL_ATTRIBUTES = array(
		'id',
		'class',
		'style',
		'title',
		'role',
		'hidden',
		'lang',
		'dir',
		'tabindex',
		'data-*',
		'aria-atomic',
		'aria-busy',
		'aria-checked',
		'aria-controls',
		'aria-current',
		'aria-describedby',
		'aria-disabled',
		'aria-expanded',
		'aria-hidden',
		'aria-invalid',
		'aria-label',
		'aria-labelledby',
		'aria-live',
		'aria-modal',
		'aria-pressed',
		'aria-required',
		'aria-selected',
	);

	/**
	 * Tags (and their own attributes) added on top of the post allow-list.
	 */
	private const FORM_TAGS = array(
		'form'     => array( 'action', 'method', 'enctype', 'novalidate', 'target', 'autocomplete', 'name', 'accept-charset' ),
		'input'    => array( 'type', 'name', 'value', 'checked', 'disabled', 'readonly', 'required', 'placeholder', 'autocomplete', 'min', 'max', 'step', 'minlength', 'maxlength', 'pattern', 'size', 'form', 'multiple', 'accept', 'inputmode', 'autofocus', 'list' ),
		'select'   => array( 'name', 'disabled', 'required', 'multiple', 'size', 'form', 'autocomplete' ),
		'option'   => array( 'value', 'selected', 'disabled', 'label' ),
		'optgroup' => array( 'label', 'disabled' ),
		'textarea' => array( 'name', 'rows', 'cols', 'placeholder', 'disabled', 'readonly', 'required', 'maxlength', 'minlength', 'form', 'autocomplete', 'wrap' ),
		'button'   => array( 'type', 'name', 'value', 'disabled', 'form' ),
		'label'    => array( 'for', 'form' ),
		'fieldset' => array( 'disabled', 'form', 'name' ),
		'legend'   => array(),
		'output'   => array( 'for', 'form', 'name' ),
		'progress' => array( 'value', 'max' ),
		'svg'      => array( 'xmlns', 'viewbox', 'width', 'height', 'fill', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'focusable', 'preserveaspectratio' ),
		'g'        => array( 'fill', 'stroke', 'stroke-width', 'transform' ),
		'path'     => array( 'd', 'fill', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'fill-rule', 'clip-rule', 'transform' ),
		'circle'   => array( 'cx', 'cy', 'r', 'fill', 'stroke', 'stroke-width' ),
		'rect'     => array( 'x', 'y', 'width', 'height', 'rx', 'ry', 'fill', 'stroke', 'stroke-width' ),
		'line'     => array( 'x1', 'y1', 'x2', 'y2', 'stroke', 'stroke-width', 'stroke-linecap' ),
		'polyline' => array( 'points', 'fill', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin' ),
		'polygon'  => array( 'points', 'fill', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin' ),
	);

	/**
	 * Attributes allowed on img, covering what wp_get_attachment_image() and
	 * get_avatar() print.
	 */
	private const IMAGE_ATTRIBUTES = array( 'src', 'srcset', 'sizes', 'alt', 'width', 'height', 'loading', 'decoding', 'fetchpriority', 'class', 'id', 'style', 'title' );

	/**
	 * Post HTML plus forms, form controls, inline SVG, data-* and ARIA
	 * attributes. For markup we render ourselves (the paywall card, account
	 * cards) that has to keep working forms.
	 *
	 * @return array<string,array<string,bool>>
	 */
	public static function forms(): array {
		$allowed = wp_kses_allowed_html( 'post' );
		$global  = array_fill_keys( self::GLOBAL_ATTRIBUTES, true );

		foreach ( self::FORM_TAGS as $tag => $attributes ) {
			$existing        = isset( $allowed[ $tag ] ) && is_array( $allowed[ $tag ] ) ? $allowed[ $tag ] : array();
			$allowed[ $tag ] = array_merge( $existing, array_fill_keys( $attributes, true ) );
		}
		$allowed['img'] = array_merge(
			isset( $allowed['img'] ) && is_array( $allowed['img'] ) ? $allowed['img'] : array(),
			array_fill_keys( self::IMAGE_ATTRIBUTES, true )
		);

		foreach ( $allowed as $tag => $attributes ) {
			$allowed[ $tag ] = array_merge( is_array( $attributes ) ? $attributes : array(), $global );
		}

		return $allowed;
	}

	/**
	 * A single img tag, as wp_get_attachment_image() or get_avatar() return it.
	 *
	 * @return array<string,array<string,bool>>
	 */
	public static function image(): array {
		return array( 'img' => array_fill_keys( self::IMAGE_ATTRIBUTES, true ) );
	}
}
