<?php
/**
 * Subscription checkout use cases shared by REST adapters.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Subscriptions;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are escaped at REST/admin output boundaries.

use PaywallProjectAccess\Domain\Level;
use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Gateways\AuthorizeNet\ArbSchedule;
use PaywallProjectAccess\Gateways\AuthorizeNet\AuthorizeNetGateway;
use PaywallProjectAccess\Gateways\GatewayResolver;
use PaywallProjectAccess\Gateways\Stripe\OneOffTax;
use PaywallProjectAccess\Gateways\Stripe\StripeGateway;
use PaywallProjectAccess\Gateways\Stripe\SubscriptionPeriod;
use PaywallProjectAccess\Insights\AnalyticsEvents;
use PaywallProjectAccess\Support\OperationException;
use PaywallProjectAccess\Rest\RestController;
use PaywallProjectAccess\Support\Settings;
use RuntimeException;

/**
 * Handles subscription checkout workflows for both redirect and inline payment flows.
 *
 * @package PaywallProjectAccess\Subscriptions
 */
final class SubscriptionCheckoutService {

	/**
	 * Constructor.
	 *
	 * @param LevelRepository          $levels        Level repository.
	 * @param StripeGateway            $stripe        Stripe gateway.
	 * @param SubscriptionService      $subscriptions Subscription service.
	 * @param TransactionRepository    $transactions  Transaction repository.
	 * @param AnalyticsEvents          $analytics     Analytics events.
	 * @param Settings                 $settings      Plugin settings.
	 * @param ShippingSurchargeService $surcharge    Shipping surcharge service.
	 * @param CheckoutResume           $resume       Resume links for unfinished checkouts.
	 * @param AddOns                   $addons       Add-on records.
	 * @param AuthorizeNetGateway|null $authorizenet Authorize.net gateway (optional).
	 */
	public function __construct(
		private readonly LevelRepository $levels,
		private readonly StripeGateway $stripe,
		private readonly SubscriptionService $subscriptions,
		private readonly TransactionRepository $transactions,
		private readonly AnalyticsEvents $analytics,
		private readonly Settings $settings,
		private readonly ShippingSurchargeService $surcharge,
		private readonly CheckoutResume $resume,
		private readonly AddOns $addons,
		private readonly ?AuthorizeNetGateway $authorizenet = null
	) {}

	/**
	 * Resolve Authorize.net gateway lazily.
	 *
	 * @return AuthorizeNetGateway
	 */
	private function authorizenet(): AuthorizeNetGateway {
		return $this->authorizenet ?? new AuthorizeNetGateway( $this->settings );
	}

	/**
	 * User the last inline checkout created, or 0. Lets the REST layer hand
	 * the browser a token to retry with after a declined card, since the
	 * account now exists but the buyer is not signed in yet.
	 *
	 * @var int
	 */
	private int $created_user_id = 0;

	/**
	 * User created by the most recent create_inline_intent() call, or 0.
	 *
	 * @return int WordPress user ID.
	 */
	public function created_user_id(): int {
		return $this->created_user_id;
	}

	/**
	 * Create a Stripe Checkout redirect session for a subscription level.
	 *
	 * @param array<string,mixed> $command Checkout command payload.
	 * @return array<string,mixed> Response with redirect URL and session info.
	 * @throws OperationException When checkout cannot be started.
	 */
	public function create_redirect_checkout( array $command ): array {
		$level = $this->level_from_slug( (string) ( $command['level'] ?? '' ) );
		if ( $level->addon ) {
			return $this->addon_redirect_checkout( $level, sanitize_text_field( (string) ( $command['coupon'] ?? '' ) ) );
		}
		$coupon_code = sanitize_text_field( (string) ( $command['coupon'] ?? '' ) );
		$coupon      = $this->coupon_for_level( $coupon_code, $level );
		$this->assert_postal_code_eligible( $level, (string) ( $command['shipping_postal_code'] ?? '' ) );
		$this->assert_not_already_subscribed( get_current_user_id(), $level );
		$user_id = $this->current_or_new_redirect_user( $command, $level );
		$this->assert_checkout_allowed( $user_id );

		// Donation / pay-what-you-want levels: resolve the buyer-entered amount
		// (clamped to the level's range) so the hosted Checkout Session charges it.
		$custom_amount       = isset( $command['custom_amount'] ) && '' !== $command['custom_amount']
			? (float) $command['custom_amount']
			: null;
		$custom_amount_cents = $level->custom_amount_active() ? $level->resolve_amount_cents( $custom_amount ) : 0;

		// If the user already has an active recurring subscription and the new
		// level is also recurring, update the existing subscription in-place
		// rather than creating a new Stripe Checkout Session. This guarantees
		// there is never more than one active subscription per subscriber and
		// proration is handled correctly by Stripe.
		if ( $user_id > 0 ) {
			$subscriber = Subscriber::for_user( $user_id );
			if ( $subscriber && UpgradePathResolver::is_upgrade_candidate( $subscriber->subscription_id(), $subscriber->status() ) ) {
				$stripe_sub = $this->stripe->retrieve_subscription( $subscriber->subscription_id() );
				$path       = UpgradePathResolver::resolve( $level, $subscriber->status(), $subscriber->subscription_id(), $stripe_sub, time() );
				if ( UpgradePathResolver::IN_PLACE_UPGRADE === $path ) {
					// Recurring-to-recurring (healthy, no trial on either side): update in place.
					// Pay-what-you-want targets are excluded — their amount is per-checkout, so
					// they cancel and start fresh below (matching the inline path).
					return $this->upgrade_existing_subscription( $user_id, $subscriber->subscription_id(), $level, $command, false, $coupon );
				}
				// New level has a trial, current sub is trialing, is non-recurring, or past_due:
				// the new plan starts fresh, and the old one ends once it is paid for.
				$this->subscriptions->defer_replacement( $user_id, $subscriber->subscription_id(), $level->id );
			}
		}

		$account_id     = (int) $this->settings->get( 'page_for_account', 0 );
		$source_post_id = (int) ( $command['source_post_id'] ?? 0 );

		// Fallback: read the article post ID from the nag_loc cookie if not in the command.
		if ( $source_post_id <= 0 && '' !== \PaywallProjectAccess\Support\Request::cookie( 'ppaccess_nag_loc' ) ) {
			$source_post_id = absint( \PaywallProjectAccess\Support\Request::cookie( 'ppaccess_nag_loc' ) );
		}

		// After a paid checkout, send the subscriber back to the article they
		// were reading when they hit the paywall — not the generic account page.
		if ( $source_post_id > 0 ) {
			$source_url  = (string) get_permalink( $source_post_id );
			$success_url = '' !== $source_url
				? add_query_arg( 'ppaccess_subscribed', 1, $source_url )
				: add_query_arg( 'ppaccess_subscribed', 1, $account_id ? (string) get_permalink( $account_id ) : home_url( '/' ) );
		} else {
			$success_url = $account_id
				? add_query_arg( 'ppaccess_subscribed', 1, (string) get_permalink( $account_id ) )
				: add_query_arg( 'ppaccess_subscribed', 1, home_url( '/' ) );
		}

		// Auto-login after hosted (redirect) checkout. A guest who subscribes on
		// Stripe's hosted page has just had a WordPress account created for them
		// (see current_or_new_redirect_user) but would land back here signed out,
		// because the auth cookie is only ever set on our own domain. Bake a
		// single-use login token into the success_url so that, when Stripe
		// redirects the browser back, PasswordlessLogin::maybe_login_after_payment()
		// consumes it and sets the auth cookie — the same mechanism the inline
		// Payment Element flow already uses. Skip already-logged-in users: their
		// cookie survives the round-trip to Stripe and back, so they need no token.
		if ( ! is_user_logged_in() && $user_id > 0 ) {
			$success_url = add_query_arg(
				'ppaccess_login',
				RestController::create_login_token( $user_id, RestController::REDIRECT_LOGIN_TOKEN_TTL ),
				$success_url
			);
		}

		$referer    = wp_get_referer();
		$cancel_url = false !== $referer ? $referer : home_url( '/' );

		// Extras ticked on the form: one-time products are paid on Stripe's
		// page; monthly or yearly ones, and other levels, start when the
		// checkout completes.
		$extras = array(
			'line_items' => array(),
			'order_ids'  => array(),
			'level_ids'  => array(),
		);
		// A level that offers its add-ons in My Account only takes none here.
		$picks = $level->addons_account_only ? array() : (array) ( $command['extras'] ?? array() );
		if ( array() !== $picks && $user_id > 0 ) {
			$extras = \PaywallProjectAccess\Plugin::instance()->container()->get( \PaywallProjectAccess\Extras\ExtraService::class )
				->prepare_hosted( $user_id, $level->id, $picks, (array) ( $command['extras_ship_to'] ?? array() ) );
		}

		$session = $this->subscriptions->start_checkout(
			$user_id,
			$level->id,
			array(
				'success_url'         => $success_url,
				'cancel_url'          => $cancel_url,
				'coupon'              => $coupon,
				'coupon_code'         => $coupon_code,
				'source_post_id'      => (int) ( $command['source_post_id'] ?? 0 ),
				'level_form_fields'   => (array) $level->form_fields,
				'custom_amount_cents' => $custom_amount_cents,
				'extra_prices'        => $extras['line_items'],
				'extra_order_ids'     => $extras['order_ids'],
				'addon_level_ids'     => $extras['level_ids'],
			)
		);

		if ( ! empty( $session['error'] ) ) {
			throw new OperationException( 'ppaccess_checkout_error', $this->stripe_error_message( $session, __( 'Could not start checkout.', 'paywallproject' ) ), 502 );
		}
		if ( empty( $session['url'] ) ) {
			throw new OperationException( 'ppaccess_no_checkout_url', __( 'Stripe did not return a checkout URL. Check your Stripe keys in Settings -> Stripe.', 'paywallproject' ), 502 );
		}

		/**
		 * Checkout now knows who the reader is, before they have paid.
		 *
		 * @param int                 $user_id  Reader.
		 * @param int                 $level_id Level being bought.
		 * @param array<string,mixed> $context  path, coupon, session_id, return_url.
		 */
		do_action(
			'ppaccess_checkout_email_captured',
			$user_id,
			$level->id,
			array(
				'path'       => 'hosted',
				'coupon'     => $coupon ? $coupon_code : '',
				'session_id' => (string) ( $session['id'] ?? '' ),
				'return_url' => (string) ( $command['return_url'] ?? '' ),
			)
		);

		$this->analytics->checkout_started(
			$user_id,
			$level->id,
			array(
				'mode'           => 'redirect',
				'session_id'     => (string) ( $session['id'] ?? '' ),
				'source_post_id' => (int) ( $command['source_post_id'] ?? 0 ),
			)
		);

		return array(
			'redirect'   => (string) $session['url'],
			'session_id' => (string) ( $session['id'] ?? '' ),
			'level_id'   => $level->id,
		);
	}

	/**
	 * Update an existing recurring subscription to a new plan in-place.
	 *
	 * Returns a response array in the same shape as create_redirect_checkout() so
	 * the JS can handle it uniformly — but with `upgraded: true` instead of
	 * a Stripe `redirect` URL, and a `redirect` pointing back to the account page
	 * (or source article) so the user sees their updated plan immediately.
	 *
	 * @param int                      $user_id   WordPress user ID.
	 * @param string                   $sub_id    Stripe subscription ID.
	 * @param Level                    $level     Target subscription level.
	 * @param array<string,mixed>      $command   Original checkout command payload.
	 * @param bool                     $is_inline Whether this is an inline checkout.
	 * @param array<string,mixed>|null $coupon    Optional validated coupon.
	 * @return array<string,mixed> Response with upgrade status and redirect URL.
	 * @throws OperationException When the Stripe subscription update fails.
	 */
	private function upgrade_existing_subscription( int $user_id, string $sub_id, Level $level, array $command, bool $is_inline = false, ?array $coupon = null ): array {
		$level = $this->ensure_stripe_price( $level );

		// Same-plan: avoid always_invoice proration (which would charge the full amount again).
		// Still update subscription items so the surcharge and coupon are kept current.
		$subscriber = Subscriber::for_user( $user_id );
		if ( $subscriber && $subscriber->level_id() === $level->id ) {
			$same_plan_postal    = sanitize_text_field( (string) ( $command['shipping_postal_code'] ?? '' ) );
			$same_plan_surcharge = '';
			if ( '' !== $same_plan_postal && $this->surcharge->applies( $level, $same_plan_postal ) ) {
				$same_plan_surcharge = $this->surcharge->surcharge_stripe_price_id( $level );
			}

			// Update the surcharge item only — never touch item[0] (base plan price).
			// Sending item[0][price] through update_subscription_items would cause
			// Stripe to treat even a same-price switch as a plan change and charge
			// the full plan amount instead of just the prorated surcharge.
			$this->stripe->update_surcharge_only( $sub_id, $same_plan_surcharge );

			// Handle the coupon separately so the discount is applied correctly.
			$same_plan_coupon_id = '';
			if ( is_array( $coupon ) ) {
				try {
					$same_plan_coupon_id = $this->subscriptions->stripe_coupon_id_for( $coupon, $level );
					$this->stripe->apply_coupon_to_subscription( $sub_id, $same_plan_coupon_id );
				} catch ( \RuntimeException $e ) {
					throw new OperationException( 'ppaccess_coupon_stripe_failed', $e->getMessage(), 502, array(), $e );
				}
			} elseif ( null === $coupon ) {
				$this->stripe->delete_subscription_discount( $sub_id );
			}
			$source_post_id = (int) ( $command['source_post_id'] ?? 0 );
			if ( $source_post_id <= 0 && '' !== \PaywallProjectAccess\Support\Request::cookie( 'ppaccess_nag_loc' ) ) {
				$source_post_id = absint( \PaywallProjectAccess\Support\Request::cookie( 'ppaccess_nag_loc' ) );
			}
			$account_id = (int) $this->settings->get( 'page_for_account', 0 );
			$redirect   = $source_post_id > 0
				? add_query_arg( 'ppaccess_subscribed', 1, (string) get_permalink( $source_post_id ) )
				: ( $account_id ? add_query_arg( 'ppaccess_subscribed', 1, (string) get_permalink( $account_id ) ) : add_query_arg( 'ppaccess_subscribed', 1, home_url( '/' ) ) );
			if ( $is_inline ) {
				return $this->with_login_token(
					array(
						'status'   => 'succeeded',
						'redirect' => $redirect,
						'level_id' => $level->id,
						'upgraded' => true,
					),
					$user_id
				);
			}
			return array(
				'upgraded' => true,
				'redirect' => $redirect,
				'level_id' => $level->id,
			);
		}

		$shipping_postal_code = sanitize_text_field( (string) ( $command['shipping_postal_code'] ?? '' ) );
		$surcharge_price_id   = '';
		if ( '' !== $shipping_postal_code && $this->surcharge->applies( $level, $shipping_postal_code ) ) {
			$surcharge_price_id = $this->surcharge->surcharge_stripe_price_id( $level );
		}

		$stripe_coupon_id = '';
		if ( is_array( $coupon ) ) {
			try {
				$stripe_coupon_id = $this->subscriptions->stripe_coupon_id_for( $coupon, $level );
			} catch ( \RuntimeException $e ) {
				throw new OperationException( 'ppaccess_coupon_stripe_failed', $e->getMessage(), 502, array(), $e );
			}
		}

		// The level being left decides; listeners need it too (an add-on the new
		// plan includes ends now with credit only on a prorated change).
		$billing_mode = PlanChangeBilling::for_change( $this->settings, $subscriber ? $this->levels->find( $subscriber->level_id() ) : null );
		$updated      = $this->stripe->update_subscription_items( $sub_id, (string) $level->stripe_price_id, $surcharge_price_id, $level->id, $stripe_coupon_id, null === $coupon, billing_mode: $billing_mode );
		if ( empty( $updated['id'] ) ) {
			throw new OperationException(
				'ppaccess_upgrade_failed',
				$this->stripe_error_message( $updated, __( 'Could not switch plans. Please contact support.', 'paywallproject' ) ),
				502
			);
		}

		// Update local records — same subscription, new level + period end.
		$new_expires = SubscriptionPeriod::end( $updated );
		if ( $new_expires > 0 ) {
			update_user_meta( $user_id, Subscriber::META_EXPIRES, $new_expires );
		}

		$subscriber = Subscriber::for_user( $user_id );
		if ( $subscriber ) {
			$subscriber->set_status( Subscriber::STATUS_ACTIVE, 'self_service' );
			// Last, so plan-changed listeners see the new period and status.
			$subscriber->switch_level( $level->id, 'self_service' );
		}

		do_action( 'ppaccess_subscriber_level_changed', $user_id, $level->id, $billing_mode );

		// Determine where to send the user after the upgrade.
		$source_post_id = (int) ( $command['source_post_id'] ?? 0 );
		if ( $source_post_id <= 0 && '' !== \PaywallProjectAccess\Support\Request::cookie( 'ppaccess_nag_loc' ) ) {
			$source_post_id = absint( \PaywallProjectAccess\Support\Request::cookie( 'ppaccess_nag_loc' ) );
		}
		$account_id = (int) $this->settings->get( 'page_for_account', 0 );
		if ( $source_post_id > 0 ) {
			$redirect = add_query_arg( 'ppaccess_subscribed', 1, (string) get_permalink( $source_post_id ) );
		} elseif ( $account_id ) {
			$redirect = add_query_arg( 'ppaccess_subscribed', 1, (string) get_permalink( $account_id ) );
		} else {
			$redirect = add_query_arg( 'ppaccess_subscribed', 1, home_url( '/' ) );
		}

		// For inline checkout, return a response that the JavaScript can handle.
		// The inline flow expects 'status' and 'redirect' fields.
		if ( $is_inline ) {
			return $this->with_login_token(
				array(
					'status'   => 'succeeded',
					'redirect' => $redirect,
					'level_id' => $level->id,
					'upgraded' => true,
				),
				$user_id
			);
		}

		return array(
			'upgraded' => true,
			'redirect' => $redirect,
			'level_id' => $level->id,
		);
	}

