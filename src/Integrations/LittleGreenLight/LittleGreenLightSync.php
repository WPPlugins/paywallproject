<?php
/**
 * Mirror PaywallProject subscribers and payments into Little Green Light.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Integrations\LittleGreenLight;

use PaywallProjectAccess\Integrations\Crm\AbstractCrmSync;
use PaywallProjectAccess\Integrations\Crm\CrmContact;
use PaywallProjectAccess\Integrations\Crm\CrmResult;
use WP_Error;

/**
 * Mirror PaywallProject subscribers into Little Green Light constituents,
 * and their payments into gifts.
 *
 * Constituents get their name, email and mailing address, and LGL groups
 * for their level and status (groups are created when missing). Gifts carry
 * the gift type, category, payment type, campaign, fund and appeal chosen
 * in settings, and our reference as the external gift ID, which is checked
 * before each gift so none is recorded twice.
 */
final class LittleGreenLightSync extends AbstractCrmSync {

	public const ID = 'lgl';

	/**
	 * Gift settings, by LGL field. Each holds a name from the account's list.
	 *
	 * @var array<string,string>
	 */
	public const GIFT_FIELDS = array(
		'gift_type_name'     => 'lgl_gift_type',
		'gift_category_name' => 'lgl_gift_category',
		'payment_type_name'  => 'lgl_payment_type',
		'campaign_name'      => 'lgl_campaign',
		'fund_name'          => 'lgl_fund',
		'appeal_name'        => 'lgl_appeal',
	);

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
		return 'Little Green Light';
	}

	/**
	 * Client for the saved API key.
	 *
	 * @return LittleGreenLightClient
	 */
	public function client(): LittleGreenLightClient {
		return null !== $this->client ? ( $this->client )( $this->api_key() ) : new LittleGreenLightClient( $this->api_key() );
	}

	/**
	 * Write one person.
	 *
	 * @param int                 $user_id   User ID.
	 * @param array<string,mixed> $person    From CrmContact::for_user().
	 * @param string              $remote_id Constituent ID from an earlier sync, or ''.
	 * @return array{0:array{outcome:string,message:string,retry:bool},1:string}
	 */
	protected function write_contact( int $user_id, array $person, string $remote_id ): array {
		$client  = $this->client();
		$details = CrmContact::fingerprint( $person['address'] );
		$outcome = CrmResult::UPDATED;
		$names   = self::names( $person );

		if ( '' !== $remote_id ) {
			$fields = $names;
			if ( get_user_meta( $user_id, $this->meta_key( 'details' ), true ) !== $details ) {
				$fields += self::address( $person );
			}
			$updated = $client->update_constituent( (int) $remote_id, $fields );
			if ( $updated instanceof WP_Error && 404 === CrmResult::status_of( $updated ) ) {
				$remote_id = '';
			} elseif ( $updated instanceof WP_Error ) {
				return array( CrmResult::failure( $updated ), '' );
			} elseif ( 0 !== strcasecmp( (string) get_user_meta( $user_id, $this->meta_key( 'email' ), true ), $person['email'] ) ) {
				$moved = $client->add_email( (int) $remote_id, $person['email'] );
				if ( $moved instanceof WP_Error ) {
					return array( CrmResult::failure( $moved ), '' );
				}
			}
		}

		if ( '' === $remote_id ) {
			$found = $client->find_constituent( $person['email'] );
			if ( $found instanceof WP_Error ) {
				return array( CrmResult::failure( $found ), '' );
			}
			if ( $found > 0 ) {
				$remote_id = (string) $found;
			} else {
				$created = $client->create_constituent(
					$names + array(
						'email_addresses' => array(
							array(
								'address'      => $person['email'],
								'is_preferred' => true,
							),
						),
					) + self::address( $person )
				);
				if ( $created instanceof WP_Error ) {
					return array( CrmResult::failure( $created ), '' );
				}
				$remote_id = (string) (int) ( $created['id'] ?? 0 );
				if ( '0' === $remote_id ) {
					return array( CrmResult::make( CrmResult::FAILED, 'Little Green Light returned no constituent ID', true ), '' );
				}
				$outcome = CrmResult::ADDED;
			}
		}
		update_user_meta( $user_id, $this->meta_key( 'details' ), $details );

		if ( $this->syncs_tags() ) {
			$grouped = $this->set_groups( $client, (int) $remote_id, $this->contacts->tags( (int) $person['level_id'], $person['status'] ) );
			if ( $grouped instanceof WP_Error ) {
				return array( CrmResult::failure( $grouped ), $remote_id );
			}
		}

		return array( CrmResult::make( $outcome ), $remote_id );
	}

	/**
	 * Record one payment as a gift, unless LGL already has it.
	 *
	 * @param string              $remote_id   Payer's constituent ID.
	 * @param array<string,mixed> $transaction Transaction row.
	 * @return array{outcome:string,message:string,retry:bool}
	 */
	protected function write_payment( string $remote_id, array $transaction ): array {
		$client   = $this->client();
		$external = self::external_payment_id( $transaction );
		$exists   = $client->gift_exists( $external );
		if ( $exists instanceof WP_Error ) {
			return CrmResult::failure( $exists );
		}
		if ( true === $exists ) {
			return CrmResult::make( CrmResult::UPDATED, 'already in Little Green Light' );
		}

		$fields = array(
			'external_id'     => $external,
			'received_amount' => round( (float) $transaction['amount'], 2 ),
			'received_date'   => gmdate( 'Y-m-d', self::paid_at( $transaction ) ),
			'note'            => $this->payment_note( $transaction ),
		);
		foreach ( self::GIFT_FIELDS as $field => $setting ) {
			$value = trim( (string) $this->settings->get( $setting, '' ) );
			if ( '' !== $value ) {
				$fields[ $field ] = $value;
			}
		}
		if ( ! isset( $fields['gift_type_name'] ) ) {
			$fields['gift_type_name'] = 'Gift';
		}
		$created = $client->create_gift( (int) $remote_id, $fields );
		return $created instanceof WP_Error ? CrmResult::failure( $created ) : CrmResult::make( CrmResult::ADDED );
	}

	/**
	 * Put a constituent in the groups for their level and status, and take
	 * them out of the other level and status groups. Missing groups are made.
	 *
	 * @param LittleGreenLightClient              $client Client.
	 * @param int                                 $id     Constituent ID.
	 * @param array{add:string[],remove:string[]} $tags   From CrmContact::tags().
	 * @return true|WP_Error
	 */
	private function set_groups( LittleGreenLightClient $client, int $id, array $tags ) {
		$groups = $client->groups();
		if ( $groups instanceof WP_Error ) {
			return $groups;
		}
		$current = $client->memberships( $id );
		if ( $current instanceof WP_Error ) {
			return $current;
		}

		foreach ( $tags['add'] as $name ) {
			$group_id = (int) ( $groups[ $name ] ?? 0 );
			if ( $group_id <= 0 ) {
				$group_id = $client->create_group( $name );
				if ( $group_id instanceof WP_Error ) {
					return $group_id;
				}
			}
			if ( $group_id > 0 && ! isset( $current[ $group_id ] ) ) {
				$joined = $client->join_group( $id, $group_id );
				if ( $joined instanceof WP_Error ) {
					return $joined;
				}
			}
		}
		foreach ( $tags['remove'] as $name ) {
			$group_id = (int) ( $groups[ $name ] ?? 0 );
			if ( $group_id > 0 && isset( $current[ $group_id ] ) ) {
				$left = $client->leave_group( $current[ $group_id ] );
				if ( $left instanceof WP_Error && 404 !== CrmResult::status_of( $left ) ) {
					return $left;
				}
			}
		}
		return true;
	}

	/**
	 * First and last name. LGL needs a last name, so someone who never gave
	 * one is filed under their email address.
	 *
	 * @param array<string,mixed> $person From CrmContact::for_user().
	 * @return array{first_name:string,last_name:string}
	 */
	private static function names( array $person ): array {
		return array(
			'first_name' => (string) $person['first_name'],
			'last_name'  => '' !== (string) $person['last_name'] ? (string) $person['last_name'] : (string) $person['email'],
		);
	}

	/**
	 * Mailing address as an LGL street address, when there is one.
	 *
	 * @param array<string,mixed> $person From CrmContact::for_user().
	 * @return array<string,mixed>
	 */
	private static function address( array $person ): array {
		$address = (array) $person['address'];
		if ( array() === $address ) {
			return array();
		}
		return array(
			'street_addresses' => array(
				array_filter(
					array(
						'street'      => trim( $address['line1'] . "\n" . $address['line2'] ),
						'city'        => $address['city'],
						'state'       => $address['state'],
						'postal_code' => $address['postal_code'],
						'country'     => $address['country'],
					)
				) + array( 'is_preferred' => true ),
			),
		);
	}
}
