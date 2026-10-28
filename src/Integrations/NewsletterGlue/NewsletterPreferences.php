<?php
/**
 * A reader's own newsletter choices, for the My Account page.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Integrations\NewsletterGlue;

use PaywallProjectAccess\Support\Settings;
use WP_Error;
use WP_User;

/**
 * A reader's own newsletter choices, for the My Account page.
 *
 * Unlike the sync, this does change subscribe/unsubscribe state, because
 * here the reader is the one asking. It is still scoped tightly:
 *
 * - Only lists the site admin chose to offer, and only topics a Newsletter
 *   Glue admin made reader-manageable, can be changed.
 * - The reader is identified by the account they are logged in to, and can
 *   only change the subscriber linked to that account (see SubscriberLinks)
 *   or, failing that, the one with the account's email.
 * - Joining a list they have never been on goes through Newsletter Glue's
 *   normal signup, so a confirmed opt-in list still asks them to confirm.
 * - A bounced or spam-flagged address is reported, not resubscribed.
 */
final class NewsletterPreferences {

	/**
	 * Cache key for list names, which are a Newsletter Glue round trip to fetch.
	 *
	 * @var string
	 */
	private const LIST_NAMES_TRANSIENT = 'ppaccess_ngesp_list_names';

	/**
	 * Constructor.
	 *
	 * @param NewsletterGlueClient $client   Newsletter Glue client.
	 * @param Settings             $settings Plugin settings.
	 */
	public function __construct(
		private readonly NewsletterGlueClient $client,
		private readonly Settings $settings
	) {}

	/**
	 * Whether there is anything to show on My Account.
	 *
	 * @return bool
	 */
	public function enabled(): bool {
		return 1 === (int) $this->settings->get( 'newsletter_glue_enabled', 0 ) && array() !== $this->offered_list_ids();
	}

	/**
	 * IDs of the lists the admin offers on My Account, in their order.
	 *
	 * @return string[]
	 */
	public function offered_list_ids(): array {
		return array_values( array_filter( array_map( 'strval', (array) $this->settings->get( 'newsletter_glue_account_lists', array() ) ) ) );
	}

	/**
	 * A user's current choices on every offered list.
	 *
	 * @param WP_User $user User.
	 * @return array<int,array<string,mixed>>|WP_Error
	 */
	public function for_user( WP_User $user ) {
		if ( ! $this->client->available() ) {
			return $this->unavailable();
		}
		$out = array();
		foreach ( $this->offered_list_ids() as $list_id ) {
			$state = $this->list_state( $user, $list_id );
			if ( $state instanceof WP_Error ) {
				return $state;
			}
			$out[] = $state;
		}
		return $out;
	}

	/**
	 * Apply a change to one list, and return that list's new state.
	 *
	 * @param WP_User         $user       User.
	 * @param string          $list_id    List ID.
	 * @param bool            $subscribed Whether they want this newsletter.
	 * @param array<int,bool> $topics     Segment ID => wanted, for the topics they changed.
	 * @return array<string,mixed>|WP_Error
	 */
	public function update( WP_User $user, string $list_id, bool $subscribed, array $topics = array() ) {
		if ( ! in_array( $list_id, $this->offered_list_ids(), true ) ) {
			return new WP_Error( 'ppaccess_ngesp_list_not_offered', __( 'That newsletter is not available.', 'paywallproject' ), array( 'status' => 400 ) );
		}
		if ( ! $this->client->available() ) {
			return $this->unavailable();
		}

		$email = (string) $user->user_email;
		$found = $this->find( $user, $list_id );
		if ( $found instanceof WP_Error ) {
			return $found;
		}

		$notice = '';
		if ( $subscribed ) {
			if ( null === $found ) {
				$result = $this->client->subscribe( $list_id, $email, $this->name( $user ) );
				if ( true === $result ) {
					SubscriberLinks::remember( $user->ID, $list_id, $email );
				}
				$notice = __( 'Subscribed. If this newsletter asks you to confirm, check your inbox for an email from us.', 'paywallproject' );
			} elseif ( $found['blocked'] ) {
				return new WP_Error( 'ppaccess_ngesp_blocked', __( 'We can\'t send email to this address right now because earlier messages bounced or were marked as spam. Please contact us to fix it.', 'paywallproject' ), array( 'status' => 409 ) );
			} elseif ( $found['unsubscribed'] ) {
				$result = $this->client->set_list_status( $list_id, $found['id'], 'resubscribe' );
			}
		} elseif ( null !== $found && ! $found['unsubscribed'] ) {
			$result = $this->client->set_list_status( $list_id, $found['id'], 'unsubscribe' );
		}
		if ( isset( $result ) && $result instanceof WP_Error ) {
			return $result;
		}
		if ( null !== $found ) {
			SubscriberLinks::remember( $user->ID, $list_id, $found['email'] );
		}

		// Topics only mean something while subscribed to the list they belong to.
		if ( $subscribed && null !== $found && array() !== $topics ) {
			$manageable = array();
			foreach ( $this->client->manageable_segments( $list_id ) as $segment ) {
				$manageable[ $segment['segment_id'] ] = $segment;
			}
			foreach ( $topics as $segment_id => $wanted ) {
				if ( ! isset( $manageable[ (int) $segment_id ] ) ) {
					continue; // Not reader-manageable: ignore rather than trust the browser.
				}
				$set = $this->client->set_segment_preference( $list_id, $found['id'], (int) $segment_id, $manageable[ (int) $segment_id ]['field_name'], (bool) $wanted );
				if ( $set instanceof WP_Error ) {
					return $set;
				}
			}
		}

		$state = $this->list_state( $user, $list_id, $topics );
		if ( ! $state instanceof WP_Error ) {
			$state['notice'] = $notice;
		}
		return $state;
	}

