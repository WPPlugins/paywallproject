<?php
/**
 * Subscription abilities.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Abilities;

use Closure;
use PaywallProjectAccess\Container;
use PaywallProjectAccess\Subscriptions\CancelWhen;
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
 * Cancel, resume, reactivate, and add one subscriber's subscription.
 *
 * @package PaywallProjectAccess
 */
final class SubscriptionAbilities {

	/**
	 * Definitions this class contributes.
	 *
	 * @param Container $container DI container, resolved lazily inside each callback.
	 * @return list<AbilityDefinition>
	 */
	public static function definitions( Container $container ): array {
		return array(
			new AbilityDefinition(
				name: 'cancel-subscription',
				label: __( 'Cancel subscription', 'paywallproject' ),
				description: __( 'Cancel one subscriber\'s subscription in Stripe and on this site. You must choose when: "immediate" ends access and billing now, "period_end" keeps access until the paid period ends and stops renewal. Ask the person which they mean. A repeat call changes nothing. WooCommerce subscriptions are refused.', 'paywallproject' ),
				capability: Capabilities::MANAGE_SUBSCRIPTIONS,
				input_schema: array(
					'type'                 => 'object',
					'properties'           => array(
						'user_id' => self::user_id_schema(),
						'when'    => array(
							'type'        => 'string',
							'enum'        => array_map( static fn( CancelWhen $when ) => $when->value, CancelWhen::cases() ),
							'description' => __( '"immediate" or "period_end". There is no default.', 'paywallproject' ),
						),
					),
					'required'             => array( 'user_id', 'when' ),
					'additionalProperties' => false,
				),
				output_schema: self::output_schema(),
				execute: static function ( array $input ) use ( $container ): array|WP_Error {
					$when = CancelWhen::tryFrom( (string) ( $input['when'] ?? '' ) );
					if ( null === $when ) {
						return new WP_Error( 'invalid_when', __( 'when must be "immediate" or "period_end".', 'paywallproject' ), array( 'status' => 400 ) );
					}
					return self::run(
						$container,
						(int) ( $input['user_id'] ?? 0 ),
						static fn( SubscriberAdminService $service, int $user_id ) => $service->cancel( $user_id, $when, ActorContext::mcp( get_current_user_id(), 'paywallproject/cancel-subscription' ) )
					);
				},
				destructive: true,
				idempotent: true
			),
			new AbilityDefinition(
				name: 'resume-subscription',
				label: __( 'Resume subscription', 'paywallproject' ),
				description: __( 'Undo a cancel at the end of the period, so the subscription renews as normal. It works only while the status is pending_cancel. A repeat call changes nothing.', 'paywallproject' ),
				capability: Capabilities::MANAGE_SUBSCRIPTIONS,
				input_schema: array(
					'type'                 => 'object',
					'properties'           => array(
						'user_id' => self::user_id_schema(),
					),
					'required'             => array( 'user_id' ),
					'additionalProperties' => false,
				),
				output_schema: self::output_schema(),
				execute: static fn( array $input ): array|WP_Error => self::run(
					$container,
					(int) ( $input['user_id'] ?? 0 ),
					static fn( SubscriberAdminService $service, int $user_id ) => $service->resume( $user_id, ActorContext::mcp( get_current_user_id(), 'paywallproject/resume-subscription' ) )
				),
				idempotent: true
			),
			new AbilityDefinition(
				name: 'preview-reactivation',
				label: __( 'Preview reactivation', 'paywallproject' ),
				description: __( 'Show what bringing a subscriber back to active does and charges, and return the quote_id that reactivate-subscription needs. A subscription set to cancel at period end resumes with no charge, also when Stripe is canceling one that this site shows active (drift is true). A canceled or expired subscriber gets a new Stripe subscription; amount_due is what Stripe charges now. Refused while an invoice is unpaid (past_due), or while Stripe holds an incomplete, unpaid, paused, or unlinked subscription for the customer. Changes nothing. The quote lasts 10 minutes and works once.', 'paywallproject' ),
				capability: Capabilities::MANAGE_BILLING,
				input_schema: self::preview_schema( __( 'Slug of the level for a new subscription. Leave it out to keep the current level. Only a new subscription can change the level.', 'paywallproject' ) ),
				output_schema: self::quote_schema(),
				execute: static fn( array $input ): array|WP_Error => self::preview( $container, $input, 'preview_reactivation', 'paywallproject/preview-reactivation' ),
				read_only: true
			),
			new AbilityDefinition(
				name: 'reactivate-subscription',
				label: __( 'Reactivate subscription', 'paywallproject' ),
				description: __( 'Commit a quote from preview-reactivation. Stripe acts first: it resumes the subscription or starts a new one and charges the quoted amount. Only then does this site set the status, level, and expiry. If Stripe refuses, for example a declined card, nothing is saved. Show the preview to the person before you call this.', 'paywallproject' ),
				capability: Capabilities::MANAGE_BILLING,
				input_schema: self::commit_schema( 'preview-reactivation' ),
				output_schema: self::commit_output_schema(),
				execute: static fn( array $input ): array|WP_Error => self::commit( $container, $input, 'reactivate', 'paywallproject/reactivate-subscription' ),
				destructive: true
			),
			new AbilityDefinition(
				name: 'preview-add-subscription',
				label: __( 'Preview add subscription', 'paywallproject' ),
				description: __( 'Quote a new Stripe subscription for a subscriber who has a Stripe customer but no running subscription, and return the quote_id that add-subscription needs. amount_due is what Stripe charges now; with a future expires date the first charge is on that date instead. Refused while Stripe holds an active, incomplete, unpaid, paused, or unlinked subscription for the customer. Changes nothing. The quote lasts 10 minutes and works once.', 'paywallproject' ),
				capability: Capabilities::MANAGE_BILLING,
				input_schema: self::preview_schema( __( 'Slug of the level to subscribe to. Leave it out to keep the current level.', 'paywallproject' ) ),
				output_schema: self::quote_schema(),
				execute: static fn( array $input ): array|WP_Error => self::preview( $container, $input, 'preview_add_subscription', 'paywallproject/preview-add-subscription' ),
				read_only: true
			),
			new AbilityDefinition(
				name: 'add-subscription',
				label: __( 'Add subscription', 'paywallproject' ),
				description: __( 'Commit a quote from preview-add-subscription. Stripe starts the subscription and charges the quoted amount first; only then does this site store it and set the subscriber active. If Stripe refuses, for example a declined card, nothing is saved. Show the preview to the person before you call this.', 'paywallproject' ),
				capability: Capabilities::MANAGE_BILLING,
				input_schema: self::commit_schema( 'preview-add-subscription' ),
				output_schema: self::commit_output_schema(),
				execute: static fn( array $input ): array|WP_Error => self::commit( $container, $input, 'add_subscription', 'paywallproject/add-subscription' ),
				destructive: true
			),
		);
	}

