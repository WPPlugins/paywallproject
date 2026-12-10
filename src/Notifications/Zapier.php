<?php
/**
 * Outgoing webhooks (Zapier-style consumers).
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Notifications;

use PaywallProjectAccess\Domain\GroupAccount;
use PaywallProjectAccess\Domain\Level;
use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Insights\AnalyticsEventTypes;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Support\Settings;

/**
 * Outgoing webhooks (Zapier-style consumers).
 *
 * @package PaywallProjectAccess
 */
final class Zapier {

	/**
	 * Constructor.
	 *
	 * @param Settings        $settings Settings.
	 * @param LevelRepository $levels   Levels, to describe both sides of a plan change.
	 */
	public function __construct( private readonly Settings $settings, private readonly LevelRepository $levels ) {}

	/**
	 * Register hooks.
	 */
	public function register(): void {
		add_action( 'ppaccess_subscriber_created', array( $this, 'maybe_fan_out_created' ), 20, 2 );
		// A paid signup fires ppaccess_subscriber_created at the checkout account
		// step, before payment, so it is held there and sent when the
		// subscription actually activates — see maybe_fan_out_created().
		add_action( 'ppaccess_subscriber_status_changed', array( $this, 'maybe_fan_out_created_on_activation' ), 15, 4 );
		// A group member who accepts an invite becomes a new subscriber via the
		// group — report them through the same subscriber.created webhook,
		// without firing the ppaccess_subscriber_created lifecycle (which would
		// trigger double opt-in / welcome email and wrongly reset their status).
		add_action( 'ppaccess_group_invitation_accepted', array( $this, 'on_group_invitation_accepted' ), 20, 2 );
		// Claiming a free level from its link (the subscribe page) makes the
		// account without ppaccess_subscriber_created, because double opt-in
		// listens there and would set the new reader back to pending. Report
		// the new subscriber through the same webhook here instead.
		add_action( 'ppaccess_free_level_claimed', array( $this, 'on_free_level_claimed' ), 20, 3 );
		add_action( 'ppaccess_subscriber_status_changed', array( $this, 'fan_out_status' ), 20, 4 );
		add_action( 'ppaccess_subscriber_status_changed', array( $this, 'fan_out_group_member_access' ), 25, 4 );
		add_action( 'ppaccess_subscriber_plan_changed', array( $this, 'fan_out_plan_changed' ), 20, 4 );
		add_action( 'ppaccess_group_member_removed', array( $this, 'on_group_member_removed' ), 20, 3 );
		add_action( 'ppaccess_transaction_recorded', array( $this, 'fan_out_transaction' ), 20, 2 );
	}

	/**
	 * Fan out a subscriber.created webhook for a group member who accepted an
	 * invitation.
	 *
	 * @param int   $user_id User ID.
	 * @param array $context Context passed from the group service.
	 */
	public function on_group_invitation_accepted( int $user_id, array $context = array() ): void {
		$this->fan_out( $user_id, $context );
	}

	/**
	 * Fan out a subscriber.created webhook for a reader whose account was made by
	 * claiming a free level. A signed-in reader who claims one already had an
	 * account, so it isn't a new signup and nothing is sent.
	 *
	 * @param int  $user_id  User ID.
	 * @param int  $level_id Level claimed.
	 * @param bool $created  Whether the claim made the account.
	 */
	public function on_free_level_claimed( int $user_id, int $level_id, bool $created ): void {
		if ( ! $created ) {
			return;
		}
		$this->fan_out(
			$user_id,
			array(
				'source'   => 'free_claim',
				'level_id' => $level_id,
			)
		);
	}

	/**
	 * User meta recording that subscriber.created has already been sent, so the
	 * hold-and-release below can never produce two for one person.
	 *
	 * @var string
	 */
	private const CREATED_SENT_META = '_ppaccess_webhook_created_sent';

	/**
	 * User meta marking a subscriber.created that was held because the person
	 * was not a subscriber yet. Only a held event is ever released.
	 *
	 * Without this the release would fire on *any* activation, so a
	 * long-standing subscriber recovering from past_due would be announced to
	 * a mailing list as a brand-new signup.
	 *
	 * @var string
	 */
	private const CREATED_HELD_META = '_ppaccess_webhook_created_held';

