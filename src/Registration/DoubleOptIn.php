<?php
/**
 * Double opt-in for new registrations.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Registration;

use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Emails\EmailService;

/**
 * Double opt-in handler.
 *
 * Manages email confirmation for new registrations.
 *
 * @package PaywallProjectAccess\Registration
 */
final class DoubleOptIn {

	/**
	 * Constructor.
	 *
	 * @param EmailService $emails Email service instance.
	 */
	public function __construct( private readonly EmailService $emails ) {}

	/**
	 * Register WordPress hooks.
	 */
	public function register(): void {
		add_action( 'ppaccess_subscriber_created', array( $this, 'send_confirmation' ), 5, 2 );
		add_action( 'init', array( $this, 'maybe_confirm' ), 1 );
	}

	/**
	 * Send confirmation email to new subscriber.
	 *
	 * @param int   $user_id User ID.
	 * @param array $context Context data (unused).
	 */
	public function send_confirmation( int $user_id, array $context = array() ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Required by WP callback signature.
		$user = get_user_by( 'id', $user_id );
		if ( ! $user ) {
			return;
		}
		$token = wp_generate_password( 32, false );
		update_user_meta( $user_id, Subscriber::META_DOUBLE_OPT_IN, wp_hash_password( $token ) );
		update_user_meta( $user_id, Subscriber::META_STATUS, Subscriber::STATUS_PENDING );

		$link = add_query_arg(
			array(
				'ppaccess_confirm' => 1,
				'user'             => $user_id,
				'token'            => $token,
			),
			home_url( '/' )
		);
		$this->emails->send(
			'double_opt_in',
			$user->user_email,
			array(
				'user_email'   => $user->user_email,
				'confirm_link' => $link,
			),
			$user_id
		);
	}

	/**
	 * Handle confirmation link click.
	 */
	public function maybe_confirm(): void {
		// No nonce: an emailed confirmation link, usually opened logged out.
		// It is authorised by the hashed per-user token checked below.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Authorised by the hashed opt-in token.
		if ( empty( $_GET['ppaccess_confirm'] ) ) {
			return;
		}
		$user_id = isset( $_GET['user'] ) ? absint( wp_unslash( $_GET['user'] ) ) : 0;
		$token   = isset( $_GET['token'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['token'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$hash = (string) get_user_meta( $user_id, Subscriber::META_DOUBLE_OPT_IN, true );
		if ( '' === $hash || ! wp_check_password( $token, $hash ) ) {
			return;
		}
		delete_user_meta( $user_id, Subscriber::META_DOUBLE_OPT_IN );
		update_user_meta( $user_id, Subscriber::META_STATUS, Subscriber::STATUS_ACTIVE );
		wp_safe_redirect( home_url( '/' ) );
		exit;
	}
}
