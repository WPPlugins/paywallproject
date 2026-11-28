<?php
/**
 * Stripe gateway. Calls the Stripe SDK if available; otherwise falls back to
 * direct REST calls so the plugin can run without Composer install in dev.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Gateways\Stripe;

use PaywallProjectAccess\Subscriptions\PlanChangeBilling;
use PaywallProjectAccess\Domain\Level;
use PaywallProjectAccess\Subscriptions\AddOns;
use PaywallProjectAccess\Gateways\Gateway;
use PaywallProjectAccess\Subscriptions\CouponDuration;
use PaywallProjectAccess\Support\Settings;

/**
 * Stripe gateway. Calls the Stripe SDK if available; otherwise falls back to
 * direct REST calls so the plugin can run without Composer install in dev.
 *
 * @package PaywallProjectAccess
 */
final class StripeGateway implements Gateway {

	/**
	 * Constructor.
	 *
	 * @param Settings    $settings      Settings.
	 * @param string|null $mode_override Stripe mode for an event that may differ from the admin setting.
	 */
	public function __construct(
		private readonly Settings $settings,
		private readonly ?string $mode_override = null
	) {}

	/**
	 * The one POST that is safe to retry without a key: it previews an invoice
	 * and creates nothing.
	 */
	private const PREVIEW_ENDPOINT = 'invoices/create_preview';

	/**
	 * Cached platform connection for the current request.
	 *
	 * @var PlatformConnection|null
	 */
	private ?PlatformConnection $connection = null;

	/**
	 * Whether the connection lookup has run. Distinguishes "no connection" from
	 * "not looked yet", which a null alone cannot.
	 *
	 * @var bool
	 */
	private bool $connection_resolved = false;

	/**
	 * Get gateway ID.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'stripe';
	}

	/**
	 * Get gateway label.
	 *
	 * @return string
	 */
	public function label(): string {
		return 'Stripe';
	}

	/**
	 * Check if gateway is configured.
	 *
	 * Two ways to be: connected to the PaywallProject platform, or holding your
	 * own keys. A connected site has no secret key of its own, so asking only
	 * about that would report every connected publisher as unconfigured and turn
	 * their paywall off.
	 *
	 * @return bool
	 */
	public function is_configured(): bool {
		if ( $this->platform_connection() instanceof PlatformConnection ) {
			return true;
		}

		return '' !== $this->secret_key();
	}

	/**
	 * Get mode.
	 *
	 * @return string
	 */
	public function mode(): string {
		if ( null !== $this->mode_override ) {
			return 'live' === $this->mode_override ? 'live' : 'test';
		}

		return 'live' === $this->settings->get( 'stripe_mode', 'test' ) ? 'live' : 'test';
	}

	/**
	 * The platform connection for the current mode, or null when the site
	 * charges through its own Stripe account.
	 *
	 * Resolved once per request. A connection is not going to appear or vanish
	 * part way through one, and secret_key() is called on nearly every path.
	 *
	 * @return PlatformConnection|null
	 */
	public function platform_connection(): ?PlatformConnection {
		if ( ! $this->connection_resolved ) {
			$this->connection          = PlatformConnection::for_mode( $this->mode() );
			$this->connection_resolved = true;
		}
		return $this->connection;
	}

	/**
	 * Get publishable key.
	 *
	 * @return string
	 */
	public function publishable_key(): string {
		$connection = $this->platform_connection();
		if ( $connection instanceof PlatformConnection && '' !== $connection->publishable_key ) {
			return self::key_for_mode( $connection->publishable_key, $this->mode() );
		}

		$key = 'live' === $this->mode() ? 'stripe_live_publishable' : 'stripe_test_publishable';
		return self::key_for_mode( $this->configured_key( $key, 'publishable_key' ), $this->mode() );
	}

	/**
	 * A Stripe key, or nothing when it belongs to the other mode.
	 *
	 * Stripe says which mode a key is for in its own prefix, and nothing here
	 * used to read it. A live key sitting in the test slot — mis-pasted, copied
	 * by a migration, or handed over by a mis-configured platform — was used as
	 * given, so a site set to Test built a live payment and Stripe refused the
	 * test card. The dangerous half of that is quieter: a real card on a site
	 * the publisher believed was in test mode would have been charged.
	 *
	 * Refusing the key leaves the site reporting Stripe as unconfigured, which
	 * is the honest answer and the safe one.
	 *
	 * Keys whose prefix says nothing (restricted keys from other tooling, or
	 * formats Stripe has yet to invent) are passed through rather than guessed
	 * at.
	 *
	 * @param string $key  Key as configured.
	 * @param string $mode Mode the site is in.
	 * @return string The key, or '' when it contradicts the mode.
	 */
	private static function key_for_mode( string $key, string $mode ): string {
		if ( '' === $key ) {
			return '';
		}

		$is_test = str_contains( $key, '_test_' );
		$is_live = str_contains( $key, '_live_' );

		if ( ! $is_test && ! $is_live ) {
			return $key;
		}

		return ( 'live' === $mode ) === $is_live ? $key : '';
	}

	/**
	 * Get secret key.
	 *
	 * When the site is connected to the platform, this is the platform's key
	 * rather than the publisher's own. Requests signed with it name the
	 * publisher's account in a Stripe-Account header instead, which is what
	 * makes an application fee possible.
	 *
	 * @return string
	 */
	public function secret_key(): string {
		// A connected site holds no Stripe secret at all — the hub signs its
		// requests. Returning empty is correct rather than a gap: request()
		// never reaches this path when connected, and anything else asking for
		// a secret key should get the truth, which is that there isn't one.
		if ( $this->platform_connection() instanceof PlatformConnection ) {
			return '';
		}

		$key = 'live' === $this->mode() ? 'stripe_live_secret' : 'stripe_test_secret';
		return self::key_for_mode( $this->configured_key( $key, 'secret_key' ), $this->mode() );
	}

	/**
	 * The connected Stripe account, or an empty string when not connected.
	 *
	 * Stripe.js needs this alongside the publishable key: a direct charge is
	 * created on the publisher's account, and the browser has to say so, or
	 * Elements builds a payment for the platform's account instead.
	 *
	 * @return string
	 */
	public function connected_account_id(): string {
		$connection = $this->platform_connection();
		return $connection instanceof PlatformConnection ? $connection->account_id : '';
	}

	/**
	 * Whether the site holds its own Stripe secret key in either mode.
	 *
	 * Deliberately ignores any platform connection: this answers "was this site
	 * already charging on its own before Connect existed", which is what decides
	 * whether offering Connect would be a change of terms rather than a setup
	 * step. Either mode counts: a publisher with live keys sitting in test mode
	 * still has their own arrangement, and must still see the key fields.
	 *
	 * @return bool
	 */
	public function has_own_secret_key(): bool {
		foreach ( array( 'stripe_test_secret', 'stripe_live_secret' ) as $key ) {
			if ( '' !== (string) $this->settings->get( $key, '' ) ) {
				return true;
			}
		}

		$legacy = $this->settings->get( 'stripe', array() );
		return is_array( $legacy ) && '' !== trim( (string) ( $legacy['secret_key'] ?? '' ) );
	}

