<?php
/**
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Gateways\Stripe\StripeGateway;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Support\Capabilities;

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

		$subscriber = Subscriber::for_user( $user_id );
		if ( ! $subscriber ) {
			$this->redirect_with_notice( 'ppaccess-subscriber-detail', __( 'Subscriber not found.', 'paywallproject' ), 'error', array( 'user' => $user_id ) );
		}

		$customer_id = $subscriber->customer_id();
		if ( '' === $customer_id ) {
			$this->redirect_with_notice( 'ppaccess-subscriber-detail', __( 'No Stripe customer ID on this subscriber.', 'paywallproject' ), 'error', array( 'user' => $user_id ) );
		}

		$new_level_id = isset( $_POST['new_level_id'] ) ? absint( wp_unslash( (string) $_POST['new_level_id'] ) ) : 0;
		$new_expires  = isset( $_POST['new_expires'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['new_expires'] ) ) : '';

		/** @var LevelRepository $levels */
		$levels   = $this->container->get( LevelRepository::class );
		$level_id = $new_level_id ? $new_level_id : $subscriber->level_id();
		$level    = $level_id ? $levels->find( $level_id ) : null;

		if ( ! $level || empty( $level->stripe_price_id ) ) {
			$this->redirect_with_notice( 'ppaccess-subscriber-detail', __( 'The selected level has no Stripe price ID configured.', 'paywallproject' ), 'error', array( 'user' => $user_id ) );
		}

		/** @var StripeGateway $stripe */
		$stripe = $this->container->get( StripeGateway::class );
		if ( ! $stripe->is_configured() ) {
			$this->redirect_with_notice( 'ppaccess-subscriber-detail', __( 'Stripe is not configured.', 'paywallproject' ), 'error', array( 'user' => $user_id ) );
		}

		$access_until = '' !== $new_expires ? (int) strtotime( $new_expires . ' 23:59:59' ) : 0;
		$result       = $stripe->create_subscription( $customer_id, (string) $level->stripe_price_id, $access_until );

		if ( ! empty( $result['error'] ) ) {
			$err = is_array( $result['error'] ) ? ( $result['error']['message'] ?? wp_json_encode( $result['error'] ) ) : (string) $result['error'];
			$this->redirect_with_notice( 'ppaccess-subscriber-detail', sprintf( /* translators: %s: Stripe error message. */ __( 'Failed to create Stripe subscription: %s', 'paywallproject' ), $err ), 'error', array( 'user' => $user_id ) );
		}

		$new_sub_id = (string) ( $result['id'] ?? '' );
		if ( '' === $new_sub_id ) {
			$this->redirect_with_notice( 'ppaccess-subscriber-detail', __( 'Stripe subscription created but no ID was returned. Please check Stripe dashboard.', 'paywallproject' ), 'warning', array( 'user' => $user_id ) );
		}

		update_user_meta( $user_id, Subscriber::META_SUBSCRIPTION, $new_sub_id );
		update_user_meta( $user_id, Subscriber::META_LEVEL_ID, $level_id );
		if ( '' !== $new_expires ) {
			update_user_meta( $user_id, Subscriber::META_EXPIRES, (int) strtotime( $new_expires . ' 23:59:59' ) );
		}
		$subscriber->set_status( Subscriber::STATUS_ACTIVE, 'admin' );

		$this->redirect_with_notice(
			'ppaccess-subscriber-detail',
			sprintf( /* translators: %s: Stripe subscription ID. */ __( 'New Stripe subscription created successfully (%s). Subscriber is now active.', 'paywallproject' ), $new_sub_id ),
			'success',
			array( 'user' => $user_id )
		);
	}
}