	/**
	 * @param Container           $container DI container.
	 * @param array<string,mixed> $input     Validated input.
	 * @param string              $method    `preview_reactivation` or `preview_add_subscription`.
	 * @param string              $operation Ability name for the actor.
	 * @return array<string,mixed>|WP_Error
	 */
	private static function preview( Container $container, array $input, string $method, string $operation ): array|WP_Error {
		$level_id = self::level_id( $container, $input );
		if ( $level_id instanceof WP_Error ) {
			return $level_id;
		}
		return self::run(
			$container,
			(int) ( $input['user_id'] ?? 0 ),
			static fn( SubscriberAdminService $service, int $user_id ) => $service->$method( $user_id, $level_id, (string) ( $input['expires'] ?? '' ), ActorContext::mcp( get_current_user_id(), $operation ) )
		);
	}

	/**
	 * @param Container           $container DI container.
	 * @param array<string,mixed> $input     Validated input.
	 * @param string              $method    `reactivate` or `add_subscription`.
	 * @param string              $operation Ability name for the actor.
	 * @return array<string,mixed>|WP_Error
	 */
	private static function commit( Container $container, array $input, string $method, string $operation ): array|WP_Error {
		$level_id = self::level_id( $container, $input );
		if ( $level_id instanceof WP_Error ) {
			return $level_id;
		}
		return self::run(
			$container,
			(int) ( $input['user_id'] ?? 0 ),
			static fn( SubscriberAdminService $service, int $user_id ) => $service->$method( $user_id, (string) ( $input['quote_id'] ?? '' ), $level_id, ActorContext::mcp( get_current_user_id(), $operation ) )
		);
	}

	/**
	 * @param Container           $container DI container.
	 * @param array<string,mixed> $input     Validated input.
	 * @return int|WP_Error The level's ID, 0 when no level is given.
	 */
	private static function level_id( Container $container, array $input ): int|WP_Error {
		$slug = sanitize_key( (string) ( $input['level'] ?? '' ) );
		if ( '' === $slug ) {
			return 0;
		}
		$level = $container->get( LevelRepository::class )->find_by_slug( $slug );
		return null === $level ? new WP_Error( 'ppaccess_invalid_level', __( 'No level has this slug.', 'paywallproject' ), array( 'status' => 400 ) ) : $level->id;
	}

