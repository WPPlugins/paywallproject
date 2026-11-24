<?php
/**
 * Send test email handler.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

use PaywallProjectAccess\Emails\EmailService;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Support\Capabilities;

/**
 * Send test email handler.
 */
final class SendTestEmailHandler extends FormHandler {

	/**
	 * Returns the action name for this handler.
	 *
	 * @return string
	 */
	public function action(): string {
		return 'ppaccess_send_test_email';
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
		check_admin_referer( 'ppaccess_send_test_email' );
		$post     = wp_unslash( $_POST );
		$key      = sanitize_key( (string) ( $post['template'] ?? '' ) );
		$to       = sanitize_email( (string) ( $post['to'] ?? '' ) );
		$level_id = absint( $post['level_id'] ?? 0 );
		// The Emails screen sends without reloading, so the editor keeps any
		// unsaved changes; it wants a JSON answer instead of a redirect.
		$json = ! empty( $post['json'] );
		if ( ! is_email( $to ) || ! array_key_exists( $key, EmailService::TEMPLATES ) ) {
			$this->respond( $json, false, __( 'A valid email and template are required.', 'paywallproject' ), $key, $level_id );
			return;
		}
		/** @var EmailService $emails */
		$emails = $this->container->get( EmailService::class );

		$level_name = __( 'Test Plan', 'paywallproject' );
		if ( $level_id > 0 ) {
			$level = $this->container->get( LevelRepository::class )->find( $level_id );
			if ( $level ) {
				$level_name = $level->name;
			}
		}

		// Send what is in the editor, not the last save: the preview shows the
		// editor, and a test that disagrees with it looks like a broken send.
		// Cleaned exactly as a save would clean it. Nothing is stored here.
		$draft = array();
		if ( isset( $post['subject'] ) ) {
			$draft['subject'] = sanitize_text_field( (string) $post['subject'] );
		}
		if ( isset( $post['body'] ) ) {
			$draft['body'] = $emails->sanitize_body( (string) $post['body'] );
		}

		$sent = $emails->send_test( $key, $to, $level_id, $level_name, $draft );
		$this->respond(
			$json,
			$sent,
			$sent ? __( 'Test email sent.', 'paywallproject' ) : __( 'Failed to send test email.', 'paywallproject' ),
			$key,
			$level_id
		);
	}

	/**
	 * Answers with JSON for the Emails screen's script, or redirects back with
	 * a notice for a plain form post.
	 *
	 * @param bool   $json     Whether to answer with JSON.
	 * @param bool   $ok       Whether the test was sent.
	 * @param string $message  Message for the admin.
	 * @param string $key      Template key.
	 * @param int    $level_id Level id, 0 for the default template.
	 * @return void
	 */
	private function respond( bool $json, bool $ok, string $message, string $key, int $level_id ): void {
		if ( $json ) {
			if ( $ok ) {
				wp_send_json_success( array( 'message' => $message ) );
			}
			wp_send_json_error( array( 'message' => $message ) );
			return;
		}
		$extra = array( 'template' => $key );
		if ( $level_id > 0 ) {
			$extra['level_id'] = $level_id;
		}
		$this->redirect_with_notice( 'ppaccess-emails', $message, $ok ? 'success' : 'error', '' !== $key && array_key_exists( $key, EmailService::TEMPLATES ) ? $extra : array() );
	}
}
