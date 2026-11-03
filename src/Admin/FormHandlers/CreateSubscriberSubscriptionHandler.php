<?php
/**
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

use PaywallProjectAccess\Subscriptions\SubscriberAdminService;
use PaywallProjectAccess\Support\ActorContext;
use PaywallProjectAccess\Support\Capabilities;
use PaywallProjectAccess\Support\OperationException;
use Throwable;

/**
 * Starts a Stripe subscription for an existing subscriber from the admin.
 */
final class CreateSubscriberSubscriptionHandler extends FormHandler {

	/**
	 * Returns the action name for this handler.
	 *
	 * @return string
	 */
	public function action(): string {
		return 'ppaccess_create_subscriber_subscription';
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
		check_admin_referer( 'ppaccess_create_subscriber_subscription' );
		$user_id = isset( $_POST['user_id'] ) ? absint( wp_unslash( (string) $_POST['user_id'] ) ) : 0;

		$new_level_id = isset( $_POST['new_level_id'] ) ? absint( wp_unslash( (string) $_POST['new_level_id'] ) ) : 0;
		$new_expires  = isset( $_POST['new_expires'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['new_expires'] ) ) : '';

		/** @var SubscriberAdminService $service */
		$service = $this->container->get( SubscriberAdminService::class );
		try {
			$started = $service->apply_add_subscription( $user_id, $new_level_id, $new_expires, ActorContext::admin( get_current_user_id(), 'add_subscription' ) );
		} catch ( OperationException $e ) {
			$this->redirect_with_notice( 'ppaccess-subscriber-detail', $e->getMessage(), 'error', array( 'user' => $user_id ) );
		} catch ( Throwable $e ) {
			/* translators: %s: error message. */
			$this->redirect_with_notice( 'ppaccess-subscriber-detail', sprintf( __( 'Adding the subscription failed: %s', 'paywallproject' ), $e->getMessage() ), 'error', array( 'user' => $user_id ) );
		}
		$new_sub_id = $started['stripe_subscription_id'];

		$this->redirect_with_notice(
			'ppaccess-subscriber-detail',
			sprintf( /* translators: %s: Stripe subscription ID. */ __( 'New Stripe subscription created successfully (%s). Subscriber is now active.', 'paywallproject' ), $new_sub_id ),
			'success',
			array( 'user' => $user_id )
		);
	}
}
