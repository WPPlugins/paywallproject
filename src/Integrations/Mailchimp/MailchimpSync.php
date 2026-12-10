<?php
/**
 * Mirror one PaywallProject subscriber into a Mailchimp audience.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Integrations\Mailchimp;

use PaywallProjectAccess\Integrations\NewsletterGlue\SubscriberFields;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Support\Settings;
use WP_Error;
use WP_User;

/**
 * Mirror one PaywallProject subscriber into a Mailchimp audience.
 *
 * Reads the subscriber's state when it runs, so a burst of changes becomes
 * one write of where they ended up.
 *
 * Rules that keep it from overriding a reader's choices:
 *
 * - It never sets a member's subscribe status. New members are added as
 *   subscribed (or pending, with double opt-in), and anyone who
 *   unsubscribed in Mailchimp stays unsubscribed.
 * - It never removes anyone. When a subscription lapses, the member's
 *   tags change instead, so the publisher decides who gets what.
 * - A level change, lapse or new email still reaches someone it added
 *   earlier, even if their new level is not one of the synced levels.
 */
final class MailchimpSync {

	public const ADDED   = 'added';
	public const UPDATED = 'updated';
	public const SKIPPED = 'skipped';
	public const FAILED  = 'failed';

	/**
	 * User meta: the email this site last wrote to Mailchimp for the user.
	 */
	public const EMAIL_META = 'ppaccess_mailchimp_email';

	/**
	 * Constructor.
	 *
	 * @param Settings         $settings Plugin settings.
	 * @param SubscriberFields $fields   Subscriber state reader.
	 * @param LevelRepository  $levels   Levels, for level tags.
	 * @param \Closure|null    $client   Builds a MailchimpClient from an API key; for tests.
	 */
	public function __construct(
		private readonly Settings $settings,
		private readonly SubscriberFields $fields,
		private readonly LevelRepository $levels,
		private readonly ?\Closure $client = null
	) {}

	/**
	 * Client for the saved API key.
	 *
	 * @return MailchimpClient
	 */
	public function client(): MailchimpClient {
		$key = trim( (string) $this->settings->get( 'mailchimp_api_key', '' ) );
		return null !== $this->client ? ( $this->client )( $key ) : new MailchimpClient( $key );
	}

	/**
	 * Whether there is enough configured to sync anyone.
	 *
	 * @return bool
	 */
	public function configured(): bool {
		return '' !== trim( (string) $this->settings->get( 'mailchimp_api_key', '' ) ) && '' !== $this->list_id();
	}

	/**
	 * The audience subscribers are synced to.
	 *
	 * @return string
	 */
	public function list_id(): string {
		return trim( (string) $this->settings->get( 'mailchimp_list_id', '' ) );
	}

	/**
	 * The status tag for a subscriber state, as shown in Mailchimp.
	 *
	 * @return array<string,string> Profile status => tag.
	 */
	public static function status_tags(): array {
		return array(
			'active'   => __( 'Paid subscriber', 'paywallproject' ),
			'free'     => __( 'Free subscriber', 'paywallproject' ),
			'failed'   => __( 'Payment failed', 'paywallproject' ),
			'canceled' => __( 'Lapsed subscriber', 'paywallproject' ),
			'expired'  => __( 'Lapsed subscriber', 'paywallproject' ),
		);
	}

