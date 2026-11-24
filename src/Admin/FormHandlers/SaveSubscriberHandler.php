<?php
/**
 * Save subscriber handler.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Subscriptions\AddOns;
use PaywallProjectAccess\Subscriptions\CancelWhen;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Subscriptions\PaymentHistory;
use PaywallProjectAccess\Subscriptions\SubscriberAdminService;
use PaywallProjectAccess\Subscriptions\SubscriptionActionResult;
use PaywallProjectAccess\Support\ActorContext;
use PaywallProjectAccess\Support\Capabilities;
use PaywallProjectAccess\Support\OperationException;
use Throwable;

/**
 * Save subscriber handler.
 */
final class SaveSubscriberHandler extends FormHandler {

	private const REACTIVATED_FROM = array( Subscriber::STATUS_PENDING_CANCEL, Subscriber::STATUS_CANCELED, Subscriber::STATUS_EXPIRED, Subscriber::STATUS_PAST_DUE );

	/**
	 * Returns the action name for this handler.
	 *
	 * @return string
	 */
	public function action(): string {
		return 'ppaccess_save_subscriber';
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
		check_admin_referer( 'ppaccess_save_subscriber' );
		$user_id = isset( $_POST['user_id'] ) ? absint( wp_unslash( (string) $_POST['user_id'] ) ) : 0;

		$subscriber = Subscriber::for_user( $user_id );
		if ( ! $subscriber ) {
			$this->redirect_with_notice( 'ppaccess-subscribers', __( 'Subscriber not found.', 'paywallproject' ), 'error' );
		}

		$first_name = isset( $_POST['first_name'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['first_name'] ) ) : '';
		$last_name  = isset( $_POST['last_name'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['last_name'] ) ) : '';
		$email      = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( (string) $_POST['email'] ) ) : '';
		$status     = isset( $_POST['status'] ) ? sanitize_key( wp_unslash( (string) $_POST['status'] ) ) : '';
		$level_id   = isset( $_POST['level_id'] ) ? absint( wp_unslash( (string) $_POST['level_id'] ) ) : 0;
		$expires    = isset( $_POST['expires'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['expires'] ) ) : '';

		// Stripe references — empty string disconnects the user from Stripe locally.
		// We don't touch anything in Stripe itself; admins use this to fix bad
		// state or migrate a subscriber to a different customer record.
		$customer_id     = isset( $_POST['stripe_customer_id'] ) ? sanitize_text_field( (string) wp_unslash( $_POST['stripe_customer_id'] ) ) : null;
		$subscription_id = isset( $_POST['stripe_subscription_id'] ) ? sanitize_text_field( (string) wp_unslash( $_POST['stripe_subscription_id'] ) ) : null;

		// Email lives on the WP_User row itself (core `user_email`), not usermeta.
		// Validate it before anything else is persisted, so a duplicate or
		// malformed address blocks the whole save instead of leaving a partial
		// update — the same treatment as the "subscriber not found" guard above.
		/** @var SubscriberAdminService $service */
		$service = $this->container->get( SubscriberAdminService::class );
		$actor   = static fn( string $operation ): ActorContext => ActorContext::admin( get_current_user_id(), $operation );

		if ( '' !== $email && $email !== $subscriber->user->user_email ) {
			try {
				$service->assert_email_available( $user_id, $email );
			} catch ( OperationException $e ) {
				$this->redirect_with_notice( 'ppaccess-subscriber-detail', $e->getMessage(), 'error', array( 'user' => $user_id ) );
			}
		}

		// A malformed date stops the save here, before the status, a Stripe
		// subscription, or anything else is written.
		try {
			$expires_at = SubscriberAdminService::parse_expiry( $expires );
		} catch ( OperationException $e ) {
			$this->redirect_with_notice( 'ppaccess-subscriber-detail', $e->getMessage() . ' ' . __( 'No changes were saved.', 'paywallproject' ), 'error', array( 'user' => $user_id ) );
		}

		if ( $level_id > 0 ) {
			try {
				AddOns::refuse_as_plan( $this->container->get( LevelRepository::class )->find( $level_id ) );
			} catch ( OperationException $e ) {
				$this->redirect_with_notice( 'ppaccess-subscriber-detail', $e->getMessage() . ' ' . __( 'No changes were saved.', 'paywallproject' ), 'error', array( 'user' => $user_id ) );
			}
		}

		$cancel_now = Subscriber::STATUS_CANCELED === $status && Subscriber::STATUS_CANCELED !== $subscriber->status();
		$reactivate = Subscriber::STATUS_ACTIVE === $status && in_array( $subscriber->status(), self::REACTIVATED_FROM, true );

		try {
			$ids_changed = SubscriptionActionResult::CHANGED === $service->relink_stripe_ids( $user_id, $customer_id, $subscription_id, $actor( 'relink_stripe_ids' ) )->outcome;
		} catch ( OperationException $e ) {
			$this->redirect_with_notice( 'ppaccess-subscriber-detail', $e->getMessage() . ' ' . __( 'No changes were saved.', 'paywallproject' ), 'error', array( 'user' => $user_id ) );
		}

