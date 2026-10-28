<?php
/**
 * Newsletter Glue sending-engine client.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Integrations\NewsletterGlue;

use WP_Error;

/**
 * Talks to Newsletter Glue's own sending engine ("NG ESP") through the PHP
 * class Newsletter Glue Pro ships, NGL_NGESP.
 *
 * Going through their class rather than their cloud proxy directly means
 * their authentication, token refresh and site identity all keep working
 * without this plugin knowing about them. Written against Newsletter Glue
 * Pro 4.2; every call is guarded so an older or newer version that lacks a
 * method fails as "not available" instead of fatally.
 */
final class NgEspClient implements NewsletterGlueClient {

	/**
	 * Lazily created NGL_NGESP instance.
	 *
	 * @var object|null
	 */
	private ?object $esp = null;

	/**
	 * Whether Newsletter Glue is active with its own sending engine connected.
	 *
	 * @return bool
	 */
	public function available(): bool {
		return null !== $this->esp();
	}

	/**
	 * Lists on the connected brand.
	 *
	 * @return array<string,string> List ID => name.
	 */
	public function lists(): array {
		$esp = $this->esp();
		if ( null === $esp || ! method_exists( $esp, 'get_lists' ) ) {
			return array();
		}
		$lists = $esp->get_lists();
		return is_array( $lists ) ? array_map( 'strval', $lists ) : array();
	}

	/**
	 * Names of the custom fields on a list.
	 *
	 * @param string $list_id List ID.
	 * @return string[]
	 */
	public function custom_field_names( string $list_id ): array {
		$esp = $this->esp();
		if ( null === $esp || ! method_exists( $esp, 'get_custom_fields_full' ) ) {
			return array();
		}
		$names = array();
		foreach ( (array) $esp->get_custom_fields_full( $list_id ) as $field ) {
			if ( is_array( $field ) && isset( $field['name'] ) ) {
				$names[] = (string) $field['name'];
			}
		}
		return $names;
	}

	/**
	 * Create text custom fields on a list.
	 *
	 * @param string   $list_id List ID.
	 * @param string[] $names   Field names.
	 * @return true|WP_Error
	 */
	public function create_custom_fields( string $list_id, array $names ) {
		$esp = $this->esp();
		if ( null === $esp || ! method_exists( $esp, 'save_custom_fields_admin' ) ) {
			return $this->unavailable();
		}
		$fields = array();
		foreach ( $names as $name ) {
			$fields[] = array(
				'name' => $name,
				'type' => 'Text',
			);
		}
		return $this->outcome( $esp->save_custom_fields_admin( $list_id, $fields ) );
	}

	/**
	 * Names of the segments on a list.
	 *
	 * @param string $list_id List ID.
	 * @return string[]
	 */
	public function segment_names( string $list_id ): array {
		$esp = $this->esp();
		if ( null === $esp || ! method_exists( $esp, 'get_segments_full' ) ) {
			return array();
		}
		$names = array();
		foreach ( (array) $esp->get_segments_full( $list_id ) as $segment ) {
			if ( is_array( $segment ) && isset( $segment['name'] ) ) {
				$names[] = (string) $segment['name'];
			}
		}
		return $names;
	}

	/**
	 * Create a segment.
	 *
	 * @param string                                  $list_id    List ID.
	 * @param string                                  $name       Segment name.
	 * @param array<int,array<int,array<int,string>>> $conditions AND-groups of OR-conditions.
	 * @return true|WP_Error
	 */
	public function create_segment( string $list_id, string $name, array $conditions ) {
		$esp = $this->esp();
		if ( null === $esp || ! method_exists( $esp, 'create_segment_admin' ) ) {
			return $this->unavailable();
		}
		return $this->outcome( $esp->create_segment_admin( $list_id, $name, $conditions ) );
	}

	/**
	 * Find a subscriber on a list by email.
	 *
	 * @param string $list_id List ID.
	 * @param string $email   Email address.
	 * @return array{id:int,email:string,unsubscribed:bool,blocked:bool}|null|WP_Error
	 */
	public function find_subscriber( string $list_id, string $email ) {
		$esp = $this->esp();
		if ( null === $esp || ! method_exists( $esp, 'get_subscribers_admin' ) ) {
			return $this->unavailable();
		}

		// The search matches name or email as a substring, so the result is
		// narrowed to an exact, case-insensitive email match here.
		$result = $esp->get_subscribers_admin( $list_id, 1, 25, $email );
		if ( $result instanceof WP_Error ) {
			return $result;
		}

		return self::match_subscriber( is_array( $result ) ? $result : array(), $email );
	}

