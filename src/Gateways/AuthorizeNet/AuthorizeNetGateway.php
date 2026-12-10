<?php
/**
 * Authorize.net payment gateway implementation (Accept.js, CIM, ARB, Refunds, Webhooks).
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are escaped at REST/admin output boundaries.

namespace PaywallProjectAccess\Gateways\AuthorizeNet;

use PaywallProjectAccess\Domain\Level;
use PaywallProjectAccess\Gateways\Gateway;
use PaywallProjectAccess\Support\OperationException;
use PaywallProjectAccess\Support\Settings;

/**
 * Authorize.net payment gateway using WordPress HTTP API directly (no SDK).
 *
 * Every JSON payload preserves the exact Authorize.net XML schema element order
 * because Authorize.net translates JSON to XML internally before validation.
 *
 * @package PaywallProjectAccess
 */
final class AuthorizeNetGateway implements Gateway {

	public const ID = 'authorizenet';

	/**
	 * User meta key storing the reader's default Authorize.net CIM payment profile ID.
	 */
	public const META_PAYMENT_PROFILE_ID = '_ppaccess_authorizenet_payment_profile_id';

	/**
	 * User meta key storing a masked card summary (brand + last4) for display.
	 */
	public const META_CARD_LABEL = '_ppaccess_authorizenet_card_label';

	/**
	 * Events PaywallProject subscribes to in Authorize.net Webhooks.
	 */
	public const WEBHOOK_EVENTS = array(
		'net.authorize.payment.authcapture.created',
		'net.authorize.payment.refund.created',
		'net.authorize.payment.void.created',
		'net.authorize.payment.fraud.declined',
		'net.authorize.customer.subscription.created',
		'net.authorize.customer.subscription.updated',
		'net.authorize.customer.subscription.suspended',
		'net.authorize.customer.subscription.terminated',
		'net.authorize.customer.subscription.cancelled',
		'net.authorize.customer.subscription.expiring',
	);

	/**
	 * Constructor.
	 *
	 * @param Settings    $settings      Plugin settings.
	 * @param string|null $mode_override Optional mode override ('sandbox' or 'live').
	 */
	public function __construct(
		private readonly Settings $settings,
		private readonly ?string $mode_override = null
	) {}

	/**
	 * Get gateway ID.
	 *
	 * @return string
	 */
	public function id(): string {
		return self::ID;
	}

	/**
	 * Get gateway label.
	 *
	 * @return string
	 */
	public function label(): string {
		return __( 'Authorize.net', 'paywallproject' );
	}

	/**
	 * Get active mode ('sandbox' or 'live').
	 *
	 * @return string
	 */
	public function mode(): string {
		$mode = $this->mode_override ?? (string) $this->settings->get( 'authorizenet_mode', 'sandbox' );
		return 'live' === $mode ? 'live' : 'sandbox';
	}

	/**
	 * Whether sandbox mode is active.
	 *
	 * @return bool
	 */
	public function is_sandbox(): bool {
		return 'sandbox' === $this->mode();
	}

	/**
	 * Get API Login ID for the active mode.
	 *
	 * @return string
	 */
	public function api_login_id(): string {
		$key = $this->is_sandbox() ? 'authorizenet_sandbox_login_id' : 'authorizenet_live_login_id';
		return trim( (string) $this->settings->get( $key, '' ) );
	}

	/**
	 * Get Transaction Key for the active mode.
	 *
	 * @return string
	 */
	public function transaction_key(): string {
		$key = $this->is_sandbox() ? 'authorizenet_sandbox_transaction_key' : 'authorizenet_live_transaction_key';
		return trim( (string) $this->settings->get( $key, '' ) );
	}

	/**
	 * Get Public Client Key (for Accept.js) for the active mode.
	 *
	 * @return string
	 */
	public function client_key(): string {
		$key = $this->is_sandbox() ? 'authorizenet_sandbox_client_key' : 'authorizenet_live_client_key';
		return trim( (string) $this->settings->get( $key, '' ) );
	}

	/**
	 * Get Signature Key (for webhook HMAC-SHA512 verification) for the active mode.
	 *
	 * @return string
	 */
	public function signature_key(): string {
		$key = $this->is_sandbox() ? 'authorizenet_sandbox_signature_key' : 'authorizenet_live_signature_key';
		return trim( (string) $this->settings->get( $key, '' ) );
	}

	/**
	 * Check whether the gateway has credentials required to accept payments.
	 *
	 * @return bool
	 */
	public function is_configured(): bool {
		return '' !== $this->api_login_id()
			&& '' !== $this->transaction_key()
			&& '' !== $this->client_key();
	}

	/**
	 * JSON API endpoint URL (filterable for local emulator testing).
	 *
	 * @return string
	 */
	public function api_url(): string {
		$default = $this->is_sandbox()
			? 'https://apitest.authorize.net/xml/v1/request.api'
			: 'https://api.authorize.net/xml/v1/request.api';

		return (string) apply_filters( 'ppaccess_authorizenet_api_url', $default, $this->is_sandbox() );
	}

	/**
	 * Accept.js script URL (filterable for local emulator testing).
	 *
	 * @return string
	 */
	public function accept_js_url(): string {
		$default = $this->is_sandbox()
			? 'https://jstest.authorize.net/v1/Accept.js'
			: 'https://js.authorize.net/v1/Accept.js';

		return (string) apply_filters( 'ppaccess_authorizenet_acceptjs_url', $default, $this->is_sandbox() );
	}

	/**
	 * Webhooks REST API endpoint URL (filterable for local emulator testing).
	 *
	 * @return string
	 */
	public function webhooks_rest_url(): string {
		$default = $this->is_sandbox()
			? 'https://apitest.authorize.net/rest/v1/webhooks'
			: 'https://api.authorize.net/rest/v1/webhooks';

		return (string) apply_filters( 'ppaccess_authorizenet_rest_url', $default, $this->is_sandbox() );
	}

	/**
	 * Authorize.net uses inline Accept.js checkout rather than redirect sessions.
	 *
	 * @param int   $user_id User ID.
	 * @param Level $level   Subscription level.
	 * @param array $args    Additional arguments.
	 * @return array<string,mixed>
	 */
	public function create_checkout_session( int $user_id, Level $level, array $args = array() ): array {
		return array(
			'error' => array(
				'message' => __( 'Authorize.net uses inline checkout. Please complete payment on the checkout form.', 'paywallproject' ),
			),
		);
	}

