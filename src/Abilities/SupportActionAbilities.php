<?php
/**
 * Support action abilities: coupons, invoices, the billing portal, reconcile, gifts, and emails.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Abilities;

use Closure;
use PaywallProjectAccess\Container;
use PaywallProjectAccess\Subscriptions\Gifts;
use PaywallProjectAccess\Subscriptions\ReconcileService;
use PaywallProjectAccess\Subscriptions\SupportActionService;
use PaywallProjectAccess\Support\ActorContext;
use PaywallProjectAccess\Support\Capabilities;
use PaywallProjectAccess\Support\OperationException;
use Throwable;
use WP_Error;

/**
 * Writes support staff make for one subscriber.
 *
 * @package PaywallProjectAccess
 */
final class SupportActionAbilities {

	/**
	 * Definitions this class contributes.
	 *
	 * @param Container $container DI container, resolved lazily inside each callback.
	 * @return list<AbilityDefinition>
	 */
	public static function definitions( Container $container ): array {
		$user_id         = array(
			'user_id' => array(
				'type'        => 'integer',
				'minimum'     => 1,
				'description' => __( 'WordPress user ID of the subscriber. Find it with get-subscriber.', 'paywallproject' ),
			),
		);
		$service         = static fn(): SupportActionService => $container->get( SupportActionService::class );
		$text            = array( 'type' => 'string' );
		$integer         = array( 'type' => 'integer' );
		$mode            = array(
			'type' => 'string',
			'enum' => array( 'test', 'live' ),
		);
		$input           = static fn( array $properties, array $required ): array => array(
			'type'                 => 'object',
			'properties'           => $properties,
			'required'             => $required,
			'additionalProperties' => false,
		);
		$output          = static fn( array $properties ): array => array(
			'type'       => 'object',
			'properties' => $properties,
		);
		$discount_output = $output(
			array(
				'user_id'             => $integer,
				'stripe_subscription' => $text,
				'coupon_code'         => $text,
				'stripe_coupon'       => $text,
				'outcome'             => $text + array( 'enum' => array( 'applied', 'removed', 'unchanged' ) ),
				'stripe_mode'         => $mode,
			)
		);
		$email_output    = $output(
			array(
				'user_id' => $integer,
				'sent_to' => $text,
			)
		);

		return array(
			new AbilityDefinition(
				name: 'apply-coupon-to-subscription',
				label: __( 'Apply coupon to subscription', 'paywallproject' ),
				description: __( 'Apply one of this site\'s coupon codes to a subscriber\'s Stripe subscription. It replaces any discount the subscription has and does not change the price or charge a proration. The coupon must be active and valid for the subscriber\'s level.', 'paywallproject' ),
				capability: Capabilities::MANAGE_BILLING,
				input_schema: $input(
					$user_id + array(
						'coupon_code' => $text + array(
							'minLength'   => 1,
							'description' => __( 'Coupon code as set up under PaywallProject coupons.', 'paywallproject' ),
						),
					),
					array( 'user_id', 'coupon_code' )
				),
				output_schema: $discount_output,
				execute: static fn( array $input ): array|WP_Error => self::for_subscriber(
					'apply-coupon-to-subscription',
					$input,
					static fn( int $id, ActorContext $actor ) => $service()->apply_coupon( $id, (string) $input['coupon_code'], $actor )
				)
			),
			new AbilityDefinition(
				name: 'remove-subscription-discount',
				label: __( 'Remove subscription discount', 'paywallproject' ),
				description: __( 'Remove the discount from a subscriber\'s Stripe subscription, so future invoices charge the full price. A subscription with no discount is left unchanged.', 'paywallproject' ),
				capability: Capabilities::MANAGE_BILLING,
				input_schema: $input( $user_id, array( 'user_id' ) ),
				output_schema: $discount_output,
				execute: static fn( array $input ): array|WP_Error => self::for_subscriber(
					'remove-subscription-discount',
					$input,
					static fn( int $id, ActorContext $actor ) => $service()->remove_discount( $id, $actor )
				),
				idempotent: true
			),
			new AbilityDefinition(
				name: 'void-open-invoice',
				label: __( 'Void open invoice', 'paywallproject' ),
				description: __( 'Void one of a subscriber\'s open or uncollectible Stripe invoices, so Stripe stops trying to collect it. This cannot be undone. Without invoice_id it voids the subscriber\'s only open invoice, and lists the IDs when there are several. It does not cancel the subscription.', 'paywallproject' ),
				capability: Capabilities::MANAGE_BILLING,
				input_schema: $input(
					$user_id + array(
						'invoice_id' => $text + array(
							'pattern'     => '^in_[A-Za-z0-9]+$',
							'description' => __( 'Stripe invoice ID, such as in_123. It must belong to this subscriber.', 'paywallproject' ),
						),
					),
					array( 'user_id' )
				),
				output_schema: $output(
					array(
						'user_id'     => $integer,
						'invoice_id'  => $text,
						'status'      => $text,
						'amount_due'  => $integer + array( 'description' => __( 'Amount in the currency\'s smallest unit.', 'paywallproject' ) ),
						'currency'    => $text,
						'outcome'     => $text + array( 'enum' => array( 'voided', 'unchanged' ) ),
						'stripe_mode' => $mode,
					)
				),
				execute: static fn( array $input ): array|WP_Error => self::for_subscriber(
					'void-open-invoice',
					$input,
					static fn( int $id, ActorContext $actor ) => $service()->void_open_invoice( $id, (string) ( $input['invoice_id'] ?? '' ), $actor )
				),
				destructive: true
			),
			new AbilityDefinition(
				name: 'billing-portal-link',
				label: __( 'Billing portal link', 'paywallproject' ),
				description: __( 'Create a Stripe billing portal link where the subscriber updates their own card and billing details. Send them the URL. It expires after a short time. Never ask for or accept card details.', 'paywallproject' ),
				capability: Capabilities::MANAGE_BILLING,
				input_schema: $input( $user_id, array( 'user_id' ) ),
				output_schema: $output(
					array(
						'user_id'     => $integer,
						'url'         => $text + array( 'format' => 'uri' ),
						'stripe_mode' => $mode,
					)
				),
				execute: static fn( array $input ): array|WP_Error => self::for_subscriber(
					'billing-portal-link',
					$input,
					static fn( int $id, ActorContext $actor ) => $service()->billing_portal_link( $id, $actor )
				)
			),
			new AbilityDefinition(
				name: 'reconcile-subscriber',
				label: __( 'Reconcile subscriber', 'paywallproject' ),
				description: __( 'Compare a subscriber\'s live Stripe subscriptions with their local expiry. A subscription without a period end, or a subscriber whose access never expires, is not_compared. It changes nothing unless repair is true. With repair, an active subscriber whose expiry lags a live Stripe period by more than a day gets the expiry moved forward to that period end. Status and Stripe are never changed.', 'paywallproject' ),
				capability: Capabilities::MANAGE_BILLING,
				input_schema: $input(
					$user_id + array(
						'repair' => array(
							'type'        => 'boolean',
							'default'     => false,
							'description' => __( 'Move a lagging expiry forward. Defaults to false, which only reports.', 'paywallproject' ),
						),
					),
					array( 'user_id' )
				),
				output_schema: $output(
					array(
						'user_id'          => $integer,
						'stripe_mode'      => $mode,
						'stripe_customer'  => $text,
						'local_status'     => $text,
						'local_expires_at' => array( 'type' => array( 'integer', 'null' ) ),
						'subscriptions'    => array(
							'type'  => 'array',
							'items' => $output(
								array(
									'stripe_subscription' => $text,
									'stripe_status'       => $text,
									'stripe_period_end'   => array( 'type' => array( 'integer', 'null' ) ),
									'result'              => $text + array( 'enum' => array( 'in_sync', 'expiry_behind', 'not_compared' ) ),
									'days_behind'         => $integer,
									'repaired'            => array( 'type' => array( 'string', 'null' ) ),
								)
							),
						),
					)
				),
				execute: static fn( array $input ): array|WP_Error => self::for_subscriber(
					'reconcile-subscriber',
					$input,
					static fn( int $id, ActorContext $actor ) => $container->get( ReconcileService::class )->reconcile_subscriber( $id, ! empty( $input['repair'] ), $actor )
				),
				idempotent: true
			),
			new AbilityDefinition(
				name: 'adjust-article-gifts',
				label: __( 'Adjust article gifts', 'paywallproject' ),
				description: __( 'Change a subscriber\'s gift-article allowance for this month. grant_extra adds extra gifts on top of their level\'s allowance, reset_usage restarts their count from now without breaking links already sent, and clear_extra removes extra gifts granted this month.', 'paywallproject' ),
				capability: Capabilities::MANAGE_GIFTS,
				input_schema: $input(
					$user_id + array(
						'action' => $text + array( 'enum' => array( SupportActionService::GIFT_GRANT_EXTRA, SupportActionService::GIFT_RESET_USAGE, SupportActionService::GIFT_CLEAR_EXTRA ) ),
						'extra'  => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'maximum'     => 1000,
							'description' => __( 'Gifts to add. Required for grant_extra.', 'paywallproject' ),
						),
					),
					array( 'user_id', 'action' )
				),
				output_schema: $output(
					array(
						'user_id' => $integer,
						'action'  => $text,
						'quota'   => $output(
							array(
								'quota'     => $integer,
								'used'      => $integer,
								'remaining' => $integer,
								'base'      => $integer,
								'bonus'     => $integer,
							)
						),
					)
				),
				execute: static fn( array $input ): array|WP_Error => self::for_subscriber(
					'adjust-article-gifts',
					$input,
					static fn( int $id, ActorContext $actor ) => $service()->adjust_article_gifts( $id, (string) $input['action'], (int) ( $input['extra'] ?? 0 ), $actor )
				)
			),
			new AbilityDefinition(
				name: 'resend-gift-email',
				label: __( 'Resend gift email', 'paywallproject' ),
				description: __( 'Send a paid gift subscription\'s email to its recipient again, with the redemption link. Gifts that are unpaid, redeemed, or canceled are refused. A gift the buyer scheduled for a later date is refused unless send_now is true.', 'paywallproject' ),
				capability: Capabilities::MANAGE_GIFTS,
				input_schema: $input(
					array(
						'gift_id'  => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'description' => __( 'Gift subscription ID from the Gifts screen.', 'paywallproject' ),
						),
						'send_now' => array(
							'type'        => 'boolean',
							'default'     => false,
							'description' => __( 'Send a gift scheduled for a later date now, ahead of the buyer\'s chosen date. Ask the person first.', 'paywallproject' ),
						),
					),
					array( 'gift_id' )
				),
				output_schema: $output(
					array(
						'gift_id' => $integer,
						'status'  => $text,
						'sent_to' => $text,
					)
				),
				execute: static function ( array $input ) use ( $container, $service ): array|WP_Error {
					$gift_id   = (int) $input['gift_id'];
					$recipient = (string) ( $container->get( Gifts::class )->find( $gift_id )['recipient_email'] ?? '' );
					$user      = '' !== $recipient ? get_user_by( 'email', $recipient ) : false;
					return self::run(
						'resend-gift-email',
						! $user || ! SubscriberAbilities::is_staff( $user ),
						new WP_Error( 'ppaccess_staff_recipient', __( 'This gift is addressed to a staff account. Support abilities do not email staff accounts.', 'paywallproject' ), array( 'status' => 403 ) ),
						static fn( ActorContext $actor ) => $service()->resend_gift_email( $gift_id, ! empty( $input['send_now'] ), $actor )
					);
				}
			),
			new AbilityDefinition(
				name: 'resend-welcome-email',
				label: __( 'Resend welcome email', 'paywallproject' ),
				description: __( 'Send the welcome email to an active subscriber again, for example when they cannot find it. The site admin is not notified again.', 'paywallproject' ),
				capability: Capabilities::SEND_EMAILS,
				input_schema: $input( $user_id, array( 'user_id' ) ),
				output_schema: $email_output,
				execute: static fn( array $input ): array|WP_Error => self::for_subscriber(
					'resend-welcome-email',
					$input,
					static fn( int $id, ActorContext $actor ) => $service()->resend_welcome_email( $id, $actor )
				)
			),
			new AbilityDefinition(
				name: 'resend-group-invite',
				label: __( 'Resend group invite', 'paywallproject' ),
				description: __( 'Send a pending group member their invitation email again, with the same accept link. The user must still have a pending invitation.', 'paywallproject' ),
				capability: Capabilities::SEND_EMAILS,
				input_schema: $input(
					array(
						'user_id' => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'description' => __( 'WordPress user ID of the pending group member.', 'paywallproject' ),
						),
					),
					array( 'user_id' )
				),
				output_schema: $output(
					array(
						'user_id'    => $integer,
						'group_id'   => $integer,
						'group_name' => $text,
						'sent_to'    => $text,
					)
				),
				execute: static function ( array $input ) use ( $service ): array|WP_Error {
					$id   = (int) $input['user_id'];
					$user = get_user_by( 'id', $id );
					return self::run(
						'resend-group-invite',
						$user && ! SubscriberAbilities::is_staff( $user ) && ( ! is_multisite() || is_user_member_of_blog( $id ) ),
						self::not_found(),
						static fn( ActorContext $actor ) => $service()->resend_group_invite( $id, $actor )
					);
				}
			),
		);
	}

	/**
	 * Run an action on a subscriber that abilities may act on.
	 *
	 * @param string              $name   Ability name without the prefix.
	 * @param array<string,mixed> $input  Validated input with `user_id`.
	 * @param Closure             $action `fn( int $user_id, ActorContext $actor ): array`.
	 * @return array<string,mixed>|WP_Error
	 */
	private static function for_subscriber( string $name, array $input, Closure $action ): array|WP_Error {
		$id   = (int) ( $input['user_id'] ?? 0 );
		$user = get_user_by( 'id', $id );
		return self::run(
			$name,
			$user && SubscriberAbilities::is_subscriber( $user ),
			self::not_found(),
			static fn( ActorContext $actor ) => $action( $id, $actor )
		);
	}

	/**
	 * Run an action for an eligible target and turn its failure into a tool
	 * error. An OperationException keeps its status; anything else is a 502.
	 *
	 * @param string   $name      Ability name without the prefix.
	 * @param bool     $eligible  Whether abilities may act on the target.
	 * @param WP_Error $not_found Error for an ineligible target.
	 * @param Closure  $action    `fn( ActorContext $actor ): array`.
	 * @return array<string,mixed>|WP_Error
	 */
	private static function run( string $name, bool $eligible, WP_Error $not_found, Closure $action ): array|WP_Error {
		if ( ! $eligible ) {
			return $not_found;
		}
		try {
			return $action( ActorContext::mcp( get_current_user_id(), AbilityDefinition::PREFIX . $name ) );
		} catch ( OperationException $e ) {
			return new WP_Error( $e->operation_code(), $e->getMessage(), array( 'status' => $e->status() ) );
		} catch ( Throwable $e ) {
			return new WP_Error( 'ppaccess_support_action_failed', $e->getMessage(), array( 'status' => 502 ) );
		}
	}

	/**
	 * @return WP_Error
	 */
	private static function not_found(): WP_Error {
		return new WP_Error( 'subscriber_not_found', __( 'No subscriber has this user_id.', 'paywallproject' ), array( 'status' => 404 ) );
	}
}
