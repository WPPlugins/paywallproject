<?php
/**
 * Save subscriber handler.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Gateways\Stripe\StripeGateway;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Support\Capabilities;

/**
 * Save subscriber handler.
 */
final class SaveSubscriberHandler extends FormHandler {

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
		$email_changed = '' !== $email && $email !== $subscriber->user->user_email;
		if ( $email_changed ) {
			if ( ! is_email( $email ) ) {
				$this->redirect_with_notice( 'ppaccess-subscriber-detail', __( 'Please enter a valid email address.', 'paywallproject' ), 'error', array( 'user' => $user_id ) );
			}
			$existing_user = get_user_by( 'email', $email );
			if ( $existing_user && (int) $existing_user->ID !== $user_id ) {
				$this->redirect_with_notice( 'ppaccess-subscriber-detail', __( 'That email address is already in use by another account.', 'paywallproject' ), 'error', array( 'user' => $user_id ) );
			}
		}

		$sub_id_updated_by_create = false;

		// Update Stripe IDs from the form first, so all Stripe calls below use the correct IDs.
		if ( null !== $customer_id ) {
			if ( '' === $customer_id ) {
				delete_user_meta( $user_id, Subscriber::META_CUSTOMER_ID );
			} else {
				update_user_meta( $user_id, Subscriber::META_CUSTOMER_ID, $customer_id );
			}
		}
		if ( null !== $subscription_id ) {
			if ( '' === $subscription_id ) {
				delete_user_meta( $user_id, Subscriber::META_SUBSCRIPTION );
			} else {
				update_user_meta( $user_id, Subscriber::META_SUBSCRIPTION, $subscription_id );
			}
		}

		if ( $status ) {
			$prior_status = $subscriber->status();
			$subscriber->set_status( $status, 'admin' );

			/** @var StripeGateway $stripe */
			$stripe = $this->container->get( StripeGateway::class );

			// Always read from meta — it was just updated from the form above.
			$sub_id_for_stripe = (string) get_user_meta( $user_id, Subscriber::META_SUBSCRIPTION, true );

			if ( $stripe->is_configured() ) {
				if ( Subscriber::STATUS_ACTIVE === $status ) {
					$prior_is_terminal      = in_array( $prior_status, array( Subscriber::STATUS_CANCELED, Subscriber::STATUS_EXPIRED ), true );
					$customer_id_for_stripe = (string) get_user_meta( $user_id, Subscriber::META_CUSTOMER_ID, true );

					if ( $prior_is_terminal && '' !== $customer_id_for_stripe ) {
						// Only create a new subscription if the stored sub ID is gone or missing in Stripe.
						$sub_exists = false;
						if ( '' !== $sub_id_for_stripe ) {
							$existing   = $stripe->request( 'GET', 'subscriptions/' . rawurlencode( $sub_id_for_stripe ), array() );
							$sub_exists = empty( $existing['error'] ) && in_array( $existing['status'] ?? '', array( 'active', 'trialing', 'past_due', 'incomplete' ), true );
						}
						if ( $sub_exists ) {
							// Sub still exists in Stripe — try to resume it rather than creating a duplicate.
							$stripe->resume_subscription( $sub_id_for_stripe );
						} else {
							$level_for_sub = $level_id ? $level_id : $subscriber->level_id();
							/** @var LevelRepository $levels */
							$levels    = $this->container->get( LevelRepository::class );
							$level_obj = $level_for_sub ? $levels->find( $level_for_sub ) : null;
							if ( $level_obj && ! empty( $level_obj->stripe_price_id ) ) {
								$access_until = '' !== $expires ? (int) strtotime( $expires . ' 23:59:59' ) : 0;
								$result       = $stripe->create_subscription( $customer_id_for_stripe, (string) $level_obj->stripe_price_id, $access_until );
								if ( ! empty( $result['error'] ) ) {
									$err = is_array( $result['error'] ) ? ( $result['error']['message'] ?? wp_json_encode( $result['error'] ) ) : (string) $result['error'];
									$this->redirect_with_notice( 'ppaccess-subscriber-detail', sprintf( /* translators: %s: Stripe error message. */ __( 'Status set to active locally, but failed to create Stripe subscription: %s', 'paywallproject' ), $err ), 'warning', array( 'user' => $user_id ) );
								}
								$new_sub_id = (string) ( $result['id'] ?? '' );
								if ( '' !== $new_sub_id ) {
									update_user_meta( $user_id, Subscriber::META_SUBSCRIPTION, $new_sub_id );
									$sub_id_updated_by_create = true;
								}
							}
						}
					} elseif ( '' !== $sub_id_for_stripe ) {
						// Subscription exists and is resumable (e.g. pending_cancel → active).
						$stripe->resume_subscription( $sub_id_for_stripe );
					}
				} elseif ( Subscriber::STATUS_CANCELED === $status ) {
					if ( '' !== $sub_id_for_stripe ) {
						$cancel_result = $stripe->cancel_subscription( $sub_id_for_stripe, false );
						if ( ! empty( $cancel_result['error'] ) ) {
							$err_msg   = is_array( $cancel_result['error'] ) ? ( $cancel_result['error']['message'] ?? '' ) : (string) $cancel_result['error'];
							$not_found = false !== stripos( $err_msg, 'No such subscription' );
							if ( ! $not_found ) {
								$this->redirect_with_notice( 'ppaccess-subscriber-detail', sprintf( /* translators: %s: Stripe error message. */ __( 'Subscriber marked as canceled locally, but Stripe cancellation failed: %s', 'paywallproject' ), $err_msg ), 'warning', array( 'user' => $user_id ) );
							}
						}
					} else {
						$this->redirect_with_notice(
							'ppaccess-subscriber-detail',
							__( 'Subscriber marked as canceled locally. No Stripe subscription ID was found, so nothing was canceled in Stripe.', 'paywallproject' ),
							'warning',
							array( 'user' => $user_id )
						);
					}
				}
			}
		}
		update_user_meta( $user_id, 'first_name', $first_name );
		update_user_meta( $user_id, 'last_name', $last_name );

