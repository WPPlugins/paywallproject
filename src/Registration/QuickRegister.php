<?php
/**
 * Quick-Register / single-field-email shortcode.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Registration;

/**
 * Quick registration handler.
 *
 * Creates users from email-only registration.
 *
 * @package PaywallProjectAccess\Registration
 */
final class QuickRegister {

	/**
	 * Create a new user from email.
	 *
	 * @param string $email User email address.
	 * @return int User ID or 0 on failure.
	 */
	public function create( string $email ): int {
		$email = sanitize_email( $email );
		if ( ! is_email( $email ) ) {
			return 0;
		}
		$existing = get_user_by( 'email', $email );
		if ( $existing ) {
			return $existing->ID;
		}
		$password = wp_generate_password( 16, true );
		$user_id  = wp_create_user( $email, $password, $email );
		if ( is_wp_error( $user_id ) ) {
			return 0;
		}

        // Don't send the welcome email here: the ppaccess_subscriber_created
        // action below is what WelcomeEmail::maybe_send_welcome() listens to,
        // and it resolves the subscriber's level before sending. Sending it
        // here too would duplicate it, since we don't know the level yet.

		do_action( 'ppaccess_subscriber_created', $user_id, array( 'source' => 'quick_register' ) );
		return $user_id;
	}
}