	/**
	 * Send subscriber.created only once the person is actually a subscriber.
	 *
	 * The ppaccess_subscriber_created action fires at three different moments. Free
	 * registration fires it after activate(), so the level, status and expiry
	 * are all set. But a paid signup fires it at the checkout *account* step —
	 * status 'pending', nothing paid, no expiry — and quick register fires it
	 * straight after wp_create_user() with no subscriber meta at all. Nothing
	 * re-fires it once payment succeeds.
	 *
	 * So consumers adding people to a mailing list were being handed readers who
	 * abandoned checkout, and the payload could not carry an expiry because none
	 * existed yet. Hold the event in those cases and send it from the status
	 * change that activates them, which is the same both-hooks-one-guard shape
	 * WelcomeEmail already uses to decide when someone has really subscribed.
	 *
	 * @param int   $user_id User ID.
	 * @param array $context Context.
	 * @return void
	 */
	public function maybe_fan_out_created( int $user_id, array $context = array() ): void {
		$subscriber = Subscriber::for_user( $user_id );
		if ( ! $subscriber || ! $subscriber->is_active() ) {
			// Held. Record the context so the release carries the original
			// source rather than inventing one.
			update_user_meta( $user_id, self::CREATED_HELD_META, $context );
			return;
		}
		$this->fan_out( $user_id, $context );
	}

	/**
	 * Release a held subscriber.created once the subscription activates.
	 *
	 * @param int    $user_id    User ID.
	 * @param string $new_status New status.
	 * @param string $old_status Previous status.
	 * @param string $source     Change source.
	 * @return void
	 */
	public function maybe_fan_out_created_on_activation( int $user_id, string $new_status, string $old_status, string $source ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Part of the action signature.
		if ( ! in_array( $new_status, array( Subscriber::STATUS_ACTIVE, Subscriber::STATUS_TRIALING ), true ) ) {
			return;
		}
		$held = get_user_meta( $user_id, self::CREATED_HELD_META, true );
		if ( '' === $held || null === $held ) {
			return; // Nothing was held for this person — not a new signup.
		}
		delete_user_meta( $user_id, self::CREATED_HELD_META );
		$this->fan_out( $user_id, is_array( $held ) ? $held : array() );
	}

	/**
	 * Fan out subscriber created event.
	 *
	 * Guarded so it sends once per person however it is reached — the creation
	 * hook, the activation that releases a held one, or a group invitation.
	 *
	 * @param int   $user_id User ID.
	 * @param array $context Context.
	 */
	public function fan_out( int $user_id, array $context = array() ): void {
		if ( get_user_meta( $user_id, self::CREATED_SENT_META, true ) ) {
			return;
		}
		update_user_meta( $user_id, self::CREATED_SENT_META, time() );

		$user     = get_user_by( 'id', $user_id );
		$email    = $user ? $user->user_email : '';
		$level_id = isset( $context['level_id'] ) && (int) $context['level_id'] > 0
			? (int) $context['level_id']
			: (int) get_user_meta( $user_id, Subscriber::META_LEVEL_ID, true );
		$this->dispatch(
			AnalyticsEventTypes::SUBSCRIBER_CREATED,
			array_merge(
				array(
					'user_id'    => $user_id,
					'email'      => $email,
					'first_name' => $user ? $user->first_name : '',
					'last_name'  => $user ? $user->last_name : '',
					'level_id'   => $level_id,
					'context'    => $context,
				),
				$this->subscription_fields( $user_id )
			)
		);
	}

	/**
	 * Fan out status changed event.
	 *
	 * @param int    $user_id    User ID.
	 * @param string $new_status New status.
	 * @param string $old_status Old status.
	 * @param string $source     Source.
	 */
	public function fan_out_status( int $user_id, string $new_status, string $old_status, string $source ): void {
		$user  = get_user_by( 'id', $user_id );
		$email = $user ? $user->user_email : '';
		$this->dispatch(
			AnalyticsEventTypes::SUBSCRIBER_STATUS_CHANGED,
			array_merge(
				array(
					'user_id'    => $user_id,
					'email'      => $email,
					'first_name' => $user ? $user->first_name : '',
					'last_name'  => $user ? $user->last_name : '',
					'new'        => $new_status,
					'old'        => $old_status,
					'source'     => $source,
				),
				// No 'status' key here: 'new' already carries it, and a second
				// name for the same value is how two consumers end up reading
				// different fields.
				$this->subscription_fields( $user_id )
			)
		);
	}

