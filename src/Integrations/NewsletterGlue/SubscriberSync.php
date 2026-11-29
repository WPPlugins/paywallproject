<?php
/**
 * Mirror one PaywallProject subscriber into Newsletter Glue.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Integrations\NewsletterGlue;

use PaywallProjectAccess\Support\Settings;
use WP_Error;
use WP_User;

/**
 * Mirror one PaywallProject subscriber into Newsletter Glue.
 *
 * Reads the subscriber's state at the moment it runs rather than trusting
 * whatever event queued it, so a burst of changes (level, then status,
 * then expiry) collapses into one write of where they ended up.
 *
 * Two rules keep it from overriding a reader's choices:
 *
 * - It never changes subscribe/unsubscribe state. Someone who unsubscribed
 *   in Newsletter Glue stays unsubscribed; only their fields are updated.
 * - It never re-adds someone it has synced to this list before who is no
 *   longer on it. That means a person or an admin removed them in
 *   Newsletter Glue, and putting them back would undo that. Having been on
 *   a different list says nothing either way (see SubscriberLinks).
 */
final class SubscriberSync {

	public const ADDED   = 'added';
	public const UPDATED = 'updated';
	public const SKIPPED = 'skipped';
	public const FAILED  = 'failed';

	/**
	 * User meta: the email last written to a Newsletter Glue ESP profile, to follow a change.
	 */
	public const PROFILE_EMAIL_META = 'ppaccess_ng_profile_email';

	/**
	 * Constructor.
	 *
	 * @param NewsletterGlueClient $client   Newsletter Glue client.
	 * @param SubscriberFields     $fields   Field builder.
	 * @param Settings             $settings Plugin settings.
	 * @param \Closure|null        $profiles Profile writer, for tests. Null uses Newsletter
	 *                                       Glue ESP's when the site has it.
	 */
	public function __construct(
		private readonly NewsletterGlueClient $client,
		private readonly SubscriberFields $fields,
		private readonly Settings $settings,
		private readonly ?\Closure $profiles = null
	) {}

	/**
	 * Newsletter Glue ESP's profile writer, when the site uses it: a function that takes an
	 * email and a profile (status, plan, name, fields) and returns a subscriber ID or WP_Error.
	 * Null when Newsletter Glue keeps subscribers somewhere else (the custom-field sync below).
	 *
	 * @return callable|null
	 */
	private function profile_writer(): ?callable {
		if ( null !== $this->profiles ) {
			return $this->profiles;
		}
		if ( function_exists( 'newsletterglue_esp_has_profiles' ) && function_exists( 'newsletterglue_esp_update_profile' ) && \newsletterglue_esp_has_profiles() ) {
			return 'newsletterglue_esp_update_profile';
		}
		return null;
	}

	/**
	 * The list subscribers are synced to, or '' when none is chosen.
	 *
	 * @return string
	 */
	public function list_id(): string {
		return (string) $this->settings->get( 'newsletter_glue_list_id', '' );
	}

	/**
	 * Sync one user.
	 *
	 * @param int $user_id User ID.
	 * @return array{outcome:string,retry:bool,message:string}
	 */
	public function sync( int $user_id ): array {
		$writer = $this->profile_writer();
		if ( null !== $writer ) {
			return $this->sync_profile( $user_id, $writer );
		}

		$list_id = $this->list_id();
		if ( '' === $list_id ) {
			return self::result( self::SKIPPED, 'no_list' );
		}
		if ( ! $this->client->available() ) {
			return self::result( self::SKIPPED, 'newsletter_glue_unavailable' );
		}

		$user = get_user_by( 'id', $user_id );
		if ( ! $user instanceof WP_User || ! is_email( $user->user_email ) ) {
			return self::result( self::SKIPPED, 'no_user' );
		}

		$email        = (string) $user->user_email;
		$synced_email = SubscriberLinks::email( $user_id, $list_id );
		$data         = $this->fields->for_user( $user );

		$found = $this->find( $list_id, $synced_email, $email );
		if ( $found instanceof WP_Error ) {
			return self::result( self::FAILED, $found->get_error_message(), true );
		}

		if ( null === $found ) {
			if ( '' !== $synced_email ) {
				return self::result( self::SKIPPED, 'removed_in_newsletter_glue' );
			}
			if ( ! $data['eligible'] ) {
				return self::result( self::SKIPPED, 'not_a_subscriber_yet' );
			}
			$added = $this->client->add_subscriber( $list_id, $email, $this->name( $user_id ), $data['fields'] );
			if ( $added instanceof WP_Error ) {
				return self::result( self::FAILED, $added->get_error_message(), true );
			}
			SubscriberLinks::remember( $user_id, $list_id, $email );
			return self::result( self::ADDED );
		}

		$args = array( 'custom_fields' => $data['fields'] );
		$name = $this->name( $user_id );
		if ( '' !== $name ) {
			$args['name'] = $name;
		}
		if ( 0 !== strcasecmp( $found['email'], $email ) ) {
			$args['email'] = $email;
		}

		$updated = $this->client->update_subscriber( $list_id, $found['id'], $args );
		if ( $updated instanceof WP_Error ) {
			return self::result( self::FAILED, $updated->get_error_message(), true );
		}
		SubscriberLinks::remember( $user_id, $list_id, $email );
		return self::result( self::UPDATED );
	}