	/**
	 * Whether the site holds its own Stripe secret key in one named mode.
	 *
	 * The mode-scoped question, which is a different one from
	 * has_own_secret_key(). That asks whether the publisher has an arrangement
	 * of their own at all; this asks whether the named mode could take a payment
	 * on its own keys right now.
	 *
	 * A legacy nested key names the mode it belongs to and counts for that mode
	 * only. When it names none, it belongs to the mode the site is set to, which
	 * is the same rule secret_key() reads it under — a key that would not be
	 * used in a mode must not report that mode as working.
	 *
	 * @param string $mode Stripe mode, 'live' or 'test'.
	 * @return bool
	 */
	public function has_own_secret_key_for_mode( string $mode ): bool {
		$mode     = 'live' === $mode ? 'live' : 'test';
		$flat_key = 'live' === $mode ? 'stripe_live_secret' : 'stripe_test_secret';

		return '' !== $this->configured_key( $flat_key, 'secret_key', $mode );
	}

	/**
	 * Get webhook secret.
	 *
	 * @return string
	 */
	public function webhook_secret(): string {
		$key = 'live' === $this->mode() ? 'stripe_live_webhook_secret' : 'stripe_test_webhook_secret';
		return $this->configured_key( $key, 'webhook_secret' );
	}

	/**
	 * Get configured key.
	 *
	 * @param string      $flat_key Flat key.
	 * @param string      $legacy_key Legacy key.
	 * @param string|null $mode Mode to read for. Defaults to the site's mode.
	 * @return string
	 */
	private function configured_key( string $flat_key, string $legacy_key, ?string $mode = null ): string {
		$mode  = $mode ?? $this->mode();
		$value = (string) $this->settings->get( $flat_key, '' );
		if ( '' !== $value ) {
			return $value;
		}

		$legacy = $this->settings->get( 'stripe', array() );
		if ( ! is_array( $legacy ) ) {
			return '';
		}

		$legacy_mode = (string) ( $legacy['mode'] ?? $this->mode() );
		if ( $legacy_mode !== $mode ) {
			return '';
		}

		return sanitize_text_field( (string) ( $legacy[ $legacy_key ] ?? '' ) );
	}