	/**
	 * Fan out plan changed event.
	 *
	 * Plan switches leave the status alone (active stays active), so without
	 * this a consumer had no way to see an upgrade or downgrade at all.
	 *
	 * @param int    $user_id      User ID.
	 * @param int    $new_level_id Level moved to.
	 * @param int    $old_level_id Level moved from.
	 * @param string $source       Source — self_service, stripe, admin or system.
	 */
	public function fan_out_plan_changed( int $user_id, int $new_level_id, int $old_level_id, string $source ): void {
		$user      = get_user_by( 'id', $user_id );
		$new_level = $this->levels->find( $new_level_id );
		$old_level = $this->levels->find( $old_level_id );
		$this->dispatch(
			AnalyticsEventTypes::SUBSCRIBER_PLAN_CHANGED,
			array_merge(
				array(
					'user_id'    => $user_id,
					'email'      => $user ? $user->user_email : '',
					'first_name' => $user ? $user->first_name : '',
					'last_name'  => $user ? $user->last_name : '',
					'new_level'  => $this->level_fields( $new_level_id, $new_level ),
					'old_level'  => $this->level_fields( $old_level_id, $old_level ),
					'direction'  => self::plan_change_direction( $new_level, $old_level ),
					'source'     => $source,
				),
				$this->subscription_fields( $user_id )
			)
		);
	}

	/**
	 * Describe one side of a plan change.
	 *
	 * The id is always sent, even for a level that has since been deleted, so a
	 * consumer can still match it against what it stored at signup.
	 *
	 * @param int        $level_id Level ID.
	 * @param Level|null $level    The level, if it still exists.
	 * @return array<string,mixed>
	 */
	private function level_fields( int $level_id, ?Level $level ): array {
		return array(
			'id'             => $level_id,
			'name'           => $level ? $level->name : '',
			'slug'           => $level ? $level->slug : '',
			'price'          => $level ? $level->price : 0.0,
			'currency'       => $level ? $level->currency : '',
			'interval'       => $level ? $level->interval : '',
			'interval_count' => $level ? $level->interval_count : 0,
			'recurring'      => $level ? $level->recurring : false,
		);
	}

	/**
	 * Whether a plan change is an upgrade or a downgrade, by yearly price.
	 *
	 * Compared per year rather than per charge, so $10/month to $100/year reads
	 * as the downgrade it is. 'unknown' wherever no honest comparison exists: a
	 * deleted level, a one-time plan, or two different currencies.
	 *
	 * @param Level|null $new_level Level moved to.
	 * @param Level|null $old_level Level moved from.
	 * @return string upgrade, downgrade, lateral or unknown.
	 */
	public static function plan_change_direction( ?Level $new_level, ?Level $old_level ): string {
		if ( ! $new_level || ! $old_level || ! $new_level->recurring || ! $old_level->recurring || $new_level->currency !== $old_level->currency ) {
			return 'unknown';
		}
		$new_yearly = self::yearly_price( $new_level );
		$old_yearly = self::yearly_price( $old_level );
		if ( null === $new_yearly || null === $old_yearly ) {
			return 'unknown';
		}
		// Rounded to the cent so float noise from annualising cannot decide it.
		$diff = round( $new_yearly - $old_yearly, 2 );
		if ( $diff > 0 ) {
			return 'upgrade';
		}
		return $diff < 0 ? 'downgrade' : 'lateral';
	}

	/**
	 * A recurring level's price over a year.
	 *
	 * @param Level $level Level.
	 * @return float|null Null for an interval this cannot annualise.
	 */
	private static function yearly_price( Level $level ): ?float {
		$per_year = match ( $level->interval ) {
			'day'   => 365,
			'week'  => 52,
			'month' => 12,
			'year'  => 1,
			default => null,
		};
		if ( null === $per_year ) {
			return null;
		}
		return $level->price * $per_year / max( 1, $level->interval_count );
	}

	/**
	 * Subscription detail shared by subscriber.created,
	 * subscriber.status_changed and subscriber.plan_changed: where they are up
	 * to, until when, and where
	 * anything physical should be posted.
	 *
	 * Added as extra keys rather than by reshaping the payload, so a consumer
	 * mapping the existing fields is unaffected — it simply will not see these
	 * until it re-captures the payload.
	 *
	 * @param int $user_id User ID.
	 * @return array<string,mixed>
	 */
	private function subscription_fields( int $user_id ): array {
		$expires  = (int) get_user_meta( $user_id, Subscriber::META_EXPIRES, true );
		$shipping = get_user_meta( $user_id, '_ppaccess_shipping_address', true );
		$shipping = is_array( $shipping ) ? $shipping : array();

		return array(
			'status'       => (string) get_user_meta( $user_id, Subscriber::META_STATUS, true ),
			// 0 is the plugin's "never expires" sentinel, so it is sent as-is
			// rather than as an empty string a consumer might read as a date.
			'expires'      => $expires,
			'expires_date' => $expires > 0 ? wp_date( 'Y-m-d', $expires ) : '',
			'shipping'     => array(
				'name'        => (string) ( $shipping['name'] ?? '' ),
				'line1'       => (string) ( $shipping['line1'] ?? '' ),
				'line2'       => (string) ( $shipping['line2'] ?? '' ),
				'city'        => (string) ( $shipping['city'] ?? '' ),
				'state'       => (string) ( $shipping['state'] ?? '' ),
				'postal_code' => (string) ( $shipping['postal_code'] ?? '' ),
				'country'     => (string) ( $shipping['country'] ?? '' ),
			),
			'phone'        => (string) get_user_meta( $user_id, '_ppaccess_phone', true ),
		);
	}

