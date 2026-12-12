<?php
/**
 * Mirror PaywallProject subscribers and payments into Givebutter.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Integrations\Givebutter;

use PaywallProjectAccess\Integrations\Crm\AbstractCrmSync;
use PaywallProjectAccess\Integrations\Crm\CrmContact;
use PaywallProjectAccess\Integrations\Crm\CrmResult;
use WP_Error;

/**
 * Mirror PaywallProject subscribers into Givebutter contacts, and their
 * payments into Givebutter transactions.
 *
 * Contacts get their name, email, phone and mailing address, and tags for
 * their level and status. Email, text and mail opt-ins are never set, so
 * Givebutter's own consent stays as the contact left it. Payments are
 * recorded as outside payments (Givebutter doesn't charge them again),
 * optionally against a campaign and fund.
 */
final class GivebutterSync extends AbstractCrmSync {

	public const ID = 'givebutter';

	/**
	 * Short identifier.
	 *
	 * @return string
	 */
	public function id(): string {
		return self::ID;
	}

	/**
	 * Name shown to administrators.
	 *
	 * @return string
	 */
	public function label(): string {
		return 'Givebutter';
	}

	/**
	 * Client for the saved API key.
	 *
	 * @return GivebutterClient
	 */
	public function client(): GivebutterClient {
		return null !== $this->client ? ( $this->client )( $this->api_key() ) : new GivebutterClient( $this->api_key() );
	}

	/**
	 * Write one person.
	 *
	 * @param int                 $user_id   User ID.
	 * @param array<string,mixed> $person    From CrmContact::for_user().
	 * @param string              $remote_id Contact ID from an earlier sync, or ''.
	 * @return array{0:array{outcome:string,message:string,retry:bool},1:string}
	 */
	protected function write_contact( int $user_id, array $person, string $remote_id ): array {
		$client  = $this->client();
		$details = CrmContact::fingerprint( array( $person['phone'], $person['address'] ) );
		$outcome = CrmResult::UPDATED;

		if ( '' !== $remote_id ) {
			$fields = array_filter(
				array(
					'first_name' => $person['first_name'],
					'last_name'  => $person['last_name'],
				),
				static fn( string $value ): bool => '' !== $value
			);
			$synced = (string) get_user_meta( $user_id, $this->meta_key( 'email' ), true );
			if ( 0 !== strcasecmp( $synced, $person['email'] ) ) {
				$fields['emails'] = self::email( $person['email'] );
			}
			// Phone and address are only sent when they change, so a sync
			// doesn't pile up copies of the same address on the contact.
			if ( get_user_meta( $user_id, $this->meta_key( 'details' ), true ) !== $details ) {
				$fields += self::phone_and_address( $person );
			}
			$updated = array() === $fields ? array() : $client->update_contact( (int) $remote_id, $fields );
			// Deleted in Givebutter: find or create them again below.
			if ( $updated instanceof WP_Error && 404 === CrmResult::status_of( $updated ) ) {
				$remote_id = '';
			} elseif ( $updated instanceof WP_Error ) {
				return array( CrmResult::failure( $updated ), '' );
			}
		}

		if ( '' === $remote_id ) {
			$found = $client->find_contact( $person['email'] );
			if ( $found instanceof WP_Error ) {
				return array( CrmResult::failure( $found ), '' );
			}
			if ( $found > 0 ) {
				$remote_id = (string) $found;
			} else {
				$created = $client->create_contact(
					array_filter(
						array(
							'first_name'    => $person['first_name'],
							'last_name'     => $person['last_name'],
							// Without primary_email Givebutter demands a name.
							'primary_email' => $person['email'],
							'emails'        => self::email( $person['email'] ),
						)
					) + self::phone_and_address( $person )
				);
				if ( $created instanceof WP_Error ) {
					return array( CrmResult::failure( $created ), '' );
				}
				$remote_id = (string) (int) ( $created['id'] ?? $created['data']['id'] ?? 0 );
				if ( '0' === $remote_id ) {
					return array( CrmResult::make( CrmResult::FAILED, 'Givebutter returned no contact ID', true ), '' );
				}
				$outcome = CrmResult::ADDED;
			}
		}
		update_user_meta( $user_id, $this->meta_key( 'details' ), $details );

		if ( $this->syncs_tags() ) {
			$tags = $this->contacts->tags( (int) $person['level_id'], $person['status'] );
			if ( array() !== $tags['add'] ) {
				$added = $client->add_tags( (int) $remote_id, $tags['add'] );
				if ( $added instanceof WP_Error ) {
					return array( CrmResult::failure( $added ), $remote_id );
				}
			}
			if ( array() !== $tags['remove'] ) {
				$removed = $client->remove_tags( (int) $remote_id, $tags['remove'] );
				if ( $removed instanceof WP_Error ) {
					return array( CrmResult::failure( $removed ), $remote_id );
				}
			}
		}

		return array( CrmResult::make( $outcome ), $remote_id );
	}

	/**
	 * Record one payment as a Givebutter transaction.
	 *
	 * @param string              $remote_id   Payer's contact ID.
	 * @param array<string,mixed> $transaction Transaction row.
	 * @return array{outcome:string,message:string,retry:bool}
	 */
	protected function write_payment( string $remote_id, array $transaction ): array {
		$fields = array(
			'contact_id'     => (int) $remote_id,
			'amount'         => number_format( (float) $transaction['amount'], 2, '.', '' ),
			'method'         => in_array( (string) ( $transaction['gateway'] ?? '' ), array( 'stripe', 'authorizenet' ), true ) ? 'card' : 'other',
			'transacted_at'  => gmdate( 'Y-m-d\TH:i:s\Z', self::paid_at( $transaction ) ),
			'external_id'    => self::external_payment_id( $transaction ),
			'external_label' => html_entity_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES, 'UTF-8' ),
			'internal_note'  => $this->payment_note( $transaction ),
		);
		foreach ( array( 'campaign_code', 'fund_code' ) as $key ) {
			$value = trim( (string) $this->settings->get( self::ID . '_' . $key, '' ) );
			if ( '' !== $value ) {
				$fields[ $key ] = $value;
			}
		}
		$created = $this->client()->create_transaction( array_filter( $fields, static fn( $value ): bool => '' !== $value ) );
		return $created instanceof WP_Error ? CrmResult::failure( $created ) : CrmResult::make( CrmResult::ADDED );
	}

	/**
	 * The email field. Givebutter wants each email as an object.
	 *
	 * @param string $email Email address.
	 * @return array<int,array<string,mixed>>
	 */
	private static function email( string $email ): array {
		return array(
			array(
				'value'      => $email,
				'type'       => 'personal',
				'is_primary' => true,
			),
		);
	}

	/**
	 * Phone and mailing address fields, when there are any.
	 *
	 * @param array<string,mixed> $person From CrmContact::for_user().
	 * @return array<string,mixed>
	 */
	private static function phone_and_address( array $person ): array {
		$fields = array();
		if ( '' !== $person['phone'] ) {
			$fields['phones'] = array(
				array(
					'value'      => $person['phone'],
					'type'       => 'mobile',
					'is_primary' => true,
				),
			);
		}
		$address = (array) $person['address'];
		if ( array() !== $address ) {
			$row = array_filter(
				array(
					'address_1' => $address['line1'],
					'address_2' => $address['line2'],
					'city'      => $address['city'],
					'state'     => $address['state'],
					'zipcode'   => $address['postal_code'],
					'country'   => $address['country'],
				)
			);
			$row['is_primary']   = true;
			$fields['addresses'] = array( $row );
		}
		return $fields;
	}
}