		// Staff set the plan, status and expiry here by hand, so the account no
		// longer shows only what checkout gave it.
		PaymentHistory::mark_outside_checkout( $user_id, 'admin_edit' );

		$warning = '';
		$unsaved = $ids_changed
			? __( 'The Stripe IDs you entered were saved. Your other changes were not.', 'paywallproject' )
			: __( 'No changes were saved.', 'paywallproject' );
		if ( $cancel_now ) {
			try {
				$canceled = $service->cancel( $user_id, CancelWhen::Immediate, $actor( 'cancel_subscription' ) );
			} catch ( OperationException $e ) {
				$this->redirect_with_notice( 'ppaccess-subscriber-detail', $e->getMessage() . ' ' . $unsaved, 'error', array( 'user' => $user_id ) );
			} catch ( Throwable $e ) {
				/* translators: %s: error message. */
				$this->redirect_with_notice( 'ppaccess-subscriber-detail', sprintf( __( 'Canceling failed: %s', 'paywallproject' ), $e->getMessage() ) . ' ' . $unsaved, 'error', array( 'user' => $user_id ) );
			}
			if ( SubscriptionActionResult::LOCAL_ONLY === $canceled->outcome ) {
				$warning = $canceled->message;
			}
		} elseif ( $reactivate ) {
			try {
				$reactivated = $service->apply_reactivation( $user_id, $level_id, $expires, $actor( 'reactivate_subscription' ) );
			} catch ( OperationException $e ) {
				$rest = 'ppaccess_saved_partly' === $e->operation_code() ? __( 'Your other changes were not saved.', 'paywallproject' ) : $unsaved;
				$this->redirect_with_notice( 'ppaccess-subscriber-detail', $e->getMessage() . ' ' . $rest, 'error', array( 'user' => $user_id ) );
			} catch ( Throwable $e ) {
				/* translators: %s: error message. */
				$this->redirect_with_notice( 'ppaccess-subscriber-detail', sprintf( __( 'Reactivating failed: %s', 'paywallproject' ), $e->getMessage() ) . ' ' . $unsaved, 'error', array( 'user' => $user_id ) );
			}
			if ( SubscriptionActionResult::LOCAL_ONLY === $reactivated['outcome'] ) {
				$warning = $reactivated['message'];
			}
		} elseif ( '' !== $status && $status !== $subscriber->status() ) {
			$subscriber->set_status( $status, 'admin' );
		}

		$refused = array();
		try {
			$service->update_profile(
				$user_id,
				array(
					'first_name' => $first_name,
					'last_name'  => $last_name,
					'email'      => $email,
					'phone'      => sanitize_text_field( wp_unslash( (string) ( $_POST['phone'] ?? '' ) ) ),
					'shipping'   => self::posted_address( $_POST, 'shipping', SubscriberAdminService::SHIPPING_KEYS ),
					'billing'    => self::posted_address( $_POST, 'billing', SubscriberAdminService::ADDRESS_LINES ),
				),
				$actor( 'update_subscriber_profile' )
			);
		} catch ( OperationException $e ) {
			$refused[] = $e->getMessage();
		}

		$started_subscription = $reactivate && SubscriberAdminService::REACTIVATE_NEW === $reactivated['action'];
		if ( ! $cancel_now && ! $started_subscription ) {
			try {
				$service->apply_expiry( $user_id, $expires, $actor( 'set_subscriber_expiry' ) );
			} catch ( OperationException $e ) {
				$refused[] = $e->getMessage();
			}
		}

		if ( $level_id > 0 ) {
			$subscriber->switch_level( $level_id, 'admin' );
		} elseif ( ! $started_subscription ) {
			update_user_meta( $user_id, Subscriber::META_LEVEL_ID, $level_id );
		}

		$notice = array() === $refused
			? __( 'Subscriber updated.', 'paywallproject' )
			: implode( ' ', array_map( static fn( string $message ): string => rtrim( $message, '. ' ) . '.', $refused ) ) . ' ' . __( 'Your other changes were saved.', 'paywallproject' );
		if ( '' !== $warning ) {
			$notice .= ' ' . $warning;
		}
		$this->redirect_with_notice( 'ppaccess-subscriber-detail', $notice, array() === $refused && '' === $warning ? 'success' : 'warning', array( 'user' => $user_id ) );
	}

	/**
	 * @param array<string,mixed> $post   Submitted form.
	 * @param string              $prefix `shipping` or `billing`.
	 * @param string[]            $lines  Line names.
	 * @return array<string,string>
	 */
	private static function posted_address( array $post, string $prefix, array $lines ): array {
		$address = array();
		foreach ( $lines as $line ) {
			$address[ $line ] = sanitize_text_field( wp_unslash( (string) ( $post[ $prefix . '_' . $line ] ?? '' ) ) );
		}
		return $address;
	}
}
