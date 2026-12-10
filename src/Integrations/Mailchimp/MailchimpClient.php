<?php
/**
 * Mailchimp Marketing API client.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Integrations\Mailchimp;

use WP_Error;

/**
 * The handful of Mailchimp Marketing API (v3) calls the sync needs.
 *
 * A Mailchimp API key ends in its data center ("…-us21"), which is also the
 * API host, so the key alone is enough to connect. Every call returns the
 * decoded body, or a WP_Error whose data holds the HTTP status (0 when the
 * request never got an answer), so callers can tell a passing outage from a
 * request Mailchimp will keep refusing.
 */
final class MailchimpClient {

	/**
	 * Constructor.
	 *
	 * @param string $api_key Mailchimp API key.
	 */
	public function __construct( private readonly string $api_key ) {}

	/**
	 * The data center in an API key ("us21"), or '' when the key has none.
	 *
	 * @param string $api_key API key.
	 * @return string
	 */
	public static function data_center( string $api_key ): string {
		$parts = explode( '-', trim( $api_key ) );
		$dc    = count( $parts ) > 1 ? strtolower( (string) end( $parts ) ) : '';
		return 1 === preg_match( '/^[a-z]+[0-9]+$/', $dc ) ? $dc : '';
	}

	/**
	 * Mailchimp's ID for an audience member: the MD5 of the lowercased email.
	 *
	 * @param string $email Email address.
	 * @return string
	 */
	public static function member_hash( string $email ): string {
		return md5( strtolower( trim( $email ) ) );
	}

	/**
	 * Audiences on the account.
	 *
	 * @return array<string,string>|WP_Error Audience ID => name.
	 */
	public function lists() {
		$body = $this->request( 'GET', 'lists?count=1000&fields=lists.id,lists.name' );
		if ( is_wp_error( $body ) ) {
			return $body;
		}
		$lists = array();
		foreach ( (array) ( $body['lists'] ?? array() ) as $list ) {
			if ( is_array( $list ) && '' !== (string) ( $list['id'] ?? '' ) ) {
				$lists[ (string) $list['id'] ] = (string) ( $list['name'] ?? $list['id'] );
			}
		}
		return $lists;
	}

	/**
	 * One audience member, or a WP_Error (status 404 when they are not on it).
	 *
	 * @param string $list_id Audience ID.
	 * @param string $email   Email address.
	 * @return array<string,mixed>|WP_Error
	 */
	public function member( string $list_id, string $email ) {
		return $this->request( 'GET', $this->member_path( $list_id, $email ) . '?fields=id,email_address,status' );
	}

	/**
	 * Add a member, or update one already there.
	 *
	 * Only status_if_new is sent, never status, so someone who unsubscribed
	 * stays unsubscribed: Mailchimp applies status_if_new to new members only.
	 *
	 * @param string               $list_id       Audience ID.
	 * @param string               $email         Email address.
	 * @param string               $status_if_new subscribed, or pending for a confirmation email.
	 * @param array<string,string> $merge_fields Merge fields (FNAME, LNAME).
	 * @return array<string,mixed>|WP_Error
	 */
	public function upsert_member( string $list_id, string $email, string $status_if_new, array $merge_fields ) {
		$body = array(
			'email_address' => $email,
			'status_if_new' => $status_if_new,
		);
		if ( array() !== $merge_fields ) {
			$body['merge_fields'] = $merge_fields;
		}
		return $this->request( 'PUT', $this->member_path( $list_id, $email ), $body );
	}

	/**
	 * Change a member's email address.
	 *
	 * @param string $list_id   Audience ID.
	 * @param string $old_email Address they are on the audience under.
	 * @param string $new_email New address.
	 * @return array<string,mixed>|WP_Error
	 */
	public function change_email( string $list_id, string $old_email, string $new_email ) {
		return $this->request( 'PATCH', $this->member_path( $list_id, $old_email ), array( 'email_address' => $new_email ) );
	}

	/**
	 * Add and remove tags on a member.
	 *
	 * @param string             $list_id Audience ID.
	 * @param string             $email   Email address.
	 * @param array<string,bool> $tags    Tag name => true to add, false to remove.
	 * @return array<string,mixed>|WP_Error
	 */
	public function set_tags( string $list_id, string $email, array $tags ) {
		$rows = array();
		foreach ( $tags as $name => $active ) {
			$rows[] = array(
				'name'   => (string) $name,
				'status' => $active ? 'active' : 'inactive',
			);
		}
		return $this->request( 'POST', $this->member_path( $list_id, $email ) . '/tags', array( 'tags' => $rows ) );
	}

	/**
	 * Path to one member.
	 *
	 * @param string $list_id Audience ID.
	 * @param string $email   Email address.
	 * @return string
	 */
	private function member_path( string $list_id, string $email ): string {
		return 'lists/' . rawurlencode( $list_id ) . '/members/' . self::member_hash( $email );
	}

	/**
	 * Send one request.
	 *
	 * @param string                   $method HTTP method.
	 * @param string                   $path   Path under /3.0/.
	 * @param array<string,mixed>|null $body   JSON body.
	 * @return array<string,mixed>|WP_Error
	 */
	private function request( string $method, string $path, ?array $body = null ) {
		$dc = self::data_center( $this->api_key );
		if ( '' === $dc ) {
			return new WP_Error( 'ppaccess_mailchimp_key', __( 'That doesn’t look like a Mailchimp API key. It should end in a dash and your data center, such as -us21.', 'paywallproject' ), array( 'status' => 401 ) );
		}
		$args = array(
			'method'  => $method,
			'timeout' => 15,
			'headers' => array(
				// Mailchimp takes any user name with the key as the password.
				'Authorization' => 'Basic ' . base64_encode( 'paywallproject:' . trim( $this->api_key ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic auth.
				'Content-Type'  => 'application/json',
			),
		);
		if ( null !== $body ) {
			$args['body'] = (string) wp_json_encode( $body );
		}
		$response = wp_remote_request( 'https://' . $dc . '.api.mailchimp.com/3.0/' . $path, $args );
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'ppaccess_mailchimp_http', $response->get_error_message(), array( 'status' => 0 ) );
		}

		$code    = (int) wp_remote_retrieve_response_code( $response );
		$raw     = (string) wp_remote_retrieve_body( $response );
		$decoded = '' !== $raw ? json_decode( $raw, true ) : array();
		$decoded = is_array( $decoded ) ? $decoded : array();
		if ( $code >= 200 && $code < 300 ) {
			return $decoded;
		}

		$message = trim( (string) ( $decoded['title'] ?? '' ) . ': ' . (string) ( $decoded['detail'] ?? '' ), ': ' );
		return new WP_Error(
			'ppaccess_mailchimp_api',
			'' !== $message ? $message : 'HTTP ' . $code,
			array(
				'status' => $code,
				'title'  => (string) ( $decoded['title'] ?? '' ),
			)
		);
	}
}
