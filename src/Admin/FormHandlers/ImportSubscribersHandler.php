<?php
/**
 * Import subscribers from CSV.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- CSV import/export uses PHP streams for uploaded files and response output.

use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Gateways\Stripe\StripeGateway;
use PaywallProjectAccess\Subscriptions\PaymentHistory;
use PaywallProjectAccess\Support\Settings;
use PaywallProjectAccess\Support\Capabilities;

/**
 * Import subscribers handler.
 */
final class ImportSubscribersHandler extends FormHandler {

	/**
	 * Returns the action name for this handler.
	 *
	 * @return string
	 */
	public function action(): string {
		return 'ppaccess_import_subscribers';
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
		check_admin_referer( 'ppaccess_import_subscribers' );
		// The temporary path is PHP's own upload location; is_uploaded_file()
		// below refuses anything that did not arrive through this request.
		// $_FILES is not slashed by WordPress, and wp_unslash() would strip the
		// backslashes out of a Windows temp path.
		$path = isset( $_FILES['csv_file']['tmp_name'] ) ? sanitize_text_field( (string) $_FILES['csv_file']['tmp_name'] ) : '';
		if ( '' === $path || ! is_uploaded_file( $path ) ) {
			$this->redirect_with_notice( 'ppaccess-tools', __( 'No file uploaded.', 'paywallproject' ), 'error' );
		}
		$handle   = fopen( $path, 'r' );
		$imported = 0;
		$header   = null;
		// phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- Standard CSV reading pattern.
		while ( false !== ( $row = fgetcsv( $handle ) ) ) {
			if ( null === $header ) {
				$header = array_map( 'strtolower', $row );
				continue;
			}
			$record = array_combine( $header, $row );
			$email  = isset( $record['email'] ) ? sanitize_email( (string) $record['email'] ) : '';
			if ( ! is_email( $email ) ) {
				continue;
			}
			$user = get_user_by( 'email', $email );
			if ( ! $user ) {
				$user_id = wp_create_user( $email, wp_generate_password( 16, true ), $email );
				if ( is_wp_error( $user_id ) ) {
					continue;
				}
				$user = get_user_by( 'id', $user_id );
			}
			// An imported reader may have paid somewhere this site never saw.
			PaymentHistory::mark_outside_checkout( $user->ID, 'csv_import' );
			$first_name = isset( $record['first_name'] ) ? sanitize_text_field( (string) $record['first_name'] ) : '';
			$last_name  = isset( $record['last_name'] ) ? sanitize_text_field( (string) $record['last_name'] ) : '';
			if ( '' !== $first_name || '' !== $last_name ) {
				$name_update = array( 'ID' => $user->ID );
				if ( '' !== $first_name ) {
					$name_update['first_name'] = $first_name;
				}
				if ( '' !== $last_name ) {
					$name_update['last_name'] = $last_name;
				}
				$display = trim( $first_name . ' ' . $last_name );
				if ( '' !== $display ) {
					$name_update['display_name'] = $display;
				}
				wp_update_user( $name_update );
			}
			if ( isset( $record['level_id'] ) ) {
				update_user_meta( $user->ID, Subscriber::META_LEVEL_ID, (int) $record['level_id'] );
			}
			if ( isset( $record['status'] ) ) {
				update_user_meta( $user->ID, Subscriber::META_STATUS, sanitize_key( (string) $record['status'] ) );
			}
			if ( isset( $record['expires'] ) ) {
				$ts = is_numeric( $record['expires'] ) ? (int) $record['expires'] : strtotime( (string) $record['expires'] );
				if ( $ts ) {
					update_user_meta( $user->ID, Subscriber::META_EXPIRES, (int) $ts );
				}
			}
			if ( isset( $record['customer_id'] ) ) {
				update_user_meta( $user->ID, Subscriber::META_CUSTOMER_ID, sanitize_text_field( (string) $record['customer_id'] ) );
			}
			$sub_id = isset( $record['subscription_id'] ) ? sanitize_text_field( (string) $record['subscription_id'] ) : '';
			if ( '' === $sub_id && isset( $record['customer_id'] ) && '' !== $record['customer_id'] ) {
				$sub_id = $this->fetch_subscription_from_stripe( sanitize_text_field( (string) $record['customer_id'] ) );
			}
			if ( '' !== $sub_id ) {
				update_user_meta( $user->ID, Subscriber::META_SUBSCRIPTION, $sub_id );
			}
			if ( isset( $record['gateway'] ) ) {
				update_user_meta( $user->ID, Subscriber::META_PAYMENT_GATEWAY, sanitize_text_field( (string) $record['gateway'] ) );
			}
			$shipping = array(
				'name'        => sanitize_text_field( (string) ( $record['shipping_name'] ?? '' ) ),
				'line1'       => sanitize_text_field( (string) ( $record['shipping_line1'] ?? '' ) ),
				'line2'       => sanitize_text_field( (string) ( $record['shipping_line2'] ?? '' ) ),
				'city'        => sanitize_text_field( (string) ( $record['shipping_city'] ?? '' ) ),
				'state'       => sanitize_text_field( (string) ( $record['shipping_state'] ?? '' ) ),
				'postal_code' => sanitize_text_field( (string) ( $record['shipping_postal_code'] ?? '' ) ),
				'country'     => strtoupper( sanitize_text_field( (string) ( $record['shipping_country'] ?? '' ) ) ),
			);
			if ( ! empty( array_filter( $shipping ) ) ) {
				update_user_meta( $user->ID, '_ppaccess_shipping_address', $shipping );
			}
			$phone = isset( $record['phone'] ) ? sanitize_text_field( (string) $record['phone'] ) : '';
			if ( '' !== $phone ) {
				update_user_meta( $user->ID, '_ppaccess_phone', $phone );
			}
			++$imported;
		}
		fclose( $handle );

		$this->redirect_with_notice(
			'ppaccess-tools',
			sprintf( /* translators: %d = count */ __( 'Imported %d rows.', 'paywallproject' ), $imported )
		);
	}

	/**
	 * Fetches subscription ID from Stripe by customer ID.
	 *
	 * @param string $customer_id The customer ID.
	 * @return string The subscription ID or empty string.
	 */
	private function fetch_subscription_from_stripe( string $customer_id ): string {
		if ( '' === $customer_id ) {
			return '';
		}
		$settings = new Settings();
		$stripe   = new StripeGateway( $settings );
		if ( ! $stripe->is_configured() ) {
			return '';
		}
		$response = $stripe->request(
			'GET',
			'subscriptions',
			array(
				'customer' => $customer_id,
				'limit'    => 1,
				'status'   => 'all',
			)
		);
		if ( ! empty( $response['data'][0]['id'] ) ) {
			return (string) $response['data'][0]['id'];
		}
		return '';
	}
}
