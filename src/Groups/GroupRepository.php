<?php
/**
 * Group account repository.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Groups;

use PaywallProjectAccess\Domain\GroupAccount;

/**
 * Handles persistence for group accounts.
 *
 * @package PaywallProjectAccess
 */
final class GroupRepository {

	/**
	 * Register the group post type.
	 *
	 * @return void
	 */
	public function register_post_type(): void {
		register_post_type(
			GroupAccount::POST_TYPE,
			array(
				'labels'             => array(
					'name'               => __( 'Group Accounts', 'paywallproject' ),
					'singular_name'      => __( 'Group Account', 'paywallproject' ),
					'all_items'          => __( 'All Group Accounts', 'paywallproject' ),
					'add_new_item'       => __( 'Add New Group Account', 'paywallproject' ),
					'not_found'          => __( 'No group accounts found.', 'paywallproject' ),
					'not_found_in_trash' => __( 'No group accounts found in trash.', 'paywallproject' ),
				),
				'public'             => false,
				'publicly_queryable' => false,
				'show_ui'            => false,
				'show_in_menu'       => false,
				'supports'           => array( 'title' ),
				'has_archive'        => false,
				'hierarchical'       => false,
			)
		);
	}

	/**
	 * Create a new group post and return its ID.
	 *
	 * @param string $name     Group name.
	 * @param int    $owner_id Owner user ID.
	 * @param int    $level_id Subscription level ID.
	 * @param int    $seats    Number of seats.
	 * @return int Post ID.
	 */
	public function create( string $name, int $owner_id, int $level_id, int $seats ): int {
		$post_id = wp_insert_post(
			array(
				'post_type'   => GroupAccount::POST_TYPE,
				'post_title'  => $name,
				'post_status' => 'publish',
				'meta_input'  => array(
					GroupAccount::META_OWNER_ID     => $owner_id,
					GroupAccount::META_LEVEL_ID     => $level_id,
					GroupAccount::META_SEATS        => $seats,
					GroupAccount::META_DATE_CREATED => time(),
				),
			),
			true
		);

		return is_wp_error( $post_id ) ? 0 : $post_id;
	}

	/**
	 * Update the seat count for a group.
	 *
	 * @param int $group_id Post ID.
	 * @param int $seats    New seat count.
	 * @return void
	 */
	public function update_seats( int $group_id, int $seats ): void {
		update_post_meta( $group_id, GroupAccount::META_SEATS, $seats );
	}

	public function delete( int $group_id ): void {
		wp_delete_post( $group_id, true );
	}

	/**
	 * Update the group name.
	 *
	 * @param int    $group_id Post ID.
	 * @param string $name     New name.
	 * @return void
	 */
	public function update_name( int $group_id, string $name ): void {
		wp_update_post(
			array(
				'ID'         => $group_id,
				'post_title' => $name,
			)
		);
	}

	/**
	 * Return all group accounts as GroupAccount objects.
	 *
	 * @return GroupAccount[]
	 */
	public function all(): array {
		$posts = get_posts(
			array(
				'post_type'      => GroupAccount::POST_TYPE,
				'posts_per_page' => -1,
				'post_status'    => 'publish',
			)
		);

		$groups = array();
		foreach ( $posts as $post ) {
			$g = GroupAccount::find( $post->ID );
			if ( $g ) {
				$groups[] = $g;
			}
		}
		return $groups;
	}
}