	/**
	 * Run an action on an eligible subscriber and shape its result or error.
	 *
	 * @param Container $container DI container.
	 * @param int       $user_id   Target user ID.
	 * @param Closure   $action    Takes the service and the user ID, returns a SubscriptionActionResult or an array.
	 * @return array<string,mixed>|WP_Error
	 */
	private static function run( Container $container, int $user_id, Closure $action ): array|WP_Error {
		$user = get_user_by( 'id', $user_id );
		if ( ! $user instanceof WP_User || ! SubscriberAbilities::is_subscriber( $user ) ) {
			return new WP_Error( 'subscriber_not_found', __( 'No subscriber has this user_id.', 'paywallproject' ), array( 'status' => 404 ) );
		}
		try {
			$result = $action( $container->get( SubscriberAdminService::class ), $user_id );
		} catch ( OperationException $e ) {
			return new WP_Error( $e->operation_code(), $e->getMessage(), array( 'status' => $e->status() ) );
		} catch ( Throwable $e ) {
			return new WP_Error( 'ppaccess_subscription_action_failed', $e->getMessage(), array( 'status' => 502 ) );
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
	 * @param string $level_description What the level input does.
	 * @return array<string,mixed>
	 */
	private static function preview_schema( string $level_description ): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'user_id' => self::user_id_schema(),
				'level'   => array(
					'type'        => 'string',
					'description' => $level_description,
				),
				'expires' => array(
					'type'        => 'string',
					'pattern'     => '^(\d{4}-\d{2}-\d{2})?$',
					'description' => __( 'A future date, YYYY-MM-DD, delays the first charge of a new subscription to that day. Leave it out or empty to charge now.', 'paywallproject' ),
				),
			),
			'required'             => array( 'user_id' ),
			'additionalProperties' => false,
		);
	}

	/**
	 * @param string $preview The preview ability that made the quote.
	 * @return array<string,mixed>
	 */
	private static function commit_schema( string $preview ): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'user_id'  => self::user_id_schema(),
				'quote_id' => array(
					'type'        => 'string',
					'minLength'   => 1,
					/* translators: %s: ability name. */
					'description' => sprintf( __( 'quote_id from %s.', 'paywallproject' ), $preview ),
				),
				'level'    => array(
					'type'        => 'string',
					'minLength'   => 1,
					/* translators: %s: ability name. */
					'description' => sprintf( __( 'level_slug from %s. A quote made for another level is refused.', 'paywallproject' ), $preview ),
				),
			),
			'required'             => array( 'user_id', 'quote_id', 'level' ),
			'additionalProperties' => false,
		);
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function quote_schema(): array {
		return array(
			'type'       => 'object',
			'properties' => array(
				'quote_id'               => array( 'type' => 'string' ),
				'user_id'                => array( 'type' => 'integer' ),
				'action'                 => array(
					'type' => 'string',
					'enum' => array( SubscriberAdminService::REACTIVATE_RESUME, SubscriberAdminService::REACTIVATE_NEW, SubscriberAdminService::REACTIVATE_LOCAL ),
				),
				'level_id'               => array( 'type' => 'integer' ),
				'level_slug'             => array( 'type' => 'string' ),
				'amount_due'             => array(
					'type'        => 'integer',
					'description' => __( 'Charged now, in the smallest currency unit.', 'paywallproject' ),
				),
				'currency'               => array( 'type' => 'string' ),
				'first_bill_at'          => array(
					'type'        => 'integer',
					'description' => __( 'Unix time of the first charge when it is delayed, else 0.', 'paywallproject' ),
				),
				'stripe_subscription_id' => array( 'type' => 'string' ),
				'drift'                  => array(
					'type'        => 'boolean',
					'description' => __( 'True when Stripe is canceling a subscription this site shows active.', 'paywallproject' ),
				),
				'stripe_mode'            => array( 'type' => 'string' ),
				'message'                => array( 'type' => 'string' ),
			),
		);
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function commit_output_schema(): array {
		$schema                         = self::output_schema();
		$schema['properties']['action'] = array( 'type' => 'string' );
		$schema['properties']['stripe_subscription_id'] = array( 'type' => 'string' );
		$schema['properties']['expires_at']             = array( 'type' => 'integer' );
		$schema['properties']['quoted_amount_due']      = array( 'type' => 'integer' );
		$schema['properties']['currency']               = array( 'type' => 'string' );
		$schema['properties']['amount_paid']            = array(
			'type'        => 'integer',
			'description' => __( 'What Stripe charged on the new subscription\'s first invoice, in the smallest currency unit.', 'paywallproject' ),
		);
		$schema['properties']['invoice_id']             = array( 'type' => 'string' );
		$schema['properties']['charged_as_quoted']      = array(
			'type'        => 'boolean',
			'description' => __( 'False when Stripe charged a different amount than the quote.', 'paywallproject' ),
		);
		return $schema;
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function user_id_schema(): array {
		return array(
			'type'        => 'integer',
			'minimum'     => 1,
			'description' => __( 'WordPress user ID of the subscriber. Find it with get-subscriber.', 'paywallproject' ),
		);
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function output_schema(): array {
		return array(
			'type'       => 'object',
			'properties' => array(
				'user_id' => array( 'type' => 'integer' ),
				'status'  => array( 'type' => 'string' ),
				'outcome' => array(
					'type' => 'string',
					'enum' => array( SubscriptionActionResult::CHANGED, SubscriptionActionResult::UNCHANGED, SubscriptionActionResult::LOCAL_ONLY ),
				),
				'message' => array( 'type' => 'string' ),
			),
		);
	}
}