	/**
	 * Fan out one group.member_access_changed webhook per active group member
	 * when their owner's subscription status changes.
	 *
	 * Group members have no billing of their own — they inherit the owner's
	 * access at runtime — so no subscriber.status_changed ever fires for them.
	 * Without this, a lapsed owner silently revokes every member's access with
	 * no outbound signal to sync a newsletter list against.
	 *
	 * Fires for every transition, not just lapses: an owner recovering to active
	 * re-grants member access, which matters as much as losing it.
	 *
	 * @param int    $user_id    User ID whose status changed.
	 * @param string $new_status New status.
	 * @param string $old_status Old status.
	 * @param string $source     Source of the change.
	 */
	public function fan_out_group_member_access( int $user_id, string $new_status, string $old_status, string $source ): void {
		// set_status() records history even for a same-to-same write; don't
		// fan out a burst of webhooks when nothing actually changed.
		if ( $new_status === $old_status ) {
			return;
		}
		if ( GroupAccount::ROLE_OWNER !== (string) get_user_meta( $user_id, GroupAccount::USER_META_ROLE, true ) ) {
			return;
		}
		$group = GroupAccount::for_user( $user_id );
		if ( null === $group || (int) $group->owner_id !== $user_id ) {
			return;
		}

		// Access is status + expiry, not status alone (e.g. a canceled owner with
		// a future expiration retains access) — defer to Subscriber::is_active().
		$owner_is_active = $this->owner_has_access( $user_id );

		foreach ( $group->members() as $member ) {
			if ( ! $member instanceof \WP_User || (int) $member->ID === $user_id ) {
				continue;
			}
			// Only members who currently hold a seat — pending invites and
			// removed members have no access to gain or lose.
			if ( GroupAccount::MEMBER_STATUS_ACTIVE !== (string) get_user_meta( $member->ID, GroupAccount::USER_META_STATUS, true ) ) {
				continue;
			}
			$this->dispatch_member_access(
				$member,
				$group,
				array(
					// The member holds a seat, so their access tracks the owner's.
					'member_has_access'     => $owner_is_active,
					'reason'                => 'owner_status_changed',
					'owner_status'          => $new_status,
					'previous_owner_status' => $old_status,
					'owner_is_active'       => $owner_is_active,
					'source'                => $source,
				)
			);
		}
	}

	/**
	 * Fan out group.member_access_changed when an owner removes a member.
	 *
	 * The member loses access immediately regardless of the owner's billing, so
	 * this reports member_has_access=false even though owner_is_active is
	 * typically true — which is exactly why a consumer must branch on
	 * member_has_access rather than owner_is_active.
	 *
	 * @param int    $user_id         Removed member's user ID.
	 * @param int    $group_id        Group ID they were removed from.
	 * @param string $previous_status Member's seat status before removal.
	 */
	public function on_group_member_removed( int $user_id, int $group_id, string $previous_status = GroupAccount::MEMBER_STATUS_ACTIVE ): void {
		// A pending invite never had access, so there is nothing to revoke —
		// don't report a "lost access" event for someone who never gained it.
		if ( GroupAccount::MEMBER_STATUS_ACTIVE !== $previous_status ) {
			return;
		}
		$member = get_user_by( 'id', $user_id );
		if ( ! $member instanceof \WP_User ) {
			return;
		}
		// remove_member() clears the member's group meta before firing this
		// action, so resolve the group from the id it passes, not from the user.
		$group = GroupAccount::find( $group_id );
		if ( null === $group ) {
			return;
		}
		$owner_status = (string) get_user_meta( $group->owner_id, Subscriber::META_STATUS, true );

		$this->dispatch_member_access(
			$member,
			$group,
			array(
				'member_has_access'     => false,
				'reason'                => 'member_removed',
				'owner_status'          => $owner_status,
				'previous_owner_status' => $owner_status,
				'owner_is_active'       => $this->owner_has_access( (int) $group->owner_id ),
				'source'                => 'group_service',
			)
		);
	}