	/**
	 * Move the account's subscribers on every linked list to its current
	 * email, after the email changed.
	 *
	 * A list that cannot be moved keeps its old link, so find() still reaches
	 * the subscriber through the old address and the reader keeps control.
	 *
	 * @param WP_User $user User, with their new email.
	 * @return void
	 */
	public function follow_email_change( WP_User $user ): void {
		$email = (string) $user->user_email;
		$links = SubscriberLinks::all( $user->ID );
		if ( array() === $links || ! is_email( $email ) || ! $this->client->available() ) {
			return;
		}
		foreach ( $links as $list_id => $linked ) {
			$list_id = (string) $list_id;
			if ( 0 === strcasecmp( $linked, $email ) ) {
				continue;
			}
			$found = $this->client->find_subscriber( $list_id, $linked );
			if ( ! is_array( $found ) ) {
				continue;
			}
			if ( true === $this->client->update_subscriber( $list_id, $found['id'], array( 'email' => $email ) ) ) {
				SubscriberLinks::remember( $user->ID, $list_id, $email );
			}
		}
	}

	/**
	 * Find a user's subscriber on a list: by the address linked to their
	 * account first, then by their current email.
	 *
	 * @param WP_User $user    User.
	 * @param string  $list_id List ID.
	 * @return array{id:int,email:string,unsubscribed:bool,blocked:bool}|null|WP_Error
	 */
	private function find( WP_User $user, string $list_id ) {
		$email  = (string) $user->user_email;
		$linked = SubscriberLinks::email( $user->ID, $list_id );
		if ( '' !== $linked && 0 !== strcasecmp( $linked, $email ) ) {
			$found = $this->client->find_subscriber( $list_id, $linked );
			if ( null !== $found ) {
				return $found;
			}
		}
		return $this->client->find_subscriber( $list_id, $email );
	}

	/**
	 * One list's state for a user.
	 *
	 * Topic membership is read from Newsletter Glue's segment cache, which can
	 * trail a change just made. Topics the caller just set are reported as set,
	 * so the checkbox the reader clicked does not appear to undo itself.
	 *
	 * @param WP_User         $user    User.
	 * @param string          $list_id List ID.
	 * @param array<int,bool> $just_set Segment ID => value just written.
	 * @return array<string,mixed>|WP_Error
	 */
	private function list_state( WP_User $user, string $list_id, array $just_set = array() ) {
		$found = $this->find( $user, $list_id );
		if ( $found instanceof WP_Error ) {
			return $found;
		}
		$subscribed = null !== $found && ! $found['unsubscribed'];

		$topics     = array();
		$manageable = $this->client->manageable_segments( $list_id );
		if ( array() !== $manageable ) {
			$member_of = array();
			if ( $subscribed ) {
				$ids = $this->client->segment_ids_for( $list_id, $found['id'] );
				if ( $ids instanceof WP_Error ) {
					return $ids;
				}
				$member_of = $ids;
			}
			foreach ( $manageable as $segment ) {
				$id       = $segment['segment_id'];
				$topics[] = array(
					'id'         => $id,
					'name'       => '' !== $segment['name'] ? $segment['name'] : sprintf(
						/* translators: %d: segment ID. */
						__( 'Topic %d', 'paywallproject' ),
						$id
					),
					'subscribed' => $subscribed && ( array_key_exists( $id, $just_set ) ? (bool) $just_set[ $id ] : in_array( $id, $member_of, true ) ),
				);
			}
		}

		return array(
			'id'          => $list_id,
			'name'        => $this->list_name( $list_id ),
			'description' => $this->description( $list_id ),
			'subscribed'  => $subscribed,
			'blocked'     => null !== $found && $found['blocked'],
			'topics'      => $topics,
		);
	}

	/**
	 * A list's display name, cached briefly.
	 *
	 * @param string $list_id List ID.
	 * @return string
	 */
	private function list_name( string $list_id ): string {
		$names = get_transient( self::LIST_NAMES_TRANSIENT );
		if ( ! is_array( $names ) ) {
			$names = $this->client->lists();
			set_transient( self::LIST_NAMES_TRANSIENT, $names, 10 * MINUTE_IN_SECONDS );
		}
		return isset( $names[ $list_id ] ) ? (string) $names[ $list_id ] : __( 'Newsletter', 'paywallproject' );
	}

	/**
	 * The admin's description for a list, or ''.
	 *
	 * @param string $list_id List ID.
	 * @return string
	 */
	private function description( string $list_id ): string {
		$descriptions = (array) $this->settings->get( 'newsletter_glue_account_descriptions', array() );
		return isset( $descriptions[ $list_id ] ) ? (string) $descriptions[ $list_id ] : '';
	}

	/**
	 * The user's full name from their profile, or '' when they gave none.
	 *
	 * @param WP_User $user User.
	 * @return string
	 */
	private function name( WP_User $user ): string {
		return trim( (string) get_user_meta( $user->ID, 'first_name', true ) . ' ' . (string) get_user_meta( $user->ID, 'last_name', true ) );
	}

	/**
	 * Error for when Newsletter Glue is not connected.
	 *
	 * @return WP_Error
	 */
	private function unavailable(): WP_Error {
		return new WP_Error( 'ppaccess_ngesp_unavailable', __( 'Newsletter preferences are unavailable right now. Please try again later.', 'paywallproject' ), array( 'status' => 503 ) );
	}
}
