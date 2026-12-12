<?php
/**
 * Little Green Light API client.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Integrations\LittleGreenLight;

use WP_Error;

/**
 * The Little Green Light API (v1) calls the sync needs.
 *
 * Every call returns the decoded body, or a WP_Error whose data holds the
 * HTTP status (0 when the request never got an answer), so callers can tell
 * a passing outage from a request LGL will keep refusing.
 */
class LittleGreenLightClient {

	private const BASE = 'https://api.littlegreenlight.com/api/v1/';

	/**
	 * Constructor.
	 *
	 * @param string $api_key LGL API key.
	 */
	public function __construct( private readonly string $api_key ) {}

	/**
	 * Names of the items in one of LGL's lists, for the settings page:
	 * gift_types, gift_categories, payment_types, campaigns, funds, appeals.
	 *
	 * @param string $list_name List name.
	 * @return string[]|WP_Error
	 */
	public function names( string $list_name ) {
		$items = $this->all( $list_name );
		if ( is_wp_error( $items ) ) {
			return $items;
		}
		$names = array();
		foreach ( $items as $item ) {
			$name = (string) ( $item['name'] ?? $item['display_name'] ?? '' );
			if ( '' !== $name && false !== ( $item['is_active'] ?? true ) ) {
				$names[] = $name;
			}
		}
		return array_values( array_unique( $names ) );
	}

	/**
	 * Groups on the account.
	 *
	 * @return array<string,int>|WP_Error Group name => ID.
	 */
	public function groups() {
		$items = $this->all( 'groups' );
		if ( is_wp_error( $items ) ) {
			return $items;
		}
		$groups = array();
		foreach ( $items as $item ) {
			if ( '' !== (string) ( $item['name'] ?? '' ) ) {
				$groups[ (string) $item['name'] ] = (int) ( $item['id'] ?? 0 );
			}
		}
		return $groups;
	}

	/**
	 * Create a group.
	 *
	 * @param string $name Group name.
	 * @return int|WP_Error New group ID.
	 */
	public function create_group( string $name ) {
		$body = $this->request( 'POST', 'groups', array( 'name' => $name ) );
		return is_wp_error( $body ) ? $body : (int) ( $body['id'] ?? 0 );
	}

	/**
	 * The ID of the constituent with this email, 0 when there is none.
	 * LGL's email search matches parts of addresses, so the result is checked.
	 *
	 * @param string $email Email address.
	 * @return int|WP_Error
	 */
	public function find_constituent( string $email ) {
		$body = $this->request( 'GET', 'constituents/search?q[]=' . rawurlencode( 'eaddr=' . $email ) . '&expand=email_addresses&limit=25' );
		if ( is_wp_error( $body ) ) {
			return $body;
		}
		foreach ( (array) ( $body['items'] ?? array() ) as $item ) {
			foreach ( (array) ( is_array( $item ) ? ( $item['email_addresses'] ?? array() ) : array() ) as $row ) {
				if ( is_array( $row ) && 0 === strcasecmp( trim( (string) ( $row['address'] ?? '' ) ), trim( $email ) ) ) {
					return (int) ( $item['id'] ?? 0 );
				}
			}
		}
		return 0;
	}

	/**
	 * Create a constituent.
	 *
	 * @param array<string,mixed> $fields Constituent fields.
	 * @return array<string,mixed>|WP_Error
	 */
	public function create_constituent( array $fields ) {
		return $this->request( 'POST', 'constituents', $fields );
	}

	/**
	 * Update a constituent.
	 *
	 * @param int                 $id     Constituent ID.
	 * @param array<string,mixed> $fields Fields to change.
	 * @return array<string,mixed>|WP_Error
	 */
	public function update_constituent( int $id, array $fields ) {
		return $this->request( 'PATCH', 'constituents/' . $id, $fields );
	}

	/**
	 * Add an email address to a constituent as their preferred one.
	 *
	 * @param int    $id    Constituent ID.
	 * @param string $email Email address.
	 * @return array<string,mixed>|WP_Error
	 */
	public function add_email( int $id, string $email ) {
		return $this->request(
			'POST',
			'constituents/' . $id . '/email_addresses',
			array(
				'address'      => $email,
				'is_preferred' => true,
			)
		);
	}

