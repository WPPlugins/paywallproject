<?php
/**
 * Group account abilities.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Abilities;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are escaped at REST output boundaries.

use PaywallProjectAccess\Container;
use PaywallProjectAccess\Domain\GroupAccount;
use PaywallProjectAccess\Groups\GroupService;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Support\ActorContext;
use PaywallProjectAccess\Support\Capabilities;
use PaywallProjectAccess\Support\OperationException;
use WP_Error;
use WP_User;

/**
 * Read and write abilities about group accounts.
 *
 * @package PaywallProjectAccess
 */
final class GroupAbilities {

	/**
	 * Definitions this class contributes.
	 *
	 * @param Container $container DI container, resolved lazily inside each callback.
	 * @return list<AbilityDefinition>
	 */
	public static function definitions( Container $container ): array {
		$group = array(
			'type'       => 'object',
			'properties' => array(
				'id'         => array( 'type' => 'integer' ),
				'name'       => array( 'type' => 'string' ),
				'owner_id'   => array( 'type' => 'integer' ),
				'level_id'   => array( 'type' => 'integer' ),
				'seats'      => array( 'type' => 'integer' ),
				'used_seats' => array( 'type' => 'integer' ),
			),
		);
		return array(
			new AbilityDefinition(
				name: 'list-groups',
				label: __( 'List groups', 'paywallproject' ),
				description: __( 'List the group accounts on the Group Accounts screen, newest first, in pages of at most 100, with owner, level, seats, and seats used.', 'paywallproject' ),
				capability: Capabilities::VIEW,
				input_schema: array(
					'type'                 => 'object',
					'properties'           => InsightAbilities::paging_schema(),
					'additionalProperties' => false,
				),
				output_schema: InsightAbilities::page_schema(),
				execute: static function ( array $input ): array {
					list( $page, $per_page ) = InsightAbilities::paging( $input );
					$groups                  = array();
					foreach (
						get_posts(
							array(
								'post_type'      => GroupAccount::POST_TYPE,
								'post_status'    => 'publish',
								'posts_per_page' => $per_page + 1,
								'offset'         => ( $page - 1 ) * $per_page,
								'orderby'        => array(
									'date' => 'DESC',
									'ID'   => 'DESC',
								),
							)
						) as $post
					) {
						$group = GroupAccount::find( (int) $post->ID );
						if ( $group ) {
							$groups[] = $group;
						}
					}
					$page_groups = array_slice( $groups, 0, $per_page );
					$used        = self::used_seats( array_map( static fn( GroupAccount $g ): int => $g->id, $page_groups ) );
					return array(
						'items'    => array_map( static fn( GroupAccount $g ): array => self::summary( $g, $used[ $g->id ] ?? 0 ), $page_groups ),
						'page'     => $page,
						'per_page' => $per_page,
						'has_more' => count( $groups ) > $per_page,
					);
				},
				read_only: true,
				idempotent: true
			),
			new AbilityDefinition(
				name: 'get-group',
				label: __( 'Get group', 'paywallproject' ),
				description: __( 'Read one group account by ID with its members, their group role, and member status. Staff accounts are left out of the member list and counted in hidden_members, so members plus hidden_members equals used_seats.', 'paywallproject' ),
				capability: Capabilities::VIEW,
				input_schema: array(
					'type'                 => 'object',
					'properties'           => array(
						'group_id' => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
					),
					'required'             => array( 'group_id' ),
					'additionalProperties' => false,
				),
				output_schema: array(
					'type'       => 'object',
					'properties' => $group['properties'] + array(
						'members'        => array(
							'type'  => 'array',
							'items' => array( 'type' => 'object' ),
						),
						'hidden_members' => array( 'type' => 'integer' ),
					),
				),
				execute: static function ( array $input ): array|WP_Error {
					$found = GroupAccount::find( (int) ( $input['group_id'] ?? 0 ) );
					if ( ! $found || 'publish' !== get_post_status( $found->id ) ) {
						return new WP_Error( 'group_not_found', __( 'No group matches the given group_id.', 'paywallproject' ) );
					}
					$members = array();
					$hidden  = 0;
					foreach ( $found->members() as $user ) {
						if ( $user instanceof WP_User && SubscriberAbilities::is_staff( $user ) ) {
							++$hidden;
						} elseif ( $user instanceof WP_User ) {
							$members[] = array(
								'user_id'      => (int) $user->ID,
								'email'        => (string) $user->user_email,
								'display_name' => (string) ( $user->display_name ?? '' ),
								'role'         => (string) get_user_meta( $user->ID, GroupAccount::USER_META_ROLE, true ),
								'status'       => (string) get_user_meta( $user->ID, GroupAccount::USER_META_STATUS, true ),
							);
						}
					}
					return self::summary( $found, count( $members ) + $hidden ) + array(
						'members'        => $members,
						'hidden_members' => $hidden,
					);
				},
				read_only: true,
				idempotent: true
			),
			new AbilityDefinition(
				name: 'create-group',
				label: __( 'Create group', 'paywallproject' ),
				description: __( 'Create a group account owned by an existing user, found by owner_id or owner_email. Members of the group share the owner\'s access. An owner who already has a group keeps it, and that group is returned with created false. Seats default to the level\'s group seats, or 5.', 'paywallproject' ),
				capability: Capabilities::MANAGE_CATALOG,
				input_schema: array(
					'type'                 => 'object',
					'properties'           => array(
						'owner_id'    => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'owner_email' => array(
							'type'   => 'string',
							'format' => 'email',
						),
						'name'        => array(
							'type'        => 'string',
							'description' => __( 'Defaults to the owner\'s display name.', 'paywallproject' ),
						),
						'level_id'    => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'seats'       => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
					),
					'additionalProperties' => false,
				),
				output_schema: self::write_output_schema( $group ),
				execute: static fn( array $input ): array|WP_Error => LevelAbilities::run(
					'create-group',
					static function ( ActorContext $actor ) use ( $container, $input ): array {
						$owner = SubscriberAbilities::find_user(
							array(
								'user_id' => $input['owner_id'] ?? 0,
								'email'   => sanitize_email( (string) ( $input['owner_email'] ?? '' ) ),
							)
						);
						if ( ! $owner instanceof WP_User ) {
							throw new OperationException( 'owner_not_found', __( 'No user matches the given owner_id or owner_email. Create the subscriber first.', 'paywallproject' ), 404 );
						}
						$level_id = (int) ( $input['level_id'] ?? 0 );
						$level    = $level_id ? $container->get( LevelRepository::class )->find( $level_id ) : null;
						if ( $level_id && ( ! $level || 'deleted' === $level->status ) ) {
							throw new OperationException( 'level_not_found', __( 'No level matches the given level_id.', 'paywallproject' ), 404 );
						}
						$seats = (int) ( $input['seats'] ?? 0 );
						if ( $seats < 1 ) {
							$seats = $level && $level->group_seats > 0 ? $level->group_seats : 5;
						}
						$name = sanitize_text_field( (string) ( $input['name'] ?? '' ) );
						if ( '' === $name ) {
							$name = $owner->display_name ? $owner->display_name : $owner->user_email;
						}
						$result = $container->get( GroupService::class )->create_group_as_staff( (int) $owner->ID, $name, $level_id, $seats, $actor );
						return array(
							'group'   => self::summary( $result['group'] ),
							'created' => $result['created'],
							'message' => $result['created'] ? __( 'The group is created. Add members with add-group-member.', 'paywallproject' ) : __( 'This owner already has a group, so nothing was created. It is returned as it is.', 'paywallproject' ),
						);
					}
				)
			),
			new AbilityDefinition(
				name: 'add-group-member',
				label: __( 'Add group member', 'paywallproject' ),
				description: __( 'Add a person to a group by email, creating a WordPress user when none exists. With send_invite (the default) they get an invitation email and stay pending until they accept; without it they are active at once. Refused when the group is full or the person already belongs to a group.', 'paywallproject' ),
				capability: Capabilities::MANAGE_CATALOG,
				input_schema: array(
					'type'                 => 'object',
					'properties'           => array(
						'group_id'    => self::group_id_schema(),
						'email'       => array(
							'type'   => 'string',
							'format' => 'email',
						),
						'first_name'  => array( 'type' => 'string' ),
						'last_name'   => array( 'type' => 'string' ),
						'send_invite' => array(
							'type'    => 'boolean',
							'default' => true,
						),
					),
					'required'             => array( 'group_id', 'email' ),
					'additionalProperties' => false,
				),
				output_schema: self::write_output_schema( $group ),
				execute: static fn( array $input ): array|WP_Error => LevelAbilities::run(
					'add-group-member',
					static function ( ActorContext $actor ) use ( $container, $input ): array {
						$group = self::published_group( (int) ( $input['group_id'] ?? 0 ) );
						$email = sanitize_email( (string) ( $input['email'] ?? '' ) );
						if ( ! is_email( $email ) ) {
							throw new OperationException( 'invalid_email', __( 'The email address is not valid.', 'paywallproject' ), 400 );
						}
						$invite  = ! array_key_exists( 'send_invite', $input ) || ! empty( $input['send_invite'] );
						$user_id = $container->get( GroupService::class )->add_member_as_staff(
							$group,
							$email,
							sanitize_text_field( (string) ( $input['first_name'] ?? '' ) ),
							sanitize_text_field( (string) ( $input['last_name'] ?? '' ) ),
							$invite,
							$actor
						);
						return array(
							'group'   => self::summary( GroupAccount::find( $group->id ) ?? $group ),
							'user_id' => $user_id,
							'message' => $invite ? __( 'Added as pending. The invitation email is sent; access starts when they accept.', 'paywallproject' ) : __( 'Added as an active member. No email was sent.', 'paywallproject' ),
						);
					}
				)
			),
			new AbilityDefinition(
				name: 'remove-group-member',
				label: __( 'Remove group member', 'paywallproject' ),
				description: __( 'Remove a member from a group. They lose the access the group gave them at once and get a removal email. The owner cannot be removed.', 'paywallproject' ),
				capability: Capabilities::MANAGE_CATALOG,
				input_schema: array(
					'type'                 => 'object',
					'properties'           => array(
						'group_id' => self::group_id_schema(),
						'user_id'  => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
					),
					'required'             => array( 'group_id', 'user_id' ),
					'additionalProperties' => false,
				),
				output_schema: self::write_output_schema( $group ),
				execute: static fn( array $input ): array|WP_Error => LevelAbilities::run(
					'remove-group-member',
					static function ( ActorContext $actor ) use ( $container, $input ): array {
						$group   = self::published_group( (int) ( $input['group_id'] ?? 0 ) );
						$user_id = (int) ( $input['user_id'] ?? 0 );
						$container->get( GroupService::class )->remove_member_as_staff( $group, $user_id, $actor );
						return array(
							'group'   => self::summary( $group ),
							'user_id' => $user_id,
							'message' => __( 'The member is removed and was sent the removal email.', 'paywallproject' ),
						);
					}
				),
				destructive: true
			),
			new AbilityDefinition(
				name: 'update-group-seats',
				label: __( 'Update group seats', 'paywallproject' ),
				description: __( 'Set how many seats a group has, the owner included. It is refused below the number of people already in the group. A level change can reset seats to the new level\'s group seats.', 'paywallproject' ),
				capability: Capabilities::MANAGE_CATALOG,
				input_schema: array(
					'type'                 => 'object',
					'properties'           => array(
						'group_id' => self::group_id_schema(),
						'seats'    => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
					),
					'required'             => array( 'group_id', 'seats' ),
					'additionalProperties' => false,
				),
				output_schema: self::write_output_schema( $group ),
				execute: static fn( array $input ): array|WP_Error => LevelAbilities::run(
					'update-group-seats',
					static function ( ActorContext $actor ) use ( $container, $input ): array {
						$group   = self::published_group( (int) ( $input['group_id'] ?? 0 ) );
						$updated = $container->get( GroupService::class )->update_seats( $group->id, (int) ( $input['seats'] ?? 0 ), $actor );
						return array(
							'group'   => self::summary( $updated ),
							'message' => $updated->seats === $group->seats ? __( 'The group already has this many seats. Nothing changed.', 'paywallproject' ) : __( 'The seat count is updated.', 'paywallproject' ),
						);
					}
				),
				idempotent: true
			),
		);
	}