	/**
	 * Create an inline Stripe payment intent or subscription for checkout.
	 *
	 * @param array<string,mixed> $command Checkout command payload.
	 * @return array<string,mixed> Response with status and payment intent info.
	 * @throws OperationException When payment intent cannot be created.
	 */
	public function create_inline_intent( array $command ): array {
		$this->created_user_id = 0;
		$this->assert_checkout_allowed( get_current_user_id() );
		$raw_pm = sanitize_text_field( (string) ( $command['payment_method'] ?? '' ) );
		if ( AuthorizeNetGateway::ID === GatewayResolver::active_id_from_settings( $this->settings )
			|| null !== AuthorizeNetGateway::parse_opaque_token( $raw_pm )
		) {
			return $this->create_authorizenet_inline_intent( $command );
		}
		if ( ! $this->stripe->is_configured() ) {
			throw new OperationException( 'ppaccess_stripe_unconfigured', __( 'Stripe is not configured.', 'paywallproject' ), 503 );
		}

		$level = $this->level_from_slug( (string) ( $command['level'] ?? '' ) );
		if ( $level->addon ) {
			return $this->addon_inline_intent( $level, $command );
		}
		$coupon_code = sanitize_text_field( (string) ( $command['coupon'] ?? '' ) );
		$coupon      = $this->coupon_for_level( $coupon_code, $level );
		// Before any Stripe call, so a refused reader leaves nothing behind.
		$this->assert_postal_code_eligible( $level, (string) ( $command['shipping_postal_code'] ?? '' ) );
		$payment_method = sanitize_text_field( (string) ( $command['payment_method'] ?? '' ) );
		if ( '' === $payment_method ) {
			throw new OperationException( 'ppaccess_missing_payment_method', __( 'Missing payment method.', 'paywallproject' ), 400 );
		}

		$level          = $this->ensure_stripe_price( $level );
		$profile        = $this->profile_from_command( $command );
		$address        = $this->address_from_command( $command );
		$form_fields    = (array) $level->form_fields;
		$has_address    = FormFields::is_visible( $form_fields, 'address' ) && '' !== trim( implode( '', $address ) );
		$shipping       = $this->shipping_from_command( $command, $form_fields );
		$has_shipping   = FormFields::is_visible( $form_fields, 'shipping' ) && '' !== trim( implode( '', $shipping ) );
		$missing_fields = $this->required_field_violations( $form_fields, $profile, $address, $shipping );
		if ( ! empty( $missing_fields ) ) {
			throw new OperationException(
				'ppaccess_missing_required',
				__( 'Please fill in all required fields.', 'paywallproject' ),
				400,
				array( 'fields' => $missing_fields )
			);
		}

		$this->assert_not_already_subscribed( get_current_user_id(), $level );
		$user_id          = $this->current_or_new_inline_user( $profile, $level );
		$email            = $this->email_for_user( $user_id, $profile['email'] );
		$source_post_id   = (int) ( $command['source_post_id'] ?? 0 );
		$card_postal_code = sanitize_text_field( (string) ( $command['card_postal_code'] ?? '' ) );
		// The profile and the Stripe customer are written only once the cancel
		// below has either happened or been skipped, so an audit failure there
		// really does leave nothing changed.
		$sync_customer = function () use ( $user_id, $email, $profile, $address, $has_address, $shipping, $has_shipping, $card_postal_code, $payment_method ): string {
			$customer_id = $this->sync_customer( $user_id, $email, $profile, $address, $has_address, $shipping, $has_shipping, $card_postal_code );
			$this->attach_payment_method( $customer_id, $payment_method );
			return $customer_id;
		};

		// If the user already has an active recurring subscription, either
		// update it in-place (recurring-to-recurring, no trial on either side) or
		// cancel immediately (trial level, current trialing, non-recurring, past_due).
		if ( $user_id > 0 ) {
			$subscriber = Subscriber::for_user( $user_id );
			if ( $subscriber && UpgradePathResolver::is_upgrade_candidate( $subscriber->subscription_id(), $subscriber->status() ) ) {
				$stripe_sub = $this->stripe->retrieve_subscription( $subscriber->subscription_id() );
				$path       = UpgradePathResolver::resolve( $level, $subscriber->status(), $subscriber->subscription_id(), $stripe_sub, time() );
				if ( UpgradePathResolver::IN_PLACE_UPGRADE === $path ) {
					$sync_customer();
					return $this->upgrade_existing_subscription( $user_id, $subscriber->subscription_id(), $level, $command, true, $coupon );
				}
				// Custom (pay-what-you-want) recurring uses an inline price_data
				// item, so there is no fixed price to prorate against — start a
				// fresh subscription instead of an in-place upgrade. The old one
				// ends once the new one is paid for.
				$this->subscriptions->defer_replacement( $user_id, $subscriber->subscription_id(), $level->id );
			}
		}
		$customer_id = $sync_customer();

		/** This action is documented in create_redirect_checkout(). */
		do_action(
			'ppaccess_checkout_email_captured',
			$user_id,
			$level->id,
			array(
				'path'       => 'inline',
				'coupon'     => $coupon ? $coupon_code : '',
				'session_id' => '',
				'return_url' => (string) ( $command['return_url'] ?? '' ),
			)
		);

		$this->analytics->subscribe_intent(
			$user_id,
			$level->id,
			array(
				'mode'           => 'inline',
				'recurring'      => (bool) $level->recurring,
				'source_post_id' => $source_post_id,
			)
		);

		$custom_amount = isset( $command['custom_amount'] ) && '' !== $command['custom_amount']
			? (float) $command['custom_amount']
			: null;

		if ( ! $level->recurring ) {
			return $this->create_one_time_intent( $user_id, $level, $coupon, $customer_id, $payment_method, $source_post_id, $card_postal_code, $custom_amount );
		}

		$shipping_postal_code = sanitize_text_field( (string) ( $command['shipping_postal_code'] ?? '' ) );
		return $this->create_recurring_subscription( $user_id, $level, $coupon, $customer_id, $payment_method, $source_post_id, $shipping_postal_code, $custom_amount );
	}

	/**
	 * Process an inline checkout through Authorize.net (Accept.js + CIM + ARB).
	 *
	 * @param array<string,mixed> $command Checkout command payload.
	 * @return array<string,mixed>
	 * @throws OperationException When validation fails or Authorize.net declines.
	 */
	private function create_authorizenet_inline_intent( array $command ): array {
		$gateway = $this->authorizenet();
		if ( ! $gateway->is_configured() ) {
			throw new OperationException( 'ppaccess_authorizenet_unconfigured', __( 'Authorize.net is not configured.', 'paywallproject' ), 503 );
		}

		$level = $this->level_from_slug( (string) ( $command['level'] ?? '' ) );
		if ( $level->recurring ) {
			// Throws before any card is charged when ARB cannot bill this cadence.
			AuthorizeNetGateway::arb_interval_for_level( $level );
		}
		if ( $level->addon ) {
			return $this->addon_authorizenet_inline_intent( $level, $command );
		}

		$coupon_code = sanitize_text_field( (string) ( $command['coupon'] ?? '' ) );
		$coupon      = $this->coupon_for_level( $coupon_code, $level );
		$this->assert_postal_code_eligible( $level, (string) ( $command['shipping_postal_code'] ?? '' ) );

		$payment_method = sanitize_text_field( (string) ( $command['payment_method'] ?? '' ) );
		$opaque         = AuthorizeNetGateway::parse_opaque_token( $payment_method );
		if ( null === $opaque ) {
			throw new OperationException( 'ppaccess_missing_payment_method', __( 'Missing payment method.', 'paywallproject' ), 400 );
		}

		$profile        = $this->profile_from_command( $command );
		$address        = $this->address_from_command( $command );
		$form_fields    = (array) $level->form_fields;
		$has_address    = FormFields::is_visible( $form_fields, 'address' ) && '' !== trim( implode( '', $address ) );
		$shipping       = $this->shipping_from_command( $command, $form_fields );
		$has_shipping   = FormFields::is_visible( $form_fields, 'shipping' ) && '' !== trim( implode( '', $shipping ) );
		$missing_fields = $this->required_field_violations( $form_fields, $profile, $address, $shipping );
		if ( ! empty( $missing_fields ) ) {
			throw new OperationException(
				'ppaccess_missing_required',
				__( 'Please fill in all required fields.', 'paywallproject' ),
				400,
				array( 'fields' => $missing_fields )
			);
		}

		$this->assert_not_already_subscribed( get_current_user_id(), $level );
		$user_id        = $this->current_or_new_inline_user( $profile, $level );
		$email          = $this->email_for_user( $user_id, $profile['email'] );
		$source_post_id = (int) ( $command['source_post_id'] ?? 0 );

		if ( $has_address ) {
			update_user_meta( $user_id, '_ppaccess_address', array_filter( $address ) );
		}
		if ( $has_shipping ) {
			update_user_meta( $user_id, '_ppaccess_shipping_address', array_filter( $shipping ) );
		}

		$bill_to = array_merge(
			array(
				'first_name' => $profile['first_name'] ?? '',
				'last_name'  => $profile['last_name'] ?? '',
				'company'    => $profile['company'] ?? '',
				'phone'      => $profile['phone'] ?? '',
			),
			$address
		);
		if ( empty( $bill_to['postal_code'] ) && ! empty( $command['card_postal_code'] ) ) {
			$bill_to['postal_code'] = sanitize_text_field( (string) $command['card_postal_code'] );
		}

		list( $customer_profile_id, $payment_profile_id ) = $this->ensure_authorizenet_profile(
			$user_id,
			$email,
			$opaque['data_descriptor'],
			$opaque['data_value'],
			$bill_to
		);

		do_action(
			'ppaccess_checkout_email_captured',
			$user_id,
			$level->id,
			array(
				'path'       => 'inline',
				'coupon'     => $coupon ? $coupon_code : '',
				'session_id' => '',
				'return_url' => (string) ( $command['return_url'] ?? '' ),
			)
		);

		$this->analytics->subscribe_intent(
			$user_id,
			$level->id,
			array(
				'mode'           => 'inline',
				'gateway'        => AuthorizeNetGateway::ID,
				'recurring'      => (bool) $level->recurring,
				'source_post_id' => $source_post_id,
			)
		);

		$custom_amount = isset( $command['custom_amount'] ) && '' !== $command['custom_amount']
			? (float) $command['custom_amount']
			: null;
		$base_cents    = $level->custom_amount_active()
			? $level->resolve_amount_cents( $custom_amount )
			: (int) round( (float) $level->price * 100 );

		$surcharge_cents      = 0;
		$shipping_postal_code = sanitize_text_field( (string) ( $command['shipping_postal_code'] ?? '' ) );
		if ( $level->surcharge_enabled && $level->surcharge_amount_cents > 0 && '' !== $shipping_postal_code ) {
			if ( empty( $level->surcharge_postal_codes ) || in_array( $shipping_postal_code, $level->surcharge_postal_codes, true ) ) {
				$surcharge_cents = (int) $level->surcharge_amount_cents;
			}
		}

		$discounted_cents = is_array( $coupon )
			? $this->subscriptions->discounted_amount_cents( $coupon, $base_cents, $level->currency )
			: $base_cents;
		$upfront_cents    = max( 0, $discounted_cents + $surcharge_cents );
		$recurring_cents  = max( 0, ( ( is_array( $coupon ) && 'forever' === (string) ( $coupon['duration'] ?? '' ) ) ? $discounted_cents : $base_cents ) + $surcharge_cents );

		$currency    = strtoupper( (string) $level->currency );
		$old_sub     = Subscriber::for_user( $user_id );
		$old_gw      = $old_sub ? $old_sub->gateway() : '';
		$old_sub_id  = $old_sub ? $old_sub->subscription_id() : '';
		$tx_id       = '';
		$sub_id      = '';
		$expires     = null;
		$is_trialing = false;
		$charged_amt = 0.0;

		if ( ! $level->recurring ) {
			if ( $upfront_cents > 0 ) {
				$charge = $gateway->charge_profile(
					$upfront_cents,
					$currency,
					$customer_profile_id,
					$payment_profile_id,
					array(
						'ref_id'         => 'PP-U' . $user_id . '-L' . $level->id,
						'invoice_number' => 'PP-' . $user_id . '-' . time(),
						'description'    => sprintf( '%s - %s', get_bloginfo( 'name' ), $level->name ),
						'customer_id'    => (string) $user_id,
						'email'          => $email,
						'ship_to'        => $has_shipping ? $shipping : array(),
					)
				);
				AuthorizeNetGateway::assert_ok( $charge, __( 'Your card was declined.', 'paywallproject' ), 402 );
				$tx_id       = (string) $charge['id'];
				$charged_amt = (float) $upfront_cents / 100;
			}

			if ( (int) $level->interval_count > 0 ) {
				$base    = ( $old_sub && $old_sub->expires_at() > time() ) ? $old_sub->expires_at() : time();
				$expires = AuthorizeNetGateway::compute_period_end( $level, $base );
			}

			// Cancel any previous recurring subscription (ARB or Stripe) and clear obsolete metadata.
			if ( '' !== $old_sub_id ) {
				$cancel_res = AuthorizeNetGateway::ID === $old_gw
					? $gateway->cancel_subscription( $old_sub_id, false )
					: $this->stripe->cancel_subscription( $old_sub_id, false );
				if ( ! empty( $cancel_res['error'] ) ) {
					$this->analytics->status_changed( $user_id, 'cancel_old_failed', $old_sub_id, 'authorizenet' );
				}
			}

			$this->subscriptions->activate( $user_id, $level->id, is_int( $expires ) && $expires > 0 ? $expires : null, null, $customer_profile_id, AuthorizeNetGateway::ID );
			delete_user_meta( $user_id, Subscriber::META_SUBSCRIPTION );
			if ( null === $expires ) {
				delete_user_meta( $user_id, Subscriber::META_EXPIRES );
			}
			update_user_meta( $user_id, '_ppaccess_payment_type', 'one_time' );
		} else {
			$is_paid_delay = 'paid_delay' === $level->trial_type && (int) $level->trial_period_count > 0;
			$is_free_trial = ! $is_paid_delay && (int) $level->trial_days > 0;

			if ( $is_paid_delay ) {
				$trial_cents = max( 0, (int) round( (float) $level->trial_amount * 100 ) );
				if ( is_array( $coupon ) ) {
					$trial_cents = $this->subscriptions->discounted_amount_cents( $coupon, $trial_cents, $level->currency );
				}
				if ( $trial_cents > 0 ) {
					$charge = $gateway->charge_profile(
						$trial_cents,
						$currency,
						$customer_profile_id,
						$payment_profile_id,
						array(
							'ref_id'         => 'PP-T' . $user_id . '-L' . $level->id,
							'invoice_number' => 'PP-' . $user_id . '-' . time(),
							'description'    => sprintf( '%s - %s (Intro)', get_bloginfo( 'name' ), $level->name ),
							'customer_id'    => (string) $user_id,
							'email'          => $email,
						)
					);
					AuthorizeNetGateway::assert_ok( $charge, __( 'Your card was declined.', 'paywallproject' ), 402 );
					$tx_id       = (string) $charge['id'];
					$charged_amt = (float) $trial_cents / 100;
				}
				$trial_end   = strtotime( '+' . (int) $level->trial_period_count . ' ' . $level->trial_period_unit );
				$expires     = false !== $trial_end ? $trial_end : AuthorizeNetGateway::compute_period_end( $level );
				$is_trialing = true;
			} elseif ( $is_free_trial ) {
				$trial_end   = strtotime( '+' . (int) $level->trial_days . ' days' );
				$expires     = false !== $trial_end ? $trial_end : ( time() + (int) $level->trial_days * DAY_IN_SECONDS );
				$is_trialing = true;
			} else {
				// Standard recurring: charge the first period immediately for instant card verification,
				// then schedule ARB starting at the next billing cycle.
				$switch_credit = $this->authorizenet_switch_credit_cents( $user_id, $level );
				$full_upfront  = $upfront_cents;
				$upfront_cents = max( 0, $upfront_cents - $switch_credit );
				if ( $upfront_cents > 0 ) {
					$charge = $gateway->charge_profile(
						$upfront_cents,
						$currency,
						$customer_profile_id,
						$payment_profile_id,
						array(
							'ref_id'         => 'PP-U' . $user_id . '-L' . $level->id,
							'invoice_number' => 'PP-' . $user_id . '-' . time(),
							'description'    => sprintf( '%s - %s', get_bloginfo( 'name' ), $level->name ),
							'customer_id'    => (string) $user_id,
							'email'          => $email,
							'ship_to'        => $has_shipping ? $shipping : array(),
						)
					);
					AuthorizeNetGateway::assert_ok( $charge, __( 'Your card was declined.', 'paywallproject' ), 402 );
					$tx_id       = (string) $charge['id'];
					$charged_amt = (float) $upfront_cents / 100;
				}
				$expires = AuthorizeNetGateway::compute_period_end( $level );
				// Credit larger than the first payment becomes extra time on the new plan.
				$leftover = $switch_credit - $full_upfront;
				if ( $leftover > 0 && $full_upfront > 0 ) {
					$period   = max( 1, $expires - time() );
					$expires += (int) floor( $period * $leftover / $full_upfront );
				}
			}

			$coupon_duration = is_array( $coupon ) ? (string) ( $coupon['duration'] ?? '' ) : '';
			$is_free_forever = 'forever' === $coupon_duration && 0 === $recurring_cents;

			if ( $is_free_forever ) {
				$expires = null;
			} else {
				$interval  = AuthorizeNetGateway::arb_interval_for_level( $level );
				$arb_start = $expires > time() ? $expires : ( time() + DAY_IN_SECONDS );
				$arb_terms = ArbSchedule::for_checkout(
					is_array( $coupon ) ? $coupon : null,
					$base_cents + $surcharge_cents,
					$discounted_cents + $surcharge_cents,
					$is_paid_delay ? (float) $level->trial_amount > 0 : ! $is_free_trial,
					time(),
					$arb_start,
					$interval
				);
				$arb_args  = ArbSchedule::apply(
					array(
						'name'            => $level->name,
						'interval_length' => $interval['length'],
						'interval_unit'   => $interval['unit'],
						'start_date'      => gmdate( 'Y-m-d', $arb_start ),
						'invoice_number'  => 'PP-' . $user_id . '-' . $level->id,
						'description'     => sprintf( '%s - %s', get_bloginfo( 'name' ), $level->name ),
						'ref_id'          => 'ARB-U' . $user_id . '-L' . $level->id,
					),
					$arb_terms
				);
				$arb       = $gateway->create_subscription( $customer_profile_id, $payment_profile_id, $arb_args );
				if ( ! empty( $arb['error'] ) || empty( $arb['id'] ) ) {
					// Reverse the initial capture; if reversal fails, record the capture so staff can reconcile/refund.
					if ( '' !== $tx_id ) {
						$reversed = $gateway->void_transaction( $tx_id );
						if ( ! empty( $reversed['error'] ) ) {
							$reversed = $gateway->refund_transaction( $tx_id, (int) round( $charged_amt * 100 ), '', true );
						}
						if ( ! empty( $reversed['error'] ) ) {
							$this->transactions->record(
								array(
									'user_id'        => $user_id,
									'level_id'       => $level->id,
									'gateway'        => AuthorizeNetGateway::ID,
									'gateway_txn_id' => $tx_id,
									'amount'         => $charged_amt,
									'currency'       => $currency,
									'status'         => 'succeeded',
									'metadata'       => array(
										'source'          => 'arb_setup_failed',
										'reversal_failed' => true,
										'gateway'         => AuthorizeNetGateway::ID,
									),
								)
							);
						}
					}
					AuthorizeNetGateway::assert_ok( $arb, __( 'Could not start recurring billing with Authorize.net.', 'paywallproject' ), 502 );
				}
				$sub_id = (string) $arb['id'];
				ArbSchedule::save( $user_id, $arb_terms );
			}

			if ( '' !== $old_sub_id && $old_sub_id !== $sub_id ) {
				$cancel_res = AuthorizeNetGateway::ID === $old_gw
					? $gateway->cancel_subscription( $old_sub_id, false )
					: $this->stripe->cancel_subscription( $old_sub_id, false );
				if ( ! empty( $cancel_res['error'] ) ) {
					$this->analytics->status_changed( $user_id, 'cancel_old_failed', $old_sub_id, 'authorizenet' );
				}
			}

			$this->subscriptions->activate( $user_id, $level->id, is_int( $expires ) && $expires > 0 ? $expires : null, '' !== $sub_id ? $sub_id : null, $customer_profile_id, AuthorizeNetGateway::ID );
			if ( '' === $sub_id ) {
				delete_user_meta( $user_id, Subscriber::META_SUBSCRIPTION );
			}
			if ( null === $expires ) {
				delete_user_meta( $user_id, Subscriber::META_EXPIRES );
			}
			if ( $is_trialing ) {
				$sub_obj = Subscriber::for_user( $user_id );
				if ( $sub_obj ) {
					$sub_obj->set_status( Subscriber::STATUS_TRIALING, 'gateway' );
				}
			}
		}

		$metadata = array(
			'source'  => $level->recurring ? 'subscription' : 'one_time',
			'gateway' => AuthorizeNetGateway::ID,
		);
		if ( '' !== $sub_id ) {
			$metadata['subscription_id'] = $sub_id;
		}
		if ( $source_post_id > 0 ) {
			$metadata['source_post_id'] = $source_post_id;
		}
		if ( is_array( $coupon ) ) {
			$metadata['coupon_id']   = (int) $coupon['id'];
			$metadata['coupon_code'] = (string) $coupon['code'];
		}

		$this->transactions->record(
			array(
				'user_id'        => $user_id,
				'level_id'       => $level->id,
				'gateway'        => AuthorizeNetGateway::ID,
				'gateway_txn_id' => '' !== $tx_id ? $tx_id : null,
				'amount'         => $charged_amt,
				'currency'       => $currency,
				'status'         => 'succeeded',
				'metadata'       => $metadata,
			)
		);

		if ( is_array( $coupon ) ) {
			$this->subscriptions->increment_coupon_redemption_from_metadata( $metadata );
		}

		do_action(
			'ppaccess_subscription_activated',
			$user_id,
			$level->id,
			array(
				'id'      => $sub_id,
				'gateway' => AuthorizeNetGateway::ID,
			)
		);
		$this->analytics->subscription_activated(
			$user_id,
			$level->id,
			array(
				'source'               => 'inline_authorizenet',
				'gateway'              => AuthorizeNetGateway::ID,
				'subscription_id'      => $sub_id,
				'transaction_recorded' => true,
				'source_post_id'       => $source_post_id,
			)
		);

		return $this->with_login_token(
			array(
				'status'          => 'succeeded',
				'gateway'         => AuthorizeNetGateway::ID,
				'subscription_id' => $sub_id,
				'transaction_id'  => $tx_id,
			),
			$user_id
		);
	}