	/**
	 * A constituent's group memberships.
	 *
	 * @param int $id Constituent ID.
	 * @return array<int,int>|WP_Error Group ID => membership ID.
	 */
	public function memberships( int $id ) {
		$body = $this->request( 'GET', 'constituents/' . $id . '/group_memberships?limit=100' );
		if ( is_wp_error( $body ) ) {
			return $body;
		}
		$memberships = array();
		foreach ( (array) ( $body['items'] ?? array() ) as $item ) {
			if ( is_array( $item ) ) {
				$memberships[ (int) ( $item['group_id'] ?? 0 ) ] = (int) ( $item['id'] ?? 0 );
			}
		}
		return $memberships;
	}

	/**
	 * Add a constituent to a group.
	 *
	 * @param int $id       Constituent ID.
	 * @param int $group_id Group ID.
	 * @return array<string,mixed>|WP_Error
	 */
	public function join_group( int $id, int $group_id ) {
		return $this->request( 'POST', 'constituents/' . $id . '/group_memberships', array( 'group_id' => $group_id ) );
	}

	/**
	 * End a group membership.
	 *
	 * @param int $membership_id Membership ID.
	 * @return array<string,mixed>|WP_Error
	 */
	public function leave_group( int $membership_id ) {
		return $this->request( 'DELETE', 'group_memberships/' . $membership_id );
	}

	/**
	 * Whether a gift with this external ID is already recorded.
	 *
	 * @param string $external_id External gift ID.
	 * @return bool|WP_Error
	 */
	public function gift_exists( string $external_id ) {
		$body = $this->request( 'GET', 'gifts/search?q[]=' . rawurlencode( 'external_gift_ids=' . $external_id ) . '&limit=1' );
		if ( is_wp_error( $body ) ) {
			return $body;
		}
		return array() !== (array) ( $body['items'] ?? array() );
	}

	/**
	 * Record a gift.
	 *
	 * @param int                 $id     Constituent ID.
	 * @param array<string,mixed> $fields Gift fields.
	 * @return array<string,mixed>|WP_Error
	 */
	public function create_gift( int $id, array $fields ) {
		return $this->request( 'POST', 'constituents/' . $id . '/gifts', $fields );
	}

	/**
	 * Every item in a list, a page at a time (up to a few hundred).
	 *
	 * @param string $list_name List path.
	 * @return array<int,array<string,mixed>>|WP_Error
	 */
	private function all( string $list_name ) {
		$items = array();
		for ( $offset = 0; $offset < 500; $offset += 100 ) {
			$body = $this->request( 'GET', $list_name . '?limit=100&offset=' . $offset );
			if ( is_wp_error( $body ) ) {
				return $body;
			}
			$page  = array_values( array_filter( (array) ( $body['items'] ?? array() ), 'is_array' ) );
			$items = array_merge( $items, $page );
			if ( count( $page ) < 100 ) {
				break;
			}
		}
		return $items;
	}

	/**
	 * Send one request.
	 *
	 * @param string                   $method HTTP method.
	 * @param string                   $path   Path under /api/v1/.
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
			return new WP_Error( 'ppaccess_lgl_http', $response->get_error_message(), array( 'status' => 0 ) );
		}

		$code    = (int) wp_remote_retrieve_response_code( $response );
		$raw     = (string) wp_remote_retrieve_body( $response );
		$decoded = '' !== $raw ? json_decode( $raw, true ) : array();
		$decoded = is_array( $decoded ) ? $decoded : array();
		if ( $code >= 200 && $code < 300 ) {
			return $decoded;
		}

		$message = trim( (string) ( $decoded['error'] ?? '' ) . ': ' . (string) ( $decoded['description'] ?? '' ), ': ' );
		if ( '' === $message && isset( $decoded['errors'] ) ) {
			$message = (string) wp_json_encode( $decoded['errors'] );
		}
		return new WP_Error( 'ppaccess_lgl_api', '' !== $message ? $message : 'HTTP ' . $code, array( 'status' => $code ) );
	}
}