	/**
	 * Authorize.net does not provide a hosted customer billing portal; card updates happen inline in My Account.
	 *
	 * @param string $customer_id Customer profile ID.
	 * @param string $return_url  Return URL.
	 * @return string
	 */
	public function create_billing_portal_session( string $customer_id, string $return_url ): string {
		return '';
	}

	/**
	 * Verify API Login ID and Transaction Key with Authorize.net.
	 *
	 * @return array{ok:bool,message:string}
	 */
	public function test_connection(): array {
		if ( '' === $this->api_login_id() || '' === $this->transaction_key() ) {
			return array(
				'ok'      => false,
				'message' => __( 'Enter both the API Login ID and Transaction Key before testing.', 'paywallproject' ),
			);
		}

		$response = $this->request( 'authenticateTestRequest', array() );
		if ( ! empty( $response['error'] ) ) {
			return array(
				'ok'      => false,
				'message' => (string) ( $response['error']['message'] ?? __( 'Connection failed.', 'paywallproject' ) ),
			);
		}

		return array(
			'ok'      => true,
			'message' => sprintf(
				/* translators: %s: Authorize.net environment (Sandbox or Live). */
				__( 'Connected to Authorize.net (%s).', 'paywallproject' ),
				$this->is_sandbox() ? __( 'Sandbox', 'paywallproject' ) : __( 'Live', 'paywallproject' )
			),
		);
	}

	/**
	 * Charge an Accept.js payment nonce (one-time auth + capture).
	 *
	 * @param int                 $amount_cents    Amount in minor units.
	 * @param string              $currency        ISO currency code.
	 * @param string              $data_descriptor Accept.js dataDescriptor.
	 * @param string              $data_value      Accept.js dataValue.
	 * @param array<string,mixed> $args            Optional order, customer, billTo, shipTo, userFields, refId.
	 * @return array<string,mixed>
	 */
	public function charge_opaque_data( int $amount_cents, string $currency, string $data_descriptor, string $data_value, array $args = array() ): array {
		$tx = $this->build_transaction_request(
			'authCaptureTransaction',
			$amount_cents,
			$currency,
			array(
				'opaqueData' => array(
					'dataDescriptor' => $data_descriptor,
					'dataValue'      => $data_value,
				),
			),
			null,
			$args
		);

		$body = array();
		if ( ! empty( $args['ref_id'] ) ) {
			$body['refId'] = substr( (string) $args['ref_id'], 0, 20 );
		}
		$body['transactionRequest'] = $tx;

		return $this->parse_transaction_response( $this->request( 'createTransactionRequest', $body ), $amount_cents, $currency );
	}

	/**
	 * Charge a saved CIM customer + payment profile (auth + capture).
	 *
	 * @param int                 $amount_cents       Amount in minor units.
	 * @param string              $currency           ISO currency code.
	 * @param string              $customer_profile   CIM customerProfileId.
	 * @param string              $payment_profile_id CIM customerPaymentProfileId.
	 * @param array<string,mixed> $args               Optional order, customer, shipTo, userFields, refId.
	 * @return array<string,mixed>
	 */
	public function charge_profile( int $amount_cents, string $currency, string $customer_profile, string $payment_profile_id, array $args = array() ): array {
		$tx = $this->build_transaction_request(
			'authCaptureTransaction',
			$amount_cents,
			$currency,
			null,
			array(
				'customerProfileId' => $customer_profile,
				'paymentProfile'    => array(
					'paymentProfileId' => $payment_profile_id,
				),
			),
			$args
		);

		$body = array();
		if ( ! empty( $args['ref_id'] ) ) {
			$body['refId'] = substr( (string) $args['ref_id'], 0, 20 );
		}
		$body['transactionRequest'] = $tx;

		return $this->parse_transaction_response( $this->request( 'createTransactionRequest', $body ), $amount_cents, $currency );
	}

	/**
	 * Create a CIM customer profile with an initial payment profile from Accept.js opaqueData.
	 *
	 * Recovers gracefully from Authorize.net E00039 ("duplicate record with ID ...")
	 * by adding a new payment profile onto the existing customer profile.
	 *
	 * @param string              $email                Customer email.
	 * @param string              $merchant_customer_id Merchant customer ID (max 20 chars).
	 * @param string              $data_descriptor      Accept.js dataDescriptor.
	 * @param string              $data_value           Accept.js dataValue.
	 * @param array<string,mixed> $bill_to              Optional billing address fields.
	 * @return array<string,mixed> Contains customer_profile_id + payment_profile_id, or error.
	 */
	public function create_customer_profile( string $email, string $merchant_customer_id, string $data_descriptor, string $data_value, array $bill_to = array() ): array {
		$payment_profile = $this->build_payment_profile( $data_descriptor, $data_value, $bill_to, true );

		$profile = array();
		if ( '' !== $merchant_customer_id ) {
			$profile['merchantCustomerId'] = substr( $merchant_customer_id, 0, 20 );
		}
		if ( '' !== $email ) {
			$profile['email'] = $email;
		}
		$profile['paymentProfiles'] = array( $payment_profile );

		$body = array(
			'profile'        => $profile,
			'validationMode' => $this->is_sandbox() ? 'testMode' : 'liveMode',
		);

		$response = $this->request( 'createCustomerProfileRequest', $body );
		if ( ! empty( $response['error'] ) ) {
			$code = (string) ( $response['error']['code'] ?? '' );
			$msg  = (string) ( $response['error']['message'] ?? '' );
			// E00039: A duplicate record with ID 123456789 already exists.
			if ( 'E00039' === $code && preg_match( '/ID\s+(\d+)/i', $msg, $matches ) ) {
				$existing_profile_id = $matches[1];
				$added               = $this->create_customer_payment_profile( $existing_profile_id, $data_descriptor, $data_value, $bill_to, true );
				if ( ! empty( $added['error'] ) ) {
					return $added;
				}
				return array(
					'customer_profile_id' => $existing_profile_id,
					'payment_profile_id'  => (string) ( $added['payment_profile_id'] ?? '' ),
				);
			}
			return $response;
		}

		$profile_id  = (string) ( $response['customerProfileId'] ?? '' );
		$payment_ids = (array) ( $response['customerPaymentProfileIdList'] ?? array() );
		$payment_id  = (string) ( $payment_ids[0] ?? '' );

		if ( '' === $profile_id || '' === $payment_id ) {
			return array(
				'error' => array(
					'code'    => 'ppaccess_authorizenet_profile_incomplete',
					'message' => __( 'Authorize.net did not return a customer payment profile.', 'paywallproject' ),
				),
			);
		}

		return array(
			'customer_profile_id' => $profile_id,
			'payment_profile_id'  => $payment_id,
		);
	}

