<?php
/**
 * Content restriction abilities.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Abilities;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are escaped at REST/admin output boundaries.

use PaywallProjectAccess\Container;
use PaywallProjectAccess\Restrictions\AccessExplainer;
use PaywallProjectAccess\Restrictions\ContentAccessService;
use PaywallProjectAccess\Restrictions\IpBlocker;
use PaywallProjectAccess\Restrictions\IpExceptionRepository;
use PaywallProjectAccess\Restrictions\RestrictionEngine;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Support\Capabilities;
use PaywallProjectAccess\Support\OperationException;
use PaywallProjectAccess\Support\Settings;
use WP_Error;
use WP_Post;
use WP_User;

/**
 * Abilities about who can read what, and the settings that decide it.
 *
 * @package PaywallProjectAccess
 */
final class ContentAbilities {

	/**
	 * Definitions this class contributes.
	 *
	 * @param Container $container DI container, resolved lazily inside each callback.
	 * @return list<AbilityDefinition>
	 */
	public static function definitions( Container $container ): array {
		$level_list = array(
			'type'  => 'array',
			'items' => array( 'type' => 'object' ),
		);
		return array(
			new AbilityDefinition(
				name: 'get-post-access',
				label: __( 'Get post access', 'paywallproject' ),
				description: __( 'Explain whether a reader can read a post and why, using the same decision the paywall makes. Name the post by post_id, post_slug, or its url. Name the reader by user_id, email, or login, or name none for an anonymous visitor. Pass ip to check IP exceptions for that address. Returns the post’s own access setting, the levels that would grant access, the meter when the post is metered, and any members-only sections the reader can’t see. Staff accounts are refused.', 'paywallproject' ),
				capability: Capabilities::VIEW,
				input_schema: array(
					'type'                 => 'object',
					'properties'           => array(
						'post_id'   => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'post_slug' => array(
							'type'      => 'string',
							'minLength' => 1,
						),
						'url'       => array(
							'type'      => 'string',
							'minLength' => 1,
						),
						'user_id'   => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'email'     => array(
							'type'   => 'string',
							'format' => 'email',
						),
						'login'     => array(
							'type'      => 'string',
							'minLength' => 1,
						),
						'ip'        => array(
							'type'   => 'string',
							'format' => 'ip',
						),
					),
					'additionalProperties' => false,
				),
				output_schema: array(
					'type'       => 'object',
					'properties' => array(
						'post_id'         => array( 'type' => 'integer' ),
						'post_title'      => array( 'type' => 'string' ),
						'user_id'         => array( 'type' => 'integer' ),
						'post_setting'    => array( 'type' => 'object' ),
						'can_read'        => array(
							'type' => 'string',
							'enum' => array( 'yes', 'partial', 'metered', 'no' ),
						),
						'reason'          => array( 'type' => 'string' ),
						'explanation'     => array( 'type' => 'string' ),
						'granting_levels' => $level_list,
						'meter'           => array( 'type' => array( 'object', 'null' ) ),
						'shortcode_gates' => $level_list,
					),
				),
				execute: static function ( array $input ) use ( $container ): array|WP_Error {
					$post = self::find_post( $input );
					if ( ! $post instanceof WP_Post || ( ! is_post_publicly_viewable( $post ) && ! current_user_can( 'edit_post', $post->ID ) ) ) {
						return new WP_Error( 'post_not_found', __( 'No published post matches the given post_id, post_slug, or url.', 'paywallproject' ) );
					}
					$user_id = 0;
					if ( ! empty( $input['user_id'] ) || ! empty( $input['email'] ) || ! empty( $input['login'] ) ) {
						$user = SubscriberAbilities::find_user( $input );
						if ( ! $user instanceof WP_User || SubscriberAbilities::is_staff( $user ) || ( is_multisite() && ! is_user_member_of_blog( $user->ID ) ) ) {
							return new WP_Error( 'reader_not_found', __( 'No reader matches the given user_id, email, or login. Staff accounts are not explained.', 'paywallproject' ) );
						}
						$user_id = (int) $user->ID;
					}
					$explainer = new AccessExplainer( $container->get( RestrictionEngine::class ), $container->get( LevelRepository::class ), $container->get( Settings::class ), $container->get( IpBlocker::class ) );
					return array(
						'post_id'      => (int) $post->ID,
						'post_title'   => (string) $post->post_title,
						'user_id'      => $user_id,
						'post_setting' => self::post_setting( (int) $post->ID ),
					) + $explainer->explain( $post, $user_id, (string) ( $input['ip'] ?? '' ) );
				},
				read_only: true,
				idempotent: true
			),
			new AbilityDefinition(
				name: 'list-ip-exceptions',
				label: __( 'List IP exceptions', 'paywallproject' ),
				description: __( 'List the IP exception ranges on the IP Protection screen. A reader whose IP falls in an active range reads restricted posts for free.', 'paywallproject' ),
				capability: Capabilities::VIEW,
				input_schema: array(
					'type'                 => 'object',
					'properties'           => InsightAbilities::paging_schema(),
					'additionalProperties' => false,
				),
				output_schema: InsightAbilities::page_schema(),
				execute: static fn( array $input ): array => InsightAbilities::page_of(
					array_map(
						static fn( array $row ): array => array(
							'id'         => (int) $row['id'],
							'group_name' => (string) $row['group_name'],
							'cidr'       => (string) $row['cidr'],
							'level_id'   => null === $row['level_id'] ? null : (int) $row['level_id'],
							'notes'      => (string) $row['notes'],
							'status'     => (string) $row['status'],
							'created_at' => (string) $row['created_at'],
						),
						$container->get( IpExceptionRepository::class )->all()
					),
					$input
				),
				read_only: true,
				idempotent: true
			),
			new AbilityDefinition(
				name: 'set-post-access',
				label: __( 'Set post access', 'paywallproject' ),
				description: __( 'Set who can read one post or page, as the Paywall visibility box in the post editor does. Name the post by post_id, post_slug, or its url. visibility "default" uses the site rules, "always_free" lets everyone read it, "always_require" needs any paid subscription, and "require_specific_levels" needs one of allowed_levels (level IDs from list-levels); with no allowed_levels it stores what ticking no level in the editor stores. Members-only shortcode sections inside the post keep their own rule. You need to be able to edit the post, or to manage content.', 'paywallproject' ),
				capability: Capabilities::MANAGE_CONTENT,
				input_schema: array(
					'type'                 => 'object',
					'properties'           => array(
						'post_id'        => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'post_slug'      => array(
							'type'      => 'string',
							'minLength' => 1,
						),
						'url'            => array(
							'type'      => 'string',
							'minLength' => 1,
						),
						'visibility'     => array(
							'type' => 'string',
							'enum' => array_merge( array( 'default' ), ContentAccessService::VISIBILITIES ),
						),
						'allowed_levels' => array(
							'type'  => 'array',
							'items' => array(
								'type'    => 'integer',
								'minimum' => 1,
							),
						),
					),
					'required'             => array( 'visibility' ),
					'additionalProperties' => false,
				),
				output_schema: array(
					'type'       => 'object',
					'properties' => array(
						'post_id'      => array( 'type' => 'integer' ),
						'post_title'   => array( 'type' => 'string' ),
						'post_setting' => array( 'type' => 'object' ),
					),
				),
				execute: static function ( array $input ) use ( $container ): array|WP_Error {
					$post = self::find_post( $input );
					if ( ! $post instanceof WP_Post ) {
						return new WP_Error( 'post_not_found', __( 'No post matches the given post_id, post_slug, or url.', 'paywallproject' ), array( 'status' => 404 ) );
					}
					$visibility = (string) ( $input['visibility'] ?? '' );
					$level_ids  = array_map( 'intval', (array) ( $input['allowed_levels'] ?? array() ) );
					return AbilityDefinition::audited(
						$container,
						'set-post-access',
						'post',
						(string) $post->ID,
						array(
							'post_id'        => (int) $post->ID,
							'visibility'     => $visibility,
							'allowed_levels' => $level_ids,
						),
						static function () use ( $container, $post, $visibility, $level_ids ): array {
							$container->get( ContentAccessService::class )->apply( $post, 'default' === $visibility ? '' : $visibility, $level_ids );
							return array(
								'post_id'      => (int) $post->ID,
								'post_title'   => (string) $post->post_title,
								'post_setting' => self::post_setting( (int) $post->ID ),
							);
						}
					);
				},
				idempotent: true,
				permission: static function ( array $input ): bool {
					if ( current_user_can( Capabilities::MANAGE_CONTENT ) ) {
						return true;
					}
					$post = self::find_post( $input );
					return $post instanceof WP_Post && current_user_can( 'edit_post', $post->ID );
				}
			),
			new AbilityDefinition(
				name: 'save-ip-exception',
				label: __( 'Save IP exception', 'paywallproject' ),
				description: __( 'Add an IP exception, as the IP Protection screen does. A reader whose IP address falls in the range reads restricted posts for free. cidr is one IPv4 address, such as 203.0.113.7, or an IPv4 CIDR range, such as 203.0.113.0/24.', 'paywallproject' ),
				capability: Capabilities::MANAGE_CONTENT,
				input_schema: array(
					'type'                 => 'object',
					'properties'           => array(
						'group_name' => array(
							'type'        => 'string',
							'minLength'   => 1,
							'maxLength'   => 190,
							'description' => __( 'Who the range belongs to, such as a library or school.', 'paywallproject' ),
						),
						'cidr'       => array(
							'type'      => 'string',
							'minLength' => 1,
							'maxLength' => 64,
						),
						'notes'      => array( 'type' => 'string' ),
					),
					'required'             => array( 'group_name', 'cidr' ),
					'additionalProperties' => false,
				),
				output_schema: array(
					'type'       => 'object',
					'properties' => array(
						'id'         => array( 'type' => 'integer' ),
						'group_name' => array( 'type' => 'string' ),
						'cidr'       => array( 'type' => 'string' ),
						'notes'      => array( 'type' => 'string' ),
						'status'     => array( 'type' => 'string' ),
					),
				),
				execute: static function ( array $input ) use ( $container ): array|WP_Error {
					$group = sanitize_text_field( (string) ( $input['group_name'] ?? '' ) );
					$cidr  = sanitize_text_field( (string) ( $input['cidr'] ?? '' ) );
					$notes = sanitize_text_field( (string) ( $input['notes'] ?? '' ) );
					return AbilityDefinition::audited(
						$container,
						'save-ip-exception',
						'ip_exception',
						$cidr,
						$input,
						static function () use ( $container, $group, $cidr, $notes ): array {
							if ( '' === $group || '' === $cidr ) {
								throw new OperationException( 'ppaccess_ip_exception_incomplete', __( 'Group and CIDR are required.', 'paywallproject' ), 400 );
							}
							if ( ! IpBlocker::is_supported_exception( $cidr ) ) {
								throw new OperationException( 'ppaccess_invalid_cidr', __( 'Enter an exact IPv4 address or IPv4 CIDR range.', 'paywallproject' ), 400 );
							}
							$repository = $container->get( IpExceptionRepository::class );
							$id         = $repository->save(
								array(
									'group_name' => $group,
									'cidr'       => $cidr,
									'notes'      => $notes,
									'status'     => 'active',
								)
							);
							$row        = $id > 0 ? $repository->find( $id ) : null;
							if ( null === $row || (string) $row['cidr'] !== $cidr || 'active' !== (string) $row['status'] ) {
								throw new OperationException( 'ppaccess_ip_exception_not_saved', __( 'The IP exception could not be saved.', 'paywallproject' ), 500 );
							}
							return array(
								'id'         => $id,
								'group_name' => $group,
								'cidr'       => $cidr,
								'notes'      => $notes,
								'status'     => 'active',
							);
						}
					);
				}
			),
			new AbilityDefinition(
				name: 'delete-ip-exception',
				label: __( 'Delete IP exception', 'paywallproject' ),
				description: __( 'Delete an IP exception, as the IP Protection screen does. Readers in its range meet the paywall again. Find the id with list-ip-exceptions. A repeat call changes nothing.', 'paywallproject' ),
				capability: Capabilities::MANAGE_CONTENT,
				input_schema: array(
					'type'                 => 'object',
					'properties'           => array(
						'id' => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
					),
					'required'             => array( 'id' ),
					'additionalProperties' => false,
				),
				output_schema: array(
					'type'       => 'object',
					'properties' => array(
						'id'      => array( 'type' => 'integer' ),
						'cidr'    => array( 'type' => 'string' ),
						'deleted' => array( 'type' => 'boolean' ),
					),
				),
				execute: static function ( array $input ) use ( $container ): array|WP_Error {
					$id         = (int) ( $input['id'] ?? 0 );
					$repository = $container->get( IpExceptionRepository::class );
					$row        = $repository->find( $id );
					if ( null === $row ) {
						return new WP_Error( 'ip_exception_not_found', __( 'No IP exception has this id.', 'paywallproject' ), array( 'status' => 404 ) );
					}
					return AbilityDefinition::audited(
						$container,
						'delete-ip-exception',
						'ip_exception',
						(string) $id,
						$input,
						static function () use ( $repository, $id, $row ): array {
							$repository->delete( $id );
							return array(
								'id'      => $id,
								'cidr'    => (string) $row['cidr'],
								'deleted' => true,
							);
						}
					);
				},
				destructive: true,
				idempotent: true
			),
		);
	}

