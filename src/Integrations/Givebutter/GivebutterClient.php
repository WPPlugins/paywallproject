<?php
/**
 * Givebutter API client.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Integrations\Givebutter;

use WP_Error;

/**
 * The handful of Givebutter API (v1) calls the sync needs.
 *
 * Every call returns the decoded body, or a WP_Error whose data holds the
 * HTTP status (0 when the request never got an answer), so callers can tell
 * a passing outage from a request Givebutter will keep refusing.
 */
class GivebutterClient {

	private const BASE = 'https://api.givebutter.com/v1/';

	/**
	 * Constructor.
	 *
	 * @param string $api_key Givebutter API key.
	 */
	public function __construct( private readonly string $api_key ) {}

	/**
	 * Campaigns on the account, for the settings page.
	 *
	 * @return array<string,string>|WP_Error Campaign code => title.
	 */
	public function campaigns() {
		$campaigns = array();
		$path      = 'campaigns';
		// A few pages is plenty for a settings dropdown.
		for ( $page = 1; $page <= 5; $page++ ) {
			$body = $this->request( 'GET', $path . '?page=' . $page );
			if ( is_wp_error( $body ) ) {
				return $body;
			}
			foreach ( (array) ( $body['data'] ?? array() ) as $campaign ) {
				if ( is_array( $campaign ) && '' !== (string) ( $campaign['code'] ?? '' ) ) {
					$campaigns[ (string) $campaign['code'] ] = (string) ( $campaign['title'] ?? $campaign['code'] );
				}
			}
			if ( empty( $body['links']['next'] ) ) {
				break;
			}
		}
		return $campaigns;
	}

	/**
	 * The ID of the contact with this email, 0 when there is none.
	 *
	 * @param string $email Email address.
	 * @return int|WP_Error
	 */
	public function find_contact( string $email ) {
		$body = $this->request( 'GET', 'contacts?email=' . rawurlencode( $email ) );
		if ( is_wp_error( $body ) ) {
			return $body;
		}
		foreach ( (array) ( $body['data'] ?? array() ) as $contact ) {
			if ( is_array( $contact ) && self::has_email( $contact, $email ) ) {
				return (int) ( $contact['id'] ?? 0 );
			}
		}
		return 0;
	}

	/**
	 * Create a contact. Givebutter matches it to an existing one by email
	 * first, and returns that one instead of making a duplicate.
	 *
	 * @param array<string,mixed> $fields Contact fields.
	 * @return array<string,mixed>|WP_Error
	 */
	public function create_contact( array $fields ) {
		return $this->request( 'POST', 'contacts', $fields );
	}

	/**
	 * Update a contact.
	 *
	 * @param int                 $id     Contact ID.
	 * @param array<string,mixed> $fields Fields to change.
	 * @return array<string,mixed>|WP_Error
	 */
	public function update_contact( int $id, array $fields ) {
		return $this->request( 'PUT', 'contacts/' . $id, $fields );
	}

	/**
	 * Add tags to a contact, keeping the ones it has.
	 *
	 * @param int      $id   Contact ID.
	 * @param string[] $tags Tag names.
	 * @return array<string,mixed>|WP_Error
	 */
	public function add_tags( int $id, array $tags ) {
		return $this->request( 'POST', 'contacts/' . $id . '/tags/add', array( 'tags' => array_values( $tags ) ) );
	}

	/**
	 * Remove tags from a contact.
	 *
	 * @param int      $id   Contact ID.
	 * @param string[] $tags Tag names.
	 * @return array<string,mixed>|WP_Error
	 */
	public function remove_tags( int $id, array $tags ) {
		return $this->request( 'POST', 'contacts/' . $id . '/tags/remove', array( 'tags' => array_values( $tags ) ) );
	}

	/**
	 * Record a payment made outside Givebutter.
	 *
	 * @param array<string,mixed> $fields Transaction fields.
	 * @return array<string,mixed>|WP_Error
	 */
	public function create_transaction( array $fields ) {
		return $this->request( 'POST', 'transactions', $fields );
	}

	/**
	 * Whether a contact has an email address, primary or not.
	 *
	 * @param array<string,mixed> $contact Contact.
	 * @param string              $email   Email address.
	 * @return bool
	 */
	private static function has_email( array $contact, string $email ): bool {
		$emails = array( $contact['primary_email'] ?? '', $contact['email'] ?? '' );
		foreach ( (array) ( $contact['emails'] ?? array() ) as $row ) {
			$emails[] = is_array( $row ) ? ( $row['value'] ?? '' ) : $row;
		}
		foreach ( $emails as $candidate ) {
			if ( is_string( $candidate ) && '' !== $candidate && 0 === strcasecmp( trim( $candidate ), trim( $email ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Send one request.
	 *
	 * @param string                   $method HTTP method.
	 * @param string                   $path   Path under /v1/.
	 * @param array<string,mixed>|null $body   JSON body.
	 * @return array<string,mixed>|WP_Error
	 */
	private function request( string $method, string $path, ?array $body = null ) {
		$args = array(
			'method'  => $method,
			'timeout' => 15,
			'headers' => array(
				'Authorization' => 'Bearer ' . trim( $this->api_key ),
				'Accept'        => 'application/json',
				'Content-Type'  => 'application/json',
			),
		);
		if ( null !== $body ) {
			$args['body'] = (string) wp_json_encode( $body );
		}
		$response = wp_remote_request( self::BASE . $path, $args );
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'ppaccess_givebutter_http', $response->get_error_message(), array( 'status' => 0 ) );
		}

		$code    = (int) wp_remote_retrieve_response_code( $response );
		$raw     = (string) wp_remote_retrieve_body( $response );
		$decoded = '' !== $raw ? json_decode( $raw, true ) : array();
		$decoded = is_array( $decoded ) ? $decoded : array();
		if ( $code >= 200 && $code < 300 ) {
			return $decoded;
		}

		$message = (string) ( $decoded['message'] ?? '' );
		foreach ( (array) ( $decoded['errors'] ?? array() ) as $field => $errors ) {
			$message .= ' ' . $field . ': ' . implode( ' ', array_map( 'strval', (array) $errors ) );
		}
		$message = trim( $message );
		return new WP_Error( 'ppaccess_givebutter_api', '' !== $message ? $message : 'HTTP ' . $code, array( 'status' => $code ) );
	}
}
