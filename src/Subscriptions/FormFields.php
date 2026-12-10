<?php
/**
 * Subscribe form fields — built-in field catalog and per-level visibility config.
 *
 * Each level stores a `form_fields` map of { field_key => visibility } where
 * visibility ∈ { hidden, optional, required }. Email is always required and
 * not part of the editable matrix. Custom fields live separately in
 * RegistrationFields and reference this catalog only for location.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Subscriptions;

/**
 * Form fields manager.
 *
 * @package PaywallProjectAccess
 */
final class FormFields {

	public const HIDDEN   = 'hidden';
	public const OPTIONAL = 'optional';
	public const REQUIRED = 'required';

	public const VISIBILITIES = array( self::HIDDEN, self::OPTIONAL, self::REQUIRED );

	/**
	 * Form-field key: how a level that asks for both a billing and a shipping
	 * address lays them out.
	 */
	public const ADDRESS_ORDER = 'address_order';

	/** Both addresses asked for separately, billing first. How every level worked before, and the default. */
	public const ADDRESSES_SEPARATE = 'separate';

	/** Shipping first, then "Billing address is the same as my shipping address". */
	public const ADDRESSES_SHIPPING_FIRST = 'shipping_first';

	/** Billing first, then "Shipping address is the same as my billing address". */
	public const ADDRESSES_BILLING_FIRST = 'billing_first';

	/**
	 * The address layout a level's form fields ask for. Anything unknown is the
	 * default, so existing levels are unchanged.
	 *
	 * @param array<string,mixed> $form_fields Level form fields.
	 * @return string One of the ADDRESSES_* values.
	 */
	public static function address_order( array $form_fields ): string {
		$value = (string) ( $form_fields[ self::ADDRESS_ORDER ] ?? '' );
		return in_array( $value, array( self::ADDRESSES_SHIPPING_FIRST, self::ADDRESSES_BILLING_FIRST ), true ) ? $value : self::ADDRESSES_SEPARATE;
	}

	/**
	 * Built-in subscribe-form fields. Email is omitted because it's always required.
	 *
	 * @return array<string,array{label:string,default:string,inputs:array<string>}>
	 *   inputs: list of POST field names this entry contributes to the form,
	 *   used by render + validation to know which inputs to gate.
	 */
	public static function catalog(): array {
		return array(
			'first_name' => array(
				'label'   => __( 'First name', 'paywallproject' ),
				'default' => self::OPTIONAL,
				'inputs'  => array( 'first_name' ),
			),
			'last_name'  => array(
				'label'   => __( 'Last name', 'paywallproject' ),
				'default' => self::OPTIONAL,
				'inputs'  => array( 'last_name' ),
			),
			'phone'      => array(
				'label'   => __( 'Phone number', 'paywallproject' ),
				'default' => self::HIDDEN,
				'inputs'  => array( 'phone' ),
			),
			'company'    => array(
				'label'   => __( 'Company name', 'paywallproject' ),
				'default' => self::HIDDEN,
				'inputs'  => array( 'company' ),
			),
			'address'    => array(
				'label'   => __( 'Billing address', 'paywallproject' ),
				'default' => self::HIDDEN,
				'inputs'  => array( 'address_line1', 'address_line2', 'address_city', 'address_state', 'address_postal_code', 'address_country' ),
			),
			'coupon'     => array(
				'label'   => __( 'Coupon code', 'paywallproject' ),
				'default' => self::OPTIONAL,
				'inputs'  => array( 'coupon' ),
			),
			'shipping'   => array(
				'label'   => __( 'Shipping address', 'paywallproject' ),
				'default' => self::HIDDEN,
				'inputs'  => array( 'shipping_line1', 'shipping_line2', 'shipping_city', 'shipping_state', 'shipping_postal_code', 'shipping_country' ),
			),
		);
	}

	/**
	 * Get default form field values.
	 *
	 * @return array Default values.
	 */
	public static function defaults(): array {
		$out = array();
		foreach ( self::catalog() as $key => $meta ) {
			$out[ $key ] = $meta['default'];
		}
		return $out;
	}

	/**
	 * Coerce a raw stored / posted value into a clean { key => visibility } map.
	 * Unknown keys dropped, invalid values fall back to the catalog default.
	 *
	 * @param mixed $raw Raw input data.
	 * @return array Sanitized values.
	 */
	public static function sanitize( mixed $raw ): array {
		$out = self::defaults();
		if ( ! is_array( $raw ) ) {
			return $out;
		}
		foreach ( self::catalog() as $key => $meta ) {
			if ( ! array_key_exists( $key, $raw ) ) {
				continue;
			}
			$value       = is_string( $raw[ $key ] ) ? $raw[ $key ] : '';
			$out[ $key ] = in_array( $value, self::VISIBILITIES, true ) ? $value : $meta['default'];
		}
		// Preserve shipping address presets (not visibility values).
		foreach ( array( 'shipping_default_state', 'shipping_default_country' ) as $preset_key ) {
			if ( array_key_exists( $preset_key, $raw ) ) {
				$out[ $preset_key ] = sanitize_text_field( (string) $raw[ $preset_key ] );
			}
		}

		if ( array_key_exists( self::ADDRESS_ORDER, $raw ) && self::ADDRESSES_SEPARATE !== self::address_order( $raw ) ) {
			$out[ self::ADDRESS_ORDER ] = self::address_order( $raw );
		}

		// Stripe rejects a shipping address without a customer name, so a required
		// shipping address forces first and last name to also be required.
		if ( self::REQUIRED === ( $out['shipping'] ?? '' ) ) {
			$out['first_name'] = self::REQUIRED;
			$out['last_name']  = self::REQUIRED;
		}

		return $out;
	}

	/**
	 * Get visibility for a field.
	 *
	 * @param array  $form_fields Form fields.
	 * @param string $key Field key.
	 * @return string Visibility value.
	 */
	public static function visibility_for( array $form_fields, string $key ): string {
		$catalog = self::catalog();
		if ( ! isset( $catalog[ $key ] ) ) {
			return self::HIDDEN;
		}
		$value = $form_fields[ $key ] ?? $catalog[ $key ]['default'];
		return in_array( $value, self::VISIBILITIES, true ) ? $value : $catalog[ $key ]['default'];
	}

	/**
	 * Check if a field is visible.
	 *
	 * @param array  $form_fields Form fields.
	 * @param string $key Field key.
	 * @return bool True if visible.
	 */
	public static function is_visible( array $form_fields, string $key ): bool {
		return self::HIDDEN !== self::visibility_for( $form_fields, $key );
	}

	/**
	 * Check if a field is required.
	 *
	 * @param array  $form_fields Form fields.
	 * @param string $key Field key.
	 * @return bool True if required.
	 */
	public static function is_required( array $form_fields, string $key ): bool {
		return self::REQUIRED === self::visibility_for( $form_fields, $key );
	}
}
