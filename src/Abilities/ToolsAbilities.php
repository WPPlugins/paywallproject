<?php
/**
 * Diagnostic abilities.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Abilities;

use PaywallProjectAccess\Container;
use PaywallProjectAccess\Database\TableRegistry;
use PaywallProjectAccess\Gateways\Stripe\PlatformConnection;
use PaywallProjectAccess\Gateways\Stripe\StripeGateway;
use PaywallProjectAccess\Support\AuditLog;
use PaywallProjectAccess\Support\Capabilities;
use WP_Error;

/**
 * Read abilities about the site itself.
 *
 * @package PaywallProjectAccess
 */
final class ToolsAbilities {

	private const SECRET_VALUE = '~\b(?:[srp]k_(?:live|test)_|whsec_)[A-Za-z0-9_]+|https?://hooks\.slack\.com/\S+~i';

	private const EVENT_VIEWS = array(
		'important' => array( 'warning', 'error', 'critical' ),
		'all'       => array(),
		'debug'     => array( 'debug' ),
	);

	/**
	 * Definitions this class contributes.
	 *
	 * @param Container $container DI container, resolved lazily inside each callback.
	 * @return list<AbilityDefinition>
	 */
	public static function definitions( Container $container ): array {
		return array(
			new AbilityDefinition(
				name: 'get-system-status',
				label: __( 'Get system status', 'paywallproject' ),
				description: __( 'Report the plugin, WordPress, and PHP versions, the Stripe mode and connection type, and whether a webhook secret is set. Call this first on any payments ticket.', 'paywallproject' ),
				capability: Capabilities::VIEW,
				input_schema: array(
					'type'                 => 'object',
					'properties'           => array(),
					'additionalProperties' => false,
				),
				output_schema: array(
					'type'       => 'object',
					'properties' => array(
						'plugin_version'                  => array( 'type' => 'string' ),
						'wordpress_version'               => array( 'type' => 'string' ),
						'php_version'                     => array( 'type' => 'string' ),
						'site_url'                        => array( 'type' => 'string' ),
						'stripe_mode'                     => array(
							'type' => 'string',
							'enum' => array( 'test', 'live' ),
						),
						'stripe_connection'               => array(
							'type' => 'string',
							'enum' => array( 'own_keys', 'hub', 'none' ),
						),
						'webhook_secret_configured'       => array( 'type' => 'boolean' ),
						'application_passwords_available' => array( 'type' => 'boolean' ),
					),
				),
				execute: static function () use ( $container ): array {
					$gateway = $container->get( StripeGateway::class );
					$mode    = $gateway->mode();
					if ( $gateway->platform_connection() instanceof PlatformConnection ) {
						$connection = 'hub';
					} elseif ( $gateway->has_own_secret_key_for_mode( $mode ) ) {
						$connection = 'own_keys';
					} else {
						$connection = 'none';
					}
					return array(
						'plugin_version'                  => defined( 'PPACCESS_VERSION' ) ? (string) PPACCESS_VERSION : '',
						'wordpress_version'               => get_bloginfo( 'version' ),
						'php_version'                     => PHP_VERSION,
						'site_url'                        => home_url(),
						'stripe_mode'                     => $mode,
						'stripe_connection'               => $connection,
						'webhook_secret_configured'       => '' !== $gateway->webhook_secret(),
						'application_passwords_available' => wp_is_application_passwords_available(),
					);
				},
				read_only: true,
				idempotent: true
			),
			...self::log_definitions(),
		);
	}

