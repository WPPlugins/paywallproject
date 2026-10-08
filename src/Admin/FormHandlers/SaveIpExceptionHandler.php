<?php
/**
 * Save IP exception handler.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

use PaywallProjectAccess\Restrictions\IpBlocker;
use PaywallProjectAccess\Restrictions\IpExceptionRepository;
use PaywallProjectAccess\Support\Capabilities;

/**
 * Save IP exception handler.
 */
final class SaveIpExceptionHandler extends FormHandler {

	/**
	 * Returns the action name for this handler.
	 *
	 * @return string
	 */
	public function action(): string {
		return 'ppaccess_save_ip_exception';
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
		check_admin_referer( 'ppaccess_save_ip_exception' );
		$post  = wp_unslash( $_POST );
		$group = sanitize_text_field( (string) ( $post['group_name'] ?? '' ) );
		$cidr  = sanitize_text_field( (string) ( $post['cidr'] ?? '' ) );
		if ( '' === $group || '' === $cidr ) {
			$this->redirect_with_notice( 'ppaccess-ip-protection', __( 'Group and CIDR are required.', 'paywallproject' ), 'error' );
		}
		if ( ! IpBlocker::is_supported_exception( $cidr ) ) {
			$this->redirect_with_notice( 'ppaccess-ip-protection', __( 'Enter an exact IPv4 address or IPv4 CIDR range.', 'paywallproject' ), 'error' );
		}
		$this->container->get( IpExceptionRepository::class )->save(
			array(
				'group_name' => $group,
				'cidr'       => $cidr,
				'notes'      => sanitize_text_field( (string) ( $post['notes'] ?? '' ) ),
				'status'     => 'active',
			)
		);
		$this->redirect_with_notice( 'ppaccess-ip-protection', __( 'IP exception added.', 'paywallproject' ), 'success' );
	}
}