	/**
	 * Add a payment profile to an existing CIM customer profile.
	 *
	 * @param string              $customer_profile_id Existing CIM customerProfileId.
	 * @param string              $data_descriptor     Accept.js dataDescriptor.
	 * @param string              $data_value          Accept.js dataValue.
	 * @param array<string,mixed> $bill_to             Optional billing address.
	 * @param bool                $is_default          Whether to mark as default payment profile.
	 * @return array<string,mixed>
	 */
	public function create_customer_payment_profile( string $customer_profile_id, string $data_descriptor, string $data_value, array $bill_to = array(), bool $is_default = true ): array {
		$body = array(
			'customerProfileId' => $customer_profile_id,
			'paymentProfile'    => $this->build_payment_profile( $data_descriptor, $data_value, $bill_to, $is_default ),
			'validationMode'    => $this->is_sandbox() ? 'testMode' : 'liveMode',
		);

		$response = $this->request( 'createCustomerPaymentProfileRequest', $body );
		if ( ! empty( $response['error'] ) ) {
			// E00039 on payment profile creation can still return customerPaymentProfileId.
			$existing_id = (string) ( $response['raw']['customerPaymentProfileId'] ?? '' );
			if ( 'E00039' === (string) ( $response['error']['code'] ?? '' ) && '' !== $existing_id ) {
				return array(
					'customer_profile_id' => $customer_profile_id,
					'payment_profile_id'  => $existing_id,
				);
			}
			return $response;
		}

		$payment_id = (string) ( $response['customerPaymentProfileId'] ?? '' );
		if ( '' === $payment_id ) {
			return array(
				'error' => array(
					'code'    => 'ppaccess_authorizenet_payment_profile_missing',
					'message' => __( 'Authorize.net did not return a payment profile ID.', 'paywallproject' ),
				),
			);
		}

		return array(
			'customer_profile_id' => $customer_profile_id,
			'payment_profile_id'  => $payment_id,
		);
	}

	/**
	 * Fetch a CIM customer profile and its saved payment profiles.
	 *
	 * @param string $customer_profile_id CIM customerProfileId.
	 * @return array<string,mixed>
	 */
	public function get_customer_profile( string $customer_profile_id ): array {
		$response = $this->request(
			'getCustomerProfileRequest',
			array(
				'customerProfileId'    => $customer_profile_id,
				'unmaskExpirationDate' => false,
			)
		);
		if ( ! empty( $response['error'] ) ) {
			return $response;
		}
		return (array) ( $response['profile'] ?? array() );
	}

	/**
	 * Return a human-readable summary of the reader's saved card from CIM (e.g. "Visa •••• 1111").
	 *
	 * @param string $customer_profile_id CIM customerProfileId.
	 * @param string $payment_profile_id  Optional preferred paymentProfileId.
	 * @return string
	 */
	public function saved_card_label( string $customer_profile_id, string $payment_profile_id = '' ): string {
		if ( '' === $customer_profile_id ) {
			return '';
		}
		$profile = $this->get_customer_profile( $customer_profile_id );
		if ( ! empty( $profile['error'] ) ) {
			return '';
		}
		$profiles = (array) ( $profile['paymentProfiles'] ?? array() );
		$chosen   = null;
		foreach ( $profiles as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			if ( '' !== $payment_profile_id && (string) ( $item['customerPaymentProfileId'] ?? '' ) === $payment_profile_id ) {
				$chosen = $item;
				break;
			}
			if ( null === $chosen || ! empty( $item['defaultPaymentProfile'] ) ) {
				$chosen = $item;
			}
		}
		if ( ! is_array( $chosen ) ) {
			return '';
		}
		$card   = (array) ( $chosen['payment']['creditCard'] ?? array() );
		$number = (string) ( $card['cardNumber'] ?? '' );
		$brand  = (string) ( $card['cardType'] ?? '' );
		$last4  = preg_replace( '/\D+/', '', $number );
		$last4  = is_string( $last4 ) ? substr( $last4, -4 ) : '';
		if ( '' === $last4 ) {
			return '';
		}
		return '' !== $brand ? sprintf( '%s •••• %s', $brand, $last4 ) : sprintf( '•••• %s', $last4 );
	}

