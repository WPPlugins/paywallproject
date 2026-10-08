<?php
/**
 * Create subscriber handler.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Support\Capabilities;

/**
 * Create subscriber handler.
 */
final class CreateSubscriberHandler extends FormHandler {

	/**
	 * Returns the action name for this handler.
	 *
	 * @return string
	 */
	public function action(): string {
		return 'ppaccess_create_subscriber';
	}

	/**
	 * Handles the form submission.
	 *
	 * @return void
	 */
	public function handle(): void {
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'paywallproject' ), 403 );
		}
		check_admin_referer( 'ppaccess_create_subscriber' );

		$email          = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( (string) $_POST['email'] ) ) : '';
		$first_name     = isset( $_POST['first_name'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['first_name'] ) ) : '';
		$last_name      = isset( $_POST['last_name'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['last_name'] ) ) : '';
		$level_id       = isset( $_POST['level_id'] ) ? absint( wp_unslash( (string) $_POST['level_id'] ) ) : 0;
		$status         = isset( $_POST['status'] ) ? sanitize_key( wp_unslash( (string) $_POST['status'] ) ) : Subscriber::STATUS_ACTIVE;
		$expires        = isset( $_POST['expires'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['expires'] ) ) : '';
		$payment_method = isset( $_POST['payment_method'] ) ? sanitize_key( wp_unslash( (string) $_POST['payment_method'] ) ) : 'manual';

		if ( ! is_email( $email ) ) {
			$this->redirect_with_notice( 'ppaccess-subscribers', __( 'Please enter a valid email address.', 'paywallproject' ), 'error' );
		}

		/** @var LevelRepository $levels */
		$levels = $this->container->get( LevelRepository::class );
		$level  = $levels->find( $level_id );
		if ( null === $level ) {
			$this->redirect_with_notice( 'ppaccess-subscribers', __( 'Please select a valid subscription level.', 'paywallproject' ), 'error' );
		}

		// An email may already belong to a WordPress user who isn't a paywall
		// subscriber yet — an author, a commenter, a WooCommerce customer. Those
		// accounts don't appear in the Subscribers list (it requires the
		// _ppaccess_status meta), so "edit that subscriber instead" would be a
		// dead end. Attach the subscription to that existing account instead of
		// creating a duplicate. Only block when they're already a real
		// subscriber, where editing them is genuinely possible.
		$existing  = get_user_by( 'email', $email );
		$is_attach = false;
		if ( $existing ) {
			$already_subscriber = '' !== (string) get_user_meta( $existing->ID, Subscriber::META_STATUS, true );
			if ( $already_subscriber ) {
				$this->redirect_with_notice( 'ppaccess-subscribers', __( 'A subscriber with this email already exists. Please edit that subscriber instead.', 'paywallproject' ), 'error' );
			}
			$user_id   = $existing->ID;
			$is_attach = true;
		} else {
			// Generate a secure random password for the new user.
			$password = wp_generate_password( 16, true );

			// Create the WordPress user.
			$user_id = wp_create_user( $email, $password, $email );
			if ( is_wp_error( $user_id ) ) {
				$this->redirect_with_notice( 'ppaccess-subscribers', $user_id->get_error_message(), 'error' );
			}
		}

		// Update user profile. Only send the fields the admin actually filled in,
		// so attaching to an existing user with one name field blank doesn't
		// silently clear the name that account already has.
		$profile = array( 'ID' => $user_id );
		if ( '' !== $first_name ) {
			$profile['first_name'] = $first_name;
		}
		if ( '' !== $last_name ) {
			$profile['last_name'] = $last_name;
		}
		if ( count( $profile ) > 1 ) {
			wp_update_user( $profile );
		}

		// Store the subscription context before changing status. set_status()
		// fires synchronous listeners (including admin signup notifications), so
		// writing status first makes those listeners see level 0 or the user's old
		// level and bypasses level-based notification filters.
		update_user_meta( $user_id, Subscriber::META_LEVEL_ID, $level_id );
		update_user_meta( $user_id, Subscriber::META_PAYMENT_GATEWAY, $payment_method );

		if ( '' !== $expires ) {
			$new_expiry = (int) strtotime( $expires . ' 23:59:59' );
			update_user_meta( $user_id, Subscriber::META_EXPIRES, $new_expiry );
		}

		$subscriber = Subscriber::for_user( $user_id );
		if ( $subscriber ) {
			$subscriber->set_status( $status, 'admin' );
		}

		do_action(
			'ppaccess_subscriber_created',
			$user_id,
			array(
				'source'   => 'admin_manual',
				'level_id' => $level_id,
			)
		);

		// Send welcome email with password reset link (optional). Skipped when
		// attaching to an existing account — its "your account has been created,
		// set your password" copy is wrong for a user who already has a login.
		$send_email = isset( $_POST['send_welcome_email'] );
		if ( $send_email && ! $is_attach ) {
			$this->send_welcome_email( $user_id, $email, $first_name );
		}

		$this->redirect_with_notice(
			'ppaccess-subscribers',
			$is_attach
				? __( 'Existing WordPress user found — the subscription was added to their account.', 'paywallproject' )
				: __( 'Subscriber created successfully.', 'paywallproject' ),
			'success'
		);
	}

	/**
	 * Sends welcome email to a new subscriber.
	 *
	 * @param int    $user_id    The user ID.
	 * @param string $email      The email address.
	 * @param string $first_name The first name.
	 * @return void
	 */
	private function send_welcome_email( int $user_id, string $email, string $first_name ): void {
		$user = get_user_by( 'id', $user_id );
		if ( ! $user ) {
			return;
		}

		// Generate password reset key.
		$key = get_password_reset_key( $user );
		if ( is_wp_error( $key ) ) {
			return;
		}

		$reset_url = network_site_url( "wp-login.php?action=rp&key=$key&login=" . rawurlencode( $user->user_login ), 'login' );

		$subject  = __( 'Your subscription account has been created', 'paywallproject' );
		$greeting = $first_name ? ', ' . $first_name : '';
		$message  = sprintf(
			"Hello%s\n\nYour subscription account has been created. You can set your password by clicking the link below:\n\n%s\n\nOnce you've set your password, you can log in at:\n\n%s\n\nThank you!",
			$greeting,
			$reset_url,
			wp_login_url()
		);

		wp_mail( $email, $subject, $message );
	}
}
