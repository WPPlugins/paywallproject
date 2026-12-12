<?php
/**
 * Emails a saved subscriber export now, to its recipients.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

use PaywallProjectAccess\Export\ExportTemplateMailer;
use PaywallProjectAccess\Export\ExportTemplates;
use PaywallProjectAccess\Support\Capabilities;

/**
 * The "Email now" button in Tools → Export subscribers, so an admin can check
 * the weekly email without waiting for its day. It does not change when the
 * scheduled email goes out.
 */
final class SendExportTemplateEmailHandler extends FormHandler {

	/**
	 * Returns the admin-post action name.
	 *
	 * @return string
	 */
	public function action(): string {
		return 'ppaccess_send_export_template';
	}

	/**
	 * Handles the form submission.
	 *
	 * @return void
	 */
	public function handle(): void {
		$tpl = $this->send();
		if ( null === $tpl ) {
			$this->redirect_with_notice( 'ppaccess-tools', __( 'The email could not be sent. Check that this site can send email, then try again.', 'paywallproject' ), 'error' );
			return;
		}
		$this->redirect_with_notice(
			'ppaccess-tools',
			// The count, not the addresses: a notice travels in the redirect URL.
			sprintf(
				/* translators: 1: export template name, 2: number of email addresses. */
				_n( '%1$s was emailed to %2$d address.', '%1$s was emailed to %2$d addresses.', count( (array) $tpl['email_recipients'] ), 'paywallproject' ),
				(string) $tpl['name'],
				count( (array) $tpl['email_recipients'] )
			)
		);
	}

	/**
	 * Check the request and send. Split from handle() so tests can reach it
	 * without the redirect and exit.
	 *
	 * @return array<string,mixed>|null The template when wp_mail() accepted the email, null when it did not.
	 */
	public function send(): ?array {
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'paywallproject' ), 403 );
		}
		check_admin_referer( 'ppaccess_send_export_template' );
		$tpl = ExportTemplates::find( isset( $_POST['template'] ) ? sanitize_key( wp_unslash( (string) $_POST['template'] ) ) : '' );
		if ( null === $tpl ) {
			wp_die( esc_html__( 'That export template no longer exists. Reload the page and try again.', 'paywallproject' ), 404 );
		}
		if ( array() === $tpl['email_recipients'] ) {
			wp_die( esc_html__( 'This template has no email recipients. Edit it to add some.', 'paywallproject' ), 400 );
		}
		return $this->container->get( ExportTemplateMailer::class )->send( $tpl ) ? $tpl : null;
	}
}
