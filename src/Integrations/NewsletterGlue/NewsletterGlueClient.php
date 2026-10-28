<?php
/**
 * What the sync needs from Newsletter Glue's sending engine.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Integrations\NewsletterGlue;

/**
 * What the sync needs from Newsletter Glue's sending engine.
 *
 * Kept to the handful of operations the sync uses so it can be tested
 * without Newsletter Glue installed, and so a change on their side has one
 * place to land. Every method that talks to Newsletter Glue returns a
 * WP_Error on failure rather than throwing, matching their API.
 */
interface NewsletterGlueClient {

	/**
	 * Whether Newsletter Glue is active with its own sending engine connected.
	 *
	 * @return bool
	 */
	public function available(): bool;

	/**
	 * Lists on the connected brand.
	 *
	 * @return array<string,string> List ID => name.
	 */
	public function lists(): array;

	/**
	 * Names of the custom fields on a list.
	 *
	 * @param string $list_id List ID.
	 * @return string[]
	 */
	public function custom_field_names( string $list_id ): array;

	/**
	 * Create text custom fields on a list.
	 *
	 * @param string   $list_id List ID.
	 * @param string[] $names   Field names.
	 * @return true|\WP_Error
	 */
	public function create_custom_fields( string $list_id, array $names );

	/**
	 * Names of the segments on a list.
	 *
	 * @param string $list_id List ID.
	 * @return string[]
	 */
	public function segment_names( string $list_id ): array;

	/**
	 * Create a segment.
	 *
	 * @param string                                  $list_id    List ID.
	 * @param string                                  $name       Segment name.
	 * @param array<int,array<int,array<int,string>>> $conditions AND-groups of OR-conditions: [[[field, comparison, value]]].
	 * @return true|\WP_Error
	 */
	public function create_segment( string $list_id, string $name, array $conditions );

	/**
	 * Find a subscriber on a list by email.
	 *
	 * @param string $list_id List ID.
	 * @param string $email   Email address.
	 * @return array{id:int,email:string,unsubscribed:bool,blocked:bool}|null|\WP_Error Null when not on the list.
	 */
	public function find_subscriber( string $list_id, string $email );

	/**
	 * Add a new subscriber to a list.
	 *
	 * @param string               $list_id List ID.
	 * @param string               $email   Email address.
	 * @param string               $name    Full name.
	 * @param array<string,string> $fields  Custom field values.
	 * @return true|\WP_Error
	 */
	public function add_subscriber( string $list_id, string $email, string $name, array $fields );

	/**
	 * Update an existing subscriber's name, email or custom fields.
	 *
	 * Never changes their subscription status — that belongs to the reader.
	 *
	 * @param string              $list_id       List ID.
	 * @param int                 $subscriber_id Subscriber ID.
	 * @param array<string,mixed> $args          Any of: name, email, custom_fields.
	 * @return true|\WP_Error
	 */
	public function update_subscriber( string $list_id, int $subscriber_id, array $args );

	/**
	 * Subscribe someone the way a signup form would, honouring the list's
	 * confirmed opt-in setting.
	 *
	 * @param string $list_id List ID.
	 * @param string $email   Email address.
	 * @param string $name    Full name.
	 * @return true|\WP_Error
	 */
	public function subscribe( string $list_id, string $email, string $name );

	/**
	 * Unsubscribe or resubscribe an existing subscriber on one list.
	 *
	 * @param string $list_id       List ID.
	 * @param int    $subscriber_id Subscriber ID.
	 * @param string $action        'unsubscribe' or 'resubscribe'.
	 * @return true|\WP_Error
	 */
	public function set_list_status( string $list_id, int $subscriber_id, string $action );

	/**
	 * Reader-manageable segments on a list.
	 *
	 * @param string $list_id List ID.
	 * @return array<int,array{segment_id:int,name:string,field_name:string}>
	 */
	public function manageable_segments( string $list_id ): array;

	/**
	 * IDs of the segments a subscriber is in.
	 *
	 * @param string $list_id       List ID.
	 * @param int    $subscriber_id Subscriber ID.
	 * @return int[]|\WP_Error
	 */
	public function segment_ids_for( string $list_id, int $subscriber_id );

	/**
	 * Opt a subscriber in to or out of one manageable segment.
	 *
	 * @param string $list_id       List ID.
	 * @param int    $subscriber_id Subscriber ID.
	 * @param int    $segment_id    Segment ID.
	 * @param string $field_name    The segment's opt-out field.
	 * @param bool   $opted_in      Whether they want this segment.
	 * @return true|\WP_Error
	 */
	public function set_segment_preference( string $list_id, int $subscriber_id, int $segment_id, string $field_name, bool $opted_in );
}
