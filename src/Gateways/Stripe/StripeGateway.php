<?php
/**
 * Stripe gateway. Calls the Stripe SDK if available; otherwise falls back to
 * direct REST calls so the plugin can run without Composer install in dev.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Gateways\Stripe;

use PaywallProjectAccess\Domain\Level;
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
	 * @param int   $user_id User ID.
	 * @param Level $level Subscription level.
	 * @param array $args Additional arguments.
	 * @return array
	 */
	public function create_checkout_session( int $user_id, Level $level, array $args = array() ): array {
		$user        = get_user_by( 'id', $user_id );
		$customer_id = $user ? (string) get_user_meta( $user_id, '_ppaccess_subscriber_id', true ) : '';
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
		}

		// No application fee is set here. On a connected site the hub adds it,
		// from the rate it holds for this publisher — and strips any fee this
		// side tried to send. That is what makes the fee something PaywallProject
		// controls rather than something a publisher can edit out of a plugin
		// running on their own server.
		$response = $this->request( 'POST', 'checkout/sessions', $body );
		return is_array( $response ) ? $response : array();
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
	 * Preview what the immediate proration charge/credit will be when switching
	 * a subscription to a new price. Returns the Stripe invoice preview object.
	 *
	 * @param string $subscription_id   Subscription ID.
	 * @param string $new_price_id      New price ID.
	 * @param string $surcharge_price_id Optional surcharge price ID.
	 * @param string $stripe_coupon_id  Optional Stripe coupon ID.
	 * @return array
	 */
	public function preview_proration( string $subscription_id, string $new_price_id, string $surcharge_price_id = '', string $stripe_coupon_id = '' ): array {
		if ( '' === $subscription_id || '' === $new_price_id ) {
			return array();
		}

		$sub = $this->retrieve_subscription( $subscription_id );
		if ( empty( $sub['items']['data'][0]['id'] ) ) {
			return array();
		}

		$existing_items = (array) ( $sub['items']['data'] ?? array() );

		$body = array(
			'subscription'                             => $subscription_id,
			'subscription_details[items][0][id]'       => (string) $existing_items[0]['id'],
			'subscription_details[items][0][price]'    => $new_price_id,
			'subscription_details[proration_behavior]' => 'always_invoice',
			'subscription_details[proration_date]'     => time(),
		);

		if ( '' !== $surcharge_price_id ) {
			// Add the surcharge as a new item in the preview.
			$body['subscription_details[items][1][price]'] = $surcharge_price_id;
			// Remove any pre-existing extra items beyond item[0].
			foreach ( array_slice( $existing_items, 1 ) as $i => $item ) {
				$idx = $i + 2;
				$body[ "subscription_details[items][{$idx}][id]" ]      = (string) $item['id'];
				$body[ "subscription_details[items][{$idx}][deleted]" ] = 'true';
			}
		} else {
			// No surcharge — mark any existing extra items as deleted.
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
	 * Update an existing subscription to a new price in-place (proration applied).
	 * Returns the updated subscription object.
	 *
	 * @param string $subscription_id  Subscription ID.
	 * @param string $new_price_id     New price ID.
	 * @param int    $level_id         Level ID to store in subscription metadata (0 = skip).
	 * @param string $stripe_coupon_id Optional Stripe coupon ID.
	 * @param bool   $remove_discount  Whether to remove the existing discount.
	 * @return array
	 */
	public function update_subscription_price( string $subscription_id, string $new_price_id, int $level_id = 0, string $stripe_coupon_id = '', bool $remove_discount = false ): array {
		return $this->update_subscription_items( $subscription_id, $new_price_id, '', $level_id, $stripe_coupon_id, $remove_discount );
	}

	/**
	 * Update subscription items: swap the base price and add/remove a surcharge item.
	 *
	 * Retrieves current subscription items so it can supply their IDs when
	 * updating (required by Stripe). Any existing second item is deleted when
	 * $surcharge_price_id is empty; if provided, a second item is added or
	 * updated.
	 *
	 * @param string $subscription_id   Stripe subscription ID.
	 * @param string $new_price_id      New base price ID.
	 * @param string $surcharge_price_id Surcharge price ID, or '' to remove surcharge item.
	 * @param int    $level_id          Level ID for metadata.
	 * @param string $stripe_coupon_id  Optional Stripe coupon ID.
	 * @param bool   $remove_discount   Whether to remove the existing discount.
	 * @return array Stripe subscription response.
	 */
	public function update_subscription_items( string $subscription_id, string $new_price_id, string $surcharge_price_id = '', int $level_id = 0, string $stripe_coupon_id = '', bool $remove_discount = false ): array {
		if ( '' === $subscription_id || '' === $new_price_id ) {
			return array();
		}

		$sub = $this->retrieve_subscription( $subscription_id );
		if ( empty( $sub['items']['data'][0]['id'] ) ) {
			return array();
		}

		$items       = (array) ( $sub['items']['data'] ?? array() );
		$base_item   = (string) $items[0]['id'];
		$second_item = isset( $items[1]['id'] ) ? (string) $items[1]['id'] : '';

		$body = array(
			'items[0][id]'         => $base_item,
			'items[0][price]'      => $new_price_id,
			'proration_behavior'   => 'always_invoice',
			'proration_date'       => time(),
			'cancel_at_period_end' => 'false',
		);
		if ( $level_id > 0 ) {
			$body['metadata[level_id]'] = $level_id;
		}
		if ( '' !== $stripe_coupon_id ) {
			$body['discounts[0][coupon]'] = $stripe_coupon_id;
		} elseif ( $remove_discount ) {
			// Explicitly clear any existing discount — Stripe keeps it otherwise.
			$body['discounts'] = '';
		}

		if ( '' !== $surcharge_price_id ) {
			if ( '' !== $second_item ) {
				// Update existing surcharge item.
				$body['items[1][id]']    = $second_item;
				$body['items[1][price]'] = $surcharge_price_id;
			} else {
				// Add new surcharge item.
				$body['items[1][price]'] = $surcharge_price_id;
			}
		} elseif ( '' !== $second_item ) {
			// No surcharge on new level — remove the existing surcharge item.
			$body['items[1][id]']      = $second_item;
			$body['items[1][deleted]'] = 'true';
		}

		return $this->request(
			'POST',
			'subscriptions/' . rawurlencode( $subscription_id ),
			$body
		);
	}

	/**
	 * Add or replace the surcharge item on an existing subscription WITHOUT
	 * touching the base plan price. Used for same-plan re-subscribes where
	 * only the surcharge needs to change; avoids a spurious full-plan charge
	 * that would occur if we sent item[0][price] through update_subscription_items.
	 *
	 * @param string $subscription_id   Stripe subscription ID.
	 * @param string $surcharge_price_id Surcharge price ID to add/replace, or '' to remove.
	 * @return array Stripe subscription response.
	 */
	public function update_surcharge_only( string $subscription_id, string $surcharge_price_id ): array {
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
			$body
		);
	}

	/**
	 * Delete a subscription's discount.
	 *
	 * @param string $subscription_id Subscription ID.
	 * @return void
	 */
	public function delete_subscription_discount( string $subscription_id ): void {
		if ( '' === $subscription_id ) {
			return;
		}
		$this->request( 'DELETE', 'subscriptions/' . rawurlencode( $subscription_id ) . '/discount', array() );
	}

	/**
	 * Cancel subscription.
	 *
	 * @param string $subscription_id Subscription ID.
	 * @param bool   $at_period_end   Whether to cancel at period end.
	 * @return array
	 */
	public function cancel_subscription( string $subscription_id, bool $at_period_end = true ): array {
		if ( '' === $subscription_id ) {
			return array();
		}
		if ( $at_period_end ) {
			return $this->request( 'POST', 'subscriptions/' . rawurlencode( $subscription_id ), array( 'cancel_at_period_end' => 'true' ) );
		}
		return $this->request( 'DELETE', 'subscriptions/' . rawurlencode( $subscription_id ), array() );
	}

	/**
	 * Resume subscription.
	 *
	 * @param string $subscription_id Subscription ID.
	 * @return array
	 */
	public function resume_subscription( string $subscription_id ): array {
		if ( '' === $subscription_id ) {
			return array();
		}
		return $this->request( 'POST', 'subscriptions/' . rawurlencode( $subscription_id ), array( 'cancel_at_period_end' => 'false' ) );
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
	 * @param string $invoice_id Stripe invoice ID.
	 * @return array Stripe response.
	 */
	public function void_invoice( string $invoice_id ): array {
		if ( '' === $invoice_id ) {
			return array();
		}
		return $this->request( 'POST', 'invoices/' . rawurlencode( $invoice_id ) . '/void', array() );
	}

	/**
	 * Apply a coupon/discount to an existing subscription without changing the price or triggering proration.
	 *
	 * @param string $subscription_id Stripe subscription ID.
	 * @param string $stripe_coupon_id Stripe coupon ID.
	 * @return array Stripe subscription response.
	 */
	public function apply_coupon_to_subscription( string $subscription_id, string $stripe_coupon_id ): array {
		if ( '' === $subscription_id || '' === $stripe_coupon_id ) {
			return array();
		}
		return $this->request(
			'POST',
			'subscriptions/' . rawurlencode( $subscription_id ),
			array( 'discounts[0][coupon]' => $stripe_coupon_id )
		);
	}

	/**
	 * Create a new subscription for an existing customer.
	 *
	 * @param string $customer_id  Stripe customer ID.
	 * @param string $price_id     Stripe price ID.
	 * @param int    $access_until Optional first billing timestamp.
	 * @return array
	 */
	public function create_subscription( string $customer_id, string $price_id, int $access_until = 0 ): array {
		if ( '' === $customer_id || '' === $price_id ) {
			return array();
		}
		$body = array(
			'customer'        => $customer_id,
			'items[0][price]' => $price_id,
		);
		if ( $access_until > time() ) {
			// Try billing_cycle_anchor first — keeps subscription active in Stripe.
			$body['billing_cycle_anchor'] = (string) $access_until;
			$body['proration_behavior']   = 'none';
			$result                       = $this->request( 'POST', 'subscriptions', $body );
			// If the date exceeds the plan's next natural billing date, fall back to trial_end.
			if ( ! empty( $result['error'] ) && false !== strpos( (string) ( $result['error']['message'] ?? '' ), 'billing_cycle_anchor' ) ) {
				unset( $body['billing_cycle_anchor'], $body['proration_behavior'] );
				$body['trial_end'] = (string) $access_until;
				$result            = $this->request( 'POST', 'subscriptions', $body );
			}
			return $result;
		}
		return $this->request( 'POST', 'subscriptions', $body );
	}

	/**
	 * Update subscription period end.
	 *
	 * @param string $subscription_id Subscription ID.
	 * @param int    $new_period_end New period end timestamp.
	 * @return array
	 */
	public function update_subscription_period_end( string $subscription_id, int $new_period_end ): array {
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
			)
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
	 * @param string $customer_id Customer ID.
	 * @param array  $params      Parameters.
	 * @return array
	 */
	public function update_customer( string $customer_id, array $params ): array {
		if ( '' === $customer_id ) {
			return array();
		}
		return $this->request( 'POST', 'customers/' . rawurlencode( $customer_id ), $params );
	}

	/**
	 * Create billing portal session.
	 *
	 * @param string $customer_id Customer ID.
	 * @param string $return_url Return URL.
	 * @return string
	 */
	public function create_billing_portal_session( string $customer_id, string $return_url ): string {
		$response = $this->create_billing_portal_session_data( $customer_id, $return_url );
		return (string) ( $response['url'] ?? '' );
	}

	/**
	 * Create billing portal session data.
	 *
	 * @param string $customer_id Customer ID.
	 * @param string $return_url Return URL.
	 * @return array
	 */
	public function create_billing_portal_session_data( string $customer_id, string $return_url ): array {
		if ( '' === $customer_id ) {
			return array();
		}
		return $this->request(
			'POST',
			'billing_portal/sessions',
			array(
				'customer'   => $customer_id,
				'return_url' => $return_url,
			)
		);
	}

	/**
	 * Create coupon.
	 *
	 * @param array  $coupon Coupon data.
	 * @param string $currency Currency.
	 * @return array
	 */
	public function create_coupon( array $coupon, string $currency ): array {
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

		return $this->request( 'POST', 'coupons', $body );
	}

	/**
	 * Ensure product and price exist.
	 *
	 * @param Level $level Level.
	 * @return array
	 */
	public function ensure_product_and_price( Level $level ): array {
		if ( ! $this->is_configured() ) {
			return array(
				'product' => null,
				'price'   => null,
			);
		}
		$product_id       = $level->stripe_product_id;
		$existing_price   = $level->stripe_price_id;
		$product_is_valid = false;

		if ( $product_id ) {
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

		if ( ! $product_is_valid ) {
			// Product missing or archived — create a fresh one (and force a new price).
			$product        = $this->request( 'POST', 'products', $product_body );
			$product_id     = (string) ( $product['id'] ?? '' );
			$existing_price = ''; // Force new price since the old one belongs to the archived product.
		} elseif ( '' !== $product_id ) {
			// Product exists — sync the tax_code in case it was just enabled/changed.
			$this->request( 'POST', 'products/' . rawurlencode( $product_id ), $product_body );
		}

		// Stripe prices are immutable. If a price already exists, check whether
		// the amount, currency, or interval has changed. If so, archive the old
		// price and create a new one so new checkouts use the updated price.
		// Existing subscriptions are unaffected until their next renewal.
		if ( '' !== $existing_price ) {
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

			// Leave the old price active in Stripe — existing subscriptions may
			// still reference it, and it may be needed for manual adjustments.
		}

		$price = $this->request(
			'POST',
			'prices',
			array_filter(
				array(
					'product'                   => $product_id,
					'currency'                  => strtolower( $level->currency ),
					'unit_amount'               => (int) round( $level->price * 100 ),
					'recurring[interval]'       => $level->recurring ? $level->interval : null,
					'recurring[interval_count]' => $level->recurring ? max( 1, $level->interval_count ) : null,
				),
				static fn( $v ) => null !== $v
			)
		);
		return array(
			'product' => $product_id,
			'price'   => (string) ( $price['id'] ?? '' ),
		);
	}

	/**
	 * Make request to Stripe API.
	 *
	 * @param string $method HTTP method.
	 * @param string $endpoint API endpoint.
	 * @param array  $body Request body.
	 * @return array
	 */
	public function request( string $method, string $endpoint, array $body ): array {
		// A connected site has no Stripe credentials of its own. Its calls go to
		// the PaywallProject hub, which holds the platform key, pins the request
		// to this site's account and adds the platform fee. Routing here rather
		// than at every call site means nothing has to remember to do it.
		$connection = $this->platform_connection();
		if ( $connection instanceof PlatformConnection ) {
			return $this->proxied_request( $connection, $method, $endpoint, $body );
		}

		$secret = $this->secret_key();
		if ( '' === $secret ) {
			return array( 'error' => array( 'message' => 'Stripe is not configured.' ) );
		}
		$url     = 'https://api.stripe.com/v1/' . $endpoint;
		$headers = array(
			'Authorization'  => 'Bearer ' . $secret,
			'Stripe-Version' => '2024-04-10',
			'Content-Type'   => 'application/x-www-form-urlencoded',
		);

		$args = array(
			'method'  => $method,
			'headers' => $headers,
			'timeout' => 30,
		);
		if ( in_array( strtoupper( $method ), array( 'POST', 'PUT', 'PATCH' ), true ) ) {
			$args['body'] = http_build_query( $body );
		} elseif ( ! empty( $body ) ) {
			$url = add_query_arg( $body, $url );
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
	 * @param PlatformConnection $connection Stored connection.
	 * @param string             $method     HTTP method.
	 * @param string             $endpoint   Stripe endpoint.
	 * @param array              $body       Request body.
	 * @return array
	 */
	private function proxied_request( PlatformConnection $connection, string $method, string $endpoint, array $body ): array {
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
				'body'    => (string) wp_json_encode(
					array(
						'method'   => strtoupper( $method ),
						'endpoint' => ltrim( $endpoint, '/' ),
						'params'   => $body,
					)
				),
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