	/**
	 * Create checkout session.
	 *
	 * @param int         $user_id         User ID.
	 * @param Level       $level           Subscription level.
	 * @param array       $args            Additional arguments.
	 * @param string|null $idempotency_key Stripe idempotency key.
	 * @return array
	 */
	public function create_checkout_session( int $user_id, Level $level, array $args = array(), ?string $idempotency_key = null ): array {
		$user        = get_user_by( 'id', $user_id );
		$customer_id = $user ? (string) get_user_meta( $user_id, '_ppaccess_subscriber_id', true ) : '';
		if ( $user && '' === $customer_id ) {
			// A session opened for a customer can be found by that customer at
			// Stripe, which abandoned-checkout recovery relies on. If Stripe
			// won't make one, the session goes by address alone, as before.
			$customer_id = $this->create_hosted_customer( $user, self::sub_key( $idempotency_key, 'customer' ) );
		}
		if ( ! empty( $args['addon'] ) && '' === $customer_id ) {
			return array( 'error' => array( 'message' => __( 'Could not start checkout.', 'paywallproject' ) ) );
		}
		$success_url = $args['success_url'] ?? add_query_arg( 'ppaccess_subscribed', 1, home_url( '/' ) );
		$cancel_url  = $args['cancel_url'] ?? home_url( '/' );

		$body = array(
			'mode'                    => $level->recurring ? 'subscription' : 'payment',
			'success_url'             => $success_url,
			'cancel_url'              => $cancel_url,
			'allow_promotion_codes'   => 'true',
			'customer_email'          => $user ? $user->user_email : '',
			'line_items[0][quantity]' => 1,
		);

		// Donation / pay-what-you-want levels charge a buyer-entered amount, so
		// they cannot use the level's fixed Stripe price — fall through to
		// dynamic price_data with the resolved amount.
		$custom_amount_cents = (int) ( $args['custom_amount_cents'] ?? 0 );
		$use_custom_amount   = $level->custom_amount_active() && $custom_amount_cents > 0;

		if ( $level->stripe_price_id && ! $use_custom_amount ) {
			$body['line_items[0][price]'] = $level->stripe_price_id;
		} else {
			$body['line_items[0][price_data][currency]']           = strtolower( $level->currency );
			$body['line_items[0][price_data][unit_amount]']        = $use_custom_amount ? $custom_amount_cents : (int) round( $level->price * 100 );
			$body['line_items[0][price_data][product_data][name]'] = $level->name;
			if ( $level->recurring ) {
				$body['line_items[0][price_data][recurring][interval]']       = $level->interval;
				$body['line_items[0][price_data][recurring][interval_count]'] = max( 1, $level->interval_count );
			}
		}

		// Extras bought with the plan: one line each on Stripe's page.
		$extra_line = 1;
		foreach ( array_filter( (array) ( $args['extra_prices'] ?? array() ) ) as $extra_price ) {
			if ( is_array( $extra_price ) ) {
				// A product on sale: its own product at the sale price.
				$body[ 'line_items[' . $extra_line . '][price_data][product]' ]     = (string) ( $extra_price['product'] ?? '' );
				$body[ 'line_items[' . $extra_line . '][price_data][unit_amount]' ] = (int) ( $extra_price['unit_amount'] ?? 0 );
				$body[ 'line_items[' . $extra_line . '][price_data][currency]' ]    = (string) ( $extra_price['currency'] ?? '' );
			} else {
				$body[ 'line_items[' . $extra_line . '][price]' ] = (string) $extra_price;
			}
			$body[ 'line_items[' . $extra_line . '][quantity]' ] = 1;
			++$extra_line;
		}
		if ( ! empty( $args['extra_order_ids'] ) ) {
			$body['metadata[ppaccess_extra_orders]'] = implode( ',', array_map( 'absint', (array) $args['extra_order_ids'] ) );
		}
		// Other levels ticked as add-ons start on the saved card afterwards.
		if ( ! empty( $args['addon_level_ids'] ) ) {
			$body['metadata[ppaccess_addon_levels]'] = implode( ',', array_map( 'absint', (array) $args['addon_level_ids'] ) );
		}

		if ( 'paid_delay' === $level->trial_type && $level->trial_period_count > 0 && $level->recurring ) {
			$trial_end = strtotime( '+' . $level->trial_period_count . ' ' . $level->trial_period_unit );
			if ( $trial_end ) {
				$body['subscription_data[trial_end]'] = $trial_end;
			}
			if ( $level->trial_amount > 0 ) {
				$body['subscription_data[add_invoice_items][0][price_data][currency]']    = strtolower( $level->currency );
				$body['subscription_data[add_invoice_items][0][price_data][unit_amount]'] = (int) round( $level->trial_amount * 100 );
				if ( ! empty( $level->stripe_product_id ) ) {
					$body['subscription_data[add_invoice_items][0][price_data][product]'] = $level->stripe_product_id;
				}
				$body['subscription_data[add_invoice_items][0][quantity]'] = 1;
			}
		} elseif ( $level->trial_days > 0 && $level->recurring ) {
			$body['subscription_data[trial_period_days]'] = $level->trial_days;
		}

		if ( ! empty( $args['stripe_coupon_id'] ) ) {
			unset( $body['allow_promotion_codes'] );
			$body['discounts[0][coupon]'] = (string) $args['stripe_coupon_id'];
		}

		if ( '' !== $customer_id ) {
			unset( $body['customer_email'] );
			$body['customer'] = $customer_id;
		}

		$body['metadata[user_id]']  = $user_id;
		$body['metadata[level_id]'] = $level->id;
		$source_post_id             = (int) ( $args['source_post_id'] ?? 0 );
		if ( $source_post_id > 0 ) {
			$body['metadata[source_post_id]'] = $source_post_id;
			if ( $level->recurring ) {
				$body['subscription_data[metadata][source_post_id]'] = $source_post_id;
			} else {
				$body['payment_intent_data[metadata][source_post_id]'] = $source_post_id;
			}
		}
		if ( ! empty( $args['coupon_id'] ) ) {
			$body['metadata[coupon_id]']   = (int) $args['coupon_id'];
			$body['metadata[coupon_code]'] = (string) ( $args['coupon_code'] ?? '' );
			if ( $level->recurring ) {
				$body['subscription_data[metadata][coupon_id]']   = (int) $args['coupon_id'];
				$body['subscription_data[metadata][coupon_code]'] = (string) ( $args['coupon_code'] ?? '' );
			} else {
				$body['payment_intent_data[metadata][coupon_id]']   = (int) $args['coupon_id'];
				$body['payment_intent_data[metadata][coupon_code]'] = (string) ( $args['coupon_code'] ?? '' );
			}
		}

		// The PaymentIntent or subscription Stripe makes from the session
		// carries the reader too, so Stripe's search finds it by user_id long
		// after the session is gone, whatever customer or address it is under.
		// The reader's open abandoned checkout, if any, tags both as well
		// (ppaccess_checkout_payment_metadata, as inline checkout does), with
		// keys the session doesn't already use, so it can't overwrite the
		// plugin's own.
		$child                                  = $level->recurring ? 'subscription_data' : 'payment_intent_data';
		$body[ $child . '[metadata][user_id]' ] = $user_id;
		if ( ! empty( $args['addon'] ) ) {
			$body[ 'metadata[' . AddOns::META_KEY . ']' ]            = $level->id;
			$body[ $child . '[metadata][level_id]' ]                 = $level->id;
			$body[ $child . '[metadata][' . AddOns::META_KEY . ']' ] = $level->id;
			$args['_skip_checkout_tags']                             = true;
		}
		foreach ( empty( $args['_skip_checkout_tags'] ) ? (array) apply_filters( 'ppaccess_checkout_payment_metadata', array(), $user_id ) : array() as $key => $value ) {
			if ( is_string( $key ) && 1 === preg_match( '/^[a-z0-9_]{1,40}$/', $key ) && is_scalar( $value ) && ! isset( $body[ 'metadata[' . $key . ']' ] ) ) {
				$body[ 'metadata[' . $key . ']' ]            = substr( (string) $value, 0, 500 );
				$body[ $child . '[metadata][' . $key . ']' ] = substr( (string) $value, 0, 500 );
			}
		}

		// If the level has shipping enabled, tell Stripe Checkout to collect a shipping address.
		// When a specific country preset is set on the level we restrict collection to that country.
		// Otherwise we allow all Stripe-supported countries by omitting the allowed_countries filter.
		$level_form_fields   = is_array( $args['level_form_fields'] ?? null ) ? $args['level_form_fields'] : array();
		$shipping_visibility = $level_form_fields['shipping'] ?? 'hidden';
		if ( in_array( $shipping_visibility, array( 'optional', 'required' ), true ) ) {
			$preset_country = strtoupper( sanitize_text_field( (string) ( $level_form_fields['shipping_default_country'] ?? '' ) ) );
			if ( '' !== $preset_country ) {
				// Restrict shipping collection to the preset country.
				$body['shipping_address_collection[allowed_countries][0]'] = $preset_country;
			} else {
				// No country restriction: use a broad set of common countries.
				// Stripe requires at least one entry; 'AC' is not valid — pass the wildcard via all ISO codes.
				// is impractical in form-encoded POST, so we use a representative large set.
				foreach ( array( 'US', 'CA', 'GB', 'AU', 'DE', 'FR', 'JP', 'MX', 'BR', 'IN', 'SG', 'NZ', 'IE', 'NL', 'SE', 'NO', 'DK', 'FI', 'CH', 'AT', 'BE', 'PT', 'ES', 'IT', 'PL', 'CZ', 'HU', 'RO', 'SK', 'HR', 'BG', 'GR', 'LT', 'LV', 'EE', 'SI', 'LU', 'MT', 'CY', 'ZA', 'NG', 'KE', 'GH', 'TZ', 'UG', 'RW', 'AE', 'SA', 'IL', 'TR', 'KR', 'TH', 'VN', 'PH', 'ID', 'MY', 'TW', 'HK', 'AR', 'CL', 'CO', 'PE', 'EC', 'BO', 'PY', 'UY', 'CR', 'PA', 'GT', 'HN', 'SV', 'DO', 'JM', 'TT', 'NZ' ) as $i => $iso ) {
					$body[ 'shipping_address_collection[allowed_countries][' . $i . ']' ] = $iso;
				}
			}
		}

		// Donations / pay-what-you-want levels are non-taxable by default (see
		// ppaccess_level_taxable), so Stripe Tax isn't applied and a missing or
		// unresolvable address won't block the hosted checkout.
		$tax_enabled = (bool) apply_filters(
			'ppaccess_level_taxable',
			(bool) $this->settings->get( 'stripe_tax_enabled' ) && ! $level->custom_amount_active(),
			$level
		);
		if ( $tax_enabled ) {
			$body['automatic_tax[enabled]'] = 'true';
			if ( $level->recurring ) {
				$body['subscription_data[automatic_tax][enabled]'] = 'true';
			}
			if ( isset( $body['customer'] ) ) {
				// Stripe Tax reads an existing customer's address. Without
				// these, Checkout can't use the one the reader types in.
				$body['customer_update[address]'] = 'auto';
				if ( isset( $body['shipping_address_collection[allowed_countries][0]'] ) ) {
					$body['customer_update[shipping]'] = 'auto';
				}
			}
		}

		// No application fee is set here. On a connected site the hub adds it,
		// from the rate it holds for this publisher — and strips any fee this
		// side tried to send. That is what makes the fee something PaywallProject
		// controls rather than something a publisher can edit out of a plugin
		// running on their own server.
		$response = $this->request( 'POST', 'checkout/sessions', $body, $idempotency_key );
		return is_array( $response ) ? $response : array();
	}

	/**
	 * Make the Stripe customer a hosted checkout opens its session for, and
	 * keep it on the account as inline checkout does.
	 *
	 * @param \WP_User    $user            Reader.
	 * @param string|null $idempotency_key Stripe idempotency key.
	 * @return string Customer ID, or '' when Stripe didn't make one.
	 */
	private function create_hosted_customer( \WP_User $user, ?string $idempotency_key ): string {
		$payload = array(
			'email'             => (string) $user->user_email,
			'metadata[user_id]' => (int) $user->ID,
		);
		$name    = trim( (string) get_user_meta( (int) $user->ID, 'first_name', true ) . ' ' . (string) get_user_meta( (int) $user->ID, 'last_name', true ) );
		if ( '' !== $name ) {
			$payload['name'] = $name;
		}
		$customer = $this->request( 'POST', 'customers', $payload, $idempotency_key );
		$id       = (string) ( $customer['id'] ?? '' );
		if ( ! empty( $customer['error'] ) || 1 !== preg_match( '/^cus_[A-Za-z0-9]+$/', $id ) ) {
			return '';
		}
		update_user_meta( (int) $user->ID, '_ppaccess_subscriber_id', $id );
		return $id;
	}

	/**
	 * Retrieve a subscription from Stripe.
	 *
	 * @param string $subscription_id Subscription ID.
	 * @return array
	 */
	public function retrieve_subscription( string $subscription_id ): array {
		if ( '' === $subscription_id ) {
			return array();
		}
		return $this->request_idempotent( 'GET', 'subscriptions/' . rawurlencode( $subscription_id ), array() );
	}