		if ( $email_changed ) {
			$email_result = wp_update_user(
				array(
					'ID'         => $user_id,
					'user_email' => $email,
				)
			);
			if ( is_wp_error( $email_result ) ) {
				$this->redirect_with_notice(
					'ppaccess-subscriber-detail',
					sprintf( /* translators: %s: error message. */ __( 'Subscriber updated locally, but the email change failed: %s', 'paywallproject' ), $email_result->get_error_message() ),
					'warning',
					array( 'user' => $user_id )
				);
			}
		}

		// Collect shipping address early so it can be included in the Stripe sync below.
		$shipping = array(
			'name'        => sanitize_text_field( wp_unslash( (string) ( $_POST['shipping_name'] ?? '' ) ) ),
			'line1'       => sanitize_text_field( wp_unslash( (string) ( $_POST['shipping_line1'] ?? '' ) ) ),
			'line2'       => sanitize_text_field( wp_unslash( (string) ( $_POST['shipping_line2'] ?? '' ) ) ),
			'city'        => sanitize_text_field( wp_unslash( (string) ( $_POST['shipping_city'] ?? '' ) ) ),
			'state'       => sanitize_text_field( wp_unslash( (string) ( $_POST['shipping_state'] ?? '' ) ) ),
			'postal_code' => sanitize_text_field( wp_unslash( (string) ( $_POST['shipping_postal_code'] ?? '' ) ) ),
			'country'     => strtoupper( sanitize_text_field( wp_unslash( (string) ( $_POST['shipping_country'] ?? '' ) ) ) ),
		);
		if ( ! empty( array_filter( $shipping ) ) ) {
			update_user_meta( $user_id, '_ppaccess_shipping_address', $shipping );
		}

		// Billing address is saved locally for records/display only. Unlike shipping
		// it is intentionally not pushed to the Stripe customer, so admin edits here
		// never trigger an unexpected Stripe Tax recalculation on the next invoice.
		$billing = array(
			'line1'       => sanitize_text_field( wp_unslash( (string) ( $_POST['billing_line1'] ?? '' ) ) ),
			'line2'       => sanitize_text_field( wp_unslash( (string) ( $_POST['billing_line2'] ?? '' ) ) ),
			'city'        => sanitize_text_field( wp_unslash( (string) ( $_POST['billing_city'] ?? '' ) ) ),
			'state'       => sanitize_text_field( wp_unslash( (string) ( $_POST['billing_state'] ?? '' ) ) ),
			'postal_code' => sanitize_text_field( wp_unslash( (string) ( $_POST['billing_postal_code'] ?? '' ) ) ),
			'country'     => strtoupper( sanitize_text_field( wp_unslash( (string) ( $_POST['billing_country'] ?? '' ) ) ) ),
		);
		if ( ! empty( array_filter( $billing ) ) ) {
			update_user_meta( $user_id, '_ppaccess_address', $billing );
		}