	/**
	 * A post's own access setting.
	 *
	 * @param int $post_id Post ID.
	 * @return array{visibility:string,allowed_levels:list<int>}
	 */
	private static function post_setting( int $post_id ): array {
		$visibility = (string) get_post_meta( $post_id, '_ppaccess_visibility', true );
		return array(
			'visibility'     => '' === $visibility ? 'default' : $visibility,
			'allowed_levels' => 'require_specific_levels' === $visibility ? array_values( array_map( 'intval', (array) get_post_meta( $post_id, '_ppaccess_allowed_levels', true ) ) ) : array(),
		);
	}

	/**
	 * The post named by `post_id`, `url`, or `post_slug`, in that order. A slug
	 * matches a post of any public type.
	 *
	 * @param array<string,mixed> $input Ability input.
	 */
	private static function find_post( array $input ): ?WP_Post {
		if ( ! empty( $input['post_id'] ) ) {
			$post = get_post( (int) $input['post_id'] );
		} elseif ( ! empty( $input['url'] ) ) {
			$post = get_post( url_to_postid( (string) $input['url'] ) );
		} elseif ( ! empty( $input['post_slug'] ) ) {
			$post = get_page_by_path( trim( (string) $input['post_slug'], '/' ), OBJECT, array_values( get_post_types( array( 'public' => true ) ) ) );
		} else {
			$post = null;
		}
		return $post instanceof WP_Post ? $post : null;
	}
}