	/**
	 * Create an ARB recurring subscription linked to a CIM customer + payment profile.
	 *
	 * @param string              $customer_profile_id CIM customerProfileId.
	 * @param string              $payment_profile_id  CIM customerPaymentProfileId.
	 * @param array<string,mixed> $args                Subscription parameters: name, amount_cents, interval_length, interval_unit, start_date, total_occurrences, trial_occurrences, trial_amount_cents, invoice_number, description.
	 * @return array<string,mixed>
	 */
	public function create_subscription( string $customer_profile_id, string $payment_profile_id, array $args ): array {
		$interval_unit   = 'days' === (string) ( $args['interval_unit'] ?? 'months' ) ? 'days' : 'months';
		$interval_length = max( 1, (int) ( $args['interval_length'] ?? 1 ) );
		if ( 'days' === $interval_unit ) {
			$interval_length = max( 7, min( 365, $interval_length ) );
		} else {
			$interval_length = max( 1, min( 12, $interval_length ) );
		}

		$start_date = (string) ( $args['start_date'] ?? gmdate( 'Y-m-d' ) );
		$schedule   = array(
			'interval'         => array(
				'length' => $interval_length,
				'unit'   => $interval_unit,
			),
			'startDate'        => $start_date,
			'totalOccurrences' => (string) ( $args['total_occurrences'] ?? '9999' ),
		);

		$trial_occurrences = (int) ( $args['trial_occurrences'] ?? 0 );
		if ( $trial_occurrences > 0 ) {
			$schedule['trialOccurrences'] = (string) $trial_occurrences;
		}

		// Exact XSD sequence for ARBSubscriptionType:
		// name -> paymentSchedule -> amount -> trialAmount -> order -> profile.
		$subscription = array(
			'name'            => substr( (string) ( $args['name'] ?? __( 'Subscription', 'paywallproject' ) ), 0, 50 ),
			'paymentSchedule' => $schedule,
			'amount'          => self::format_decimal( (int) ( $args['amount_cents'] ?? 0 ) ),
		);

		if ( $trial_occurrences > 0 ) {
			$subscription['trialAmount'] = self::format_decimal( (int) ( $args['trial_amount_cents'] ?? 0 ) );
		}

		$order = array();
		if ( ! empty( $args['invoice_number'] ) ) {
			$order['invoiceNumber'] = substr( (string) $args['invoice_number'], 0, 20 );
		}
		if ( ! empty( $args['description'] ) ) {
			$order['description'] = substr( (string) $args['description'], 0, 255 );
		}
		if ( array() !== $order ) {
			$subscription['order'] = $order;
		}

		$subscription['profile'] = array(
			'customerProfileId'        => $customer_profile_id,
			'customerPaymentProfileId' => $payment_profile_id,
		);

		$body = array();
		if ( ! empty( $args['ref_id'] ) ) {
			$body['refId'] = substr( (string) $args['ref_id'], 0, 20 );
		}
		$body['subscription'] = $subscription;

		$response = $this->request( 'ARBCreateSubscriptionRequest', $body );
		if ( ! empty( $response['error'] ) ) {
			return $response;
		}

		$sub_id = (string) ( $response['subscriptionId'] ?? '' );
		if ( '' === $sub_id ) {
			return array(
				'error' => array(
					'code'    => 'ppaccess_authorizenet_arb_missing',
					'message' => __( 'Authorize.net did not return a subscription ID.', 'paywallproject' ),
				),
			);
		}

		return array(
			'id'                  => $sub_id,
			'subscription_id'     => $sub_id,
			'customer_profile_id' => $customer_profile_id,
			'payment_profile_id'  => $payment_profile_id,
			'status'              => 'active',
		);
	}

	/**
	 * Update an ARB subscription (amount, name, and/or payment profile).
	 *
	 * @param string              $subscription_id ARB subscriptionId.
	 * @param array<string,mixed> $args            Fields to update: name, amount_cents, customer_profile_id, payment_profile_id.
	 * @return array<string,mixed>
	 */
	public function update_subscription( string $subscription_id, array $args ): array {
		$subscription = array();
		if ( isset( $args['name'] ) && '' !== (string) $args['name'] ) {
			$subscription['name'] = substr( (string) $args['name'], 0, 50 );
		}
		if ( isset( $args['amount_cents'] ) ) {
			$subscription['amount'] = self::format_decimal( (int) $args['amount_cents'] );
		}
		if ( ! empty( $args['customer_profile_id'] ) && ! empty( $args['payment_profile_id'] ) ) {
			$subscription['profile'] = array(
				'customerProfileId'        => (string) $args['customer_profile_id'],
				'customerPaymentProfileId' => (string) $args['payment_profile_id'],
			);
		}

		$response = $this->request(
			'ARBUpdateSubscriptionRequest',
			array(
				'subscriptionId' => $subscription_id,
				'subscription'   => $subscription,
			)
		);
		if ( ! empty( $response['error'] ) ) {
			return $response;
		}

		return array(
			'id'     => $subscription_id,
			'status' => 'active',
		);
	}

	/**
	 * Cancel an ARB subscription.
	 *
	 * Authorize.net ARB has no cancel_at_period_end flag: canceling stops all
	 * future ARB charges while PaywallProject preserves access until `_ppaccess_expires`
	 * when `$at_period_end` is true.
	 *
	 * @param string $subscription_id ARB subscriptionId.
	 * @param bool   $at_period_end   Whether caller preserves access until period end.
	 * @return array<string,mixed>
	 */
	public function cancel_subscription( string $subscription_id, bool $at_period_end = true ): array {
		$response = $this->request(
			'ARBCancelSubscriptionRequest',
			array(
				'subscriptionId' => $subscription_id,
			)
		);
		if ( ! empty( $response['error'] ) ) {
			return $response;
		}

		return array(
			'id'                   => $subscription_id,
			'status'               => $at_period_end ? 'active' : 'canceled',
			'cancel_at_period_end' => $at_period_end,
		);
	}

	/**
	 * Resume is not natively supported on a canceled ARB subscription; callers recreate ARB
	 * via `create_subscription()` using the saved CIM profile starting at `_ppaccess_expires`.
	 *
	 * @param string $subscription_id Subscription ID.
	 * @return array<string,mixed>
	 */
	public function resume_subscription( string $subscription_id ): array {
		return array(
			'error' => array(
				'code'    => 'ppaccess_authorizenet_resume_requires_recreate',
				'message' => __( 'Canceled Authorize.net subscriptions must be recreated from the saved payment profile.', 'paywallproject' ),
			),
		);
	}

	/**
	 * Get ARB subscription status ('active', 'expired', 'suspended', 'canceled', 'terminated').
	 *
	 * @param string $subscription_id ARB subscriptionId.
	 * @return array<string,mixed>
	 */
	public function get_subscription_status( string $subscription_id ): array {
		$response = $this->request(
			'ARBGetSubscriptionStatusRequest',
			array(
				'subscriptionId' => $subscription_id,
			)
		);
		if ( ! empty( $response['error'] ) ) {
			return $response;
		}
		return array(
			'id'     => $subscription_id,
			'status' => strtolower( (string) ( $response['status'] ?? '' ) ),
		);
	}

	/**
	 * Get full ARB subscription details.
	 *
	 * @param string $subscription_id ARB subscriptionId.
	 * @return array<string,mixed>
	 */
	public function get_subscription( string $subscription_id ): array {
		$response = $this->request(
			'ARBGetSubscriptionRequest',
			array(
				'subscriptionId'      => $subscription_id,
				'includeTransactions' => true,
			)
		);
		if ( ! empty( $response['error'] ) ) {
			return $response;
		}
		return (array) ( $response['subscription'] ?? array() );
	}

	/**
	 * Retrieve transaction details (used by refunds and webhook enrichment).
	 *
	 * @param string $transaction_id Authorize.net transaction ID.
	 * @return array<string,mixed>
	 */
	public function get_transaction_details( string $transaction_id ): array {
		$response = $this->request(
			'getTransactionDetailsRequest',
			array(
				'transId' => $transaction_id,
			)
		);
		if ( ! empty( $response['error'] ) ) {
			return $response;
		}
		return (array) ( $response['transaction'] ?? array() );
	}

