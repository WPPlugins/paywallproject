<?php
/**
 * Cancel and resume buttons on the subscriber page.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

use PaywallProjectAccess\Subscriptions\CancelWhen;
use PaywallProjectAccess\Subscriptions\SubscriberAdminService;
use PaywallProjectAccess\Subscriptions\SubscriptionActionResult;
use PaywallProjectAccess\Support\ActorContext;
use PaywallProjectAccess\Support\Capabilities;
use PaywallProjectAccess\Support\OperationException;
use Throwable;

/**
 * Subscription buttons handler.
 */
final class SubscriptionActionHandler extends FormHandler {

	public const CANCEL_PERIOD_END = 'cancel_period_end';
	public const CANCEL_NOW        = 'cancel_now';
	public const RESUME            = 'resume';

	/**
	 * Returns the action name for this handler.
	 *
	 * @return string
	 */
	public function action(): string {
		return 'ppaccess_subscription_action';
	}

	/**
	 * Nonce action for one subscriber's buttons.
	 *
	 * @param int $user_id Subscriber user ID.
	 * @return string
	 */
	public static function nonce_action( int $user_id ): string {
		return 'ppaccess_subscription_action_' . $user_id;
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
		$user_id = isset( $_POST['user_id'] ) ? absint( wp_unslash( (string) $_POST['user_id'] ) ) : 0;
		check_admin_referer( self::nonce_action( $user_id ) );
		$op   = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( (string) $_POST['op'] ) ) : '';
		$page = array( 'user' => $user_id );
		if ( ! in_array( $op, array( self::CANCEL_PERIOD_END, self::CANCEL_NOW, self::RESUME ), true ) ) {
			$this->redirect_with_notice( 'ppaccess-subscriber-detail', __( 'Unknown subscription action.', 'paywallproject' ), 'error', $page );
		}

		/** @var SubscriberAdminService $service */
		$service = $this->container->get( SubscriberAdminService::class );
		$actor   = get_current_user_id();
		try {
			$result = match ( $op ) {
				self::CANCEL_PERIOD_END => $service->cancel( $user_id, CancelWhen::PeriodEnd, ActorContext::admin( $actor, 'cancel_subscription' ) ),
				self::CANCEL_NOW        => $service->cancel( $user_id, CancelWhen::Immediate, ActorContext::admin( $actor, 'cancel_subscription' ) ),
				self::RESUME            => $service->resume( $user_id, ActorContext::admin( $actor, 'resume_subscription' ) ),
			};
		} catch ( OperationException $e ) {
			$this->redirect_with_notice( 'ppaccess-subscriber-detail', $e->getMessage(), 'error', $page );
		} catch ( Throwable $e ) {
			/* translators: %s: error message. */
			$this->redirect_with_notice( 'ppaccess-subscriber-detail', sprintf( __( 'The action failed: %s', 'paywallproject' ), $e->getMessage() ), 'error', $page );
		}
		$type = SubscriptionActionResult::LOCAL_ONLY === $result->outcome ? 'warning' : 'success';
		$this->redirect_with_notice( 'ppaccess-subscriber-detail', $result->message, $type, $page );
	}
}
