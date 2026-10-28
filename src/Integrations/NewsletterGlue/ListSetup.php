<?php
/**
 * Prepare a Newsletter Glue list for syncing.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Integrations\NewsletterGlue;

use WP_Error;

/**
 * Prepare a Newsletter Glue list for syncing: create the custom fields the
 * sync writes, and two ready-made segments to send to.
 *
 * Safe to run repeatedly — it only creates what is missing, matched by name,
 * so a segment an admin has since edited is left alone.
 */
final class ListSetup {

	public const SEGMENT_ACCESS    = 'PaywallProject: has access';
	public const SEGMENT_NO_ACCESS = 'PaywallProject: no access';

	/**
	 * Constructor.
	 *
	 * @param NewsletterGlueClient $client Newsletter Glue client.
	 */
	public function __construct( private readonly NewsletterGlueClient $client ) {}

	/**
	 * Create any missing fields and segments on a list.
	 *
	 * Fields are created first: the segments filter on them.
	 *
	 * @param string $list_id List ID.
	 * @return array{fields:string[],segments:string[]}|WP_Error What was created.
	 */
	public function ensure( string $list_id ) {
		if ( ! $this->client->available() ) {
			return new WP_Error( 'ppaccess_ngesp_unavailable', __( 'Newsletter Glue is not active, or is not using its own sending engine.', 'paywallproject' ) );
		}

		$existing = array_map( 'strtolower', $this->client->custom_field_names( $list_id ) );
		$fields   = array_values(
			array_filter(
				SubscriberFields::names(),
				static fn( string $name ): bool => ! in_array( strtolower( $name ), $existing, true )
			)
		);
		if ( array() !== $fields ) {
			$created = $this->client->create_custom_fields( $list_id, $fields );
			if ( $created instanceof WP_Error ) {
				return $created;
			}
		}

		$existing = array_map( 'strtolower', $this->client->segment_names( $list_id ) );
		$segments = array();
		foreach ( self::segments() as $name => $conditions ) {
			if ( in_array( strtolower( $name ), $existing, true ) ) {
				continue;
			}
			$created = $this->client->create_segment( $list_id, $name, $conditions );
			if ( $created instanceof WP_Error ) {
				return $created;
			}
			$segments[] = $name;
		}

		return array(
			'fields'   => $fields,
			'segments' => $segments,
		);
	}

	/**
	 * The default segments and their conditions.
	 *
	 * @return array<string,array<int,array<int,array<int,string>>>>
	 */
	public static function segments(): array {
		return array(
			self::SEGMENT_ACCESS    => array( array( array( SubscriberFields::ACCESS, '=', 'yes' ) ) ),
			self::SEGMENT_NO_ACCESS => array( array( array( SubscriberFields::ACCESS, '=', 'no' ) ) ),
		);
	}
}