	/**
	 * Refund a settled transaction, falling back to voidTransaction if the charge is unsettled
	 * and the full amount is being refunded.
	 *
	 * @param string $transaction_id Original Authorize.net transaction ID.
	 * @param int    $amount_cents   Amount to refund in minor units.
	 * @param string $last4          Last 4 digits of card (fetched via getTransactionDetails if empty).
	 * @param bool   $is_full_refund Whether this refunds the entire original charge.
	 * @return array<string,mixed>
	 */
	public function refund_transaction( string $transaction_id, int $amount_cents, string $last4 = '', bool $is_full_refund = true ): array {
		$details = null;
		if ( '' === $last4 ) {
			$details = $this->get_transaction_details( $transaction_id );
			if ( empty( $details['error'] ) ) {
				$raw_card = (string) ( $details['payment']['creditCard']['cardNumber'] ?? '' );
				$digits   = preg_replace( '/\D+/', '', $raw_card );
				if ( is_string( $digits ) && strlen( $digits ) >= 4 ) {
					$last4 = substr( $digits, -4 );
				}
				// If unsettled and full refund, void directly!
				$tx_status = strtolower( (string) ( $details['transactionStatus'] ?? '' ) );
				if ( $is_full_refund && in_array( $tx_status, array( 'capturedpendingsettlement', 'authorizedpendingcapture' ), true ) ) {
					return $this->void_transaction( $transaction_id, $amount_cents );
				}
			}
		}

		$digits      = preg_replace( '/\D+/', '', $last4 );
		$digits      = is_string( $digits ) && '' !== $digits ? $digits : '0000';
		$card_number = '' !== $last4 ? substr( $digits, -4 ) : '0000';

		$body = array(
			'transactionRequest' => array(
				'transactionType' => 'refundTransaction',
				'amount'          => self::format_decimal( $amount_cents ),
				'payment'         => array(
					'creditCard' => array(
						'cardNumber'     => $card_number,
						'expirationDate' => 'XXXX',
					),
				),
				'refTransId'      => $transaction_id,
			),
		);

		$response = $this->request( 'createTransactionRequest', $body );
		$parsed   = $this->parse_transaction_response( $response, $amount_cents, '' );

		// Error 54 / E00027 ("referenced transaction does not meet the criteria for issuing a credit")
		// happens when a transaction has not settled yet. Void it if this is a full refund.
		if ( ! empty( $parsed['error'] ) && $is_full_refund ) {
			$err_code = (string) ( $parsed['error']['code'] ?? '' );
			$err_msg  = strtolower( (string) ( $parsed['error']['message'] ?? '' ) );
			if ( '54' === $err_code || 'E00027' === $err_code || str_contains( $err_msg, 'criteria for issuing a credit' ) || str_contains( $err_msg, 'not settled' ) ) {
				return $this->void_transaction( $transaction_id, $amount_cents );
			}
		}

		return $parsed;
	}

	/**
	 * Void an unsettled transaction.
	 *
	 * @param string $transaction_id Authorize.net transaction ID.
	 * @param int    $amount_cents   Original amount in cents for reporting.
	 * @return array<string,mixed>
	 */
	public function void_transaction( string $transaction_id, int $amount_cents = 0 ): array {
		$body = array(
			'transactionRequest' => array(
				'transactionType' => 'voidTransaction',
				'refTransId'      => $transaction_id,
			),
		);

		$parsed = $this->parse_transaction_response( $this->request( 'createTransactionRequest', $body ), $amount_cents, '' );
		if ( empty( $parsed['error'] ) ) {
			$parsed['voided'] = true;
		}
		return $parsed;
	}