	/**
	 * A group that the Group Accounts screen lists.
	 *
	 * @param int $group_id Group post ID.
	 * @return GroupAccount
	 * @throws OperationException When there is none.
	 */
	private static function published_group( int $group_id ): GroupAccount {
		$group = GroupAccount::find( $group_id );
		if ( ! $group || 'publish' !== get_post_status( $group->id ) ) {
			throw new OperationException( 'group_not_found', __( 'No group matches the given group_id.', 'paywallproject' ), 404 );
		}
		return $group;
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function group_id_schema(): array {
		return array(
			'type'        => 'integer',
			'minimum'     => 1,
			'description' => __( 'Group ID. Find it with list-groups.', 'paywallproject' ),
		);
	}

	/**
	 * @param array<string,mixed> $group Group summary schema.
	 * @return array<string,mixed>
	 */
	private static function write_output_schema( array $group ): array {
		return array(
			'type'       => 'object',
			'properties' => array(
				'group'   => $group,
				'created' => array( 'type' => 'boolean' ),
				'user_id' => array( 'type' => 'integer' ),
				'message' => array( 'type' => 'string' ),
			),
		);
	}

	/**
	 * The fields both group reads return.
	 *
	 * @param GroupAccount $group      The group.
	 * @param int|null     $used_seats Seats in use, when already counted.
	 * @return array{id:int,name:string,owner_id:int,level_id:int,seats:int,used_seats:int}
	 */
	public static function summary( GroupAccount $group, ?int $used_seats = null ): array {
		return array(
			'id'         => $group->id,
			'name'       => $group->name,
			'owner_id'   => $group->owner_id,
			'level_id'   => $group->level_id,
			'seats'      => $group->seats,
			'used_seats' => $used_seats ?? $group->used_seats(),
		);
	}

	/**
	 * Seats in use for each group, counted in one query, as GroupAccount::used_seats() counts them.
	 *
	 * @param int[] $group_ids Group IDs.
	 * @return array<int,int> Seats used, keyed by group ID.
	 */
	private static function used_seats( array $group_ids ): array {
		global $wpdb;
		if ( empty( $group_ids ) ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One indexed count for a page of groups.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT meta_value AS group_id, COUNT(*) AS used FROM %i WHERE meta_key = %s AND meta_value IN (' . implode( ',', array_fill( 0, count( $group_ids ), '%s' ) ) . ') GROUP BY meta_value',
				...array_merge( array( $wpdb->usermeta, GroupAccount::USER_META_GROUP_ID ), array_map( 'strval', $group_ids ) )
			),
			ARRAY_A
		);
		$used = array();
		foreach ( (array) $rows as $row ) {
			$used[ (int) $row['group_id'] ] = (int) $row['used'];
		}
		return $used;
	}
}