	/**
	 * Retrieve an invoice from Stripe.
	 *
	 * @param string $invoice_id Invoice ID.
	 * @return array
	 */
	public function retrieve_invoice( string $invoice_id ): array {
		if ( '' === $invoice_id ) {
			return array();
		}
		return $this->request_idempotent( 'GET', 'invoices/' . rawurlencode( $invoice_id ), array() );
	}

	/**
	 * @param string                     $subscription_id    Subscription ID.
	 * @param string|array<string,mixed> $new_price    New price ID, or inline price data from price_data_for().
	 * @param string                     $surcharge_price_id Optional surcharge price ID.
	 * @param string                     $stripe_coupon_id   Optional Stripe coupon ID.
	 * @param int                        $proration_date     Timestamp to prorate at; 0 means now.
	 * @param array<string,mixed>        $subscription       The subscription, when the caller already fetched it.
	 * @param string                     $billing_mode Billing mode.
	 * @return array
	 */
	public function preview_proration( string $subscription_id, string|array $new_price, string $surcharge_price_id = '', string $stripe_coupon_id = '', int $proration_date = 0, array $subscription = array(), string $billing_mode = PlanChangeBilling::PRORATE ): array {
		if ( '' === $subscription_id || array() === $new_price || '' === $new_price ) {
			return array();
		}

		$sub = empty( $subscription['items']['data'][0]['id'] ) ? $this->retrieve_subscription( $subscription_id ) : $subscription;
		if ( empty( $sub['items']['data'][0]['id'] ) ) {
			return array();
		}

		$existing_items = (array) ( $sub['items']['data'] ?? array() );

		$body = array(
			'subscription'                       => $subscription_id,
			'subscription_details[items][0][id]' => (string) $existing_items[0]['id'],
		);
		foreach ( PlanChangeBilling::stripe_parameters( $billing_mode, $proration_date ) as $field => $value ) {
			$body[ "subscription_details[{$field}]" ] = $value;
		}
		if ( is_string( $new_price ) ) {
			$body['subscription_details[items][0][price]'] = $new_price;
		} else {
			foreach ( $new_price as $field => $value ) {
				$body[ "subscription_details[items][0][price_data][{$field}]" ] = $value;
			}
		}

		if ( '' !== $surcharge_price_id ) {
			$body['subscription_details[items][1][price]'] = $surcharge_price_id;
			foreach ( array_slice( $existing_items, 1 ) as $i => $item ) {
				$idx = $i + 2;
				$body[ "subscription_details[items][{$idx}][id]" ]      = (string) $item['id'];
				$body[ "subscription_details[items][{$idx}][deleted]" ] = 'true';
			}
		} else {
			foreach ( array_slice( $existing_items, 1 ) as $i => $item ) {
				$idx = $i + 1;
				$body[ "subscription_details[items][{$idx}][id]" ]      = (string) $item['id'];
				$body[ "subscription_details[items][{$idx}][deleted]" ] = 'true';
			}
		}

		if ( '' !== $stripe_coupon_id ) {
			// On invoices/create_preview the coupon is a TOP-LEVEL discounts[]
			// parameter, not a child of subscription_details (there is no
			// subscription_details[discounts] or subscription_details[coupon] —
			// both return "Received unknown parameter"). Per Stripe's docs this
			// top-level discounts array applies to coupons on the subscription
			// as well as the invoice, which is exactly the proration preview.
			$body['discounts[0][coupon]'] = $stripe_coupon_id;
		}

		// create_preview is read-only despite being a POST, so it is safe to
		// retry on a transient failure.
		return $this->request_idempotent( 'POST', 'invoices/create_preview', $body );
	}

	/**
	 * @param string              $subscription_id  Subscription ID.
	 * @param string              $new_price_id     New price ID.
	 * @param int                 $level_id         Level ID to store in subscription metadata (0 = skip).
	 * @param string              $stripe_coupon_id Optional Stripe coupon ID.
	 * @param bool                $remove_discount  Whether to remove the existing discount.
	 * @param string|null         $idempotency_key Stripe idempotency key.
	 * @param int                 $proration_date  Timestamp to prorate at; 0 means now.
	 * @param array<string,mixed> $subscription The subscription, when the caller already fetched it.
	 * @param string              $billing_mode Billing mode.
	 * @return array
	 */
	public function update_subscription_price( string $subscription_id, string $new_price_id, int $level_id = 0, string $stripe_coupon_id = '', bool $remove_discount = false, ?string $idempotency_key = null, int $proration_date = 0, array $subscription = array(), string $billing_mode = PlanChangeBilling::PRORATE ): array {
		return $this->update_subscription_items( $subscription_id, $new_price_id, '', $level_id, $stripe_coupon_id, $remove_discount, $idempotency_key, $proration_date, $subscription, $billing_mode );
	}

	/**
	 * Update subscription items: swap the base price and add/remove a surcharge item.
	 *
	 * Retrieves current subscription items so it can supply their IDs when
	 * updating (required by Stripe). Any existing second item is deleted when
	 * $surcharge_price_id is empty; if provided, a second item is added or
	 * updated.
	 *
	 * @param string              $subscription_id   Stripe subscription ID.
	 * @param string              $new_price_id      New base price ID.
	 * @param string              $surcharge_price_id Surcharge price ID, or '' to remove surcharge item.
	 * @param int                 $level_id          Level ID for metadata.
	 * @param string              $stripe_coupon_id  Optional Stripe coupon ID.
	 * @param bool                $remove_discount   Whether to remove the existing discount.
	 * @param string|null         $idempotency_key Stripe idempotency key.
	 * @param int                 $proration_date  Timestamp to prorate at; 0 means now. A commit passes its preview's date so both see the same proration.
	 * @param array<string,mixed> $subscription The subscription, when the caller already fetched it.
	 * @param string              $billing_mode Billing mode.
	 * @return array Stripe subscription response.
	 */
	public function update_subscription_items( string $subscription_id, string $new_price_id, string $surcharge_price_id = '', int $level_id = 0, string $stripe_coupon_id = '', bool $remove_discount = false, ?string $idempotency_key = null, int $proration_date = 0, array $subscription = array(), string $billing_mode = PlanChangeBilling::PRORATE ): array {
		if ( '' === $subscription_id || '' === $new_price_id ) {
			return array();
		}

		$sub = empty( $subscription['items']['data'][0]['id'] ) ? $this->retrieve_subscription( $subscription_id ) : $subscription;
		if ( empty( $sub['items']['data'][0]['id'] ) ) {
			return array();
		}

		$items       = (array) ( $sub['items']['data'] ?? array() );
		$base_item   = (string) $items[0]['id'];
		$second_item = isset( $items[1]['id'] ) ? (string) $items[1]['id'] : '';
		$extra_items = array_slice( $items, 1 );

		$body  = array(
			'items[0][id]'         => $base_item,
			'items[0][price]'      => $new_price_id,
			'cancel_at_period_end' => 'false',
		);
		$body += PlanChangeBilling::stripe_parameters( $billing_mode, $proration_date );
		if ( $level_id > 0 ) {
			$body['metadata[level_id]'] = $level_id;
		}
		if ( '' !== $stripe_coupon_id ) {
			$body['discounts[0][coupon]'] = $stripe_coupon_id;
		} elseif ( $remove_discount ) {
			// Explicitly clear any existing discount — Stripe keeps it otherwise.
			$body['discounts'] = '';
		}

		// Mirror preview_proration(): one surcharge item at most, every other
		// extra item removed, so the preview and the invoice see the same items.
		$next = 1;
		if ( '' !== $surcharge_price_id ) {
			if ( '' !== $second_item ) {
				$body['items[1][id]'] = $second_item;
				$extra_items          = array_slice( $items, 2 );
			}
			$body['items[1][price]'] = $surcharge_price_id;
			$next                    = 2;
		}
		foreach ( $extra_items as $item ) {
			$body[ "items[{$next}][id]" ]      = (string) $item['id'];
			$body[ "items[{$next}][deleted]" ] = 'true';
			++$next;
		}

		return $this->request(
			'POST',
			'subscriptions/' . rawurlencode( $subscription_id ),
			$body,
			$idempotency_key
		);
	}