	/**
	 * Register (or update) this site's webhook endpoint via Authorize.net Webhooks REST API.
	 *
	 * @param string $url Publicly reachable webhook URL.
	 * @return array{ok:bool,webhook_id?:string,replaced?:bool,message:string}
	 */
	public function ensure_webhook( string $url ): array {
		if ( '' === $this->api_login_id() || '' === $this->transaction_key() ) {
			return array(
				'ok'      => false,
				'message' => __( 'Save your API Login ID and Transaction Key before registering a webhook.', 'paywallproject' ),
			);
		}

		$auth_header = 'Basic ' . base64_encode( $this->api_login_id() . ':' . $this->transaction_key() ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Required for HTTP Basic authentication per Authorize.net Webhooks REST API.
		$endpoint    = $this->webhooks_rest_url();

		$list_res = wp_remote_request(
			$endpoint,
			array(
				'method'  => 'GET',
				'timeout' => 20,
				'headers' => array(
					'Authorization' => $auth_header,
					'Accept'        => 'application/json',
				),
			)
		);

		if ( is_wp_error( $list_res ) ) {
			return array(
				'ok'      => false,
				'message' => $list_res->get_error_message(),
			);
		}

		$list_code = (int) wp_remote_retrieve_response_code( $list_res );
		$list_body = json_decode( self::strip_bom( (string) wp_remote_retrieve_body( $list_res ) ), true );
		if ( $list_code >= 400 ) {
			$err = is_array( $list_body ) ? (string) ( $list_body['message'] ?? $list_body['reason'] ?? '' ) : '';
			return array(
				'ok'      => false,
				'message' => '' !== $err ? $err : sprintf( 'HTTP %d', $list_code ),
			);
		}

		$existing_id = '';
		if ( is_array( $list_body ) ) {
			foreach ( $list_body as $hook ) {
				if ( is_array( $hook ) && (string) ( $hook['url'] ?? '' ) === $url && ! empty( $hook['webhookId'] ) ) {
					$existing_id = (string) $hook['webhookId'];
					break;
				}
			}
		}

		$is_update = '' !== $existing_id;
		$target    = $is_update ? rtrim( $endpoint, '/' ) . '/' . rawurlencode( $existing_id ) : $endpoint;

		$save_res = wp_remote_request(
			$target,
			array(
				'method'  => $is_update ? 'PUT' : 'POST',
				'timeout' => 20,
				'headers' => array(
					'Authorization' => $auth_header,
					'Content-Type'  => 'application/json',
					'Accept'        => 'application/json',
				),
				'body'    => wp_json_encode(
					array(
						'name'       => 'PaywallProject',
						'url'        => $url,
						'eventTypes' => self::WEBHOOK_EVENTS,
						'status'     => 'active',
					)
				),
			)
		);

		if ( is_wp_error( $save_res ) ) {
			return array(
				'ok'      => false,
				'message' => $save_res->get_error_message(),
			);
		}

		$code       = (int) wp_remote_retrieve_response_code( $save_res );
		$body       = json_decode( self::strip_bom( (string) wp_remote_retrieve_body( $save_res ) ), true );
		$webhook_id = is_array( $body ) ? (string) ( $body['webhookId'] ?? $existing_id ) : $existing_id;
		if ( $code >= 400 || '' === $webhook_id ) {
			$err = is_array( $body ) ? (string) ( $body['message'] ?? $body['reason'] ?? '' ) : '';
			return array(
				'ok'      => false,
				'message' => '' !== $err ? $err : __( 'Authorize.net rejected the webhook registration.', 'paywallproject' ),
			);
		}

		return array(
			'ok'         => true,
			'webhook_id' => $webhook_id,
			'replaced'   => $is_update,
			'message'    => $is_update
				? __( 'Webhook updated in Authorize.net.', 'paywallproject' )
				: __( 'Webhook registered in Authorize.net.', 'paywallproject' ),
		);
	}

	/**
	 * Verify an Authorize.net webhook `X-ANET-Signature` header (`sha512=<HEX>`).
	 *
	 * Authorize.net computes HMAC-SHA512 of the raw request body using the
	 * Signature Key string as-is (NOT hex-decoded) and sends uppercase hex.
	 *
	 * @param string      $payload   Raw request body.
	 * @param string      $signature X-ANET-Signature header value.
	 * @param string|null $secret    Optional override signature key.
	 * @return bool
	 */
	public function verify_webhook_signature( string $payload, string $signature, ?string $secret = null ): bool {
		$key = null !== $secret ? $secret : $this->signature_key();
		if ( '' === $key || '' === $signature ) {
			return false;
		}

		if ( ! preg_match( '/^sha512=([a-f0-9]{128})$/i', trim( $signature ), $matches ) ) {
			return false;
		}

		$expected = hash_hmac( 'sha512', $payload, $key );
		return hash_equals( strtolower( $expected ), strtolower( $matches[1] ) );
	}

	/**
	 * Send a JSON API request to Authorize.net.
	 *
	 * Always prepends `merchantAuthentication` as the first element per XSD rules
	 * and strips Authorize.net's leading UTF-8 BOM before JSON decoding.
	 *
	 * @param string              $root_key Authorize.net request root element name.
	 * @param array<string,mixed> $body     Request fields in XSD order (excluding merchantAuthentication).
	 * @return array<string,mixed> Decoded response array, or `['error' => ['code' => ..., 'message' => ...]]`.
	 */
	public function request( string $root_key, array $body ): array {
		$login_id = $this->api_login_id();
		$tx_key   = $this->transaction_key();

		if ( '' === $login_id || '' === $tx_key ) {
			return array(
				'error' => array(
					'code'    => 'ppaccess_authorizenet_unconfigured',
					'message' => __( 'Authorize.net is not configured.', 'paywallproject' ),
				),
			);
		}

		$payload = array(
			$root_key => array_merge(
				array(
					'merchantAuthentication' => array(
						'name'           => $login_id,
						'transactionKey' => $tx_key,
					),
				),
				$body
			),
		);

		$response = wp_remote_request(
			$this->api_url(),
			array(
				'method'  => 'POST',
				'timeout' => 30,
				'headers' => array(
					'Content-Type' => 'application/json',
					'Accept'       => 'application/json',
				),
				'body'    => wp_json_encode( $payload ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return array(
				'error' => array(
					'code'    => 'ppaccess_authorizenet_http_error',
					'message' => $response->get_error_message(),
				),
			);
		}

		$raw  = self::strip_bom( (string) wp_remote_retrieve_body( $response ) );
		$data = json_decode( $raw, true );

		if ( ! is_array( $data ) ) {
			return array(
				'error' => array(
					'code'    => 'ppaccess_authorizenet_invalid_json',
					'message' => __( 'Authorize.net returned an unreadable response.', 'paywallproject' ),
				),
			);
		}

		$result_code = (string) ( $data['messages']['resultCode'] ?? '' );
		if ( 'Ok' !== $result_code ) {
			$first = (array) ( $data['messages']['message'][0] ?? array() );
			$code  = (string) ( $first['code'] ?? 'authorizenet_error' );
			$text  = (string) ( $first['text'] ?? __( 'Authorize.net rejected the request.', 'paywallproject' ) );

			// Surface specific card/transaction error when present on createTransactionRequest.
			$tx_error = (array) ( $data['transactionResponse']['errors'][0] ?? array() );
			if ( ! empty( $tx_error['errorText'] ) ) {
				$code = (string) ( $tx_error['errorCode'] ?? $code );
				$text = (string) $tx_error['errorText'];
			}

			return array(
				'error' => array(
					'code'    => $code,
					'message' => $text,
				),
				'raw'   => $data,
			);
		}

		return $data;
	}

	/**
	 * Convert a PaywallProject Level's billing cadence into an Authorize.net ARB interval.
	 *
	 * ARB bills every 7 to 365 days or every 1 to 12 months. A cadence outside that
	 * range is refused rather than rounded: rounding would bill a two-year plan
	 * every year at the two-year price.
	 *
	 * @param Level $level Subscription level.
	 * @return array{length:int,unit:string}
	 * @throws OperationException When ARB cannot bill this cadence.
	 */
	public static function arb_interval_for_level( Level $level ): array {
		$interval = self::exact_arb_interval( $level );
		if ( null === $interval ) {
			throw new OperationException(
				'ppaccess_authorizenet_interval_unsupported',
				__( 'This plan renews on a schedule our card processor cannot bill. Please choose a different plan.', 'paywallproject' ),
				400
			);
		}
		return $interval;
	}

	/**
	 * Whether Authorize.net can bill this level as it is set up.
	 *
	 * One-time levels are always billable. Recurring levels must renew every 7 to
	 * 365 days or every 1 to 12 months.
	 *
	 * @param Level $level Level.
	 * @return bool
	 */
	public static function supports_level( Level $level ): bool {
		return ! $level->recurring || null !== self::exact_arb_interval( $level );
	}

	/**
	 * The ARB interval that bills exactly this level's cadence, or null when ARB has none.
	 *
	 * @param Level $level Level.
	 * @return array{length:int,unit:string}|null
	 */
	private static function exact_arb_interval( Level $level ): ?array {
		$count = (int) $level->interval_count;
		if ( $count < 1 ) {
			return null;
		}
		$days = match ( strtolower( (string) $level->interval ) ) {
			'day'   => $count,
			'week'  => $count * 7,
			default => 0,
		};
		$months = match ( strtolower( (string) $level->interval ) ) {
			'month' => $count,
			'year'  => $count * 12,
			default => 0,
		};
		if ( $days > 0 ) {
			return ( $days >= 7 && $days <= 365 ) ? array(
				'length' => $days,
				'unit'   => 'days',
			) : null;
		}
		if ( $months > 0 ) {
			return $months <= 12 ? array(
				'length' => $months,
				'unit'   => 'months',
			) : null;
		}
		return null;
	}

	/**
	 * Compute the next billing timestamp / expiry timestamp for a Level.
	 *
	 * Uses the level's own cadence, so access always matches what was paid for.
	 *
	 * @param Level    $level Subscription level.
	 * @param int|null $from  Base unix timestamp (defaults to now).
	 * @return int Unix timestamp, or 0 for lifetime/one-time levels with no expiry.
	 */
	public static function compute_period_end( Level $level, ?int $from = null ): int {
		$base  = $from ?? time();
		$count = max( 1, (int) $level->interval_count );
		$unit  = strtolower( (string) $level->interval );

		if ( ! $level->recurring && ( 'lifetime' === $unit || 'none' === $unit || '' === $unit ) ) {
			return 0;
		}

		$interval_map = array(
			'day'   => 'days',
			'week'  => 'weeks',
			'month' => 'months',
			'year'  => 'years',
		);
		$php_unit     = $interval_map[ $unit ] ?? 'months';
		$next         = strtotime( '+' . $count . ' ' . $php_unit, $base );

		return false !== $next ? $next : ( $base + 30 * DAY_IN_SECONDS );
	}

	/**
	 * Number of ARB billing dates that fall before a cutoff.
	 *
	 * ARB bills on start_date, then every interval after it. Used to count how many
	 * discounted occurrences a coupon covers, and how many a resume has already used.
	 *
	 * @param int                           $start    First ARB billing timestamp.
	 * @param array{length:int,unit:string} $interval ARB interval.
	 * @param int                           $cutoff   Count dates strictly before this timestamp.
	 * @return int
	 */
	public static function occurrences_before( int $start, array $interval, int $cutoff ): int {
		$unit  = 'days' === $interval['unit'] ? 'days' : 'months';
		$step  = max( 1, (int) $interval['length'] );
		$count = 0;
		$date  = $start;
		// Bounded: a coupon lasts at most CouponDuration::MAX_MONTHS (120) months.
		while ( $date < $cutoff && $count < 2000 ) {
			++$count;
			$next = strtotime( '+' . ( $step * $count ) . ' ' . $unit, $start );
			if ( false === $next ) {
				break;
			}
			$date = $next;
		}
		return $count;
	}

	/**
	 * Format minor units (cents) as a 2-decimal string for Authorize.net.
	 *
	 * @param int $amount_cents Amount in cents.
	 * @return string
	 */
	public static function format_decimal( int $amount_cents ): string {
		return number_format( max( 0, $amount_cents ) / 100, 2, '.', '' );
	}

	/**
	 * Strip leading UTF-8 BOM from Authorize.net JSON responses.
	 *
	 * @param string $body Raw HTTP body.
	 * @return string
	 */
	public static function strip_bom( string $body ): string {
		return (string) preg_replace( '/^\xEF\xBB\xBF/', '', $body );
	}

	/**
	 * Build a `transactionRequestType` array in exact XSD element order.
	 *
	 * @param string                   $type         Transaction type.
	 * @param int                      $amount_cents Amount in cents.
	 * @param string                   $currency     ISO currency code.
	 * @param array<string,mixed>|null $payment      Payment element (opaqueData / creditCard).
	 * @param array<string,mixed>|null $profile      Customer profile payment element.
	 * @param array<string,mixed>      $args         Optional order, customer, billTo, shipTo, userFields.
	 * @return array<string,mixed>
	 */
	private function build_transaction_request( string $type, int $amount_cents, string $currency, ?array $payment, ?array $profile, array $args ): array {
		$tx = array(
			'transactionType' => $type,
			'amount'          => self::format_decimal( $amount_cents ),
		);

		if ( '' !== $currency ) {
			$tx['currencyCode'] = strtoupper( $currency );
		}
		if ( null !== $payment ) {
			$tx['payment'] = $payment;
		}
		if ( null !== $profile ) {
			$tx['profile'] = $profile;
		}

		$order = array();
		if ( ! empty( $args['invoice_number'] ) ) {
			$order['invoiceNumber'] = substr( (string) $args['invoice_number'], 0, 20 );
		}
		if ( ! empty( $args['description'] ) ) {
			$order['description'] = substr( (string) $args['description'], 0, 255 );
		}
		if ( array() !== $order ) {
			$tx['order'] = $order;
		}

		$customer = array();
		if ( ! empty( $args['customer_id'] ) ) {
			$customer['id'] = substr( (string) $args['customer_id'], 0, 20 );
		}
		if ( ! empty( $args['email'] ) ) {
			$customer['email'] = (string) $args['email'];
		}
		if ( array() !== $customer ) {
			$tx['customer'] = $customer;
		}

		$bill_to = $this->format_address( (array) ( $args['bill_to'] ?? array() ) );
		if ( array() !== $bill_to ) {
			$tx['billTo'] = $bill_to;
		}

		$ship_to = $this->format_address( (array) ( $args['ship_to'] ?? array() ) );
		if ( array() !== $ship_to ) {
			$tx['shipTo'] = $ship_to;
		}

		if ( ! empty( $args['user_fields'] ) && is_array( $args['user_fields'] ) ) {
			$fields = array();
			foreach ( $args['user_fields'] as $name => $value ) {
				if ( '' === (string) $value ) {
					continue;
				}
				$fields[] = array(
					'name'  => substr( (string) $name, 0, 255 ),
					'value' => substr( (string) $value, 0, 255 ),
				);
			}
			if ( array() !== $fields ) {
				$tx['userFields'] = array( 'userField' => $fields );
			}
		}

		return $tx;
	}

	/**
	 * Build a CIM paymentProfile array in exact XSD element order (`billTo`, `payment`, `defaultPaymentProfile`).
	 *
	 * @param string              $data_descriptor Accept.js dataDescriptor.
	 * @param string              $data_value      Accept.js dataValue.
	 * @param array<string,mixed> $bill_to         Optional billing address.
	 * @param bool                $is_default      Default payment profile flag.
	 * @return array<string,mixed>
	 */
	private function build_payment_profile( string $data_descriptor, string $data_value, array $bill_to, bool $is_default ): array {
		$profile = array();
		$addr    = $this->format_address( $bill_to );
		if ( array() !== $addr ) {
			$profile['billTo'] = $addr;
		}
		$profile['payment'] = array(
			'opaqueData' => array(
				'dataDescriptor' => $data_descriptor,
				'dataValue'      => $data_value,
			),
		);
		if ( $is_default ) {
			$profile['defaultPaymentProfile'] = true;
		}
		return $profile;
	}

	/**
	 * Format an address into Authorize.net `nameAndAddressType` / `customerAddressType` element order.
	 *
	 * @param array<string,mixed> $addr Input address fields.
	 * @return array<string,string>
	 */
	private function format_address( array $addr ): array {
		$map = array(
			'first_name'  => array( 'firstName', 50 ),
			'last_name'   => array( 'lastName', 50 ),
			'company'     => array( 'company', 50 ),
			'address'     => array( 'address', 60 ),
			'line1'       => array( 'address', 60 ),
			'city'        => array( 'city', 40 ),
			'state'       => array( 'state', 40 ),
			'postal_code' => array( 'zip', 20 ),
			'zip'         => array( 'zip', 20 ),
			'country'     => array( 'country', 60 ),
			'phone'       => array( 'phoneNumber', 25 ),
		);

		$out = array();
		foreach ( $map as $src => $spec ) {
			list( $dest, $max ) = $spec;
			if ( isset( $out[ $dest ] ) ) {
				continue;
			}
			$val = trim( (string) ( $addr[ $src ] ?? '' ) );
			if ( '' !== $val ) {
				$out[ $dest ] = substr( $val, 0, $max );
			}
		}
		return $out;
	}

	/**
	 * Normalize a `createTransactionRequest` response.
	 *
	 * @param array<string,mixed> $response     Raw decoded gateway response.
	 * @param int                 $amount_cents Requested amount in cents.
	 * @param string              $currency     Currency code.
	 * @return array<string,mixed>
	 */
	private function parse_transaction_response( array $response, int $amount_cents, string $currency ): array {
		if ( ! empty( $response['error'] ) ) {
			return $response;
		}

		$tx            = (array) ( $response['transactionResponse'] ?? array() );
		$response_code = (string) ( $tx['responseCode'] ?? '' );
		$trans_id      = (string) ( $tx['transId'] ?? '' );

		// Response codes: 1 = Approved, 2 = Declined, 3 = Error, 4 = Held for Review.
		if ( '1' !== $response_code || '' === $trans_id ) {
			$tx_error = (array) ( $tx['errors'][0] ?? array() );
			$msg      = (string) ( $tx_error['errorText'] ?? '' );
			if ( '' === $msg ) {
				$msg = '2' === $response_code
					? __( 'Your card was declined. Please check your card details or try another card.', 'paywallproject' )
					: __( 'The payment could not be completed. Please try again.', 'paywallproject' );
			}
			$err_code = (string) ( $tx_error['errorCode'] ?? '' );
			if ( '' === $err_code ) {
				$err_code = '' !== $response_code ? $response_code : 'declined';
			}
			return array(
				'error' => array(
					'code'          => $err_code,
					'response_code' => $response_code,
					'message'       => $msg,
				),
				'raw'   => $response,
			);
		}

		return array(
			'id'             => $trans_id,
			'transaction_id' => $trans_id,
			'status'         => 'succeeded',
			'amount'         => $amount_cents,
			'currency'       => strtolower( $currency ),
			'auth_code'      => (string) ( $tx['authCode'] ?? '' ),
			'account_number' => (string) ( $tx['accountNumber'] ?? '' ),
			'account_type'   => (string) ( $tx['accountType'] ?? '' ),
		);
	}

	/**
	 * Parse an Accept.js opaque payment token from either the encoded
	 * `anet:<dataDescriptor>|<dataValue>` format or explicit descriptor/value fields.
	 *
	 * @param string $payment_method Payment method string (may be `anet:...`).
	 * @param string $descriptor     Optional explicit dataDescriptor.
	 * @param string $value          Optional explicit dataValue.
	 * @return array{data_descriptor:string,data_value:string}|null
	 */
	public static function parse_opaque_token( string $payment_method, string $descriptor = '', string $value = '' ): ?array {
		$descriptor = trim( $descriptor );
		$value      = trim( $value );
		if ( '' !== $descriptor && '' !== $value ) {
			return array(
				'data_descriptor' => $descriptor,
				'data_value'      => $value,
			);
		}
		if ( str_starts_with( $payment_method, 'anet:' ) ) {
			$rest  = substr( $payment_method, 5 );
			$parts = explode( '|', $rest, 2 );
			if ( 2 === count( $parts ) && '' !== trim( $parts[0] ) && '' !== trim( $parts[1] ) ) {
				return array(
					'data_descriptor' => trim( $parts[0] ),
					'data_value'      => trim( $parts[1] ),
				);
			}
		}
		return null;
	}

	/**
	 * Helper: throw an OperationException when an Authorize.net response contains an error.
	 *
	 * @param array<string,mixed> $response Gateway response.
	 * @param string              $fallback Default error message.
	 * @param int                 $status   HTTP status code.
	 * @return void
	 * @throws OperationException When the response contains an error.
	 */
	public static function assert_ok( array $response, string $fallback = '', int $status = 402 ): void {
		if ( empty( $response['error'] ) ) {
			return;
		}
		$msg  = (string) ( $response['error']['message'] ?? '' );
		$code = (string) ( $response['error']['code'] ?? 'ppaccess_authorizenet_error' );
		throw new OperationException(
			$code,
			'' !== $msg ? $msg : ( '' !== $fallback ? $fallback : __( 'Payment failed. Please try again.', 'paywallproject' ) ),
			$status
		);
	}
}
