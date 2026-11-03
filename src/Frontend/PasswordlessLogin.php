<?php
/**
 * Passwordless login intercept on frontend.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Frontend;

use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Rest\RestController;

/**
 * Passwordless login intercept on frontend.
 *
 * @package PaywallProjectAccess
 */
final class PasswordlessLogin {

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'maybe_log_in' ), 1 );
		add_action( 'init', array( $this, 'maybe_login_after_payment' ), 1 );
	}

	/**
	 * Maybe log in user via passwordless token.
	 *
	 * @return void
	 */
	public function maybe_log_in(): void {
		// No nonce: an emailed magic link opened while logged out. It is
		// authorised by the single-use, expiring token checked below.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Authorised by the hashed one-time login token.
		if ( empty( $_GET['ppaccess_passwordless'] ) ) {
			return;
		}
		$user_id = isset( $_GET['user'] ) ? absint( wp_unslash( $_GET['user'] ) ) : 0;
		$token   = isset( $_GET['token'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['token'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( ! $user_id || '' === $token ) {
			return;
		}
		$stored_hash = (string) get_user_meta( $user_id, Subscriber::META_PASSWORDLESS_TOKEN, true );
		$expires     = (int) get_user_meta( $user_id, Subscriber::META_PASSWORDLESS_EXPIRES, true );

		if ( '' === $stored_hash || $expires < time() || ! wp_check_password( $token, $stored_hash ) ) {
			return;
		}

		delete_user_meta( $user_id, Subscriber::META_PASSWORDLESS_TOKEN );
		delete_user_meta( $user_id, Subscriber::META_PASSWORDLESS_EXPIRES );
		if ( ! self::allowed_for( $user_id ) ) {
			return;
		}
		RestController::log_in_user( $user_id );

		$default = apply_filters( 'ppaccess_passwordless_redirect', home_url( '/' ), $user_id );
		// Honor a same-origin redirect_to baked into the link (e.g. return the
		// user to the checkout they requested the link from). wp_validate_redirect
		// falls back to the default for any off-site or invalid target.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Same magic link, token already verified above.
		$requested = isset( $_GET['redirect_to'] ) ? esc_url_raw( wp_unslash( (string) $_GET['redirect_to'] ) ) : '';
		$target    = '' !== $requested ? wp_validate_redirect( $requested, $default ) : $default;

		wp_safe_redirect( $target );
		exit;
	}
	/**
	 * Whether an emailed link may sign this account in. Staff and site
	 * managers must use their password, so a stolen inbox alone never opens
	 * an account that can edit the site. Same staff rule as resume links.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return bool
	 */
	public static function allowed_for( int $user_id ): bool {
		return ! user_can( $user_id, 'edit_posts' ) && ! user_can( $user_id, 'manage_options' );
	}

	/**
	 * Log the user in automatically after a successful inline payment.
	 *
	 * JS appends ?ppaccess_login=<token> to the return URL after the server
	 * confirms payment. We consume the token here, set the auth cookie, and
	 * redirect to the clean URL so the user lands logged in.
	 */
	public function maybe_login_after_payment(): void {
		// No nonce: the visitor is not logged in yet. The single-use token
		// issued by the server after payment is the authorisation.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Authorised by the one-time post-payment login token.
		if ( empty( $_GET['ppaccess_login'] ) ) {
			return;
		}
		$token = sanitize_text_field( wp_unslash( (string) $_GET['ppaccess_login'] ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( '' === $token ) {
			return;
		}

		$user_id = RestController::consume_login_token( $token );
		if ( ! $user_id ) {
			return;
		}

		RestController::log_in_user( $user_id );

		$clean_url = remove_query_arg( 'ppaccess_login' );
		wp_safe_redirect( $clean_url );
		exit;
	}
}