	/**
	 * Add or replace the surcharge item on an existing subscription WITHOUT
	 * touching the base plan price. Used for same-plan re-subscribes where
	 * only the surcharge needs to change; avoids a spurious full-plan charge
	 * that would occur if we sent item[0][price] through update_subscription_items.
	 *
	 * @param string      $subscription_id   Stripe subscription ID.
	 * @param string      $surcharge_price_id Surcharge price ID to add/replace, or '' to remove.
	 * @param string|null $idempotency_key Stripe idempotency key.
	 * @return array Stripe subscription response.
	 */
	public function update_surcharge_only( string $subscription_id, string $surcharge_price_id, ?string $idempotency_key = null ): array {
		if ( '' === $subscription_id ) {
			return array();
		}

		$sub = $this->retrieve_subscription( $subscription_id );
		if ( empty( $sub['items']['data'] ) ) {
			return array();
		}

		$items       = (array) ( $sub['items']['data'] ?? array() );
		$second_item = isset( $items[1]['id'] ) ? (string) $items[1]['id'] : '';

		$body = array(
			'proration_behavior'   => 'always_invoice',
			'proration_date'       => time(),
			'cancel_at_period_end' => 'false',
		);

		if ( '' !== $surcharge_price_id ) {
			if ( '' !== $second_item ) {
				$body['items[0][id]']    = $second_item;
				$body['items[0][price]'] = $surcharge_price_id;
			} else {
				$body['items[0][price]'] = $surcharge_price_id;
			}
		} elseif ( '' !== $second_item ) {
			$body['items[0][id]']      = $second_item;
			$body['items[0][deleted]'] = 'true';
		} else {
			// Nothing to change.
			return $sub;
		}

		return $this->request(
			'POST',
			'subscriptions/' . rawurlencode( $subscription_id ),
			$body,
			$idempotency_key
		);
	}

	/**
	 * Delete a subscription's discount.
	 *
	 * @param string      $subscription_id Subscription ID.
	 * @param string|null $idempotency_key Stripe idempotency key.
	 * @return array Stripe response with the deleted discount or an error, or empty without a subscription ID.
	 */
	public function delete_subscription_discount( string $subscription_id, ?string $idempotency_key = null ): array {
		if ( '' === $subscription_id ) {
			return array();
		}
		return $this->request( 'DELETE', 'subscriptions/' . rawurlencode( $subscription_id ) . '/discount', array(), $idempotency_key );
	}

	/**
	 * Cancel subscription.
	 *
	 * @param string      $subscription_id Subscription ID.
	 * @param bool        $at_period_end   Whether to cancel at period end.
	 * @param string|null $idempotency_key Stripe idempotency key.
	 * @return array
	 */
	public function cancel_subscription( string $subscription_id, bool $at_period_end = true, ?string $idempotency_key = null ): array {
		if ( '' === $subscription_id ) {
			return array();
		}
		if ( $at_period_end ) {
			return $this->request( 'POST', 'subscriptions/' . rawurlencode( $subscription_id ), array( 'cancel_at_period_end' => 'true' ), $idempotency_key );
		}
		return $this->request( 'DELETE', 'subscriptions/' . rawurlencode( $subscription_id ), array(), $idempotency_key );
	}

	/**
	 * Attach a card the reader just entered to their customer, so a charge
	 * or subscription can use it.
	 *
	 * @param string      $payment_method_id Payment method.
	 * @param string      $customer_id       Customer.
	 * @param string|null $idempotency_key   Idempotency key.
	 * @return array<string,mixed>
	 */
	public function attach_payment_method( string $payment_method_id, string $customer_id, ?string $idempotency_key = null ): array {
		if ( '' === $payment_method_id || '' === $customer_id ) {
			return array();
		}
		return $this->request( 'POST', 'payment_methods/' . rawurlencode( $payment_method_id ) . '/attach', array( 'customer' => $customer_id ), $idempotency_key );
	}

	/**
	 * End a subscription now and credit its unused time to the customer's
	 * balance, which Stripe takes off their next invoice.
	 *
	 * @param string      $subscription_id Subscription.
	 * @param string|null $idempotency_key Idempotency key.
	 * @return array<string,mixed>
	 */
	public function cancel_subscription_with_credit( string $subscription_id, ?string $idempotency_key = null ): array {
		if ( '' === $subscription_id ) {
			return array();
		}
		return $this->request(
			'DELETE',
			'subscriptions/' . rawurlencode( $subscription_id ),
			array(
				'prorate'     => 'true',
				'invoice_now' => 'true',
			),
			$idempotency_key
		);
	}

	/**
	 * Resume subscription.
	 *
	 * @param string      $subscription_id Subscription ID.
	 * @param string|null $idempotency_key Stripe idempotency key.
	 * @return array
	 */
	public function resume_subscription( string $subscription_id, ?string $idempotency_key = null ): array {
		if ( '' === $subscription_id ) {
			return array();
		}
		return $this->request( 'POST', 'subscriptions/' . rawurlencode( $subscription_id ), array( 'cancel_at_period_end' => 'false' ), $idempotency_key );
	}

	/**
	 * List invoices for a subscription that are still payable — open (still
	 * awaiting payment/retries) or uncollectible (retries exhausted, but the
	 * hosted invoice link can still be paid manually).
	 *
	 * Used to void leftover invoices once the subscription itself is deleted,
	 * so a customer can't pay an old invoice after access has already been
	 * revoked.
	 *
	 * @param string $subscription_id Stripe subscription ID.
	 * @return array<int,array<string,mixed>> Invoice objects; empty on error.
	 */
	public function payable_invoices_for_subscription( string $subscription_id ): array {
		if ( '' === $subscription_id ) {
			return array();
		}
		$invoices = array();
		foreach ( array( 'open', 'uncollectible' ) as $status ) {
			$response = $this->request(
				'GET',
				'invoices',
				array(
					'subscription' => $subscription_id,
					'status'       => $status,
					'limit'        => 100,
				)
			);
			if ( ! empty( $response['data'] ) && is_array( $response['data'] ) ) {
				array_push( $invoices, ...$response['data'] );
			}
		}
		return $invoices;
	}

	/**
	 * Void an invoice, permanently closing it out. A voided invoice can never
	 * be paid — unlike open (still payable) or uncollectible (still payable via
	 * its hosted link), which is why this is used to finalize an invoice once
	 * the subscription behind it is gone and access has already been revoked.
	 *
	 * @param string      $invoice_id      Stripe invoice ID.
	 * @param string|null $idempotency_key Stripe idempotency key.
	 * @return array Stripe response.
	 */
	public function void_invoice( string $invoice_id, ?string $idempotency_key = null ): array {
		if ( '' === $invoice_id ) {
			return array();
		}
		return $this->request( 'POST', 'invoices/' . rawurlencode( $invoice_id ) . '/void', array(), $idempotency_key );
	}