	/**
	 * Add a new subscriber to a list.
	 *
	 * @param string               $list_id List ID.
	 * @param string               $email   Email address.
	 * @param string               $name    Full name.
	 * @param array<string,string> $fields  Custom field values.
	 * @return true|WP_Error
	 */
	public function add_subscriber( string $list_id, string $email, string $name, array $fields ) {
		$esp = $this->esp();
		if ( null === $esp || ! method_exists( $esp, 'add_subscriber_admin' ) ) {
			return $this->unavailable();
		}
		return $this->outcome( $esp->add_subscriber_admin( $list_id, $email, $name, $fields ) );
	}

	/**
	 * Update an existing subscriber's name, email or custom fields.
	 *
	 * @param string              $list_id       List ID.
	 * @param int                 $subscriber_id Subscriber ID.
	 * @param array<string,mixed> $args          Any of: name, email, custom_fields.
	 * @return true|WP_Error
	 */
	public function update_subscriber( string $list_id, int $subscriber_id, array $args ) {
		$esp = $this->esp();
		if ( null === $esp || ! method_exists( $esp, 'update_subscriber_fields_admin' ) ) {
			return $this->unavailable();
		}
		return $this->outcome( $esp->update_subscriber_fields_admin( $list_id, $subscriber_id, $args ) );
	}

	/**
	 * Subscribe someone to a list the way a signup form would, so a list set
	 * to confirmed opt-in sends its confirmation email rather than adding them
	 * silently. For a reader asking to join a newsletter from My Account.
	 *
	 * @param string $list_id List ID.
	 * @param string $email   Email address.
	 * @param string $name    Full name.
	 * @return true|WP_Error
	 */
	public function subscribe( string $list_id, string $email, string $name ) {
		$esp = $this->esp();
		if ( null === $esp || ! method_exists( $esp, 'add_user' ) ) {
			return $this->unavailable();
		}
		$result = $esp->add_user(
			array(
				'email'   => $email,
				'name'    => $name,
				'list_id' => $list_id,
			)
		);
		if ( $result instanceof WP_Error ) {
			return $result;
		}
		return true === $result ? true : new WP_Error( 'ppaccess_ngesp_subscribe_failed', __( 'Newsletter Glue did not accept the signup.', 'paywallproject' ) );
	}

	/**
	 * Unsubscribe or resubscribe an existing subscriber on one list.
	 *
	 * @param string $list_id       List ID.
	 * @param int    $subscriber_id Subscriber ID.
	 * @param string $action        'unsubscribe' or 'resubscribe'.
	 * @return true|WP_Error
	 */
	public function set_list_status( string $list_id, int $subscriber_id, string $action ) {
		$esp = $this->esp();
		if ( null === $esp || ! method_exists( $esp, 'update_subscriber_status_admin' ) ) {
			return $this->unavailable();
		}
		return $this->outcome( $esp->update_subscriber_status_admin( $list_id, $subscriber_id, $action ) );
	}

	/**
	 * Segments on a list that a Newsletter Glue admin has made reader-
	 * manageable, each backed by its own hidden opt-out field.
	 *
	 * @param string $list_id List ID.
	 * @return array<int,array{segment_id:int,name:string,field_name:string}>
	 */
	public function manageable_segments( string $list_id ): array {
		if ( null === $this->esp() || ! method_exists( 'NGL_NGESP', 'get_manageable_segments_for_list' ) ) {
			return array();
		}
		$out = array();
		foreach ( (array) \NGL_NGESP::get_manageable_segments_for_list( $list_id ) as $entry ) {
			if ( is_array( $entry ) && ! empty( $entry['segment_id'] ) && ! empty( $entry['field_name'] ) ) {
				$out[] = array(
					'segment_id' => (int) $entry['segment_id'],
					'name'       => (string) ( $entry['segment_name'] ?? '' ),
					'field_name' => (string) $entry['field_name'],
				);
			}
		}
		return $out;
	}

	/**
	 * IDs of the segments a subscriber is currently in. Newsletter Glue keeps
	 * this as a cache, so it can trail a just-made change by a moment.
	 *
	 * @param string $list_id       List ID.
	 * @param int    $subscriber_id Subscriber ID.
	 * @return int[]|WP_Error
	 */
	public function segment_ids_for( string $list_id, int $subscriber_id ) {
		$esp = $this->esp();
		if ( null === $esp || ! method_exists( $esp, 'get_subscriber_segments_admin' ) ) {
			return $this->unavailable();
		}
		$result = $esp->get_subscriber_segments_admin( $list_id, $subscriber_id );
		if ( $result instanceof WP_Error ) {
			return $result;
		}
		$ids = array();
		foreach ( (array) ( $result['segments'] ?? array() ) as $segment ) {
			if ( is_array( $segment ) && isset( $segment['id'] ) ) {
				$ids[] = (int) $segment['id'];
			}
		}
		return $ids;
	}

