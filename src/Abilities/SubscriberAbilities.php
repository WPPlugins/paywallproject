<?php
/**
 * Subscriber abilities.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Abilities;

use Closure;
use PaywallProjectAccess\Container;
use PaywallProjectAccess\Admin\Queries\SubscriberQuery;
use PaywallProjectAccess\Insights\ReadingHistoryRepository;
use PaywallProjectAccess\Gateways\Stripe\SubscriptionPeriod;
use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Gateways\Stripe\StripeGateway;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Subscriptions\SubscriberAdminService;
use PaywallProjectAccess\Subscriptions\SubscriptionActionResult;
use PaywallProjectAccess\Support\ActorContext;
use PaywallProjectAccess\Support\Capabilities;
use PaywallProjectAccess\Support\OperationException;
use Throwable;
use WP_Error;
use WP_User;

/**
 * @package PaywallProjectAccess
 */
final class SubscriberAbilities {

	/**
	 * Definitions this class contributes.
	 *
	 * @param Container $container DI container, resolved lazily inside each callback.
	 * @return list<AbilityDefinition>
	 */
	public static function definitions( Container $container ): array {
		return array(
			new AbilityDefinition(
				name: 'get-subscriber',
				label: __( 'Get subscriber', 'paywallproject' ),
				description: __( 'Look up one subscriber by user ID, email, or login and return their level, status, expiry, payment gateway, and Stripe IDs.', 'paywallproject' ),
				capability: Capabilities::VIEW,
				input_schema: array(
					'type'                 => 'object',
					'properties'           => array(
						'user_id' => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'description' => __( 'WordPress user ID.', 'paywallproject' ),
						),
						'email'   => array(
							'type'        => 'string',
							'format'      => 'email',
							'description' => __( 'Account email address.', 'paywallproject' ),
						),
						'login'   => array(
							'type'        => 'string',
							'minLength'   => 1,
							'description' => __( 'WordPress login name.', 'paywallproject' ),
						),
					),
					'additionalProperties' => false,
				),
				output_schema: array(
					'type'       => 'object',
					'properties' => array(
						'user_id'                => array( 'type' => 'integer' ),
						'login'                  => array( 'type' => 'string' ),
						'email'                  => array( 'type' => 'string' ),
						'display_name'           => array( 'type' => 'string' ),
						'status'                 => array( 'type' => 'string' ),
						'is_active'              => array( 'type' => 'boolean' ),
						'level_id'               => array( 'type' => 'integer' ),
						'level_name'             => array( 'type' => array( 'string', 'null' ) ),
						'level_slug'             => array( 'type' => array( 'string', 'null' ) ),
						'expires_at'             => array( 'type' => array( 'string', 'null' ) ),
						'payment_gateway'        => array( 'type' => 'string' ),
						'stripe_customer_id'     => array( 'type' => 'string' ),
						'stripe_subscription_id' => array( 'type' => 'string' ),
						'stripe_mode'            => array( 'type' => 'string' ),
					),
				),
				execute: static function ( array $input ) use ( $container ): array|WP_Error {
					$user = self::find_user( $input );
					if ( ! $user instanceof WP_User || ! self::is_subscriber( $user ) ) {
						return new WP_Error( 'subscriber_not_found', __( 'No subscriber matches the given user_id, email, or login.', 'paywallproject' ) );
					}
					$subscriber = new Subscriber( $user );
					$level      = $subscriber->level_id() > 0 ? $container->get( LevelRepository::class )->find( $subscriber->level_id() ) : null;
					$expires    = $subscriber->expires_at();
					return array(
						'user_id'                => $subscriber->id(),
						'login'                  => (string) $user->user_login,
						'email'                  => (string) $user->user_email,
						'display_name'           => (string) ( $user->display_name ?? '' ),
						'status'                 => $subscriber->status(),
						'is_active'              => $subscriber->is_active(),
						'level_id'               => $subscriber->level_id(),
						'level_name'             => $level ? $level->name : null,
						'level_slug'             => $level ? $level->slug : null,
						'expires_at'             => $expires > 0 ? gmdate( 'c', $expires ) : null,
						'payment_gateway'        => $subscriber->gateway(),
						'stripe_customer_id'     => $subscriber->customer_id(),
						'stripe_subscription_id' => $subscriber->subscription_id(),
						'stripe_mode'            => $container->get( StripeGateway::class )->mode(),
					);
				},
				read_only: true,
				idempotent: true
			),
			...self::read_definitions( $container ),
			...self::write_definitions( $container ),
		);
	}

	/**
	 * Paginated subscriber reads.
	 *
	 * @param Container $container Services.
	 * @return list<AbilityDefinition>
	 */
	private static function read_definitions( Container $container ): array {
		$integer = array(
			'type'    => 'integer',
			'minimum' => 1,
		);
		$user    = array( 'user_id' => $integer );
		$page    = array(
			'page'     => $integer,
			'per_page' => $integer + array( 'maximum' => 100 ),
		);
		return array(
			new AbilityDefinition(
				name: 'find-subscribers',
				label: __( 'Find subscribers', 'paywallproject' ),
				description: __( 'Find subscribers using the Subscribers screen filters. Level accepts a level slug. Staff accounts are excluded.', 'paywallproject' ),
				capability: Capabilities::VIEW,
				input_schema: array(
					'type'                 => 'object',
					'properties'           => $page + array(
						'search' => array( 'type' => 'string' ),
						'status' => array( 'type' => 'string' ),
						'level'  => array( 'type' => 'string' ),
					),
					'additionalProperties' => false,
				),
				output_schema: array(
					'type'       => 'object',
					'properties' => array(
						'items'    => array(
							'type'  => 'array',
							'items' => array( 'type' => 'object' ),
						),
						'total'    => array( 'type' => 'integer' ),
						'page'     => $integer,
						'per_page' => $integer,
					),
				),
				execute: static function ( array $input ) use ( $container ): array {
					$filters = $input;
					$filters['subscribers_only'] = true;
					if ( ! empty( $input['level'] ) ) {
						$level = $container->get( LevelRepository::class )->find_by_slug( $input['level'] );
						if ( ! $level ) {
							return array(
								'items'    => array(),
								'total'    => 0,
								'page'     => max( 1, (int) ( $input['page'] ?? 1 ) ),
								'per_page' => min( 100, max( 1, (int) ( $input['per_page'] ?? 25 ) ) ),
							);
						}
						$filters['level_ids'] = array( $level->id );
					}
					$result = ( new SubscriberQuery() )->query( $filters );
					$items = array();
					foreach ( $result['items'] as $user ) {
						if ( self::is_subscriber( $user ) ) {
							$subscriber = new Subscriber( $user );
							$items[] = array(
								'user_id'      => $subscriber->id(),
								'login'        => (string) $user->user_login,
								'email'        => (string) $user->user_email,
								'display_name' => (string) $user->display_name,
								'status'       => $subscriber->status(),
								'level_id'     => $subscriber->level_id(),
							);
						}
					}
					return array(
						'items'    => $items,
						'total'    => $result['total'],
						'page'     => max( 1, (int) ( $input['page'] ?? 1 ) ),
						'per_page' => min( 100, max( 1, (int) ( $input['per_page'] ?? 25 ) ) ),
					);
				},
				read_only: true,
				idempotent: true
			),
			new AbilityDefinition(
				name: 'get-subscriber-stripe-state',
				label: __( 'Get subscriber Stripe state', 'paywallproject' ),
				description: __( 'Compare a subscriber’s local expiry with their live Stripe billing period. Does not change local or Stripe state.', 'paywallproject' ),
				capability: Capabilities::VIEW,
				input_schema: array(
					'type'                 => 'object',
					'properties'           => $user,
					'required'             => array( 'user_id' ),
					'additionalProperties' => false,
				),
				output_schema: array(
					'type'       => 'object',
					'properties' => array(
						'user_id'                 => $integer,
						'stripe_mode'             => array( 'type' => 'string' ),
						'has_stripe_subscription' => array( 'type' => 'boolean' ),
						'local_expires_at'        => array( 'type' => 'integer' ),
						'stripe_period_end'       => array( 'type' => array( 'integer', 'null' ) ),
						'expiry_mismatch'         => array( 'type' => 'boolean' ),
						'stripe_status'           => array( 'type' => array( 'string', 'null' ) ),
						'cancel_at_period_end'    => array( 'type' => 'boolean' ),
					),
				),
				execute: static function ( array $input ) use ( $container ): array|WP_Error {
					$user = get_user_by( 'id', (int) ( $input['user_id'] ?? 0 ) );
					if ( ! $user || ! self::is_subscriber( $user ) ) {
						return new WP_Error( 'subscriber_not_found', __( 'No subscriber matches the given user ID.', 'paywallproject' ) );
					}
					$subscriber = new Subscriber( $user );
					$gateway = $container->get( StripeGateway::class );
					$state = array(
						'user_id'                 => $subscriber->id(),
						'stripe_mode'             => $gateway->mode(),
						'has_stripe_subscription' => '' !== $subscriber->subscription_id(),
						'local_expires_at'        => $subscriber->expires_at(),
						'stripe_period_end'       => null,
						'expiry_mismatch'         => false,
						'stripe_status'           => null,
						'cancel_at_period_end'    => false,
					);
					if ( ! $state['has_stripe_subscription'] ) {
						return $state;
					}
					$stripe = $gateway->retrieve_subscription( $subscriber->subscription_id() );
					if ( empty( $stripe ) || isset( $stripe['error'] ) ) {
						return new WP_Error( 'stripe_read_failed', __( 'Could not read the Stripe subscription. Check the Stripe connection and subscription ID.', 'paywallproject' ) );
					}
					$state['stripe_period_end'] = SubscriptionPeriod::end( $stripe );
					$state['expiry_mismatch'] = $state['local_expires_at'] !== $state['stripe_period_end'];
					$state['stripe_status'] = (string) ( $stripe['status'] ?? '' );
					$state['cancel_at_period_end'] = (bool) ( $stripe['cancel_at_period_end'] ?? false );
					return $state;
				},
				read_only: true,
				idempotent: true
			),
			new AbilityDefinition(
				name: 'get-reading-history',
				label: __( 'Get reading history', 'paywallproject' ),
				description: __( 'Read a subscriber’s recorded article views, oldest first, in pages of at most 100. Recording must have been enabled when they read.', 'paywallproject' ),
				capability: Capabilities::VIEW,
				input_schema: array(
					'type'                 => 'object',
					'properties'           => $user + $page,
					'required'             => array( 'user_id' ),
					'additionalProperties' => false,
				),
				output_schema: array(
					'type'       => 'object',
					'properties' => array(
						'user_id'  => $integer,
						'items'    => array(
							'type'  => 'array',
							'items' => array(
								'type'       => 'object',
								'properties' => array(
									'post_id'   => $integer,
									'viewed_at' => array( 'type' => 'string' ),
									'view_date' => array( 'type' => 'string' ),
								),
							),
						),
						'page'     => $integer,
						'per_page' => $integer,
					),
				),
				execute: static function ( array $input ) use ( $container ): array|WP_Error {
					$user = get_user_by( 'id', (int) ( $input['user_id'] ?? 0 ) );
					if ( ! $user || ! self::is_subscriber( $user ) ) {
						return new WP_Error( 'subscriber_not_found', __( 'No subscriber matches the given user ID.', 'paywallproject' ) );
					}
					$page = max( 1, (int) ( $input['page'] ?? 1 ) );
					$per_page = min( 100, max( 1, (int) ( $input['per_page'] ?? 25 ) ) );
					$rows = $container->get( ReadingHistoryRepository::class )->page_for_user( (int) $user->ID, $per_page, ( $page - 1 ) * $per_page );
					$items = array_map(
						static fn( array $row ): array => array(
							'post_id'   => (int) $row['post_id'],
							'viewed_at' => (string) $row['viewed_at'],
							'view_date' => (string) $row['view_date'],
						),
						$rows
					);
					return array(
						'user_id'  => (int) $user->ID,
						'items'    => $items,
						'page'     => $page,
						'per_page' => $per_page,
					);
				},
				read_only: true,
				idempotent: true
			),
		);
	}

	/**
	 * @param Container $container Services.
	 * @return list<AbilityDefinition>
	 */
	private static function write_definitions( Container $container ): array {
		$user_id = array(
			'type'        => 'integer',
			'minimum'     => 1,
			'description' => __( 'WordPress user ID of the subscriber. Find it with get-subscriber.', 'paywallproject' ),
		);
		$string  = array( 'type' => 'string' );
		$lines   = array(
			'line1'       => $string,
			'line2'       => $string,
			'city'        => $string,
			'state'       => $string,
			'postal_code' => $string,
			'country'     => $string + array( 'description' => __( 'Two-letter country code, such as US.', 'paywallproject' ) ),
		);
		$result  = array(
			'type'       => 'object',
			'properties' => array(
				'user_id' => array( 'type' => 'integer' ),
				'status'  => $string,
				'outcome' => array(
					'type' => 'string',
					'enum' => array( SubscriptionActionResult::CHANGED, SubscriptionActionResult::UNCHANGED, SubscriptionActionResult::LOCAL_ONLY ),
				),
				'message' => $string,
			),
		);
		$actor   = static fn( string $name ): ActorContext => ActorContext::mcp( get_current_user_id(), AbilityDefinition::PREFIX . $name );

		return array(
			new AbilityDefinition(
				name: 'create-subscriber',
				label: __( 'Create subscriber', 'paywallproject' ),
				description: __( 'Add a subscriber by hand, such as a complimentary or manually billed account. Nothing is created or charged in Stripe. If the email belongs to an account with no subscription, the subscription is added to that account. An email a subscriber already has is refused. No welcome email is sent unless send_welcome_email is true. When it is false, only this create skips the site’s welcome email; a later activation, such as a paid checkout, still sends it.', 'paywallproject' ),
				capability: Capabilities::MANAGE_BILLING,
				input_schema: array(
					'type'                 => 'object',
					'properties'           => array(
						'email'              => $string + array( 'format' => 'email' ),
						'level'              => $string + array( 'description' => __( 'Level slug, as get-subscriber reports it.', 'paywallproject' ) ),
						'first_name'         => $string,
						'last_name'          => $string,
						'status'             => array(
							'type'    => 'string',
							'enum'    => array( Subscriber::STATUS_ACTIVE, Subscriber::STATUS_PENDING, Subscriber::STATUS_TRIALING, Subscriber::STATUS_CANCELED, Subscriber::STATUS_EXPIRED ),
							'default' => Subscriber::STATUS_ACTIVE,
						),
						'expires'            => $string + array(
							'pattern'     => '^\d{4}-\d{2}-\d{2}$',
							'description' => __( 'Last day of access, YYYY-MM-DD. Leave it out for no end date.', 'paywallproject' ),
						),
						'payment_method'     => array(
							'type'    => 'string',
							'enum'    => array( 'manual', 'free', 'stripe' ),
							'default' => 'manual',
						),
						'send_welcome_email' => array(
							'type'        => 'boolean',
							'default'     => false,
							'description' => __( 'Email a new account a link to set its password, and send the site\'s welcome email. Ask the person before you set it.', 'paywallproject' ),
						),
					),
					'required'             => array( 'email', 'level' ),
					'additionalProperties' => false,
				),
				output_schema: array(
					'type'       => 'object',
					'properties' => array(
						'user_id'  => array( 'type' => 'integer' ),
						'attached' => array( 'type' => 'boolean' ),
						'status'   => $string,
						'message'  => $string,
					),
				),
				execute: static fn( array $input ): array|WP_Error => self::create( $container, $input ),
			),
			new AbilityDefinition(
				name: 'update-subscriber-profile',
				label: __( 'Update subscriber profile', 'paywallproject' ),
				description: __( 'Change a subscriber\'s name, email, phone, shipping address, or billing address. Send only the fields to change. A changed name, email, or shipping address goes to the Stripe customer first; if Stripe refuses, nothing is saved. A repeat call changes nothing. Status, level, and expiry have their own tools.', 'paywallproject' ),
				capability: Capabilities::EDIT_SUBSCRIBERS,
				input_schema: array(
					'type'                 => 'object',
					'properties'           => array(
						'user_id'          => $user_id,
						'first_name'       => $string,
						'last_name'        => $string,
						'email'            => $string + array( 'format' => 'email' ),
						'phone'            => $string + array( 'description' => __( 'An empty string removes the phone number.', 'paywallproject' ) ),
						'shipping_address' => array(
							'type'                 => 'object',
							'description'          => __( 'The whole shipping address. Lines you leave out are cleared. An address with every line empty is ignored, so this tool cannot remove one.', 'paywallproject' ),
							'properties'           => array( 'name' => $string ) + $lines,
							'additionalProperties' => false,
						),
						'billing_address'  => array(
							'type'                 => 'object',
							'description'          => __( 'The whole billing address, kept on this site only. Lines you leave out are cleared. An address with every line empty is ignored.', 'paywallproject' ),
							'properties'           => $lines,
							'additionalProperties' => false,
						),
					),
					'required'             => array( 'user_id' ),
					'additionalProperties' => false,
				),
				output_schema: $result,
				execute: static function ( array $input ) use ( $container, $actor ): array|WP_Error {
					$changes = array_map( 'sanitize_text_field', array_intersect_key( $input, array_flip( array( 'first_name', 'last_name', 'phone' ) ) ) );
					if ( isset( $input['email'] ) ) {
						$changes['email'] = self::email_input( $input['email'] );
						if ( is_wp_error( $changes['email'] ) ) {
							return $changes['email'];
						}
					}
					$addresses = array(
						'shipping' => 'shipping_address',
						'billing'  => 'billing_address',
					);
					foreach ( $addresses as $field => $key ) {
						if ( isset( $input[ $key ] ) ) {
							$changes[ $field ] = array_map( static fn( mixed $line ): string => sanitize_text_field( (string) $line ), (array) $input[ $key ] );
						}
					}
					return self::write(
						$container,
						(int) ( $input['user_id'] ?? 0 ),
						static fn( SubscriberAdminService $service, int $id ) => $service->update_profile( $id, $changes, $actor( 'update-subscriber-profile' ) )
					);
				},
				idempotent: true
			),
			new AbilityDefinition(
				name: 'preview-subscriber-expiry',
				label: __( 'Preview subscriber expiry', 'paywallproject' ),
				description: __( 'Show what a new expiry date changes here and in Stripe, and return a quote_id for set-subscriber-expiry. A future date on an active Stripe subscription moves its next billing date, with no charge now. Changes nothing. The quote lasts 10 minutes.', 'paywallproject' ),
				capability: Capabilities::MANAGE_BILLING,
				input_schema: array(
					'type'                 => 'object',
					'properties'           => array(
						'user_id' => $user_id,
						'expires' => $string + array(
							'pattern'     => '^(\d{4}-\d{2}-\d{2})?$',
							'description' => __( 'Last day of access, YYYY-MM-DD. An empty string means the subscriber never expires.', 'paywallproject' ),
						),
					),
					'required'             => array( 'user_id', 'expires' ),
					'additionalProperties' => false,
				),
				output_schema: array(
					'type'       => 'object',
					'properties' => array(
						'quote_id'               => $string,
						'user_id'                => array( 'type' => 'integer' ),
						'expires_at'             => array(
							'type'        => 'integer',
							'description' => __( 'New expiry as a Unix time, 0 for never.', 'paywallproject' ),
						),
						'current_expires_at'     => array( 'type' => 'integer' ),
						'updates_stripe'         => array( 'type' => 'boolean' ),
						'stripe_subscription_id' => $string,
						'stripe_mode'            => $string,
						'message'                => $string,
					),
				),
				execute: static fn( array $input ): array|WP_Error => self::write(
					$container,
					(int) ( $input['user_id'] ?? 0 ),
					static fn( SubscriberAdminService $service, int $id ) => $service->preview_expiry( $id, (string) ( $input['expires'] ?? '' ), $actor( 'set-subscriber-expiry' ) )
				),
				read_only: true
			),
			new AbilityDefinition(
				name: 'set-subscriber-expiry',
				label: __( 'Set subscriber expiry', 'paywallproject' ),
				description: __( 'Apply a quote from preview-subscriber-expiry: the Stripe billing date first, then the expiry here. If Stripe refuses, nothing is saved. Show the preview to the person before you call this. Each quote works once.', 'paywallproject' ),
				capability: Capabilities::MANAGE_BILLING,
				input_schema: array(
					'type'                 => 'object',
					'properties'           => array(
						'user_id'  => $user_id,
						'quote_id' => $string,
					),
					'required'             => array( 'user_id', 'quote_id' ),
					'additionalProperties' => false,
				),
				output_schema: $result,
				execute: static fn( array $input ): array|WP_Error => self::write(
					$container,
					(int) ( $input['user_id'] ?? 0 ),
					static fn( SubscriberAdminService $service, int $id ) => $service->set_expiry( $id, (string) ( $input['quote_id'] ?? '' ), $actor( 'set-subscriber-expiry' ) )
				)
			),
			new AbilityDefinition(
				name: 'relink-stripe-ids',
				label: __( 'Relink Stripe IDs', 'paywallproject' ),
				description: __( 'Point a subscriber at a different Stripe customer or subscription, to repair bad state. Changes the IDs on this site only; nothing changes in Stripe. A new ID must exist in Stripe. An empty string unlinks. Later billing actions use the new IDs, so confirm them with the person first.', 'paywallproject' ),
				capability: Capabilities::MANAGE_SETTINGS,
				input_schema: array(
					'type'                 => 'object',
					'properties'           => array(
						'user_id'                => $user_id,
						'stripe_customer_id'     => $string + array( 'description' => __( 'cus_ ID, or an empty string to unlink.', 'paywallproject' ) ),
						'stripe_subscription_id' => $string + array( 'description' => __( 'sub_ ID, or an empty string to unlink.', 'paywallproject' ) ),
					),
					'required'             => array( 'user_id' ),
					'additionalProperties' => false,
				),
				output_schema: $result,
				execute: static fn( array $input ): array|WP_Error => self::write(
					$container,
					(int) ( $input['user_id'] ?? 0 ),
					static fn( SubscriberAdminService $service, int $id ) => $service->relink_stripe_ids(
						$id,
						isset( $input['stripe_customer_id'] ) ? (string) $input['stripe_customer_id'] : null,
						isset( $input['stripe_subscription_id'] ) ? (string) $input['stripe_subscription_id'] : null,
						$actor( 'relink-stripe-ids' )
					)
				),
				destructive: true,
				idempotent: true
			),
		);
	}

	/**
	 * An email the tools accept only as given: one that sanitize_email() would
	 * change, or empty, is refused rather than saved as something else or skipped.
	 *
	 * @param mixed $value Email from the input.
	 * @return string|WP_Error
	 */
	private static function email_input( mixed $value ): string|WP_Error {
		$email = trim( (string) $value );
		if ( '' === $email || sanitize_email( $email ) !== $email ) {
			return new WP_Error( 'ppaccess_invalid_email', __( 'Please enter a valid email address.', 'paywallproject' ), array( 'status' => 400 ) );
		}
		return $email;
	}

	/**
	 * @param Container           $container Services.
	 * @param array<string,mixed> $input     Validated input.
	 * @return array<string,mixed>|WP_Error
	 */
	private static function create( Container $container, array $input ): array|WP_Error {
		$email = self::email_input( $input['email'] ?? '' );
		if ( is_wp_error( $email ) ) {
			return $email;
		}
		$level = $container->get( LevelRepository::class )->find_by_slug( (string) ( $input['level'] ?? '' ) );
		if ( ! $level ) {
			return new WP_Error( 'ppaccess_invalid_level', __( 'No level has this slug.', 'paywallproject' ), array( 'status' => 400 ) );
		}
		$existing = get_user_by( 'email', $email );
		if ( $existing instanceof WP_User && self::is_staff( $existing ) ) {
			return new WP_Error( 'ppaccess_staff_account', __( 'That email belongs to a staff account, which cannot become a subscriber here.', 'paywallproject' ), array( 'status' => 409 ) );
		}

		$welcome = ! empty( $input['send_welcome_email'] );
		try {
			$created = $container->get( SubscriberAdminService::class )->create(
				array(
					'email'              => $email,
					'first_name'         => sanitize_text_field( (string) ( $input['first_name'] ?? '' ) ),
					'last_name'          => sanitize_text_field( (string) ( $input['last_name'] ?? '' ) ),
					'level_id'           => $level->id,
					'status'             => (string) ( $input['status'] ?? Subscriber::STATUS_ACTIVE ),
					'expires'            => (string) ( $input['expires'] ?? '' ),
					'payment_method'     => (string) ( $input['payment_method'] ?? 'manual' ),
					'send_welcome_email' => $welcome,
					'send_site_welcome'  => $welcome,
				),
				ActorContext::mcp( get_current_user_id(), AbilityDefinition::PREFIX . 'create-subscriber' )
			);
		} catch ( OperationException $e ) {
			return new WP_Error( $e->operation_code(), $e->getMessage(), array( 'status' => $e->status() ) );
		}

		$message = $created['attached']
			? __( 'An account with this email already existed, so the subscription was added to it.', 'paywallproject' )
			: __( 'The subscriber is created.', 'paywallproject' );
		if ( ! $welcome ) {
			$message .= ' ' . __( 'No welcome email was sent.', 'paywallproject' );
		} elseif ( $created['attached'] ) {
			$message .= ' ' . __( 'The account already has a login, so no set-password email was sent.', 'paywallproject' );
		}
		$subscriber = Subscriber::for_user( $created['user_id'] );
		return array(
			'user_id'  => $created['user_id'],
			'attached' => $created['attached'],
			'status'   => $subscriber ? $subscriber->status() : '',
			'message'  => $message,
		);
	}

	/**
	 * @param Container $container DI container.
	 * @param int       $user_id   Target user ID.
	 * @param Closure   $action    Takes the service and the user ID, returns a SubscriptionActionResult or an array.
	 * @return array<string,mixed>|WP_Error
	 */
	private static function write( Container $container, int $user_id, Closure $action ): array|WP_Error {
		$user = get_user_by( 'id', $user_id );
		if ( ! $user instanceof WP_User || ! self::is_subscriber( $user ) ) {
			return new WP_Error( 'subscriber_not_found', __( 'No subscriber has this user_id.', 'paywallproject' ), array( 'status' => 404 ) );
		}
		try {
			$result = $action( $container->get( SubscriberAdminService::class ), $user_id );
		} catch ( OperationException $e ) {
			return new WP_Error( $e->operation_code(), $e->getMessage(), array( 'status' => $e->status() ) );
		} catch ( Throwable $e ) {
			return new WP_Error( 'ppaccess_subscriber_write_failed', $e->getMessage(), array( 'status' => 500 ) );
		}
		if ( ! $result instanceof SubscriptionActionResult ) {
			return $result;
		}
		return array(
			'user_id' => $user_id,
			'status'  => $result->status,
			'outcome' => $result->outcome,
			'message' => $result->message,
		);
	}

	/**
	 * Whether a user is a subscriber this ability may describe: a member of
	 * this site with subscriber state, who is not staff.
	 *
	 * @param WP_User $user The user.
	 */
	public static function is_subscriber( WP_User $user ): bool {
		if ( self::is_staff( $user ) ) {
			return false;
		}
		if ( is_multisite() && ! is_user_member_of_blog( $user->ID ) ) {
			return false;
		}
		$subscriber = new Subscriber( $user );
		return '' !== $subscriber->status() || $subscriber->level_id() > 0 || '' !== $subscriber->customer_id();
	}

	/**
	 * Whether a user is staff: someone abilities never describe as a reader.
	 *
	 * @param WP_User $user The user.
	 */
	public static function is_staff( WP_User $user ): bool {
		return user_can( $user, Capabilities::MANAGE ) || user_can( $user, 'list_users' ) || user_can( $user, Capabilities::VIEW ) || user_can( $user, 'edit_posts' );
	}

	/**
	 * IDs of every user is_staff() describes, for queries that leave staff out.
	 * Holders of a staff capability are found by role, super admins by login,
	 * and each candidate is confirmed with is_staff() so both agree.
	 *
	 * @return int[]
	 */
	public static function staff_ids(): array {
		$candidates = get_users(
			array(
				'capability__in' => array( Capabilities::MANAGE, Capabilities::VIEW, 'list_users', 'edit_posts' ),
				'fields'         => 'all',
				'number'         => -1,
			)
		);
		if ( is_multisite() ) {
			foreach ( get_super_admins() as $login ) {
				$admin = get_user_by( 'login', $login );
				if ( $admin instanceof WP_User ) {
					$candidates[] = $admin;
				}
			}
		}
		$ids = array();
		foreach ( $candidates as $user ) {
			if ( $user instanceof WP_User && self::is_staff( $user ) ) {
				$ids[ (int) $user->ID ] = (int) $user->ID;
			}
		}
		return array_values( $ids );
	}

	/**
	 * Resolve the user named by `user_id`, `email`, or `login`, in that order.
	 *
	 * @param array<string,mixed> $input Validated input.
	 * @return WP_User|false
	 */
	public static function find_user( array $input ): WP_User|false {
		if ( ! empty( $input['user_id'] ) ) {
			return get_user_by( 'id', (int) $input['user_id'] );
		}
		if ( ! empty( $input['email'] ) ) {
			return get_user_by( 'email', (string) $input['email'] );
		}
		if ( ! empty( $input['login'] ) ) {
			return get_user_by( 'login', (string) $input['login'] );
		}
		return false;
	}
}
