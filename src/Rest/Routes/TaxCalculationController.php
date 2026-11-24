<?php
/**
 * Tax calculation REST endpoint.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Rest\Routes;

use PaywallProjectAccess\Gateways\Stripe\StripeGateway;
use PaywallProjectAccess\Rest\RestController;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Support\Settings;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Tax calculation REST endpoint — calls Stripe Tax API to estimate tax
 * before checkout submission so the review step can show a tax line item.
 *
 * @package PaywallProjectAccess\Rest\Routes
 */
final class TaxCalculationController extends RestController {

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/public/calculate-tax',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'calculate' ),
				'permission_callback' => array( $this, 'check_public_nonce' ),
			)
		);
	}

	/**
	 * Calculate tax for a given amount and address.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error Response.
	 */
	public function calculate( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		/** @var Settings $settings */
		$settings = $this->container->get( Settings::class );

		if ( ! (bool) $settings->get( 'stripe_tax_enabled' ) ) {
			return new WP_REST_Response(
				array(
					'tax_amount_cents' => 0,
					'tax_display'      => '',
				)
			);
		}

		$level_id = (int) $request->get_param( 'level_id' );

		/** @var LevelRepository $levels */
		$levels = $this->container->get( LevelRepository::class );
		$level  = $level_id > 0 ? $levels->find( $level_id ) : null;
		if ( ! $level ) {
			return new WP_Error( 'ppaccess_invalid_level', __( 'Subscription level not found.', 'paywallproject' ), array( 'status' => 404 ) );
		}

		$override_cents = $request->get_param( 'amount_cents' );
		$amount_cents   = null !== $override_cents ? (int) $override_cents : (int) round( $level->price * 100 );
		$currency       = strtolower( $level->currency );

		// Build address from whichever fields the customer filled in.
		$address_line1   = sanitize_text_field( (string) ( $request->get_param( 'address_line1' ) ?? '' ) );
		$address_city    = sanitize_text_field( (string) ( $request->get_param( 'address_city' ) ?? '' ) );
		$address_state   = sanitize_text_field( (string) ( $request->get_param( 'address_state' ) ?? '' ) );
		$address_zip     = sanitize_text_field( (string) ( $request->get_param( 'address_postal_code' ) ?? '' ) );
		$address_country = sanitize_text_field( (string) ( $request->get_param( 'address_country' ) ?? '' ) );

		// Fall back to shipping address only when no billing address or card postal code was provided.
		if ( '' === $address_line1 && '' === $address_zip ) {
			$address_line1   = sanitize_text_field( (string) ( $request->get_param( 'shipping_line1' ) ?? '' ) );
			$address_city    = sanitize_text_field( (string) ( $request->get_param( 'shipping_city' ) ?? '' ) );
			$address_state   = sanitize_text_field( (string) ( $request->get_param( 'shipping_state' ) ?? '' ) );
			$address_zip     = sanitize_text_field( (string) ( $request->get_param( 'shipping_postal_code' ) ?? '' ) );
			$address_country = sanitize_text_field( (string) ( $request->get_param( 'shipping_country' ) ?? '' ) );
		}

		$tax_code = trim( (string) $settings->get( 'stripe_tax_code' ) );

		$body = array(
			'currency'                    => $currency,
			'line_items[0][amount]'       => $amount_cents,
			'line_items[0][reference]'    => 'subscription',
			'line_items[0][tax_behavior]' => 'exclusive',
		);

		if ( '' !== $tax_code ) {
			$body['line_items[0][tax_code]'] = $tax_code;
		}
		// Add-ons and products ticked at checkout are taxed too, each with
		// its own code, so the estimate matches what the reader is charged.
		$line  = 1;
		$extra = 0;
		foreach ( array_unique( array_map( 'absint', (array) $request->get_param( 'addon_level_ids' ) ) ) as $addon_id ) {
			$addon = $addon_id > 0 && $addon_id !== $level->id ? $levels->find( $addon_id ) : null;
			if ( ! $addon || $addon->custom_amount_active() || (float) $addon->price <= 0 ) {
				continue;
			}
			$cents                                     = (int) round( (float) $addon->price * 100 );
			$extra                                    += $cents;
			$body[ "line_items[$line][amount]" ]       = $cents;
			$body[ "line_items[$line][reference]" ]    = 'addon-' . $addon->id;
			$body[ "line_items[$line][tax_behavior]" ] = 'exclusive';
			if ( '' !== $tax_code ) {
				$body[ "line_items[$line][tax_code]" ] = $tax_code;
			}
			++$line;
		}
		$product_ids = array_unique( array_map( 'absint', (array) $request->get_param( 'extra_ids' ) ) );
		if ( array() !== array_filter( $product_ids ) && $this->container->has( \PaywallProjectAccess\Extras\ExtraRepository::class ) ) {
			$products = $this->container->get( \PaywallProjectAccess\Extras\ExtraRepository::class );
			$tax      = new \PaywallProjectAccess\Gateways\Stripe\OneOffTax( $this->container->get( StripeGateway::class ), $settings );
			foreach ( $product_ids as $product_id ) {
				$product = $product_id > 0 ? $products->find( $product_id ) : null;
				if ( ! $product || $product->amount_cents() <= 0 ) {
					continue;
				}
				$extra                                    += $product->amount_cents();
				$body[ "line_items[$line][amount]" ]       = $product->amount_cents();
				$body[ "line_items[$line][reference]" ]    = 'extra-' . $product->id;
				$body[ "line_items[$line][tax_behavior]" ] = 'exclusive';
				$body[ "line_items[$line][tax_code]" ]     = $tax->product_code( $product->physical );
				++$line;
			}
		}

		// Stripe Tax requires at least a country to calculate.
		if ( '' !== $address_country ) {
			$body['customer_details[address][country]'] = $address_country;
			if ( '' !== $address_line1 ) {
				$body['customer_details[address][line1]'] = $address_line1;
			}
			if ( '' !== $address_city ) {
				$body['customer_details[address][city]'] = $address_city;
			}
			if ( '' !== $address_state ) {
				$body['customer_details[address][state]'] = $address_state;
			}
			if ( '' !== $address_zip ) {
				$body['customer_details[address][postal_code]'] = $address_zip;
			}
			$body['customer_details[address_source]'] = 'billing';
		} else {
			// No address — Stripe will use IP geolocation.
			$body['customer_details[ip_address]']     = \PaywallProjectAccess\Support\Request::remote_ip();
			$body['customer_details[address_source]'] = 'ip';
		}

		/** @var StripeGateway $stripe */
		$stripe   = $this->container->get( StripeGateway::class );
		$response = $stripe->request( 'POST', 'tax/calculations', $body );

		if ( ! empty( $response['error'] ) ) {
			// Non-fatal: return zero tax so checkout can still proceed.
			return new WP_REST_Response(
				array(
					'tax_amount_cents' => 0,
					'tax_display'      => '',
				)
			);
		}

		$tax_cents = (int) ( $response['tax_amount_exclusive'] ?? 0 );

		return new WP_REST_Response(
			array(
				'tax_amount_cents' => $tax_cents,
				'tax_display'      => $tax_cents > 0 ? $this->format_money( $tax_cents, $currency ) : '',
				'total_cents'      => $amount_cents + $extra + $tax_cents,
				'total_display'    => $this->format_money( $amount_cents + $extra + $tax_cents, $currency ),
			)
		);
	}

	/**
	 * Format an amount in cents as a display string.
	 *
	 * @param int    $cents    Amount in cents.
	 * @param string $currency ISO currency code.
	 * @return string
	 */
	private function format_money( int $cents, string $currency ): string {
		$amount = $cents / 100;
		$symbol = strtoupper( $currency ) === 'USD' ? '$' : strtoupper( $currency ) . ' ';
		return $symbol . number_format( $amount, 2 );
	}
}