	/**
	 * Apply a coupon/discount to an existing subscription without changing the price or triggering proration.
	 *
	 * @param string      $subscription_id Stripe subscription ID.
	 * @param string      $stripe_coupon_id Stripe coupon ID.
	 * @param string|null $idempotency_key  Stripe idempotency key.
	 * @return array Stripe subscription response.
	 */
	public function apply_coupon_to_subscription( string $subscription_id, string $stripe_coupon_id, ?string $idempotency_key = null ): array {
		if ( '' === $subscription_id || '' === $stripe_coupon_id ) {
			return array();
		}
		return $this->request(
			'POST',
			'subscriptions/' . rawurlencode( $subscription_id ),
			array( 'discounts[0][coupon]' => $stripe_coupon_id ),
			$idempotency_key
		);
	}

	/**
	 * Create a new subscription for an existing customer.
	 *
	 * @param string      $customer_id  Stripe customer ID.
	 * @param string      $price_id     Stripe price ID.
	 * @param int         $access_until    Optional first billing timestamp.
	 * @param string|null $idempotency_key Stripe idempotency key.
	 * @param int         $user_id         Reader, tagged as metadata[user_id] so Stripe's search finds it.
	 * @return array
	 */
	public function create_subscription( string $customer_id, string $price_id, int $access_until = 0, ?string $idempotency_key = null, int $user_id = 0 ): array {
		if ( '' === $customer_id || '' === $price_id ) {
			return array();
		}
		// A declined first charge otherwise leaves an incomplete subscription
		// and no error, which a caller would record as active. Staff start
		// these, so the customer is off session.
		$body = array(
			'customer'         => $customer_id,
			'items[0][price]'  => $price_id,
			'payment_behavior' => 'error_if_incomplete',
			'off_session'      => 'true',
			'expand[0]'        => 'latest_invoice',
		);
		if ( $user_id > 0 ) {
			$body['metadata[user_id]'] = $user_id;
		}
		if ( $access_until > time() ) {
			// Try billing_cycle_anchor first — keeps subscription active in Stripe.
			$body['billing_cycle_anchor'] = (string) $access_until;
			$body['proration_behavior']   = 'none';
			$result                       = $this->request( 'POST', 'subscriptions', $body, $idempotency_key );
			// If the date exceeds the plan's next natural billing date, fall back to trial_end.
			// Stripe rejects a reused key with a different body, so the fallback
			// gets its own key derived from the first.
			if ( ! empty( $result['error'] ) && false !== strpos( (string) ( $result['error']['message'] ?? '' ), 'billing_cycle_anchor' ) ) {
				unset( $body['billing_cycle_anchor'], $body['proration_behavior'] );
				$body['trial_end'] = (string) $access_until;
				$result            = $this->request( 'POST', 'subscriptions', $body, self::sub_key( $idempotency_key, 'trial' ) );
			}
			return $result;
		}
		return $this->request( 'POST', 'subscriptions', $body, $idempotency_key );
	}

	/**
	 * Update subscription period end.
	 *
	 * @param string      $subscription_id Subscription ID.
	 * @param int         $new_period_end  New period end timestamp.
	 * @param string|null $idempotency_key Stripe idempotency key.
	 * @return array
	 */
	public function update_subscription_period_end( string $subscription_id, int $new_period_end, ?string $idempotency_key = null ): array {
		if ( '' === $subscription_id || $new_period_end <= 0 ) {
			return array();
		}
		// trial_end shifts the next billing date without re-charging.
		// proration_behavior=none ensures no invoice is generated immediately.
		return $this->request(
			'POST',
			'subscriptions/' . rawurlencode( $subscription_id ),
			array(
				'trial_end'          => $new_period_end,
				'proration_behavior' => 'none',
			),
			$idempotency_key
		);
	}

	/**
	 * Retrieve a customer.
	 *
	 * @param string $customer_id Customer ID.
	 * @return array
	 */
	public function retrieve_customer( string $customer_id ): array {
		if ( '' === $customer_id ) {
			return array();
		}
		return $this->request_idempotent( 'GET', 'customers/' . rawurlencode( $customer_id ), array() );
	}

	/**
	 * Update customer.
	 *
	 * @param string      $customer_id     Customer ID.
	 * @param array       $params          Parameters.
	 * @param string|null $idempotency_key Stripe idempotency key.
	 * @return array
	 */
	public function update_customer( string $customer_id, array $params, ?string $idempotency_key = null ): array {
		if ( '' === $customer_id ) {
			return array();
		}
		return $this->request( 'POST', 'customers/' . rawurlencode( $customer_id ), $params, $idempotency_key );
	}

	/**
	 * The charge behind a payment intent (`pi_`) or charge (`ch_`) reference.
	 *
	 * @param string $reference Payment intent or charge ID.
	 * @return array Charge object, or an `error` array.
	 */
	public function retrieve_charge( string $reference ): array {
		if ( str_starts_with( $reference, 'ch_' ) ) {
			return $this->request_idempotent( 'GET', 'charges/' . rawurlencode( $reference ), array() );
		}
		if ( ! str_starts_with( $reference, 'pi_' ) ) {
			return array( 'error' => array( 'message' => __( 'Not a Stripe payment reference.', 'paywallproject' ) ) );
		}
		$intent = $this->request_idempotent( 'GET', 'payment_intents/' . rawurlencode( $reference ), array( 'expand[0]' => 'latest_charge' ) );
		if ( isset( $intent['error'] ) ) {
			return $intent;
		}
		$charge = $intent['latest_charge'] ?? null;
		return is_array( $charge ) ? $charge : array( 'error' => array( 'message' => __( 'The payment has no charge to refund.', 'paywallproject' ) ) );
	}

	/**
	 * Refund a charge in full or in part. The response carries the charge
	 * expanded, so the caller reads the new refunded total from Stripe.
	 *
	 * @param string              $payment         Payment intent (`pi_`) or charge (`ch_`) ID.
	 * @param int|null            $amount          Amount in the currency's smallest unit, or null for the full remainder.
	 * @param string              $reason          Stripe reason, or '' for none.
	 * @param string              $idempotency_key Stripe idempotency key.
	 * @param array<string,mixed> $metadata        Refund metadata, scalar values only.
	 * @return array Refund object, or an `error` array.
	 */
	public function create_refund( string $payment, ?int $amount, string $reason, string $idempotency_key, array $metadata = array() ): array {
		$body = array(
			( str_starts_with( $payment, 'ch_' ) ? 'charge' : 'payment_intent' ) => $payment,
			'expand[0]' => 'charge',
		);
		if ( null !== $amount ) {
			$body['amount'] = $amount;
		}
		if ( '' !== $reason ) {
			$body['reason'] = $reason;
		}
		foreach ( $metadata as $name => $value ) {
			$body[ 'metadata[' . $name . ']' ] = (string) $value;
		}
		return $this->request( 'POST', 'refunds', $body, $idempotency_key );
	}

	/**
	 * Create billing portal session.
	 *
	 * @param string      $customer_id     Customer ID.
	 * @param string      $return_url      Return URL.
	 * @param string|null $idempotency_key Stripe idempotency key.
	 * @return string
	 */
	public function create_billing_portal_session( string $customer_id, string $return_url, ?string $idempotency_key = null ): string {
		$response = $this->create_billing_portal_session_data( $customer_id, $return_url, $idempotency_key );
		return (string) ( $response['url'] ?? '' );
	}

