<?php
/**
 * What a CRM is told about one person.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Integrations\Crm;

use PaywallProjectAccess\Integrations\Mailchimp\MailchimpSync;
use PaywallProjectAccess\Integrations\NewsletterGlue\SubscriberFields;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use WP_User;

/**
 * What a CRM is told about one person: name, email, phone, mailing address,
 * level and status, and whether they should be added at all.
 *
 * Tags use the same names as the Mailchimp sync (the level's name plus Paid
 * subscriber, Free subscriber, Payment failed or Lapsed subscriber), so a
 * publisher sees one vocabulary everywhere.
 */
final class CrmContact {

	/**
	 * Constructor.
	 *
	 * @param SubscriberFields $fields Subscriber state reader.
	 * @param LevelRepository  $levels Levels, for tags.
	 */
	public function __construct(
		private readonly SubscriberFields $fields,
		private readonly LevelRepository $levels
	) {}

	/**
	 * Everything about a user a CRM needs.
	 *
	 * @param WP_User $user User.
	 * @return array{email:string,first_name:string,last_name:string,phone:string,address:array<string,string>,level_id:int,status:?string,eligible:bool}
	 */
	public function for_user( WP_User $user ): array {
		$user_id = (int) $user->ID;
		$data    = $this->fields->for_user( $user );
		return array(
			'email'      => (string) $user->user_email,
			'first_name' => trim( (string) get_user_meta( $user_id, 'first_name', true ) ),
			'last_name'  => trim( (string) get_user_meta( $user_id, 'last_name', true ) ),
			'phone'      => trim( (string) get_user_meta( $user_id, '_ppaccess_phone', true ) ),
			'address'    => self::mailing_address( $user_id ),
			'level_id'   => (int) $data['level_id'],
			'status'     => $data['profile']['status'],
			'eligible'   => (bool) $data['eligible'] && null !== $data['profile']['status'],
		);
	}

	/**
	 * The mailing address: shipping when there is one, otherwise billing.
	 * Empty when neither has a street line.
	 *
	 * @param int $user_id User ID.
	 * @return array<string,string> line1, line2, city, state, postal_code, country.
	 */
	public static function mailing_address( int $user_id ): array {
		foreach ( array( '_ppaccess_shipping_address', '_ppaccess_address' ) as $key ) {
			$raw = get_user_meta( $user_id, $key, true );
			if ( ! is_array( $raw ) || '' === trim( (string) ( $raw['line1'] ?? '' ) ) ) {
				continue;
			}
			$address = array();
			foreach ( array( 'line1', 'line2', 'city', 'state', 'postal_code', 'country' ) as $part ) {
				$address[ $part ] = trim( (string) ( $raw[ $part ] ?? '' ) );
			}
			return $address;
		}
		return array();
	}

	/**
	 * Tags to add and to remove: the current level and status on, every
	 * other level and status off.
	 *
	 * @param int         $level_id Current level, or 0.
	 * @param string|null $status   Profile status (see SubscriberFields::profile_status()).
	 * @return array{add:string[],remove:string[]}
	 */
	public function tags( int $level_id, ?string $status ): array {
		$all = array();
		foreach ( $this->levels->all() as $level ) {
			if ( '' !== trim( $level->name ) ) {
				$all[] = trim( $level->name );
			}
		}
		$by_status = MailchimpSync::status_tags();
		$all       = array_merge( $all, array_values( $by_status ) );

		$add     = array();
		$current = $level_id > 0 ? $this->levels->find( $level_id ) : null;
		if ( null !== $current && '' !== trim( $current->name ) ) {
			$add[] = trim( $current->name );
		}
		if ( null !== $status && isset( $by_status[ $status ] ) ) {
			$add[] = $by_status[ $status ];
		}
		$add = array_values( array_unique( $add ) );
		return array(
			'add'    => $add,
			'remove' => array_values( array_diff( array_unique( $all ), $add ) ),
		);
	}

	/**
	 * A short fingerprint of a value, to tell whether it changed since it
	 * was last sent.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	public static function fingerprint( $value ): string {
		return md5( (string) wp_json_encode( $value ) );
	}
}