	/**
	 * Opt a subscriber in to or out of one manageable segment.
	 *
	 * Uses Newsletter Glue's own convention for these fields — "ON" opted in,
	 * "OFF" opted out — then asks it to re-check that one subscriber's
	 * membership in that one segment, the same scoped update its own Manage
	 * Subscription page makes, rather than recalculating the whole list.
	 *
	 * @param string $list_id       List ID.
	 * @param int    $subscriber_id Subscriber ID.
	 * @param int    $segment_id    Segment ID.
	 * @param string $field_name    The segment's opt-out field.
	 * @param bool   $opted_in      Whether they want this segment.
	 * @return true|WP_Error
	 */
	public function set_segment_preference( string $list_id, int $subscriber_id, int $segment_id, string $field_name, bool $opted_in ) {
		$updated = $this->update_subscriber( $list_id, $subscriber_id, array( 'custom_fields' => array( $field_name => $opted_in ? 'ON' : 'OFF' ) ) );
		if ( $updated instanceof WP_Error ) {
			return $updated;
		}
		$esp = $this->esp();
		if ( null !== $esp && isset( $esp->api ) && is_object( $esp->api ) && method_exists( $esp->api, 'recalculate_segment_for_subscriber' ) ) {
			// Best effort: the preference is already saved, and Newsletter Glue
			// recalculates segments on its own schedule regardless.
			$esp->api->recalculate_segment_for_subscriber( $segment_id, $subscriber_id, $field_name );
		}
		return true;
	}

	/**
	 * Pick the exact email match out of a subscriber search response.
	 *
	 * The proxy's response is either { subscribers: [...] } or a bare list of
	 * rows depending on version, so both are accepted.
	 *
	 * @param array<mixed> $response Search response.
	 * @param string       $email    Email being looked for.
	 * @return array{id:int,email:string,unsubscribed:bool,blocked:bool}|null
	 */
	public static function match_subscriber( array $response, string $email ): ?array {
		$rows = isset( $response['subscribers'] ) && is_array( $response['subscribers'] ) ? $response['subscribers'] : $response;
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || ! isset( $row['id'], $row['email'] ) ) {
				continue;
			}
			if ( 0 === strcasecmp( trim( (string) $row['email'] ), trim( $email ) ) ) {
				return array(
					'id'           => (int) $row['id'],
					'email'        => (string) $row['email'],
					'unsubscribed' => ! empty( $row['unsubscribed'] ),
					// Bounced or marked as spam. Newsletter Glue will not mail
					// these addresses, so they cannot simply be resubscribed.
					'blocked'      => ! empty( $row['bounced'] ) || ! empty( $row['complaint'] ),
				);
			}
		}
		return null;
	}

	/**
	 * The connected NGL_NGESP instance, or null when Newsletter Glue is not
	 * active or is using a third-party ESP instead of its own engine.
	 *
	 * @return object|null
	 */
	private function esp(): ?object {
		if ( null !== $this->esp ) {
			return $this->esp;
		}
		if ( ! function_exists( 'newsletterglue_default_connection' ) || 'ngesp' !== newsletterglue_default_connection() ) {
			return null;
		}
		if ( ! class_exists( 'NGL_NGESP' ) && function_exists( 'newsletterglue_get_path' ) ) {
			$init = newsletterglue_get_path( 'ngesp' ) . '/init.php';
			if ( is_readable( $init ) ) {
				include_once $init;
			}
		}
		if ( ! class_exists( 'NGL_NGESP' ) ) {
			return null;
		}

		$esp = new \NGL_NGESP();
		if ( empty( $esp->api ) && method_exists( $esp, 'connect' ) ) {
			$esp->connect();
		}
		if ( empty( $esp->api ) ) {
			return null;
		}

		$this->esp = $esp;
		return $this->esp;
	}

	/**
	 * Normalise a Newsletter Glue response to true or WP_Error.
	 *
	 * Their admin methods return the decoded proxy response on success, which
	 * can carry an `error` key instead of being a WP_Error.
	 *
	 * @param mixed $response Response.
	 * @return true|WP_Error
	 */
	private function outcome( mixed $response ) {
		if ( $response instanceof WP_Error ) {
			return $response;
		}
		if ( is_array( $response ) && ! empty( $response['error'] ) ) {
			return new WP_Error( 'ppaccess_ngesp_error', is_string( $response['error'] ) ? $response['error'] : __( 'Newsletter Glue returned an error.', 'paywallproject' ) );
		}
		return true;
	}

	/**
	 * Error for when Newsletter Glue is not connected.
	 *
	 * @return WP_Error
	 */
	private function unavailable(): WP_Error {
		return new WP_Error( 'ppaccess_ngesp_unavailable', __( 'Newsletter Glue is not active, or is not using its own sending engine.', 'paywallproject' ) );
	}
}