	/**
	 * The event log and audit log reads.
	 *
	 * @return list<AbilityDefinition>
	 */
	private static function log_definitions(): array {
		$integer = array(
			'type'    => 'integer',
			'minimum' => 1,
		);
		$paging  = array(
			'page'     => $integer,
			'per_page' => $integer + array( 'maximum' => 100 ),
		);
		$page    = array(
			'type'       => 'object',
			'properties' => array(
				'items'    => array(
					'type'  => 'array',
					'items' => array( 'type' => 'object' ),
				),
				'page'     => $integer,
				'per_page' => $integer,
				'has_more' => array( 'type' => 'boolean' ),
			),
		);
		return array(
			new AbilityDefinition(
				name: 'get-event-log',
				label: __( 'Get event log', 'paywallproject' ),
				description: __( 'Read the plugin event log on the Tools screen, newest first, in pages of at most 100. View picks warnings and errors (important), everything (all), or debug entries, as the screen does, and defaults to all. Filter by event type, user ID, and a UTC date range in Y-m-d form. Secret-shaped payload fields read as [redacted].', 'paywallproject' ),
				capability: Capabilities::VIEW,
				input_schema: array(
					'type'                 => 'object',
					'properties'           => array(
						'view'    => array(
							'type' => 'string',
							'enum' => array_keys( self::EVENT_VIEWS ),
						),
						'type'    => array(
							'type'      => 'string',
							'minLength' => 1,
						),
						'user_id' => $integer,
					) + InsightAbilities::date_range_schema() + $paging,
					'additionalProperties' => false,
				),
				output_schema: $page,
				execute: static function ( array $input ): array|WP_Error {
					$where = array();
					$args  = array();
					$view  = self::EVENT_VIEWS[ (string) ( $input['view'] ?? 'all' ) ] ?? array();
					if ( ! empty( $view ) ) {
						$where[] = 'level IN (' . implode( ',', array_fill( 0, count( $view ), '%s' ) ) . ')';
						$args    = array_merge( $args, $view );
					}
					if ( isset( $input['type'] ) ) {
						$where[] = 'type = %s';
						$args[]  = (string) $input['type'];
					}
					if ( isset( $input['user_id'] ) ) {
						$where[] = 'user_id = %d';
						$args[]  = (int) $input['user_id'];
					}
					$rows = self::page( TableRegistry::EVENT_LOG, $input, $where, $args );
					if ( $rows instanceof WP_Error ) {
						return $rows;
					}
					$rows['items'] = array_map(
						static function ( array $row ): array {
							$payload = json_decode( (string) $row['payload'], true );
							return array(
								'id'         => (int) $row['id'],
								'created_at' => (string) $row['created_at'],
								'level'      => (string) $row['level'],
								'type'       => (string) $row['type'],
								'user_id'    => null === $row['user_id'] ? null : (int) $row['user_id'],
								'payload'    => self::redact_values( is_array( $payload ) ? AuditLog::redact( $payload ) : $payload ),
							);
						},
						$rows['items']
					);
					return $rows;
				},
				read_only: true,
				idempotent: true
			),
			new AbilityDefinition(
				name: 'get-audit-log',
				label: __( 'Get audit log', 'paywallproject' ),
				description: __( 'Read the audit log of support actions taken through MCP and wp-admin, newest first, in pages of at most 100: who acted, through which channel, on what, with what input and result. Filter by target, actor user ID, operation, channel, result, and a UTC date range in Y-m-d form. Inputs were redacted when recorded.', 'paywallproject' ),
				capability: Capabilities::VIEW,
				input_schema: array(
					'type'                 => 'object',
					'properties'           => array(
						'target_type'   => array( 'type' => 'string' ),
						'target_id'     => array( 'type' => 'string' ),
						'actor_user_id' => $integer,
						'operation'     => array( 'type' => 'string' ),
						'channel'       => array( 'type' => 'string' ),
						'result'        => array(
							'type' => 'string',
							'enum' => array( AuditLog::RESULT_PENDING, AuditLog::RESULT_SUCCEEDED, AuditLog::RESULT_FAILED, AuditLog::RESULT_PARTIAL ),
						),
					) + InsightAbilities::date_range_schema() + $paging,
					'additionalProperties' => false,
				),
				output_schema: $page,
				execute: static function ( array $input ): array|WP_Error {
					if ( isset( $input['target_id'] ) && ! isset( $input['target_type'] ) ) {
						return new WP_Error( 'target_type_required', __( 'Pass target_type with target_id.', 'paywallproject' ) );
					}
					$where = array();
					$args  = array();
					foreach ( array( 'target_type', 'target_id', 'operation', 'channel', 'result' ) as $column ) {
						if ( isset( $input[ $column ] ) ) {
							$where[] = $column . ' = %s';
							$args[]  = (string) $input[ $column ];
						}
					}
					if ( isset( $input['actor_user_id'] ) ) {
						$where[] = 'actor_user_id = %d';
						$args[]  = (int) $input['actor_user_id'];
					}
					$rows = self::page( TableRegistry::AUDIT_LOG, $input, $where, $args );
					if ( $rows instanceof WP_Error ) {
						return $rows;
					}
					$rows['items'] = array_map(
						static function ( array $row ): array {
							$input_json = json_decode( (string) $row['input_json'], true );
							return array(
								'id'                => (int) $row['id'],
								'created_at'        => (string) $row['created_at'],
								'actor_user_id'     => (int) $row['actor_user_id'],
								'app_password_uuid' => $row['app_password_uuid'],
								'channel'           => (string) $row['channel'],
								'operation'         => (string) $row['operation'],
								'target_type'       => (string) $row['target_type'],
								'target_id'         => (string) $row['target_id'],
								'input'             => is_array( $input_json ) ? self::redact_values( AuditLog::redact( $input_json ) ) : null,
								'result'            => (string) $row['result'],
								'error'             => self::redact_values( $row['error'] ),
								'stripe_mode'       => (string) $row['stripe_mode'],
								'stripe_object_ids' => json_decode( (string) $row['stripe_object_ids'], true ),
								'idempotency_key'   => $row['idempotency_key'],
							);
						},
						$rows['items']
					);
					return $rows;
				},
				read_only: true,
				idempotent: true
			),
		);
	}

