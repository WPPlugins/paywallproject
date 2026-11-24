<?php
/**
 * Grant, remove or regenerate a subscriber's RSS feed from their admin page.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

use PaywallProjectAccess\Rss\SubscriberFeed;
use PaywallProjectAccess\Support\Capabilities;

/**
 * Handles the RSS feed card on the subscriber detail page.
 */
final class RssFeedAccessHandler extends FormHandler {

	/**
	 * Returns the action name for this handler.
	 *
	 * @return string
	 */
	public function action(): string {
		return 'ppaccess_rss_feed_access';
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
		check_admin_referer( 'ppaccess_rss_feed_access' );
		$user_id = absint( wp_unslash( $_POST['user_id'] ?? 0 ) );
		$mode    = sanitize_key( (string) wp_unslash( $_POST['rss_feed_mode'] ?? '' ) );

		if ( ! get_user_by( 'id', $user_id ) ) {
			$this->redirect_with_notice( 'ppaccess-subscribers', __( 'Subscriber not found.', 'paywallproject' ), 'error' );
			return;
		}

		/** @var SubscriberFeed $feed */
		$feed = $this->container->get( SubscriberFeed::class );
		if ( 'grant' === $mode ) {
			$feed->grant( $user_id );
			$message = __( 'RSS feed access granted.', 'paywallproject' );
		} elseif ( 'revoke' === $mode ) {
			$feed->revoke( $user_id );
			$message = __( 'RSS feed access removed. Their old feed link no longer works.', 'paywallproject' );
		} elseif ( 'regenerate' === $mode ) {
			$feed->regenerate_for_user( $user_id );
			$message = __( 'New feed link created. The old link no longer works.', 'paywallproject' );
		} else {
			$this->redirect_with_notice( 'ppaccess-subscriber-detail', __( 'Unknown RSS feed action.', 'paywallproject' ), 'error', array( 'user' => $user_id ) );
			return;
		}
		$this->redirect_with_notice( 'ppaccess-subscriber-detail', $message, 'success', array( 'user' => $user_id ) );
	}
}