	/**
	 * A billing portal session that shows the reader's invoices and receipts
	 * only. Cards, cancelling and plan changes stay in My Account, which also
	 * moves add-ons along with the plan; Stripe's page would not.
	 *
	 * @param string      $customer_id     Customer ID.
	 * @param string      $return_url      Return URL.
	 * @param string|null $idempotency_key Stripe idempotency key.
	 * @return array<string,mixed>
	 */
	public function create_invoice_history_session( string $customer_id, string $return_url, ?string $idempotency_key = null ): array {
		if ( '' === $customer_id ) {
			return array();
		}
		$body    = array(
			'customer'      => $customer_id,
			'return_url'    => $return_url,
			'configuration' => $this->invoice_history_configuration(),
		);
		$session = $this->request( 'POST', 'billing_portal/sessions', $body, $idempotency_key );
		if ( 'resource_missing' === (string) ( $session['error']['code'] ?? '' ) ) {
			// Someone deleted the configuration in Stripe: make it again, once.
			delete_option( $this->invoice_history_option() );
			$body['configuration'] = $this->invoice_history_configuration();
			$session               = $this->request( 'POST', 'billing_portal/sessions', $body, null === $idempotency_key ? null : $idempotency_key . '-retry' );
		}
		return $session;
	}

	/**
	 * The portal configuration with invoice history alone, made once per
	 * Stripe account and mode and kept in an option.
	 *
	 * @return string Configuration id.
	 */
	private function invoice_history_configuration(): string {
		$option = $this->invoice_history_option();
		$id     = (string) get_option( $option, '' );
		if ( '' !== $id ) {
			return $id;
		}
		$made = $this->request(
			'POST',
			'billing_portal/configurations',
			array(
				'features[invoice_history][enabled]'       => 'true',
				'features[payment_method_update][enabled]' => 'false',
				'features[subscription_cancel][enabled]'   => 'false',
				'features[subscription_update][enabled]'   => 'false',
				'features[customer_update][enabled]'       => 'false',
				'metadata[ppaccess]'                       => 'invoice_history',
			),
			'ppaccess-portal-invoices-' . md5( home_url() . '|' . $option )
		);
		$id   = (string) ( $made['id'] ?? '' );
		if ( '' !== $id ) {
			update_option( $option, $id, false );
		}
		return $id;
	}

	/**
	 * Where the invoice-history configuration id is kept.
	 *
	 * @return string
	 */
	private function invoice_history_option(): string {
		return 'ppaccess_portal_invoices_' . $this->mode() . '_' . md5( $this->connected_account_id() );
	}

	/**
	 * Create billing portal session data.
	 *
	 * @param string      $customer_id     Customer ID.
	 * @param string      $return_url      Return URL.
	 * @param string|null $idempotency_key Stripe idempotency key.
	 * @return array
	 */
	public function create_billing_portal_session_data( string $customer_id, string $return_url, ?string $idempotency_key = null ): array {
		if ( '' === $customer_id ) {
			return array();
		}
		return $this->request(
			'POST',
			'billing_portal/sessions',
			array(
				'customer'   => $customer_id,
				'return_url' => $return_url,
			),
			$idempotency_key
		);
	}

	/**
	 * Create coupon.
	 *
	 * @param array       $coupon          Coupon data.
	 * @param string      $currency        Currency.
	 * @param string|null $idempotency_key Stripe idempotency key.
	 * @return array
	 */
	public function create_coupon( array $coupon, string $currency, ?string $idempotency_key = null ): array {
		$type  = (string) ( $coupon['type'] ?? 'percent' );
		$value = (float) ( $coupon['value'] ?? 0 );
		$body  = array(
			'name'                  => (string) ( $coupon['code'] ?? '' ),
			'metadata[origin]'      => 'paywall-project',
			'metadata[coupon_id]'   => (int) ( $coupon['id'] ?? 0 ),
			'metadata[coupon_code]' => (string) ( $coupon['code'] ?? '' ),
		) + CouponDuration::stripe_params( $coupon );

		if ( 'fixed' === $type ) {
			$body['amount_off'] = max( 0, (int) round( $value * 100 ) );
			$body['currency']   = strtolower( $currency );
		} else {
			$body['percent_off'] = min( 100, max( 0, $value ) );
		}

		// With no operation key, the same body from this site always sends the
		// same key, so a retry or a preview racing a commit replays one coupon.
		if ( null === $idempotency_key ) {
			$idempotency_key = 'ppaccess-coupon-' . md5( home_url() . '|' . wp_json_encode( $body ) );
		}
		return $this->request( 'POST', 'coupons', $body, $idempotency_key );
	}

	/**
	 * Ensure product and price exist.
	 *
	 * @param Level       $level           Level.
	 * @param string|null $idempotency_key Stripe idempotency key. Each write derives its own
	 *                                     key from it, because Stripe refuses one key with two bodies.
	 * @return array Product and price IDs, or nulls when the level's cached price is still valid.
	 */
	public function ensure_product_and_price( Level $level, ?string $idempotency_key = null ): array {
		if ( ! $this->is_configured() ) {
			return array(
				'product' => null,
				'price'   => null,
			);
		}
		$product_id       = (string) $level->stripe_product_id;
		$existing_price   = (string) $level->stripe_price_id;
		$product_is_valid = false;

		if ( '' !== $product_id ) {
			$existing_product = $this->request( 'GET', 'products/' . rawurlencode( $product_id ), array() );
			$product_is_valid = empty( $existing_product['error'] ) && ! empty( $existing_product['active'] );
		}

		$tax_enabled  = (bool) $this->settings->get( 'stripe_tax_enabled' );
		$tax_code     = $tax_enabled ? trim( (string) $this->settings->get( 'stripe_tax_code' ) ) : '';
		$product_body = array(
			'name'               => $level->name,
			'metadata[level_id]' => $level->id,
		);
		if ( '' !== $tax_code ) {
			$product_body['tax_code'] = $tax_code;
		}

		$price_may_be_reused = $product_is_valid && '' !== $existing_price;
		if ( ! $product_is_valid ) {
			$product    = $this->request( 'POST', 'products', $product_body, self::sub_key( $idempotency_key, 'product' ) );
			$product_id = (string) ( $product['id'] ?? '' );
		} elseif ( '' !== $product_id ) {
			$this->request( 'POST', 'products/' . rawurlencode( $product_id ), $product_body, self::sub_key( $idempotency_key, 'product-sync' ) );
		}

		// Stripe prices are immutable, so a changed amount, currency, or interval
		// needs a new price. The old one stays active for the subscriptions that
		// still reference it.
		if ( $price_may_be_reused ) {
			$existing = $this->request( 'GET', 'prices/' . rawurlencode( $existing_price ), array() );
			$changed  = ! empty( $existing['error'] );

			if ( ! $changed ) {
				$expected_amount   = (int) round( $level->price * 100 );
				$expected_currency = strtolower( $level->currency );
				$actual_amount     = (int) ( $existing['unit_amount'] ?? -1 );
				$actual_currency   = strtolower( (string) ( $existing['currency'] ?? '' ) );

				if ( $expected_amount !== $actual_amount || $expected_currency !== $actual_currency ) {
					$changed = true;
				}

				if ( ! $changed && $level->recurring ) {
					$actual_interval       = (string) ( $existing['recurring']['interval'] ?? '' );
					$actual_interval_count = (int) ( $existing['recurring']['interval_count'] ?? 1 );
					if ( $level->interval !== $actual_interval || max( 1, $level->interval_count ) !== $actual_interval_count ) {
						$changed = true;
					}
				}
			}

			if ( ! $changed ) {
				return array(
					'product' => null,
					'price'   => null,
				);
			}
		}

		$price = $this->request( 'POST', 'prices', self::price_data_for( $level, $product_id ), self::sub_key( $idempotency_key, 'price' ) );
		return array(
			'product' => $product_id,
			'price'   => (string) ( $price['id'] ?? '' ),
		);
	}

