<?php
/**
 * Custom registration fields renderer + saver.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Registration;

/**
 * Custom registration fields handler.
 *
 * Renders and saves custom registration form fields.
 *
 * @package PaywallProjectAccess\Registration
 */
final class RegistrationFields {

	/** Option key for storing registration fields configuration. */
	public const OPTION = 'ppaccess_registration_fields';

	/**
	 * Register WordPress hooks.
	 */
	public function register(): void {
		add_action( 'ppaccess_subscriber_created', array( $this, 'save_for_user' ), 10, 2 );
	}

	/**
	 * Get configured registration fields.
	 *
	 * @return array Field configuration.
	 */
	public function fields(): array {
		return (array) get_option( self::OPTION, array() );
	}

	/**
	 * Render the registration fields.
	 */
	public function render(): void {
		foreach ( $this->fields() as $field ) {
			$locations = (array) ( $field['locations'] ?? array() );
			if ( ! in_array( 'registration', $locations, true ) ) {
				continue;
			}
			$type = (string) ( $field['type'] ?? 'text' );
			$key  = (string) ( $field['meta_key'] ?? '' );
			if ( '' === $key ) {
				continue;
			}
			printf(
				'<div class="ppaccess-form-row"><label for="%1$s">%2$s</label><div>',
				esc_attr( 'ppaccess-' . $key ),
				esc_html( (string) ( $field['label'] ?? $key ) )
			);
			$required = ! empty( $field['required'] ) ? 'required' : '';
			switch ( $type ) {
				case 'textarea':
					printf( '<textarea id="ppaccess-%1$s" name="%1$s" rows="3" %2$s></textarea>', esc_attr( $key ), esc_attr( $required ) );
					break;
				case 'checkbox':
					printf( '<label><input type="checkbox" name="%1$s" value="1" %2$s> %3$s</label>', esc_attr( $key ), esc_attr( $required ), esc_html( (string) ( $field['label'] ?? '' ) ) );
					break;
				default:
					printf( '<input id="ppaccess-%1$s" name="%1$s" type="text" %2$s>', esc_attr( $key ), esc_attr( $required ) );
			}
			echo '</div></div>';
		}
	}

	/**
	 * Save field values for a user.
	 *
	 * @param int   $user_id User ID.
	 * @param array $context Context data.
	 */
	public function save_for_user( int $user_id, array $context = array() ): void {
		$source = $context['source'] ?? '';
		if ( isset( $context['body'] ) ) {
			$body = (array) $context['body'];
		} else {
			// Not a request entry point: this listens on ppaccess_subscriber_created,
			// which only fires from flows that have already verified the request
			// (REST routes' permission/nonce checks, admin handlers after
			// check_admin_referer()). The submitted form is read from there.
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by the flow that fired the hook.
			$body = map_deep( wp_unslash( $_POST ), 'sanitize_text_field' );
		}
		foreach ( $this->fields() as $field ) {
			$key = (string) ( $field['meta_key'] ?? '' );
			if ( '' === $key || ! array_key_exists( $key, $body ) ) {
				continue;
			}
			if ( ! is_scalar( $body[ $key ] ) ) {
				continue;
			}
			update_user_meta( $user_id, '_ppaccess_field_' . $key, sanitize_text_field( (string) $body[ $key ] ) );
		}
	}
}