		$phone = sanitize_text_field( wp_unslash( (string) ( $_POST['phone'] ?? '' ) ) );
		if ( '' !== $phone ) {
			update_user_meta( $user_id, '_ppaccess_phone', $phone );
		} else {
			delete_user_meta( $user_id, '_ppaccess_phone' );
		}

		// Sync name, email, and shipping address to Stripe customer.
		$customer_id_to_sync = (string) get_user_meta( $user_id, Subscriber::META_CUSTOMER_ID, true );
		if ( '' !== $customer_id_to_sync ) {
			/** @var StripeGateway $stripe */
			$stripe = $this->container->get( StripeGateway::class );
			if ( $stripe->is_configured() ) {
				$stripe_params = array();
				$name          = trim( $first_name . ' ' . $last_name );
				if ( '' !== $name ) {
					$stripe_params['name'] = $name;
				}
				if ( $email_changed ) {
					$stripe_params['email'] = $email;
				}
				if ( ! empty( array_filter( $shipping ) ) ) {
					$stripe_params['shipping[name]']                 = $shipping['name'] ? $shipping['name'] : $name;
					$stripe_params['shipping[address][line1]']       = $shipping['line1'];
					$stripe_params['shipping[address][line2]']       = $shipping['line2'];
					$stripe_params['shipping[address][city]']        = $shipping['city'];
					$stripe_params['shipping[address][state]']       = $shipping['state'];
					$stripe_params['shipping[address][postal_code]'] = $shipping['postal_code'];
					$stripe_params['shipping[address][country]']     = $shipping['country'];
				}
				if ( ! empty( $stripe_params ) ) {
					$stripe->update_customer( $customer_id_to_sync, $stripe_params );
				}
			}
		}

		$terminal_status = in_array( $status, array( Subscriber::STATUS_EXPIRED, Subscriber::STATUS_CANCELED, Subscriber::STATUS_PAST_DUE ), true );

		// Set when the date changed, to be pushed to Stripe below.
		$new_expiry = 0;
		if ( '' === $expires ) {
			// A blank value explicitly means the subscriber never expires.
			// Remove any stale date left by a previous subscription rather than
			// treating the empty field as a no-op.
			delete_user_meta( $user_id, Subscriber::META_EXPIRES );
		} else {
			$current_expiry      = (int) get_user_meta( $user_id, Subscriber::META_EXPIRES, true );
			$current_expiry_date = $current_expiry ? (string) wp_date( 'Y-m-d', $current_expiry ) : '';

			if ( $expires !== $current_expiry_date ) {
				$new_expiry = (int) strtotime( $expires . ' 23:59:59' );
				update_user_meta( $user_id, Subscriber::META_EXPIRES, $new_expiry );
			}
		}

		// After the expiry, so plan-changed listeners see the date saved with
		// the new plan; before the Stripe push, whose failure redirects away.
		if ( $level_id > 0 ) {
			$subscriber->switch_level( $level_id, 'admin' );
		} else {
			update_user_meta( $user_id, Subscriber::META_LEVEL_ID, $level_id );
		}

		// Never push a period-end extension to Stripe when the status is being
		// set to a terminal state — that would create an unwanted trial.
		if ( $new_expiry > time() && ! $terminal_status ) {
			$sub_id = (string) get_user_meta( $user_id, Subscriber::META_SUBSCRIPTION, true );
			if ( '' !== $sub_id ) {
				/** @var StripeGateway $stripe */
				$stripe = $this->container->get( StripeGateway::class );
				if ( $stripe->is_configured() ) {
					$result = $stripe->update_subscription_period_end( $sub_id, $new_expiry );
					if ( ! empty( $result['error'] ) ) {
						$err_msg = is_array( $result['error'] ) ? ( $result['error']['message'] ?? wp_json_encode( $result['error'] ) ) : (string) $result['error'];
						$this->redirect_with_notice(
							'ppaccess-subscriber-detail',
							/* translators: %s: Error message from Stripe */
							sprintf( __( 'Subscriber updated locally, but Stripe sync failed: %s', 'paywallproject' ), $err_msg ),
							'warning',
							array( 'user' => $user_id )
						);
					}
				}
			}
		}

		$this->redirect_with_notice( 'ppaccess-subscriber-detail', __( 'Subscriber updated.', 'paywallproject' ), 'success', array( 'user' => $user_id ) );
	}
}