	/**
	 * The price body a level maps to. ensure_product_and_price() posts it to
	 * create the price; a preview sends it inline as price_data, so the quote
	 * matches the price the commit creates.
	 *
	 * @param Level  $level      Level.
	 * @param string $product_id Stripe product ID.
	 * @return array<string,string|int>
	 */
	public static function price_data_for( Level $level, string $product_id ): array {
		return array_filter(
			array(
				'product'                   => $product_id,
				'currency'                  => strtolower( $level->currency ),
				'unit_amount'               => (int) round( $level->price * 100 ),
				'recurring[interval]'       => $level->recurring ? $level->interval : null,
				'recurring[interval_count]' => $level->recurring ? max( 1, $level->interval_count ) : null,
			),
			static fn( $v ) => null !== $v
		);
	}

	/**
	 * Key for one write inside an operation that makes several.
	 *
	 * @param string|null $idempotency_key The operation's key.
	 * @param string      $suffix          Names the write.
	 * @return string|null
	 */
	private static function sub_key( ?string $idempotency_key, string $suffix ): ?string {
		return null === $idempotency_key ? null : $idempotency_key . '-' . $suffix;
	}

	/**
	 * Make request to Stripe API.
	 *
	 * @param string      $method          HTTP method.
	 * @param string      $endpoint        API endpoint.
	 * @param array       $body            Request body.
	 * @param string|null $idempotency_key Sent as the Idempotency-Key header, so Stripe replays
	 *                                     a repeated mutation instead of running it twice.
	 * @return array
	 */
	public function request( string $method, string $endpoint, array $body, ?string $idempotency_key = null ): array {
		if ( '' === $idempotency_key ) {
			$idempotency_key = null;
		}
		// A connected site has no Stripe credentials of its own. Its calls go to
		// the PaywallProject hub, which holds the platform key, pins the request
		// to this site's account and adds the platform fee. Routing here rather
		// than at every call site means nothing has to remember to do it.
		$connection = $this->platform_connection();
		if ( $connection instanceof PlatformConnection ) {
			return $this->proxied_request( $connection, $method, $endpoint, $body, $idempotency_key );
		}

		$secret = $this->secret_key();
		if ( '' === $secret ) {
			return array( 'error' => array( 'message' => __( 'Stripe is not configured.', 'paywallproject' ) ) );
		}
		$url     = 'https://api.stripe.com/v1/' . $endpoint;
		$headers = array(
			'Authorization'  => 'Bearer ' . $secret,
			'Stripe-Version' => '2024-04-10',
			'Content-Type'   => 'application/x-www-form-urlencoded',
		);
		if ( null !== $idempotency_key ) {
			$headers['Idempotency-Key'] = $idempotency_key;
		}

		$args = array(
			'method'  => $method,
			'headers' => $headers,
			'timeout' => 30,
		);
		if ( in_array( strtoupper( $method ), array( 'POST', 'PUT', 'PATCH' ), true ) ) {
			$args['body'] = http_build_query( $body );
		} elseif ( ! empty( $body ) ) {
			// add_query_arg() leaves the values it adds as they are, so a '+'
			// in an email address would reach Stripe as a space.
			$url = add_query_arg( urlencode_deep( $body ), $url );
		}
		$response = wp_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			return array( 'error' => array( 'message' => $response->get_error_message() ) );
		}
		$decoded = json_decode( wp_remote_retrieve_body( $response ), true );
		return is_array( $decoded ) ? $decoded : array();
	}

	/**
	 * Send a Stripe request through the PaywallProject hub.
	 *
	 * The hub returns Stripe's own status and body untouched, so everything
	 * downstream — error handling, `['error']['message']` checks, the lot —
	 * behaves the same whether a site is connected or using its own keys.
	 *
	 * @param PlatformConnection $connection      Stored connection.
	 * @param string             $method          HTTP method.
	 * @param string             $endpoint        Stripe endpoint.
	 * @param array              $body            Request body.
	 * @param string|null        $idempotency_key Forwarded for the hub to pass to Stripe.
	 * @return array
	 */
	private function proxied_request( PlatformConnection $connection, string $method, string $endpoint, array $body, ?string $idempotency_key = null ): array {
		$payload = array(
			'method'   => strtoupper( $method ),
			'endpoint' => ltrim( $endpoint, '/' ),
			'params'   => $body,
		);
		if ( null !== $idempotency_key ) {
			$payload['idempotency_key'] = $idempotency_key;
		}
		$response = wp_remote_post(
			ConnectService::hub_url() . '/stripe',
			array(
				// Longer than the hub's own 30s timeout on Stripe, deliberately.
				// If this side gave up first, a slow call could complete at
				// Stripe while this site recorded a failure — and for a plan
				// change that means the subscriber is on the new plan, charged a
				// proration, and told it did not work. Waiting out the hub is
				// the cheaper mistake.
				'timeout' => 45,
				'headers' => array(
					'Authorization' => 'Bearer ' . $connection->api_key,
					'Content-Type'  => 'application/json',
					'Accept'        => 'application/json',
				),
				'body'    => (string) wp_json_encode( $payload ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return array(
				'error' => array(
					'message' => sprintf(
						/* translators: %s: transport error from the HTTP request. */
						__( 'Could not reach PaywallProject: %s', 'paywallproject' ),
						$response->get_error_message()
					),
				),
			);
		}

		$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $decoded ) ) {
			return array( 'error' => array( 'message' => __( 'PaywallProject returned an unreadable response.', 'paywallproject' ) ) );
		}

		return $decoded;
	}

	/**
	 * Make an idempotent (read-only) request to Stripe, retrying on transient
	 * failures. Only use for safe operations — never for calls that create or
	 * mutate resources (subscriptions, charges, customers), which could be
	 * duplicated on retry.
	 *
	 * Retries on network errors and on Stripe responses that carry no usable
	 * payload (the symptom of a 429/5xx blip), with a short linear backoff.
	 *
	 * @param string $method   HTTP method.
	 * @param string $endpoint API endpoint.
	 * @param array  $body     Request body.
	 * @return array
	 */
	public function request_idempotent( string $method, string $endpoint, array $body ): array {
		if ( 'GET' !== strtoupper( $method ) && self::PREVIEW_ENDPOINT !== $endpoint ) {
			return array( 'error' => array( 'message' => 'request_idempotent() retries without a key and is for reads only.' ) );
		}
		$max_attempts = 3;
		$result       = array();
		for ( $attempt = 1; $attempt <= $max_attempts; $attempt++ ) {
			$result = $this->request( $method, $endpoint, $body );
			// A successful Stripe object has no 'error' key. Treat an explicit
			// error or an empty payload as transient and retry.
			if ( empty( $result['error'] ) && ! empty( $result ) ) {
				return $result;
			}
			if ( $attempt < $max_attempts ) {
				// Backoff: 250ms, then 500ms. Cheap relative to a 30s timeout.
				usleep( 250000 * $attempt );
			}
		}
		return $result;
	}
}