	/**
	 * Credit, in cents, for the unused part of the reader's current Authorize.net plan.
	 *
	 * Authorize.net has no customer balance or proration, so a plan change is a new
	 * checkout that cancels the old ARB subscription at once. Without this credit the
	 * reader would pay twice for the time left on the old plan. Only standard
	 * recurring targets take it: a level with a trial starts over, as on Stripe.
	 *
	 * @param int   $user_id   Reader.
	 * @param Level $new_level Level being bought.
	 * @return int
	 */
	public function authorizenet_switch_credit_cents( int $user_id, Level $new_level ): int {
		if ( $user_id <= 0 || ! $new_level->recurring || $new_level->addon || UpgradePathResolver::level_has_trial( $new_level ) ) {
			return 0;
		}
		$subscriber = Subscriber::for_user( $user_id );
		if ( ! $subscriber || AuthorizeNetGateway::ID !== $subscriber->gateway() || $subscriber->level_id() === $new_level->id ) {
			return 0;
		}
		if ( ! in_array( $subscriber->status(), array( Subscriber::STATUS_ACTIVE, Subscriber::STATUS_PENDING_CANCEL ), true ) ) {
			return 0;
		}
		$old_level = $this->levels->find( $subscriber->level_id() );
		$now       = time();
		$ends      = (int) $subscriber->expires_at();
		if ( ! $old_level || $ends <= $now || (int) $old_level->interval_count < 1 ) {
			return 0;
		}
		$unit   = array(
			'day'   => 'days',
			'week'  => 'weeks',
			'month' => 'months',
			'year'  => 'years',
		)[ strtolower( (string) $old_level->interval ) ] ?? 'months';
		$starts = strtotime( '-' . (int) $old_level->interval_count . ' ' . $unit, $ends );
		if ( false === $starts || $starts >= $ends ) {
			return 0;
		}

		// What the reader paid for this period: the saved ARB amount (discounted
		// while a coupon window covered the period), else the list price.
		$stored = $old_level->recurring ? ArbSchedule::stored( $user_id ) : array();
		$paid   = isset( $stored['amount_cents'] ) ? (int) $stored['amount_cents'] : (int) round( (float) $old_level->price * 100 );
		if ( ! empty( $stored['discount_ends_at'] ) && (int) $stored['discount_ends_at'] > $starts ) {
			$paid = (int) ( $stored['discount_amount_cents'] ?? $paid );
		}
		if ( $paid <= 0 ) {
			return 0;
		}

		$remaining = min( $ends - $now, $ends - $starts );
		return (int) floor( $paid * $remaining / ( $ends - $starts ) );
	}

	/**
	 * Ensure an Authorize.net CIM customer profile and payment profile exist for a user.
	 *
	 * @param int                 $user_id         WordPress user ID.
	 * @param string              $email           Customer email.
	 * @param string              $data_descriptor Accept.js dataDescriptor.
	 * @param string              $data_value      Accept.js dataValue.
	 * @param array<string,mixed> $bill_to         Billing address fields.
	 * @return array{0:string,1:string} `[customer_profile_id, payment_profile_id]`.
	 * @throws OperationException When profile creation fails.
	 */
	private function ensure_authorizenet_profile( int $user_id, string $email, string $data_descriptor, string $data_value, array $bill_to ): array {
		$gateway          = $this->authorizenet();
		$existing_gateway = (string) get_user_meta( $user_id, Subscriber::META_PAYMENT_GATEWAY, true );
		$existing_cust    = AuthorizeNetGateway::ID === $existing_gateway
			? (string) get_user_meta( $user_id, Subscriber::META_CUSTOMER_ID, true )
			: '';

		if ( '' !== $existing_cust && ctype_digit( $existing_cust ) ) {
			$added = $gateway->create_customer_payment_profile( $existing_cust, $data_descriptor, $data_value, $bill_to, true );
			if ( empty( $added['error'] ) && ! empty( $added['payment_profile_id'] ) ) {
				update_user_meta( $user_id, AuthorizeNetGateway::META_PAYMENT_PROFILE_ID, (string) $added['payment_profile_id'] );
				return array( $existing_cust, (string) $added['payment_profile_id'] );
			}
		}

		$created = $gateway->create_customer_profile( $email, 'user_' . $user_id, $data_descriptor, $data_value, $bill_to );
		AuthorizeNetGateway::assert_ok( $created, __( 'Could not save payment details with Authorize.net.', 'paywallproject' ), 502 );

		$customer_profile_id = (string) $created['customer_profile_id'];
		$payment_profile_id  = (string) $created['payment_profile_id'];
		update_user_meta( $user_id, Subscriber::META_CUSTOMER_ID, $customer_profile_id );
		update_user_meta( $user_id, AuthorizeNetGateway::META_PAYMENT_PROFILE_ID, $payment_profile_id );

		return array( $customer_profile_id, $payment_profile_id );
	}

	/**
	 * Purchase an add-on level via Authorize.net inline Accept.js checkout.
	 *
	 * @param Level               $level   Add-on level.
	 * @param array<string,mixed> $command Checkout command.
	 * @return array<string,mixed>
	 * @throws OperationException When purchase is refused or payment fails.
	 */
	private function addon_authorizenet_inline_intent( Level $level, array $command ): array {
		$user_id = get_current_user_id();
		$refusal = AddOns::purchase_refusal( $user_id, $level );
		if ( null !== $refusal ) {
			throw $refusal;
		}
		$existing_customer = (string) get_user_meta( $user_id, Subscriber::META_CUSTOMER_ID, true );
		if ( str_starts_with( $existing_customer, 'cus_' ) ) {
			throw new OperationException( 'ppaccess_gateway_mismatch', __( 'Your subscription is managed through Stripe. Please reload the page to update your card.', 'paywallproject' ), 409 );
		}
		$payment_method = sanitize_text_field( (string) ( $command['payment_method'] ?? '' ) );
		$opaque         = AuthorizeNetGateway::parse_opaque_token( $payment_method );
		if ( null === $opaque ) {
			throw new OperationException( 'ppaccess_missing_payment_method', __( 'Missing payment method.', 'paywallproject' ), 400 );
		}
		$email = $this->email_for_user( $user_id, sanitize_email( (string) ( $command['email'] ?? '' ) ) );
		$this->ensure_authorizenet_profile( $user_id, $email, $opaque['data_descriptor'], $opaque['data_value'], array() );
		return $this->buy_addon_authorizenet( $user_id, $level, '' );
	}