	/**
	 * Newsletter Glue ESP: write the reader's profile (status, plan, expiry, name). Newsletter
	 * Glue decides what follows: paying members join paid-only newsletters and leave them when
	 * they stop paying. A reader's own unsubscribes are never touched, and no list is needed.
	 *
	 * @param int      $user_id User ID.
	 * @param callable $writer  Profile writer.
	 * @return array{outcome:string,retry:bool,message:string}
	 */
	private function sync_profile( int $user_id, callable $writer ): array {
		$user = get_user_by( 'id', $user_id );
		if ( ! $user instanceof WP_User || ! is_email( $user->user_email ) ) {
			return self::result( self::SKIPPED, 'no_user' );
		}

		$data = $this->fields->for_user( $user );
		if ( ! $data['eligible'] || null === $data['profile']['status'] ) {
			return self::result( self::SKIPPED, 'not_a_subscriber_yet' );
		}

		$email    = (string) $user->user_email;
		$previous = (string) get_user_meta( $user_id, self::PROFILE_EMAIL_META, true );

		$result = $writer(
			$email,
			array(
				'status'         => $data['profile']['status'],
				'plan'           => $data['profile']['plan'],
				'first_name'     => (string) get_user_meta( $user_id, 'first_name', true ),
				'last_name'      => (string) get_user_meta( $user_id, 'last_name', true ),
				'fields'         => array( 'expires' => $data['profile']['expires'] ),
				'source'         => 'paywallproject',
				'previous_email' => '' !== $previous && 0 !== strcasecmp( $previous, $email ) ? $previous : '',
			)
		);

		if ( $result instanceof WP_Error ) {
			return self::result( self::FAILED, $result->get_error_message(), true );
		}

		update_user_meta( $user_id, self::PROFILE_EMAIL_META, $email );

		return self::result( '' === $previous ? self::ADDED : self::UPDATED );
	}

	/**
	 * Find the subscriber, by the email last synced first and then by their
	 * current one. The second lookup covers both someone who changed their
	 * email here and someone who joined the list through a Newsletter Glue
	 * form before ever subscribing.
	 *
	 * @param string $list_id      List ID.
	 * @param string $synced_email Email last written, or ''.
	 * @param string $email        Current email.
	 * @return array{id:int,email:string,unsubscribed:bool}|null|WP_Error
	 */
	private function find( string $list_id, string $synced_email, string $email ) {
		if ( '' !== $synced_email && 0 !== strcasecmp( $synced_email, $email ) ) {
			$found = $this->client->find_subscriber( $list_id, $synced_email );
			if ( null !== $found ) {
				return $found;
			}
		}
		return $this->client->find_subscriber( $list_id, $email );
	}

	/**
	 * The user's full name from their profile, or '' when they gave none.
	 *
	 * @param int $user_id User ID.
	 * @return string
	 */
	private function name( int $user_id ): string {
		return trim( (string) get_user_meta( $user_id, 'first_name', true ) . ' ' . (string) get_user_meta( $user_id, 'last_name', true ) );
	}

	/**
	 * Build a result.
	 *
	 * @param string $outcome One of the outcome constants.
	 * @param string $message Reason or error message.
	 * @param bool   $retry   Whether trying again later could succeed.
	 * @return array{outcome:string,retry:bool,message:string}
	 */
	private static function result( string $outcome, string $message = '', bool $retry = false ): array {
		return array(
			'outcome' => $outcome,
			'retry'   => $retry,
			'message' => $message,
		);
	}
}