	/**
	 * Sync one user.
	 *
	 * @param int $user_id User ID.
	 * @return array{outcome:string,message:string,retry:bool}
	 */
	public function sync( int $user_id ): array {
		if ( ! $this->configured() ) {
			return self::result( self::SKIPPED, 'not configured' );
		}
		$user = get_user_by( 'id', $user_id );
		if ( ! $user instanceof WP_User || ! is_email( (string) $user->user_email ) ) {
			return self::result( self::SKIPPED, 'no user or email' );
		}

		$data   = $this->fields->for_user( $user );
		$email  = (string) $user->user_email;
		$synced = (string) get_user_meta( $user_id, self::EMAIL_META, true );
		if ( '' === $synced && ( ! $data['eligible'] || null === $data['profile']['status'] || ! $this->level_is_synced( (int) $data['level_id'] ) ) ) {
			return self::result( self::SKIPPED, 'not a synced subscriber' );
		}

		$list   = $this->list_id();
		$client = $this->client();

		// Follow an email change to the member already on the audience, so
		// they keep their history and subscribe status.
		if ( '' !== $synced && 0 !== strcasecmp( $synced, $email ) ) {
			$moved = $client->change_email( $list, $synced, $email );
			// 404: they're no longer under the old address; 400: the new one
			// is already a member. Either way, carry on with the new address.
			if ( is_wp_error( $moved ) && ! in_array( self::status_of( $moved ), array( 400, 404 ), true ) ) {
				return self::failure( $moved );
			}
		}

		$merge  = array_filter(
			array(
				'FNAME' => (string) get_user_meta( $user_id, 'first_name', true ),
				'LNAME' => (string) get_user_meta( $user_id, 'last_name', true ),
			),
			static fn( string $value ): bool => '' !== $value
		);
		$status = 1 === (int) $this->settings->get( 'mailchimp_double_optin', 0 ) ? 'pending' : 'subscribed';
		$member = $client->upsert_member( $list, $email, $status, $merge );
		// An audience whose FNAME/LNAME fields were deleted refuses them; the
		// address matters more than the name.
		if ( is_wp_error( $member ) && 400 === self::status_of( $member ) && array() !== $merge ) {
			$member = $client->upsert_member( $list, $email, $status, array() );
		}
		if ( is_wp_error( $member ) ) {
			return self::failure( $member );
		}

		if ( 1 === (int) $this->settings->get( 'mailchimp_tags', 1 ) ) {
			$tagged = $client->set_tags( $list, $email, $this->tags( (int) $data['level_id'], $data['profile']['status'] ) );
			if ( is_wp_error( $tagged ) ) {
				return self::failure( $tagged );
			}
		}

		update_user_meta( $user_id, self::EMAIL_META, $email );
		return self::result( '' === $synced ? self::ADDED : self::UPDATED );
	}

	/**
	 * Whether a level is one the publisher chose to sync. None chosen means all.
	 *
	 * @param int $level_id Level ID.
	 * @return bool
	 */
	public function level_is_synced( int $level_id ): bool {
		$chosen = array_map( 'intval', (array) $this->settings->get( 'mailchimp_levels', array() ) );
		return array() === $chosen || in_array( $level_id, $chosen, true );
	}

	/**
	 * Tags to add and remove: the current level and status on, every other
	 * level and status this sync writes off.
	 *
	 * @param int         $level_id Current level, or 0.
	 * @param string|null $status   Profile status (see SubscriberFields::profile_status()).
	 * @return array<string,bool>
	 */
	public function tags( int $level_id, ?string $status ): array {
		$tags = array();
		foreach ( $this->levels->all() as $level ) {
			if ( '' !== trim( $level->name ) ) {
				$tags[ $level->name ] = false;
			}
		}
		$current = $level_id > 0 ? $this->levels->find( $level_id ) : null;
		if ( null !== $current && '' !== trim( $current->name ) ) {
			$tags[ $current->name ] = true;
		}
		$by_status = self::status_tags();
		foreach ( $by_status as $tag ) {
			$tags[ $tag ] = false;
		}
		if ( null !== $status && isset( $by_status[ $status ] ) ) {
			$tags[ $by_status[ $status ] ] = true;
		}
		return $tags;
	}

	/**
	 * The HTTP status on a client error, or 0.
	 *
	 * @param WP_Error $error Error.
	 * @return int
	 */
	private static function status_of( WP_Error $error ): int {
		$data = $error->get_error_data();
		return is_array( $data ) ? (int) ( $data['status'] ?? 0 ) : 0;
	}

	/**
	 * A failed result, retried only when waiting might help.
	 *
	 * @param WP_Error $error Error.
	 * @return array{outcome:string,message:string,retry:bool}
	 */
	private static function failure( WP_Error $error ): array {
		$status = self::status_of( $error );
		return self::result( self::FAILED, $error->get_error_message(), 0 === $status || 429 === $status || $status >= 500 );
	}

	/**
	 * Build a result.
	 *
	 * @param string $outcome Outcome.
	 * @param string $message Message.
	 * @param bool   $retry   Whether a retry might succeed.
	 * @return array{outcome:string,message:string,retry:bool}
	 */
	private static function result( string $outcome, string $message = '', bool $retry = false ): array {
		return array(
			'outcome' => $outcome,
			'message' => $message,
			'retry'   => $retry,
		);
	}
}
