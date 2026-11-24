<?php
/**
 * Cancel and resume buttons for a subscriber's add-ons.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

use PaywallProjectAccess\Subscriptions\AddOns;
use PaywallProjectAccess\Support\ActorContext;
use PaywallProjectAccess\Support\Capabilities;
use PaywallProjectAccess\Support\OperationException;
use Throwable;

/**
 * Add-on buttons handler.
 */
final class AddOnActionHandler extends FormHandler {

	public const CANCEL = 'cancel';
	public const RESUME = 'resume';

	/**
	 * Returns the action name for this handler.
	 *
	 * @return string
	 */
	public function action(): string {
		return 'ppaccess_addon_action';
	}

	/**
	 * Nonce action for one subscriber's add-on buttons.
	 *
	 * @param int $user_id Subscriber user ID.
	 * @return string
	 */
	public static function nonce_action( int $user_id ): string {
		return 'ppaccess_addon_action_' . $user_id;
	}

	/**
	 * Handles the form submission.
	 *
	 * @return void
	 */
	public function handle(): void {
		if ( ! current_user_can( Capabilities::MANAGE_SUBSCRIPTIONS ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'paywallproject' ), 403 );
		}
		$user_id  = isset( $_POST['user_id'] ) ? absint( wp_unslash( (string) $_POST['user_id'] ) ) : 0;
		$addon_id = isset( $_POST['addon_id'] ) ? absint( wp_unslash( (string) $_POST['addon_id'] ) ) : 0;
		check_admin_referer( self::nonce_action( $user_id ) );
		$op   = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( (string) $_POST['op'] ) ) : '';
		$page = array( 'user' => $user_id );
		if ( ! in_array( $op, array( self::CANCEL, self::RESUME ), true ) ) {
			$this->redirect_with_notice( 'ppaccess-subscriber-detail', __( 'Unknown add-on action.', 'paywallproject' ), 'error', $page );
		}

		/** @var AddOns $addons */
		$addons = $this->container->get( AddOns::class );
		$actor  = get_current_user_id();
		try {
			if ( self::CANCEL === $op ) {
				$addons->cancel( $user_id, $addon_id, ActorContext::admin( $actor, 'cancel_addon' ) );
				$message = __( 'The add-on will end at the close of its paid period.', 'paywallproject' );
			} else {
				$addons->resume( $user_id, $addon_id, ActorContext::admin( $actor, 'resume_addon' ) );
				$message = __( 'The add-on will renew again.', 'paywallproject' );
			}
		} catch ( OperationException $e ) {
			$this->redirect_with_notice( 'ppaccess-subscriber-detail', $e->getMessage(), 'error', $page );
		} catch ( Throwable $e ) {
			/* translators: %s: error message. */
			$this->redirect_with_notice( 'ppaccess-subscriber-detail', sprintf( __( 'The action failed: %s', 'paywallproject' ), $e->getMessage() ), 'error', $page );
		}
		$this->redirect_with_notice( 'ppaccess-subscriber-detail', $message, 'success', $page );
	}
}
