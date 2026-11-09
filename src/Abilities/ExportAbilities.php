<?php
/**
 * Subscriber export template abilities.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Abilities;

use PaywallProjectAccess\Container;
use PaywallProjectAccess\Export\ExportFileWriter;
use PaywallProjectAccess\Export\ExportTemplateBuilder;
use PaywallProjectAccess\Export\ExportTemplates;
use PaywallProjectAccess\Support\Capabilities;
use WP_Error;

/**
 * Runs a saved export template.
 */
final class ExportAbilities {

	/** Most rows one run-export-template call returns. */
	private const MAX_ROWS = 5000;

	/**
	 * Ability definitions.
	 *
	 * @param Container $container Service container.
	 * @return list<AbilityDefinition>
	 */
	public static function definitions( Container $container ): array {
		return array(
			new AbilityDefinition(
				name: 'run-export-template',
				label: __( 'Run export template', 'paywallproject' ),
				description: __( 'Run a saved subscriber export template from Tools > Export subscribers and return the rows as CSV text, with the row count per level. The template decides the levels, statuses, columns, sort order and whether subscribers with no mailing address are left out. template is the template id or name; with no template, or an unknown one, the error lists the templates. Lists are cut at 5000 rows (truncated says so); download the full file from the Tools page.', 'paywallproject' ),
				capability: Capabilities::VIEW,
				input_schema: array(
					'type'                 => 'object',
					'properties'           => array(
						'template' => array( 'type' => 'string' ),
					),
					'additionalProperties' => false,
				),
				output_schema: array(
					'type'       => 'object',
					'properties' => array(
						'template'  => array( 'type' => 'string' ),
						'filename'  => array( 'type' => 'string' ),
						'total'     => array( 'type' => 'integer' ),
						'counts'    => array( 'type' => 'object' ),
						'csv'       => array( 'type' => 'string' ),
						'truncated' => array( 'type' => 'boolean' ),
					),
				),
				execute: static function ( array $input = array() ) use ( $container ): array|WP_Error {
					$tpl = ExportTemplates::find( (string) ( $input['template'] ?? '' ) );
					if ( null === $tpl ) {
						$names = array_map( static fn( array $t ): string => $t['id'] . ' (' . $t['name'] . ')', array_values( ExportTemplates::all() ) );
						/* translators: %s: comma-separated template list. */
						return new WP_Error( 'ppaccess_unknown_template', sprintf( __( 'Name an export template. Templates: %s', 'paywallproject' ), implode( ', ', $names ) ), array( 'status' => 400 ) );
					}
					$list = $container->get( ExportTemplateBuilder::class )->build( $tpl );
					$rows = array_slice( $list['rows'], 0, self::MAX_ROWS );
					return array(
						'template'  => (string) $tpl['name'],
						'filename'  => ExportFileWriter::filename( $tpl, 'csv' ),
						'total'     => $list['total'],
						'counts'    => (object) $list['counts'],
						'csv'       => ExportFileWriter::csv( $list['header'], $rows ),
						'truncated' => count( $rows ) < $list['total'],
					);
				},
				read_only: true,
				idempotent: true
			),
		);
	}
}