	/**
	 * A logged value with every credential-shaped substring replaced, at any
	 * depth, so a key or webhook URL quoted inside a message is hidden too.
	 *
	 * @param mixed $value Decoded log value.
	 */
	public static function redact_values( mixed $value ): mixed {
		if ( is_string( $value ) ) {
			return preg_replace( self::SECRET_VALUE, SettingsAbilities::REDACTED, $value );
		}
		if ( is_array( $value ) ) {
			return array_map( array( self::class, 'redact_values' ), $value );
		}
		return $value;
	}

	/**
	 * One page of a log table, newest first, with `from`/`to` applied to `created_at`.
	 *
	 * @param string              $table Table name without the prefix.
	 * @param array<string,mixed> $input Ability input.
	 * @param string[]            $where Conditions with placeholders.
	 * @param array               $args  Values for the placeholders.
	 * @return array{items:list<array<string,mixed>>,page:int,per_page:int,has_more:bool}|WP_Error
	 */
	private static function page( string $table, array $input, array $where, array $args ): array|WP_Error {
		global $wpdb;
		if ( isset( $input['from'] ) || isset( $input['to'] ) ) {
			$range = InsightAbilities::date_range( $input + array( 'from' => '1970-01-01' ) );
			if ( $range instanceof WP_Error ) {
				return $range;
			}
			$where[] = 'created_at BETWEEN %s AND %s';
			$args[]  = $range[0] . ' 00:00:00';
			$args[]  = $range[1] . ' 23:59:59';
		}
		list( $page, $per_page ) = InsightAbilities::paging( $input );
		$sql                     = 'SELECT * FROM %i' . ( empty( $where ) ? '' : ' WHERE ' . implode( ' AND ', $where ) ) . ' ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- $sql is built from fixed fragments and placeholders only.
		$rows     = (array) $wpdb->get_results( $wpdb->prepare( $sql, array_merge( array( $wpdb->prefix . $table ), $args, array( $per_page + 1, ( $page - 1 ) * $per_page ) ) ), ARRAY_A );
		$has_more = count( $rows ) > $per_page;
		return array(
			'items'    => array_slice( $rows, 0, $per_page ),
			'page'     => $page,
			'per_page' => $per_page,
			'has_more' => $has_more,
		);
	}
}