	/**
	 * Buy an add-on level for a reader using their Authorize.net CIM profile.
	 *
	 * @param int    $user_id        Reader ID.
	 * @param Level  $level          Add-on level.
	 * @param string $payment_method Optional Accept.js token (or saved profile ID).
	 * @return array<string,mixed>
	 * @throws OperationException When no payment profile exists or Authorize.net declines.
	 */
	private function buy_addon_authorizenet( int $user_id, Level $level, string $payment_method ): array {
		if ( $level->recurring ) {
			// Throws before the card is charged when ARB cannot bill this cadence.
			AuthorizeNetGateway::arb_interval_for_level( $level );
		}
		$gateway             = $this->authorizenet();
		$customer_profile_id = (string) get_user_meta( $user_id, Subscriber::META_CUSTOMER_ID, true );
		$payment_profile_id  = (string) get_user_meta( $user_id, AuthorizeNetGateway::META_PAYMENT_PROFILE_ID, true );

		$opaque = AuthorizeNetGateway::parse_opaque_token( $payment_method );
		if ( ( '' === $customer_profile_id || '' === $payment_profile_id ) && null !== $opaque ) {
			list( $customer_profile_id, $payment_profile_id ) = $this->ensure_authorizenet_profile(
				$user_id,
				$this->email_for_user( $user_id ),
				$opaque['data_descriptor'],
				$opaque['data_value'],
				array()
			);
		}
		if ( '' === $customer_profile_id || '' === $payment_profile_id ) {
			throw new OperationException( 'ppaccess_addon_no_card', __( 'We could not find a payment method on your account. Update it first.', 'paywallproject' ), 409 );
		}

		$amount_cents    = $level->addon_sale()->cents();
		$recurring_cents = (int) round( (float) $level->price * 100 );
		$currency        = strtoupper( (string) $level->currency );
		$tx_id           = '';
		if ( $amount_cents > 0 ) {
			$charge = $gateway->charge_profile(
				$amount_cents,
				$currency,
				$customer_profile_id,
				$payment_profile_id,
				array(
					'ref_id'         => 'ADDON-U' . $user_id . '-L' . $level->id,
					'invoice_number' => 'ADD-' . $user_id . '-' . time(),
					'description'    => sprintf( '%s - Add-on: %s', get_bloginfo( 'name' ), $level->name ),
					'customer_id'    => (string) $user_id,
					'email'          => $this->email_for_user( $user_id ),
				)
			);
			AuthorizeNetGateway::assert_ok( $charge, __( 'Your card was declined.', 'paywallproject' ), 402 );
			$tx_id = (string) $charge['id'];
		}

		$expires = AuthorizeNetGateway::compute_period_end( $level );
		$sub_id  = '';
		if ( $level->recurring && $recurring_cents > 0 ) {
			$interval = AuthorizeNetGateway::arb_interval_for_level( $level );
			$arb      = $gateway->create_subscription(
				$customer_profile_id,
				$payment_profile_id,
				array(
					'name'            => $level->name,
					'amount_cents'    => $recurring_cents,
					'interval_length' => $interval['length'],
					'interval_unit'   => $interval['unit'],
					'start_date'      => gmdate( 'Y-m-d', $expires > time() ? $expires : ( time() + DAY_IN_SECONDS ) ),
					'invoice_number'  => 'ADD-' . $user_id . '-' . $level->id,
					'description'     => sprintf( '%s - Add-on: %s', get_bloginfo( 'name' ), $level->name ),
				)
			);
			if ( ! empty( $arb['error'] ) || empty( $arb['id'] ) ) {
				if ( '' !== $tx_id ) {
					$rev = $gateway->void_transaction( $tx_id );
					if ( ! empty( $rev['error'] ) ) {
						$rev = $gateway->refund_transaction( $tx_id, $amount_cents, '', true );
					}
					if ( ! empty( $rev['error'] ) ) {
						$this->transactions->record(
							array(
								'user_id'        => $user_id,
								'level_id'       => $level->id,
								'gateway'        => AuthorizeNetGateway::ID,
								'gateway_txn_id' => $tx_id,
								'amount'         => (float) $amount_cents / 100,
								'currency'       => $currency,
								'status'         => 'succeeded',
								'metadata'       => array(
									'source'          => 'addon_arb_failed',
									'reversal_failed' => true,
								),
							)
						);
					}
				}
				AuthorizeNetGateway::assert_ok( $arb, __( 'Could not start recurring add-on billing.', 'paywallproject' ), 502 );
			}
			$sub_id = (string) $arb['id'];
		}

		global $wpdb;
		$table    = $wpdb->prefix . \PaywallProjectAccess\Database\TableRegistry::ADDONS;
		$now      = current_time( 'mysql', true );
		$existing = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table lookup.
			$wpdb->prepare( 'SELECT id FROM %i WHERE user_id = %d AND level_id = %d LIMIT 1', $table, $user_id, $level->id )
		);
		if ( ! empty( $existing ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table update.
			$saved = $wpdb->update(
				$table,
				array(
					'subscription_id' => '' !== $sub_id ? $sub_id : null,
					'customer_id'     => $customer_profile_id,
					'status'          => Subscriber::STATUS_ACTIVE,
					'expires_at'      => $expires,
					'updated_at'      => $now,
				),
				array( 'id' => (int) $existing )
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom plugin table write.
			$saved = $wpdb->insert(
				$table,
				array(
					'user_id'         => $user_id,
					'level_id'        => $level->id,
					'subscription_id' => '' !== $sub_id ? $sub_id : null,
					'customer_id'     => $customer_profile_id,
					'status'          => Subscriber::STATUS_ACTIVE,
					'expires_at'      => $expires,
					'created_at'      => $now,
					'updated_at'      => $now,
				)
			);
		}
		if ( false === $saved ) {
			if ( '' !== $sub_id ) {
				$gateway->cancel_subscription( $sub_id, false );
			}
			if ( '' !== $tx_id ) {
				$rev = $gateway->void_transaction( $tx_id );
				if ( ! empty( $rev['error'] ) ) {
					$gateway->refund_transaction( $tx_id, $amount_cents, '', true );
				}
			}
			throw new OperationException( 'ppaccess_addon_save_failed', __( 'Could not activate the add-on. Please contact support.', 'paywallproject' ), 500 );
		}

		$this->transactions->record(
			array(
				'user_id'        => $user_id,
				'level_id'       => $level->id,
				'gateway'        => AuthorizeNetGateway::ID,
				'gateway_txn_id' => '' !== $tx_id ? $tx_id : null,
				'amount'         => (float) $amount_cents / 100,
				'currency'       => $currency,
				'status'         => 'succeeded',
				'metadata'       => array(
					'source'          => 'addon',
					'gateway'         => AuthorizeNetGateway::ID,
					'subscription_id' => $sub_id,
				),
			)
		);

		return array(
			'status'          => 'succeeded',
			'gateway'         => AuthorizeNetGateway::ID,
			'subscription_id' => $sub_id,
			'transaction_id'  => $tx_id,
		);
	}

	/**
	 * Finalize an inline subscription payment after 3DS confirmation.
	 *
	 * The caller must present the FinalizeToken issued when the subscription
	 * was created. Stripe metadata says who owns the subscription; only the
	 * token proves the caller is that browser.
	 *
	 * @param string $subscription_id Stripe subscription ID.
	 * @param string $finalize_token  Token issued by create_inline_intent().
	 * @return array<string,mixed> Response with status and subscription info.
	 * @throws OperationException When subscription cannot be finalized.
	 */
	public function finalize_inline_payment( string $subscription_id, string $finalize_token ): array {
		$subscription_id = sanitize_text_field( $subscription_id );
		if ( '' === $subscription_id ) {
			throw new OperationException( 'ppaccess_missing_id', __( 'Missing subscription id.', 'paywallproject' ), 400 );
		}
		$token_user_id = FinalizeToken::user_for( $finalize_token, $subscription_id );
		if ( ! $token_user_id ) {
			throw new OperationException( 'ppaccess_finalize_forbidden', __( 'This checkout session has expired. Please sign in to see your subscription.', 'paywallproject' ), 403 );
		}

		$subscription = $this->stripe->request(
			'GET',
			'subscriptions/' . rawurlencode( $subscription_id ),
			array( 'expand[0]' => 'latest_invoice.payment_intent' )
		);
		if ( empty( $subscription['id'] ) ) {
			throw new OperationException( 'ppaccess_subscription_not_found', __( 'Subscription not found at Stripe.', 'paywallproject' ), 404 );
		}

		$user_id = (int) ( $subscription['metadata']['user_id'] ?? 0 );
		if ( ! $user_id ) {
			throw new OperationException( 'ppaccess_no_user', __( 'Subscription is not linked to a user.', 'paywallproject' ), 404 );
		}
		if ( $user_id !== $token_user_id ) {
			throw new OperationException( 'ppaccess_finalize_forbidden', __( 'This checkout session has expired. Please sign in to see your subscription.', 'paywallproject' ), 403 );
		}
		$level_id = (int) ( $subscription['metadata']['level_id'] ?? 0 );
		$level    = $level_id ? $this->levels->find( $level_id ) : null;
		if ( ! $level ) {
			throw new OperationException( 'ppaccess_no_level', __( 'Could not match subscription to a level.', 'paywallproject' ), 404 );
		}

		$status = (string) ( $subscription['status'] ?? '' );
		if ( ! in_array( $status, array( 'active', 'trialing' ), true ) ) {
			return array( 'status' => '' !== $status ? $status : 'unknown' );
		}

		if ( AddOns::is_addon_object( $subscription ) ) {
			$this->addons->apply_purchase( $subscription, $level );
			$this->record_addon_subscription_payment( $user_id, $level, $subscription );
			FinalizeToken::consume( $finalize_token );
			return $this->addon_success_response( array( 'subscription_id' => $subscription_id ), $user_id );
		}

		$this->finalize_subscription( $user_id, $level, $subscription, (string) ( $subscription['customer'] ?? '' ) );
		FinalizeToken::consume( $finalize_token );

		return $this->with_login_token(
			array(
				'status'          => 'succeeded',
				'subscription_id' => $subscription_id,
			),
			$user_id
		);
	}

	/**
	 * Hosted checkout for an add-on.
	 *
	 * @param Level  $level       The add-on level.
	 * @param string $coupon_code Coupon the reader entered, or empty.
	 * @return array<string,mixed> Response with redirect URL and session info.
	 * @throws OperationException When the reader cannot buy the add-on, the coupon does not apply, or Stripe refuses.
	 */
	private function addon_redirect_checkout( Level $level, string $coupon_code = '' ): array {
		$user_id = get_current_user_id();
		$refusal = AddOns::purchase_refusal( $user_id, $level );
		if ( null !== $refusal ) {
			throw $refusal;
		}
		$coupon = $this->coupon_for_level( $coupon_code, $level );

		$customer_id = (string) get_user_meta( $user_id, Subscriber::META_CUSTOMER_ID, true );
		if ( '' !== $customer_id ) {
			$this->addons->expire_open_sessions( $user_id, $level->id, $customer_id );
		}
		$referer = wp_get_referer();
		$session = $this->subscriptions->start_checkout(
			$user_id,
			$level->id,
			array(
				'addon'             => true,
				'coupon'            => $coupon,
				'coupon_code'       => $coupon ? $coupon_code : '',
				'success_url'       => $this->addon_success_url(),
				'cancel_url'        => false !== $referer ? $referer : home_url( '/' ),
				'level_form_fields' => (array) $level->form_fields,
			)
		);
		if ( ! empty( $session['error'] ) ) {
			throw new OperationException( 'ppaccess_checkout_error', $this->stripe_error_message( $session, __( 'Could not start checkout.', 'paywallproject' ) ), 502 );
		}
		if ( empty( $session['url'] ) ) {
			throw new OperationException( 'ppaccess_no_checkout_url', __( 'Stripe did not return a checkout URL. Check your Stripe keys in Settings -> Stripe.', 'paywallproject' ), 502 );
		}

		return array(
			'redirect'   => (string) $session['url'],
			'session_id' => (string) ( $session['id'] ?? '' ),
			'level_id'   => $level->id,
		);
	}

	/**
	 * Inline checkout for an add-on.
	 *
	 * @param Level               $level   The add-on level.
	 * @param array<string,mixed> $command Checkout command payload.
	 * @return array<string,mixed> Response with status and intent details.
	 * @throws OperationException When the reader cannot buy the add-on or Stripe refuses.
	 */
	private function addon_inline_intent( Level $level, array $command ): array {
		$user_id = get_current_user_id();
		$refusal = AddOns::purchase_refusal( $user_id, $level );
		if ( null !== $refusal ) {
			throw $refusal;
		}
		$payment_method = sanitize_text_field( (string) ( $command['payment_method'] ?? '' ) );
		if ( '' === $payment_method ) {
			throw new OperationException( 'ppaccess_missing_payment_method', __( 'Missing payment method.', 'paywallproject' ), 400 );
		}

		$coupon      = $this->coupon_for_level( sanitize_text_field( (string) ( $command['coupon'] ?? '' ) ), $level );
		$level       = $this->ensure_stripe_price( $level );
		$customer_id = $this->addon_customer_id( $user_id, $level, $command );
		$this->attach_payment_method( $customer_id, $payment_method );

		if ( ! $level->recurring ) {
			return $this->create_addon_payment( $user_id, $level, $customer_id, $payment_method, sanitize_text_field( (string) ( $command['card_postal_code'] ?? '' ) ), $coupon );
		}
		return $this->create_addon_subscription( $user_id, $level, $customer_id, $payment_method, $coupon );
	}

	/**
	 * Buy an add-on level for a reader who already has a plan and a card on
	 * file. Used when an extra that opens content is bought at checkout,
	 * from My Account, or after a hosted checkout.
	 *
	 * @param int    $user_id        Reader with an active plan.
	 * @param Level  $level          The add-on level.
	 * @param string $payment_method Card to charge.
	 * @return array<string,mixed> Response with status, and client_secret when the bank wants approval.
	 * @throws OperationException When the reader cannot buy it or Stripe refuses.
	 */
	public function buy_addon_for( int $user_id, Level $level, string $payment_method ): array {
		$refusal = AddOns::purchase_refusal( $user_id, $level );
		if ( null !== $refusal ) {
			throw $refusal;
		}
		$subscriber  = Subscriber::for_user( $user_id );
		$customer_id = (string) get_user_meta( $user_id, Subscriber::META_CUSTOMER_ID, true );
		$has_opaque  = null !== AuthorizeNetGateway::parse_opaque_token( $payment_method );
		if ( str_starts_with( $customer_id, 'cus_' ) && $has_opaque ) {
			throw new OperationException( 'ppaccess_gateway_mismatch', __( 'Your subscription is managed through Stripe. Please reload the page to update your card.', 'paywallproject' ), 409 );
		}
		$is_anet_sub = ( $subscriber && AuthorizeNetGateway::ID === $subscriber->gateway() )
			|| ( ! str_starts_with( $customer_id, 'cus_' ) && $has_opaque );
		if ( $is_anet_sub ) {
			return $this->buy_addon_authorizenet( $user_id, $level, $payment_method );
		}
		if ( '' === $customer_id || '' === $payment_method ) {
			throw new OperationException( 'ppaccess_addon_no_card', __( 'We could not find a payment method on your account. Update it first.', 'paywallproject' ), 409 );
		}
		$level = $this->ensure_stripe_price( $level );
		// Bought from the add-on list: the level's add-on sale applies.
		return $level->recurring
			? $this->create_addon_subscription( $user_id, $level, $customer_id, $payment_method, null, true )
			: $this->create_addon_payment( $user_id, $level, $customer_id, $payment_method, '', null, true );
	}

	/**
	 * The Stripe customer an add-on is bought on: the reader's stored one, or
	 * a new one when the reader has none yet.
	 *
	 * @param int                 $user_id Reader.
	 * @param Level               $level   The add-on level.
	 * @param array<string,mixed> $command Checkout command payload.
	 * @return string Stripe customer ID.
	 * @throws OperationException When a Stripe customer cannot be created.
	 */
	private function addon_customer_id( int $user_id, Level $level, array $command ): string {
		$customer_id = (string) get_user_meta( $user_id, Subscriber::META_CUSTOMER_ID, true );
		if ( '' !== $customer_id ) {
			return $customer_id;
		}
		$profile      = $this->profile_from_command( $command );
		$address      = $this->address_from_command( $command );
		$form_fields  = (array) $level->form_fields;
		$has_address  = FormFields::is_visible( $form_fields, 'address' ) && '' !== trim( implode( '', $address ) );
		$shipping     = $this->shipping_from_command( $command, $form_fields );
		$has_shipping = FormFields::is_visible( $form_fields, 'shipping' ) && '' !== trim( implode( '', $shipping ) );
		return $this->sync_customer(
			$user_id,
			$this->email_for_user( $user_id, $profile['email'] ),
			$profile,
			$address,
			$has_address,
			$shipping,
			$has_shipping,
			sanitize_text_field( (string) ( $command['card_postal_code'] ?? '' ) )
		);
	}

	/**
	 * Create the add-on's own Stripe subscription.
	 *
	 * @param int                      $user_id        Reader.
	 * @param Level                    $level          The add-on level.
	 * @param string                   $customer_id    Stripe customer ID.
	 * @param string                   $payment_method Stripe payment method ID.
	 * @param array<string,mixed>|null $coupon         Validated coupon, or null.
	 * @param bool                     $saved          The payment method is already saved (My Account): charge it now
	 *                                                 rather than leave the first payment for the browser to confirm.
	 * @return array<string,mixed> Response with status and subscription details.
	 * @throws OperationException When the Stripe subscription cannot be created.
	 */
	private function create_addon_subscription( int $user_id, Level $level, string $customer_id, string $payment_method, ?array $coupon = null, bool $saved = false ): array {
		$body = array(
			'customer'               => $customer_id,
			'default_payment_method' => $payment_method,
			'payment_behavior'       => $saved ? 'allow_incomplete' : 'default_incomplete',
			'payment_settings[save_default_payment_method]' => 'on_subscription',
			'expand[0]'              => 'latest_invoice.payment_intent',
			'expand[1]'              => 'pending_setup_intent',
			'items[0][price]'        => $level->stripe_price_id,
		) + $this->addon_metadata_fields( $user_id, $level );
		if ( $level->trial_days > 0 ) {
			$body['trial_period_days'] = $level->trial_days;
		}
		if ( $this->level_is_taxable( $level ) ) {
			$body['automatic_tax[enabled]'] = 'true';
		}
		if ( $saved && ! is_array( $coupon ) ) {
			// From the add-on list: a running add-on sale takes the first payment down.
			$sale_coupon = ( new \PaywallProjectAccess\Extras\SaleCoupons( $this->stripe ) )->for_sale( $level->addon_sale(), 'level-' . $level->id, $level->name );
			if ( '' !== $sale_coupon ) {
				$body['discounts[0][coupon]'] = $sale_coupon;
			}
		}
		if ( is_array( $coupon ) ) {
			try {
				$body['discounts[0][coupon]'] = $this->subscriptions->stripe_coupon_id_for( $coupon, $level );
			} catch ( \RuntimeException $e ) {
				throw new OperationException( 'ppaccess_coupon_stripe_failed', $e->getMessage(), 502, array(), $e );
			}
			$body['metadata[coupon_id]']   = (int) $coupon['id'];
			$body['metadata[coupon_code]'] = (string) $coupon['code'];
		}

		$this->addons->cancel_incomplete_attempts( $user_id, $level->id, $customer_id );
		$subscription = $this->stripe->request( 'POST', 'subscriptions', $body, $this->addon_idempotency_key( $user_id, $level, $payment_method ) );
		if ( ! empty( $subscription['error'] ) ) {
			$this->throw_if_tax_location_error( $subscription );
			throw new OperationException( 'ppaccess_subscription_failed', $this->stripe_error_message( $subscription, __( 'Could not create subscription.', 'paywallproject' ) ), 502 );
		}

		$subscription_id     = (string) ( $subscription['id'] ?? '' );
		$status              = (string) ( $subscription['status'] ?? '' );
		$payment             = $subscription['latest_invoice']['payment_intent'] ?? null;
		$setup_intent        = $subscription['pending_setup_intent'] ?? null;
		$payment_status      = is_array( $payment ) ? (string) ( $payment['status'] ?? '' ) : '';
		$setup_intent_status = is_array( $setup_intent ) ? (string) ( $setup_intent['status'] ?? '' ) : '';
		$live                = in_array( $status, array( 'active', 'trialing' ), true );

		if ( $live && ( '' === $payment_status || 'succeeded' === $payment_status || 'succeeded' === $setup_intent_status ) ) {
			$this->addons->apply_purchase( $subscription, $level );
			$this->record_addon_subscription_payment( $user_id, $level, $subscription );
			return $this->addon_success_response( array( 'subscription_id' => $subscription_id ), $user_id );
		}
		if ( $live && 'processing' === $payment_status ) {
			// A bank debit: Stripe makes the subscription active while it
			// clears. The payment is recorded when invoice.paid arrives.
			$this->addons->apply_purchase( $subscription, $level );
			return $this->addon_success_response(
				array(
					'subscription_id' => $subscription_id,
					'processing'      => true,
				),
				$user_id
			);
		}

		$client_secret = '';
		$intent_type   = 'payment_intent';
		if ( is_array( $payment ) && ! empty( $payment['client_secret'] ) ) {
			$client_secret = (string) $payment['client_secret'];
		} elseif ( is_array( $setup_intent ) && ! empty( $setup_intent['client_secret'] ) ) {
			$client_secret = (string) $setup_intent['client_secret'];
			$intent_type   = 'setup_intent';
		}
		if ( '' === $client_secret ) {
			throw new OperationException( 'ppaccess_no_client_secret', __( 'Stripe did not return a client secret.', 'paywallproject' ), 502 );
		}

		return array(
			'status'          => 'requires_action',
			'client_secret'   => $client_secret,
			'intent_type'     => $intent_type,
			'subscription_id' => $subscription_id,
			'finalize_token'  => FinalizeToken::issue( $subscription_id, $user_id ),
		);
	}

	/**
	 * Charge a one-time add-on. A payment that needs 3-D Secure is finished
	 * by the payment_intent.succeeded webhook, which grants from the marker.
	 *
	 * @param int                      $user_id          Reader.
	 * @param Level                    $level            The add-on level.
	 * @param string                   $customer_id      Stripe customer ID.
	 * @param string                   $payment_method   Stripe payment method ID.
	 * @param string                   $card_postal_code Card billing postal code.
	 * @param array<string,mixed>|null $coupon           Validated coupon, or null.
	 * @param bool                     $from_list        Bought from the add-on list, where the level's add-on sale applies.
	 * @return array<string,mixed> Response with status and intent details.
	 * @throws OperationException When payment cannot be created or processed.
	 */
	private function create_addon_payment( int $user_id, Level $level, string $customer_id, string $payment_method, string $card_postal_code, ?array $coupon = null, bool $from_list = false ): array {
		$amount = $from_list && null === $coupon && $level->addon_sale()->running() ? $level->addon_sale()->cents() : $level->resolve_amount_cents( null );
		if ( is_array( $coupon ) ) {
			try {
				$amount = $this->subscriptions->discounted_amount_cents( $coupon, $amount, (string) $level->currency );
			} catch ( \RuntimeException $e ) {
				throw new OperationException( 'ppaccess_invalid_coupon', $e->getMessage(), 400, array(), $e );
			}
		}
		$body = array(
			'amount'                                     => $amount,
			'currency'                                   => strtolower( (string) $level->currency ),
			'customer'                                   => $customer_id,
			'payment_method'                             => $payment_method,
			'confirm'                                    => 'true',
			'off_session'                                => 'false',
			'description'                                => sprintf( '%s - %s', get_bloginfo( 'name' ), $level->name ),
			'metadata[type]'                             => 'one_time',
			'automatic_payment_methods[enabled]'         => 'true',
			'automatic_payment_methods[allow_redirects]' => 'never',
		) + $this->addon_metadata_fields( $user_id, $level );
		if ( is_array( $coupon ) ) {
			$body['metadata[coupon_id]']   = (int) $coupon['id'];
			$body['metadata[coupon_code]'] = (string) $coupon['code'];
		}
		$body = OneOffTax::apply( $body, $this->one_off_tax_for( $level, $amount, $card_postal_code, $payment_method ) );

		$payment_intent = $this->stripe->request( 'POST', 'payment_intents', $body, $this->addon_idempotency_key( $user_id, $level, $payment_method ) );
		if ( ! empty( $payment_intent['error'] ) ) {
			$this->throw_if_tax_location_error( $payment_intent );
			throw new OperationException( 'ppaccess_payment_failed', $this->stripe_error_message( $payment_intent, __( 'Could not charge card.', 'paywallproject' ) ), 502 );
		}

		$status = (string) ( $payment_intent['status'] ?? '' );
		if ( 'succeeded' === $status ) {
			$this->one_off_tax()->record( $payment_intent );
			$this->addons->apply_one_time( $payment_intent );
			$this->addons->record_payment(
				$user_id,
				$level,
				(string) ( $payment_intent['id'] ?? '' ),
				isset( $payment_intent['amount'] ) ? (float) $payment_intent['amount'] / 100 : (float) $level->price,
				(string) ( $payment_intent['currency'] ?? $level->currency ),
				array(
					'source'         => 'one_time',
					'payment_intent' => (string) ( $payment_intent['id'] ?? '' ),
				),
				(int) ( $payment_intent['metadata']['coupon_id'] ?? 0 )
			);
			return $this->addon_success_response( array( 'payment_intent_id' => (string) ( $payment_intent['id'] ?? '' ) ), $user_id );
		}
		if ( in_array( $status, array( 'requires_action', 'requires_confirmation' ), true ) && ! empty( $payment_intent['client_secret'] ) ) {
			return array(
				'status'            => 'requires_action',
				'client_secret'     => (string) $payment_intent['client_secret'],
				'intent_type'       => 'payment_intent',
				'payment_intent_id' => (string) ( $payment_intent['id'] ?? '' ),
			);
		}
		if ( 'processing' === $status ) {
			// A bank debit: access now, recorded when it clears
			// (payment_intent.succeeded), taken back if it fails.
			$this->addons->apply_one_time( $payment_intent );
			return $this->addon_success_response(
				array(
					'payment_intent_id' => (string) ( $payment_intent['id'] ?? '' ),
					'processing'        => true,
				),
				$user_id
			);
		}

		throw new OperationException( 'ppaccess_payment_failed', __( 'Payment did not complete.', 'paywallproject' ), 502 );
	}

	/**
	 * The metadata every add-on Stripe object carries, as request fields.
	 *
	 * @param int   $user_id Reader.
	 * @param Level $level   The add-on level.
	 * @return array<string,int>
	 */
	private function addon_metadata_fields( int $user_id, Level $level ): array {
		return array(
			'metadata[user_id]'                  => $user_id,
			'metadata[level_id]'                 => $level->id,
			'metadata[' . AddOns::META_KEY . ']' => $level->id,
		);
	}

	/**
	 * Stripe idempotency key per site, reader, add-on and card.
	 *
	 * @param int    $user_id        Reader.
	 * @param Level  $level          The add-on level.
	 * @param string $payment_method Stripe payment method ID.
	 * @return string
	 */
	private function addon_idempotency_key( int $user_id, Level $level, string $payment_method ): string {
		return 'ppaccess-addon-' . md5( home_url() . '|' . $user_id . '|' . $level->id . '|' . $payment_method );
	}

	/**
	 * Record what the first invoice of an add-on subscription charged.
	 *
	 * @param int                 $user_id      Reader.
	 * @param Level               $level        The add-on level.
	 * @param array<string,mixed> $subscription Stripe subscription with latest_invoice expanded.
	 * @return void
	 */
	private function record_addon_subscription_payment( int $user_id, Level $level, array $subscription ): void {
		$invoice = $subscription['latest_invoice'] ?? array();
		$this->addons->record_payment(
			$user_id,
			$level,
			$this->transaction_id_from_subscription( $subscription, $invoice ),
			is_array( $invoice ) ? (float) ( $invoice['amount_paid'] ?? 0 ) / 100 : 0.0,
			(string) ( is_array( $invoice ) ? ( $invoice['currency'] ?? $level->currency ) : $level->currency ),
			array(
				'source'          => 'subscription',
				'subscription_id' => (string) ( $subscription['id'] ?? '' ),
			),
			(int) ( $subscription['metadata']['coupon_id'] ?? 0 )
		);
	}

	/**
	 * A succeeded response that sends the reader to their account page.
	 *
	 * @param array<string,mixed> $response Object ids to include.
	 * @param int                 $user_id  Reader.
	 * @return array<string,mixed>
	 */
	private function addon_success_response( array $response, int $user_id ): array {
		return $this->with_login_token(
			array( 'status' => 'succeeded' ) + $response + array( 'redirect' => $this->addon_success_url() ),
			$user_id
		);
	}

	/**
	 * Where a reader lands after buying an add-on.
	 *
	 * @return string
	 */
	private function addon_success_url(): string {
		$account_id = (int) $this->settings->get( 'page_for_account', 0 );
		$base       = $account_id ? (string) get_permalink( $account_id ) : '';
		return add_query_arg( 'ppaccess_addon', 1, '' !== $base ? $base : home_url( '/' ) );
	}

	/**
	 * Retrieve a Level by its slug, throwing on failure.
	 *
	 * @param string $slug Level slug.
	 * @return Level The matching level.
	 * @throws OperationException When no level matches the slug.
	 */
	private function level_from_slug( string $slug ): Level {
		$slug  = sanitize_key( $slug );
		$level = '' !== $slug ? $this->levels->find_by_slug( $slug ) : null;
		if ( ! $level ) {
			throw new OperationException( 'ppaccess_invalid_level', __( 'Subscription level not found.', 'paywallproject' ), 404 );
		}

		return $level;
	}

	/**
	 * Validate and return a coupon for a level, or null if no code given.
	 *
	 * @param string $code  Coupon code.
	 * @param Level  $level Subscription level to validate against.
	 * @return array<string,mixed>|null Validated coupon data or null.
	 * @throws OperationException When the coupon is invalid.
	 */
	private function coupon_for_level( string $code, Level $level ): ?array {
		if ( '' === $code ) {
			return null;
		}

		try {
			return $this->subscriptions->validate_coupon_for_level( $code, $level );
		} catch ( RuntimeException $e ) {
			throw new OperationException( 'ppaccess_invalid_coupon', $e->getMessage(), 400, array(), $e );
		}
	}

	/**
	 * Ensure the level has a Stripe product and price ID, creating them if necessary.
	 *
	 * Both are needed: pay-what-you-want levels bill through inline price_data,
	 * which /v1/subscriptions only accepts with an existing product ID.
	 *
	 * @param Level $level Subscription level.
	 * @return Level Level with stripe_product_id and stripe_price_id populated.
	 * @throws OperationException When a Stripe price cannot be created.
	 */
	private function ensure_stripe_price( Level $level ): Level {
		if ( ! empty( $level->stripe_price_id ) && ! empty( $level->stripe_product_id ) ) {
			return $level;
		}

		$ids = $this->stripe->ensure_product_and_price( $level );
		if ( empty( $ids['price'] ) ) {
			throw new OperationException( 'ppaccess_no_price', __( 'Could not create Stripe price for this level.', 'paywallproject' ), 502 );
		}
		$this->levels->set_stripe_ids( $level->id, $ids['product'], $ids['price'] );

		$refreshed = $this->levels->find( $level->id );
		return null !== $refreshed ? $refreshed : $level;
	}

	/**
	 * Return the current user ID, or create a new user for redirect checkout.
	 *
	 * @param array<string,mixed> $command Checkout command containing email/password.
	 * @param Level               $level  Subscription level being purchased.
	 * @return int WordPress user ID.
	 * @throws OperationException When the email is invalid, already exists, or user creation fails.
	 */
	private function current_or_new_redirect_user( array $command, Level $level ): int {
		$user_id = get_current_user_id();
		if ( $user_id > 0 ) {
			return $user_id;
		}

		$email    = sanitize_email( (string) ( $command['email'] ?? '' ) );
		$password = (string) ( $command['password'] ?? '' );
		if ( ! is_email( $email ) ) {
			throw new OperationException( 'ppaccess_invalid_email', __( 'Please enter a valid email address.', 'paywallproject' ), 400 );
		}
		$existing = get_user_by( 'email', $email );
		if ( $existing ) {
			$this->refuse_existing_account();
		}
		if ( '' === $password ) {
			$password = wp_generate_password( 16, true );
		}

		$new_user_id = wp_create_user( $email, $password, $email );
		if ( is_wp_error( $new_user_id ) ) {
			throw new OperationException( 'ppaccess_user_create_failed', $new_user_id->get_error_message(), 502 );
		}

		$user_id = (int) $new_user_id;
		update_user_meta( $user_id, Subscriber::META_STATUS, Subscriber::STATUS_PENDING );
		PaymentHistory::mark_checkout_account( $user_id );
		do_action(
			'ppaccess_subscriber_created',
			$user_id,
			array(
				'source'   => 'subscribe',
				'level_id' => $level->id,
			)
		);

		return $user_id;
	}

	/**
	 * Refuse an anonymous checkout for an email that already has an account.
	 *
	 * Typing an email never signs anyone in, and nothing is mailed here. The
	 * checkout form answers this code with its existing-account step: the
	 * reader signs in with their password, or asks for a sign-in link
	 * (send_sign_in_link()). The message is only seen by direct API callers.
	 *
	 * @return never
	 * @throws OperationException Always.
	 */
	private function refuse_existing_account(): never {
		throw new OperationException( 'ppaccess_email_exists', __( 'An account with this email already exists. Sign in to continue.', 'paywallproject' ), 409 );
	}

	/**
	 * Email a one-time sign-in link back to a level's checkout, for an
	 * unfinished checkout account whose owner never chose a password.
	 *
	 * Uses the resume link: single use, short lived, rate limited per
	 * account, IP and site, and only mailed to the account's own address.
	 *
	 * @param array<string,mixed> $command Checkout command: level, email, return_url, coupon.
	 * @return string|null Message to show, or null when the email has no
	 *                     such account (the caller's usual flow applies).
	 */
	public function send_sign_in_link( array $command ): ?string {
		$email    = sanitize_email( (string) ( $command['email'] ?? '' ) );
		$slug     = sanitize_key( (string) ( $command['level'] ?? '' ) );
		$existing = is_email( $email ) ? get_user_by( 'email', $email ) : false;
		$level    = '' !== $slug ? $this->levels->find_by_slug( $slug ) : null;
		if ( ! $existing || ! $level || ! $this->resume->is_resumable( (int) $existing->ID ) ) {
			return null;
		}
		// A send held back by a limit gets the same reply: an earlier link is
		// still in the inbox, and the reply must not help anyone probe limits.
		$this->resume->send_return_link( (int) $existing->ID, $this->resume_target( $level, $command ), $level->name );
		/* translators: %s: email address the link was sent to. */
		return sprintf( __( 'Check your inbox. We sent a sign-in link to %s.', 'paywallproject' ), $email );
	}

	/**
	 * Same-site checkout URL a resume link returns the reader to.
	 *
	 * @param Level               $level   Level being bought.
	 * @param array<string,mixed> $command Checkout command payload.
	 * @return string
	 */
	private function resume_target( Level $level, array $command ): string {
		$page_id  = (int) $this->settings->get( 'page_for_subscribe', 0 );
		$page_url = $page_id > 0 ? (string) get_permalink( $page_id ) : '';
		$fallback = add_query_arg( 'ppaccess_level', $level->slug, '' !== $page_url ? $page_url : home_url( '/' ) );
		$returned = esc_url_raw( (string) ( $command['return_url'] ?? '' ) );
		$target   = '' !== $returned ? wp_validate_redirect( $returned, $fallback ) : $fallback;
		$coupon   = sanitize_text_field( (string) ( $command['coupon'] ?? '' ) );
		return '' !== $coupon ? add_query_arg( 'ppaccess_coupon', rawurlencode( $coupon ), $target ) : $target;
	}

	/**
	 * Extract and sanitize a profile array from a command payload.
	 *
	 * @param array<string,mixed> $command Checkout command payload.
	 * @return array<string,string> Sanitized profile fields.
	 */
	private function profile_from_command( array $command ): array {
		return array(
			'email'      => sanitize_email( (string) ( $command['email'] ?? '' ) ),
			'first_name' => sanitize_text_field( (string) ( $command['first_name'] ?? '' ) ),
			'last_name'  => sanitize_text_field( (string) ( $command['last_name'] ?? '' ) ),
			'phone'      => sanitize_text_field( (string) ( $command['phone'] ?? '' ) ),
			'company'    => sanitize_text_field( (string) ( $command['company'] ?? '' ) ),
			'password'   => (string) ( $command['password'] ?? '' ),
		);
	}

	/**
	 * Extract and sanitize a billing address array from a command payload.
	 *
	 * @param array<string,mixed> $command Checkout command payload.
	 * @return array<string,string> Sanitized address fields.
	 */
	private function address_from_command( array $command ): array {
		return array(
			'line1'       => sanitize_text_field( (string) ( $command['address_line1'] ?? '' ) ),
			'line2'       => sanitize_text_field( (string) ( $command['address_line2'] ?? '' ) ),
			'city'        => sanitize_text_field( (string) ( $command['address_city'] ?? '' ) ),
			'state'       => sanitize_text_field( (string) ( $command['address_state'] ?? '' ) ),
			'postal_code' => sanitize_text_field( (string) ( $command['address_postal_code'] ?? '' ) ),
			'country'     => sanitize_text_field( (string) ( $command['address_country'] ?? '' ) ),
		);
	}

	/**
	 * Extract and sanitize a shipping address array from a command payload.
	 *
	 * @param array<string,mixed>  $command           Checkout command payload.
	 * @param array<string,string> $level_form_fields Level form field configuration.
	 * @return array<string,string> Sanitized shipping address fields.
	 */
	private function shipping_from_command( array $command, array $level_form_fields ): array {
		$defaults = array(
			'line1'       => '',
			'line2'       => '',
			'city'        => '',
			'state'       => (string) ( $level_form_fields['shipping_default_state'] ?? '' ),
			'postal_code' => '',
			'country'     => (string) ( $level_form_fields['shipping_default_country'] ?? '' ),
		);
		return array(
			'line1'       => sanitize_text_field( (string) ( $command['shipping_line1'] ?? '' ) ),
			'line2'       => sanitize_text_field( (string) ( $command['shipping_line2'] ?? '' ) ),
			'city'        => sanitize_text_field( (string) ( $command['shipping_city'] ?? '' ) ),
			'state'       => sanitize_text_field( (string) ( $command['shipping_state'] ?? $defaults['state'] ) ),
			'postal_code' => sanitize_text_field( (string) ( $command['shipping_postal_code'] ?? '' ) ),
			'country'     => sanitize_text_field( (string) ( $command['shipping_country'] ?? $defaults['country'] ) ),
		);
	}

	/**
	 * Return the list of required-field keys that are missing from the provided data.
	 *
	 * @param array<string,mixed>  $form_fields Level form field configuration.
	 * @param array<string,string> $profile     User profile data.
	 * @param array<string,string> $address     Billing address data.
	 * @param array<string,string> $shipping    Shipping address data.
	 * @return string[] List of missing field keys.
	 */
	private function required_field_violations( array $form_fields, array $profile, array $address, array $shipping = array() ): array {
		$violations = array();
		foreach ( array( 'first_name', 'last_name', 'phone', 'company' ) as $key ) {
			if ( FormFields::is_required( $form_fields, $key ) && '' === trim( $profile[ $key ] ?? '' ) ) {
				$violations[] = $key;
			}
		}
		if ( FormFields::is_required( $form_fields, 'address' ) ) {
			foreach ( array( 'line1', 'city', 'postal_code', 'country' ) as $part ) {
				if ( '' === trim( $address[ $part ] ) ) {
					$violations[] = 'address_' . $part;
				}
			}
		}
		if ( FormFields::is_required( $form_fields, 'shipping' ) ) {
			foreach ( array( 'line1', 'city', 'postal_code', 'country' ) as $part ) {
				if ( '' === trim( $shipping[ $part ] ?? '' ) ) {
					$violations[] = 'shipping_' . $part;
				}
			}
		}

		// Stripe requires a customer name whenever a shipping address is sent, so
		// first and last name become required as soon as any shipping field is
		// filled — even when the level marks them optional. When they are hidden
		// the form has no inputs to fill, so skip here and let sync_customer fall
		// back to the email for shipping[name] instead of hard-failing.
		$has_shipping_input = '' !== trim( implode( '', $shipping ) );
		if ( $has_shipping_input ) {
			foreach ( array( 'first_name', 'last_name' ) as $key ) {
				if ( FormFields::is_visible( $form_fields, $key )
					&& '' === trim( $profile[ $key ] ?? '' )
					&& ! in_array( $key, $violations, true )
				) {
					$violations[] = $key;
				}
			}
		}

		return $violations;
	}

	/**
	 * Refuse a level the shipping postal code may not take.
	 *
	 * Runs before any account or Stripe object exists, so a refused reader
	 * leaves nothing behind. The response names the plan they can take instead.
	 *
	 * @param Level  $level       Level being bought.
	 * @param string $postal_code Shipping postal code from the form.
	 * @return void
	 * @throws OperationException When the postal code may not take the level.
	 */
	private function assert_postal_code_eligible( Level $level, string $postal_code ): void {
		$refusal = PostalCodePolicy::refusal(
			$level,
			sanitize_text_field( $postal_code ),
			PostalCodePolicy::alternative( $level, $this->levels, $this->settings )
		);
		if ( null === $refusal ) {
			return;
		}
		throw new OperationException(
			'ppaccess_postal_code_not_eligible',
			$refusal['message'],
			403,
			array(
				'alt_url'   => $refusal['alt_url'],
				'alt_label' => $refusal['alt_label'],
			)
		);
	}

	/**
	 * Return the current user ID, or create a new user for inline checkout.
	 *
	 * @param array<string,string> $profile User profile data.
	 * @param Level                $level   Subscription level being purchased.
	 * @return int WordPress user ID.
	 * @throws OperationException When the email is invalid, already exists, or user creation fails.
	 */
	private function current_or_new_inline_user( array $profile, Level $level ): int {
		$user_id = get_current_user_id();

		if ( 0 === $user_id ) {
			if ( ! is_email( $profile['email'] ) ) {
				throw new OperationException( 'ppaccess_invalid_email', __( 'Please enter a valid email address.', 'paywallproject' ), 400 );
			}

			// An existing account is never adopted by an anonymous request, not
			// even a pending one: paying for it would sign the payer in as its
			// owner. A buyer retrying after a declined card arrives authenticated
			// by the checkout token issued when their account was created.
			$existing = get_user_by( 'email', $profile['email'] );
			if ( $existing ) {
				$this->refuse_existing_account();
			}

			$password    = '' !== $profile['password'] ? $profile['password'] : wp_generate_password( 16, true );
			$new_user_id = wp_create_user( $profile['email'], $password, $profile['email'] );
			if ( is_wp_error( $new_user_id ) ) {
				throw new OperationException( 'ppaccess_user_create_failed', $new_user_id->get_error_message(), 502 );
			}
			$user_id               = (int) $new_user_id;
			$this->created_user_id = $user_id;
			update_user_meta( $user_id, Subscriber::META_STATUS, Subscriber::STATUS_PENDING );
			PaymentHistory::mark_checkout_account( $user_id );
			do_action(
				'ppaccess_subscriber_created',
				$user_id,
				array(
					'source'   => 'subscribe_inline',
					'level_id' => $level->id,
				)
			);
		}

		$this->sync_profile( $user_id, $profile );

		return $user_id;
	}

	/**
	 * Sync profile data (name, phone, company) to the WordPress user account.
	 *
	 * @param int                  $user_id WordPress user ID.
	 * @param array<string,string> $profile Profile data to sync.
	 */
	private function sync_profile( int $user_id, array $profile ): void {
		$email = $this->email_for_user( $user_id, $profile['email'] );
		if ( '' !== $profile['first_name'] || '' !== $profile['last_name'] ) {
			wp_update_user(
				array(
					'ID'           => $user_id,
					'first_name'   => $profile['first_name'],
					'last_name'    => $profile['last_name'],
					'display_name' => ( '' !== trim( $profile['first_name'] . ' ' . $profile['last_name'] ) ) ? trim( $profile['first_name'] . ' ' . $profile['last_name'] ) : $email,
				)
			);
		}

		if ( '' !== $profile['phone'] ) {
			update_user_meta( $user_id, '_ppaccess_phone', $profile['phone'] );
		}
		if ( '' !== $profile['company'] ) {
			update_user_meta( $user_id, '_ppaccess_company', $profile['company'] );
		}
	}

	/**
	 * Get the email address for a user, falling back to a provided value.
	 *
	 * @param int    $user_id  WordPress user ID.
	 * @param string $fallback Fallback email if user not found.
	 * @return string User email address.
	 */
	private function email_for_user( int $user_id, string $fallback = '' ): string {
		$user = get_user_by( 'id', $user_id );
		return $user ? (string) $user->user_email : $fallback;
	}

	/**
	 * Reject a checkout for the level the subscriber already holds.
	 *
	 * Runs before anything about the buyer is written — profile, Stripe
	 * customer, payment method — so a refused buyer is left exactly as they
	 * were. Only a signed-in user can hold a subscription, so a guest (0)
	 * passes straight through.
	 *
	 * @param int   $user_id Buyer, or 0 for a guest.
	 * @param Level $level   Target level.
	 * @return void
	 * @throws OperationException When they already have it.
	 */
	private function assert_not_already_subscribed( int $user_id, Level $level ): void {
		if ( $user_id <= 0 ) {
			return;
		}
		$subscriber = Subscriber::for_user( $user_id );
		if ( ! $subscriber || ! UpgradePathResolver::is_upgrade_candidate( $subscriber->subscription_id(), $subscriber->status() ) ) {
			return;
		}
		if ( ! UpgradePathResolver::already_has_level( $subscriber->level_id(), $subscriber->status(), $level ) ) {
			return;
		}
		throw new OperationException(
			'ppaccess_already_subscribed',
			__( 'You already have this subscription. Manage it from your account page.', 'paywallproject' ),
			409
		);
	}

	/**
	 * Reject Stripe checkout for subscribers owned by WooCommerce.
	 *
	 * This check deliberately runs before any Stripe configuration/API call or
	 * customer synchronization. Woo IDs and subscriptions must never enter the
	 * Stripe checkout flow.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return void
	 * @throws OperationException When WooCommerce owns the subscription.
	 */
	private function assert_checkout_allowed( int $user_id ): void {
		if ( $user_id <= 0 ) {
			return;
		}
		$subscriber = Subscriber::for_user( $user_id );
		if ( ! $subscriber || 'woocommerce' !== strtolower( $subscriber->gateway() ) ) {
			return;
		}
		throw new OperationException(
			'ppaccess_external_subscription',
			__( 'This subscription is managed by WooCommerce. Manage it from your WooCommerce account.', 'paywallproject' ),
			409
		);
	}

	/**
	 * Create or update the Stripe customer for a user.
	 *
	 * @param int                  $user_id      WordPress user ID.
	 * @param string               $email        Customer email address.
	 * @param array<string,string> $profile      User profile data.
	 * @param array<string,string> $address      Billing address data.
	 * @param bool                 $has_address  Whether billing address is provided.
	 * @param array<string,string> $shipping     Shipping address data.
	 * @param bool                 $has_shipping Whether shipping address is provided.
	 * @param string               $tax_postal_code Card postal code used as a tax-location fallback.
	 * @return string Stripe customer ID.
	 * @throws OperationException When a Stripe customer cannot be created.
	 */
	private function sync_customer( int $user_id, string $email, array $profile, array $address, bool $has_address, array $shipping = array(), bool $has_shipping = false, string $tax_postal_code = '' ): string {
		if ( $has_address ) {
			update_user_meta( $user_id, '_ppaccess_address', array_filter( $address ) );
		}
		if ( $has_shipping ) {
			update_user_meta( $user_id, '_ppaccess_shipping_address', array_filter( $shipping ) );
		}

		$customer_id      = (string) get_user_meta( $user_id, Subscriber::META_CUSTOMER_ID, true );
		$customer_payload = array(
			'email'             => $email,
			'metadata[user_id]' => $user_id,
		);
		$customer_name    = trim( $profile['first_name'] . ' ' . $profile['last_name'] );
		if ( '' !== $customer_name ) {
			$customer_payload['name'] = $customer_name;
		}
		if ( '' !== $profile['phone'] ) {
			$customer_payload['phone'] = $profile['phone'];
		}
		if ( '' !== $profile['company'] ) {
			$customer_payload['metadata[company]'] = $profile['company'];
		}
		if ( $has_address ) {
			foreach ( array( 'line1', 'line2', 'city', 'state', 'postal_code', 'country' ) as $part ) {
				if ( '' !== $address[ $part ] ) {
					$customer_payload[ 'address[' . $part . ']' ] = $address[ $part ];
				}
			}
		}
		// When Stripe Tax is on but no billing ZIP was collected (e.g. a card-only
		// level where the Payment Element gathers just the card postal code), fall
		// back to the card's ZIP so Stripe can resolve a tax location. Without it the
		// subscription/payment is rejected outright. Country is assumed US, matching
		// the Stripe Card Element's US-centric ZIP field. Shipping, when present, is a
		// sufficient location on its own, so only fill this when neither is available.
		if ( (bool) $this->settings->get( 'stripe_tax_enabled' )
			&& '' !== $tax_postal_code
			&& ! $has_shipping
			&& empty( $customer_payload['address[postal_code]'] )
		) {
			$customer_payload['address[postal_code]'] = $tax_postal_code;
			if ( empty( $customer_payload['address[country]'] ) ) {
				$customer_payload['address[country]'] = 'US';
			}
		}
		if ( $has_shipping ) {
			// Stripe rejects a shipping address that has no shipping[name], so when
			// the customer name is empty (e.g. name fields hidden for this level)
			// fall back to the email address rather than omitting the name.
			$customer_name_for_shipping         = trim( $profile['first_name'] . ' ' . $profile['last_name'] );
			$customer_payload['shipping[name]'] = '' !== $customer_name_for_shipping ? $customer_name_for_shipping : $email;
			foreach ( array( 'line1', 'line2', 'city', 'state', 'postal_code', 'country' ) as $part ) {
				if ( '' !== ( $shipping[ $part ] ?? '' ) ) {
					$customer_payload[ 'shipping[address][' . $part . ']' ] = $shipping[ $part ];
				}
			}
		}

		if ( '' !== $customer_id ) {
			$updated = $this->stripe->request( 'POST', 'customers/' . rawurlencode( $customer_id ), $customer_payload );

			// The update result used to be discarded. When the stored customer had
			// been deleted in Stripe the 400 went unnoticed, the dead id was
			// returned anyway, and checkout failed several calls later with a
			// generic "Could not start subscription" the reader could do nothing
			// about — only an admin clearing the field by hand got them moving.
			//
			// A missing customer is recoverable: forget the stale id and fall
			// through to creating a new one. Any other error aborts checkout while
			// preserving the stored id, since a real API or validation problem must
			// not silently orphan a live customer record.
			if ( $this->customer_is_missing( $updated ) ) {
				delete_user_meta( $user_id, Subscriber::META_CUSTOMER_ID );
				// The subscription belonged to that customer, so it is gone too.
				delete_user_meta( $user_id, Subscriber::META_SUBSCRIPTION );
				$customer_id = '';
			} elseif ( ! empty( $updated['error'] ) || empty( $updated['id'] ) ) {
				// Preserve the known customer for every non-missing failure, but do
				// not continue checkout with profile/address data Stripe rejected or
				// never acknowledged.
				throw new OperationException(
					'ppaccess_customer_update_failed',
					$this->stripe_error_message( $updated, __( 'Could not update Stripe customer.', 'paywallproject' ) ),
					502
				);
			}
		}

		if ( '' === $customer_id ) {
			$customer    = $this->stripe->request( 'POST', 'customers', $customer_payload );
			$customer_id = (string) ( $customer['id'] ?? '' );
			if ( ! empty( $customer['error'] ) || '' === $customer_id ) {
				throw new OperationException( 'ppaccess_customer_failed', $this->stripe_error_message( $customer, __( 'Could not create Stripe customer.', 'paywallproject' ) ), 502 );
			}
			update_user_meta( $user_id, Subscriber::META_CUSTOMER_ID, $customer_id );
		}

		return $customer_id;
	}

	/**
	 * Whether a Stripe response says the customer no longer exists.
	 *
	 * Stripe answers a deleted or unknown customer with resource_missing. The
	 * message check is a fallback for responses that carry the text without the
	 * code, and is deliberately narrow: it must not match an unrelated
	 * resource_missing for a price, coupon or payment method, or checkout would
	 * discard a perfectly good customer record.
	 *
	 * @param array<string,mixed> $response Stripe API response.
	 * @return bool
	 */
	private function customer_is_missing( array $response ): bool {
		$error = $response['error'] ?? null;
		if ( ! is_array( $error ) ) {
			return false;
		}
		$code    = isset( $error['code'] ) ? (string) $error['code'] : '';
		$param   = isset( $error['param'] ) ? (string) $error['param'] : '';
		$message = isset( $error['message'] ) ? strtolower( (string) $error['message'] ) : '';

		if ( 'resource_missing' !== $code ) {
			return false;
		}
		// Confirm the missing resource is the customer itself.
		return 'customer' === $param
			|| ( false !== strpos( $message, 'no such customer' ) )
			|| ( false !== strpos( $message, 'customer' ) && false !== strpos( $message, 'deleted' ) );
	}

	/**
	 * Attach a payment method to a Stripe customer and set it as the default.
	 *
	 * @param string $customer_id     Stripe customer ID.
	 * @param string $payment_method  Stripe payment method ID.
	 * @throws OperationException When the payment method cannot be attached.
	 */
	private function attach_payment_method( string $customer_id, string $payment_method ): void {
		$attached = $this->stripe->request(
			'POST',
			'payment_methods/' . rawurlencode( $payment_method ) . '/attach',
			array( 'customer' => $customer_id )
		);
		if ( ! empty( $attached['error'] ) ) {
			throw new OperationException( 'ppaccess_attach_failed', $this->stripe_error_message( $attached, __( 'Could not attach payment method.', 'paywallproject' ) ), 502 );
		}
		$this->stripe->request(
			'POST',
			'customers/' . rawurlencode( $customer_id ),
			array( 'invoice_settings[default_payment_method]' => $payment_method )
		);
	}

	/**
	 * Create a one-time Stripe PaymentIntent and finalize it if it succeeds immediately.
	 *
	 * @param int                      $user_id        WordPress user ID.
	 * @param Level                    $level          Subscription level.
	 * @param array<string,mixed>|null $coupon         Optional validated coupon data.
	 * @param string                   $customer_id    Stripe customer ID.
	 * @param string                   $payment_method Stripe payment method ID.
	 * @param int                      $source_post_id Source article post ID.
	 * @param string                   $card_postal_code Card billing postal code.
	 * @param float|null               $custom_amount  Buyer-entered amount (donation levels).
	 * @return array<string,mixed> Response with status and intent details.
	 * @throws OperationException When payment cannot be created or processed.
	 */
	private function create_one_time_intent( int $user_id, Level $level, ?array $coupon, string $customer_id, string $payment_method, int $source_post_id, string $card_postal_code = '', ?float $custom_amount = null ): array {
		try {
			$base_amount = $level->resolve_amount_cents( $custom_amount );
			$amount      = $this->subscriptions->discounted_amount_cents( $coupon, $base_amount, (string) $level->currency );
		} catch ( RuntimeException $e ) {
			throw new OperationException( 'ppaccess_invalid_coupon', $e->getMessage(), 400, array(), $e );
		}

		$currency = strtolower( (string) $level->currency );
		$metadata = array(
			'user_id'  => $user_id,
			'level_id' => $level->id,
			'type'     => 'one_time',
		);
		if ( $source_post_id > 0 ) {
			$metadata['source_post_id'] = $source_post_id;
		}
		if ( is_array( $coupon ) ) {
			$metadata['coupon_id']   = (int) $coupon['id'];
			$metadata['coupon_code'] = (string) $coupon['code'];
		}

		if ( $amount <= 0 ) {
			$this->finalize_one_time(
				$user_id,
				$level,
				array(
					'id'       => '',
					'amount'   => 0,
					'currency' => $currency,
					'metadata' => $metadata,
				),
				$customer_id
			);

			return $this->with_login_token(
				array(
					'status'            => 'succeeded',
					'payment_intent_id' => '',
				),
				$user_id
			);
		}

		$body = array(
			'amount'                                     => $amount,
			'currency'                                   => $currency,
			'customer'                                   => $customer_id,
			'payment_method'                             => $payment_method,
			'confirm'                                    => 'true',
			'off_session'                                => 'false',
			'description'                                => sprintf( '%s - %s', get_bloginfo( 'name' ), $level->name ),
			'metadata[user_id]'                          => $metadata['user_id'],
			'metadata[level_id]'                         => $metadata['level_id'],
			'metadata[type]'                             => $metadata['type'],
			'automatic_payment_methods[enabled]'         => 'true',
			'automatic_payment_methods[allow_redirects]' => 'never',
		);
		if ( $source_post_id > 0 ) {
			$body['metadata[source_post_id]'] = $source_post_id;
		}
		if ( is_array( $coupon ) ) {
			$body['metadata[coupon_id]']   = $metadata['coupon_id'];
			$body['metadata[coupon_code]'] = $metadata['coupon_code'];
		}
		// Added after the plugin's own keys, so it can't overwrite them.
		$body += $this->checkout_metadata( $user_id );

		$body = OneOffTax::apply( $body, $this->one_off_tax_for( $level, (int) $amount, $card_postal_code, $payment_method ) );

		$payment_intent = $this->stripe->request( 'POST', 'payment_intents', $body );
		if ( ! empty( $payment_intent['error'] ) ) {
			$this->throw_if_tax_location_error( $payment_intent );
			throw new OperationException( 'ppaccess_payment_failed', $this->stripe_error_message( $payment_intent, __( 'Could not charge card.', 'paywallproject' ) ), 502 );
		}

		$status = (string) ( $payment_intent['status'] ?? '' );
		if ( 'succeeded' === $status ) {
			$this->one_off_tax()->record( $payment_intent );
			$this->finalize_one_time( $user_id, $level, $payment_intent, $customer_id );
			return $this->with_login_token(
				array(
					'status'            => 'succeeded',
					'payment_intent_id' => (string) ( $payment_intent['id'] ?? '' ),
				),
				$user_id
			);
		}
		if ( in_array( $status, array( 'requires_action', 'requires_confirmation' ), true ) && ! empty( $payment_intent['client_secret'] ) ) {
			$payment_intent_id = (string) ( $payment_intent['id'] ?? '' );
			return array(
				'status'            => 'requires_action',
				'client_secret'     => (string) $payment_intent['client_secret'],
				'intent_type'       => 'payment_intent',
				'payment_intent_id' => $payment_intent_id,
				// The browser confirms the charge with the bank, then hands this
				// back so the reader is activated without waiting for the webhook.
				'finalize_token'    => FinalizeToken::issue( self::one_time_subject( $payment_intent_id ), $user_id ),
			);
		}

		throw new OperationException( 'ppaccess_payment_failed', __( 'Payment did not complete.', 'paywallproject' ), 502 );
	}

	/**
	 * Finalize token subject for a one-time payment.
	 *
	 * @param string $payment_intent_id Stripe PaymentIntent ID.
	 * @return string
	 */
	public static function one_time_subject( string $payment_intent_id ): string {
		return 'pi:' . $payment_intent_id;
	}

	/**
	 * Activate a one-time level after the browser confirmed its charge with
	 * the bank (3-D Secure). Rereads the payment from Stripe; the token proves
	 * the caller started it.
	 *
	 * @param string $payment_intent_id Stripe PaymentIntent ID.
	 * @param string $finalize_token    Token issued with the requires_action response.
	 * @return array<string,mixed> Succeeded response with a login token.
	 * @throws OperationException When the token, the payment or its level does not check out.
	 */
	public function finalize_one_time_payment( string $payment_intent_id, string $finalize_token ): array {
		$payment_intent_id = sanitize_text_field( $payment_intent_id );
		if ( '' === $payment_intent_id ) {
			throw new OperationException( 'ppaccess_missing_id', __( 'Missing payment id.', 'paywallproject' ), 400 );
		}
		$user_id = FinalizeToken::user_for( $finalize_token, self::one_time_subject( $payment_intent_id ) );
		if ( $user_id <= 0 ) {
			throw new OperationException( 'ppaccess_finalize_forbidden', __( 'This checkout session has expired. Please sign in to see your subscription.', 'paywallproject' ), 403 );
		}
		$intent = $this->stripe->request( 'GET', 'payment_intents/' . rawurlencode( $payment_intent_id ), array() );
		if ( empty( $intent['id'] ) ) {
			throw new OperationException( 'ppaccess_payment_not_found', __( 'Payment not found at Stripe.', 'paywallproject' ), 404 );
		}
		if ( (int) ( $intent['metadata']['user_id'] ?? 0 ) !== $user_id ) {
			throw new OperationException( 'ppaccess_finalize_forbidden', __( 'This checkout session has expired. Please sign in to see your subscription.', 'paywallproject' ), 403 );
		}
		if ( 'succeeded' !== (string) ( $intent['status'] ?? '' ) ) {
			throw new OperationException( 'ppaccess_payment_incomplete', __( 'Your payment has not gone through yet. Please try again.', 'paywallproject' ), 409 );
		}
		if ( ! $this->complete_one_time_payment( $intent ) ) {
			throw new OperationException( 'ppaccess_no_level', __( 'Could not match the payment to a level.', 'paywallproject' ), 404 );
		}
		FinalizeToken::consume( $finalize_token );
		return $this->with_login_token(
			array(
				'status'            => 'succeeded',
				'payment_intent_id' => $payment_intent_id,
			),
			$user_id
		);
	}

	/**
	 * Activate the reader for a succeeded one-time level payment, once. Called
	 * after 3-D Secure by the browser and by the payment_intent.succeeded
	 * webhook, whichever comes first; the other finds the ledger row and stops.
	 *
	 * @param array<string,mixed> $intent Succeeded Stripe PaymentIntent.
	 * @return bool False when the payment is not a one-time level payment this site made.
	 */
	public function complete_one_time_payment( array $intent ): bool {
		$metadata  = (array) ( $intent['metadata'] ?? array() );
		$intent_id = (string) ( $intent['id'] ?? '' );
		if ( 'one_time' !== (string) ( $metadata['type'] ?? '' ) || isset( $metadata[ AddOns::META_KEY ] ) || 'succeeded' !== (string) ( $intent['status'] ?? '' ) || '' === $intent_id ) {
			return false;
		}
		$user_id = (int) ( $metadata['user_id'] ?? 0 );
		$level   = $this->levels->find( (int) ( $metadata['level_id'] ?? 0 ) );
		if ( $user_id <= 0 || null === $level || ! get_userdata( $user_id ) ) {
			return false;
		}
		if ( null !== $this->transactions->find_by_gateway_txn( 'stripe', $intent_id ) ) {
			return true;
		}
		// The browser and the webhook can arrive together. Only one may add
		// the level's time; a lock left by a request that died frees itself.
		$lock = 'ppaccess_one_time_' . md5( $intent_id );
		if ( ! add_option( $lock, time(), '', false ) ) {
			if ( time() - (int) get_option( $lock, 0 ) < 5 * MINUTE_IN_SECONDS ) {
				return true;
			}
			update_option( $lock, time(), false );
		}
		try {
			if ( null === $this->transactions->find_by_gateway_txn( 'stripe', $intent_id ) ) {
				$customer = $intent['customer'] ?? '';
				$customer = is_array( $customer ) ? (string) ( $customer['id'] ?? '' ) : (string) $customer;
				$this->finalize_one_time( $user_id, $level, $intent, $customer );
			}
		} finally {
			delete_option( $lock );
		}
		return true;
	}

	/**
	 * Create a recurring Stripe Subscription and finalize it if immediately active.
	 *
	 * @param int                      $user_id              WordPress user ID.
	 * @param Level                    $level                Subscription level.
	 * @param array<string,mixed>|null $coupon               Optional validated coupon data.
	 * @param string                   $customer_id          Stripe customer ID.
	 * @param string                   $payment_method       Stripe payment method ID.
	 * @param int                      $source_post_id       Source article post ID.
	 * @param string                   $shipping_postal_code Shipping postal code for surcharge check.
	 * @param float|null               $custom_amount        Buyer-entered amount for pay-what-you-want levels.
	 * @return array<string,mixed> Response with status and subscription details.
	 * @throws OperationException When the Stripe subscription cannot be created.
	 */
	private function create_recurring_subscription( int $user_id, Level $level, ?array $coupon, string $customer_id, string $payment_method, int $source_post_id, string $shipping_postal_code = '', ?float $custom_amount = null ): array {
		$surcharge_price_id = '';
		if ( '' !== $shipping_postal_code && $this->surcharge->applies( $level, $shipping_postal_code ) ) {
			$surcharge_price_id = $this->surcharge->surcharge_stripe_price_id( $level );
		}

		$body = array(
			'customer'               => $customer_id,
			'default_payment_method' => $payment_method,
			'payment_behavior'       => 'default_incomplete',
			'payment_settings[save_default_payment_method]' => 'on_subscription',
			'expand[0]'              => 'latest_invoice.payment_intent',
			'expand[1]'              => 'pending_setup_intent',
			'metadata[user_id]'      => $user_id,
			'metadata[level_id]'     => $level->id,
		);

		// Pay-what-you-want recurring levels have no fixed Stripe price — bill the
		// buyer's chosen amount via an inline recurring price_data item.
		if ( $level->custom_amount_active() ) {
			$body['items[0][price_data][currency]']                  = strtolower( $level->currency );
			$body['items[0][price_data][unit_amount]']               = $level->resolve_amount_cents( $custom_amount );
			$body['items[0][price_data][recurring][interval]']       = $level->interval;
			$body['items[0][price_data][recurring][interval_count]'] = max( 1, $level->interval_count );
			$body['items[0][price_data][product]']                   = (string) $level->stripe_product_id;
		} else {
			$body['items[0][price]'] = $level->stripe_price_id;
		}
		if ( $source_post_id > 0 ) {
			$body['metadata[source_post_id]'] = $source_post_id;
		}
		if ( 'paid_delay' === $level->trial_type && $level->trial_period_count > 0 ) {
			$trial_end = strtotime( '+' . $level->trial_period_count . ' ' . $level->trial_period_unit );
			if ( $trial_end ) {
				$body['trial_end'] = $trial_end;
			}
			// With trial_end Stripe creates the sub as trialing and auto-charges
			// the upfront fee invoice using the default_payment_method.
			// default_incomplete doesn't work here — switch to allow_incomplete
			// so Stripe handles collection and returns status=trialing immediately.
			$body['payment_behavior'] = 'allow_incomplete';
			if ( $level->trial_amount > 0 ) {
				$body['add_invoice_items[0][price_data][currency]']    = strtolower( $level->currency );
				$body['add_invoice_items[0][price_data][unit_amount]'] = (int) round( $level->trial_amount * 100 );
				if ( ! empty( $level->stripe_product_id ) ) {
					$body['add_invoice_items[0][price_data][product]'] = $level->stripe_product_id;
				}
				$body['add_invoice_items[0][quantity]'] = 1;
			}
		} elseif ( $level->trial_days > 0 ) {
			$body['trial_period_days'] = $level->trial_days;
		}
		if ( '' !== $surcharge_price_id ) {
			$body['items[1][price]'] = $surcharge_price_id;
		}

		if ( is_array( $coupon ) ) {
			try {
				$body['discounts[0][coupon]'] = $this->subscriptions->stripe_coupon_id_for( $coupon, $level );
			} catch ( RuntimeException $e ) {
				throw new OperationException( 'ppaccess_coupon_stripe_failed', $e->getMessage(), 502, array(), $e );
			}
			$body['metadata[coupon_id]']   = (int) $coupon['id'];
			$body['metadata[coupon_code]'] = (string) $coupon['code'];
		}
		// Added after the plugin's own keys, so it can't overwrite them.
		$body += $this->checkout_metadata( $user_id );

		if ( $this->level_is_taxable( $level ) ) {
			$body['automatic_tax[enabled]'] = 'true';
		}

		$subscription = $this->stripe->request( 'POST', 'subscriptions', $body );
		if ( ! empty( $subscription['error'] ) ) {
			$this->throw_if_tax_location_error( $subscription );
			throw new OperationException( 'ppaccess_subscription_failed', $this->stripe_error_message( $subscription, __( 'Could not create subscription.', 'paywallproject' ) ), 502 );
		}

		update_user_meta( $user_id, Subscriber::META_SUBSCRIPTION, (string) ( $subscription['id'] ?? '' ) );
		update_user_meta( $user_id, Subscriber::META_LEVEL_ID, $level->id );

		$status              = (string) ( $subscription['status'] ?? '' );
		$payment             = $subscription['latest_invoice']['payment_intent'] ?? null;
		$setup_intent        = $subscription['pending_setup_intent'] ?? null;
		$payment_status      = is_array( $payment ) ? (string) ( $payment['status'] ?? '' ) : '';
		$setup_intent_status = is_array( $setup_intent ) ? (string) ( $setup_intent['status'] ?? '' ) : '';

		if ( in_array( $status, array( 'active', 'trialing' ), true ) && ( '' === $payment_status || 'succeeded' === $payment_status ) ) {
			$this->finalize_subscription( $user_id, $level, $subscription, $customer_id );
			return $this->with_login_token(
				array(
					'status'          => 'succeeded',
					'subscription_id' => (string) ( $subscription['id'] ?? '' ),
				),
				$user_id
			);
		}

		// If the pending_setup_intent already succeeded (e.g. Payment Element confirmed it
		// client-side before we created the subscription), treat this as complete rather than
		// returning its client_secret for a second confirmation which would 400.
		if ( 'succeeded' === $setup_intent_status && in_array( $status, array( 'active', 'trialing' ), true ) ) {
			$this->finalize_subscription( $user_id, $level, $subscription, $customer_id );
			return $this->with_login_token(
				array(
					'status'          => 'succeeded',
					'subscription_id' => (string) ( $subscription['id'] ?? '' ),
				),
				$user_id
			);
		}

		$client_secret = '';
		$intent_type   = 'payment_intent';
		if ( is_array( $payment ) && ! empty( $payment['client_secret'] ) ) {
			$client_secret = (string) $payment['client_secret'];
		} elseif ( is_array( $setup_intent ) && ! empty( $setup_intent['client_secret'] ) ) {
			$client_secret = (string) $setup_intent['client_secret'];
			$intent_type   = 'setup_intent';
		}

		if ( '' === $client_secret ) {
			throw new OperationException( 'ppaccess_no_client_secret', __( 'Stripe did not return a client secret.', 'paywallproject' ), 502 );
		}

		$subscription_id = (string) ( $subscription['id'] ?? '' );
		return array(
			'status'          => 'requires_action',
			'client_secret'   => $client_secret,
			'intent_type'     => $intent_type,
			'subscription_id' => $subscription_id,
			'finalize_token'  => FinalizeToken::issue( $subscription_id, $user_id ),
		);
	}

	/**
	 * Extra Stripe metadata for the payment an inline checkout creates, as
	 * request fields. Abandoned-checkout recovery tags it with the reader's
	 * record, so it later cancels this payment and nothing else of theirs.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return array<string,string>
	 */
	private function checkout_metadata( int $user_id ): array {
		/**
		 * Filters extra metadata for the PaymentIntent or subscription an
		 * inline checkout is about to create.
		 *
		 * @param array<string,string> $metadata Metadata key => value.
		 * @param int                  $user_id  Reader.
		 */
		$metadata = apply_filters( 'ppaccess_checkout_payment_metadata', array(), $user_id );
		$fields   = array();
		foreach ( is_array( $metadata ) ? $metadata : array() as $key => $value ) {
			if ( is_string( $key ) && 1 === preg_match( '/^[a-z0-9_]{1,40}$/', $key ) && is_scalar( $value ) ) {
				$fields[ 'metadata[' . $key . ']' ] = substr( (string) $value, 0, 500 );
			}
		}
		return $fields;
	}

	/**
	 * Activate an inline subscription locally and record the transaction.
	 *
	 * @param int                 $user_id      WordPress user ID.
	 * @param Level               $level        Subscription level.
	 * @param array<string,mixed> $subscription Stripe subscription object.
	 * @param string              $customer_id  Stripe customer ID.
	 */
	private function finalize_subscription( int $user_id, Level $level, array $subscription, string $customer_id ): void {
		$period_end    = SubscriptionPeriod::end( $subscription );
		$expires       = $period_end > 0 ? $period_end : null;
		$stripe_status = (string) ( $subscription['status'] ?? '' );
		$this->subscriptions->activate(
			$user_id,
			$level->id,
			$expires,
			(string) ( $subscription['id'] ?? '' ),
			$customer_id
		);
		if ( 'trialing' === $stripe_status ) {
			$sub_obj = Subscriber::for_user( $user_id );
			if ( $sub_obj ) {
				$sub_obj->set_status( Subscriber::STATUS_TRIALING, 'gateway' );
			}
		}

		$invoice = $subscription['latest_invoice'] ?? array();
		$amount  = 0.0;
		if ( is_array( $invoice ) ) {
			if ( isset( $invoice['amount_paid'] ) ) {
				$amount = (float) $invoice['amount_paid'] / 100;
			} elseif ( isset( $invoice['total'] ) ) {
				$amount = (float) $invoice['total'] / 100;
			}
		}
		if ( 0.0 === $amount ) {
			$amount = (float) $level->price;
		}

		$transaction_id = $this->transaction_id_from_subscription( $subscription, $invoice );
		$recorded       = false;
		if ( '' === $transaction_id || null === $this->transactions->find_by_gateway_txn( 'stripe', $transaction_id ) ) {
			$metadata       = array(
				'source'          => 'subscription',
				'subscription_id' => (string) ( $subscription['id'] ?? '' ),
			);
			$source_post_id = (int) ( $subscription['metadata']['source_post_id'] ?? 0 );
			if ( $source_post_id > 0 ) {
				$metadata['source_post_id'] = $source_post_id;
			}
			$this->transactions->record(
				array(
					'user_id'        => $user_id,
					'level_id'       => $level->id,
					'gateway'        => 'stripe',
					'gateway_txn_id' => '' !== $transaction_id ? $transaction_id : null,
					'amount'         => $amount,
					'currency'       => strtoupper( (string) ( is_array( $invoice ) ? ( $invoice['currency'] ?? $level->currency ) : $level->currency ) ),
					'status'         => 'succeeded',
					'metadata'       => $metadata,
				)
			);
			$recorded = true;
		}

		if ( $recorded ) {
			$this->subscriptions->increment_coupon_redemption_from_metadata( (array) ( $subscription['metadata'] ?? array() ) );
		}

		do_action( 'ppaccess_subscription_activated', $user_id, $level->id, $subscription );
		$this->analytics->subscription_activated(
			$user_id,
			$level->id,
			array(
				'source'               => 'inline_subscription',
				'subscription_id'      => (string) ( $subscription['id'] ?? '' ),
				'transaction_recorded' => $recorded,
				'source_post_id'       => (int) ( $subscription['metadata']['source_post_id'] ?? 0 ),
			)
		);
	}

	/**
	 * Activate a one-time payment subscription locally and record the transaction.
	 *
	 * @param int                 $user_id        WordPress user ID.
	 * @param Level               $level          Subscription level.
	 * @param array<string,mixed> $payment_intent Stripe PaymentIntent object.
	 * @param string              $customer_id    Stripe customer ID.
	 */
	private function finalize_one_time( int $user_id, Level $level, array $payment_intent, string $customer_id ): void {
		$expires = null;
		if ( (int) $level->interval_count > 0 ) {
			$map  = array(
				'day'   => 'day',
				'week'  => 'week',
				'month' => 'month',
				'year'  => 'year',
			);
			$unit = $map[ $level->interval ] ?? 'month';
			// Extend from the subscriber's existing expiry when renewing so time
			// is added on top rather than reset from now.
			$subscriber       = Subscriber::for_user( $user_id );
			$base             = ( $subscriber && $subscriber->expires_at() > time() ) ? $subscriber->expires_at() : time();
			$strtotime_result = strtotime( '+' . max( 1, (int) $level->interval_count ) . ' ' . $unit, $base );
			$expires          = false !== $strtotime_result ? $strtotime_result : null;
		}

		$this->subscriptions->activate( $user_id, $level->id, is_int( $expires ) ? $expires : null, null, $customer_id );
		update_user_meta( $user_id, '_ppaccess_payment_type', 'one_time' );

		$amount         = isset( $payment_intent['amount'] ) ? (float) $payment_intent['amount'] / 100 : (float) $level->price;
		$transaction_id = (string) ( $payment_intent['id'] ?? '' );
		$recorded       = false;
		if ( '' === $transaction_id || null === $this->transactions->find_by_gateway_txn( 'stripe', $transaction_id ) ) {
			$metadata       = array(
				'source'         => 'one_time',
				'payment_intent' => $transaction_id,
			);
			$source_post_id = (int) ( $payment_intent['metadata']['source_post_id'] ?? 0 );
			if ( $source_post_id > 0 ) {
				$metadata['source_post_id'] = $source_post_id;
			}
			$this->transactions->record(
				array(
					'user_id'        => $user_id,
					'level_id'       => $level->id,
					'gateway'        => 'stripe',
					'gateway_txn_id' => '' !== $transaction_id ? $transaction_id : null,
					'amount'         => $amount,
					'currency'       => strtoupper( (string) ( $payment_intent['currency'] ?? $level->currency ) ),
					'status'         => 'succeeded',
					'metadata'       => $metadata,
				)
			);
			$recorded = true;
		}

		if ( $recorded ) {
			$this->subscriptions->increment_coupon_redemption_from_metadata( (array) ( $payment_intent['metadata'] ?? array() ) );
		}

		do_action( 'ppaccess_payment_one_time_completed', $user_id, $level->id, $payment_intent );
		$this->analytics->subscription_activated(
			$user_id,
			$level->id,
			array(
				'source'               => 'one_time',
				'payment_intent_id'    => $transaction_id,
				'transaction_recorded' => $recorded,
				'source_post_id'       => (int) ( $payment_intent['metadata']['source_post_id'] ?? 0 ),
			)
		);
	}

	/**
	 * Extract the transaction ID from a subscription's latest invoice.
	 *
	 * @param array<string,mixed> $subscription Stripe subscription object.
	 * @param mixed               $invoice      Latest invoice (array or string).
	 * @return string Transaction ID string.
	 */
	private function transaction_id_from_subscription( array $subscription, mixed $invoice ): string {
		if ( is_array( $invoice ) && ! empty( $invoice['payment_intent'] ) ) {
			return is_array( $invoice['payment_intent'] )
				? (string) ( $invoice['payment_intent']['id'] ?? '' )
				: (string) $invoice['payment_intent'];
		}
		if ( is_array( $invoice ) && ! empty( $invoice['id'] ) ) {
			return (string) $invoice['id'];
		}

		return (string) ( $subscription['id'] ?? '' );
	}

	/**
	 * Append a single-use login token to a succeeded response so the JS
	 * redirect URL can log the user in automatically on the destination page.
	 *
	 * @param array<string,mixed> $response Response array to augment.
	 * @param int                 $user_id  WordPress user ID.
	 * @return array<string,mixed> Response with login_token added.
	 */
	private function with_login_token( array $response, int $user_id ): array {
		if ( $user_id > 0 ) {
			$token                   = RestController::create_login_token( $user_id );
			$response['login_token'] = $token;
		}
		return $response;
	}

	/**
	 * Extract a human-readable error message from a Stripe API error response.
	 *
	 * @param array<string,mixed> $response Stripe API response.
	 * @param string              $fallback Fallback message if none found.
	 * @return string Error message.
	 */
	private function stripe_error_message( array $response, string $fallback ): string {
		$error = $response['error'] ?? null;
		if ( is_array( $error ) && ! empty( $error['message'] ) ) {
			return (string) $error['message'];
		}
		if ( is_string( $error ) && '' !== $error ) {
			return $error;
		}

		return $fallback;
	}

	/**
	 * Stripe Tax for one-off charges.
	 *
	 * @return OneOffTax
	 */
	private function one_off_tax(): OneOffTax {
		return new OneOffTax( $this->stripe, $this->settings );
	}

	/**
	 * The tax on a one-off level charge, or null when it isn't taxed.
	 *
	 * @param Level  $level       Level.
	 * @param int    $amount      Cents before tax.
	 * @param string $postal_code    The card's postal code, when the form has its own field.
	 * @param string $payment_method The card, whose billing address is used otherwise.
	 * @return array{id:string,amount_total:int,tax:int}|null
	 */
	private function one_off_tax_for( Level $level, int $amount, string $postal_code, string $payment_method = '' ): ?array {
		if ( ! $this->level_is_taxable( $level ) ) {
			return null;
		}
		$address = array( 'postal_code' => $postal_code );
		if ( '' === trim( $postal_code ) && '' !== $payment_method ) {
			// The Payment Element asks for the postal code itself.
			$pm      = $this->stripe->request( 'GET', 'payment_methods/' . rawurlencode( $payment_method ), array() );
			$address = array_map( 'strval', (array) ( $pm['billing_details']['address'] ?? array() ) );
		}
		$tax = $this->one_off_tax();
		return $tax->calculate(
			(string) $level->currency,
			array(
				array(
					'amount'    => $amount,
					'tax_code'  => $tax->level_code(),
					'reference' => 'level-' . $level->id,
				),
			),
			$address
		);
	}

	/**
	 * Whether Stripe Tax should be applied to a checkout for this level.
	 *
	 * Requires Stripe Tax to be enabled, and excludes pay-what-you-want
	 * (donation) levels by default: a donation has no fixed product price and is
	 * typically a contribution rather than a taxable sale, so requiring a
	 * tax-resolvable address would needlessly block checkout. Publishers can
	 * override per level via the `ppaccess_level_taxable` filter.
	 *
	 * @param Level $level Subscription level.
	 * @return bool
	 */
	private function level_is_taxable( Level $level ): bool {
		$taxable = (bool) $this->settings->get( 'stripe_tax_enabled' ) && ! $level->custom_amount_active();
		return (bool) apply_filters( 'ppaccess_level_taxable', $taxable, $level );
	}

	/**
	 * Translate a Stripe automatic-tax location failure into an actionable
	 * validation error pointing at the postal-code field.
	 *
	 * When Stripe Tax is enabled and the customer's address cannot be resolved
	 * to a tax jurisdiction (e.g. a nonexistent US ZIP code), Stripe rejects the
	 * subscription/payment request outright. The generic failure message ("Could
	 * not start subscription.") gives the customer no way to recover, so surface a
	 * clear message asking them to correct the ZIP code instead.
	 *
	 * @param array<string,mixed> $response Stripe API response.
	 * @throws OperationException When the error is a tax-location failure.
	 */
	private function throw_if_tax_location_error( array $response ): void {
		$error = $response['error'] ?? null;
		if ( ! is_array( $error ) ) {
			return;
		}

		$code                  = isset( $error['code'] ) ? (string) $error['code'] : '';
		$message               = isset( $error['message'] ) ? strtolower( (string) $error['message'] ) : '';
		$is_tax_location_error = ( 'customer_tax_location_invalid' === $code )
			|| ( false !== strpos( $message, 'tax location' ) )
			|| ( false !== strpos( $message, 'postal code' ) && false !== strpos( $message, 'tax' ) );

		if ( ! $is_tax_location_error ) {
			return;
		}

		throw new OperationException(
			'ppaccess_tax_location_invalid',
			__( 'We couldn\'t calculate tax for that address. Please double-check your ZIP / postal code and country, then try again.', 'paywallproject' ),
			400,
			array( 'fields' => array( 'address_postal_code', 'shipping_postal_code' ) )
		);
	}
}