	/**
	 * Dispatch a group.member_access_changed event for one member.
	 *
	 * @param \WP_User     $member Member the event is about.
	 * @param GroupAccount $group  Group they belong (or belonged) to.
	 * @param array        $args   Reason/access fields for this trigger.
	 */
	private function dispatch_member_access( \WP_User $member, GroupAccount $group, array $args ): void {
		$owner = get_user_by( 'id', $group->owner_id );
		$this->dispatch(
			AnalyticsEventTypes::GROUP_MEMBER_ACCESS_CHANGED,
			array_merge(
				array(
					'user_id'    => (int) $member->ID,
					'email'      => $member->user_email,
					'first_name' => $member->first_name,
					'last_name'  => $member->last_name,
					'level_id'   => (int) $group->level_id,
					'group'      => array(
						'id'          => (int) $group->id,
						'name'        => $group->name,
						'owner_id'    => (int) $group->owner_id,
						'owner_email' => $owner ? $owner->user_email : '',
					),
				),
				$args
			)
		);
	}

	/**
	 * Whether a group owner's subscription currently grants access.
	 *
	 * Delegates to Subscriber::is_active() so status-plus-expiry semantics stay
	 * in one place and the webhook can never disagree with what the
	 * restriction engine actually enforces.
	 *
	 * @param int $owner_id Owner user ID.
	 * @return bool
	 */
	private function owner_has_access( int $owner_id ): bool {
		$owner = get_user_by( 'id', $owner_id );
		if ( ! $owner instanceof \WP_User ) {
			return false;
		}
		return ( new Subscriber( $owner ) )->is_active();
	}

	/**
	 * Fan out transaction event.
	 *
	 * @param int   $user_id User ID.
	 * @param array $transaction Transaction data.
	 */
	public function fan_out_transaction( int $user_id, array $transaction ): void {
		$user  = get_user_by( 'id', $user_id );
		$email = $user ? $user->user_email : '';
		$this->dispatch(
			AnalyticsEventTypes::TRANSACTION_RECORDED,
			array(
				'user_id'     => $user_id,
				'email'       => $email,
				'first_name'  => $user ? $user->first_name : '',
				'last_name'   => $user ? $user->last_name : '',
				'transaction' => $transaction,
			)
		);
	}

	/**
	 * Dispatch event to webhooks.
	 *
	 * @param string $event Event type.
	 * @param array  $payload Event payload.
	 */
	public function dispatch( string $event, array $payload ): void {
		$webhooks = (array) $this->settings->get( 'webhooks', array() );
		if ( empty( $webhooks ) ) {
			return;
		}
		foreach ( $webhooks as $webhook ) {
			$events = (array) ( $webhook['events'] ?? array() );
			if ( ! empty( $events ) && ! in_array( $event, $events, true ) && ! in_array( '*', $events, true ) ) {
				continue;
			}
			$this->send_to( $webhook, $event, $payload );
		}
	}

	/**
	 * Send one payload to one webhook, ignoring its event subscription.
	 *
	 * Split out so a test can be aimed at a single endpoint. Subscription
	 * filtering stays in dispatch(): a test is the admin saying "send this
	 * there", and refusing because the endpoint is not subscribed to that event
	 * would make it useless for the case it is most needed — checking a webhook
	 * works before deciding what it should listen to.
	 *
	 * @param array<string,mixed> $webhook Stored webhook row (url, events, secret).
	 * @param string              $event   Event name.
	 * @param array<string,mixed> $payload Event payload.
	 * @return bool Whether a request was attempted.
	 */
	public function send_to( array $webhook, string $event, array $payload ): bool {
		$url = (string) ( $webhook['url'] ?? '' );
		if ( '' === $url ) {
			return false;
		}
		wp_remote_post(
			$url,
			array(
				'headers'  => array_merge(
					array( 'Content-Type' => 'application/json' ),
					! empty( $webhook['secret'] ) ? array( 'X-PPAccess-Signature' => hash_hmac( 'sha256', wp_json_encode( $payload ), (string) $webhook['secret'] ) ) : array()
				),
				'body'     => wp_json_encode(
					array(
						'event'   => $event,
						'payload' => $payload,
						'sent_at' => time(),
					)
				),
				'timeout'  => 8,
				'blocking' => false,
			)
		);
		return true;
	}
}
